<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;

/**
 * Android Chrome has no `Notification` constructor for a page: it throws, and a phone with permission
 * granted, over https, showed nothing. The page's notifications go through its service worker
 * (`sw.js`, `attention.js`), and nothing in the page's scripts goes back to the constructor.
 */
final class WebNotificationTest extends TestCase
{
    public function testNotificationsGoThroughTheServiceWorker(): void
    {
        $js = dirname(__DIR__) . '/src/Web/assets/js';
        $files = [...glob($js . '/*.js') ?: [], ...glob($js . '/components/*.js') ?: []];
        $this->assertNotEmpty($files);

        $constructed = [];
        foreach ($files as $file) {
            if (preg_match('/new\s+Notification\s*\(/', (string) file_get_contents($file)) === 1) {
                $constructed[] = basename($file);
            }
        }
        $this->assertSame([], $constructed, 'Show a notification with `registration.showNotification()` (attention.js), not the `Notification` constructor.');

        $this->assertFileExists($js . '/sw.js');
        $attention = (string) file_get_contents($js . '/attention.js');
        $sw = (string) file_get_contents($js . '/sw.js');
        $this->assertStringContainsString('register("/assets/js/sw.js", { updateViaCache: "none" })', $attention);
        $this->assertStringContainsString('export function showNotification(', $attention);
        $this->assertStringContainsString('pushed && pushing', $attention);
        $this->assertStringContainsString('"pointerdown"', $attention);
        $this->assertStringNotContainsString('tag: title', $attention, 'Do not reuse title as tag: macOS UNUserNotificationCenter ignores renotify and suppresses banners on replacement.');
        $this->assertStringNotContainsString('message.tag || title', $sw, 'Do not default push tag to title: macOS UNUserNotificationCenter suppresses banners on replacement.');
        $this->assertStringContainsString('skipWaiting()', $sw);
        $this->assertStringContainsString('notificationclick', $sw);
    }
}
