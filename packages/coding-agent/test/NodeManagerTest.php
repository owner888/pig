<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\Async\Async;
use Pig\CodingAgent\Web\Node\HostKey;
use Pig\CodingAgent\Web\Node\NodeManager;
use Pig\CodingAgent\Web\Node\NodeProfile;

final class NodeManagerTest extends TestCase
{
    private const KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4';
    private const FP = 'SHA256:lA19YOwnA8sKEBzmWH//YfBfLIamgNX1CzTbbjRJ13M';

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/pig-test-node-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        if (is_file($this->tempDir . '/nodes.json')) {
            unlink($this->tempDir . '/nodes.json');
        }
        if (is_file($this->tempDir . '/nodes-secrets.json')) {
            unlink($this->tempDir . '/nodes-secrets.json');
        }
        if (is_dir($this->tempDir)) {
            rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    public function testLiveAliasesUseOpenSshWithoutCopyingProfilesOrResolvingOnDiscovery(): void
    {
        $home = getenv('HOME');
        $dir = $this->tempDir . '/.ssh';
        mkdir($dir, 0700);
        putenv('HOME=' . $this->tempDir);
        try {
            file_put_contents($dir . '/config', <<<'SSH'
                Include "nodes *.conf"
                Host one two !except *.example ? -option user@host # comment
                    HostName internal.example
                    IdentityFile ~/.ssh/private
                    ProxyJump jump
                Host *
                    User common
                Host=three ONE
                SSH);
            file_put_contents($dir . '/nodes a.conf', "Include config\nHost \"jump\" 123\n");
            $mgr = new NodeManager($this->tempDir);
            $nodes = $mgr->listNodes();
            $this->assertSame(['jump', '123', 'one', 'two', 'three'], array_column($nodes, 'name'));
            $this->assertStringNotContainsString('private', json_encode($nodes, JSON_THROW_ON_ERROR));
            $this->assertFileDoesNotExist($this->tempDir . '/nodes.json');
            $id = $nodes[2]['id'];
            $node = $mgr->getNode($id);
            $this->assertSame('config', $node->auth);
            $this->assertNull($mgr->checkHost($node));
            foreach ([true, false] as $terminal) {
                $cmd = $mgr->buildSshCommand($node, $terminal ? null : 'pwd', $terminal);
                $this->assertSame($terminal ? ['--', 'one'] : ['--', 'one', 'pwd'], array_slice($cmd, $terminal ? -2 : -3));
                $this->assertContains('StrictHostKeyChecking=yes', $cmd);
                $this->assertContains($terminal ? '-tt' : '-T', $cmd);
                $this->assertNotContains('-i', $cmd);
                $this->assertNotContains('-p', $cmd);
                $this->assertStringNotContainsString('ServerAlive', implode(' ', $cmd), 'never override an alias’s policy');
                $this->assertNotContains('UserKnownHostsFile=/dev/null', $cmd);
            }

            $mgr->saveNode(['name' => 'one', 'auth' => 'config']);
            $this->assertCount(1, json_decode(file_get_contents($this->tempDir . '/nodes.json'), true)['nodes']);
            $this->assertFalse($mgr->deleteNode($id));
            try {
                $mgr->saveNode(['id' => $id, 'host' => 'other.example']);
                $this->fail('Config nodes must be read-only');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('read-only', $e->getMessage());
            }
            file_put_contents($dir . '/config', "Host replacement\n");
            $this->assertNull($mgr->getNode($id));
            $this->assertSame(['one', 'replacement'], array_column($mgr->listNodes(), 'name'));
            $this->assertNotSame('config', $mgr->listNodes()[0]['auth']);
        } finally {
            putenv($home === false ? 'HOME' : 'HOME=' . $home);
            unlink($dir . '/nodes a.conf');
            unlink($dir . '/config');
            rmdir($dir);
        }
    }

    public function testChangingAnAliasBetweenReadAndSaveStopsTheUpload(): void
    {
        $home = getenv('HOME');
        $path = getenv('PATH');
        $dir = $this->tempDir . '/.ssh';
        mkdir($dir, 0700);
        $ssh = $this->tempDir . '/ssh';
        $file = $this->tempDir . '/remote';
        try {
            file_put_contents($ssh, <<<'SH'
                #!/bin/sh
                case "$1" in
                    -G) cat "$HOME/.ssh/config"; exit ;;
                esac
                for cmd do :; done
                exec /bin/sh -c "$cmd"
                SH);
            chmod($ssh, 0700);
            putenv('HOME=' . $this->tempDir);
            putenv('PATH=' . $this->tempDir . ':' . $path);
            file_put_contents($file, 'old');
            file_put_contents($dir . '/config', "Host live\n HostName one.example\n");
            $mgr = new NodeManager($this->tempDir);
            $node = $mgr->getNode('ssh-config:live');
            $this->assertContains('remote', array_column($mgr->listRemoteDir($node, $this->tempDir), 'name'));
            $target = $mgr->fileTarget($node);
            $this->assertSame('old', $mgr->readRemoteFile($node, $file));
            $original = hash('sha256', 'old');
            $mgr->writeRemoteFile($node, $file, 'new', $target, $original);
            try {
                $mgr->writeRemoteFile($node, $file, 'stale', $target, $original);
                $this->fail('A second editor must not overwrite the first save');
            } catch (\RuntimeException $e) {
                $this->assertSame(73, $e->getCode());
            }
            $this->assertSame('new', file_get_contents($file));
            file_put_contents($dir . '/config', "Host live\n HostName two.example\n");
            foreach ([$target, null] as $stale) {
                try {
                    $mgr->writeRemoteFile($node, $file, 'wrong server', $stale, hash('sha256', 'new'));
                    $this->fail('A changed or missing target must stop the write');
                } catch (\RuntimeException $e) {
                    $this->assertStringContainsString('target changed', $e->getMessage());
                }
            }
            $this->assertSame('new', file_get_contents($file));
        } finally {
            putenv($home === false ? 'HOME' : 'HOME=' . $home);
            putenv('PATH=' . $path);
            unlink($dir . '/config');
            rmdir($dir);
            unlink($file);
            unlink($ssh);
        }
    }

