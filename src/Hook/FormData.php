<?php

declare(strict_types=1);

namespace Msgpit\Hook;

use Msgpit\Mime\Parser;
use Msgpit\Mime\Part;

/**
 * The fields of a form post, urlencoded or multipart. Split by hand rather than through the MIME
 * parser, which normalises line endings: right for mail, where binary travels as base64, and
 * wrong for an upload, where the file is the bytes between the boundaries.
 */
final readonly class FormData
{
    /**
     * @param list<array{name: string, value?: string, filename?: string, contentType?: string, size?: int}> $fields
     * @param list<Part> $files In the order their fields appear.
     */
    public function __construct(
        public array $fields,
        public array $files,
    ) {}

    public static function parse(?string $contentType, string $body): ?self
    {
        $type = strtolower(trim(explode(';', $contentType ?? '')[0]));

        return match ($type) {
            'application/x-www-form-urlencoded' => self::urlencoded($body),
            'multipart/form-data' => self::multipart((string) $contentType, $body),
            default => null,
        };
    }

    /** parse_str() would rename fields with dots in them and fold repeated ones; this keeps both. */
    private static function urlencoded(string $body): self
    {
        $fields = [];

        foreach (explode('&', $body) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $fields[] = ['name' => urldecode($name), 'value' => urldecode($value)];
        }

        return new self($fields, []);
    }

    private static function multipart(string $contentType, string $body): ?self
    {
        $boundary = Parser::parameter($contentType, 'boundary');

        if ($boundary === null || $boundary === '') {
            return null;
        }

        $sections = explode('--' . $boundary, $body);
        array_shift($sections);

        $fields = [];
        $files = [];

        foreach ($sections as $section) {
            if (str_starts_with($section, '--')) {
                break;
            }

            $section = preg_replace('/^\r?\n|\r?\n$/', '', $section) ?? $section;
            $split = preg_split('/\r?\n\r?\n/', $section, 2);
            $headers = Parser::headers(($split[0] ?? '') . "\r\n");
            $content = $split[1] ?? '';
            $disposition = $headers['content-disposition'] ?? '';
            $name = Parser::parameter($disposition, 'name') ?? '';
            $filename = Parser::parameter($disposition, 'filename');

            if ($filename === null) {
                $fields[] = ['name' => $name, 'value' => $content];

                continue;
            }

            $partType = strtolower(trim(explode(';', $headers['content-type'] ?? 'application/octet-stream')[0]));
            $fields[] = ['name' => $name, 'filename' => $filename, 'contentType' => $partType, 'size' => strlen($content)];
            $files[] = new Part($partType, $content, $headers, null, $filename, 'attachment');
        }

        return new self($fields, $files);
    }
}
