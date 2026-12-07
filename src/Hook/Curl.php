<?php

declare(strict_types=1);

namespace Msgpit\Hook;

use Msgpit\Core\RawRequest;

/** A stored request as a curl command, to send it again by hand. */
final class Curl
{
    private const SKIPPED = ['host', 'content-length', 'connection', 'accept-encoding'];

    public static function fromRaw(RawRequest $raw): string
    {
        $host = $raw->headers['host'] ?? 'msgpit:8080';
        $scheme = strtolower($raw->headers['x-forwarded-proto'] ?? 'http') === 'https' ? 'https' : 'http';
        // The method is the sender's too, and a token may hold a backtick or a dollar sign.
        $lines = ['curl -X ' . self::quote($raw->method) . ' ' . self::quote("{$scheme}://{$host}{$raw->path}")];

        foreach ($raw->headers as $name => $value) {
            // Stored masked: asterisks would only fail, so the header is left out and the UI names it.
            if (!in_array($name, self::SKIPPED, true) && !RawRequest::isSecret($name)) {
                $lines[] = '-H ' . self::quote(ucwords($name, '-') . ': ' . $value);
            }
        }

        if ($raw->body !== '') {
            // A shell argument cannot carry every byte, and a mangled upload is worse than none.
            $lines[] = mb_check_encoding($raw->body, 'UTF-8') && !str_contains($raw->body, "\0")
                ? '--data-binary ' . self::quote($raw->body)
                : '--data-binary @body.bin  # binary body of ' . strlen($raw->body) . ' bytes, not included';
        }

        return implode(" \\\n  ", $lines);
    }

    /** escapeshellarg() drops non-ASCII bytes under the C locale, which is what the container runs. */
    private static function quote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }
}
