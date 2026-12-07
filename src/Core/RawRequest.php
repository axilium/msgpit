<?php

declare(strict_types=1);

namespace Msgpit\Core;

use Msgpit\Http\Request;

final readonly class RawRequest
{
    private const SECRET_HEADERS = [
        'authorization',
        'x-api-key',
        'api-key',
        'proxy-authorization',
        'cookie',
    ];

    /** @param array<string, string> $headers */
    public function __construct(
        public string $method,
        public string $path,
        public array $headers,
        public string $body,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $headers = [];

        foreach ($request->headers as $name => $value) {
            $headers[$name] = self::isSecret($name) ? self::mask($value) : $value;
        }

        $target = $request->rawQuery === '' ? $request->path : "{$request->path}?{$request->rawQuery}";

        return new self($request->method, $target, $headers, $request->body);
    }

    public static function isSecret(string $header): bool
    {
        return in_array(strtolower($header), self::SECRET_HEADERS, true);
    }

    /** The reverse of toText(), for a request that has to be sent again. */
    public static function fromText(string $text): self
    {
        [$head, $body] = array_pad(explode("\n\n", $text, 2), 2, '');
        $lines = explode("\n", $head);
        [$method, $target] = array_pad(explode(' ', (string) array_shift($lines), 3), 2, '');
        $headers = [];

        foreach ($lines as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $headers[strtolower(trim($name))] = ltrim($value);
        }

        return new self($method, $target, $headers, $body);
    }

    /** Keeps enough to recognise a key, not enough to use it. */
    private static function mask(string $value): string
    {
        if (strlen($value) <= 8) {
            return str_repeat('*', strlen($value));
        }

        return substr($value, 0, 4) . str_repeat('*', strlen($value) - 8) . substr($value, -4);
    }

    /**
     * The message on its own, without the line naming how it arrived. For mail that is the whole
     * thing: headers and all, exactly as the sender wrote it.
     */
    public static function messageFrom(string $rendered): string
    {
        $position = strpos($rendered, "\n\n");

        return $position === false ? $rendered : substr($rendered, $position + 2);
    }

    /** Rendered as a raw HTTP request, which is what a developer recognises. */
    public function toText(): string
    {
        $lines = ["{$this->method} {$this->path} HTTP/1.1"];

        foreach ($this->headers as $name => $value) {
            $lines[] = ucwords($name, '-') . ": {$value}";
        }

        return implode("\n", $lines) . "\n\n" . $this->body;
    }
}
