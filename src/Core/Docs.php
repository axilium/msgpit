<?php

declare(strict_types=1);

namespace Msgpit\Core;

/**
 * Reads the reference docs from docs/. They are plain Markdown so they stay readable on GitHub
 * and in an editor; the UI renders the same files.
 *
 * One directory per group (General, SMS, Email, ...), its README.md naming it. A numeric prefix on
 * directories and files sets the reading order and is dropped from the slug: `02-sms/01-providers.md`
 * is `sms/providers`, so renumbering never breaks a link.
 */
final readonly class Docs
{
    public function __construct(private string $directory) {}

    /** @return list<array{slug: string, title: string, group: string}> */
    public function index(): array
    {
        $pages = [];

        foreach ($this->files() as $slug => $file) {
            $pages[] = [
                'slug' => $slug,
                'title' => self::titleOf($file),
                'group' => self::titleOf(dirname($file) . '/README.md'),
            ];
        }

        return $pages;
    }

    public function page(string $slug): ?string
    {
        $file = $this->files()[$slug] ?? null;

        return $file === null ? null : (string) file_get_contents($file);
    }

    /**
     * Keyed by slug, in reading order. Looking a slug up here rather than building a path from it
     * means a slug from the url can never reach outside docs/.
     *
     * @return array<string, string>
     */
    private function files(): array
    {
        $files = glob($this->directory . '/*/*.md') ?: [];
        sort($files);

        $bySlug = [];

        foreach ($files as $file) {
            if (basename($file) === 'README.md') {
                continue;
            }

            $bySlug[self::unnumbered(basename(dirname($file))) . '/' . self::unnumbered(basename($file, '.md'))] = $file;
        }

        return $bySlug;
    }

    private static function unnumbered(string $name): string
    {
        return preg_replace('/^\d+-/', '', $name) ?? $name;
    }

    /** The first heading is the title; falls back to the filename. */
    private static function titleOf(string $path): string
    {
        $lines = is_file($path) ? explode("\n", (string) file_get_contents($path)) : [];

        foreach ($lines as $line) {
            if (str_starts_with($line, '# ')) {
                return trim(substr($line, 2));
            }
        }

        $name = $path === '' ? '' : basename($path, '.md');

        return ucfirst(str_replace('-', ' ', self::unnumbered($name === 'README' ? basename(dirname($path)) : $name)));
    }
}
