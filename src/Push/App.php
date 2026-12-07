<?php

declare(strict_types=1);

namespace Msgpit\Push;

/**
 * The app a push came from, as a person would name it. A push only carries a bundle id or a
 * Firebase project id, so a name is derived from that and can be overridden, with an icon.
 */
final readonly class App
{
    public const ID_PATTERN = '[A-Za-z0-9._-]{1,200}';

    public const MAX_ICON = 256 * 1024;

    public const MAX_NAME = 100;

    /** Segments that say what kind of build it is rather than which app. */
    private const GENERIC = [
        'app', 'apps', 'ios', 'android', 'mobile', 'client', 'prod', 'production', 'dev', 'debug',
        'staging', 'beta', 'test', 'release',
    ];

    /** Words a Firebase project id adds for the environment rather than the app. */
    private const ENVIRONMENTS = [
        'prod', 'production', 'dev', 'develop', 'development', 'staging', 'stage', 'test', 'testing', 'qa',
        'acc', 'acceptance', 'beta', 'debug', 'release', 'live', 'demo', 'sandbox', 'preview',
    ];

    private const ICON = '#^data:image/(?:png|jpeg|webp|svg\+xml);base64,([A-Za-z0-9+/]+={0,2})$#';

    public function __construct(
        public string $id,
        public ?string $name = null,
        public ?string $icon = null,
    ) {}

    /**
     * com.solvidi.app becomes Solvidi: the last segment that names something, skipping the reverse
     * domain in front. A Firebase project id has no dots: demo-shop-prod-1a2b is Demo Shop, without the
     * environment and the random suffix Firebase adds.
     */
    public static function derivedName(string $id): string
    {
        if (!str_contains($id, '.')) {
            return self::projectName($id);
        }

        $segments = array_values(array_filter(explode('.', $id), static fn (string $segment): bool => $segment !== ''));

        for ($index = count($segments) - 1; $index >= 1; $index--) {
            if (!in_array(strtolower($segments[$index]), self::GENERIC, true)) {
                return self::humanize($segments[$index]);
            }
        }

        return self::humanize($segments[count($segments) - 1] ?? $id);
    }

    private static function projectName(string $id): string
    {
        $words = array_values(array_filter(explode('-', $id), static fn (string $word): bool => $word !== ''));

        // The random suffix holds a digit; a name rarely ends in one.
        if (count($words) > 1 && preg_match('/\d/', $words[count($words) - 1]) === 1) {
            array_pop($words);
        }

        while (count($words) > 1 && in_array(strtolower($words[count($words) - 1]), self::ENVIRONMENTS, true)) {
            array_pop($words);
        }

        return self::humanize(implode(' ', $words) ?: $id);
    }

    private static function humanize(string $segment): string
    {
        return ucwords(str_replace(['-', '_'], ' ', $segment));
    }

    public function displayName(): string
    {
        return $this->name ?? self::derivedName($this->id);
    }

    public function isDefault(): bool
    {
        return $this->name === null && $this->icon === null;
    }

    /** @param array<string, mixed> $data As written by toStored(). */
    public static function fromArray(string $id, array $data): self
    {
        return new self(
            $id,
            is_string($data['name'] ?? null) ? $data['name'] : null,
            is_string($data['icon'] ?? null) ? $data['icon'] : null,
        );
    }

    /**
     * Applies what the UI sends. A key left out keeps its value; null or an empty string resets it.
     *
     * @param array<string, mixed> $input
     * @return self|string the new settings, or what is wrong with the input
     */
    public function withInput(array $input): self|string
    {
        $name = $this->name;
        $icon = $this->icon;

        if (array_key_exists('name', $input)) {
            $value = $input['name'];

            if ($value !== null && !is_string($value)) {
                return 'Name must be text.';
            }

            $name = trim($value ?? '') === '' ? null : trim($value);

            if ($name !== null && mb_strlen($name) > self::MAX_NAME) {
                return 'Keep the name under ' . self::MAX_NAME . ' characters.';
            }
        }

        if (array_key_exists('icon', $input)) {
            $value = $input['icon'];

            if ($value !== null && !is_string($value)) {
                return 'Icon must be a data url.';
            }

            $icon = ($value ?? '') === '' ? null : $value;
            $error = $icon === null ? null : self::iconError($icon);

            if ($error !== null) {
                return $error;
            }
        }

        return new self($this->id, $name, $icon);
    }

    private static function iconError(string $icon): ?string
    {
        if (preg_match(self::ICON, $icon, $matches) !== 1) {
            return 'Icon must be a base64 data url of a png, jpeg, webp or svg image.';
        }

        $bytes = base64_decode($matches[1], true);

        if ($bytes === false || $bytes === '') {
            return 'Icon is not valid base64.';
        }

        if (strlen($bytes) > self::MAX_ICON) {
            return 'Icon is larger than ' . (self::MAX_ICON / 1024) . ' KB.';
        }

        return null;
    }

    /** @return array{name: ?string, icon: ?string} */
    public function toStored(): array
    {
        return ['name' => $this->name, 'icon' => $this->icon];
    }

    /** @return array<string, mixed> */
    public function toArray(int $messages): array
    {
        return [
            'id' => $this->id,
            'name' => $this->displayName(),
            'derivedName' => self::derivedName($this->id),
            'icon' => $this->icon,
            'messages' => $messages,
        ];
    }
}