    public function testSaveAndRetrieveNode(): void
    {
        $mgr = new NodeManager($this->tempDir);

        $node = $mgr->saveNode([
            'id' => 'node-1',
            'name' => 'Test Server',
            'group' => 'Prod',
            'host' => '10.0.0.1',
            'port' => 2222,
            'username' => 'admin',
            'auth' => 'key',
            'keyPath' => '~/.ssh/id_ed25519',
        ], secret: 'mypassphrase');

        $this->assertSame('node-1', $node->id);
        $this->assertSame('Test Server', $node->name);
        $this->assertSame(2222, $node->port);

        // Reload fresh from disk
        $mgr2 = new NodeManager($this->tempDir);
        $retrieved = $mgr2->getNode('node-1');
        $this->assertNotNull($retrieved);
        $this->assertSame('Test Server', $retrieved->name);
        $this->assertSame('Prod', $retrieved->group);
        $this->assertSame(2222, $retrieved->port);

        $list = $mgr2->listNodes();
        $this->assertSame('node-1', $list[0]['id']);
        $this->assertTrue($list[0]['hasSecret']);
        $this->assertStringNotContainsString('mypassphrase', json_encode($list, JSON_THROW_ON_ERROR));
        $this->assertSame(0600, fileperms($this->tempDir . '/nodes.json') & 0777);
        $this->assertSame(0600, fileperms($this->tempDir . '/nodes-secrets.json') & 0777);
    }

    public function testTrustAndForgetFingerprint(): void
    {
        $mgr = new NodeManager($this->tempDir);
        $mgr->saveNode([
            'id' => 'node-fp',
            'name' => 'Fingerprint Node',
            'host' => '10.0.0.2',
        ]);

        $this->assertNull($mgr->getNode('node-fp')?->fingerprint);

        $path = getenv('PATH');
        $scan = $this->tempDir . '/ssh-keyscan';
        try {
            file_put_contents($scan, "#!/bin/sh\necho 'example.test " . self::KEY . "'\n");
            chmod($scan, 0700);
            putenv('PATH=' . $this->tempDir);
            $this->assertSame(self::FP, $mgr->checkHost($mgr->getNode('node-fp')));
            $mgr->trustFingerprint('node-fp', self::FP);
        } finally {
            putenv('PATH=' . $path);
            unlink($scan);
        }

        $mgr = new NodeManager($this->tempDir);
        $node = $mgr->getNode('node-fp');
        $this->assertSame(self::FP, $node->fingerprint);
        $this->assertNull($mgr->checkHost($node));
        $this->assertArrayNotHasKey('hostKey', $mgr->listNodes()[0]);
        $mgr->saveNode(['id' => 'node-fp', 'host' => $node->host, 'name' => 'Renamed']);
        $this->assertSame(self::KEY, $mgr->getNode('node-fp')->hostKey);
        $mgr->forgetFingerprint('node-fp');
        $this->assertNull($mgr->getNode('node-fp')->fingerprint);
        $this->assertNull($mgr->getNode('node-fp')->hostKey);
    }

