<?php

declare(strict_types=1);

namespace Msgpit\Tests\Unit;

use Msgpit\Api\Api;
use Msgpit\Core\Docs;
use Msgpit\Core\DlrDispatcher;
use Msgpit\Core\ProviderRegistry;
use Msgpit\Core\Storage;
use Msgpit\Hook\Receiver;
use Msgpit\Http\Request;
use PDO;
use PHPUnit\Framework\TestCase;

final class HookApiTest extends TestCase
{
    private Storage $storage;

    private Api $api;

    protected function setUp(): void
    {
        $this->storage = new Storage(new PDO('sqlite::memory:'));
        $this->api = new Api(
            $this->storage,
            new ProviderRegistry([]),
            new DlrDispatcher($this->storage),
            new Docs(dirname(__DIR__, 2) . '/docs'),
            receiver: new Receiver($this->storage, static fn (): ?string => null),
        );
    }

    /**
     * @param array<string, mixed>|null $json
     * @param array<string, string> $query
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function call(string $method, string $path, ?array $json = null, array $query = []): array
    {
        $response = $this->api->handle(new Request($method, '/api' . $path, [], $query, $json === null ? '' : (string) json_encode($json)));

        self::assertNotNull($response, "No route for {$method} /api{$path}");

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true) ?? [];

        return [$response->status, $decoded];
    }

    /** Walks into a decoded response, failing on the way when a level is not there. */
    private static function at(mixed $data, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($data);
            self::assertArrayHasKey($key, $data);
            $data = $data[$key];
        }

