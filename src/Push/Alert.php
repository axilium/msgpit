<?php

declare(strict_types=1);

namespace Msgpit\Push;

/** What a notification shows on an iPhone: the text of Apple's aps.alert, resolved. */
final readonly class Alert
{
    public function __construct(
        public ?string $title = null,
        public ?string $subtitle = null,
        public ?string $body = null,
        public bool $localized = false,
    ) {}

    /**
     * Lays an aps.alert over what is already known, key by key. A string is the body alone, as on
     * the device. A localisation key stands in for text that is missing: the phone would look it up
     * in the app's strings, which we do not have, so the key is the most honest thing to show.
     */
    public function override(mixed $alert): self
    {
        if (is_string($alert)) {
            return new self($this->title, $this->subtitle, $alert, $this->localized);
        }

        if (!is_array($alert)) {
            return $this;
        }

        $localized = $this->localized;
        $pick = static function (string $key, string $locKey, ?string $current) use ($alert, &$localized): ?string {
            if (is_string($alert[$key] ?? null)) {
                return $alert[$key];
            }

            if (is_string($alert[$locKey] ?? null)) {
                $localized = true;

                return $alert[$locKey];
            }

            return $current;
        };

        $title = $pick('title', 'title-loc-key', $this->title);
        $subtitle = $pick('subtitle', 'subtitle-loc-key', $this->subtitle);
        $body = $pick('body', 'loc-key', $this->body);

        return new self($title, $subtitle, $body, $localized);
    }

    public function isEmpty(): bool
    {
        return ($this->title ?? '') === '' && ($this->subtitle ?? '') === '' && ($this->body ?? '') === '';
    }
}
