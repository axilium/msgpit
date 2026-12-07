<?php

declare(strict_types=1);

namespace Msgpit\Provider\MessageBird;

use Msgpit\Core\Capture;
use Msgpit\Core\Channel;
use Msgpit\Core\DeliveryStatus;
use Msgpit\Core\Encoding;
use Msgpit\Core\Message;
use Msgpit\Core\Provider;
use Msgpit\Core\Route;
use Msgpit\Core\Scenario;
use Msgpit\Core\SupportsDeliveryReports;
use Msgpit\Core\SupportsErrorScenarios;
use Msgpit\Core\Uuid;
use Msgpit\Http\OutgoingRequest;
use Msgpit\Http\Request;
use Msgpit\Http\Response;

/**
 * The legacy MessageBird REST API (rest.messagebird.com). Quirks mirrored here: auth is
 * "Authorization: AccessKey", a send accepts JSON and form bodies alike, one request is one
 * message object however many recipients it has, recipients come back as integers, and status
 * reports are GET requests that are only sent when the message carried a reference.
 */
final class MessageBirdProvider implements Provider, SupportsDeliveryReports, SupportsErrorScenarios
{
    private const API = 'https://rest.messagebird.com';
    private const RECIPIENT = '/^\+?\d{5,16}$/';

    public function id(): string
    {
        return 'messagebird';
    }

    public function channels(): array
    {
        return [Channel::Sms];
    }

    public function routes(): array
    {
        return [
            new Route('POST', '/messages', $this->send(...)),
            new Route('GET', '/balance', $this->balance(...)),
        ];
    }

    /** @param array<string, string> $params */
    private function send(Request $request, array $params): Capture
    {
        if (!self::isAuthenticated($request)) {
            return new Capture([], self::unauthorized());
        }

        $payload = self::payload($request);

        foreach (['originator', 'body'] as $field) {
            if (!is_scalar($payload[$field] ?? null) || trim((string) $payload[$field]) === '') {
                return new Capture([], self::error(9, "{$field} is required", $field, 422));
            }
        }

        $recipients = self::recipients($payload['recipients'] ?? null);

        if ($recipients === []) {
            return new Capture([], self::error(9, 'recipients is required', 'recipients', 422));
        }

        foreach ($recipients as $recipient) {
            if (preg_match(self::RECIPIENT, $recipient) !== 1) {
                return new Capture([], self::invalidRecipient());
            }
        }

        $id = bin2hex(random_bytes(16));
        $batchId = Uuid::v4();
        $originator = (string) $payload['originator'];
        $body = (string) $payload['body'];
        $meta = self::meta($payload);
        $messages = array_map(static fn (string $recipient): Message => Message::create(
            batchId: $batchId,
            provider: 'messagebird',
            channel: Channel::Sms,
            to: $recipient,
            body: $body,
            from: $originator,
            providerRef: $id,
            meta: $meta,
        ), $recipients);

        return new Capture($messages, Response::json(self::messageObject($id, $payload, $messages), 201));
    }

    /** @param array<string, string> $params */
    private function balance(Request $request, array $params): Capture
    {
        if (!self::isAuthenticated($request)) {
            return new Capture([], self::unauthorized());
        }

        return new Capture([], Response::json(['payment' => 'prepaid', 'type' => 'euros', 'amount' => 103]));
    }

    /** Shape check only: the key itself is never looked at. */
    private static function isAuthenticated(Request $request): bool
    {
        return preg_match('/^AccessKey\s+\S+/i', $request->header('Authorization') ?? '') === 1;
    }

    /**
     * The SDK sends JSON; plain HTTP clients post a form, which the docs use in every example.
     *
     * @return array<mixed>
     */
    private static function payload(Request $request): array
    {
        $isJson = str_contains(strtolower($request->header('Content-Type') ?? ''), 'json')
            || str_starts_with(ltrim($request->body), '{');

        if ($isJson) {
            return $request->json();
        }

        parse_str($request->body, $form);

        return $form;
    }

    /**
     * An array, a single number or a comma separated string, with numbers as strings or as
     * integers in JSON.
     *
     * @return list<string>
     */
    private static function recipients(mixed $value): array
    {
        $values = match (true) {
            is_array($value) => $value,
            is_int($value) => [$value],
            is_string($value) => explode(',', $value),
            default => [],
        };

        $recipients = [];

        foreach ($values as $recipient) {
            if (is_int($recipient) || is_string($recipient)) {
                $recipients[] = trim((string) $recipient);
            }
        }

        return array_values(array_filter($recipients, static fn (string $recipient): bool => $recipient !== ''));
    }

    /**
     * @param array<mixed> $payload
     * @return array<string, mixed>
     */
    private static function meta(array $payload): array
    {
        $meta = [];

        foreach (['reference', 'reportUrl', 'datacoding', 'type', 'mclass', 'validity', 'gateway', 'scheduledDatetime'] as $field) {
            $value = $payload[$field] ?? null;

            if (is_scalar($value) && $value !== '') {
                $meta[$field] = $value;
            }
        }

        if (is_array($payload['typeDetails'] ?? null) && $payload['typeDetails'] !== []) {
            $meta['typeDetails'] = $payload['typeDetails'];
        }

        return $meta;
    }

