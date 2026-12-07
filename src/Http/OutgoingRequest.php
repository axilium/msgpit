<?php

declare(strict_types=1);

namespace Msgpit\Http;

/** A request msgpit sends to the app: a delivery report, or a webhook it forwards. */
final readonly class OutgoingRequest
{
    /** @param array<string, string> $headers */
    public function __construct(
        public string $method,
        public string $url,
        public array $headers = [],
        public string $body = '',
    ) {}
}
