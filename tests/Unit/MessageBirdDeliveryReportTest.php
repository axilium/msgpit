<?php

declare(strict_types=1);

namespace Msgpit\Tests\Unit;

use Msgpit\Core\Channel;
use Msgpit\Core\DeliveryStatus;
use Msgpit\Core\Message;
use Msgpit\Http\OutgoingRequest;
use Msgpit\Provider\MessageBird\MessageBirdProvider;
use PHPUnit\Framework\TestCase;

final class MessageBirdDeliveryReportTest extends TestCase
{
    /** @var list<string> */
    private array $set = [];

    protected function tearDown(): void
    {
        foreach ($this->set as $name) {
            putenv($name);
        }

        $this->set = [];
    }

    private function env(string $name, string $value): void
    {
        putenv("{$name}={$value}");
        $this->set[] = $name;
    }

    /** @param array<string, mixed> $meta */
    private function message(array $meta = ['reference' => 'booking-4821'], string $body = 'Your code is 123456'): Message
    {
        return Message::create(
            batchId: '80997ed3-aefb-4815-b0cb-37b2e2367845',
            provider: 'messagebird',
            channel: Channel::Sms,
            to: '+31612345678',
            body: $body,
            from: 'Acme',
            providerRef: 'e8077d803532c0b5937c639b60216938',
            meta: $meta,
        );
    }

    private function report(Message $message, DeliveryStatus $status = DeliveryStatus::Delivered): OutgoingRequest
    {
        $callback = (new MessageBirdProvider())->deliveryReport($message, $status);

        self::assertNotNull($callback);

        return $callback;
    }

    /** @return array<mixed> */
    private function query(OutgoingRequest $callback): array
    {
        parse_str((string) parse_url($callback->url, PHP_URL_QUERY), $query);

        return $query;
    }

    public function testItIsAGetToTheReportUrlOfTheMessage(): void
    {
        $this->env('MSGPIT_MESSAGEBIRD_DLR_URL', 'http://web/account-wide.php');

        $callback = $this->report($this->message(['reference' => 'booking-4821', 'reportUrl' => 'http://web/sms-status.php']));

        self::assertSame('GET', $callback->method);
        self::assertStringStartsWith('http://web/sms-status.php?', $callback->url);
        self::assertSame('', $callback->body);
    }

    public function testWithoutAReportUrlItFallsBackToTheEnvironment(): void
    {
        $this->env('MSGPIT_MESSAGEBIRD_DLR_URL', 'http://web/sms-status.php?token=abc');

        $callback = $this->report($this->message());

        self::assertStringStartsWith('http://web/sms-status.php?token=abc&id=', $callback->url);
    }

    public function testWithoutAnyUrlThereIsNothingToSend(): void
    {
        putenv('MSGPIT_MESSAGEBIRD_DLR_URL');

        self::assertNull((new MessageBirdProvider())->deliveryReport($this->message(), DeliveryStatus::Delivered));
    }

    /** MessageBird sends no status report for a message without a reference, and neither do we. */
    public function testWithoutAReferenceThereIsNothingToSend(): void
    {
        $message = $this->message(['reportUrl' => 'http://web/sms-status.php']);

        self::assertNull((new MessageBirdProvider())->deliveryReport($message, DeliveryStatus::Delivered));
    }

    public function testTheQueryCarriesWhatMessageBirdSends(): void
    {
        $this->env('MSGPIT_MESSAGEBIRD_DLR_URL', 'http://web/sms-status.php');

        $query = $this->query($this->report($this->message()));

        self::assertSame('e8077d803532c0b5937c639b60216938', $query['id']);
        self::assertSame('booking-4821', $query['reference']);
        self::assertSame('31612345678', $query['recipient'], 'MessageBird drops the leading plus');
        self::assertSame('delivered', $query['status']);
        self::assertSame('successfully delivered', $query['statusReason']);
        self::assertIsString($query['statusDatetime']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $query['statusDatetime']);
        self::assertSame('plain', $query['datacoding']);
        self::assertSame('19', $query['messageLength']);
        self::assertSame('1', $query['messagePartCount']);
        self::assertSame(['amount' => '0.075', 'currency' => 'EUR'], $query['price']);
    }

    public function testSpacesAreEncodedAsPercentTwenty(): void
    {
        $this->env('MSGPIT_MESSAGEBIRD_DLR_URL', 'http://web/sms-status.php');

        self::assertStringContainsString('statusReason=successfully%20delivered', $this->report($this->message())->url);
    }

    public function testAFailureIsDeliveryFailed(): void
    {
        $this->env('MSGPIT_MESSAGEBIRD_DLR_URL', 'http://web/sms-status.php');

        $query = $this->query($this->report($this->message(), DeliveryStatus::Failed));

        self::assertSame('delivery_failed', $query['status']);
        self::assertSame('generic delivery failure', $query['statusReason']);
    }

    public function testAUnicodeMessageReportsItsParts(): void
    {
        $this->env('MSGPIT_MESSAGEBIRD_DLR_URL', 'http://web/sms-status.php');

        $query = $this->query($this->report($this->message(body: str_repeat('👋', 40))));

        self::assertSame('unicode', $query['datacoding']);
        self::assertSame('2', $query['messagePartCount']);
    }

    public function testTheAuthenticationHeaderNeedsBothVariables(): void
    {
        $this->env('MSGPIT_MESSAGEBIRD_DLR_URL', 'http://web/sms-status.php');
        $this->env('MSGPIT_MESSAGEBIRD_DLR_HEADER', 'X-Status-Secret');

        self::assertSame([], $this->report($this->message())->headers);

        $this->env('MSGPIT_MESSAGEBIRD_DLR_SECRET', 's3cret');

        self::assertSame(['X-Status-Secret' => 's3cret'], $this->report($this->message())->headers);
    }
}
