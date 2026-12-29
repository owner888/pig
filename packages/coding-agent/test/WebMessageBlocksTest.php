<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\Agent\AgentToolResult;
use Pig\Agent\MessageEndEvent;
use Pig\Agent\ToolExecutionStartEvent;
use Pig\Agent\ToolExecutionUpdateEvent;
use Pig\Agent\ToolExecutionEndEvent;
use Pig\Ai\Api;
use Pig\Ai\AssistantMessage;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\ToolCall;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\Usage;
use Pig\Ai\UserMessage;
use Pig\CodingAgent\Rpc\RpcEvents;
use Pig\CodingAgent\Rpc\RpcToolExecutionRenderer;
use Pig\CodingAgent\Web\WebToolPresentation;
use Pig\CodingAgent\Session\CompactionEndEvent;
use Pig\CodingAgent\Session\CompactionResult;
use Pig\CodingAgent\Session\BashExecutionMessage;
use Pig\CodingAgent\Session\BranchSummaryEntry;
use Pig\CodingAgent\Session\CompactionEntry;
use Pig\CodingAgent\Session\CustomMessage;
use Pig\CodingAgent\Session\SessionCodec;
use Pig\CodingAgent\Session\ToolExecutionRecord;

/** Run the actual browser renderers with the messages PHP actually sends, not invented JSON. */
final class WebMessageBlocksTest extends TestCase
{
    public function testReplayAndLiveEventsKeepTheSameMessagesAndResultDetails(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser renderers');
        }

