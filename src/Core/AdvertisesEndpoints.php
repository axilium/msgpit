<?php

declare(strict_types=1);

namespace Msgpit\Core;

/**
 * A provider whose application needs more than a base url, such as a token endpoint that an SDK
 * reads from its own configuration. Listed per provider in GET /api/providers.
 */
interface AdvertisesEndpoints
{
    /** @return array<string, string> Key as it appears in the listing, mapped to a path after the prefix. */
    public function endpoints(): array;
}
