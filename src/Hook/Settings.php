<?php

declare(strict_types=1);

namespace Msgpit\Hook;

/** How one hook answers, where it forwards to, and how it checks a signature. */
final readonly class Settings
{
    /** Each waiting request holds one of the sixteen server workers. */
    public const MAX_DELAY = 30;

    public function __construct(
        public int $status = 200,
        public string $contentType = 'application/json',
        public string $body = '{}',
        public int $delay = 0,
        public bool $cors = false,
        public ?string $forwardUrl = null,
        public ?Signature $signature = null,
    ) {}

    /** @param array<string, mixed> $data As written by toArray(true); anything unreadable falls back to the default. */
    public static function fromArray(array $data): self
    {
        $default = new self();
        $signature = is_array($data['signature'] ?? null) ? $data['signature'] : null;

        return new self(
            status: is_int($data['status'] ?? null) ? $data['status'] : $default->status,
            contentType: is_string($data['contentType'] ?? null) ? $data['contentType'] : $default->contentType,
            body: is_string($data['body'] ?? null) ? $data['body'] : $default->body,
            delay: is_int($data['delay'] ?? null) ? $data['delay'] : $default->delay,
            cors: ($data['cors'] ?? false) === true,
            forwardUrl: is_string($data['forwardUrl'] ?? null) ? $data['forwardUrl'] : null,
            signature: $signature === null ? null : new Signature(
                header: is_string($signature['header'] ?? null) ? $signature['header'] : '',
                secret: is_string($signature['secret'] ?? null) ? $signature['secret'] : '',
                algorithm: is_string($signature['algorithm'] ?? null) ? $signature['algorithm'] : 'sha256',
                encoding: is_string($signature['encoding'] ?? null) ? $signature['encoding'] : 'hex',
                prefix: is_string($signature['prefix'] ?? null) ? $signature['prefix'] : '',
            ),
        );
    }

    /**
     * Reads what the UI sends. A signature secret left out keeps the stored one, so the form never
     * has to show it to be able to save.
     *
     * @param array<string, mixed> $input
     * @return self|string the settings, or what is wrong with the input
     */
    public static function fromInput(array $input, self $current): self|string
    {
        $status = $input['status'] ?? 200;
        $delay = $input['delay'] ?? 0;
        $forwardUrl = trim(is_string($input['forwardUrl'] ?? null) ? $input['forwardUrl'] : '');

        if (!is_int($status) || $status < 100 || $status > 599) {
            return 'Status must be a number between 100 and 599.';
        }

        if (!is_int($delay) || $delay < 0 || $delay > self::MAX_DELAY) {
            return 'Delay must be between 0 and ' . self::MAX_DELAY . ' seconds.';
        }

        if ($forwardUrl !== '' && preg_match('#^https?://[^/\s]+#i', $forwardUrl) !== 1) {
            return 'Forward to an http or https url.';
        }

        $signature = null;

        if (is_array($input['signature'] ?? null)) {
            $signature = self::signatureFromInput($input['signature'], $current->signature);

            if (is_string($signature)) {
                return $signature;
            }
        }

        return new self(
            status: $status,
            contentType: is_string($input['contentType'] ?? null) && trim($input['contentType']) !== ''
                ? trim($input['contentType'])
                : 'text/plain',
            body: is_string($input['body'] ?? null) ? $input['body'] : '',
            delay: $delay,
            cors: ($input['cors'] ?? false) === true,
            forwardUrl: $forwardUrl === '' ? null : $forwardUrl,
            signature: $signature,
        );
    }

    /** @param array<mixed> $input */
    private static function signatureFromInput(array $input, ?Signature $current): Signature|string
    {
        $header = trim(is_string($input['header'] ?? null) ? $input['header'] : '');
        $algorithm = $input['algorithm'] ?? 'sha256';
        $encoding = $input['encoding'] ?? 'hex';
        $secret = is_string($input['secret'] ?? null) ? $input['secret'] : ($current->secret ?? '');

        if (preg_match('/^[A-Za-z0-9-]+$/', $header) !== 1) {
            return 'Name the header that carries the signature.';
        }

        if (!in_array($algorithm, Signature::ALGORITHMS, true)) {
            return 'Algorithm must be one of ' . implode(', ', Signature::ALGORITHMS) . '.';
        }

        if (!in_array($encoding, Signature::ENCODINGS, true)) {
            return 'Encoding must be hex or base64.';
        }

        if ($secret === '') {
            return 'A signature check needs the secret.';
        }

        return new Signature(
            header: $header,
            secret: $secret,
            algorithm: $algorithm,
            encoding: $encoding,
            prefix: is_string($input['prefix'] ?? null) ? $input['prefix'] : '',
        );
    }

    /** @return array<string, mixed> Without the secret unless asked for: only storage needs it. */
    public function toArray(bool $withSecret = false): array
    {
        $signature = $this->signature === null ? null : [
            'header' => $this->signature->header,
            'algorithm' => $this->signature->algorithm,
            'encoding' => $this->signature->encoding,
            'prefix' => $this->signature->prefix,
        ] + ($withSecret ? ['secret' => $this->signature->secret] : ['secretSet' => true]);

        return [
            'status' => $this->status,
            'contentType' => $this->contentType,
            'body' => $this->body,
            'delay' => $this->delay,
            'cors' => $this->cors,
            'forwardUrl' => $this->forwardUrl,
            'signature' => $signature,
        ];
    }
}
