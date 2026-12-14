<?php

declare(strict_types=1);

use Pig\Async\Async;
use Pig\CodingAgent\Config;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionLoader;
use Pig\CodingAgent\Packages\PackageManager;
use Pig\CodingAgent\Session\JsonlSessionStore;
use Pig\CodingAgent\Session\SessionDeletion;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Settings;

// Internal helper for the startup session picker, which runs before extension loading.
foreach ([__DIR__ . '/../vendor/autoload.php', __DIR__ . '/../../../autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require $autoload;
        break;
    }
}

try {
    $error = Async::run(static function () use ($argv): ?string {
        $store = SessionManager::sessionStore();
        $path = $argv[1] ?? '';
        $canonical = $store instanceof JsonlSessionStore ? $store->canonical($path) : null;
        if ($canonical === null) {
            return 'Invalid local session for external cleanup';
        }
        // Only the person's installed extensions/packages. A session file cannot cause its
        // project's code to execute, even when its original workspace no longer exists.
        $cwd = Config::home();
        $settings = Settings::load($cwd, projectTrusted: false);
        ExtensionApi::useSettings($settings);
        ob_start();
        try {
            $resources = (new PackageManager($cwd, $settings))->resolve(static fn (): string => 'skip');
            [, $problems] = ExtensionLoader::load(
                $cwd,
                $settings->extensionResources($cwd),
                projectTrusted: false,
                disabled: $settings->disabledExtensions(),
                packageExtensions: static fn (): array => $resources->enabledResources('extensions'),
            );
        } finally {
            ob_end_clean();
        }
        if ($problems !== [] && ExtensionApi::sessionDeletionHandlers() === []) {
            return 'Could not load installed session cleanup extensions: ' . $problems[0]->toText();
        }
        return SessionDeletion::before($store, $canonical);
    });
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}
echo json_encode(['error' => $error], JSON_THROW_ON_ERROR), "\n";
exit($error === null ? 0 : 1);
