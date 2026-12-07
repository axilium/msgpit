<?php

declare(strict_types=1);

namespace Msgpit\Tests\Unit;

use Msgpit\Push\Alert;
use Msgpit\Push\Notification;
use PHPUnit\Framework\TestCase;

final class PushNotificationTest extends TestCase
{
    public function testAStringAlertReplacesOnlyTheBody(): void
    {
        $alert = (new Alert('Title', null, 'Body'))->override('Other body');

        self::assertSame('Title', $alert->title);
        self::assertSame('Other body', $alert->body);
    }

    public function testADictionaryOverridesKeyByKey(): void
    {
        $alert = (new Alert('Title', null, 'Body'))->override(['subtitle' => 'Sub', 'body' => 'iPhone']);

        self::assertSame('Title', $alert->title);
        self::assertSame('Sub', $alert->subtitle);
        self::assertSame('iPhone', $alert->body);
        self::assertFalse($alert->localized);
    }

    public function testALocalisationKeyStandsInForMissingText(): void
    {
        $alert = (new Alert())->override(['title' => 'Plain', 'loc-key' => 'BODY_KEY', 'loc-args' => ['Ada']]);

        self::assertSame('Plain', $alert->title);
        self::assertSame('BODY_KEY', $alert->body);
        self::assertTrue($alert->localized);
    }

    public function testPlainTextWinsOverItsLocalisationKey(): void
    {
        $alert = (new Alert())->override(['title' => 'Plain', 'title-loc-key' => 'TITLE_KEY']);

        self::assertSame('Plain', $alert->title);
        self::assertFalse($alert->localized);
    }

    public function testSomethingThatIsNotAnAlertChangesNothing(): void
    {
        $alert = new Alert('Title', null, 'Body');

        self::assertEquals($alert, $alert->override(null));
        self::assertEquals($alert, $alert->override(42));
    }

    public function testTheMetaAlwaysCarriesTheFixedKeys(): void
    {
        $meta = (new Notification('com.solvidi.app', new Alert(), [], [], payloadSize: 12))->meta();

        self::assertSame('com.solvidi.app', $meta['app']);
        self::assertSame('', $meta['title']);
        self::assertSame('', $meta['body']);
        self::assertTrue($meta['silent']);
        self::assertEquals(new \stdClass(), $meta['data']);
        self::assertSame(12, $meta['payloadSize']);
        self::assertSame(4096, $meta['payloadLimit']);
        self::assertSame('background', $meta['pushType']);
        self::assertArrayNotHasKey('subtitle', $meta);
        self::assertArrayNotHasKey('badge', $meta);
    }

    public function testABadgeOrASoundIsNotSilent(): void
    {
        $badge = (new Notification('com.solvidi.app', new Alert(), ['badge' => 3], [], payloadSize: 1))->meta();
        $sound = (new Notification('com.solvidi.app', new Alert(), ['sound' => 'default'], [], payloadSize: 1))->meta();

        self::assertFalse($badge['silent']);
        self::assertSame('alert', $badge['pushType']);
        self::assertFalse($sound['silent']);
    }

    public function testItReadsTheDeliveryFlags(): void
    {
        $aps = ['content-available' => 1, 'mutable-content' => 1, 'interruption-level' => 'critical'];
        $meta = (new Notification('com.solvidi.app', new Alert(), $aps, [], payloadSize: 1, ttl: '60s'))->meta();

        self::assertTrue($meta['contentAvailable']);
        self::assertTrue($meta['mutableContent']);
        self::assertSame('critical', $meta['interruptionLevel']);
        self::assertSame('60s', $meta['ttl']);
        self::assertArrayNotHasKey('expiration', $meta);
    }

    public function testItReadsTheApsExtras(): void
    {
        $aps = ['badge' => 0, 'sound' => ['critical' => 1, 'name' => 'alarm.caf'], 'category' => 'C', 'thread-id' => 'T'];
        $meta = (new Notification('com.solvidi.app', new Alert(null, null, 'Hi'), $aps, ['id' => '1'], payloadSize: 1))->meta();

        self::assertSame(0, $meta['badge'], 'A badge of zero clears it, so it is worth showing');
        self::assertSame('alarm.caf', $meta['sound']);
        self::assertSame('C', $meta['category']);
        self::assertSame('T', $meta['threadId']);
        self::assertSame(['id' => '1'], $meta['data']);
        self::assertSame('alert', $meta['pushType']);
        self::assertFalse($meta['silent']);
    }
}