        $compaction = new CompactionEntry('A **summary**', tokensBefore: 256653, timestamp: 101);
        $branch = new BranchSummaryEntry('A branch handover', fromHook: true, timestamp: 102);
        $hook = new CustomMessage('build', [new TextContent("one\ntwo\nthree\nfour\nfive\nsix")], timestamp: 103);
        $hidden = new CustomMessage('secret', [new TextContent('do not display')], display: false, timestamp: 104);
        $assistant = new AssistantMessage([
            new ToolCall('edit1', 'edit', ['path' => 'a.php', 'oldText' => 'preview-old', 'newText' => 'preview-new']),
            new ToolCall('read1', 'read', ['path' => 'a.php']),
            new ToolCall('write1', 'write', ['path' => 'b.php', 'content' => 'written contents']),
        ], Api::AnthropicMessages, 'anthropic', 'test', new Usage(), StopReason::ToolUse);
        // A `/skill:deploy ship it` prompt as the session records it — the TUI's
        // `SkillInvocationMessageComponent` draws it collapsed, and so must the page.
        $skill = new UserMessage("<skill name=\"deploy\" location=\"/skills/deploy/SKILL.md\">\n# Deploy\n\nrun the pipeline\n</skill>\n\nship it");
        $messages = [
            new UserMessage('**question**'),
            $skill,
            $compaction, $branch, $hook, $hidden, $assistant,
            new ToolResultMessage('edit1', 'edit', [new TextContent('Edited')], details: ['diff' => "-1 actual-old\n+1 actual-new"]),
            new ToolResultMessage('read1', 'read', [new TextContent('file excerpt')], details: ['notice' => 'Use offset=6 to continue']),
            new ToolResultMessage('write1', 'write', [new TextContent('Wrote 16 bytes')]),
            new BashExecutionMessage('exit 3', '', 3, timestamp: 105),
            new BashExecutionMessage('seq 2500', 'tail', 0, truncated: true, fullOutputPath: '/tmp/pig-output.txt', timestamp: 106),
            new BashExecutionMessage('sleep 5', '', null, cancelled: true, timestamp: 107),
        ];
        $toolEvents = [];
        $renderer = new RpcToolExecutionRenderer(static function (array $event) use (&$toolEvents): void {
            $toolEvents[] = $event;
        });
        $renderer->start(new ToolExecutionStartEvent('live1', 'bash', ['command' => 'echo hello']));
        $renderer->update(new ToolExecutionUpdateEvent('live1', 'bash', ['command' => 'echo hello'], new AgentToolResult([new TextContent('working')], ['progress' => 0.5])));
        $renderer->start(new ToolExecutionStartEvent('live1/1', 'read', ['path' => 'a.php'], 'live1'));
        $renderer->finish(new ToolExecutionEndEvent('live1/1', 'read', new AgentToolResult([new TextContent('file excerpt')]), false, 12, 'live1'));
        $renderer->finish(new ToolExecutionEndEvent('live1', 'bash', new AgentToolResult([new TextContent('hello')], ['exitCode' => 0]), false, 1500));
        $history = WebToolPresentation::event(['type' => 'response', 'command' => 'get_messages', 'data' => ['messages' => array_map(SessionCodec::encode(...), $messages)]], '/project');
        $fixture = [
            'toolEvents' => array_map(static fn (array $event): array => WebToolPresentation::event($event, '/project'), $toolEvents),
            'messages' => $history['data']['messages'],
            'previews' => array_map(static fn (array $args): array => WebToolPresentation::call('edit', $args, '/project'), [
                ['path' => 'a.php', 'oldText' => 'preview-old', 'newText' => 'preview-new'],
                ['path' => 'a.php', 'edits' => [['oldText' => 'first-old', 'newText' => 'first-new'], ['oldText' => 'second-old', 'newText' => 'second-new']]],
                ['path' => 'a.php', 'edits' => '[{"oldText":"json-old","newText":"json-new"}]'],
                ['path' => 'a.php', 'edits' => [['oldText' => 'half']]],
            ]),
            'bashNotes' => WebToolPresentation::result('bash', ['exitCode' => 3, 'fullOutputPath' => '/tmp/full.txt']),
            'durableMessage' => WebToolPresentation::message(SessionCodec::encode(ToolExecutionRecord::message(
                new ToolExecutionStartEvent('live1', 'bash', ['command' => 'echo hello']),
                new ToolExecutionEndEvent('live1', 'bash', new AgentToolResult([new TextContent('hello')], ['exitCode' => 0]), false, 1500),
            )), '/project'),
            'displayPrompt' => SessionCodec::encode(new CustomMessage('external-prompt', [], details: ['displayMessage' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'external question']], 'replayOnly' => true]])),
            'displayReply' => SessionCodec::encode(new CustomMessage('external-reply', [], details: ['displayMessage' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'external answer']]]])),
            'events' => [
                RpcEvents::encode(new MessageEndEvent($hook)),
                RpcEvents::encode(new MessageEndEvent($hidden)),
                RpcEvents::encode(new CompactionEndEvent('overflow', new CompactionResult('A **summary**', 'kept0001', 256653, 1200), false, true, summary: $compaction)),
                RpcEvents::encode(new MessageEndEvent($compaction)),
            ],
        ];
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/fixtures/web-message-blocks.mjs')
            . ' ' . escapeshellarg(realpath(__DIR__ . '/../src/Web/assets/js'))
            . ' ' . escapeshellarg(base64_encode(json_encode($fixture, JSON_THROW_ON_ERROR))) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertStringContainsString('Web message blocks: passed', implode("\n", $out));
    }

    public function testPresentationKeepsTheWireDataAndNormalizesTheSameCallInHistory(): void
    {
        $args = ['path' => 'file.php', 'edits' => [['oldText' => 'one', 'newText' => 'two']]];
        $start = RpcEvents::encode(new ToolExecutionStartEvent('one', 'edit', $args));
        $live = WebToolPresentation::event($start, '/project');
        $history = WebToolPresentation::message(['role' => 'assistant', 'content' => [['type' => 'toolCall', 'id' => 'one', 'name' => 'edit', 'arguments' => $args]]], '/project');
        $this->assertSame(['title' => 'edit file.php', 'edits' => true], $live['presentation']);
        $this->assertSame($live['presentation'], $history['content'][0]['presentation']);
        unset($live['presentation']);
        $this->assertSame($start, $live);

        $details = ['fullOutputPath' => '/tmp/output.txt', 'truncation' => ['truncated' => true, 'truncatedBy' => 'lines', 'outputLines' => 1, 'totalLines' => 2]];
        $end = RpcEvents::encode(new ToolExecutionEndEvent('two', 'bash', new AgentToolResult([new TextContent("hello\n\n[Full output: /tmp/output.txt]")], $details), false));
        $live = WebToolPresentation::event($end, '/project');
        $this->assertSame("\n\n[Full output: /tmp/output.txt]", $live['presentation']['outputSuffix']);
        $history = WebToolPresentation::message(['role' => 'toolResult', 'toolName' => 'bash', 'content' => $end['result']['content'], 'details' => $details], '/project');
        $this->assertSame($live['presentation'], $history['presentation']);
        unset($live['presentation']);
        $this->assertSame($end, $live);
    }

    public function testStreamingTextPaintsOncePerFrameAndCannotLandInAnotherTab(): void
    {
        $result = $this->runAppJs(<<<'JS'
            const frames = new Map(), drawn = [];
            let sequence = 0, renderingTab = null, active = null;
            const requestAnimationFrame = f => { frames.set(++sequence, f); return sequence; };
            const cancelAnimationFrame = id => frames.delete(id);
            const paint = () => { const callbacks = [...frames.values()]; frames.clear(); callbacks.forEach(f => f()); };
            const drawStreamingText = () => drawn.push(renderingTab.currentAssistantText);
            const Tab = eval('(' + src.match(/class Tab \{[\s\S]*?\n    \}/)[0] + ')');
            const tab = active = Object.assign(Object.create(Tab.prototype), { textFrame: null, currentAssistantText: '' });
            const delta = s => { tab.currentAssistantText += s; tab.queueText(); };
            delta('a'); delta('b'); delta('c');
            const count = frames.size;
            paint();
            delta('d');
            active = {};
            paint();
            const hidden = [...drawn];
            active = tab;
            tab.flushText();
            delta('e');
            tab.flushText(); // message_end before the next paint
            paint();
            delta('discard');
            tab.cancelText(); // reload, markStale or close
            paint();
            console.log(JSON.stringify({ count, hidden, drawn, pending: frames.size }));
            JS);

        self::assertSame(1, $result['count']);
        self::assertSame(['abc'], $result['hidden']);
        self::assertSame(['abc', 'abcd', 'abcde'], $result['drawn']);
        self::assertSame(0, $result['pending']);
    }

    public function testADrawnPartIsCutBetweenCallsWhenThePromptIsFarBack(): void
    {
        // `cutBefore()` in app.js, run as it is: a user message within reach is still where the
        // cut goes; one prompt and then a long run is cut at a call, never before a result.
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser code');
        }

        $script = <<<'JS'
            const fs = require('fs');
            const src = fs.readFileSync(process.argv[1], 'utf8');
            const fn = src.match(/function cutBefore\(msgs, end, count\) \{[\s\S]*?\n    \}/)[0];
            const cutBefore = eval('(' + fn + ')');
            const roles = (list) => list.map((role) => ({ role }));
            const run = roles(['user', ...Array.from({ length: 100 }, (_, i) => (i % 2 ? 'toolResult' : 'assistant')), 'assistant']);
            const near = roles(['user', 'assistant', 'user', 'assistant', 'toolResult', 'assistant']);
            const out = { run: cutBefore(run, run.length, 10), near: cutBefore(near, near.length, 3), roleAtRun: null };
            out.roleAtRun = run[out.run].role;
            console.log(JSON.stringify(out));
            JS;
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' -e ' . escapeshellarg($script) . ' ' . escapeshellarg(realpath(__DIR__ . '/../src/Web/assets/js/app.js')) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $result = json_decode(implode('', $out), true);

        $this->assertSame(2, $result['near'], 'the user message within reach');
        $this->assertSame('assistant', $result['roleAtRun']);
        $this->assertGreaterThan(80, $result['run'], 'about ten from the end, not back at the prompt');
    }

    public function testCompactionStatusSeparatesTheFinishedReplyFromTheSummaryAndFollowsTheTab(): void
    {
        $result = $this->runAppJs(<<<'JS'
            const banner = { textContent: '', style: {} };
            const document = { getElementById: id => id === 'compaction-status' ? banner : null };
            const t = key => key;
            const first = { compaction: null }, second = { compaction: null };
            let active = first;
            const draw = eval('(' + src.match(/function drawCompactionStatus\(\) \{[\s\S]*?\n    \}/)[0] + ')');
            const eventBody = src.match(/\} else if \(evt\.type === "compaction_start"\) \{([\s\S]*?)(?=\n        if \(evt\.result\))/)[1];
            const update = new Function('evt', 'tab', 'active', 'drawCompactionStatus', 'if (evt.type === "compaction_start") {' + eventBody + '}');
            const seen = [];
            update({ type: 'compaction_start', afterReply: true }, first, active, draw);
            seen.push(banner.textContent);
            update({ type: 'compaction_start', reason: 'threshold' }, second, active, draw);
            seen.push(banner.textContent);
            active = second;
            draw();
            seen.push(banner.textContent);
            update({ type: 'compaction_end' }, second, active, draw);
            seen.push(banner.style.display);
            // The same start event from get_state (reconnecting part-way through the summary).
            active = { compaction: first.compaction };
            draw();
            seen.push(banner.textContent);
            console.log(JSON.stringify({ seen }));
            JS);

        self::assertSame([
            'compacting_after_reply', 'compacting_after_reply', 'compacting_banner', 'none', 'compacting_after_reply',
        ], $result['seen']);
    }

    public function testARetryBannerCountsDownLikeTheTerminalsAndGoesWhenTheRetryStarts(): void
    {
        // `showRetryBanner()` in app.js, run as it is, against a fake clock and banner: upstream's
        // `CountdownTimer` — the seconds rounded up, one fewer each second, never below 0.
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser code');
        }

        $script = <<<'JS'
            const fs = require('fs');
            const src = fs.readFileSync(process.argv[1], 'utf8');
            const from = src.indexOf('    function showStatusBanner(text');
            const to = src.indexOf('\n    }\n', src.indexOf('    function hideStatusBanner()')) + 7;
            const block = src.slice(from, to).replace(/^    \/\/ A page that cannot reach pig[\s\S]*?(?=    function hideStatusBanner)/m, '');
            const banner = { innerText: '', dataset: {}, style: {} };
            const document = { getElementById: () => banner };
            const t = (key, v) => `${v.delay}s ${v.attempt}/${v.maxAttempts} ${v.error}`;
            let intervals = [];
            const setInterval = (fn) => { intervals.push(fn); return intervals.length; };
            const clearInterval = (id) => { intervals[id - 1] = null; };
            const tick = () => intervals.forEach((fn) => fn && fn());
            eval(block + '; globalThis.api = { showRetryBanner, hideRetryBanner, showStatusBanner, hideStatusBanner };');
            const seen = [];
            api.showRetryBanner({ delayMs: 1500, attempt: 1, maxAttempts: 3, errorMessage: 'fetch failed' });
            seen.push(banner.innerText); tick(); seen.push(banner.innerText); tick(); seen.push(banner.innerText); tick(); seen.push(banner.innerText);
            const stoppedAtZero = intervals.every((fn) => fn === null);
            api.showRetryBanner({ delayMs: 5000, attempt: 2, maxAttempts: 3, errorMessage: 'x' });
            api.hideStatusBanner();
            const stoppedByHide = intervals.every((fn) => fn === null);
            const hidden = banner.style.display;
            // The retry starting takes its banner down; another banner it leaves alone.
            api.showRetryBanner({ delayMs: 2000, attempt: 1, maxAttempts: 3, errorMessage: 'x' });
            api.hideRetryBanner();
            const goneWhenRetryStarts = banner.style.display;
            api.showStatusBanner('compacting', 'info');
            api.hideRetryBanner();
            console.log(JSON.stringify({ seen, stoppedAtZero, stoppedByHide, hidden, goneWhenRetryStarts, otherKept: banner.innerText }));
            JS;
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' -e ' . escapeshellarg($script) . ' ' . escapeshellarg(realpath(__DIR__ . '/../src/Web/assets/js/app.js')) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $result = json_decode(implode('', $out), true);

        $this->assertSame(['2s 1/3 fetch failed', '1s 1/3 fetch failed', '0s 1/3 fetch failed', '0s 1/3 fetch failed'], $result['seen'], '1.5s is 2, rounded up as the terminal does');
        $this->assertTrue($result['stoppedAtZero'], 'no tick left once it reaches 0');
        $this->assertTrue($result['stoppedByHide'], 'the banner going away stops its countdown');
        $this->assertSame('none', $result['hidden']);
        $this->assertSame('none', $result['goneWhenRetryStarts'], 'the retry starting takes it down, as the terminal\'s Working replaces it');
        $this->assertSame('compacting', $result['otherKept'], 'and only a retry banner');
    }

    public function testTheTelemetryLineIsTheFootersTextAndAnOlderChildWithoutOneDoesNotBreakThePage(): void
    {
        // `applyState()` in app.js, run as it is. A conversation process started before `footer`
        // existed answers `get_state` without it; reading it threw, and the page took that for pig
        // being unreachable and reconnected for ever.
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser code');
        }

        $script = <<<'JS'
            const fs = require('fs');
            const src = fs.readFileSync(process.argv[1], 'utf8');
            const fn = src.match(/function applyState\(s\) \{[\s\S]*?\n    \}/)[0];
            const telemetryStats = { innerHTML: 'old' };
            const active = {};
            const hookStatus = '';
            const userIsInteracting = true;
            const escapeHtml = (text) => String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;');
            const applyState = eval('(' + fn + ')');
            applyState({ footer: { parts: ['↑34k', '↓21', '$0.069'], context: '93.0%/1.0M (auto)', level: 'error', tokenSpeed: '⚡ 2696 tok/s · TTFT 1ms' } });
            const drawn = telemetryStats.innerHTML;
            applyState({ model: { id: 'm' } });
            console.log(JSON.stringify({ drawn, older: telemetryStats.innerHTML }));
            JS;
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' -e ' . escapeshellarg($script) . ' ' . escapeshellarg(realpath(__DIR__ . '/../src/Web/assets/js/app.js')) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $result = json_decode(implode('', $out), true);

        $this->assertSame('↑34k ↓21 $0.069 <span class="telemetry-error">93.0%/1.0M (auto)</span> • ⚡ 2696 tok/s · TTFT 1ms', $result['drawn'], 'the reading last, so a cut line loses it before the context');
        $this->assertSame('', $result['older'], 'no footer: an empty line, not an error');
    }

    public function testEachTabKeepsItsOwnInputAndAMessageThatFailsGoesBackToItsOwnTab(): void
    {
        // `openTab()` and `putBack()` in app.js, run as they are, against a fake input box.
        $result = $this->runAppJs(<<<'JS'
            const grab = (name) => {
              const from = src.indexOf(`    function ${name}(`);
              return src.slice(from, src.indexOf('\n    }\n', from) + 7);
            };
            const promptInput = { value: '' };
            let pendingImages = [], pendingFiles = [], uploadingFiles = [], active = null;
            const tabs = [];
            const noop = () => {};
            const [scheduledPages, applyActiveTabToChrome, saveTabs, renderTabs, autoFocus, resizePrompt, renderPendingImages] = [null, noop, noop, noop, noop, noop, noop];
            const scrollBottomBtn = { style: {} };
            const tab = () => ({ scroller: { hidden: true, children: [1] }, bound: true, commands: [1], resources: {}, userScrolledUp: true,
              draft: { text: '', images: [], files: [], uploads: [] } });
            eval(grab('openTab') + grab('putBack') + '; globalThis.api = { openTab, putBack };');
            const a = tab(), b = tab();
            api.openTab(a);
            promptInput.value = 'typed in A';
            pendingImages.push('picture in A');
            api.openTab(b);
            const inB = { text: promptInput.value, images: pendingImages.length };
            promptInput.value = 'typed in B';
            api.openTab(a);
            const backInA = { text: promptInput.value, images: [...pendingImages] };
            // A send from B that failed while A is on screen: back in B, not in A's box.
            api.putBack(b, 'failed in B', ['picture B'], []);
            const aAfter = promptInput.value;
            api.openTab(b);
            console.log(JSON.stringify({ inB, backInA, aAfter, bAfter: promptInput.value, bImages: [...pendingImages] }));
            JS);

        $this->assertSame(['text' => '', 'images' => 0], $result['inB'], 'a new tab starts empty');
        $this->assertSame(['text' => 'typed in A', 'images' => ['picture in A']], $result['backInA']);
        $this->assertSame('typed in A', $result['aAfter']);
        $this->assertSame('failed in B', $result['bAfter']);
        $this->assertSame(['picture B'], $result['bImages']);
    }

    public function testUpBringsBackOnlyThePromptsOfTheConversationTheTabHoldsNow(): void
    {
        // `Tab.refreshState()`: the child replacing its session (`newSession()`) starts the history over.
        $result = $this->runAppJs(<<<'JS'
            const from = src.indexOf('      refreshState() {');
            const method = src.slice(from, src.indexOf('\n      }\n', from) + 8);
            const noop = () => {};
            const [pigReachable, setRunningState, saveTabs, renderTabs, applyActiveTabToChrome, pigUnreachable] = [noop, noop, noop, noop, noop, noop];
            const active = null;
            const Tab = eval('(class {' + method + '})');
            const tab = new Tab();
            Object.assign(tab, { bound: true, render: noop, showStoppedMidRun: noop, promptHistory: ['old one'], historyIndex: 0, historyDraft: 'x' });
            let answer = { sessionId: 's1' };
            tab.rpc = async () => answer;
            (async () => {
              await tab.refreshState();
              const same = [...tab.promptHistory];
              answer = { sessionId: 's2' };
              await tab.refreshState();
              console.log(JSON.stringify({ same, replaced: tab.promptHistory, index: tab.historyIndex, draft: tab.historyDraft }));
            })();
            JS);

        $this->assertSame(['old one'], $result['same'], 'the same conversation keeps it');
        $this->assertSame([], $result['replaced']);
        $this->assertSame(-1, $result['index']);
        $this->assertNull($result['draft']);
    }

    public function testUpHasTheSamePromptsAfterAReloadKeptPerConversationInThisBrowser(): void
    {
        // `storeHistory()`/`storedHistory()` in app.js against a fake localStorage: what a reload
        // finds is what the tab had, per `sessionId`, none for a private tab, and only the latest 30.
        $result = $this->runAppJs(<<<'JS'
            const from = src.indexOf('    const PROMPTS_KEY =');
            const to = src.indexOf('    /** -1 is Up, to an older prompt');
            const store = {};
            const localStorage = { getItem: (k) => store[k] ?? null, setItem: (k, v) => { store[k] = v; } };
            const location = { host: 'h' };
            eval(src.slice(from, to) + '; globalThis.api = { storeHistory, storedHistory };');
            const tab = (id, prompts, incognito = false) => ({ state: { sessionId: id }, promptHistory: prompts, incognito });
            api.storeHistory(tab('a', ['!ls', '/skill:x go']));
            api.storeHistory(tab('b', ['in b']));
            api.storeHistory(tab('p', ['private'], true));
            const reloaded = { a: api.storedHistory(tab('a', [])), b: api.storedHistory(tab('b', [])), p: api.storedHistory(tab('p', [], true)), none: api.storedHistory(tab('zz', [])) };
            for (let i = 0; i < 40; i++) api.storeHistory(tab('s' + i, ['p' + i]));
            const kept = Object.keys(JSON.parse(store['pig-prompt-history:h'])).length;
            console.log(JSON.stringify({ reloaded, kept }));
            JS);

        $this->assertSame(['!ls', '/skill:x go'], $result['reloaded']['a'], 'forms the conversation does not keep come back too');
        $this->assertSame(['in b'], $result['reloaded']['b'], 'each conversation its own');
        $this->assertSame([], $result['reloaded']['p'], 'nothing kept for a private tab');
        $this->assertSame([], $result['reloaded']['none']);
        $this->assertSame(30, $result['kept']);
    }

    public function testAUserMessageAnotherDeviceSentIsDrawnAndOneThisPageSentIsNotDrawnTwice(): void
    {
        // `onEvent()`'s user `message_start` in app.js, run as it is: this page's prompt was drawn
        // when it was sent (`echoes`), a queued one when delivered, anyone else's when it arrives.
        $result = $this->runAppJs(<<<'JS'
            const from = src.indexOf('      if (evt.type === "message_start" && evt.message?.role === "user") {');
            const block = src.slice(from, src.indexOf('\n      }\n', from) + 8);
            const drawn = [];
            const appendUserMessage = (text) => drawn.push(text);
            const tab = { delivering: [], echoes: 0 };
            const onUser = new Function('evt', 'tab', 'appendUserMessage', block);
            const user = (text) => ({ type: 'message_start', message: { role: 'user', content: [{ type: 'text', text }] } });
            onUser(user('from the Android phone'), tab, appendUserMessage);
            tab.echoes = 1; // this page's own prompt, answered `started`
            onUser(user('typed here'), tab, appendUserMessage);
            tab.delivering.push('queued here');
            onUser(user('queued here'), tab, appendUserMessage);
            onUser(user('from an extension'), tab, appendUserMessage);
            console.log(JSON.stringify({ drawn, echoes: tab.echoes }));
            JS);

        $this->assertSame(['from the Android phone', 'queued here', 'from an extension'], $result['drawn']);
        $this->assertSame(0, $result['echoes']);
    }

    /** @return array<string, mixed> what the script printed as JSON, with `src` holding app.js */
    private function runAppJs(string $body): array
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser code');
        }

        $script = "const src = require('fs').readFileSync(process.argv[1], 'utf8');\n" . $body;
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) realpath(__DIR__ . '/../src/Web/assets/js/app.js')) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));

        return json_decode(implode('', $out), true);
    }

    public function testWakeProbesTheExistingConnectionAndRebindsOnlyIfItStopsAnswering(): void
    {
        // WebKit may pause the page without closing its socket. A probe still outstanding before
        // suspension must neither time out during sleep nor count as the new round trip.
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser code');
        }

        $script = <<<'JS'
            const fs = require('fs');
            let src = fs.readFileSync(process.argv[1], 'utf8')
                .replace(/^import .*$/m, 'const t = (k) => k;')
                .replace(/^export /gm, '');
            let now = 1_000_000;
            const intervals = [];
            const sockets = [];
            const listeners = {};
            const timers = new Map();
            const advance = ms => {
                now += ms;
                for (const [fn, due] of timers) {
                    if (now < due) continue;
                    timers.delete(fn);
                    fn();
                }
            };
            const sandbox = {
                Date: { now: () => now },
                setInterval: (fn) => intervals.push(fn),
                setTimeout: (fn, ms) => { timers.set(fn, now + ms); return fn; },
                clearTimeout: fn => timers.delete(fn),
                sessionStorage: { getItem: () => 'id', setItem: () => {} },
                fetch: () => Promise.reject(new Error('offline')),
                location: { protocol: 'http:', host: 'localhost' },
                window: { addEventListener: () => {} },
                document: { visibilityState: 'visible', addEventListener: (type, fn) => { listeners[type] = fn; } },
                WebSocket: class { static OPEN = 1; static CONNECTING = 0; constructor() { this.readyState = 1; this.closed = false; sockets.push(this); } close() { this.closed = true; } send() {} },
                console,
            };
            const make = new Function(...Object.keys(sandbox), src + '\nreturn network;');
            const network = make(...Object.values(sandbox));
            let binds = 0, lost = 0;
            const tab = { subscribe: () => binds++, onConnectionLost: () => lost++ };
            const banners = [];
            network.init({ getTabs: () => [tab], showStatus: text => banners.push(text) });
            network.connect();
            sockets[0].onopen();
            intervals.forEach((fn) => fn());          // an ordinary five seconds: nothing happens
            const quiet = sockets.length;
            let probes = 0;
            sockets[0].send = data => { if (JSON.parse(data).type === "probe") probes++; };
            const tick = () => { advance(5000); intervals.forEach(fn => fn()); };
            const ack = () => sockets[0].onmessage({ data: '{"type":"probe_ack"}' });
            for (let i = 0; i < 3; i++) tick();
            if (probes !== 1) throw Error("no foreground probe");
            tick();
            if (sockets[0].closed) throw Error("normal heartbeat used wake timeout");
            ack();
            for (let i = 0; i < 2; i++) tick();
            if (probes !== 2) throw Error("no second probe");

            sandbox.document.visibilityState = "hidden";
            listeners.visibilitychange();
            now += 60_000;
            tick();
            if (probes !== 2 || sockets[0].closed) throw Error("checked while suspended");
            sandbox.document.visibilityState = "visible";
            listeners.visibilitychange();
            advance(2999);
            if (probes !== 3 || sockets[0].closed || lost) throw Error("did not probe original socket");
            ack(); // queued before suspension
            ack(); // wake round trip
            advance(1);
            if (timers.size || lost) throw Error("ack did not cancel the wake timeout");
            now += 60_000; // a clock gap without a visibility event
            tick();
            if (probes !== 4 || sockets[0].closed || binds !== 1) throw Error("timer replaced healthy connection");
            ack();
            for (let i = 0; i < 3; i++) tick();

            // Less than the sleep threshold but longer than one heartbeat. The overdue timer
            // may run before the visible event, with an ack still waiting in the browser queue.
            sandbox.document.visibilityState = "hidden";
            listeners.visibilitychange();
            now += 15_000;
            sandbox.document.visibilityState = "visible";
            tick();
            listeners.visibilitychange();
            if (probes !== 6 || sockets[0].closed) throw Error("background time spent the probe deadline");
            ack(); ack();
            for (let i = 0; i < 3; i++) tick();
            now += 60_000;
            tick();
            ack(); // only the old reply arrives
            advance(2000);
            sandbox.document.visibilityState = "hidden";
            listeners.visibilitychange();
            advance(10_000);
            if (lost || timers.size) throw Error("timeout ran while hidden");
            sandbox.document.visibilityState = "visible";
            listeners.visibilitychange();
            ack(); // previous wake
            advance(2999);
            if (lost || sockets.length !== 1) throw Error("replaced too early");
            advance(1);
            if (sockets.length !== 2 || network.ws !== sockets[1] || !sockets[0].closed || timers.size)
                throw Error("did not immediately replace the unresponsive socket at 3 seconds");
            if (network.events.at(-1).key !== "ws_wake_timeout") throw Error("wake timeout not recorded");
            if (sockets[0].onclose || sockets[0].onmessage || sockets[0].onerror || sockets[0].onopen)
                throw Error("old socket still owns callbacks");
            sockets[1].onopen();
            const stats = { quiet, sockets: sockets.length, oldClosed: sockets[0].closed, binds, lost };

            // iPad mini: visible, error, close(1006) in the same second after 25s hidden.
            const hide = () => { sandbox.document.visibilityState = 'hidden'; listeners.visibilitychange(); now += 25000; };
            const show = () => { sandbox.document.visibilityState = 'visible'; listeners.visibilitychange(); };
            const fail = () => {
                const ws = sockets.at(-1);
                ws.readyState = 3;
                ws.onerror();
                ws.onclose({ code: 1006 });
            };
            banners.length = 0;
            hide(); show(); fail();
            if (sockets.length !== 3 || lost !== 2 || network.reconnectTimer !== null) throw Error('wake close used retry backoff');
            if (network.events.at(-1).code !== 1006) throw Error('lost the close code');
            advance(500);
            sockets[2].onopen();
            advance(4000);
            if (timers.size || banners.length || sockets.length !== 3 || binds !== 3) throw Error('fast recovery flashed or rebound twice');

            // The close can arrive before the visible event instead. A slow handshake must warn.
            hide(); fail(); show();
            if (sockets.length !== 4 || banners.length) throw Error('hidden close was not recovered quietly');
            sockets[3].readyState = sandbox.WebSocket.CONNECTING;
            advance(1500);
            if (banners.at(-1) !== 'disconnected') throw Error('slow wake stayed silent');
            fail();
            if (sockets.length !== 4 || !network.reconnectTimer) throw Error('failed replacement must back off');
            advance(1500);
            if (sockets.length !== 5) throw Error('ordinary retry missing');
            console.log(JSON.stringify(stats));
            JS;
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' -e ' . escapeshellarg($script) . ' ' . escapeshellarg(realpath(__DIR__ . '/../src/Web/assets/js/network.js')) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $result = json_decode(implode('', $out), true);

        $this->assertSame(1, $result['quiet'], 'no new connection without a sleep');
        $this->assertSame(2, $result['sockets'], 'one replacement for the unanswered probe');
        $this->assertTrue($result['oldClosed']);
        $this->assertSame(1, $result['lost']);
        $this->assertSame(2, $result['binds']);
    }

    public function testWithTheServerGoneWhoIsLoggedInIsAskedOnceNotOnEveryRetry(): void
    {
        // The server's computer asleep: every retry failed twice in the browser's console, the
        // socket and `/api/login/state`, 198 lines in half an hour. The question is asked once per
        // run of failures, and again once somebody is back or the connection has been up.
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser code');
        }

        $script = <<<'JS'
            const fs = require('fs');
            let src = fs.readFileSync(process.argv[1], 'utf8')
                .replace(/^import .*$/m, 'const t = (k) => k;')
                .replace(/^export /gm, '');
            const timers = [];
            const sockets = [];
            const listeners = {};
            let asked = 0;
            const sandbox = {
                Date: { now: () => 1_000_000 },
                setInterval: () => 0,
                setTimeout: (fn) => { timers.push(fn); return timers.length; }, clearTimeout: () => {},
                sessionStorage: { getItem: () => 'id', setItem: () => {} },
                fetch: () => { asked++; return Promise.reject(new Error('timed out')); },
                location: { protocol: 'http:', host: 'localhost' },
                window: { addEventListener: (type, fn) => { listeners[type] = fn; } },
                document: { visibilityState: 'visible', addEventListener: (type, fn) => { listeners[type] = fn; } },
                WebSocket: class { static OPEN = 1; static CONNECTING = 0; constructor() { this.readyState = 0; sockets.push(this); } close() {} send() {} },
                console,
            };
            const make = new Function(...Object.keys(sandbox), src + '\nreturn network;');
            const network = make(...Object.values(sandbox));
            network.init({ getTabs: () => [] });
            const fail = () => { const ws = sockets[sockets.length - 1]; ws.readyState = 3; ws.onerror(); ws.onclose({ code: 1006 }); };
            const retry = () => timers.pop()();

            network.connect();
            for (let i = 0; i < 20; i++) { fail(); retry(); }
            const whileGone = asked;

            listeners.visibilitychange();                 // somebody looks at the page again
            fail(); retry(); fail(); retry();
            const afterALook = asked;

            const ws = sockets[sockets.length - 1];       // the server is back, then drops
            ws.readyState = 1; ws.onopen();
            fail(); retry(); fail(); retry();
            console.log(JSON.stringify({ tries: sockets.length, whileGone, afterALook, afterADrop: asked }));
            JS;
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' -e ' . escapeshellarg($script) . ' ' . escapeshellarg(realpath(__DIR__ . '/../src/Web/assets/js/network.js')) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $result = json_decode(implode('', $out), true);

        $this->assertGreaterThan(20, $result['tries'], 'it keeps trying to connect');
        $this->assertSame(1, $result['whileGone'], 'twenty failed tries, one question');
        $this->assertSame(2, $result['afterALook'], 'asked again when the page is looked at');
        $this->assertSame(3, $result['afterADrop'], 'and again when a connection that was up is lost');
    }

    public function testAPageAwayKeepsOnlyWhatTheNextDrawNeedsAndALongLiveRunDrawsItsLastPageAgain(): void
    {
        // `catchup.js` run as it is: hidden for a moment draws as ever, hidden past `AWAY_AFTER`
        // does not; what is kept of a skipped answer is its text, the whole of it; and a tab in view
        // draws afresh after `LIVE_CAP` live messages — not while the reader is scrolled up.
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser code');
        }

        $script = <<<'JS'
            const fs = require('fs');
            const src = fs.readFileSync(process.argv[1], 'utf8').replace(/^export /gm, '');
            const m = new Function(src + '\nreturn { AWAY_AFTER, LIVE_CAP, DRAWS_MESSAGES, away, catchUp, overCap };')();
            const tab = { currentAssistantText: 'old', currentThinkingText: '' };
            const delta = (type, text) => ({ type: 'message_update', assistantMessageEvent: { type, delta: text } });
            for (const evt of [{ type: 'message_start' }, delta('thinking_delta', 'hmm'), delta('text_delta', 'Hello, '), delta('text_delta', 'world')]) m.catchUp(tab, evt);
            const kept = { text: tab.currentAssistantText, thinking: tab.currentThinkingText };
            m.catchUp(tab, { type: 'tool_execution_start' });
            console.log(JSON.stringify({
                shown: m.away(null, 1e9),
                brief: m.away(1000, 1000 + 5000),
                long: m.away(1000, 1000 + m.AWAY_AFTER + 1),
                drawsMessages: m.DRAWS_MESSAGES.has('message_update'),
                drawsState: m.DRAWS_MESSAGES.has('agent_start') || m.DRAWS_MESSAGES.has('extension_ui_request') || m.DRAWS_MESSAGES.has('queue_update'),
                kept, afterTool: tab.currentAssistantText,
                under: m.overCap({ liveMessages: m.LIVE_CAP - 1 }),
                over: m.overCap({ liveMessages: m.LIVE_CAP }),
                reading: m.overCap({ liveMessages: m.LIVE_CAP, userScrolledUp: true }),
            }));
            JS;
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' -e ' . escapeshellarg($script) . ' ' . escapeshellarg(realpath(__DIR__ . '/../src/Web/assets/js/catchup.js')) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $r = json_decode(implode('', $out), true);

        $this->assertFalse($r['shown']);
        $this->assertFalse($r['brief'], 'a few seconds elsewhere changes nothing');
        $this->assertTrue($r['long']);
        $this->assertTrue($r['drawsMessages']);
        $this->assertFalse($r['drawsState'], 'running state, dialogs and the queue are handled while away');
        $this->assertSame(['text' => 'Hello, world', 'thinking' => 'hmm'], $r['kept']);
        $this->assertSame('', $r['afterTool']);
        $this->assertFalse($r['under']);
        $this->assertTrue($r['over']);
        $this->assertFalse($r['reading'], 'not while the reader is scrolled up');
    }

    public function testTheConnectionBannerSaysHowMuchToWorry(): void
    {
        // The first connection of a page is routine; a connection lost is a warning; one that
        // keeps failing is an error. Same text and colour for all three hid the one that mattered.
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser code');
        }

        $script = <<<'JS'
            const fs = require('fs');
            let src = fs.readFileSync(process.argv[1], 'utf8')
                .replace(/^import .*$/m, 'const t = (k) => k;')
                .replace(/^export /gm, '');
            const sockets = [];
            const timers = [];
            const sandbox = {
                Date: { now: () => 0 },
                setInterval: () => 0,
                setTimeout: (fn) => { timers.push(fn); return timers.length; }, clearTimeout: () => {},
                sessionStorage: { getItem: () => 'id', setItem: () => {} },
                fetch: () => Promise.reject(new Error('offline')),
                location: { protocol: 'http:', host: 'localhost' },
                window: { addEventListener: () => {} },
                document: { visibilityState: 'visible', addEventListener: () => {} },
                WebSocket: class { static OPEN = 1; constructor() { this.readyState = 0; sockets.push(this); } close() {} send() {} },
                console,
            };
            const network = new Function(...Object.keys(sandbox), src + '\nreturn network;')(...Object.values(sandbox));
            const seen = [];
            network.init({ getTabs: () => [], showStatus: (text, level) => seen.push(text + ':' + level), hideStatus: () => seen.push('hidden') });
            const failOnce = () => { sockets[sockets.length - 1].onclose({ code: 1006 }); timers.shift()(); };
            network.connect();                    // the page opens
            sockets[0].onopen();                  // and is connected
            failOnce(); failOnce(); failOnce();   // then the connection drops and keeps failing
            console.log(JSON.stringify(seen));
            JS;
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' -e ' . escapeshellarg($script) . ' ' . escapeshellarg(realpath(__DIR__ . '/../src/Web/assets/js/network.js')) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $seen = json_decode(implode('', $out), true);

        $this->assertSame('connecting:info', $seen[0], 'the first connection is routine');
        $this->assertSame('hidden', $seen[1]);
        $this->assertSame('disconnected:warning', $seen[2], 'a connection lost is a warning');
        $this->assertSame('disconnected:error', end($seen), 'and an error when it keeps failing');
    }

    public function testTheFirstMessageAfterSleepIsDeliveredAndBacklogDrawingEndsAtTheAck(): void
    {
        // A queued frame may reach the page before either visibilitychange or the next tick.
        // Keep RPC, dialog and terminal events, but catch up a stale chat only once.
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser code');
        }

        $script = <<<'JS'
            const fs = require('fs');
            let src = fs.readFileSync(process.argv[1], 'utf8')
                .replace(/^import .*$/m, 'const t = (k) => k;')
                .replace(/^export /gm, '');
            let now = 1_000_000;
            const sockets = [];
            const sandbox = {
                Date: { now: () => now },
                setInterval: () => 0, setTimeout: () => 0, clearTimeout: () => {},
                sessionStorage: { getItem: () => 'id', setItem: () => {} },
                fetch: () => Promise.reject(new Error('offline')),
                location: { protocol: 'http:', host: 'localhost' },
                window: { addEventListener: () => {} },
                document: { visibilityState: 'visible', addEventListener: () => {} },
                WebSocket: class { static OPEN = 1; static CONNECTING = 0; constructor() { this.readyState = 1; this.closed = false; sockets.push(this); } close() { this.closed = true; } send() {} },
                console,
            };
            const network = new Function(...Object.keys(sandbox), src + '\nreturn network;')(...Object.values(sandbox));
            const got = [];
            let caughtUp = 0;
            const tab = {
                id: 'tab-1', subscribe() {}, onConnectionLost() {},
                catchUpNow() { caughtUp++; this.stale = false; },
                onServerMessage(m) {
                    if (network.waking) this.stale = true;
                    got.push([m.n, network.waking]);
                },
            };
            network.init({ getTabs: () => [tab], getActiveTab: () => tab });
            network.connect();
            sockets[0].onmessage({ data: JSON.stringify({ tabId: 'tab-1', n: 1 }) });
            now += 90_000;                            // asleep: no tick of the page's clock
            sockets[0].onmessage({ data: JSON.stringify({ tabId: 'tab-1', n: 2 }) });
            sockets[0].onmessage({ data: '{"type":"probe_ack"}' });
            sockets[0].onmessage({ data: JSON.stringify({ tabId: 'tab-1', n: 3 }) });
            console.log(JSON.stringify({ got, sockets: sockets.length, caughtUp }));
            JS;
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' -e ' . escapeshellarg($script) . ' ' . escapeshellarg(realpath(__DIR__ . '/../src/Web/assets/js/network.js')) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $r = json_decode(implode('', $out), true);

        $this->assertSame([[1, false], [2, true], [3, false]], $r['got']);
        $this->assertSame(1, $r['sockets']);
        $this->assertSame(1, $r['caughtUp']);
    }

    public function testADiffInCommandOutputIsColouredAndOtherOutputIsNot(): void
    {
        // `difftext.js` as it is. git colours only on a terminal and pig runs commands without
        // one, so a bash card's `git diff` is coloured when drawn — by structure, with hunks read by
        // their counts, so a listing or a list that merely starts lines with `-` stays plain.
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser code');
        }

        $script = <<<'JS'
            const fs = require('fs');
            const src = fs.readFileSync(process.argv[1], 'utf8').replace(/^export /gm, '');
            const m = new Function(src + '\nreturn { classifyDiffLines, highlightDiffs };')();
            const kinds = (t) => m.classifyDiffLines(t.split('\n')).map((x) => x ?? '.').join(' ');
            const esc = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            console.log(JSON.stringify({
                git: kinds("$ git diff\ndiff --git a/r.php b/r.php\nindex 1a2b3c4..5d6e7f8 100644\n--- a/r.php\n+++ b/r.php\n@@ -1,4 +1,3 @@\n keep\n-old one\n-old two\n+new\n keep2\ndone"),
                twoFiles: kinds("diff --git a/x b/x\n--- a/x\n+++ b/x\n@@ -1 +1 @@\n-a\n+b\ndiff --git a/y b/y\n--- a/y\n+++ b/y\n@@ -2,0 +3 @@\n+c"),
                plain: kinds("--- a/x\n+++ b/x\n@@ -1 +1 @@\n-a\n+b\n\\ No newline at end of file\nafter"),
                ls: kinds("total 8\n-rw-r--r-- 1 a b 0 x\n-rw-r--r-- 1 a b 0 y"),
                list: kinds("--- a\n+++ b\n- item\n+ other\n- third"),
                npm: kinds("app@1.0.0\n├── a@1.0.0\n└─┬ b@2.0.0\n  └── c@3.0.0"),
                miscount: kinds("--- a/x\n+++ b/x\n@@ -1,3 +1,3 @@\n-a\nplain text"),
                cut: kinds("--- a/x\n+++ b/x\n@@ -1,5 +1,5 @@\n ctx\n-cut"),
                html: m.highlightDiffs("a<b\n--- a/x\n+++ b/x\n@@ -1 +1 @@\n-<i>\n+&", esc),
                untouched: m.highlightDiffs("- one\n+ two <x>", esc),
            }));
            JS;
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' -e ' . escapeshellarg($script) . ' ' . escapeshellarg(realpath(__DIR__ . '/../src/Web/assets/js/difftext.js')) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $r = json_decode(implode('', $out), true);

        $this->assertSame('. meta meta meta meta hunk ctx del del add ctx .', $r['git']);
        $this->assertSame('meta meta meta hunk del add meta meta meta hunk add', $r['twoFiles']);
        $this->assertSame('meta meta hunk del add meta .', $r['plain']);
        $this->assertSame('. . .', $r['ls']);
        $this->assertSame('. . . . .', $r['list'], 'no hunk header, no diff');
        $this->assertSame('. . . .', $r['npm']);
        $this->assertSame('. . . . .', $r['miscount'], 'lines that do not add up were never a hunk');
        $this->assertSame('meta meta hunk ctx del', $r['cut'], 'output cut short colours what there is');
        $this->assertSame(
            "a&lt;b\n<span class=\"tdiff tdiff-meta\">--- a/x</span>\n<span class=\"tdiff tdiff-meta\">+++ b/x</span>\n"
            . "<span class=\"tdiff tdiff-hunk\">@@ -1 +1 @@</span>\n<span class=\"tdiff tdiff-del\">-&lt;i&gt;</span>\n<span class=\"tdiff tdiff-add\">+&amp;</span>",
            $r['html'],
        );
        $this->assertSame("- one\n+ two &lt;x&gt;", $r['untouched']);
    }

    public function testUnreachableRetriesDoNotMultiplyAndClosingATabDetachesIt(): void
    {
        // Three failing loaders (`refreshState`, `loadCommands`, `loadMessages`) used to schedule
        // a 3s timer each without deduplication, and each timer ran all three again — 3^N timers on
        // a dropped socket — while a second `Tab.close()` shadowed the one that sent `detach_session`.
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser code');
        }

        $script = <<<'JS'
            const fs = require('fs');
            const src = fs.readFileSync(process.argv[1], 'utf8');
            const tabMatch = src.match(/class Tab \{[\s\S]*?\n    \}/);
            const unreachMatch = src.match(/let unreachable = null;[\s\S]*?function pigReachable\(\) \{[\s\S]*?\n    \}/);
            if (!tabMatch || !unreachMatch) throw new Error('Could not extract Tab or pigUnreachable');

            const timers = new Map();
            let nextTimer = 1;
            const sent = [];
            let active = null;
            let renderingTab = null;
            const sandbox = {
                Node: { ELEMENT_NODE: 1 },
                ResizeObserver: class { observe() {} unobserve() {} disconnect() {} },
                MutationObserver: class { observe() {} disconnect() {} },
                document: {
                    createElement: () => ({ className: '', style: {}, hidden: false, addEventListener: () => {}, remove: () => {}, querySelector: () => null, querySelectorAll: () => [] }),
                },
                chatArea: { appendChild: () => {} },
                scrollBottomBtn: { style: {} },
                network: { send: (m) => sent.push(m) },
                clientId: 'client-1',
                pageId: '0'.repeat(32),
                currentTheme: 'dark',
                FIRST_LOAD: 180,
                createHookState: () => ({}),
                clearWorkspaceWidgets: () => {},
                workspace: null,
                DRAWS_MESSAGES: new Set(),
                away: () => false,
                catchUp: () => {},
                overCap: () => false,
                slashCommandsFrom: () => [],
                extraCommands: () => [],
                slashAutocomplete: null,
                imageRefs: (tab) => (tab.sessionFile && tab.cwd ? { images: 'refs' } : {}),
                withImageUrls: (_, m) => m,
                renderMessages: () => {},
                nearTop: () => false,
                fetchOlder: () => {},
                drawStreamingText: () => {},
                rememberPrompt: () => {},
                textOf: () => '',
                drawNotify: () => {},
                prependIncognitoNotice: () => {},
                setRunningState: () => {},
                appendErrorMessage: () => {},
                appendNoticeMessage: () => {},
                onHookUiRequest: () => {},
                clearHookDialogs: () => {},
                onEvent: () => {},
                agentWorkingChanged: () => {},
                saveTabs: () => {},
                renderTabs: () => {},
                applyActiveTabToChrome: () => {},
                drawCwdChip: () => {},
                hideStatusBanner: () => {},
                showStatusBanner: () => {},
                availableModels: ['m'],
                tabs: [],
                loadModels: () => {},
                refreshState: () => active?.refreshState(),
                t: (k) => k,
                window: {},
                setTimeout: (fn) => { const id = nextTimer++; timers.set(id, fn); return id; },
                clearTimeout: (id) => { timers.delete(id); },
            };
            const run = new Function(
                ...Object.keys(sandbox),
                `let tabSeq = 0;\n${tabMatch[0]}\n${unreachMatch[0]}\nreturn { Tab, pigUnreachable, pigReachable, setActive: (t) => { active = t; } };`,
            );
            const { Tab, pigUnreachable, pigReachable, setActive } = run(...Object.values(sandbox));

            const tab = new Tab('/repo', null);
            setActive(tab);
            // 1. Multiple failures arm only one retry timer, and pigReachable cancels it.
            pigUnreachable('state', new Error('timeout'));
            pigUnreachable('commands', new Error('timeout'));
            pigUnreachable('messages', new Error('timeout'));
            const afterTripleFailure = timers.size;
            pigReachable();
            const afterReachable = timers.size;

            // 2. A dropped connection rejecting in-flight RPCs does not arm pigUnreachable at all.
            tab.onServerMessage({ type: 'session_bound', cwd: '/repo' });
            tab.onConnectionLost();
            const afterDisconnect = timers.size;

            // 3. Concurrent loadMessages() / refreshState() calls coalesce into one in-flight request.
            const tab2 = new Tab('/repo', 's.jsonl');
            setActive(tab2);
            tab2.bound = true;
            sent.length = 0;
            const p1 = tab2.loadMessages();
            const p2 = tab2.loadMessages();
            const getMessagesSent = sent.filter((m) => m.type === 'rpc_command' && m.command?.type === 'get_messages').length;

            // 4. Closing a tab sends detach_session.
            sent.length = 0;
            tab.close();
            tab2.close();
            console.log(JSON.stringify({
                afterTripleFailure,
                afterReachable,
                afterDisconnect,
                samePromise: p1 === p2,
                getMessagesSent,
                detached: sent.some((m) => m.type === 'detach_session' && m.tabId === tab.id),
            }));
            JS;
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' -e ' . escapeshellarg($script) . ' ' . escapeshellarg(realpath(__DIR__ . '/../src/Web/assets/js/app.js')) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $r = json_decode(implode('', $out), true);

        $this->assertSame(1, $r['afterTripleFailure'], 'at most one retry timer is armed at a time');
        $this->assertSame(0, $r['afterReachable'], 'pigReachable cancels the pending retry timer');
        $this->assertSame(0, $r['afterDisconnect'], 'a disconnected tab does not arm pigUnreachable');
        $this->assertTrue($r['samePromise'], 'concurrent loadMessages() calls share one in-flight Promise');
        $this->assertSame(1, $r['getMessagesSent'], 'only one get_messages RPC goes out while in-flight');
        $this->assertTrue($r['detached'], 'closing a tab sends detach_session');
    }

    public function testTheTwoSidebarControlsBracketTheConversationHeader(): void
    {
        $html = (string) file_get_contents(__DIR__ . '/../src/Web/assets/index.html');
        $header = substr($html, strpos($html, '<div class="top-header">'), strpos($html, '<div id="session-tabs"') - strpos($html, '<div class="top-header">'));
        $this->assertMatchesRegularExpression('/<div class="top-header">\s*<button id="toggle-sidebar"[^>]*aria-controls="sidebar"[^>]*>›<\/button>\s*<div class="path-info">/', $header);
        $this->assertMatchesRegularExpression('/<button id="workspace-toggle"[^>]*aria-controls="workspace-pane"[^>]*>‹<\/button>\s*<\/div>\s*<\/div>\s*$/', $header);
    }

    public function testAnyFileCanBePickedOrDroppedAndNonImagesBecomeTilesOrABashPath(): void
    {
        $html = (string) file_get_contents(__DIR__ . '/../src/Web/assets/index.html');
        $this->assertMatchesRegularExpression('/<input type="file" id="file-input" multiple hidden>/', $html, 'Browse files remains unrestricted');
        $this->assertStringContainsString('id="media-input" accept="image/*,video/*" multiple', $html);
        foreach (['photo' => 'image', 'video' => 'video'] as $id => $mime) {
            $this->assertStringContainsString("id=\"{$id}-input\" accept=\"{$mime}/*\" capture=\"environment\"", $html);
        }
        foreach (['media', 'photo', 'video', 'file'] as $id) {
            $this->assertStringContainsString("data-picker=\"{$id}-input\"", $html);
        }

        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser code');
        }

        $script = <<<'JS'
            const fs = require('fs');
            const src = fs.readFileSync(process.argv[1], 'utf8');
            const start = src.indexOf('const IMAGE_MIME_BY_EXT =');
            const end = src.indexOf('function renderPendingImages()', start);
            const filesStart = src.indexOf('    // ---- files: kinds, tiles, staged lines');
            const filesEnd = src.indexOf('    // ---- end files', filesStart);
            if (start === -1 || end === -1 || filesStart === -1 || filesEnd === -1) throw new Error('Could not extract file handlers');

            const pendingImages = [];
            const pendingFiles = [];
            const promptInput = {
                value: '',
                selectionStart: 0,
                selectionEnd: 0,
                focus() {},
                setSelectionRange(a, b) { this.selectionStart = a; this.selectionEnd = b; },
            };
            const attachBtn = { disabled: false };
            (async () => {
            // The kinds and the tile are the shared module's (`files.js`), imported by `app.js`.
            const { fileKindOf, fileLineCount, fileTileHtml, humanSize, isTextPreview, TEXT_PREVIEW_LIMIT } = await import(require('url').pathToFileURL(require('path').join(require('path').dirname(process.argv[1]), 'files.js')).href);
            const fn = new Function(
                'promptInput', 'attachBtn', 'pendingImages', 'pendingFiles', 'renderPendingImages', 'resizePrompt', 'randomHex', 'apiFetch', 'FileReader', 'appendErrorMessage', 't', 'active', 'fileKindOf', 'fileLineCount', 'fileTileHtml', 'humanSize', 'isTextPreview', 'TEXT_PREVIEW_LIMIT',
                `${src.slice(filesStart, filesEnd)}\n${src.slice(start, end)}\nreturn { handleFiles, insertPathsAtCursor, splitUploadLines };`,
            );
            const { handleFiles, splitUploadLines } = fn(
                promptInput,
                attachBtn,
                pendingImages,
                pendingFiles,
                () => {},
                () => {},
                () => '0123456789abcdef0123456789abcdef',
                async (url) => ({ ok: true, status: 200, json: async () => ({ ok: true, path: '/tmp/pig-upload/' + new URL('http://x' + url).searchParams.get('name') }) }),
                class { readAsDataURL(f) { this.onload({ target: { result: 'data:image/png;base64,AA==' } }); } },
                (e) => { throw new Error(e); },
                (k) => k,
                null,
                fileKindOf,
                fileLineCount,
                fileTileHtml,
                humanSize,
                isTextPreview,
                TEXT_PREVIEW_LIMIT,
            );

                const fakeFile = (name, type) => ({ name, type, size: 4, slice: () => ({ arrayBuffer: async () => new ArrayBuffer(4) }) });
                await handleFiles([fakeFile('changelog-1.5.3.md', 'text/markdown'), fakeFile('shot.PNG', ''), fakeFile('recording.mp4', 'video/mp4')]);
                const firstPrompt = promptInput.value;
                promptInput.value = '!adb install';
                promptInput.selectionStart = promptInput.selectionEnd = promptInput.value.length;
                await handleFiles([fakeFile('Doka 1.3.apk', 'application/vnd.android.package-archive')]);
                // What the sent message holds, read back for its bubble: the staged files as tiles,
                // the question as text; a path that is not the page's own staging is text.
                const sent = splitUploadLines('/var/folders/x/T/pig-upload-5452b3aa9ec90c2d/agccam.com.txt\n/tmp/pig-upload-00ff/Doka 1.3.apk\nlook at /etc/hosts and these');
                console.log(JSON.stringify({
                    firstPrompt,
                    sent: { files: sent.files.map((f) => [f.name, f.kind, f.glyph]), text: sent.text },
                    files: pendingFiles.map((f) => [f.name, f.path, f.kind, f.glyph]),
                    bashPrompt: promptInput.value,
                    images: pendingImages.length,
                    imageMime: pendingImages[0]?.mimeType,
                }));
            })();
            JS;
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' -e ' . escapeshellarg($script) . ' ' . escapeshellarg(realpath(__DIR__ . '/../src/Web/assets/js/app.js')) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $r = json_decode(implode('', $out), true);

        // In a prompt the file is a tile — its name, the staged path that goes with the message
        // when it is sent, and the kind its pill shows — and the prompt itself is left alone; on
        // a `!` bash line it is the quoted path at the cursor, as before.
        $this->assertSame('', $r['firstPrompt']);
        $this->assertSame([
            ['changelog-1.5.3.md', '/tmp/pig-upload/changelog-1.5.3.md', 'text', 'TXT'],
            ['recording.mp4', '/tmp/pig-upload/recording.mp4', 'video', '▶'],
        ], $r['files']);
        $this->assertSame([['agccam.com.txt', 'text', 'TXT'], ['Doka 1.3.apk', 'archive', 'ZIP']], $r['sent']['files']);
        $this->assertSame('look at /etc/hosts and these', $r['sent']['text']);
        $this->assertSame("!adb install '/tmp/pig-upload/Doka 1.3.apk' ", $r['bashPrompt']);
        $this->assertSame(1, $r['images']);
        $this->assertSame('image/png', $r['imageMime']);
    }
}
