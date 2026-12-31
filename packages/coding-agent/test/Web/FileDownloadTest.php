<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Web;

use PHPUnit\Framework\TestCase;
use Pig\Async\Loop;
use Pig\CodingAgent\Sandbox\Shell;
use Pig\CodingAgent\Web\DownloadQueue;
use Pig\CodingAgent\Web\FileDownload;
use Pig\CodingAgent\Web\LocalDownload;
use Pig\CodingAgent\Web\TcpConnection;
use Pig\Test\CapturesLog;
use Pig\Tui\Process;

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
        $this->checkQueue(true);
    }

    public function testPhpStreamsRespectBackpressureAndReleaseTheSlotOnDisconnect(): void
    {
        $this->checkQueue(false);
    }

    private function checkQueue(bool $thumbnail): void
    {
        $file = fopen($this->file, 'wb');
        ftruncate($file, 32 * 1024 * 1024);
        fclose($file);
        $queue = new DownloadQueue(1);
        $peers = $connections = [];
        foreach (range(0, 2) as $index) {
            [$peer, $socket] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            stream_set_blocking($peer, false);
            $peers[] = $peer;
            $conn = new TcpConnection($socket, static fn () => null, static fn () => null);
            $connections[] = $conn;
            $queue->send($conn, $this->file, [], false, $thumbnail);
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

    public function testPhpStreamsReadMultipleRangesWithoutReplacingAnExistingAlarm(): void
    {
        if (!function_exists('pcntl_alarm')) {
            self::markTestSkipped('Needs an enabled alarm.');
        }
        $old = pcntl_signal_get_handler(SIGALRM);
        $handler = static fn () => self::fail('The test alarm fired');
        pcntl_signal(SIGALRM, $handler, false);
        pcntl_alarm(30);
        try {
            $this->checkRanges();
            self::assertSame($handler, pcntl_signal_get_handler(SIGALRM));
            self::assertGreaterThan(0, pcntl_alarm(0));
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, $old);
        }
    }

    private function checkRanges(): void
    {
        $bytes = random_bytes(8192);
        file_put_contents($this->file, $bytes);
        $queue = new DownloadQueue(8);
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
    }

    public function testAReplacedSymlinkServesTheNewFileOnTheNextRequest(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('Needs an external writer to leave the Web process realpath cache intact.');
        }
        $link = $this->file . '.link';
        $other = $this->file . '.other';
        file_put_contents($this->file, 'first');
        file_put_contents($other, 'next');
        symlink($this->file, $link);
        [$peer, $sock] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_blocking($peer, false);
        $conn = new TcpConnection($sock, static fn () => null, static fn () => null);
        $queue = new DownloadQueue(1);
        try {
            $queue->send($conn, $link, [], false, false);
            $this->until(Loop::get()->isIdle(...));
            self::assertStringEndsWith("\r\n\r\nfirst", stream_get_contents($peer));
            [$exit] = Process::run(['ln', '-sf', $other, $link]);
            self::assertSame(0, $exit);
            $queue->send($conn, $link, [], false, false);
            $this->until(Loop::get()->isIdle(...));
            self::assertStringEndsWith("\r\n\r\nnext", stream_get_contents($peer));
        } finally {
            $conn->close();
            fclose($peer);
            unlink($link);
            unlink($other);
        }
    }

    public function testPhpStreamTimeoutRespondsOnceAndRestoresTheHandler(): void
    {
        if (!function_exists('pcntl_alarm') || !function_exists('posix_kill') || pcntl_signal_get_handler(SIGALRM) !== SIG_DFL) {
            self::markTestSkipped('Needs an unclaimed alarm and POSIX signals.');
        }
        [$peer, $sock] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_blocking($peer, false);
        $conn = new TcpConnection($sock, static fn () => null, static fn () => null);
        $reader = new LocalDownload($conn);
        $blocking = new \ReflectionMethod($reader, 'blocking');
        try {
            $blocking->invoke($reader, static function (): void {
                self::assertIsCallable(pcntl_signal_get_handler(SIGALRM));
                posix_kill(getmypid(), SIGALRM);
            });
            self::fail('The interrupted operation succeeded');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('timed out', $error->getMessage());
            self::assertSame(SIG_DFL, pcntl_signal_get_handler(SIGALRM));
            self::assertSame(0, pcntl_alarm(0));
            self::assertStringStartsWith('HTTP/1.1 504', stream_get_contents($peer));
            file_put_contents($this->file, 'next');
            (new DownloadQueue(1))->send($conn, $this->file, [], false, false);
            $this->until(Loop::get()->isIdle(...));
            self::assertStringEndsWith("\r\n\r\nnext", stream_get_contents($peer));
        } finally {
            $conn->close();
            fclose($peer);
        }
    }

    public function testASlowClientPausesTheThumbnailWorkerAndDisconnectReapsIt(): void
    {
        $size = 64 * 1024 * 1024;
        $file = fopen($this->file, 'wb');
        ftruncate($file, $size);
        fclose($file);
        [$peer, $sock] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $conn = new TcpConnection($sock, static fn () => null, static fn () => null);
        $download = FileDownload::thumbnail($conn, $this->file, [], static fn () => null);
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
            (new DownloadQueue(1))->send($conn, $this->file, [], false, false);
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
        (new DownloadQueue(1))->send($conn, $this->file, [], false, false);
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

    public function testAStalledThumbnailWorkerDoesNotStopAnotherHttpRequest(): void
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
        $download = FileDownload::thumbnail($waiting, $this->file, [], static fn () => null);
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