    /**
     * @param array<mixed> $payload
     * @param list<Message> $messages
     * @return array<string, mixed>
     */
    private static function messageObject(string $id, array $payload, array $messages): array
    {
        $now = gmdate('Y-m-d\TH:i:sP');
        $scheduled = self::scalarOrNull($payload['scheduledDatetime'] ?? null);
        $status = $scheduled === null ? 'sent' : 'scheduled';

        return [
            'id' => $id,
            'href' => self::API . '/messages/' . $id,
            'direction' => 'mt',
            'type' => self::scalarOrNull($payload['type'] ?? null) ?? 'sms',
            'originator' => $messages[0]->from,
            'body' => $messages[0]->body,
            'reference' => self::scalarOrNull($payload['reference'] ?? null),
            'validity' => self::intOrNull($payload['validity'] ?? null),
            'gateway' => self::intOrNull($payload['gateway'] ?? null),
            'typeDetails' => is_array($payload['typeDetails'] ?? null) && $payload['typeDetails'] !== []
                ? $payload['typeDetails']
                : new \stdClass(),
            'datacoding' => self::datacoding($payload['datacoding'] ?? null, $messages[0]),
            'mclass' => self::intOrNull($payload['mclass'] ?? null) ?? 1,
            'scheduledDatetime' => $scheduled,
            'createdDatetime' => $now,
            'recipients' => [
                'totalCount' => count($messages),
                'totalSentCount' => $status === 'sent' ? count($messages) : 0,
                'totalDeliveredCount' => 0,
                'totalDeliveryFailedCount' => 0,
                'items' => array_map(static fn (Message $message): array => [
                    // An integer on the wire, which is how the SDK and the docs show it.
                    'recipient' => (int) ltrim($message->to, '+'),
                    'status' => $status,
                    'statusDatetime' => $now,
                    'messagePartCount' => $message->segmentInfo->segments ?? 1,
                ], $messages),
            ],
        ];
    }

    /** "auto" is resolved by MessageBird, so the response says which one it picked. */
    private static function datacoding(mixed $requested, Message $message): string
    {
        if ($requested === 'plain' || $requested === 'unicode') {
            return $requested;
        }

        if ($requested === 'auto') {
            return $message->segmentInfo?->encoding === Encoding::Ucs2 ? 'unicode' : 'plain';
        }

        return 'plain';
    }

    private static function scalarOrNull(mixed $value): ?string
    {
        return is_scalar($value) && $value !== '' ? (string) $value : null;
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    public function deliveryReport(Message $message, DeliveryStatus $status): ?OutgoingRequest
    {
        $reference = $message->meta['reference'] ?? null;
        $url = self::callbackUrl($message);

        // MessageBird only reports on messages that carried a reference, whatever the url.
        if (!is_scalar($reference) || $url === null) {
            return null;
        }

        $delivered = $status === DeliveryStatus::Delivered;
        $segmentInfo = $message->segmentInfo;
        $query = http_build_query([
            'id' => $message->providerRef,
            'reference' => (string) $reference,
            'recipient' => ltrim($message->to, '+'),
            'status' => $delivered ? 'delivered' : 'delivery_failed',
            'statusReason' => $delivered ? 'successfully delivered' : 'generic delivery failure',
            'statusDatetime' => gmdate('Y-m-d\TH:i:sP'),
            'datacoding' => $segmentInfo?->encoding === Encoding::Ucs2 ? 'unicode' : 'plain',
            'mccmnc' => '20408',
            'messageLength' => $segmentInfo->characters ?? mb_strlen($message->body),
            'messagePartCount' => $segmentInfo->segments ?? 1,
            'ported' => 0,
            'price' => ['amount' => 0.075, 'currency' => 'EUR'],
        ], '', '&', PHP_QUERY_RFC3986);

        $headers = [];
        $authentication = self::authenticationHeader();

        if ($authentication !== null) {
            [$name, $value] = $authentication;
            $headers[$name] = $value;
        }

        return new OutgoingRequest(
            method: 'GET',
            url: $url . (str_contains($url, '?') ? '&' : '?') . $query,
            headers: $headers,
        );
    }

    /** The reportUrl of the message wins over the account-wide one, as it does at MessageBird. */
    private static function callbackUrl(Message $message): ?string
    {
        $reportUrl = $message->meta['reportUrl'] ?? null;

        if (is_string($reportUrl) && $reportUrl !== '') {
            return $reportUrl;
        }

        $url = getenv('MSGPIT_MESSAGEBIRD_DLR_URL');

        return is_string($url) && $url !== '' ? $url : null;
    }

    /** @return array{0: string, 1: string}|null */
    private static function authenticationHeader(): ?array
    {
        $name = getenv('MSGPIT_MESSAGEBIRD_DLR_HEADER');
        $value = getenv('MSGPIT_MESSAGEBIRD_DLR_SECRET');

        if (!is_string($name) || $name === '' || !is_string($value) || $value === '') {
            return null;
        }

        return [$name, $value];
    }

    public function errorResponse(Scenario $scenario): Response
    {
        return match ($scenario) {
            Scenario::InvalidNumber => self::invalidRecipient(),
            Scenario::Unauthorized => self::unauthorized(),
            // The docs give the 429 but no body for it; the envelope is kept so the SDK can read it.
            Scenario::RateLimited => self::error(21, 'Rate Limited. Reduce the number of requests', null, 429),
            Scenario::ServerError => self::error(99, 'Internal error', null, 500),
        };
    }

    private static function invalidRecipient(): Response
    {
        return self::error(10, 'no (correct) recipients found', 'recipient', 422);
    }

    private static function unauthorized(): Response
    {
        return self::error(2, 'Request not allowed (incorrect access_key)', 'access_key', 401);
    }

    private static function error(int $code, string $description, ?string $parameter, int $status): Response
    {
        return new Response(
            $status,
            json_encode(
                ['errors' => [['code' => $code, 'description' => $description, 'parameter' => $parameter]]],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
            ),
            ['Content-Type' => 'application/json'],
        );
    }
}
