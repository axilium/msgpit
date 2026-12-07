<?php

declare(strict_types=1);

namespace Msgpit\Tests\Unit;

use Msgpit\Core\Channel;
use Msgpit\Core\Storage;
use Msgpit\Hook\Receiver;
use Msgpit\Hook\Settings;
use Msgpit\Hook\Signature;
use Msgpit\Http\Request;
use PDO;
use PHPUnit\Framework\TestCase;

final class HookReceiverTest extends TestCase
{
    private Storage $storage;

    protected function setUp(): void
    {
        $this->storage = new Storage(new PDO('sqlite::memory:'));
    }

    /** @param array<string, string> $environment */
    private function receiver(array $environment = []): Receiver
    {
        return new Receiver($this->storage, static fn (string $name): ?string => $environment[$name] ?? null);
    }

    private function overridden(): mixed
    {
        $response = $this->storage->all()[0]->meta['response'] ?? null;

        return is_array($response) ? ($response['overridden'] ?? null) : null;
    }

    public function testIgnoresPathsOutsideThePrefix(): void
    {
        self::assertNull($this->receiver()->handle(new Request('POST', '/hooked')));
        self::assertNull($this->receiver()->handle(new Request('POST', '/spryng/v2/messages')));
    }

    public function testRefusesAMissingOrInvalidName(): void
    {
        self::assertSame(404, $this->receiver()->handle(new Request('POST', '/hook'))?->response->status);
        self::assertSame(404, $this->receiver()->handle(new Request('POST', '/hook/'))?->response->status);
        self::assertSame(404, $this->receiver()->handle(new Request('POST', '/hook/no%20spaces'))?->response->status);
        self::assertSame([], $this->storage->all());
    }

    public function testStoresAnyRequestAsAWebhookMessage(): void
    {
        $received = $this->receiver()->handle(new Request(
            'POST',
            '/hook/mollie/payments/123',
            ['content-type' => 'application/json', 'authorization' => 'Bearer live_secretsecret'],
            [],
            "{\n  \"id\": \"tr_123\"\n}",
            'a=1&b=2',
            '172.18.0.4',
        ));

        self::assertNotNull($received);
        self::assertSame(200, $received->response->status);
        self::assertSame('{}', $received->response->body);
        self::assertSame('application/json', $received->response->headers['Content-Type']);
        self::assertNull($received->forward);

        $message = $this->storage->all()[0];

        self::assertSame(Channel::Webhook, $message->channel);
        self::assertSame('hook', $message->provider);
        self::assertSame('mollie', $message->to);
        self::assertSame('172.18.0.4', $message->from);
        self::assertSame('{"id":"tr_123"}', $message->body);
        self::assertSame('POST', $message->meta['method']);
        self::assertSame('/payments/123', $message->meta['path']);
        self::assertSame('a=1&b=2', $message->meta['query']);

        $raw = (string) $this->storage->rawRequest($message->id);

        self::assertStringStartsWith("POST /hook/mollie/payments/123?a=1&b=2 HTTP/1.1\n", $raw);
        self::assertStringNotContainsString('live_secretsecret', $raw);
    }

    public function testAnswersWithTheConfiguredResponse(): void
    {
        $this->storage->saveHookSettings('slack', new Settings(status: 202, contentType: 'text/plain', body: 'ok', delay: 3, cors: true));

        $received = $this->receiver()->handle(new Request('POST', '/hook/slack'));

        self::assertSame(202, $received?->response->status);
        self::assertSame('ok', $received->response->body);
        self::assertSame(3, $received->delay);
        self::assertSame('*', $received->response->headers['Access-Control-Allow-Origin']);
    }

    public function testTheQueryOverridesStatusAndDelayAndIsNotPassedOn(): void
    {
        $received = $this->receiver(['MSGPIT_HOOK_SLACK_FORWARD' => 'http://web/slack'])->handle(
            new Request('POST', '/hook/slack', [], [], '', 'msgpit-status=503&keep=1&msgpit-delay=2'),
        );

        self::assertSame(503, $received?->response->status);
        self::assertSame(2, $received->delay);
        self::assertSame('http://web/slack?keep=1', $received->forward?->url);
        self::assertSame('keep=1', $this->storage->all()[0]->meta['query']);
        self::assertSame(true, $this->overridden());
        self::assertStringStartsWith("POST /hook/slack?keep=1 HTTP/1.1\n", (string) $this->storage->rawRequest($this->storage->all()[0]->id));
    }

    public function testAnInvalidOverrideIsNotReportedAsOne(): void
    {
        $this->receiver()->handle(new Request('POST', '/hook/slack', [], [], '', 'msgpit-status=abc&msgpit-delay=999'));

        self::assertSame(false, $this->overridden());
    }

    public function testAnOverrideOutOfRangeIsIgnored(): void
    {
        $received = $this->receiver()->handle(new Request('POST', '/hook/slack', [], [], '', 'msgpit-status=42&msgpit-delay=999'));

        self::assertSame(200, $received?->response->status);
        self::assertSame(0, $received->delay);
    }

    public function testAPreflightIsAnsweredButNotStoredWhenCorsIsOn(): void
    {
        $this->storage->saveHookSettings('browser', new Settings(cors: true));

        $received = $this->receiver()->handle(new Request('OPTIONS', '/hook/browser'));

        self::assertSame(204, $received?->response->status);
        self::assertSame([], $this->storage->all());
    }

