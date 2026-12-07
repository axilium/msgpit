<?php

declare(strict_types=1);

namespace Msgpit\Tests\Unit;

use Msgpit\Api\Api;
use Msgpit\Core\Channel;
use Msgpit\Core\Docs;
use Msgpit\Core\DlrDispatcher;
use Msgpit\Core\Message;
use Msgpit\Core\ProviderRegistry;
use Msgpit\Core\RawRequest;
use Msgpit\Core\Storage;
use Msgpit\Http\Request;
use Msgpit\Provider\Fcm\FcmProvider;
use PDO;
use PHPUnit\Framework\TestCase;

final class PushApiTest extends TestCase
{
    private Storage $storage;

    private Api $api;

    protected function setUp(): void
    {
        $this->storage = new Storage(new PDO('sqlite::memory:'));
        $this->api = new Api(
            $this->storage,
            new ProviderRegistry([new FcmProvider()]),
            new DlrDispatcher($this->storage),
            new Docs(dirname(__DIR__, 2) . '/docs'),
        );
    }

    /**
     * @param array<string, mixed>|null $json
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function call(string $method, string $path, ?array $json = null): array
    {
        $response = $this->api->handle(new Request($method, '/api' . $path, [], [], $json === null ? '' : (string) json_encode($json)));

        self::assertNotNull($response, "No route for {$method} /api{$path}");

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true) ?? [];

        return [$response->status, $decoded];
    }

    private function push(string $app, int $count = 1): void
    {
        for ($index = 0; $index < $count; $index++) {
            $this->storage->store(
                [Message::create('batch', 'apns', Channel::Push, 'abc', 'Hi', from: $app)],
                new RawRequest('POST', '/apns/3/device/abc', [], ''),
            );
        }
    }

    public function testItListsEveryAppThatSentAPushOrHasSettings(): void
    {
        $this->push('com.solvidi.app', 2);
        $this->storage->store(
            [Message::create('batch', 'spryng', Channel::Sms, '+31612345678', 'Hi', from: 'Acme')],
            new RawRequest('POST', '/spryng/v2/messages', [], ''),
        );
        $this->call('PUT', '/push/apps/club-planner-prod', ['name' => 'Club Planner']);

        [$status, $body] = $this->call('GET', '/push/apps');

        self::assertSame(200, $status);
        self::assertSame([
            ['id' => 'club-planner-prod', 'name' => 'Club Planner', 'derivedName' => 'Club Planner', 'icon' => null, 'messages' => 0],
            ['id' => 'com.solvidi.app', 'name' => 'Solvidi', 'derivedName' => 'Solvidi', 'icon' => null, 'messages' => 2],
        ], $body['apps']);
    }

    public function testItSavesAndResetsAnApp(): void
    {
        $this->push('com.solvidi.app');
        $icon = 'data:image/png;base64,' . base64_encode('png');

        [$status, $app] = $this->call('PUT', '/push/apps/com.solvidi.app', ['name' => 'Coach', 'icon' => $icon]);

        self::assertSame(200, $status);
        self::assertSame(['id' => 'com.solvidi.app', 'name' => 'Coach', 'derivedName' => 'Solvidi', 'icon' => $icon, 'messages' => 1], $app);

        [, $app] = $this->call('PUT', '/push/apps/com.solvidi.app', ['icon' => null]);

        self::assertSame('Coach', $app['name']);
        self::assertNull($app['icon']);

        [$status, $app] = $this->call('DELETE', '/push/apps/com.solvidi.app');

        self::assertSame(200, $status);
        self::assertSame('Solvidi', $app['name']);
        self::assertSame(1, $app['messages']);
    }

    public function testItRefusesBadInput(): void
    {
        [$status, $body] = $this->call('PUT', '/push/apps/com.solvidi.app', ['icon' => 'https://example.com/icon.png']);

        self::assertSame(400, $status);
        self::assertIsString($body['error']);
        self::assertSame([], $this->call('GET', '/push/apps')[1]['apps']);
    }

    public function testAnIdOutsideThePatternIsNotARoute(): void
    {
        self::assertNull($this->api->handle(new Request('PUT', '/api/push/apps/com%20solvidi', [], [], '{}')));
        self::assertNull($this->api->handle(new Request('PUT', '/api/push/apps/' . str_repeat('a', 201), [], [], '{}')));
    }

    public function testTheProviderListingCarriesTheTokenUrl(): void
    {
        [, $body] = $this->call('GET', '/providers');
        $providers = $body['providers'];

        self::assertIsArray($providers);
        self::assertIsArray($providers[0]);
        self::assertIsString($providers[0]['tokenUrl']);
        self::assertIsString($providers[0]['baseUrl']);
        self::assertMatchesRegularExpression('#^http://[^/]+:8080/fcm/token$#', $providers[0]['tokenUrl']);
        self::assertMatchesRegularExpression('#^http://[^/]+:8080/fcm$#', $providers[0]['baseUrl']);
    }
}
