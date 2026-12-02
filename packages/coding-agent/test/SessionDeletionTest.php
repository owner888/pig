<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Cli\SessionList;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Session\JsonlSessionStore;
use Pig\CodingAgent\Session\SessionManager;
use RuntimeException;

final class SessionDeletionTest extends TestCase
{
    public function testRegisteredCleanupReceivesTargetMetadataBeforeLocalDeletion(): void
    {
        $root = sys_get_temp_dir() . '/pig-delete-hook-' . bin2hex(random_bytes(6));
        mkdir($root, 0700);
        $previous = SessionManager::sessionStore();
        SessionManager::useSessionStore(new JsonlSessionStore());
        ExtensionApi::forgetSessionDeletionHandlers();
        try {
            $file = $root . '/session.jsonl';
            $session = SessionManager::create($root, $file);
            $session->appendCustomEntry('fixture-linked', ['externalId' => 'fixture-one']);
            $session->appendCustomEntry('unrelated', ['externalId' => 'must not be handled']);
            $session->persist();
            $api = new ExtensionApi($root, 'fixture.php');
            $called = [];
            $api->registerSessionDeletionHandler('fixture-linked', static function (string $id, array $entries) use (&$called, $file): void {
                self::assertFileExists($file);
                $called = [$id, array_map(static fn ($entry) => $entry->data, $entries)];
            });
            self::assertNull(SessionList::deleteSessionFile($file));
            self::assertSame([$session->id, [['externalId' => 'fixture-one']]], $called);
            self::assertFileDoesNotExist($file);
        } finally {
            ExtensionApi::forgetSessionDeletionHandlers();
            SessionManager::useSessionStore($previous);
            foreach (glob($root . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($root);
        }
    }

    public function testCleanupFailureRetainsLocalSession(): void
    {
        $root = sys_get_temp_dir() . '/pig-delete-failure-' . bin2hex(random_bytes(6));
        mkdir($root, 0700);
        $previous = SessionManager::sessionStore();
        SessionManager::useSessionStore(new JsonlSessionStore());
        ExtensionApi::forgetSessionDeletionHandlers();
        try {
            $file = $root . '/session.jsonl';
            $session = SessionManager::create($root, $file);
            $session->appendCustomEntry('fixture-linked', ['externalId' => 'fixture-one']);
            $session->persist();
            $api = new ExtensionApi($root, 'fixture.php');
            $api->registerSessionDeletionHandler('fixture-linked', static fn () => throw new RuntimeException('Fixture cleanup refused'));
            self::assertSame('Fixture cleanup refused', SessionList::deleteSessionFile($file));
            self::assertFileExists($file);
        } finally {
            ExtensionApi::forgetSessionDeletionHandlers();
            SessionManager::useSessionStore($previous);
            foreach (glob($root . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($root);
        }
    }

    public function testStartupPickerDiscoversInstalledHandlerInIsolatedProcess(): void
    {
        $root = sys_get_temp_dir() . '/pig-delete-startup-' . bin2hex(random_bytes(6));
        mkdir($root, 0700);
        mkdir($root . '/home/extensions', 0700, true);
        mkdir($root . '/home/sessions', 0700, true);
        $marker = $root . '/cleanup.json';
        $env = [];
        foreach (['HOME' => $root . '/home', 'PIG_CODING_AGENT_DIR' => $root . '/home', 'PI_HOME' => $root . '/home', 'PIG_DELETE_TEST_MARKER' => $marker] as $key => $value) {
            $env[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        $previous = SessionManager::sessionStore();
        SessionManager::useSessionStore(new JsonlSessionStore());
        ExtensionApi::forgetSessionDeletionHandlers();
        try {
            file_put_contents($root . '/home/extensions/fixture.php', <<<'PHP'
<?php
return static function (\Pig\CodingAgent\Extensions\ExtensionApi $api): void {
    $api->registerSessionDeletionHandler('fixture-linked', static function (string $id, array $entries): void {
        file_put_contents(getenv('PIG_DELETE_TEST_MARKER'), json_encode([$id, $entries[0]->data]));
    });
};
PHP);
            $path = $root . '/home/sessions/test.jsonl';
            $session = SessionManager::create($root, $path);
            $session->appendCustomEntry('fixture-linked', ['externalId' => 'fixture-startup']);
            $session->persist();
            self::assertNull(SessionList::deleteSessionFile($path, discoverDeleteHandlers: true));
            self::assertFileDoesNotExist($path);
            self::assertSame([$session->id, ['externalId' => 'fixture-startup']], json_decode(file_get_contents($marker), true));
            self::assertSame([], ExtensionApi::sessionDeletionHandlers()); // no factories ran in the picker itself
        } finally {
            ExtensionApi::forgetSessionDeletionHandlers();
            SessionManager::useSessionStore($previous);
            foreach ($env as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
            $iter = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iter as $entry) {
                if ($entry->isDir() && !$entry->isLink()) {
                    rmdir($entry->getPathname());
                } else {
                    unlink($entry->getPathname());
                }
            }
            rmdir($root);
        }
    }
}
