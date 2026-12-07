<?php

declare(strict_types=1);

namespace Msgpit\Tests\Unit;

use Msgpit\Core\Docs;
use PHPUnit\Framework\TestCase;

final class DocsTest extends TestCase
{
    private Docs $docs;

    protected function setUp(): void
    {
        $this->docs = new Docs(dirname(__DIR__, 2) . '/docs');
    }

    public function testItListsThePagesInReadingOrder(): void
    {
        $pages = $this->docs->index();

        self::assertNotEmpty($pages);

        self::assertSame('general/why', $pages[0]['slug'], 'Directories and files are read in their numeric order');
        self::assertSame(
            ['General', 'SMS', 'Email', 'Push', 'Webhooks'],
            array_values(array_unique(array_column($pages, 'group'))),
            'Each group is one run of pages, named by its README',
        );
    }

    public function testTheNumbersStayOutOfTheSlug(): void
    {
        $slugs = array_column($this->docs->index(), 'slug');

        self::assertContains('sms/providers', $slugs);
        self::assertContains('push/providers', $slugs);
        self::assertNotContains('sms/readme', $slugs);
    }

    public function testEveryPageHasATitleTakenFromItsHeading(): void
    {
        foreach ($this->docs->index() as $page) {
            self::assertNotSame('', $page['title']);
            self::assertStringStartsWith('# ' . $page['title'], (string) $this->docs->page($page['slug']));
        }
    }

    public function testItReadsAPage(): void
    {
        self::assertStringContainsString('Magic recipient numbers', (string) $this->docs->page('general/scenarios'));
    }

    public function testAnUnknownPageIsNull(): void
    {
        self::assertNull($this->docs->page('does-not-exist'));
    }

    public function testItRefusesToEscapeTheDocsDirectory(): void
    {
        self::assertNull($this->docs->page('../composer'));
        self::assertNull($this->docs->page('../../etc/passwd'));
        self::assertNull($this->docs->page('foo/bar'));
        self::assertNull($this->docs->page('02-sms/01-providers'));
    }

    public function testTheScenarioDocumentationDefersToTheApplication(): void
    {
        // The magic numbers must not be typed out by hand, or they will drift from the code.
        self::assertStringContainsString('<!-- scenarios -->', (string) $this->docs->page('general/scenarios'));
    }
}
