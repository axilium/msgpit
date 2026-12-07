<?php

declare(strict_types=1);

namespace Msgpit\Tests\Unit;

use Msgpit\Core\ProviderRegistry;
use Msgpit\Core\Router;
use Msgpit\Core\Scenario;
use Msgpit\Core\Storage;
use Msgpit\Http\Request;
use Msgpit\Http\Response;
use Msgpit\Provider\Apns\ApnsProvider;
use Msgpit\Provider\Fcm\FcmProvider;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the fixtures cannot easily say: scenarios, the one-shot toggle and exact payload sizes. */
final class PushProviderTest extends TestCase
{
    private const DEVICE = '7c1f6b1e0e5f4d1a9c3b2a1908f7e6d5c4b3a29180f7e6d5c4b3a29180f7e6d5';

    private const JWT = 'eyJhbGciOiJFUzI1NiJ9.eyJpc3MiOiJURUFNIn0.c2lnbmF0dXJl';

    private Storage $storage;

    private Router $router;

    protected function setUp(): void
    {
        $this->storage = new Storage(new PDO('sqlite::memory:'));
        $this->router = new Router(new ProviderRegistry([new FcmProvider(), new ApnsProvider()]), $this->storage);
    }

    /** @param array<string, mixed> $message */
    private function fcm(array $message, bool $validateOnly = false): Response
    {
        $payload = ['message' => $message] + ($validateOnly ? ['validate_only' => true] : []);
        $response = $this->router->handle(new Request(
            'POST',
            '/fcm/v1/projects/solvidi-prod/messages:send',
            ['authorization' => 'Bearer ya29.token'],
            body: json_encode($payload, JSON_THROW_ON_ERROR),
        ));

        self::assertNotNull($response);

        return $response;
    }

    private function apns(string $body, string $token = self::DEVICE): Response
    {
        $response = $this->router->handle(new Request(
            'POST',
            "/apns/3/device/{$token}",
            ['authorization' => 'bearer ' . self::JWT, 'apns-topic' => 'com.solvidi.app'],
            body: $body,
        ));

        self::assertNotNull($response);

        return $response;
    }

    private function token(): Response
    {
        $response = $this->router->handle(new Request(
            'POST',
            '/fcm/token',
            ['content-type' => 'application/x-www-form-urlencoded'],
            body: 'grant_type=' . rawurlencode('urn:ietf:params:oauth:grant-type:jwt-bearer') . '&assertion=' . self::JWT,
        ));

        self::assertNotNull($response);

        return $response;
    }

