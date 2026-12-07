<?php

declare(strict_types=1);

namespace Msgpit\Api;

use Msgpit\Core\Storage;
use Msgpit\Http\Request;

/**
 * SSE stream of captured messages, so the UI shows them the moment they arrive.
 * Holds a server worker for as long as the tab is open, hence PHP_CLI_SERVER_WORKERS=16.
 */
final readonly class Stream
{
    private const POLL_INTERVAL_US = 250_000;
    private const KEEPALIVE_SECONDS = 20;

    /** @param list<string> $watched Directories whose changes reload the page; empty outside development. */
    public function __construct(
        private Storage $storage,
        private array $watched = [],
    ) {}

    /** Changes whenever a file in a watched directory is added, removed or saved. */
    public function fingerprint(): string
    {
        clearstatcache();
        $stamps = [];

        foreach ($this->watched as $directory) {
            // One level down too: the docs live in a directory per channel.
            foreach ([...glob($directory . '/*') ?: [], ...glob($directory . '/*/*') ?: []] as $file) {
                $stamps[] = $file . ':' . (int) @filemtime($file);
            }
        }

        return md5(implode("\n", $stamps));
    }

    /**
     * Where a connection picks up. A reconnect resumes after the last event it saw; a fresh one
     * starts at the present, because the page has just loaded the list and replaying history would
     * refresh it once per event and announce old messages as new.
     */
    public function startSeq(Request $request): int
    {
        $resume = $request->header('Last-Event-ID') ?? $request->query['seq'] ?? null;

        if ($resume !== null && ctype_digit($resume)) {
            return (int) $resume;
        }

        return $this->storage->latestSeq();
    }

    public function send(Request $request): void
    {
        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no');

        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        $seq = $this->startSeq($request);

        // An id without data moves the browser's Last-Event-ID, so even a quiet stream resumes in place.
        echo 'id: ', $seq, "\n\n";
        flush();

        $lastKeepalive = time();
        $fingerprint = $this->watched === [] ? '' : $this->fingerprint();
        $lastLook = time();

        // The client reconnects on its own, so a bounded lifetime keeps workers from leaking.
        $deadline = time() + 3600;

        while (!connection_aborted() && time() < $deadline) {
            foreach ($this->storage->eventsSince($seq) as $event) {
                $seq = $event['seq'];
                $payload = ['type' => $event['type'], 'seq' => $seq];

                if ($event['messageId'] !== null) {
                    $payload['message'] = $this->storage->find($event['messageId'])?->toArray();
                }

                echo 'id: ', $seq, "\n";
                echo 'data: ', json_encode($payload, JSON_THROW_ON_ERROR), "\n\n";
                $lastKeepalive = time();
            }

            // Once a second is plenty for a person saving a file, and costs a stat per file.
            if ($this->watched !== [] && time() > $lastLook) {
                $lastLook = time();

                if ($this->fingerprint() !== $fingerprint) {
                    $fingerprint = $this->fingerprint();
                    echo 'data: {"type":"reload"}', "\n\n";
                }
            }

            if (time() - $lastKeepalive >= self::KEEPALIVE_SECONDS) {
                echo ": keepalive\n\n";
                $lastKeepalive = time();
            }

            flush();
            usleep(self::POLL_INTERVAL_US);
        }
    }
}
