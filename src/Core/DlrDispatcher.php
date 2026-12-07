<?php

declare(strict_types=1);

namespace Msgpit\Core;

use Msgpit\Http\OutgoingRequest;

/**
 * Sends delivery-report callbacks and forwards captured webhooks to the app: the outbound HTTP
 * msgpit makes on its own, next to the link check a person asks for.
 * Uses streams rather than ext-curl so the image needs no extra extensions.
 */
final readonly class DlrDispatcher
{
    public function __construct(
        private Storage $storage,
        private int $timeout = 5,
    ) {}

    public function dispatch(Message|string $message, DeliveryStatus $status, ?OutgoingRequest $callback): void
    {
        $messageId = $message instanceof Message ? $message->id : $message;

        $this->storage->updateStatus($messageId, $status->toMessageStatus());

        if ($callback === null) {
            return;
        }

        [$responseStatus, $responseBody] = $this->send($callback);

        $this->storage->recordDeliveryReport(
            messageId: $messageId,
            status: $status,
            url: $callback->url,
            requestBody: $callback->body,
            responseStatus: $responseStatus,
            responseBody: $responseBody,
        );
    }

    /**
     * Forwards a captured webhook. The app's answer decides the status: a 2xx is delivered,
     * anything else, or no answer at all, failed.
     */
    public function relay(string $messageId, OutgoingRequest $request): void
    {
        [$responseStatus, $responseBody] = $this->send($request, followRedirects: false, failure: 'Forward could not be delivered.');
        $status = $responseStatus !== null && $responseStatus >= 200 && $responseStatus < 300
            ? DeliveryStatus::Delivered
            : DeliveryStatus::Failed;

        $this->storage->updateStatus($messageId, $status->toMessageStatus());
        $this->storage->recordDeliveryReport(
            messageId: $messageId,
            status: $status,
            url: $request->url,
            requestBody: $request->body,
            responseStatus: $responseStatus,
            responseBody: $responseBody,
        );
    }

    /** @return array{0: ?int, 1: ?string} */
    private function send(OutgoingRequest $request, bool $followRedirects = true, string $failure = 'Callback could not be delivered.'): array
    {
        $headers = '';

        foreach ($request->headers as $name => $value) {
            $headers .= "{$name}: {$value}\r\n";
        }

        $context = stream_context_create([
            'http' => [
                'method' => $request->method,
                'header' => $headers,
                'content' => $request->body,
                'timeout' => $this->timeout,
                'ignore_errors' => true,
                // A forwarded webhook that redirects is an answer worth seeing, not a hop to take.
                'follow_location' => $followRedirects ? 1 : 0,
            ],
        ]);

        $body = @file_get_contents($request->url, false, $context);

        if ($body === false) {
            return [null, $failure];
        }

        return [self::statusFromHeaders($http_response_header), $body];
    }

    /** @param array<int, string> $headers */
    private static function statusFromHeaders(array $headers): ?int
    {
        if (($headers[0] ?? null) === null) {
            return null;
        }

        preg_match('#HTTP/\S+\s+(\d{3})#', $headers[0], $matches);

        return isset($matches[1]) ? (int) $matches[1] : null;
    }
}
