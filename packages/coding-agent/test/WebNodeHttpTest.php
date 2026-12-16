<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\Async\Socket;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\Web\HttpServer;

final class WebNodeHttpTest extends TestCase
{
    protected function tearDown(): void
    {
        Loop::reset();
        parent::tearDown();
    }

    public function testNodeWorkbenchOverWebSocket(): void
    {
        $home = getenv('HOME');
        $dir = $home . '/web-node-' . bin2hex(random_bytes(4));
        mkdir($dir . '/.ssh', 0700, true);
        file_put_contents($dir . '/.ssh/config', "Host fixture\n IdentityFile ~/.ssh/private\n");
        $path = getenv('PATH');
        file_put_contents($dir . '/ssh', <<<'SH'
            #!/bin/sh
            case "$1" in
              -G) if [ -f "$HOME/fail" ]; then echo "secret diagnostic" >&2; exit 1; fi
                  cat "$HOME/.ssh/config"; printf 'serveraliveinterval 27\nserveralivecountmax 4\n'; exit ;;
            esac
            echo started >> "$HOME/opened"
            case " $* " in
              *" -tt "*) exec sleep 15 ;;
            esac
            SH);
        chmod($dir . '/ssh', 0700);
        putenv('PATH=' . $dir . ':' . $path);
        putenv('HOME=' . $dir);
        try {
            $this->exerciseWorkbench();
        } finally {
            putenv('HOME=' . $home);
            putenv('PATH=' . $path);
        }
    }

    private function exerciseWorkbench(): void
    {
        $port = 19891;
        $server = new HttpServer(sys_get_temp_dir(), $port, '127.0.0.1', Auth::inMemory(), login: \Pig\CodingAgent\Web\WebLogin::off());
        $server->start();

        $receivedEvents = [];

        Async::run(function () use ($port, $server, &$receivedEvents): void {
            $socket = Socket::connect('127.0.0.1', $port);

            // WebSocket handshake
            $key = base64_encode(random_bytes(16));
            $req = "GET /ws HTTP/1.1\r\n"
                . "Host: 127.0.0.1:{$port}\r\n"
                . "Upgrade: websocket\r\n"
                . "Connection: Upgrade\r\n"
                . "Sec-WebSocket-Key: {$key}\r\n"
                . "Sec-WebSocket-Version: 13\r\n\r\n";
            $socket->write($req);
            $resp = $socket->read(1024);
            $this->assertStringContainsString('101 Switching Protocols', $resp);

            // 1. Request node state
            $stateReq = json_encode([
                'type' => 'node_request',
                'action' => 'state',
                'requestId' => 'req-state-1',
            ]);
            $this->sendWsFrame($socket, (string) $stateReq);

            $state = json_decode($this->readWsFrame($socket), true);
            $this->assertSame('state', $state['event']);
            $this->assertSame(['ssh-config:fixture'], array_column($state['data']['nodes'], 'id'));
            $this->assertStringNotContainsString('private', json_encode($state, JSON_THROW_ON_ERROR));
            foreach (['save', 'delete', 'forget_host_key', 'trust'] as $action) {
                $this->sendWsFrame($socket, json_encode([
                    'type' => 'node_request', 'action' => $action, 'nodeId' => 'ssh-config:fixture',
                    'payload' => ['id' => 'ssh-config:fixture', 'host' => 'unexpected.example'],
                ], JSON_THROW_ON_ERROR));
                $failure = json_decode($this->readWsFrame($socket), true);
                $this->assertSame('failure', $failure['event']);
                $this->assertStringContainsString('read-only', $failure['message']);
            }
            file_put_contents(getenv('HOME') . '/.ssh/config', "Host updated\n");
            $this->sendWsFrame($socket, (string) $stateReq);
            $state = json_decode($this->readWsFrame($socket), true);
            $this->assertSame(['ssh-config:updated'], array_column($state['data']['nodes'], 'id'));

            $request = function (string $action, string $id, array $payload = []) use ($socket): array {
                $this->sendWsFrame($socket, json_encode([
                    'type' => 'node_request', 'action' => $action, 'nodeId' => 'ssh-config:updated',
                    'requestId' => $id, 'terminalId' => $id, 'clientId' => 'test-page', 'payload' => $payload,
                ], JSON_THROW_ON_ERROR));
                return json_decode($this->readWsFrame($socket), true, flags: JSON_THROW_ON_ERROR);
            };
            $opened = $request('terminal_open', 'first');
            $this->assertSame('result', $opened['event']);
            $this->assertSame(['interval' => 27, 'countMax' => 4], $opened['data']['keepAlive']);
            // The PTY exists before its command has exec'd.
            for ($i = 0; $i < 100 && !is_file(getenv('HOME') . '/opened'); $i++) {
                Async::delay(0.01);
            }
            file_put_contents(getenv('HOME') . '/.ssh/config', "Host updated\n HostName changed.example\n");
            foreach (['list', 'read', 'write', 'terminal_open'] as $action) {
                $reply = $request($action, 'second');
                $this->assertTrue($reply['targetChanged'], 'keep the original SSH process, reject a new target');
                $this->assertStringNotContainsString('changed.example', json_encode($reply, JSON_THROW_ON_ERROR));
            }
            $this->assertSame("started\n", file_get_contents(getenv('HOME') . '/opened'));
            $this->sendWsFrame($socket, '{"type":"terminal_kill","terminalId":"first"}');
            do {
                $reply = json_decode($this->readWsFrame($socket), true, flags: JSON_THROW_ON_ERROR);
            } while ($reply['type'] !== 'terminal_list');
            $listing = $request('list', 'released');
            $this->assertSame('result', $listing['event']);
            file_put_contents(getenv('HOME') . '/.ssh/config', "Host updated\n HostName another.example\n");
            $this->assertTrue($request('read', 'stale', ['target' => $listing['data']['target']])['targetChanged']);
            $this->assertSame("started\nstarted\n", file_get_contents(getenv('HOME') . '/opened'));

            touch(getenv('HOME') . '/fail');
            $failure = $request('terminal_open', 'broken');
            $this->assertSame('terminal_exit', $failure['type']);
            $this->assertStringNotContainsString('secret diagnostic', json_encode($failure, JSON_THROW_ON_ERROR));

            // 2. Save a node
            $saveReq = json_encode([
                'type' => 'node_request',
                'action' => 'save',
                'requestId' => 'req-save-1',
                'payload' => [
                    'id' => 'test-node-ws',
                    'name' => 'WS Node',
                    'group' => 'TestGroup',
                    'host' => '10.0.0.99',
                    'port' => 22,
                    'username' => 'testuser',
                    'auth' => 'key',
                ],
            ]);
            $this->sendWsFrame($socket, (string) $saveReq);

            // 3. Trust without a server-side offer must fail.
            $trustReq = json_encode([
                'type' => 'node_request',
                'action' => 'trust',
                'requestId' => 'req-trust-1',
                'nodeId' => 'test-node-ws',
                'payload' => [
                    'fingerprint' => 'SHA256:dummyfingerprint123',
                ],
            ]);
            $this->sendWsFrame($socket, (string) $trustReq);

            // 4. Delete node
            $delReq = json_encode([
                'type' => 'node_request',
                'action' => 'delete',
                'requestId' => 'req-del-1',
                'nodeId' => 'test-node-ws',
            ]);
            $this->sendWsFrame($socket, (string) $delReq);

            // Read responses
            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline) {
                $frame = $this->readWsFrame($socket);
                if ($frame !== null) {
                    $data = json_decode($frame, true);
                    if (is_array($data) && ($data['type'] ?? '') === 'node_event') {
                        $receivedEvents[] = $data;
                        if (($data['action'] ?? '') === 'delete' && ($data['event'] ?? '') === 'result') {
                            break;
                        }
                    }
                }
            }

            $actions = array_map(static fn (array $d) => $d['action'] ?? $d['event'] ?? '', $receivedEvents);
            $this->assertContains('state', $actions);
            $this->assertContains('save', $actions);
            $trust = array_values(array_filter($receivedEvents, static fn (array $m): bool => ($m['action'] ?? null) === 'trust'));
            $this->assertSame('failure', $trust[0]['event']);
            $this->assertContains('delete', $actions);

            $socket->close();
            $server->stop();
        });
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
