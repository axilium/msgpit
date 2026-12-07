<?php

declare(strict_types=1);

namespace Msgpit\Tests\Unit;

use Msgpit\Push\App;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PushAppTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'bundle id with a generic last segment' => ['com.solvidi.app', 'Solvidi'];
        yield 'bundle id ending in the name' => ['com.solvidi', 'Solvidi'];
        yield 'several generic segments' => ['nl.axilium.solvidi.ios.debug', 'Solvidi'];
        yield 'dashes become words' => ['com.acme.club-planner', 'Club Planner'];
        yield 'nothing but generic segments' => ['com.app', 'App'];
        yield 'firebase project id' => ['solvidi-prod-1a2b', 'Solvidi'];
        yield 'firebase project id without dashes' => ['solvidi', 'Solvidi'];
        yield 'multi-word project id' => ['demo-shop-prod', 'Demo Shop'];
        yield 'multi-word project id with suffix' => ['club-planner-staging-9f3c1', 'Club Planner'];
        yield 'environment only after the name' => ['acme-dev', 'Acme'];
    }

    #[DataProvider('names')]
    public function testItDerivesAName(string $id, string $expected): void
    {
        self::assertSame($expected, App::derivedName($id));
    }

    public function testAGivenNameWinsAndAnEmptyOneResets(): void
    {
        $named = (new App('com.solvidi.app'))->withInput(['name' => '  Solvidi Coach ']);

        self::assertInstanceOf(App::class, $named);
        self::assertSame('Solvidi Coach', $named->displayName());

        $reset = $named->withInput(['name' => '']);

        self::assertInstanceOf(App::class, $reset);
        self::assertSame('Solvidi', $reset->displayName());
        self::assertTrue($reset->isDefault());
    }

    public function testAKeyLeftOutKeepsItsValue(): void
    {
        $icon = 'data:image/png;base64,' . base64_encode('png bytes');
        $app = (new App('com.solvidi.app', 'Coach', $icon))->withInput(['name' => 'Club']);

        self::assertInstanceOf(App::class, $app);
        self::assertSame($icon, $app->icon);
    }

    /** @return iterable<string, array{mixed}> */
    public static function badIcons(): iterable
    {
        yield 'not a data url' => ['https://example.com/icon.png'];
        yield 'a type we do not show' => ['data:image/gif;base64,' . base64_encode('gif')];
        yield 'not base64' => ['data:image/png;base64,***'];
        yield 'too large' => ['data:image/png;base64,' . base64_encode(str_repeat('x', App::MAX_ICON + 1))];
        yield 'not a string' => [42];
    }

    #[DataProvider('badIcons')]
    public function testItRefusesABadIcon(mixed $icon): void
    {
        self::assertIsString((new App('com.solvidi.app'))->withInput(['icon' => $icon]));
    }

    public function testItAcceptsAnSvgIcon(): void
    {
        $app = (new App('com.solvidi.app'))->withInput(['icon' => 'data:image/svg+xml;base64,' . base64_encode('<svg/>')]);

        self::assertInstanceOf(App::class, $app);
    }
}
