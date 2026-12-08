<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Rpc\RpcUi;
use Pig\CodingAgent\Theme\Themes;
use Pig\CodingAgent\Web\ThemeStylesheet;
use Pig\Tui\Images\TerminalImage;

/**
 * The page's half of an extension's `$ctx->ui`: `hooks.js` run under Node against the requests
 * `RpcUi` really sends — widgets above and below the prompt, statuses, the title, the levels of
 * `notify`, a dialog's countdown, colours drawn in the page's theme, an extension's `setTheme()` —
 * so the page and the protocol cannot drift apart unseen.
 */
final class WebExtensionUiTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
    }

    #[\Override]
    protected function tearDown(): void
    {
        TerminalImage::setCapabilityOverrides([]);
        Themes::initTheme('dark');
        Loop::reset();
    }

    public function testReloadClearsOnlyTheOutstandingExtensionDecorations(): void
    {
        $sent = [];
        $ui = new RpcUi(static function (array $line) use (&$sent): void { $sent[] = $line; });
        $ui->setStatus('old-status', 'visible');
        $ui->setStatus('already-cleared', 'briefly');
        $ui->setStatus('already-cleared', null);
        $ui->setWidget('old-widget', ['visible']);
        $ui->setWidget('old-workspace', ['visible'], ['placement' => 'workspace', 'title' => 'Tasks']);
        $sent = [];
        $ui->clearExtensionDecorations();
        $this->assertSame(['setStatus', 'setWidget', 'setWidget'], array_column($sent, 'method'));
        $this->assertSame('old-status', $sent[0]['statusKey']);
        $this->assertArrayNotHasKey('statusText', $sent[0]);
        $this->assertSame('old-widget', $sent[1]['widgetKey']);
        $this->assertArrayNotHasKey('widgetLines', $sent[1]);
        $this->assertSame('old-workspace', $sent[2]['widgetKey']);
        $this->assertArrayNotHasKey('widgetLines', $sent[2]);
        $ui->clearExtensionDecorations();
        $this->assertCount(3, $sent);
    }

    public function testWorkspaceIsClearedBeforeTheNewSessionPublishesItsSections(): void
    {
        $sent = [];
        $ui = new RpcUi(static function (array $line) use (&$sent): void { $sent[] = $line; });
        $ui->setWidget('inline', ['retained']);
        $ui->setWidget('old', ['previous'], ['placement' => 'workspace', 'title' => '']);
        $this->assertSame('old', $sent[1]['widgetTitle']);
        $api = new \Pig\CodingAgent\Extensions\ExtensionApi();
        $api->on('session_start', static function ($event, $ctx): void {
            $ctx->ui->setWidget('new', ['current'], ['placement' => 'workspace']);
        });
        $runner = new \Pig\CodingAgent\Extensions\ExtensionRunner([
            new \Pig\CodingAgent\Extensions\LoadedExtension('fixture.php', 'fixture.php', 'fixture', $api),
        ]);
        $runner->initialize(static fn () => null, ui: $ui);
        $sent = [];
        $runner->emit(new \Pig\CodingAgent\Extensions\Events\SessionStartEvent('new'));
        $this->assertSame(['old', 'new'], array_column($sent, 'widgetKey'));
        $this->assertArrayNotHasKey('widgetLines', $sent[0]);
        $this->assertSame(['current'], $sent[1]['widgetLines']);
        $ui->clearWorkspace();
        $this->assertSame('new', $sent[2]['widgetKey']);
        $this->assertCount(3, $sent);
    }

    public function testRpcSelectAndConfirmRespectDialogSignalOptions(): void
    {
        $sent = [];
        $ui = new RpcUi(static function (array $line) use (&$sent): void { $sent[] = $line; });
        foreach (['select', 'confirm'] as $kind) {
            $controller = new \Pig\Async\AbortController();
            $answer = Async::run(static function () use ($ui, $kind, $controller): mixed {
                Async::spawn(static function () use ($controller): void {
                    Async::delay(0.02);
                    $controller->abort('fixture cancelled');
                });
                $opts = ['signal' => $controller->signal, 'timeout' => 1000];
                return $kind === 'select' ? $ui->select('Pick', ['yes'], $opts) : $ui->confirm('Confirm', 'really?', $opts);
            });
            $this->assertSame($kind === 'select' ? null : false, $answer);
            $this->assertFalse($ui->isWaiting());
            $this->assertSame($kind, end($sent)['method']);
            $ui->answer(['id' => end($sent)['id'], 'confirmed' => true, 'value' => 'yes']);
            $this->assertFalse($ui->isWaiting(), 'a late reply cannot revive a cancelled request');
        }
    }

    public function testThePageKeepsWhatTheTerminalWouldDraw(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser code');
        }

        $sent = [];
        $ui = new RpcUi(static function (array $line) use (&$sent): void {
            $sent[] = $line;
        });

        $ui->setWidget('progress', ['step 1 of 3']);
        $ui->setWidget('plain', ['one', 'two'], ['placement' => 'above']);
        $ui->setWidget('colour', ["\e[31mred\e[39m text"], ['placement' => 'below']);
        $ui->setWidget('gone', ['soon cleared']);
        $ui->setWidget('gone', null);
        $ui->setWidget('progress', ['step 2 of 3']);
        $ui->setWidget('todo', ['one'], ['placement' => 'workspace', 'title' => 'Todo']);
        $ui->setWidget('review', ['waiting'], ['placement' => 'workspace', 'title' => 'Review']);
        $ui->setWidget('todo', ['two'], ['placement' => 'workspace', 'title' => 'Todo']);
        $ui->setStatus('mcp', 'mcp: 2 servers');
        $ui->setStatus('build', 'building');
        $ui->setStatus('build', null);
        $ui->setStatus('lint', "\e[32mlint ok\e[39m");
        $ui->setTitle('pig — building');

        // The page draws in `dark` and has said so: a status coloured with the theme is in the
        // page's own `--color-success`, and an extension's `setTheme()` is a request the page applies.
        $ui->useHostTheme('dark');
        $ui->setStatus('themed', Themes::theme()->fg('success', 'ok'));
        $this->assertSame(['success' => true], $ui->setTheme('light'));

        $notifies = [];
        foreach (['info', 'warning', 'error'] as $level) {
            $ui->notify("said at {$level}", $level);
            $notifies[] = end($sent);
        }

        // Two dialogs, asked and left unanswered: only the request each sends matters here.
        Async::spawn(static fn () => $ui->select('Pick one', ['a', 'b'], ['timeout' => 1500]));
        Async::spawn(static fn () => $ui->confirm('Sure?', 'really'));
        Loop::get()->delay(0.0, static fn () => null);
        Loop::get()->tick();

        $hex = ThemeStylesheet::tokens('dark')['success'];
        $fixture = [
            'successRgb' => sprintf('rgb(%d, %d, %d)', hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))),
            'requests' => $sent,
            'notifies' => $notifies,
            // `RpcMode::loadedResources()`' shape (`RpcModeTest` holds it to this): no prompt templates here.
            'resources' => [
                'context' => [['name' => 'AGENTS.md', 'path' => '~/.pig/agent/AGENTS.md'], ['name' => 'AGENTS.md', 'path' => '/work/app/AGENTS.md']],
                'skills' => ['release'],
                'prompts' => [],
                'extensions' => ['deploy.php', 'pig-antigravity'],
                'tools' => ['read', 'bash', 'codemode'],
            ],
            // `RpcMode::commands()`' shape: an extension's command, a prompt template, a skill.
            'commands' => ['commands' => [
                ['name' => 'deploy', 'description' => 'Ship it', 'source' => 'extension'],
                ['name' => 'review', 'description' => 'Review a file', 'source' => 'prompt'],
                ['name' => 'skill:release', 'description' => 'Cut a release', 'source' => 'skill'],
                ['name' => '', 'source' => 'extension'],
            ]],
        ];

        $this->assertContains('select', array_column($sent, 'method'), 'the dialogs were asked');

        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/fixtures/web-extension-ui.mjs')
            . ' ' . escapeshellarg((string) realpath(__DIR__ . '/../src/Web/assets/js'))
            . ' ' . escapeshellarg(base64_encode(json_encode($fixture, JSON_THROW_ON_ERROR))) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertStringContainsString('Web hook ui: passed', implode("\n", $out));
    }
}
