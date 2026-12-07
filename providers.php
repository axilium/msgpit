<?php

declare(strict_types=1);

use Msgpit\Provider\Apns\ApnsProvider;
use Msgpit\Provider\Fcm\FcmProvider;
use Msgpit\Provider\MessageBird\MessageBirdProvider;
use Msgpit\Provider\Spryng\SpryngProvider;

/** @return list<class-string> */

return [
    SpryngProvider::class,
    MessageBirdProvider::class,
    FcmProvider::class,
    ApnsProvider::class,
];