    public function testOnlyAnOfferedKeyCanBeTrusted(): void
    {
        $mgr = new NodeManager($this->tempDir);
        $node = $mgr->saveNode(['id' => 'test', 'hostKey' => self::KEY, 'fingerprint' => self::FP]);
        $this->assertNull($node->hostKey);
        $this->assertNull($node->fingerprint);
        $this->expectException(\RuntimeException::class);
        $mgr->trustFingerprint('test', self::FP);
    }

    public function testLegacyFingerprintRequiresAnExactMatchAndNeverFallsBack(): void
    {
        $other = 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . str_repeat('y', 32));
        $scan = "example.test {$other}\nexample.test " . self::KEY;
        $this->assertSame(self::KEY, HostKey::fromScan($scan, self::FP)->key);
        $this->expectException(\RuntimeException::class);
        HostKey::fromScan("example.test {$other}", self::FP);
    }

    public function testKeyMismatchIsRefusedBeforeAnyFileOrTerminalCommand(): void
    {
        $mgr = new NodeManager($this->tempDir);
        $node = new NodeProfile('test', 'Test', fingerprint: 'SHA256:other', hostKey: self::KEY);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('does not match');
        $mgr->buildSshCommand($node, interactive: true);
    }

    public function testNoScanResultCannotGrantTrust(): void
    {
        $this->expectException(\RuntimeException::class);
        HostKey::fromScan('', null);
    }

    public function testUnverifiedFileOperationsAreRefusedBeforeStartingSsh(): void
    {
        $mgr = new NodeManager($this->tempDir);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Verify the SSH host key');
        $mgr->buildSshCommand(new NodeProfile('test', 'Test'), 'pwd');
    }

    public function testBuildSshCommand(): void
    {
        $mgr = new NodeManager($this->tempDir);
        $node = NodeProfile::fromArray([
            'id' => 'node-cmd',
            'name' => 'Cmd Node',
            'host' => 'remote.example.com',
            'port' => 2200,
            'username' => 'deploy',
            'auth' => 'key',
            'keyPath' => '/keys/id_rsa',
            'fingerprint' => self::FP,
            'hostKey' => self::KEY,
        ]);

        $cmd = $mgr->buildSshCommand($node, 'ls -la', interactive: true);

        $this->assertSame('ssh', $cmd[0]);
        $this->assertContains('-p', $cmd);
        $this->assertContains('2200', $cmd);
        $this->assertContains('StrictHostKeyChecking=yes', $cmd);
        $this->assertContains('KnownHostsCommand=/bin/echo pig-node ' . self::KEY, $cmd);
        $this->assertContains('HostKeyAlias=pig-node', $cmd);
        $this->assertContains('UserKnownHostsFile=/dev/null', $cmd);
        $this->assertContains('GlobalKnownHostsFile=/dev/null', $cmd);
        $this->assertContains('-S', $cmd);
        $this->assertContains('-i', $cmd);
        $this->assertContains('/keys/id_rsa', $cmd);
        $this->assertContains('-tt', $cmd);
        $this->assertContains('deploy@remote.example.com', $cmd);
        $this->assertContains('ServerAliveInterval=15', $cmd);
        $this->assertContains('ServerAliveCountMax=3', $cmd);
        $this->assertContains('ls -la', $cmd);
    }

    public function testAListingTooLargeForTheWorkbenchIsNotShownAsAPartialDirectory(): void
    {
        $path = getenv('PATH');
        $ssh = $this->tempDir . '/ssh';
        file_put_contents($ssh, "#!/bin/sh\nexec head -c 524289 /dev/zero\n");
        chmod($ssh, 0700);
        putenv('PATH=' . $this->tempDir . ':' . $path);
        try {
            $mgr = new NodeManager($this->tempDir);
            $node = new NodeProfile('test', 'Test', host: 'example.test', fingerprint: self::FP, hostKey: self::KEY);
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('SSH directory listing exceeds 512 KiB');
            Async::run(static fn () => $mgr->listRemoteDir($node, '/test'));
        } finally {
            putenv('PATH=' . $path);
            unlink($ssh);
        }
    }

    public function testRemoteSaveReportsTheActualSshResult(): void
    {
        $mgr = new NodeManager($this->tempDir);
        $node = new NodeProfile('test', 'Test', host: 'example.test', fingerprint: self::FP, hostKey: self::KEY);
        $path = getenv('PATH');
        $ssh = $this->tempDir . '/ssh';
        $copy = $this->tempDir . "/test 'file.txt";
        $link = $this->tempDir . '/link';
        try {
            // Run only the remote sh fragment, against this test's directory. No network.
            file_put_contents($ssh, <<<'SH'
                #!/bin/sh
                for cmd do :; done
                exec /bin/sh -c "$cmd"
                SH);
            chmod($ssh, 0700);
            putenv('PATH=' . $this->tempDir . ':' . $path);
            file_put_contents($copy, 'original');
            chmod($copy, 0640);
            symlink($copy, $link);
            Async::run(function () use ($mgr, $node, $ssh, $copy, $link): void {
                $target = $mgr->fileTarget($node);
                foreach (["abc\0xyz", "\xff\xfeinvalid"] as $binary) {
                    file_put_contents($copy, $binary);
                    try {
                        $mgr->readRemoteFile($node, $copy);
                        $this->fail('Binary file was accepted');
                    } catch (\RuntimeException $e) {
                        $this->assertStringContainsString('UTF-8', $e->getMessage());
                    }
                }
                file_put_contents($copy, 'original');
                $mgr->writeRemoteFile($node, $copy, '', $target, hash('sha256', 'original'));
                $this->assertSame('', file_get_contents($copy));
                $text = str_repeat("你好\n", 50000);
                $mgr->writeRemoteFile($node, $copy, $text, $target, hash('sha256', ''));
                $this->assertSame($text, $mgr->readRemoteFile($node, $copy));
                clearstatcache();
                $this->assertSame(0640, fileperms($copy) & 0777);
                try {
                    $mgr->writeRemoteFile($node, $link, 'not a regular file', $target, hash('sha256', $text));
                    $this->fail('Must not replace a symlink');
                } catch (\RuntimeException $e) {
                    $this->assertSame('SSH write failed', $e->getMessage());
                }

                // The comparison must happen on the remote end after staging, not just before the upload.
                file_put_contents($ssh, <<<'SH'
                    #!/bin/sh
                    for cmd do :; done
                    printf changed > "$(dirname "$0")/test 'file.txt"
                    exec /bin/sh -c "$cmd"
                    SH);
                try {
                    $mgr->writeRemoteFile($node, $copy, 'stale', $target, hash('sha256', $text));
                    $this->fail('A changed file must remain untouched');
                } catch (\RuntimeException $e) {
                    $this->assertSame(NodeManager::FILE_CONFLICT, $e->getCode());
                }
                $this->assertSame('changed', file_get_contents($copy));
                $this->assertSame([], glob($this->tempDir . '/.pig-lock-*'));
                file_put_contents($copy, $text);

                // A clean EOF after a partial upload must not commit the truncated file.
                file_put_contents($ssh, <<<'SH'
                    #!/bin/sh
                    for cmd do :; done
                    head -c 4 | /bin/sh -c "$cmd"
                    SH);
                try {
                    $mgr->writeRemoteFile($node, $copy, 'incomplete transfer', $target, hash('sha256', $text));
                    $this->fail('A short upload must fail');
                } catch (\RuntimeException $e) {
                    $this->assertSame('SSH write failed', $e->getMessage());
                }
                $this->assertSame($text, file_get_contents($copy));
                $this->assertSame([], glob($this->tempDir . '/.pig-save.*'));
            });
        } finally {
            putenv('PATH=' . $path);
            unlink($link);
            unlink($copy);
            unlink($ssh);
        }
    }

    public function testFileSizeLimitExceeded(): void
    {
        $mgr = new NodeManager($this->tempDir);
        $node = NodeProfile::fromArray([
            'id' => 'node-limit',
            'name' => 'Limit Node',
            'host' => '127.0.0.1',
        ]);

        $oversizedText = str_repeat('A', NodeManager::MAX_FILE_SIZE + 10);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('文件超过 512 KiB 限制');

        $mgr->writeRemoteFile($node, '/tmp/huge.txt', $oversizedText, null, '');
    }
}
