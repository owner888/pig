<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Http\WebSocket;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\Async\Socket;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\Web\HttpServer;

final class WebPtyHttpTest extends TestCase
{
    protected function tearDown(): void
    {
        Loop::reset();
        parent::tearDown();
    }

    public function testTerminalMessagesOverWebSocket(): void
    {
        $port = 19890;
        $server = new HttpServer(sys_get_temp_dir(), $port, '127.0.0.1', Auth::inMemory(), login: \Pig\CodingAgent\Web\WebLogin::off());
        $server->start();

        $outputCollected = '';
        $listReceived = false;

        Async::run(function () use ($port, $server, &$outputCollected, &$listReceived): void {
            // Connect to server
            $socket = Socket::connect('127.0.0.1', $port);

            // Upgrade to WebSocket
            $key = base64_encode(random_bytes(16));
            $req = "GET /ws HTTP/1.1\r\n"
                . "Host: 127.0.0.1:{$port}\r\n"
                . "Upgrade: websocket\r\n"
                . "Connection: Upgrade\r\n"
                . "Sec-WebSocket-Key: {$key}\r\n"
                . "Sec-WebSocket-Version: 13\r\n\r\n";
            $socket->write($req);

            // Read upgrade response
            $resp = $socket->read(1024);
            $this->assertStringContainsString('101 Switching Protocols', $resp);

            // Send terminal_create frame
            $createMsg = json_encode([
                'type' => 'terminal_create',
                'terminalId' => 'term-ws-1',
                'cwd' => sys_get_temp_dir(),
                'cols' => 80,
                'rows' => 24,
            ]);
            $this->sendWsFrame($socket, (string) $createMsg);

            // Send terminal_resize
            $resizeMsg = json_encode([
                'type' => 'terminal_resize',
                'terminalId' => 'term-ws-1',
                'cols' => 100,
                'rows' => 30,
            ]);
            $this->sendWsFrame($socket, (string) $resizeMsg);

            // Send terminal_input: echo PTY_WS_TEST_OK
            Loop::get()->delay(0.08, function () use ($socket): void {
                $inputMsg = json_encode([
                    'type' => 'terminal_input',
                    'terminalId' => 'term-ws-1',
                    'data' => "echo PTY_WS_TEST_OK\n",
                ]);
                $this->sendWsFrame($socket, (string) $inputMsg);
            });

            // Read frames until output received
            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline) {
                $frame = $this->readWsFrame($socket);
                if ($frame !== null) {
                    $data = json_decode($frame, true);
                    if (is_array($data)) {
                        if (($data['type'] ?? '') === 'terminal_list') {
                            $listReceived = true;
                        }
                        if (($data['type'] ?? '') === 'terminal_output') {
                            $outputCollected .= (string) ($data['data'] ?? '');
                            if (str_contains($outputCollected, 'PTY_WS_TEST_OK')) {
                                break;
                            }
                        }
                    }
                }
            }

            $this->assertTrue($listReceived);
            $this->assertStringContainsString('PTY_WS_TEST_OK', $outputCollected);

            // Cleanup
            $killMsg = json_encode([
                'type' => 'terminal_kill',
                'terminalId' => 'term-ws-1',
            ]);
            $this->sendWsFrame($socket, (string) $killMsg);

            $socket->close();
            $server->stop();
        });
    }

    public function testReattachReplaysMissedPtyOutputWithoutRestartingTheShell(): void
    {
        $port = 19891;
        $server = new HttpServer(sys_get_temp_dir(), $port, '127.0.0.1', Auth::inMemory(), login: \Pig\CodingAgent\Web\WebLogin::off());
        $server->start();
        try {
            Async::run(function () use ($port): void {
                $url = "ws://127.0.0.1:{$port}/ws";
                $send = static fn (WebSocket $ws, array $message) => $ws->send(json_encode($message, JSON_THROW_ON_ERROR));
                $readUntil = static function (WebSocket $ws, string $type, string $marker = ''): array {
                    do {
                        $frame = $ws->receive(timeout: 2.0);
                        self::assertNotNull($frame, "The connection closed waiting for {$type}");
                        $message = json_decode($frame, true, 512, JSON_THROW_ON_ERROR);
                    } while ($message['type'] !== $type || !str_contains($message['data'] ?? '', $marker));
                    return $message;
                };

                $id = 'reattach';
                $first = WebSocket::connect($url, [], timeout: 2.0);
                $send($first, [
                    'type' => 'terminal_create', 'terminalId' => $id, 'clientId' => 'this-tab',
                    'command' => "printf 'before 你\\n'; IFS= read -r line; printf 'missed output\\n'; IFS= read -r line; printf 'same shell '; stty size",
                ]);
                $seen = $readUntil($first, 'terminal_output', 'before 你');
                $this->assertSame(strlen($seen['data']), $seen['offset'] ?? null);
                $send($first, ['type' => 'terminal_input', 'terminalId' => $id, 'data' => "go\n"]);
                $missed = $readUntil($first, 'terminal_output', 'missed output');
                $duplicate = WebSocket::connect($url, [], timeout: 2.0);
                $send($duplicate, ['type' => 'terminal_list', 'restore' => 'this-tab']);
                $this->assertSame([], $readUntil($duplicate, 'terminal_list')['terminals'], 'a cloned tab cannot take a live shell');
                $duplicate->close();
                $first->close();

                $second = WebSocket::connect($url, [], timeout: 2.0);
                try {
                    $send($second, ['type' => 'terminal_list', 'restore' => 'other-tab']);
                    $this->assertSame([], $readUntil($second, 'terminal_list')['terminals']);
                    $send($second, ['type' => 'terminal_list', 'restore' => 'this-tab']);
                    $restored = $readUntil($second, 'terminal_list');
                    $this->assertTrue($restored['restore']);
                    $this->assertSame([$id], array_column($restored['terminals'], 'id'));
                    $this->assertArrayNotHasKey('command', $restored['terminals'][0]);
                    $send($second, ['type' => 'terminal_attach', 'terminalId' => $id, 'offset' => $seen['offset'], 'cols' => 117, 'rows' => 33]);
                    $replay = $readUntil($second, 'terminal_output');
                    $this->assertStringContainsString('missed output', $replay['data']);
                    $this->assertStringNotContainsString('before 你', $replay['data']);
                    $this->assertSame($missed['offset'], $replay['offset']);
                    $this->assertFalse($replay['reset']);

                    $send($second, ['type' => 'terminal_attach', 'terminalId' => $id, 'offset' => $missed['offset'] + 1]);
                    $reset = $readUntil($second, 'terminal_output');
                    $this->assertTrue($reset['reset']);
                    $this->assertStringContainsString('before 你', $reset['data']);

                    $send($second, ['type' => 'terminal_input', 'terminalId' => $id, 'data' => "continue\n"]);
                    $readUntil($second, 'terminal_output', '33 117');
                    $this->assertSame(0, $readUntil($second, 'terminal_exit')['exitCode']);

                    $send($second, ['type' => 'terminal_attach', 'terminalId' => 'lost', 'offset' => 20]);
                    $exit = $readUntil($second, 'terminal_exit');
                    $this->assertSame('lost', $exit['terminalId']);
                    $this->assertNull($exit['exitCode']);
                } finally {
                    $second->close();
                }
            });
        } finally {
            $server->stop();
        }
    }

    private function sendWsFrame(Socket $socket, string $payload): void
    {
        $len = strlen($payload);
        $mask = random_bytes(4);

        if ($len < 126) {
            $header = chr(0x81) . chr(0x80 | $len) . $mask;
        } elseif ($len < 65536) {
            $header = chr(0x81) . chr(0x80 | 126) . pack('n', $len) . $mask;
        } else {
            $header = chr(0x81) . chr(0x80 | 127) . pack('J', $len) . $mask;
        }

        $maskedPayload = '';
        for ($i = 0; $i < $len; $i++) {
            $maskedPayload .= chr(ord($payload[$i]) ^ ord($mask[$i % 4]));
        }

        $socket->write($header . $maskedPayload);
    }

    private function readWsFrame(Socket $socket): ?string
    {
        try {
            $h = $socket->read(2);
            if (strlen($h) < 2) {
                return null;
            }
            $b2 = ord($h[1]);
            $hasMask = ($b2 & 0x80) !== 0;
            $len = $b2 & 0x7F;
            if ($len === 126) {
                $ext = $socket->read(2);
                $len = unpack('n', $ext)[1];
            } elseif ($len === 127) {
                $ext = $socket->read(8);
                $len = unpack('J', $ext)[1];
            }

            $mask = '';
            if ($hasMask) {
                $mask = $socket->read(4);
            }

            $payload = $len > 0 ? $socket->read($len) : '';
            if ($hasMask && strlen($mask) === 4) {
                $unmasked = '';
                for ($i = 0; $i < $len; $i++) {
                    $unmasked .= $payload[$i] ^ $mask[$i % 4];
                }
                return $unmasked;
            }

            return $payload;
        } catch (\Throwable) {
            return null;
        }
    }
}
