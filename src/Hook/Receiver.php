<?php

declare(strict_types=1);

namespace Msgpit\Hook;

use Msgpit\Core\Channel;
use Msgpit\Core\Message;
use Msgpit\Core\RawRequest;
use Msgpit\Core\Storage;
use Msgpit\Core\Uuid;
use Msgpit\Http\OutgoingRequest;
use Msgpit\Http\Request;
use Msgpit\Http\Response;

/**
 * Catches anything sent to /hook/<name>/..., whatever the method, path or body. Core rather than a
 * provider: a provider mirrors one API, and a hook accepts whatever arrives.
 */
final readonly class Receiver
{
    public const PREFIX = '/hook';
    public const NAME_PATTERN = '[A-Za-z0-9_-]{1,64}';

    /** Read off the query so a test can ask for a failure without touching the hook's settings. */
    private const OVERRIDES = ['msgpit-status', 'msgpit-delay'];

    /** Belong to one connection, or describe a body we are about to send again ourselves. */
    private const HOP_BY_HOP = ['host', 'connection', 'content-length', 'transfer-encoding', 'keep-alive', 'expect', 'accept-encoding', 'upgrade', 'te'];

    /** @param \Closure(string): ?string $environment */
    public function __construct(
        private Storage $storage,
        private ?\Closure $environment = null,
    ) {}

    public function handle(Request $request): ?Received
    {
        if ($request->path !== self::PREFIX && !str_starts_with($request->path, self::PREFIX . '/')) {
            return null;
        }

        if (preg_match('#^' . self::PREFIX . '/(' . self::NAME_PATTERN . ')(/.*)?$#', $request->path, $matches) !== 1) {
            return new Received(Response::json(['error' => 'Name the hook: /hook/<name>, using letters, digits, - and _.'], 404));
        }

        $name = $matches[1];
        $path = ($matches[2] ?? '') === '' ? '/' : $matches[2];
        $settings = $this->storage->hookSettings($name);
        [$query, $overrides] = self::splitQuery($request->rawQuery);

        $statusOverride = self::between($overrides['msgpit-status'] ?? null, 100, 599);
        $delayOverride = self::between($overrides['msgpit-delay'] ?? null, 0, Settings::MAX_DELAY);
        $status = $statusOverride ?? $settings->status;
        $delay = $delayOverride ?? $settings->delay;
        $cors = $settings->cors ? [
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => '*',
            'Access-Control-Allow-Headers' => '*',
            'Access-Control-Expose-Headers' => '*',
        ] : [];

        // A preflight is the browser asking permission, not the hook being called.
        if ($cors !== [] && $request->method === 'OPTIONS') {
            return new Received(new Response(204, '', $cors));
        }

        $form = FormData::parse($request->header('content-type'), $request->body);

        $message = Message::create(
            batchId: Uuid::v4(),
            provider: 'hook',
            channel: Channel::Webhook,
            to: $name,
            body: self::preview($request->body, $form),
            from: self::origin($request),
            meta: array_filter([
                'method' => $request->method,
                'path' => $path,
                'query' => $query,
                'contentType' => $request->header('content-type'),
                'size' => strlen($request->body),
                'form' => $form?->fields,
                'response' => ['status' => $status, 'delay' => $delay, 'overridden' => $statusOverride !== null || $delayOverride !== null],
            ], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []),
        );

        // Without our own parameters, so Raw, curl and a replay show what the app is sent.
        $stored = new Request($request->method, $request->path, $request->headers, $request->query, $request->body, $query, $request->remoteAddress);
        $this->storage->store([$message], RawRequest::fromRequest($stored));
        $this->storage->storeParts($message->id, $form->files ?? []);

        $response = new Response($status, $settings->body, $cors + [
            'Content-Type' => $settings->contentType,
            // Lets the sender finish reading while we go on to forward it.
            'Content-Length' => (string) strlen($settings->body),
        ]);

        $forward = $this->forward($name, $settings, $request->method, $path, $query, $request->headers, $request->body, $request->remoteAddress);

        return new Received($response, $delay, $message->id, $forward);
    }

    /**
     * The request as it should reach the app, or null when this hook does not forward. Used for the
     * live request and for a replay, which has only the stored headers.
     *
     * @param array<string, string> $headers Lowercased names.
     */
    public function forward(
        string $name,
        Settings $settings,
        string $method,
        string $path,
        string $query,
        array $headers,
        string $body,
        ?string $remoteAddress = null,
    ): ?OutgoingRequest {
        $url = $settings->forwardUrl ?? $this->forwardUrlFromEnvironment($name);

        if ($url === null) {
            return null;
        }

        $outgoing = [];

        foreach ($headers as $header => $value) {
            if (!in_array($header, self::HOP_BY_HOP, true)) {
                $outgoing[ucwords($header, '-')] = $value;
            }
        }

        // Behind a proxy the peer is the proxy, so it joins the chain rather than replacing it.
        if ($remoteAddress !== null) {
            $chain = $headers['x-forwarded-for'] ?? '';
            $outgoing['X-Forwarded-For'] = $chain === '' ? $remoteAddress : "{$chain}, {$remoteAddress}";
        }

        if (isset($headers['host'])) {
            $outgoing['X-Forwarded-Host'] = $headers['host'];
        }

        return new OutgoingRequest($method, self::target($url, $path, $query), $outgoing, $body);
    }

    /**
     * The path goes before the url's own query, and both queries are kept. A fragment is dropped:
     * it never reaches a server anyway.
     */
    private static function target(string $url, string $path, string $query): string
    {
        $url = explode('#', $url, 2)[0];
        [$base, $baseQuery] = array_pad(explode('?', $url, 2), 2, '');
        $merged = implode('&', array_filter([$baseQuery, $query], static fn (string $part): bool => $part !== ''));

        return rtrim($base, '/') . ($path === '/' ? '' : $path) . ($merged === '' ? '' : "?{$merged}");
    }

    /** The sender, not the Docksal proxy in front of us: the first address of the chain when there is one. */
    private static function origin(Request $request): ?string
    {
        $first = trim(explode(',', $request->header('x-forwarded-for') ?? '')[0]);

        return $first !== '' ? $first : $request->remoteAddress;
    }

    public function forwardUrlFromEnvironment(string $name): ?string
    {
        $variable = 'MSGPIT_HOOK_' . strtoupper(str_replace('-', '_', $name)) . '_FORWARD';
        $value = $this->environment === null ? getenv($variable) : ($this->environment)($variable);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Separates our own parameters from the sender's, keeping the sender's exactly as written.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private static function splitQuery(string $rawQuery): array
    {
        $kept = [];
        $overrides = [];

        foreach ($rawQuery === '' ? [] : explode('&', $rawQuery) as $pair) {
            $name = urldecode(explode('=', $pair, 2)[0]);

            if (in_array($name, self::OVERRIDES, true)) {
                $overrides[$name] = urldecode(explode('=', $pair, 2)[1] ?? '');
            } else {
                $kept[] = $pair;
            }
        }

        return [implode('&', $kept), $overrides];
    }

    private static function between(?string $value, int $min, int $max): ?int
    {
        if ($value === null || preg_match('/^\d+$/', $value) !== 1) {
            return null;
        }

        return (int) $value >= $min && (int) $value <= $max ? (int) $value : null;
    }

    /** One line for the list: the fields of a form, compact JSON, or the start of the text. */
    private static function preview(string $body, ?FormData $form): string
    {
        if ($form !== null) {
            $text = implode('&', array_map(
                static fn (array $field): string => $field['name'] . '=' . ($field['value'] ?? '[' . ($field['filename'] ?? '') . ']'),
                $form->fields,
            ));
        } else {
            $decoded = json_decode($body);
            $text = $decoded === null ? $body : (string) json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        if (!mb_check_encoding($text, 'UTF-8')) {
            return '(binary, ' . strlen($body) . ' bytes)';
        }

        $text = trim((string) preg_replace('/\s+/', ' ', $text));

        return mb_strlen($text) > 300 ? mb_substr($text, 0, 300) . '…' : $text;
    }
}