    /** @return array<string, mixed> */
    private static function decode(Response $response): array
    {
        $decoded = json_decode($response->body, true);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** @return iterable<string, array{Scenario, int, string, ?string}> */
    public static function fcmScenarios(): iterable
    {
        yield 'invalid number' => [Scenario::InvalidNumber, 404, 'NOT_FOUND', 'UNREGISTERED'];
        yield 'unauthorized' => [Scenario::Unauthorized, 401, 'UNAUTHENTICATED', null];
        yield 'rate limited' => [Scenario::RateLimited, 429, 'RESOURCE_EXHAUSTED', 'QUOTA_EXCEEDED'];
        yield 'server error' => [Scenario::ServerError, 500, 'INTERNAL', 'INTERNAL'];
    }

    #[DataProvider('fcmScenarios')]
    public function testFcmAnswersAScenarioWithItsOwnEnvelope(Scenario $scenario, int $status, string $name, ?string $errorCode): void
    {
        $this->storage->setScenario($scenario);
        $response = $this->fcm(['token' => 'abc', 'notification' => ['body' => 'Hi']]);
        $error = self::decode($response)['error'];

        self::assertIsArray($error);
        self::assertSame($status, $response->status);
        self::assertSame($status, $error['code']);
        self::assertSame($name, $error['status']);
        self::assertSame(
            $errorCode,
            is_array($error['details'] ?? null) && is_array($error['details'][0]) ? $error['details'][0]['errorCode'] : null,
        );
        self::assertSame([], $this->storage->all());
    }

    public function testARateLimitSaysWhenToRetry(): void
    {
        self::assertSame('60', (new FcmProvider())->errorResponse(Scenario::RateLimited)->headers['Retry-After'] ?? null);
    }

    /** @return iterable<string, array{Scenario, int, string}> */
    public static function apnsScenarios(): iterable
    {
        yield 'invalid number' => [Scenario::InvalidNumber, 410, 'Unregistered'];
        yield 'unauthorized' => [Scenario::Unauthorized, 403, 'InvalidProviderToken'];
        yield 'rate limited' => [Scenario::RateLimited, 429, 'TooManyRequests'];
        yield 'server error' => [Scenario::ServerError, 500, 'InternalServerError'];
    }

    #[DataProvider('apnsScenarios')]
    public function testApnsAnswersAScenarioWithItsOwnReason(Scenario $scenario, int $status, string $reason): void
    {
        $this->storage->setScenario($scenario);
        $response = $this->apns('{"aps":{"alert":"Hi"}}');

        self::assertSame($status, $response->status);
        self::assertSame($reason, self::decode($response)['reason']);
        self::assertSame([], $this->storage->all());
    }

    public function testAnUnregisteredTokenSaysSinceWhen(): void
    {
        $body = self::decode((new ApnsProvider())->errorResponse(Scenario::InvalidNumber));

        self::assertIsInt($body['timestamp']);
        self::assertEqualsWithDelta(time() * 1000, $body['timestamp'], 5000);
    }

    public function testTheTokenEndpointLeavesTheToggleForTheSend(): void
    {
        $this->storage->setScenario(Scenario::ServerError);

        self::assertSame(200, $this->token()->status);
        self::assertSame(Scenario::ServerError, $this->storage->scenario());
        self::assertSame(500, $this->fcm(['token' => 'abc'])->status);
        self::assertNull($this->storage->scenario());
    }

    public function testValidateOnlyStoresNothingButStillMeetsAScenario(): void
    {
        self::assertSame(200, $this->fcm(['token' => 'abc', 'notification' => ['body' => 'Hi']], validateOnly: true)->status);
        self::assertSame([], $this->storage->all());

        $this->storage->setScenario(Scenario::InvalidNumber);

        self::assertSame(404, $this->fcm(['token' => 'abc'], validateOnly: true)->status);
    }

    public function testFcmCountsTheApnsPayloadWithTheDataBesideIt(): void
    {
        $payload = ['aps' => ['alert' => ['title' => 'Hi', 'body' => 'There']], 'bookingId' => '42'];
        $this->fcm([
            'token' => 'abc',
            'notification' => ['title' => 'Ignored'],
            'data' => ['sync' => 'yes'],
            'apns' => ['payload' => $payload],
        ]);

        $meta = $this->storage->all()[0]->meta;

        self::assertSame(strlen('{"aps":{"alert":{"title":"Hi","body":"There"}},"sync":"yes","bookingId":"42"}'), $meta['payloadSize']);
    }

    public function testFcmCountsWhatAnIphoneGetsAndNotTheAndroidBlock(): void
    {
        $this->fcm([
            'token' => 'abc',
            'notification' => ['title' => 'Hi'],
            'data' => ['id' => '1'],
            'android' => ['notification' => ['title' => str_repeat('x', 500)]],
        ]);

        $meta = $this->storage->all()[0]->meta;

        self::assertSame(strlen('{"aps":{"alert":{"title":"Hi"}},"id":"1"}'), $meta['payloadSize']);
    }

    public function testApnsCountsTheBodyAsSent(): void
    {
        $body = "{\"aps\": {\"alert\": \"Caf\u{e9}\"}}";
        $this->apns($body);

        self::assertSame(strlen($body), $this->storage->all()[0]->meta['payloadSize']);
    }

    public function testApnsAcceptsExactlyTheLimit(): void
    {
        $prefix = '{"aps":{"alert":"Hi"},"pad":"';
        $body = $prefix . str_repeat('x', 4096 - strlen($prefix) - 2) . '"}';

        self::assertSame(4096, strlen($body));
        self::assertSame(200, $this->apns($body)->status);
        self::assertSame(413, $this->apns(substr($body, 0, -2) . 'x"}')->status);
    }

    public function testApnsScenariosCarryAnId(): void
    {
        $this->storage->setScenario(Scenario::ServerError);

        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $this->apns('{"aps":{"alert":"Hi"}}')->headers['apns-id'] ?? '');
    }

    public function testApnsSuccessHasNoContentType(): void
    {
        self::assertArrayNotHasKey('Content-Type', $this->apns('{"aps":{"alert":"Hi"}}')->headers);
    }

    public function testApnsGeneratesAnIdWhenTheRequestHasNone(): void
    {
        $response = $this->apns('{"aps":{"alert":"Hi"}}');
        $apnsId = $response->headers['apns-id'] ?? '';

        self::assertSame('', $response->body);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $apnsId);
        self::assertSame($apnsId, $this->storage->all()[0]->providerRef);
    }

    public function testTheFcmTokenUrlIsAdvertised(): void
    {
        self::assertSame(['tokenUrl' => '/token'], (new FcmProvider())->endpoints());
        self::assertSame('/fcm', ProviderRegistry::baseUrl(new FcmProvider()));
        self::assertSame('/apns', ProviderRegistry::baseUrl(new ApnsProvider()));
    }
}
