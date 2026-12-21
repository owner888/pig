<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;

/** Prompt keyboard behavior, run under Node against the real browser module. */
final class WebKeyboardTest extends TestCase
{
    public function testPromptAndPageKeyboardShortcuts(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser code');
        }

        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/fixtures/web-keyboard.mjs')
            . ' ' . escapeshellarg((string) realpath(__DIR__ . '/../src/Web/assets')) . ' 2>&1', $out, $code);

        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertStringContainsString('Web keyboard: passed', implode("\n", $out));
    }
}