        return $data;
    }

    private function receive(Request $request): string
    {
        (new Receiver($this->storage, static fn (): ?string => null))->handle($request);

        return $this->storage->all()[0]->id;
    }

    public function testSavesAndReadsBackSettingsWithoutTheSecret(): void
    {
        [$status, $hook] = $this->call('PUT', '/hooks/github', [
            'status' => 201,
            'contentType' => 'text/plain',
            'body' => 'thanks',
            'delay' => 1,
            'cors' => true,
            'forwardUrl' => 'http://web/github',
            'signature' => ['header' => 'X-Hub-Signature-256', 'secret' => 's3cret', 'algorithm' => 'sha256', 'encoding' => 'hex', 'prefix' => 'sha256='],
        ]);

        self::assertSame(200, $status);
        self::assertSame(201, self::at($hook, 'settings', 'status'));
        self::assertTrue(self::at($hook, 'settings', 'signature', 'secretSet'));
        self::assertArrayNotHasKey('secret', (array) self::at($hook, 'settings', 'signature'));
        $url = self::at($hook, 'url');

        self::assertIsString($url);
        self::assertStringEndsWith('/hook/github', $url);

        // Saving without the secret keeps the stored one.
        $this->call('PUT', '/hooks/github', ['status' => 200, 'signature' => ['header' => 'X-Hub-Signature-256']]);

        self::assertSame('s3cret', $this->storage->hookSettings('github')->signature?->secret);
    }

    public function testRefusesInvalidSettings(): void
    {
        self::assertSame(400, $this->call('PUT', '/hooks/a', ['status' => 99])[0]);
        self::assertSame(400, $this->call('PUT', '/hooks/a', ['delay' => 31])[0]);
        self::assertSame(400, $this->call('PUT', '/hooks/a', ['forwardUrl' => 'ftp://x'])[0]);
        self::assertSame(400, $this->call('PUT', '/hooks/a', ['signature' => ['header' => 'X-Sig', 'secret' => 'x', 'algorithm' => 'md5']])[0]);
    }

    public function testListsHooksThatReceivedOrWereConfigured(): void
    {
        $this->receive(new Request('POST', '/hook/stripe'));
        $this->call('PUT', '/hooks/slack', ['status' => 200]);

        [, $list] = $this->call('GET', '/hooks');

        self::assertSame(['slack' => 0, 'stripe' => 1], array_column((array) self::at($list, 'hooks'), 'requests', 'name'));
    }

    public function testResetForgetsTheSettings(): void
    {
        $this->call('PUT', '/hooks/slack', ['status' => 500]);
        [, $hook] = $this->call('DELETE', '/hooks/slack');

        self::assertSame(200, self::at($hook, 'settings', 'status'));
    }

    public function testDetailShowsTheRequestCurlAndSignature(): void
    {
        $body = '{"event":"push"}';
        $this->call('PUT', '/hooks/github', ['signature' => ['header' => 'X-Hub-Signature-256', 'secret' => 's3cret', 'prefix' => 'sha256=']]);
        $id = $this->receive(new Request('POST', '/hook/github', [
            'host' => 'msgpit:8080',
            'content-type' => 'application/json',
            'authorization' => 'Bearer abcdefghijkl',
            'x-hub-signature-256' => 'sha256=' . hash_hmac('sha256', $body, 's3cret'),
        ], [], $body));

        [, $detail] = $this->call('GET', "/messages/{$id}");

        self::assertSame('webhook', self::at($detail, 'channel'));
        self::assertSame($body, self::at($detail, 'webhook', 'body'));
        self::assertSame(['authorization'], self::at($detail, 'webhook', 'maskedHeaders'));
        self::assertSame('valid', self::at($detail, 'webhook', 'signature', 'status'));
        $curl = self::at($detail, 'webhook', 'curl');

        self::assertIsString($curl);
        self::assertStringStartsWith("curl -X 'POST' 'http://msgpit:8080/hook/github'", $curl);
        self::assertStringContainsString("--data-binary '{\"event\":\"push\"}'", $curl);
        self::assertArrayNotHasKey('report', $detail);
    }

    public function testABinaryBodyStillMakesValidJson(): void
    {
        $id = $this->receive(new Request('POST', '/hook/bin', [], [], "\xff\xfe"));

        [$status, $detail] = $this->call('GET', "/messages/{$id}");

        self::assertSame(200, $status);
        self::assertTrue(self::at($detail, 'webhook', 'binary'));
        self::assertNull(self::at($detail, 'webhook', 'body'));
        self::assertSame("POST /hook/bin HTTP/1.1\n\n", self::at($detail, 'rawRequest'));

        $download = $this->api->handle(new Request('GET', "/api/messages/{$id}/body"));

        self::assertSame("\xff\xfe", $download?->body);
        self::assertSame('application/octet-stream', $download->headers['Content-Type']);
        self::assertStringStartsWith('attachment; filename="bin-', $download->headers['Content-Disposition']);
    }

    public function testTheBodyRouteIsForWebhooksOnly(): void
    {
        self::assertSame(404, $this->call('GET', '/messages/nope/body')[0]);
    }

    public function testCurlLeavesMaskedHeadersOut(): void
    {
        $id = $this->receive(new Request('POST', '/hook/x', ['authorization' => 'Bearer abcdefghijkl', 'x-trace' => '1']));

        [, $detail] = $this->call('GET', "/messages/{$id}");
        $curl = self::at($detail, 'webhook', 'curl');

        self::assertIsString($curl);
        self::assertStringNotContainsStringIgnoringCase('authorization', $curl);
        self::assertStringContainsString("'X-Trace: 1'", $curl);
    }

    public function testReplayWithoutAForwardUrlIsRefused(): void
    {
        $id = $this->receive(new Request('POST', '/hook/stripe'));

        self::assertSame(409, $this->call('POST', "/messages/{$id}/forward")[0]);
    }

    public function testReplayRecordsTheAttempt(): void
    {
        // Port 9 on localhost refuses: the attempt is recorded as failed, with no answer.
        $this->call('PUT', '/hooks/stripe', ['forwardUrl' => 'http://127.0.0.1:9/stripe']);
        $id = $this->receive(new Request('POST', '/hook/stripe', ['authorization' => 'Bearer abcdefghijkl'], [], 'x'));

        [$status, $result] = $this->call('POST', "/messages/{$id}/forward");

        self::assertSame(200, $status);
        self::assertSame(['authorization'], self::at($result, 'omittedHeaders'));
        self::assertSame('failed', self::at($result, 'deliveryReports', 0, 'status'));
        self::assertSame('http://127.0.0.1:9/stripe', self::at($result, 'deliveryReports', 0, 'url'));
        self::assertSame('failed', $this->storage->find($id)?->status->value);
    }

    public function testDeletingByIdKeepsTheRest(): void
    {
        $kept = $this->receive(new Request('POST', '/hook/a', [], [], 'keep'));
        (new Receiver($this->storage, static fn (): ?string => null))->handle(new Request('POST', '/hook/b', [], [], 'drop'));
        $dropped = $this->storage->all()[0]->id;

        [$status, $result] = $this->call('DELETE', '/messages', ['ids' => [$dropped]]);

        self::assertSame(200, $status);
        self::assertSame(1, self::at($result, 'deleted'));
        self::assertSame([$kept], array_map(static fn ($message): string => $message->id, $this->storage->all()));
    }

    public function testDeletingRefusesIdsThatAreNotAList(): void
    {
        [$status] = $this->call('DELETE', '/messages', ['ids' => 'abc']);

        self::assertSame(422, $status);
    }

    public function testMarkingReadByIdKeepsTheRestUnread(): void
    {
        $kept = $this->receive(new Request('POST', '/hook/a', [], [], 'keep'));
        $marked = $this->receive(new Request('POST', '/hook/b', [], [], 'mark'));

        [$status, $result] = $this->call('POST', '/messages/read', ['ids' => [$marked]]);

        self::assertSame(200, $status);
        self::assertSame(['marked' => 1, 'unread' => 1], $result);
        self::assertNull($this->storage->find($kept)?->readAt);
    }

    public function testMarkingReadRefusesIdsThatAreNotAList(): void
    {
        [$status] = $this->call('POST', '/messages/read', ['ids' => [1, 2]]);

        self::assertSame(422, $status);
    }

    public function testMarkingReadWithoutIdsMarksEverything(): void
    {
        $this->receive(new Request('POST', '/hook/a', [], [], 'x'));
        $this->receive(new Request('POST', '/hook/b', [], [], 'y'));

        [$status, $result] = $this->call('POST', '/messages/read');

        self::assertSame(200, $status);
        self::assertSame(['marked' => 2, 'unread' => 0], $result);
    }

    public function testDeletingWithoutIdsClearsEverything(): void
    {
        $this->receive(new Request('POST', '/hook/a', [], [], 'x'));

        [$status] = $this->call('DELETE', '/messages');

        self::assertSame(204, $status);
        self::assertSame([], $this->storage->all());
    }

    public function testSearchFindsTextInTheBody(): void
    {
        $this->receive(new Request('POST', '/hook/a', [], [], '{"order":"ORD-778"}'));
        (new Receiver($this->storage, static fn (): ?string => null))->handle(new Request('POST', '/hook/b', [], [], 'other'));

        [, $list] = $this->call('GET', '/messages', null, ['q' => 'ORD-778']);

        self::assertSame(1, count((array) self::at($list, 'messages')));
        self::assertSame('a', self::at($list, 'messages', 0, 'to'));
    }

    public function testProvidersShowTheConfigurationAndTheArmedScenario(): void
    {
        $this->call('POST', '/scenario', ['scenario' => 'ServerError']);

        [, $providers] = $this->call('GET', '/providers');

        self::assertSame('ServerError', self::at($providers, 'config', 'scenario'));
        self::assertIsBool(self::at($providers, 'config', 'dns'));
        // Showing it must not use up the one-shot scenario.
        self::assertSame('ServerError', $this->storage->consumeScenario()?->value);
    }

    public function testCurlQuotesAMethodChosenBySender(): void
    {
        $id = $this->receive(new Request('`id`', '/hook/x'));

        [, $detail] = $this->call('GET', "/messages/{$id}");

        $curl = self::at($detail, 'webhook', 'curl');

        self::assertIsString($curl);
        self::assertStringStartsWith("curl -X '`id`' ", $curl);
    }

    public function testArmingAndUsingAScenarioAreAnnounced(): void
    {
        $this->call('POST', '/scenario', ['scenario' => 'ServerError']);
        $this->storage->consumeScenario();

        self::assertSame(['scenario', 'scenario'], array_column($this->storage->eventsSince(0), 'type'));
    }
}
