<?php

declare(strict_types=1);

namespace Msgpit\Tests\Unit;

use Msgpit\Api\Stream;
use Msgpit\Core\Storage;
use Msgpit\Http\Request;
use PDO;
use PHPUnit\Framework\TestCase;

final class StreamTest extends TestCase
{
    public function testAFreshConnectionStartsAtTheLatestEvent(): void
    {
        $storage = new Storage(new PDO('sqlite::memory:'));
        $storage->setScenario(null);
        $storage->setScenario(null);

        $seq = (new Stream($storage))->startSeq(new Request('GET', '/api/stream'));

        self::assertSame($storage->latestSeq(), $seq);
        self::assertSame([], $storage->eventsSince($seq), 'History must not be replayed on page load');
    }

    public function testAReconnectResumesAfterTheLastEventItSaw(): void
    {
        $storage = new Storage(new PDO('sqlite::memory:'));
        $stream = new Stream($storage);

        self::assertSame(3, $stream->startSeq(new Request('GET', '/api/stream', ['last-event-id' => '3'], ['seq' => '0'])));
        self::assertSame(5, $stream->startSeq(new Request('GET', '/api/stream', [], ['seq' => '5'])));
        self::assertSame(0, $stream->startSeq(new Request('GET', '/api/stream', ['last-event-id' => 'junk'])));
    }

    public function testTheFingerprintChangesWhenAWatchedFileDoes(): void
    {
        $directory = sys_get_temp_dir() . '/msgpit-stream-' . uniqid();
        mkdir($directory);
        file_put_contents($directory . '/app.js', 'a');

        $stream = new Stream(new Storage(new PDO('sqlite::memory:')), [$directory]);
        $before = $stream->fingerprint();

        self::assertSame($before, $stream->fingerprint());

        touch($directory . '/app.js', time() + 10);
        $afterSave = $stream->fingerprint();

        self::assertNotSame($before, $afterSave);

        file_put_contents($directory . '/new.js', 'b');

        self::assertNotSame($afterSave, $stream->fingerprint());

        array_map('unlink', glob($directory . '/*') ?: []);
        rmdir($directory);
    }
}
