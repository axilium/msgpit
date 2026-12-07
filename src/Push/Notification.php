<?php

declare(strict_types=1);

namespace Msgpit\Push;

/** One push as the device receives it, whichever provider carried it. Builds the stored meta. */
final readonly class Notification
{
    public const PAYLOAD_LIMIT = 4096;

    /**
     * @param array<string, mixed> $aps Apple's aps dictionary, for badge, sound and the rest.
     * @param array<string, mixed> $data Custom keys the app receives alongside.
     */
    public function __construct(
        public string $app,
        public Alert $alert,
        public array $aps,
        public array $data,
        public int $payloadSize,
        public int $payloadLimit = self::PAYLOAD_LIMIT,
        public ?string $image = null,
        public ?string $priority = null,
        public ?string $pushType = null,
        public ?string $collapseKey = null,
        public ?string $expiration = null,
        public ?string $topic = null,
        public ?string $ttl = null,
    ) {}

    public function body(): string
    {
        return $this->alert->body ?? '';
    }

    /** Nothing seen or heard: no text, no badge, no sound. A badge-only push still changes the icon. */
    public function silent(): bool
    {
        return $this->alert->isEmpty() && $this->badge() === null && $this->sound() === null;
    }

    private function badge(): ?int
    {
        return is_int($this->aps['badge'] ?? null) ? $this->aps['badge'] : null;
    }

    private function sound(): ?string
    {
        $sound = $this->aps['sound'] ?? null;

        // Critical alerts put the sound in a dictionary; the name is what tells you which one.
        if (is_array($sound)) {
            $sound = $sound['name'] ?? null;
        }

        return is_string($sound) && $sound !== '' ? $sound : null;
    }

    private function flag(string $key): ?bool
    {
        return ($this->aps[$key] ?? null) === 1 ? true : null;
    }

    /** @return array<string, mixed> */
    public function meta(): array
    {
        $optional = array_filter([
            'subtitle' => $this->alert->subtitle,
            'localized' => $this->alert->localized ?: null,
            'image' => $this->image,
            'badge' => $this->badge(),
            'sound' => $this->sound(),
            'category' => is_string($this->aps['category'] ?? null) ? $this->aps['category'] : null,
            'threadId' => is_string($this->aps['thread-id'] ?? null) ? $this->aps['thread-id'] : null,
            'interruptionLevel' => is_string($this->aps['interruption-level'] ?? null) ? $this->aps['interruption-level'] : null,
            'mutableContent' => $this->flag('mutable-content'),
            'contentAvailable' => $this->flag('content-available'),
            'priority' => $this->priority,
            'pushType' => $this->pushType ?? ($this->silent() ? 'background' : 'alert'),
            'collapseKey' => $this->collapseKey,
            'expiration' => $this->expiration,
            'ttl' => $this->ttl,
            'topic' => $this->topic !== $this->app ? $this->topic : null,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        return [
            'app' => $this->app,
            // Always strings, so a data-only push reads as empty text rather than as missing.
            'title' => $this->alert->title ?? '',
            'body' => $this->alert->body ?? '',
            'silent' => $this->silent(),
            // Stored as an object; meta is read back as an array, so the API still answers [] when empty.
            'data' => $this->data === [] ? new \stdClass() : $this->data,
            'payloadSize' => $this->payloadSize,
            'payloadLimit' => $this->payloadLimit,
        ] + $optional;
    }
}
