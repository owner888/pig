<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Web;

use PHPUnit\Framework\TestCase;
use Pig\Async\Loop;
use Pig\CodingAgent\Sandbox\Shell;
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

    public function testAStalledReaderStopsAtOneChunkAndDisconnectReleasesTheFile(): void
    {
        $size = 64 * 1024 * 1024;
        $file = fopen($this->file, 'wb');
        ftruncate($file, $size);
        fclose($file);
        [$peer, $sock] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $conn = new TcpConnection($sock, static fn () => null, static fn () => null);
        FileDownload::local($conn, $this->file, [], false);
        $files = array_filter(get_resources('stream'), fn ($f) => (stream_get_meta_data($f)['uri'] ?? null) === realpath($this->file));
        self::assertCount(1, $files);
        $source = reset($files);
        $loop = Loop::get();
        $loop->turn();
        self::assertSame(TcpConnection::WRITE_CHUNK, ftell($source));
        for ($i = 0; $i < 100 && !$conn->hasBacklog(); $i++) {
            $loop->turn();
        }
        self::assertTrue($conn->hasBacklog());
        $paused = ftell($source);
        self::assertLessThan($size, $paused);
        for ($i = 0; $i < 10; $i++) {
            $loop->turn();
        }
        self::assertSame($paused, ftell($source));
        fclose($peer);
        $conn->onReadable();
        self::assertFalse(is_resource($source));
        self::assertTrue($loop->isIdle());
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
        unlink($this->file);
        file_put_contents($this->file, 'next');
        $wire = '';
        for ($i = 0; $i < 1000; $i++) {
            Loop::get()->turn();
            $wire .= stream_get_contents($peer);
            if (Loop::get()->isIdle()) {
                break;
            }
        }
        $conn->close();
        fclose($peer);
        [, $body] = explode("\r\n\r\n", $wire, 2);
        self::assertSame($bytes, substr($body, 0, strlen($bytes)));
        self::assertStringStartsWith('HTTP/1.1 200 OK', substr($body, strlen($bytes)));
        self::assertStringEndsWith("\r\n\r\nnext", $body);
    }

    public function testShortReadDoesNotTurnIntoASuccessfulTransfer(): void
    {
        file_put_contents($this->file, 'original');
        [$peer, $sock] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $conn = new TcpConnection($sock, static fn () => null, static fn () => null);
        FileDownload::local($conn, $this->file, [], false);
        file_put_contents($this->file, '');
        $this->capturingLog(static fn () => Loop::get()->turn());
        self::assertTrue($conn->isClosed());
        self::assertTrue(Loop::get()->isIdle());
        fclose($peer);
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
