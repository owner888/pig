<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Web;

use PHPUnit\Framework\TestCase;
use Pig\Async\Loop;
use Pig\CodingAgent\Sandbox\Shell;
use Pig\CodingAgent\Web\DownloadQueue;
use Pig\CodingAgent\Web\EioDownload;
use Pig\CodingAgent\Web\FileDownload;
use Pig\CodingAgent\Web\TcpConnection;
use Pig\Test\CapturesLog;

final class FileDownloadTest extends TestCase
{
    use CapturesLog;

    private string $file;

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
        $this->file = tempnam(sys_get_temp_dir(), 'pig-download-');
    }

    #[\Override]
    protected function tearDown(): void
    {
        unlink($this->file);
        Loop::reset();
    }

    public function testThumbnailQueueSkipsDisconnectedClientsAndReleasesTheWorker(): void
    {
        $this->checkQueue(false);
    }

    public function testEioStopsReadingUnderBackpressureAndReleasesTheSlotOnDisconnect(): void
    {
        if (!EioDownload::available()) {
            self::markTestSkipped('Requires ext-eio 4.0.2 or later.');
        }
        $this->checkQueue(true);
    }

    private function checkQueue(bool $eio): void
    {
        $file = fopen($this->file, 'wb');
        ftruncate($file, 32 * 1024 * 1024);
        fclose($file);
        $queue = new DownloadQueue(1, $eio);
        $peers = $connections = [];
        foreach (range(0, 2) as $index) {
            [$peer, $socket] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            stream_set_blocking($peer, false);
            $peers[] = $peer;
            $conn = new TcpConnection($socket, static fn () => null, static fn () => null);
            $connections[] = $conn;
            $queue->send($conn, $this->file, [], false, !$eio);
        }
        $this->until($connections[0]->hasBacklog(...));
        self::assertSame('', stream_get_contents($peers[1]));
        self::assertSame('', stream_get_contents($peers[2]));
        $connections[1]->close();
        file_put_contents($this->file, 'after');
        $connections[0]->close();
        $this->until(Loop::get()->isIdle(...));
        self::assertSame('', stream_get_contents($peers[1]));
        self::assertStringEndsWith("\r\n\r\nafter", stream_get_contents($peers[2]));
        $connections[2]->close();
        foreach ($peers as $peer) {
            fclose($peer);
        }
    }

    public function testThumbnailWorkerResizesWithoutChangingTheOriginal(): void
    {
        if (!function_exists('imagepng')) {
            self::markTestSkipped('Requires GD.');
        }
        $png = $this->file . '.png';
        imagepng(imagecreatetruecolor(512, 128), $png);
        $original = file_get_contents($png);
        [$peer, $socket] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_blocking($peer, false);
        $conn = new TcpConnection($socket, static fn () => null, static fn () => null);
        try {
            (new DownloadQueue(2))->send($conn, $png, [], false, true);
            $this->until(Loop::get()->isIdle(...));
            [$headers, $body] = explode("\r\n\r\n", stream_get_contents($peer), 2);
            self::assertStringContainsString('HTTP/1.1 200', $headers);
            self::assertStringContainsString('Cache-Control: private, no-cache', $headers);
            self::assertSame([256, 64], array_slice(getimagesizefromstring($body), 0, 2));
            self::assertSame($original, file_get_contents($png));
        } finally {
            $conn->close();
            fclose($peer);
            unlink($png);
        }
    }

    public function testEioReadsMultipleRangesAndReleasesItsListener(): void
    {
        if (!EioDownload::available()) {
            self::markTestSkipped('Requires ext-eio 4.0.2 or later.');
        }
        $bytes = random_bytes(8192);
        file_put_contents($this->file, $bytes);
        $queue = new DownloadQueue(8, true);
        $pairs = [];
        for ($i = 0; $i < 16; ++$i) {
            [$peer, $sock] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            stream_set_blocking($peer, false);
            $conn = new TcpConnection($sock, static fn () => null, static fn () => null);
            $pairs[] = [$peer, $conn];
            $queue->send($conn, $this->file, ['range' => "bytes={$i}-1023"], false, false);
        }
        $this->until(Loop::get()->isIdle(...));
        foreach ($pairs as $i => [$peer, $conn]) {
            [$headers, $body] = explode("\r\n\r\n", stream_get_contents($peer), 2);
            self::assertStringContainsString("Content-Range: bytes {$i}-1023/8192", $headers);
            self::assertSame(substr($bytes, $i, 1024 - $i), $body);
            $conn->close();
            fclose($peer);
        }
        self::assertSame(0, eio_nreqs());
    }

    public function testASlowClientPausesTheWorkerAndDisconnectReapsIt(): void
    {
        $size = 64 * 1024 * 1024;
        $file = fopen($this->file, 'wb');
        ftruncate($file, $size);
        fclose($file);
        [$peer, $sock] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $conn = new TcpConnection($sock, static fn () => null, static fn () => null);
        $download = FileDownload::local($conn, $this->file, [], false);
        self::assertNotNull($download);
        $source = (new \ReflectionProperty(FileDownload::class, 'source'))->getValue($download);
        $process = (new \ReflectionProperty(FileDownload::class, 'process'))->getValue($download);
        $this->until($conn->hasBacklog(...));
        $files = array_filter(get_resources('stream'), fn ($f) => (stream_get_meta_data($f)['uri'] ?? null) === realpath($this->file));
        self::assertCount(0, $files);
        self::assertTrue(proc_get_status($process)['running']);
        self::assertNull(Loop::get()->nextTimerIn(), 'Socket backpressure is not a hung file reader');
        fclose($peer);
        $conn->onReadable();
        $this->until(Loop::get()->isIdle(...));
        self::assertFalse(is_resource($source));
        self::assertFalse(is_resource($process));
    }

    public function testPipelinedRequestsFollowTheEntireBodyAndAReplacementDoesNotChangeIt(): void
    {
        $bytes = random_bytes(TcpConnection::WRITE_CHUNK * 3 + 11);
        file_put_contents($this->file, $bytes);
        [$peer, $sock] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_blocking($peer, false);
        $conn = new TcpConnection($sock, function (TcpConnection $conn): void {
            FileDownload::local($conn, $this->file, [], false);
        }, static fn () => null);
        fwrite($peer, str_repeat("GET / HTTP/1.1\r\n\r\n", 2));
        $conn->onReadable();
        $wire = '';
        $this->until(static function () use ($peer, &$wire): bool {
            $wire .= stream_get_contents($peer);
            return str_contains($wire, "\r\n\r\n");
        });
        unlink($this->file);
        file_put_contents($this->file, 'next');
        $this->until(static function () use ($peer, &$wire): bool {
            $wire .= stream_get_contents($peer);
            return Loop::get()->isIdle();
        });
        $conn->close();
        fclose($peer);
        [, $body] = explode("\r\n\r\n", $wire, 2);
        self::assertSame($bytes, substr($body, 0, strlen($bytes)));
        self::assertStringStartsWith('HTTP/1.1 200 OK', substr($body, strlen($bytes)));
        self::assertStringEndsWith("\r\n\r\nnext", $body);
    }

    public function testShortReadDoesNotTurnIntoASuccessfulTransfer(): void
    {
        $size = 32 * 1024 * 1024;
        $file = fopen($this->file, 'wb');
        ftruncate($file, $size);
        fclose($file);
        [$peer, $sock] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_blocking($peer, false);
        $conn = new TcpConnection($sock, static fn () => null, static fn () => null);
        FileDownload::local($conn, $this->file, [], false);
        $wire = '';
        $this->until(static function () use ($peer, &$wire): bool {
            $wire .= stream_get_contents($peer);
            return str_contains($wire, "\r\n\r\n");
        });
        file_put_contents($this->file, '');
        $this->capturingLog(function () use ($peer, $conn, &$wire): void {
            $this->until(static function () use ($peer, $conn, &$wire): bool {
                $wire .= stream_get_contents($peer);
                return $conn->isClosed();
            });
        });
        [$headers, $partial] = explode("\r\n\r\n", $wire, 2);
        self::assertStringContainsString("Content-Length: {$size}", $headers);
        self::assertLessThan($size, strlen($partial));
        self::assertTrue(Loop::get()->isIdle());
        fclose($peer);
    }

    public function testAStalledLocalWorkerDoesNotStopAnotherHttpRequest(): void
    {
        if (!function_exists('posix_kill')) {
            self::markTestSkipped('POSIX signals are required to hold the worker before it opens the file.');
        }
        [$waitingPeer, $waitingSocket] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        [$otherPeer, $otherSocket] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_blocking($waitingPeer, false);
        stream_set_blocking($otherPeer, false);
        $waiting = new TcpConnection($waitingSocket, static fn () => null, static fn () => null);
        $other = new TcpConnection($otherSocket, static fn (TcpConnection $conn) => $conn->sendResponse(200, [], 'ready'), static fn () => null);
        $download = FileDownload::local($waiting, $this->file, [], false);
        self::assertNotNull($download);
        $process = (new \ReflectionProperty(FileDownload::class, 'process'))->getValue($download);

        try {
            self::assertTrue(posix_kill(proc_get_status($process)['pid'], SIGSTOP));
            fwrite($otherPeer, "GET / HTTP/1.1\r\n\r\n");
            Loop::get()->defer($other->onReadable(...));
            Loop::get()->turn();
            self::assertSame('', stream_get_contents($waitingPeer));
            self::assertStringEndsWith("\r\n\r\nready", stream_get_contents($otherPeer));
        } finally {
            $waiting->close();
            $other->close();
            fclose($waitingPeer);
            fclose($otherPeer);
            $this->until(Loop::get()->isIdle(...));
        }
        self::assertFalse(is_resource($process));
    }

    private function until(callable $condition): void
    {
        $deadline = microtime(true) + 5.0;
        do {
            Loop::get()->turn();
            if ($condition()) {
                return;
            }
            usleep(1000);
        } while (microtime(true) < $deadline);
        self::fail('The download did not reach the expected state.');
    }

    public function testOnlyASuccessfulRemoteExitTerminatesTheChunkedBody(): void
    {
        $wire = $this->remote("printf 'a\\000b'");
        self::assertStringContainsString('Transfer-Encoding: chunked', $wire);
        self::assertStringNotContainsString('Content-Length:', $wire);
        self::assertStringEndsWith("\r\n\r\n3\r\na\0b\r\n0\r\n\r\n", $wire);
        self::assertStringEndsWith("\r\n\r\n0\r\n\r\n", $this->remote('exit 0'));
        self::assertStringStartsWith('HTTP/1.1 404', $this->remote('exit 1'));
        $this->capturingLog(function (): void {
            self::assertStringEndsWith("\r\n\r\n4\r\npart\r\n", $this->remote('printf part; exit 1'));
        });
    }

    private function remote(string $script): string
    {
        [$peer, $sock] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $conn = new TcpConnection($sock, static fn () => null, static fn () => null);
        $shell = $this->createStub(Shell::class);
        $shell->method('exec')->willReturn(['sh', '-c', $script]);
        FileDownload::remote($conn, $shell, '/only/in/account.apk', false);
        Loop::get()->run();
        $conn->close();
        $wire = stream_get_contents($peer);
        fclose($peer);
        return $wire;
    }
}
