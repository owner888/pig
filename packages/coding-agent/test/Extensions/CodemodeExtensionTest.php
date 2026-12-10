<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Extensions;

use PHPUnit\Framework\TestCase;
use Pig\Agent\AgentTool;
use Pig\Agent\AgentToolResult;
use Pig\Agent\ToolExecutionEndEvent;
use Pig\Agent\ToolExecutionStartEvent;
use Pig\Ai\TextContent;
use Pig\Ai\Tool;
use Pig\Async\Async;
use Pig\Async\Loop;
use PigCodemode\CodemodeDescription;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\CodingAgent;
use Pig\CodingAgent\Extensions\Events\SessionShutdownEvent;
use Pig\CodingAgent\Extensions\Events\SessionStartEvent;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\Results\ToolCallEventResult;
use Pig\CodingAgent\Settings;
use Pig\CodingAgent\StartedSession;
use Pig\CodingAgent\Test\GlobalThemeFixture;
use Pig\Test\WithoutProviderKeys;

/**
 * The codemode extension with the MCP extension beside it, through `CodingAgent::session()` —
 * which is how `bin/pig` loads them and the only place the system prompt, the hooks and the
 * agent's tools all meet.
 */
final class CodemodeExtensionTest extends TestCase
{
    use WithoutProviderKeys;
    use GlobalThemeFixture;

    private string $root;

    private string $home;

    private string $cwd;

