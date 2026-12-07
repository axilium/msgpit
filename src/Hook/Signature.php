<?php

declare(strict_types=1);

namespace Msgpit\Hook;

/**
 * A generic HMAC over the raw body, which is what GitHub, Shopify, Mollie and most others send:
 * they differ only in the header, the hash, the encoding and an optional prefix.
 */
final readonly class Signature
{
    public const ALGORITHMS = ['sha1', 'sha256', 'sha512'];
    public const ENCODINGS = ['hex', 'base64'];

    public function __construct(
        public string $header,
        public string $secret,
        public string $algorithm = 'sha256',
        public string $encoding = 'hex',
        public string $prefix = '',
    ) {}

    public function expected(string $body): string
    {
        $digest = hash_hmac($this->algorithm, $body, $this->secret, true);

        return $this->prefix . ($this->encoding === 'base64' ? base64_encode($digest) : bin2hex($digest));
    }

    /**
     * @param array<string, string> $headers Lowercased names.
     * @return array{status: 'valid'|'invalid'|'missing', header: string, received: ?string, expected: string}
     */
    public function verify(array $headers, string $body): array
    {
        $received = $headers[strtolower($this->header)] ?? null;
        $expected = $this->expected($body);

        if ($received === null || trim($received) === '') {
            $status = 'missing';
        } else {
            // Hex is case-insensitive; base64 is not, so only hex is folded.
            $fold = fn (string $value): string => $this->encoding === 'hex' ? strtolower($value) : $value;
            $status = hash_equals($fold($expected), $fold(trim($received))) ? 'valid' : 'invalid';
        }

        return ['status' => $status, 'header' => $this->header, 'received' => $received, 'expected' => $expected];
    }
}
