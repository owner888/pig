<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;

/**
 * The web page's sizes are tokens (`--text-*`, `--radius-*` in `style.css`'s `:root`), so a new
 * piece looks like the old ones; docs/dev/design/web-ui.md says which is for what. Text sizes
 * are relative to the browser root, while corners use logical pixels. Direct px/rem font sizes
 * or px corners outside the tokens make the UI inconsistent.
 */
final class WebStyleTokensTest extends TestCase
{
    public function testFontSizesAndCornersAreTokens(): void
    {
        $assets = dirname(__DIR__) . '/src/Web/assets';
        $files = [
            ...glob($assets . '/css/*.css') ?: [],
            ...glob($assets . '/js/*.js') ?: [],
            ...glob($assets . '/js/components/*.js') ?: [],
            ...glob($assets . '/*.html') ?: [],
        ];
        $this->assertNotEmpty($files);

        $raw = [];
        foreach ($files as $file) {
            $text = (string) file_get_contents($file);
            // The font and layout tokens are declared once in `:root`.
            $text = (string) preg_replace('/^:root \{.*?^\s*\}/ms', '', $text);

            foreach (preg_split('/\R/', $text) ?: [] as $i => $line) {
                if (preg_match('/font-size:\s*[\d.]+(?:px|rem)|border-radius:\s*[\d.]+px/', $line) === 1) {
                    $raw[] = basename($file) . ': ' . trim($line);
                }
            }
        }

        $this->assertSame([], $raw, 'Use a size token (docs/dev/design/web-ui.md) instead of an absolute font or corner value.');
    }

    public function testTypographyFollowsRootAndConversationTextDoesNotShrinkAtNarrowWidths(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__) . '/src/Web/assets/css/style.css');
        foreach (['xs' => '0.75', 'sm' => '0.8125', 'base' => '0.875', 'md' => '1', 'lg' => '1.125', 'xl' => '1.5', 'prose' => '1', 'touch' => '1'] as $token => $value) {
            $this->assertStringContainsString("--text-{$token}: {$value}rem;", $css);
        }
        $this->assertDoesNotMatchRegularExpression('/(?:^|\})\s*html\s*\{[^}]*font-size:\s*[\d.]+px/s', $css, 'do not override the browser root preference');
        preg_match_all('/\.msg-block\s*\{([^}]*)\}/s', $css, $messages);
        $this->assertNotEmpty($messages[1]);
        foreach ($messages[1] as $rule) {
            if (str_contains($rule, 'font-size:')) {
                $this->assertStringContainsString('font-size: var(--text-prose);', $rule);
            }
        }
        preg_match_all('/#prompt-input\s*\{([^}]*)\}/s', $css, $prompts);
        $this->assertNotEmpty($prompts[1]);
        foreach ($prompts[1] as $rule) {
            if (str_contains($rule, 'font-size:')) {
                $this->assertStringContainsString('font-size: var(--text-touch);', $rule);
            }
        }
    }
}