    private string|false $realHome = false;

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
        $this->realHome = getenv('HOME');
        $this->root = sys_get_temp_dir() . '/pig-codemode-' . bin2hex(random_bytes(4));
        $this->home = $this->root . '/home';
        $this->cwd = $this->root . '/project';
        mkdir($this->home, 0o700, true);
        mkdir($this->cwd . '/.pig', 0o755, true);
        putenv('PIG_CODING_AGENT_DIR=' . $this->home);
        putenv('PI_HOME=' . $this->root . '/pi');
        putenv('HOME=' . $this->root . '/nobody');
        $this->forgetProviderKeys();
        putenv('ANTHROPIC_API_KEY=test-key');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->restoreProviderKeys();
        putenv('PIG_CODING_AGENT_DIR');
        putenv('PI_HOME');
        // Unsetting `HOME` rather than restoring it blinded every later test that looks under
        // `~` — `fd is not installed` in `SearchToolsTest`, fourteen skips elsewhere.
        putenv($this->realHome === false ? 'HOME' : 'HOME=' . $this->realHome);
    }

    private static function fixtureServer(): string
    {
        return dirname(__DIR__, 4) . '/packages/mcp/test/fixtures/stdio-server.php';
    }

    /** Start a session with both extensions and let `session_start` connect the servers. */
    private function start(array $mcp = [], array $extra = [], ?Auth $auth = null, array $extensions = [], ?\Pig\CodingAgent\Extensions\ExtensionUi $ui = null): StartedSession
    {
        if ($mcp !== []) {
            file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => $mcp]));
        }

        $settings = Settings::load($this->cwd, $this->home);
        $repo = dirname(__DIR__, 4);
        $arguments = [
            $this->cwd,
            $settings,
            $auth ?? Auth::inMemory($settings),
            'extensionPaths' => [$repo . '/extensions/pig-codemode/index.php', $repo . '/extensions/pig-mcp/index.php', ...array_map(static fn (string $name): string => str_contains($name, '/') ? $name : "{$repo}/extensions/{$name}/index.php", $extensions)],
            ...$extra,
        ];
        $started = Async::run(static fn (): StartedSession => CodingAgent::session(...$arguments));

        $session = $started->session;
        $started->extensionRunner->initialize(
            static fn () => $started->model,
            note: static fn (string $customType, mixed $data) => $session->appendHookEntry($customType, $data),
            ui: $ui,
        );

        Async::run(static function () use ($started): void {
            $started->extensionRunner->emit(new SessionStartEvent());
            $started->extensionRunner->emitBeforeAgentStart(['messageType' => 'user', 'prompt' => 'hi']);
        });

        return $started;
    }

    /** @return list<string> */
    private static function toolNames(StartedSession $started): array
    {
        $names = array_map(static fn ($t) => $t->definition()->name, $started->session->agent->tools());
        sort($names);

        return $names;
    }

    /** The description the model is offered for $name — after `prepareLoadout`. */
    private static function declared(StartedSession $started, string $name): ?string
    {
        foreach ($started->session->agent->tools() as $tool) {
            if ($tool->definition()->name === $name) {
                return $tool->definition()->description;
            }
        }

        return null;
    }

    /** The `codemode` prompt section a prompt starting now gets, or null. */
    private static function section(StartedSession $started): ?string
    {
        $options = new \Pig\CodingAgent\Prompt\SystemPromptOptions();
        Async::run(static fn () => $started->extensionRunner->emitBeforeAgentStart(['messageType' => 'user', 'prompt' => 'again'], $options));

        return $options->sections['codemode'] ?? null;
    }

    private function stop(StartedSession $started): void
    {
        Async::run(static fn () => $started->extensionRunner->emit(new SessionShutdownEvent()));
    }

    public function testWithNoCodemodeServerAndNothingNamingItTheToolIsRegisteredButInactive(): void
    {
        $started = $this->start(['fixture' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer()], 'exposure' => 'direct']]);

        $this->assertSame(['bash', 'edit', 'mcp__fixture__echo', 'read', 'write'], self::toolNames($started));
        $this->assertStringNotContainsString('- codemode:', $started->session->systemPrompt());
        // Upstream's `defaultActive: false`: registered, so it can be named, but not active.
        $this->assertNotNull($started->customTools->find('codemode'));
        $this->assertFalse($started->customTools->find('codemode')->defaultActive);
        $this->assertNotContains('codemode', $started->session->activeTools());
        $this->assertContains('codemode', array_column($started->session->allTools(), 'name'));
        $this->stop($started);
    }

    public function testNamingItInToolsActivatesIt(): void
    {
        $started = $this->start(extra: ['tools' => ['read', 'bash', 'codemode']]);

        $this->assertSame(['bash', 'codemode', 'read'], self::toolNames($started));
        $this->assertStringContainsString('- codemode: Run PHP that calls other tools', $started->session->systemPrompt());
        $this->stop($started);
    }

    public function testAPlusModifierInToolsActivatesIt(): void
    {
        $started = $this->start(extra: ['tools' => ['+codemode']]);

        $this->assertSame(['bash', 'codemode', 'edit', 'read', 'write'], self::toolNames($started));
        $this->stop($started);
    }

    public function testNamingItInDefaultToolsActivatesIt(): void
    {
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['read', 'codemode']]));
        $started = $this->start();

        $this->assertSame(['codemode', 'read'], self::toolNames($started));
        $this->stop($started);
    }

    public function testSetActiveToolsActivatesIt(): void
    {
        $started = $this->start();
        $this->assertNotContains('codemode', self::toolNames($started));

        $started->session->setActiveTools([...$started->session->activeTools(), 'codemode']);

        $this->assertContains('codemode', self::toolNames($started));
        $this->stop($started);
    }

    public function testTheRemovedEnabledSettingDoesNothing(): void
    {
        file_put_contents($this->home . '/settings.json', json_encode(['codemode' => ['enabled' => true]]));
        $started = $this->start();

        $this->assertSame(['bash', 'edit', 'read', 'write'], self::toolNames($started));
        $this->stop($started);
    }

    public function testToolsThatLeaveItOutKeepItOffEvenForACodemodeServer(): void
    {
        $started = $this->start(['fixture' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer()]]], ['tools' => ['read']]);

        // Upstream's `_isAllowedTool()`: not named, so not registered, and the MCP extension's
        // activation has nothing to activate.
        $this->assertSame(['read'], self::toolNames($started));
        $this->assertNull($started->customTools->find('codemode'));
        $this->stop($started);
    }

    public function testACodemodeServerActivatesTheToolAndTheSystemPromptSaysSo(): void
    {
        $started = $this->start(['fixture' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer()]]]);   // default exposure

        // The MCP tool is not on the model; codemode is, and it is the way to the MCP tool.
        $this->assertSame(['bash', 'codemode', 'edit', 'read', 'write'], self::toolNames($started));

        $prompt = $started->session->systemPrompt();
        $this->assertStringContainsString('- codemode: Run PHP that calls other tools', $prompt, "upstream's promptSnippet, in the Available tools list");
        $this->assertStringContainsString('- Use codemode to batch independent tool calls (parallel_settled), chain them, or filter large output', $prompt, "and its guideline");

        // Upstream's `tool_call` wait: a script naming the server's namespace waits for it to connect,
        // so its tools are there when the script runs. The first prompt did not wait for it.
        Async::run(static fn () => $started->extensionRunner->emitToolCall(new \Pig\CodingAgent\Extensions\Events\ToolCallEvent('codemode', 'call-1', ['code' => 'return $tools->mcp__fixture__echo(["text" => "hi"]);'])));

        // Upstream 1.9.0: the tool keeps one description, and the `codemode` prompt section lists
        // the namespaces and tools scripts can call.
        $codemode = $started->customTools->find('codemode');
        $this->assertSame(\PigCodemode\CodemodeDescription::description(), self::declared($started, 'codemode'), 'the same description in every conversation');
        $section = self::section($started);
        $this->assertStringContainsString("Namespaces of tools scripts can call; a namespace is not a tool, api(\"<namespace>\") shows its tools:\n- mcp__fixture", (string) $section, "the server is a namespace in the section, by upstream's namespace name");
        // Upstream's `codemode` exposure: listed by its namespace only, a script finds it with `api()`.
        $this->assertStringNotContainsString('mcp__fixture__echo', (string) $section);

        // A script calls it and the result is the whole CallToolResult, which the script filters.
        $result = Async::run(static fn () => ($codemode->execute)('1', ['code' => '$r = $tools->mcp__fixture__echo(["text" => "hi"]); return strtoupper($r["content"][0]["text"]);'], null, null, $started->extensionRunner->toolContext('1')));
        $this->assertMatchesRegularExpression("/^Script completed\nWall time [\d.]+ seconds\nOutput:\n$/", $result->content[0]->text);
        $this->assertSame('ECHO: HI', $result->content[1]->text);
        $this->assertSame('mcp__fixture__echo', $result->details['calls'][0]['name']);
        $this->assertSame('ok', $result->details['calls'][0]['status']);

        // Like upstream's `ensureDiscoveryActive()`, it only ever activates: the session ending
        // does not take it off the loadout.
        $this->stop($started);
        $this->assertContains('codemode', self::toolNames($started));
    }

    public function testAutoEnableCodemodeFalseKeepsItOffAndSaysWhyNothingReachesTheTools(): void
    {
        file_put_contents($this->home . '/mcp.json', json_encode(['autoEnableCodemode' => false, 'mcpServers' => [
            'fixture' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer()]],   // default exposure: codemode
        ]]));
        $ui = new NoticingUi();
        $started = $this->start(ui: $ui);

        $this->assertNotContains('codemode', self::toolNames($started));
        $this->assertContains('[warning] MCP tools are only reachable from the codemode or tool_search tool, but neither is active (autoEnableCodemode is false); they cannot be called.', $ui->notices);

        // Named, it is on all the same, and no warning is owed.
        $this->stop($started);
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        $ui = new NoticingUi();
        $started = $this->start(ui: $ui);
        $this->assertContains('codemode', self::toolNames($started));
        $this->assertSame([], array_values(array_filter($ui->notices, static fn (string $n): bool => str_contains($n, 'only reachable'))));
        $this->stop($started);
    }

    public function testDefaultToolsTurnsItOnWithoutAnyServer(): void
    {
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        $started = $this->start();

        $this->assertContains('codemode', self::toolNames($started));
        $codemode = $started->customTools->find('codemode');
        $this->assertStringNotContainsString('Nested tools:', $codemode->description, 'nothing codemode-only to list; the agent\'s tools the model has already');

        // Upstream 1.0's lean description: the intro, one line per global, and the path of the
        // reference the model reads when it needs a detail — not the whole reference, every turn.
        // Measured without that path, whose length is wherever pig is installed: a checkout under
        // a deep temporary directory went over by the path alone. 1650 since the nowdoc line.
        $this->assertLessThan(1650, strlen(str_replace(CodemodeDescription::DOCS_PATH, '', $codemode->description)), 'the description is read on every request');
        $this->assertStringContainsString(CodemodeDescription::DOCS_PATH, $codemode->description);
        $this->assertFileExists(CodemodeDescription::DOCS_PATH);
        $this->assertStringContainsString('## Store values', (string) file_get_contents(CodemodeDescription::DOCS_PATH));

        // The agent's own tools are callable from a script even though they are not listed.
        file_put_contents($this->cwd . '/note.txt', "hello from a file\n");
        $result = Async::run(static fn () => ($codemode->execute)('1', ['code' => 'return trim($tools->read(["path" => "note.txt"]));'], null, null, $started->extensionRunner->toolContext('1')));
        $this->assertSame('hello from a file', $result->content[count($result->content) - 1]->text);
        $this->stop($started);
    }

    public function testACollapsedPreviewIsCutByVisualLinesAndNamesTheFullOutputFile(): void
    {
        // Upstream's `renderer.ts` with `VisualLinePreview`: the collapsed output is limited to
        // wrapped rows, not logical lines, because a script's output is often one long JSON line —
        // which, cut by lines, would wrap across the whole screen. The hint counts the hidden
        // rows; "Full output" follows straight under it; expanded shows everything.
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        $this->setUpGlobalTheme();
        $started = $this->start();
        $codemode = $started->customTools->find('codemode');
        $card = new \Pig\CodingAgent\Interactive\ToolExecutionComponent('codemode', [], $codemode, outputPad: 0);

        $result = new AgentToolResult(
            [new TextContent("Script completed\nWall time 0.1 seconds\nOutput:\n"), new TextContent(str_repeat('{"k":"v"},', 30))],
            ['calls' => [], 'fullOutputPath' => '/tmp/full.txt'],
        );
        $strip = static fn (array $lines): array => array_values(array_filter(array_map(static fn (string $l): string => rtrim(\Pig\Tui\Ansi::strip($l)), $lines), static fn (string $l): bool => $l !== ''));

        $card->updateResult($result);
        $collapsed = array_slice($strip($card->render(40)), 1);
        // 300 characters of one line at width 40 are eight rows; five are kept, three hidden.
        $this->assertCount(7, $collapsed, 'five rows of output, the hint, the file');
        $this->assertSame(40, mb_strlen($collapsed[0]));
        $this->assertStringContainsString('... (3 more lines,', $collapsed[5]);
        $this->assertSame('Full output: /tmp/full.txt', $collapsed[6]);

        $card->setExpanded(true);
        $expanded = array_slice($strip($card->render(40)), 1);
        $this->assertCount(8, $expanded, 'everything, no hint, no file line');
        $this->assertStringNotContainsString('Full output', implode("\n", $expanded));

        // The call's script preview is cut the same way: ten rows of code, the rest counted.
        $callCard = new \Pig\CodingAgent\Interactive\ToolExecutionComponent('codemode', ['code' => implode("\n", array_fill(0, 14, '$x = 1;'))], $codemode, outputPad: 0);
        $call = $strip($callCard->render(40));
        $this->assertSame('codemode', $call[0]);
        $this->assertCount(12, $call, 'the title, ten lines of code, the hint');
        $this->assertStringContainsString('... (4 more lines,', $call[11]);
        $this->stop($started);
        $this->tearDownGlobalTheme();
    }

    public function testANestedCallGoesThroughTheToolCallHookLikeAnyOther(): void
    {
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        mkdir($this->home . '/extensions', 0o755, true);
        file_put_contents($this->home . '/extensions/guard.php', <<<'PHP'
<?php
use Pig\CodingAgent\Extensions\Results\ToolCallEventResult;
return function ($pig): void {
    $pig->on('tool_call', function ($event) {
        file_put_contents(getenv('PIG_CODING_AGENT_DIR') . '/seen-call-id', $event->toolCallId . '|' . ($event->parentToolCallId ?? 'none'));

        return $event->toolName === 'bash' ? new ToolCallEventResult(block: true, reason: 'No shells from scripts.') : null;
    });
    $pig->on('tool_result', function ($event) {
        file_put_contents(getenv('PIG_CODING_AGENT_DIR') . '/seen-result-parent', $event->parentToolCallId ?? 'none');
    });
};
PHP);
        $started = $this->start();
        $codemode = $started->customTools->find('codemode');

        file_put_contents($this->cwd . '/note.txt', "a note\n");
        $result = Async::run(static fn () => ($codemode->execute)('call-7', ['code' => 'return parallel_settled([fn () => $tools->bash(["command" => "id"]), fn () => "fine", fn () => $tools->read(["path" => "note.txt"])]);'], null, null, $started->extensionRunner->toolContext('call-7')));

        $value = json_decode($result->content[count($result->content) - 1]->text, true);
        $this->assertFalse($value[0]['ok']);
        $this->assertStringContainsString('No shells from scripts.', $value[0]['error'], 'the guard that stops bash stops bash from a script');
        $this->assertSame('fine', $value[1]['value']);
        $this->assertSame('error', $result->details['calls'][0]['status']);
        // The nested call's id is `<codemode call id>/<n>`, upstream's shape, and it is the id the
        // hook was handed — not a synthetic one the row alone knew.
        $this->assertSame('call-7/1', $result->details['calls'][0]['id']);
        // And upstream's `parentToolCallId` with it, on `tool_call` and `tool_result` alike: a gate
        // can hold a script's call to a different rule than the model's. The blocked call raises
        // no `tool_result` (it never ran); the read that ran does, with the same parent.
        $this->assertSame('call-7/2|call-7', file_get_contents($this->home . '/seen-call-id'), 'the last call asked about was the read');
        $this->assertSame('call-7', file_get_contents($this->home . '/seen-result-parent'));
        $this->assertSame('ok', $result->details['calls'][1]['status']);
        $this->stop($started);
    }

    /** Upstream's #7121: a call's args preview is cut where a character ends, not through one. */
    public function testACallsArgsPreviewIsCutAtACharacter(): void
    {
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        $started = $this->start();
        $codemode = $started->customTools->find('codemode');

        $result = Async::run(static fn () => ($codemode->execute)('1', ['code' => 'return parallel_settled([fn () => $tools->read(["path" => str_repeat("搜索记录", 30)])]);'], null, null, $started->extensionRunner->toolContext('1')));

        $args = $result->details['calls'][0]['args'];
        $this->assertStringStartsWith('{"path":"搜索记录', $args, 'as upstream\'s JSON.stringify writes it, not as \\u escapes');
        $this->assertTrue(mb_check_encoding($args, 'UTF-8'), $args);
        $this->assertStringEndsWith('...', $args);
        $this->assertLessThanOrEqual(200, strlen($args));
        $this->stop($started);
    }

    /**
     * The mistake from a real run: `read` of a `myphp.json` came back as an array, because pig
     * decoded any text that looked like JSON. Upstream's `toScriptValue()` hands a tool without
     * an output schema its text, as one string — as the description says.
     */
    public function testANestedReadOfAJsonFileIsItsTextNotAnArray(): void
    {
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        $started = $this->start();
        $codemode = $started->customTools->find('codemode');

        file_put_contents($this->cwd . '/myphp.json', "{\"name\": \"app\"}\n");
        $result = Async::run(static fn () => ($codemode->execute)('1', ['code' => '$r = $tools->read(["path" => "myphp.json"]); return [gettype($r), $r];'], null, null, $started->extensionRunner->toolContext('1')));

        $value = json_decode($result->content[count($result->content) - 1]->text, true);
        $this->assertSame('string', $value[0]);
        $this->assertStringContainsString('{"name": "app"}', $value[1]);
        $this->stop($started);
    }

    public function testANestedCallIsCheckedAgainstTheSchemaReportedUnderItsParentAndBilledToTheScript(): void
    {
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        mkdir($this->home . '/extensions', 0o755, true);
        file_put_contents($this->home . '/extensions/spend.php', <<<'PHP'
<?php
use Pig\Agent\AgentTool;
use Pig\Agent\AgentToolResult;
use Pig\Ai\Cost;
use Pig\Ai\TextContent;
use Pig\Ai\Usage;
use Pig\CodingAgent\Extensions\ToolDefinition;
use Pig\CodingAgent\Extensions\ExtensionApi;
return function (ExtensionApi $pig): void {
    $pig->registerTool(new ToolDefinition(
        name: 'spend',
        label: 'Spend',
        description: 'Spends a little on a model.',
        parameters: ['type' => 'object', 'properties' => ['amount' => ['type' => 'integer']], 'required' => ['amount']],
        execute: fn () => new AgentToolResult([new TextContent('spent')], null, new Usage(10, 2, 0, 0, 12, new Cost(0.001, 0.002, 0.0, 0.0, 0.003))),
    ));
};
PHP);
        $started = $this->start();
        $codemode = $started->customTools->find('codemode');
        $events = [];
        $started->session->subscribe(static function ($event) use (&$events): void {
            if ($event instanceof ToolExecutionStartEvent || $event instanceof ToolExecutionEndEvent) {
                $events[] = $event;
            }
        });

        $result = Async::run(static fn () => ($codemode->execute)('call-9', ['code' => 'return parallel_settled([fn () => $tools->spend(["amount" => "lots"]), fn () => $tools->spend(["amount" => 3])]);'], null, null, $started->extensionRunner->toolContext('call-9')));

        $value = json_decode($result->content[count($result->content) - 1]->text, true);
        $this->assertFalse($value[0]['ok']);
        $this->assertStringContainsString('Validation failed for tool "spend"', $value[0]['error'], 'the arguments are checked against the schema, with the message the model would read');
        $this->assertStringContainsString('amount', $value[0]['error']);
        $this->assertSame('spent', $value[1]['value']);
        $this->assertSame(['error', 'ok'], array_column($result->details['calls'], 'status'));

        // What the nested calls spent is not on the codemode result (that is for the script's own
        // `models.*` calls); it is on the session's recorder for the call, with the record of the
        // calls, for the loop to put on the tool result message — upstream's `nestedCalls` and the
        // `usage` it sums onto the message.
        $this->assertNull($result->usage);
        $nested = $started->session->takeNestedCalls('call-9');
        $this->assertSame(12, $nested['usage']->totalTokens, 'only the call that ran reported usage');
        $this->assertEqualsWithDelta(0.003, $nested['usage']->cost->total, 1e-9);
        $this->assertTrue($nested['calls']->complete);
        $this->assertSame(['call-9/1', 'call-9/2'], array_map(static fn ($c) => $c->id, $nested['calls']->calls));
        $this->assertSame(['error', 'ok'], array_map(static fn ($c) => $c->status, $nested['calls']->calls));
        $this->assertSame(['amount' => 3], $nested['calls']->calls[1]->arguments);
        $this->assertStringContainsString('Validation failed', $nested['calls']->calls[0]->error);
        $this->assertNull($started->session->takeNestedCalls('call-9'), 'taken once');

        // `tool_execution_*` events with `parentToolCallId`, so a listener sees the sub-calls.
        $this->assertSame(
            [['tool_execution_start', 'call-9/1', 'call-9'], ['tool_execution_end', 'call-9/1', 'call-9'], ['tool_execution_start', 'call-9/2', 'call-9'], ['tool_execution_end', 'call-9/2', 'call-9']],
            array_map(static fn ($e): array => [$e instanceof ToolExecutionStartEvent ? 'tool_execution_start' : 'tool_execution_end', $e->toolCallId, $e->parentToolCallId], $events),
        );
        $this->assertTrue($events[1]->isError);
        $this->assertFalse($events[3]->isError);
        $this->stop($started);
    }

    public function testTextItemsAreNumberedAndWhatEchoWroteFollowsInAConsoleBlock(): void
    {
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        $started = $this->start();
        $codemode = $started->customTools->find('codemode');

        $result = Async::run(static fn () => ($codemode->execute)('1', ['code' => 'text("first"); echo "printed one\n"; text("second"); echo "printed two"; return "returned";'], null, null, $started->extensionRunner->toolContext('1')));

        // Upstream's `formatOutput()` then `joinAdjacentText()`: one text block, each item headed.
        $this->assertCount(2, $result->content, 'the header and one joined text block');
        $this->assertSame(
            "==> text 1/3 <==\nfirst\n==> text 2/3 <==\nsecond\n==> text 3/3 <==\nreturned\n<console_output>\nprinted one\nprinted two\n</console_output>",
            $result->content[1]->text,
        );

        // One item gets no header, and a script that only returns reads as it did before.
        $alone = Async::run(static fn () => ($codemode->execute)('2', ['code' => 'return "just this";'], null, null, $started->extensionRunner->toolContext('2')));
        $this->assertSame('just this', $alone->content[1]->text);
        $this->stop($started);
    }

    public function testOnModeTellsEachToolHowAScriptCallsItAndOnlyModeHidesThemFromTheModel(): void
    {
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        $started = $this->start();
        $read = null;

        foreach ($started->session->agent->tools() as $tool) {
            if ($tool->definition()->name === 'read') {
                $read = $tool->definition();
            }
        }

        $this->assertNotNull($read);
        $this->assertStringNotContainsString('Codemode:', $read->description, 'upstream 1.9.0: a tool that resolves to its text says nothing, text being the default');
        $this->assertStringEndsWith('resolves to `{ output, truncated, full_output_path?, full_output_error?, exit_code, wall_time_seconds }`.', (string) self::declared($started, 'bash'), 'upstream\'s `on` mode: a tool that resolves to a value says how a script calls it');
        $this->assertNull(self::section($started), 'in `on` mode the agent\'s own tools are not listed again, and there is nothing else to list');
        $this->stop($started);

        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode'], 'codemode' => ['mode' => 'only']]));
        $started = $this->start();
        $this->assertSame(['codemode'], self::toolNames($started), 'upstream\'s `only` mode: the model is offered scripts alone');
        $declared = null;

        foreach ($started->session->agent->tools() as $tool) {
            $declared = $tool->definition()->description;
        }

        $section = (string) self::section($started);
        $this->assertStringContainsString('### `read`', $section, 'and the `codemode` section lists what it hid, with declarations whatever the budget');
        $this->assertStringContainsString('### `bash`', $section);

        // The hidden tools are still callable: the extension kept the list the loadout handed it.
        file_put_contents($this->cwd . '/note.txt', "hidden but reachable\n");
        $codemode = $started->customTools->find('codemode');
        $result = Async::run(static fn () => ($codemode->execute)('1', ['code' => 'return trim($tools->read(["path" => "note.txt"]));'], null, null, $started->extensionRunner->toolContext('1')));
        $this->assertSame('hidden but reachable', $result->content[count($result->content) - 1]->text);
        $this->stop($started);
    }

    public function testTheCodemodeToolAsksForGrammarSamplingSoAModelCanWriteRawSource(): void
    {
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        $started = $this->start();
        $codemode = $started->customTools->find('codemode');

        $this->assertSame('grammar', $codemode->constrainedSampling['type']);
        $this->assertStringContainsString('@options', $codemode->constrainedSampling['variants']['openai_lark']);
        $this->assertSame(\Pig\Codemode\Source::GRAMMAR, $codemode->constrainedSampling['variants']['openai_lark']);
        $this->stop($started);
    }

    public function testDescribeNamespaceFindsAServerByAnyOfItsNamesAndSearchToolsFiltersByThem(): void
    {
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        // Upstream 24382bedd: a namespace names its other names (`aliases`), in place of the rule that
        // took the part after its last `__`. Three `codemode` tools: callable from scripts, not declared.
        $extension = $this->root . '/namespaced.php';
        file_put_contents($extension, <<<'PHP'
            <?php
            use Pig\Agent\AgentToolResult;
            use Pig\Ai\TextContent;
            use Pig\CodingAgent\Extensions\{ExtensionApi, ToolDefinition};

            return static function (ExtensionApi $pig): void {
                $space = ['name' => 'mcp__dev-radius', 'aliases' => ['dev-radius'], 'description' => 'the radius server', 'instructions' => 'be gentle'];

                foreach ([['mcp__dev-radius__search', 'search radius', $space], ['mcp__dev-radius__fetch', 'fetch a radius page', $space], ['mcp__other__search', 'search elsewhere', ['name' => 'mcp__other', 'description' => null]]] as [$name, $description, $namespace]) {
                    $pig->registerTool(new ToolDefinition($name, $name, $description, ['type' => 'object', 'properties' => []], static fn () => new AgentToolResult([new TextContent('x')]), exposure: 'codemode', namespace: $namespace));
                }
            };
            PHP);
        $started = $this->start(extensions: [$extension]);
        $codemode = $started->customTools->find('codemode');

        $result = Async::run(static fn () => ($codemode->execute)('1', ['code' => <<<'PHP'
            return [
                describe_namespace('dev-radius'),
                describe_namespace('mcp__dev_radius')['tools'],
                describe_namespace('dev_radius')['name'],
                describe_namespace('nowhere'),
                array_column(search_tools('search', ['namespace' => 'dev_radius']), 'name'),
                array_column(search_tools('search', ['namespace' => 'mcp__other']), 'name'),
            ];
            PHP], null, null, $started->extensionRunner->toolContext('1')));

        $value = json_decode($result->content[count($result->content) - 1]->text, true);
        $this->assertSame(['name' => 'mcp__dev-radius', 'description' => 'the radius server', 'instructions' => 'be gentle', 'tools' => ['mcp__dev_radius__search', 'mcp__dev_radius__fetch']], $value[0]);
        $this->assertSame(['mcp__dev_radius__search', 'mcp__dev_radius__fetch'], $value[1]);
        $this->assertSame('mcp__dev-radius', $value[2]);
        $this->assertNull($value[3]);
        $this->assertSame(['mcp__dev_radius__search'], $value[4], 'the namespace filter takes an alias in identifier form');
        $this->assertSame(['mcp__other__search'], $value[5]);
        $this->stop($started);
    }

    public function testTheModelsNamespaceAnswersTheCatalogueAndRefusesABadCallBeforeAnyProviderIsReached(): void
    {
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        $started = $this->start();
        $codemode = $started->customTools->find('codemode');

        $result = Async::run(static fn () => ($codemode->execute)('1', ['code' => <<<'PHP'
            $chat = $models->getModelOfType('chat', 'anthropic', 'claude-sonnet-4-6');
            $classifiers = $models->getModelsOfType('classifier');
            $tries = [];
            foreach ([
                fn () => $models->getModelOfType('oops', 'a', 'b'),
                fn () => $models->getModelOfType('chat', 'anthropic/claude-sonnet-4-6'),
                fn () => $models->classify(null, []),
                fn () => $models->classify($chat, ['state' => [], 'questions' => []]),
                fn () => $models->classify($classifiers[0], ['state' => ['a' => 1], 'questions' => ['q' => ['type' => 'score', 'instructions' => 'rate', 'criteria' => 'bad']]]),
                fn () => $models->generateImages($models->getModelsOfType('image')[0], ['prompt' => 'a cat']),
                fn () => $models->Classify(),
                fn () => $models->classify($classifiers[0], ['state' => ['a' => 1], 'questions' => ['q' => ['type' => 'bool', 'instructions' => 'ok?', 'criteria' => ['true' => 'yes', 'false' => 'no']]], 'images' => ['not a block']]),
                fn () => $models->generateImages($models->getModelsOfType('image')[0], ['input' => [['type' => 'text', 'text' => 'a fox']]], '16:9'),
                fn () => $models->generateImages($models->getModelsOfType('image')[0], ['input' => [['type' => 'text', 'text' => 'a fox']]], ['16:9']),
                fn () => $models->generateImages($models->getModelsOfType('image')[0], ['input' => [['type' => 'text', 'text' => 'a fox']]], ['aspectRatio' => '   ']),
                fn () => $models->generateImages($models->getModelsOfType('image')[0], ['input' => [['type' => 'text', 'text' => 'a fox']]], ['size' => 1024]),
                fn () => $models->generateImages($models->getModelsOfType('image')[0], ['input' => [['type' => 'text', 'text' => 'a fox']]], ['apiKey' => 'evil-key']),
                fn () => $models->generateImages($models->getModelsOfType('image')[0], ['input' => [['type' => 'text', 'text' => 'a fox']]], ['aspect_ratio' => '16:9']),
                fn () => $models->generateImages(null, ['input' => []], '16:9'),
            ] as $try) {
                try { $try(); $tries[] = 'no error'; } catch (Throwable $e) { $tries[] = $e->getMessage(); }
            }
            $blind = $models->classify($models->getModelOfType('classifier', 'opencode', 'jev-1.13'), [
                'state' => ['a' => 1],
                'questions' => ['q' => ['type' => 'bool', 'instructions' => 'ok?', 'criteria' => ['true' => 'yes', 'false' => 'no']]],
                'images' => [['type' => 'image', 'data' => base64_encode('png'), 'mimeType' => 'image/png']],
            ]);
            return ['id' => $chat['id'], 'keys' => array_key_exists('headers', $chat), 'cost' => isset($chat['cost']['input']), 'classifiers' => count($classifiers) > 0, 'available' => $models->getAvailableOfType('chat', 'anthropic') !== [], 'tries' => $tries, 'blind' => [$blind['stopReason'], $blind['errorMessage']]];
            PHP], null, null, $started->extensionRunner->toolContext('1')));

        $value = json_decode($result->content[count($result->content) - 1]->text, true);
        $this->assertSame('claude-sonnet-4-6', $value['id']);
        $this->assertFalse($value['keys'], 'headers can carry credentials and never reach a script');
        $this->assertTrue($value['cost'], 'the price list goes out under upstream\'s name');
        $this->assertTrue($value['classifiers']);
        $this->assertTrue($value['available'], 'the test key for anthropic counts as available');
        $this->assertStringContainsString('Unknown model type "oops". Use "chat", "image", or "classifier".', $value['tries'][0]);
        $this->assertStringContainsString('expects three strings', $value['tries'][1]);
        $this->assertStringContainsString('expects a classifier model as its first argument, got null. $models->getModelOfType() returns null', $value['tries'][2]);
        $this->assertStringContainsString('"anthropic/claude-sonnet-4-6" is a chat model, not a classifier model.', $value['tries'][3]);
        $this->assertStringContainsString('context.questions.q is a "score" question, so criteria must list the levels', $value['tries'][4]);
        $this->assertStringContainsString('context.input must be a non-empty list of blocks, got null', $value['tries'][5]);
        // Upstream 1.9.0: a member spelled like exactly one but for case is that member, so
        // `Classify()` is `classify()` and fails as it would.
        $this->assertStringContainsString('$models->classify() expects a classifier model as its first argument', $value['tries'][6]);
        $this->assertStringContainsString('context.images[0] must be an image block with base64 data and a mimeType, got a string', $value['tries'][7]);
        // The third argument of generateImages() (c863bdf1): only aspectRatio and size, as non-empty strings.
        $this->assertStringContainsString('$models->generateImages() expects an options array as its third argument, got a string.', $value['tries'][8]);
        $this->assertStringContainsString('$models->generateImages() expects an options array as its third argument, got an array.', $value['tries'][9]);
        $this->assertStringContainsString('$models->generateImages() options.aspectRatio must be a non-empty string, got a string.', $value['tries'][10]);
        $this->assertStringContainsString('$models->generateImages() options.size must be a non-empty string, got a number.', $value['tries'][11]);
        $this->assertStringContainsString('$models->generateImages() does not accept options.apiKey.', $value['tries'][12]);
        $this->assertStringContainsString('$models->generateImages() does not accept options.aspect_ratio.', $value['tries'][13]);
        $this->assertStringContainsString('$models->generateImages() expects an image model as its first argument, got null.', $value['tries'][14]);
        $this->assertSame('error', $value['blind'][0], 'a picture for a text-only classifier is an error result, not an exception');
        $this->assertStringContainsString('Model opencode/jev-1.13 does not accept image input', $value['blind'][1]);
        $this->assertCount(1, $result->details['calls'], 'only the image call for the text-only model reached Models::classify()');
        $this->assertSame('error', $result->details['calls'][0]['status']);
        $this->stop($started);
    }

    public function testGenerateImagesReachesAnExtensionsImageModelAndItsUsageIsBilledToTheScript(): void
    {
        // An extension's own image generation (upstream's provider `images`), reached the way every
        // image model is: listed by `getAvailableOfType('image')`, generated by `generateImages()`, its
        // usage on the codemode result where the session bills it.
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        mkdir($this->home . '/extensions', 0o755, true);
        $seenKey = $this->home . '/seen-key';
        file_put_contents($this->home . '/extensions/pics.php', str_replace('SEEN_KEY', var_export($seenKey, true), <<<'PHP'
<?php
use Pig\Ai\AssistantImages;
use Pig\Ai\Cost;
use Pig\Ai\ImageContent;
use Pig\Ai\ImageModel;
use Pig\Ai\ImagesContext;
use Pig\Ai\ImagesOptions;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\Timestamp;
use Pig\Ai\Usage;
use Pig\CodingAgent\Extensions\ExtensionApi;
return function (ExtensionApi $pig): void {
    $pig->registerProvider('zzpics', [
        'baseUrl' => 'https://pics.example',
        'apiKey' => 'sk-pics',
        'models' => [['type' => 'image', 'id' => 'painter', 'name' => 'Painter', 'api' => 'zz-images', 'input' => ['text'], 'output' => ['image', 'text']]],
        'images' => ['zz-images' => static function (ImageModel $model, ImagesContext $context, ImagesOptions $options): AssistantImages {
            file_put_contents(SEEN_KEY, $options->apiKey . '|' . $context->input[0]->text . '|' . $options->aspectRatio . '|' . $options->size);

            return new AssistantImages($model->api, $model->provider, $model->id, [new TextContent('painted'), new ImageContent('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'image/png')], StopReason::Stop, Timestamp::nowMs(), usage: new Usage(7, 1290, 0, 0, 1297, new Cost(0.0, 0.039, 0.0, 0.0, 0.039)));
        }],
    ]);
};
PHP));
        $started = $this->start();
        $codemode = $started->customTools->find('codemode');

        $result = Async::run(static fn () => ($codemode->execute)('1', ['code' => <<<'PHP'
            $available = $models->getAvailableOfType('image', 'zzpics');
            $r = $models->generateImages($available[0], ['input' => [['type' => 'text', 'text' => 'a cat']]], ['aspectRatio' => ' 16:9 ', 'size' => '2K']);
            foreach ($r['output'] as $block) { if ($block['type'] === 'image') { image($block); } }
            return ['ids' => array_column($available, 'id'), 'stop' => $r['stopReason'], 'types' => array_column($r['output'], 'type')];
            PHP], null, null, $started->extensionRunner->toolContext('1')));

        $value = json_decode($result->content[count($result->content) - 1]->text, true);
        $this->assertSame(['painter'], $value['ids']);
        $this->assertSame('stop', $value['stop']);
        $this->assertSame(['text', 'image'], $value['types']);
        // The options reach the implementation, trimmed (c863bdf1).
        $this->assertSame('sk-pics|a cat|16:9|2K', file_get_contents($seenKey), 'the provider\'s key and the options reached the implementation');
        $images = array_values(array_filter($result->content, static fn ($b): bool => $b instanceof \Pig\Ai\ImageContent));
        $this->assertCount(1, $images);
        $this->assertSame('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', $images[0]->data);

        $this->assertNotNull($result->usage, 'billed to the codemode call');
        $this->assertSame(1297, $result->usage->totalTokens);
        $this->assertEqualsWithDelta(0.039, $result->usage->cost->total, 1e-9);
        $this->assertSame('ok', $result->details['calls'][0]['status']);
        $this->assertEqualsWithDelta(0.039, $result->details['calls'][0]['cost'], 1e-9);

        // `saveImages()` wrote the picture for the model; the label in front of it says where.
        $label = $result->content[array_search($images[0], $result->content, true) - 1];
        $this->assertInstanceOf(TextContent::class, $label);
        $this->assertSame(1, preg_match('#saved to (\S+\.png)#', $label->text, $m));
        unlink($m[1]);

        $this->stop($started);
    }

    public function testAnExtensionProvidersImageModelsAreAvailableToAScriptOnceSignedIn(): void
    {
        // Asked of pig-antigravity's image models while that extension was bundled with pig. The
        // rule is the core's — a provider an extension registers offers a script its image models
        // only once there is a credential for it — so it is asked of a stand-in here.
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        $extension = $this->home . '/zz-pictures.php';
        file_put_contents($extension, <<<'PHP'
            <?php

            declare(strict_types=1);

            use Pig\Ai\AssistantImages;
            use Pig\Ai\Extension\Provider;
            use Pig\Ai\Extension\ProviderImages;
            use Pig\Ai\ImageApi;
            use Pig\Ai\ImageModel;
            use Pig\Ai\ImagesContext;
            use Pig\Ai\ImagesOptions;
            use Pig\CodingAgent\Extensions\ExtensionApi;

            return static function (ExtensionApi $pig): void {
                $pig->registerProvider(new Provider(
                    id: 'zz-pictures',
                    name: 'Zz Pictures',
                    models: [],
                    envKeys: ['ZZ_PICTURES_KEY'],
                    images: [
                        new ImageModel('zz-draw', 'Zz Draw', ImageApi::Extension, 'zz-pictures', 'https://zz-pictures.invalid'),
                        new ImageModel('zz-draw-pro', 'Zz Draw Pro', ImageApi::Extension, 'zz-pictures', 'https://zz-pictures.invalid'),
                    ],
                    imageApi: new class implements ProviderImages {
                        #[\Override]
                        public function generateImages(ImageModel $model, ImagesContext $context, ImagesOptions $options): AssistantImages
                        {
                            throw new \LogicException('nothing here draws');
                        }
                    },
                ));
            };
            PHP);
        $code = ['code' => <<<'PHP'
            return array_column($models->getAvailableOfType('image', 'zz-pictures'), 'id');
            PHP];

        $signedOut = $this->start(extensions: [$extension]);
        $codemode = $signedOut->customTools->find('codemode');
        $content = Async::run(static fn () => ($codemode->execute)('1', $code, null, null, $signedOut->extensionRunner->toolContext('1')))->content;
        $this->assertSame([], json_decode($content[count($content) - 1]->text, true), 'not before signing in: ' . $content[count($content) - 1]->text);
        $this->stop($signedOut);
        \Pig\Ai\Extension\ProviderRegistry::forget();

        $auth = Auth::inMemory(Settings::load($this->cwd, $this->home));
        $auth->setApiKey('zz-pictures', 'a-key');
        $signedIn = $this->start(auth: $auth, extensions: [$extension]);
        $codemode = $signedIn->customTools->find('codemode');
        $content = Async::run(static fn () => ($codemode->execute)('1', $code, null, null, $signedIn->extensionRunner->toolContext('1')))->content;
        $value = json_decode($content[count($content) - 1]->text, true);
        $this->assertSame(['zz-draw', 'zz-draw-pro'], $value);
        $this->stop($signedIn);
        \Pig\Ai\Extension\ProviderRegistry::forget();
    }

    public function testAToolResultWithAPictureInItReachesTheScriptAsABlockImageCanShow(): void
    {
        // Upstream's `models.generateImages()` answers image blocks that `image()` shows as they
        // are. pig's pictures come back from tools — `read` on a PNG, `generate_image` — and a
        // script used to get the text half only: "Saved image to …", and then a second `read`
        // to show what it had just made. The pictures ride beside the text now, MCP-shaped.
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        // A 1×1 PNG is a valid PNG and is all `read` needs; nothing here reaches a provider.
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        file_put_contents($this->cwd . '/dot.png', $png);
        $started = $this->start();
        $codemode = $started->customTools->find('codemode');

        $result = Async::run(static fn () => ($codemode->execute)('1', ['code' => <<<'PHP'
            $r = $tools->read(['path' => 'dot.png']);
            image($r['images'][0]);
            return ['keys' => array_keys($r), 'mime' => $r['images'][0]['mimeType'], 'type' => $r['images'][0]['type']];
            PHP], null, null, $started->extensionRunner->toolContext('1')));

        $images = array_values(array_filter($result->content, static fn ($b): bool => $b instanceof \Pig\Ai\ImageContent));
        $this->assertCount(1, $images, 'the picture the script showed is on the result');
        $this->assertSame(base64_encode($png), $images[0]->data, 'byte for byte: no re-encoding on the way through the sandbox');

        // Upstream's `saveImages()`: the model has no other way to reach the bytes it is shown.
        $at = array_search($images[0], $result->content, true);
        $label = $result->content[$at - 1];
        $this->assertInstanceOf(\Pig\Ai\TextContent::class, $label);
        $this->assertMatchesRegularExpression('#^\[Image saved to (\S+\.png) \(image/png, \d+B\)\]$#', $label->text, 'the path line sits right in front of the picture');
        preg_match('#saved to (\S+\.png)#', $label->text, $m);
        $this->assertSame($png, file_get_contents($m[1]), 'the file holds the bytes the model was shown');
        unlink($m[1]);
        $value = json_decode($result->content[count($result->content) - 1]->text, true);
        $this->assertSame(['text', 'images'], $value['keys']);
        $this->assertSame('image/png', $value['mime']);
        $this->assertSame('image', $value['type']);
        $this->stop($started);
    }

    public function testAPictureInAReturnedOrPrintedValueIsShownNotSentAsBase64(): void
    {
        // A script that returned a tool result whole — `return ['shot' => $tools->android_observe(...)]`
        // — sent the picture as base64 text: 30,000 tokens of a screenshot, cut off by the output
        // limit, that the model could not see. Upstream never hands a script a picture, so it
        // never had this; pig does, so a block inside a returned or printed value is shown.
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        file_put_contents($this->cwd . '/dot.png', $png);
        $started = $this->start();
        $codemode = $started->customTools->find('codemode');

        $result = Async::run(static fn () => ($codemode->execute)('1', ['code' => <<<'PHP'
            $r = $tools->read(['path' => 'dot.png']);
            text(['printed' => $r]);
            return ['returned' => $r];
            PHP], null, null, $started->extensionRunner->toolContext('1')));

        $images = array_values(array_filter($result->content, static fn ($b): bool => $b instanceof \Pig\Ai\ImageContent));
        $this->assertCount(1, $images, 'the same picture twice is one image');
        $this->assertSame(base64_encode($png), $images[0]->data);

        $text = implode("\n", array_map(static fn ($b): string => $b->text, array_filter($result->content, static fn ($b): bool => $b instanceof \Pig\Ai\TextContent)));
        $this->assertStringNotContainsString(base64_encode($png), $text, 'no base64 in the text');
        $this->assertSame(2, substr_count($text, '"[image: image/png, shown as an image]"'), 'each place the block was says what became of it');
        foreach (glob(sys_get_temp_dir() . '/pig-codemode-*.png') ?: [] as $saved) {
            if (file_get_contents($saved) === $png) {
                unlink($saved);
            }
        }
        $this->stop($started);
    }

    /** Upstream #11501: a union or multi-line output type is summarised, not sent whole every request. */
    public function testUnionAndMultiLineOutputTypesAreSummarised(): void
    {
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        $started = $this->start();
        $codemode = $started->customTools->find('codemode');
        $tool = static fn (string $name, array $outputSchema): AgentTool => new class ($name, $outputSchema) implements AgentTool {
            public function __construct(private string $name, private array $outputSchema)
            {
            }

            #[\Override]
            public function definition(): Tool
            {
                return new Tool($this->name, "{$this->name} tool", ['type' => 'object', 'properties' => []], outputSchema: $this->outputSchema);
            }

            #[\Override]
            public function label(): string
            {
                return $this->name;
            }

            #[\Override]
            public function execute(string $toolCallId, array $arguments, ?\Pig\Async\AbortSignal $signal = null, ?\Closure $onUpdate = null): AgentToolResult
            {
                return new AgentToolResult([]);
            }
        };
        $process = $tool('process', ['anyOf' => [
            ['type' => 'object', 'properties' => [
                'action' => ['const' => 'start', 'type' => 'string'],
                'process' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'description' => 'Process id'], 'pid' => ['type' => 'integer']], 'required' => ['id', 'pid']],
            ], 'required' => ['action', 'process']],
            ['type' => 'object', 'properties' => [
                'action' => ['const' => 'list', 'type' => 'string'],
                'processes' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string']], 'required' => ['id']]],
                'truncated' => ['type' => 'boolean'],
            ], 'required' => ['action', 'processes']],
        ]]);
        $entries = $tool('entries', ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'size' => ['type' => 'integer']], 'required' => ['id', 'size']]]);
        $count = $tool('count', ['type' => 'number']);
        // Upstream #11850: an MCP server's models in `$defs`, reached through `$ref`, and a cycle.
        $refs = $tool('refs', [
            'type' => 'object',
            'properties' => ['structuredContent' => ['$ref' => '#/$defs/Result'], 'kind' => ['$ref' => '#/$defs/Kind']],
            'required' => ['kind'],
            '$defs' => [
                'Result' => ['type' => 'object', 'properties' => ['rows' => ['type' => 'array'], 'next' => ['$ref' => '#/$defs/Result']], 'required' => ['rows']],
                'Kind' => ['const' => 'table'],
            ],
        ]);

        $descriptions = ($codemode->prepareLoadout)(new \Pig\CodingAgent\Tools\LoadoutView([$process, $entries, $count, $refs], [$process, $entries, $count, $refs], [$process, $entries, $count, $refs], static fn (): string => 'direct', static fn (): ?array => null, static fn (): array => []))['descriptions'];
        $this->assertSame('refs tool' . "\n\nCodemode: `\$tools->refs([...])` resolves to `{ structuredContent?: { rows, next? }, kind: \"table\" }`.", $descriptions['refs']);

        $this->assertSame('process tool' . "\n\nCodemode: `\$tools->process([...])` resolves to `{ action: \"start\", process } | { action: \"list\", processes, truncated? }`.", $descriptions['process']);
        $this->assertSame('entries tool' . "\n\nCodemode: `\$tools->entries([...])` resolves to a value; `api(\"entries\")` shows its type.", $descriptions['entries']);
        $this->assertSame('count tool' . "\n\nCodemode: `\$tools->count([...])` resolves to `float`.", $descriptions['count']);
        $this->stop($started);
    }

    public function testBashResolvesToItsStructuredOutputEvenWhenTheCommandFails(): void
    {
        // Upstream's `bashOutputSchema` and `toScriptValue()`: `{ output, truncated,
        // full_output_path?, full_output_error?, exit_code, wall_time_seconds }`, also for a non-zero exit — and the
        // session variables, which the session describes to every command.
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        $started = $this->start();
        $bash = null;

        foreach ($started->session->agent->tools() as $tool) {
            if ($tool->definition()->name === 'bash') {
                $bash = $tool->definition();
            }
        }

        $this->assertNotNull($bash);
        $this->assertStringEndsWith(
            "\n\nCodemode: `\$tools->bash([...])` resolves to `{ output, truncated, full_output_path?, full_output_error?, exit_code, wall_time_seconds }`.",
            $bash->description,
        );

        $codemode = $started->customTools->find('codemode');
        $result = Async::run(static fn () => ($codemode->execute)('1', ['code' => <<<'PHP'
            $ok = $tools->bash(['command' => 'printf "%s" "$PIG_SESSION_ID"']);
            $bad = $tools->bash(['command' => 'echo nope; exit 2']);
            return ['ok' => $ok['output'], 'okExit' => $ok['exit_code'], 'bad' => $bad['output'], 'badExit' => $bad['exit_code'], 'keys' => array_keys($bad)];
            PHP], null, null, $started->extensionRunner->toolContext('1')));

        $value = json_decode($result->content[count($result->content) - 1]->text, true);
        $this->assertSame($started->session->store()?->id, $value['ok']);
        $this->assertSame(0, $value['okExit']);
        $this->assertSame("nope\n", $value['bad']);
        $this->assertSame(2, $value['badExit']);
        $this->assertSame(['output', 'truncated', 'exit_code', 'wall_time_seconds'], $value['keys']);
        $this->stop($started);
    }

    public function testAFailedScriptIsAnErrorThatStillShowsItsCalls(): void
    {
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        $started = $this->start();
        $codemode = $started->customTools->find('codemode');

        try {
            Async::run(static fn () => ($codemode->execute)('1', ['code' => '$x = $tools->read(["path" => "nope.txt"]); return $x;'], null, null, $started->extensionRunner->toolContext('1')));
            $this->fail('the script failed');
        } catch (\Pig\Agent\AgentError $error) {
            $this->assertStringContainsString("Script failed", $error->getMessage());
            $this->assertStringContainsString('Script error:', $error->getMessage());
            $this->assertStringContainsString('Tool calls made before the failure (they are not undone): read (error)', $error->getMessage());
            $this->assertSame('read', $error->details['calls'][0]['name']);
        }

        try {
            Async::run(static fn () => ($codemode->execute)('1', ['code' => '   '], null, null, $started->extensionRunner->toolContext('1')));
            $this->fail('refused');
        } catch (\Pig\Agent\AgentError $error) {
            $this->assertStringContainsString('Expected PHP source text', $error->getMessage());
        }

        $this->stop($started);
    }

    public function testTheStoreSurvivesBetweenScriptsThroughTheSessionFile(): void
    {
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        $started = $this->start();
        $codemode = $started->customTools->find('codemode');
        Async::run(static fn () => ($codemode->execute)('1', ['code' => 'store("count", 41); return null;'], null, null, $started->extensionRunner->toolContext('1')));
        $result = Async::run(static fn () => ($codemode->execute)('2', ['code' => 'return load("count") + 1;'], null, null, $started->extensionRunner->toolContext('2')));

        $this->assertSame('42', $result->content[count($result->content) - 1]->text);
        $entries = $started->store->customEntries('codemode-store');
        $this->assertCount(1, $entries, "upstream's entry type, so a conversation moved to pi keeps its store");
        $this->assertSame(['set' => ['count' => 41], 'delete' => []], $entries[0]->data);
        $this->stop($started);
    }

    public function testOutputPastTheBudgetIsCutInTheMiddleAndSaved(): void
    {
        file_put_contents($this->home . '/settings.json', json_encode(['defaultTools' => ['+codemode']]));
        $started = $this->start();
        $codemode = $started->customTools->find('codemode');

        $result = Async::run(static fn () => ($codemode->execute)('1', ['code' => "// @options: {\"max_output_tokens\": 100}\nforeach (range(1, 300) as \$i) { text(\"line {\$i}\"); } return null;"], null, null, $started->extensionRunner->toolContext('1')));

        $text = $result->content[1]->text;
        $this->assertStringStartsWith('Warning: truncated output (original token count:', $text);
        $this->assertStringContainsString('line 1', $text);
        $this->assertStringContainsString('line 300', $text);
        $this->assertStringContainsString('chars truncated', $text);
        $this->assertFileExists($result->details['fullOutputPath']);
        $this->assertStringContainsString("line 150\n", (string) file_get_contents($result->details['fullOutputPath']));
        unlink($result->details['fullOutputPath']);
        $this->stop($started);
    }
}
