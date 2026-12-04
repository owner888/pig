<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;

final class WebAgentThinkingTest extends TestCase
{
    public function testThePageUsesLiveExternalThinkingWithoutChangingNativePreferences(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser code');
        }
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/fixtures/web-agent-thinking.mjs')
            . ' ' . escapeshellarg(dirname(__DIR__) . '/src/Web/assets/js') . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertStringContainsString('Web agent thinking: passed', implode("\n", $out));
    }
}