    public function testForwardsWithTheOriginalHeadersAndThePathAppended(): void
    {
        $this->storage->saveHookSettings('mollie', new Settings(forwardUrl: 'http://web/webhooks/mollie/'));

        $received = $this->receiver()->handle(new Request(
            'POST',
            '/hook/mollie/extra',
            ['host' => 'abc.ngrok.app', 'authorization' => 'Bearer live_secretsecret', 'content-length' => '5', 'content-type' => 'text/plain'],
            [],
            'hello',
            '',
            '10.0.0.1',
        ));

        $forward = $received?->forward;

        self::assertNotNull($forward);
        self::assertSame('POST', $forward->method);
        self::assertSame('http://web/webhooks/mollie/extra', $forward->url);
        self::assertSame('hello', $forward->body);
        // The live request still has its secrets: only the stored copy is masked.
        self::assertSame('Bearer live_secretsecret', $forward->headers['Authorization']);
        self::assertSame('10.0.0.1', $forward->headers['X-Forwarded-For']);
        self::assertSame('abc.ngrok.app', $forward->headers['X-Forwarded-Host']);
        self::assertArrayNotHasKey('Host', $forward->headers);
        self::assertArrayNotHasKey('Content-Length', $forward->headers);
    }

    public function testThePathGoesBeforeTheQueryOfTheForwardUrl(): void
    {
        $this->storage->saveHookSettings('mollie', new Settings(forwardUrl: 'http://web/index.php?q=hooks#top'));

        $received = $this->receiver()->handle(new Request('POST', '/hook/mollie/paid', [], [], '', 'x=1'));

        self::assertSame('http://web/index.php/paid?q=hooks&x=1', $received?->forward?->url);
    }

    public function testBehindAProxyTheChainGrowsAndTheSenderIsTheFirstAddress(): void
    {
        $this->storage->saveHookSettings('mollie', new Settings(forwardUrl: 'http://web/mollie'));

        $received = $this->receiver()->handle(new Request(
            'POST', '/hook/mollie', ['x-forwarded-for' => '203.0.113.7, 10.0.0.2'], [], '', '', '172.18.0.2',
        ));

        self::assertSame('203.0.113.7, 10.0.0.2, 172.18.0.2', $received?->forward?->headers['X-Forwarded-For']);
        self::assertSame('203.0.113.7', $this->storage->all()[0]->from);
    }

    public function testSettingsWinOverTheEnvironment(): void
    {
        $this->storage->saveHookSettings('my-hook', new Settings(forwardUrl: 'http://web/from-settings'));

        $received = $this->receiver(['MSGPIT_HOOK_MY_HOOK_FORWARD' => 'http://web/from-env'])->handle(new Request('POST', '/hook/my-hook'));

        self::assertSame('http://web/from-settings', $received?->forward?->url);
    }

    public function testStoresTheFilesOfAMultipartPost(): void
    {
        $body = "--XyZ\r\nContent-Disposition: form-data; name=\"event\"\r\n\r\nupload\r\n"
            . "--XyZ\r\nContent-Disposition: form-data; name=\"file\"; filename=\"a.bin\"\r\nContent-Type: application/octet-stream\r\n\r\n\x00\r\n\x01\r\n"
            . "--XyZ--\r\n";

        $this->receiver()->handle(new Request('POST', '/hook/forms', ['content-type' => 'multipart/form-data; boundary=XyZ'], [], $body));

        $message = $this->storage->all()[0];
        $parts = $this->storage->parts($message->id);

        self::assertSame('event=upload&file=[a.bin]', $message->body);
        self::assertSame([
            ['name' => 'event', 'value' => 'upload'],
            ['name' => 'file', 'filename' => 'a.bin', 'contentType' => 'application/octet-stream', 'size' => 4],
        ], $message->meta['form']);
        self::assertCount(1, $parts);
        self::assertSame("\x00\r\n\x01", $this->storage->part($message->id, $parts[0]['id'])['content'] ?? null);
    }

    public function testReadsAnUrlencodedFormWithoutRenamingFields(): void
    {
        $this->receiver()->handle(new Request('POST', '/hook/forms', ['content-type' => 'application/x-www-form-urlencoded'], [], 'a.b=1&a.b=2&c=h%C3%A9'));

        self::assertSame([
            ['name' => 'a.b', 'value' => '1'],
            ['name' => 'a.b', 'value' => '2'],
            ['name' => 'c', 'value' => 'hé'],
        ], $this->storage->all()[0]->meta['form']);
    }

    public function testABinaryBodyIsDescribedRatherThanShown(): void
    {
        $this->receiver()->handle(new Request('POST', '/hook/bin', [], [], "\xff\xfe\x00"));

        self::assertSame('(binary, 3 bytes)', $this->storage->all()[0]->body);
    }

    public function testSignature(): void
    {
        $signature = new Signature('X-Hub-Signature-256', 'secret', 'sha256', 'hex', 'sha256=');
        $expected = 'sha256=' . hash_hmac('sha256', 'body', 'secret');

        self::assertSame('valid', $signature->verify(['x-hub-signature-256' => strtoupper($expected)], 'body')['status']);
        self::assertSame('invalid', $signature->verify(['x-hub-signature-256' => $expected], 'other')['status']);
        self::assertSame('missing', $signature->verify([], 'body')['status']);

        $base64 = new Signature('X-Shopify-Hmac-Sha256', 'secret', 'sha256', 'base64');

        self::assertSame(base64_encode(hash_hmac('sha256', 'body', 'secret', true)), $base64->expected('body'));
    }
}
