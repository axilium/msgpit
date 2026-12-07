<?php

declare(strict_types=1);

namespace Msgpit\Hook;

use Msgpit\Http\OutgoingRequest;
use Msgpit\Http\Response;

/** What the front controller does with a captured hook: wait, answer, then forward. */
final readonly class Received
{
    public function __construct(
        public Response $response,
        public int $delay = 0,
        public ?string $messageId = null,
        public ?OutgoingRequest $forward = null,
    ) {}
}
