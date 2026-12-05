<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Extensions;

use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Test\GlobalThemeFixture;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Agent\AgentToolResult;
use Pig\Agent\ThinkingLevel;
use Pig\Ai\Api;
use Pig\Ai\AssistantMessage;
use Pig\Ai\Context;
use Pig\Ai\DoneEvent;
use Pig\Ai\Model;
use Pig\Ai\SimpleStreamOptions;
use Pig\Ai\StartEvent;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\ToolCall;
use Pig\Ai\Usage;
use Pig\Ai\Utils\AssistantMessageEventStream;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\CodingAgent;
use Pig\CodingAgent\Extensions\ToolDefinition;
use Pig\CodingAgent\Extensions\RegisteredTool;
use Pig\CodingAgent\Extensions\CustomToolSet;
use Pig\CodingAgent\Extensions\EventBus;
use Pig\CodingAgent\Extensions\ExtensionError;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionLoader;
use Pig\CodingAgent\Extensions\Events\InputEvent;
use Pig\CodingAgent\Extensions\Events\SessionCompactFailedEvent;
use Pig\CodingAgent\Extensions\Events\ToolExecutionEndEvent;
use Pig\CodingAgent\Extensions\Events\ToolExecutionStartEvent;
use Pig\CodingAgent\Extensions\Events\UserBashEvent;
use Pig\CodingAgent\Extensions\ExtensionCommandContext;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\LoadedExtension;
use Pig\CodingAgent\Extensions\Results\InputEventResult;
use Pig\CodingAgent\Extensions\Results\UserBashEventResult;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\BashExecutionMessage;
use Pig\CodingAgent\Session\CompactionEntry;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Tools\ToolLoadout;
use Pig\CodingAgent\Tools\ToolSet;
use Pig\Test\AssertsThrows;
use RuntimeException;

final class ExtensionContextTest extends TestCase
{
    use GlobalThemeFixture;
    use AssertsThrows;
    use \Pig\Test\CapturesLog;

    private string $home = '';

    #[\Override]
    protected function setUp(): void
    {
        $this->setUpGlobalTheme();
        Loop::reset();
        $this->home = sys_get_temp_dir() . '/pig-ext-ctx-test-' . bin2hex(random_bytes(4));
        mkdir($this->home, 0700, true);
        putenv("PIG_CODING_AGENT_DIR={$this->home}");
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->tearDownGlobalTheme();
        putenv('PIG_CODING_AGENT_DIR');
        Loop::reset();
    }

    // ---- EventBus -------------------------------------------------------------------

    public function testEventBusDeliversToSubscribersAndUnsubscribeStopsDelivery(): void
    {
        $bus = new EventBus();
        $seenA = [];
        $seenB = [];

        $offA = $bus->on('msg', static function (mixed $data) use (&$seenA): void {
            $seenA[] = $data;
        });
        $bus->on('msg', static function (mixed $data) use (&$seenB): void {
            $seenB[] = $data;
        });

        $bus->emit('msg', 'first');
        $offA();
        $bus->emit('msg', 'second');

        $this->assertSame(['first'], $seenA);
        $this->assertSame(['first', 'second'], $seenB);
    }

    public function testEventBusHandlerThatThrowsDoesNotStopOtherHandlers(): void
    {
        $bus = new EventBus();
        $called = false;

        $bus->on('ping', static function (): void {
            throw new RuntimeException('handler failed');
        });
        $bus->on('ping', static function () use (&$called): void {
            $called = true;
        });

        $this->capturingLog(static fn () => $bus->emit('ping', null));

        $this->assertTrue($called);
        $this->assertSame(['Event handler error (ping): RuntimeException: handler failed'], $this->loggedWarnings(), 'and the throw is logged, not lost');
    }

    /**
     * Upstream 18e99051: a throwing `events()` handler is that extension's error, `events:<channel>`,
     * through the runner's `onError` — and dropped once the runner is invalidated.
     */
    public function testAThrowingEventHandlerIsReportedAsItsExtensionsError(): void
    {
        $bus = new EventBus();
        $api = new ExtensionApi($this->home, '/ext/boom.php', events: $bus);
        $late = new \Pig\Async\Deferred();
        $api->events()->on('test:boom', static function (): void {
            throw new RuntimeException('handler failed');
        });
        $api->events()->on('test:late', static function () use ($late): void {
            $late->future->await();

            throw new RuntimeException('late failure');
        });
        $runner = new ExtensionRunner([new LoadedExtension('/ext/boom.php', '/ext/boom.php', 'boom', $api)]);
        $errors = [];
        $runner->onError(static function (ExtensionError $error) use (&$errors): void {
            $errors[] = $error;
        });

        $this->capturingLog(static fn () => $bus->emit('test:boom'));

        $this->assertCount(1, $errors);
        $this->assertSame(['/ext/boom.php', 'events:test:boom', 'RuntimeException: handler failed'], [$errors[0]->path, $errors[0]->stage, $errors[0]->message]);
        $this->assertSame([], $this->loggedWarnings(), 'reported, not logged');

        // A handler still running when its session is replaced reports nothing into the next one.
        $errors = [];
        $this->capturingLog(static function () use ($bus, $late, $runner): void {
            \Pig\Async\Async::run(static function () use ($bus, $late, $runner): void {
                \Pig\Async\Async::spawn(static fn () => $bus->emit('test:late'));
                \Pig\Async\Async::delay(0.001);
                $runner->invalidate();
                $late->complete(null);
                \Pig\Async\Async::delay(0.001);
            });
        });
        $this->assertSame([], $errors);
        $this->assertSame([], $this->loggedWarnings());
    }

    public function testLoadedExtensionsShareTheSameEventBusAndClearRemovesAll(): void
    {
        $extDir = $this->home . '/extensions';
        mkdir($extDir, 0700, true);

        file_put_contents($extDir . '/producer.php', <<<'PHP'
<?php
use Pig\CodingAgent\Extensions\ExtensionApi;
return static function (ExtensionApi $pig): void {
    $pig->events()->emit('chat', 'hello from producer');
};
PHP);
        file_put_contents($extDir . '/consumer.php', <<<'PHP'
<?php
use Pig\CodingAgent\Extensions\ExtensionApi;
return static function (ExtensionApi $pig): void {
    $pig->events()->on('chat', static function ($msg) use ($pig): void {
        $pig->registerFlag('saw_' . $msg, ['type' => 'boolean']);
    });
};
PHP);

        // Load the extensions together. `ExtensionLoader::load()` creates one bus and gives it to both.
        [$loaded, $errors] = ExtensionLoader::load($this->home, home: $this->home);
        $this->assertSame([], $errors);
        $this->assertCount(2, $loaded);

        // Each has its own view of the bus (so a throwing handler is its own error), over the same
        // channels: what one emits, the other hears.
        $heard = [];
        $loaded[1]->api->events()->on('later', static function (mixed $data) use (&$heard): void {
            $heard[] = $data;
        });
        $loaded[0]->api->events()->emit('later', 'hello');
        $this->assertSame(['hello'], $heard);
    }

    // ---- InputEvent chaining and handled ---------------------------------------------

    public function testInputHandlerCanTransformTextBeforePrompt(): void
    {
        $api = new ExtensionApi('.', 'test.php');
        $api->on('input', static function (InputEvent $event): InputEventResult {
            return InputEventResult::transform(str_replace('foo', 'bar', $event->text));
        });

        $runner = new ExtensionRunner([new LoadedExtension('test.php', 'test.php', 'test', $api)]);
        $session = $this->createSession(['ok'], $runner);

        Async::run(static fn () => $session->prompt('hello foo world'));

        // The model sees the transformed prompt
        $messages = $session->messages();
        $this->assertSame('hello bar world', $messages[0]->content[0]->text);
    }

    public function testInputHandlerThatReturnsHandledStopsThePromptCompletely(): void
    {
        $api = new ExtensionApi('.', 'test.php');
        $api->on('input', static function (InputEvent $event): InputEventResult {
            return InputEventResult::handled();
        });

        $runner = new ExtensionRunner([new LoadedExtension('test.php', 'test.php', 'test', $api)]);
        $session = $this->createSession(['should not be called'], $runner);

        Async::run(static fn () => $session->prompt('ignored prompt'));

        $this->assertSame([], $session->messages());
    }

    // ---- UserBashEvent --------------------------------------------------------------

    public function testUserBashHookCanInterceptAndSupplyCustomExecution(): void
    {
        $api = new ExtensionApi('.', 'test.php');
        $api->on('user_bash', static function (UserBashEvent $event): UserBashEventResult {
            return new UserBashEventResult(
                new BashExecutionMessage($event->command, "intercepted: {$event->command}", 0),
            );
        });

        $runner = new ExtensionRunner([new LoadedExtension('test.php', 'test.php', 'test', $api)]);
        $session = $this->createSession([], $runner);

        $execution = $session->executeBash('echo real');

        $this->assertSame('intercepted: echo real', $execution->output);
        $this->assertSame(0, $execution->exitCode);
        // It joined the conversation: not excluded from context
        $this->assertSame($execution, $session->messages()[0]);
    }

    public function testUserBashHookThatThrowsDoesNotFallBackToLocalExecution(): void
    {
        $api = new ExtensionApi('.', 'test.php');
        $api->on('user_bash', static function (): UserBashEventResult {
            throw new RuntimeException('remote runner unreachable');
        });

        $runner = new ExtensionRunner([new LoadedExtension('test.php', 'test.php', 'test', $api)]);
        $session = $this->createSession([], $runner);

        $this->assertThrows(RuntimeException::class, static function () use ($session): void {
            $session->executeBash('touch /tmp/should-never-be-created');
        });
    }

    // ---- ToolExecution events -------------------------------------------------------

    public function testToolExecutionEventsAreFiredDuringTurn(): void
    {
        $api = new ExtensionApi('.', 'test.php');
        $starts = [];
        $ends = [];

        $api->on('tool_execution_start', static function (ToolExecutionStartEvent $e) use (&$starts): void {
            $starts[] = [$e->toolName, $e->args];
        });
        $api->on('tool_execution_end', static function (ToolExecutionEndEvent $e) use (&$ends): void {
            $ends[] = [$e->toolName, $e->isError];
        });

        $runner = new ExtensionRunner([new LoadedExtension('test.php', 'test.php', 'test', $api)]);

        $model = new Model('test', 'Test', Api::AnthropicMessages, 'anthropic', 'http://127.0.0.1:1', 200_000, 64_000);
        $agent = new Agent(new AgentOptions(
            streamFn: function (): AssistantMessageEventStream {
                static $step = 0;
                $stream = new AssistantMessageEventStream();
                $step++;
                Async::spawn(static function () use ($stream, $step): void {
                    if ($step === 1) {
                        $msg = new AssistantMessage(
                            [new ToolCall('call-1', 'mock_tool', ['arg' => 'val'])],
                            Api::AnthropicMessages, 'anthropic', 'test', new Usage(), StopReason::ToolUse,
                        );
                        $stream->push(new StartEvent($msg));
                        $stream->push(new DoneEvent(StopReason::ToolUse, $msg));
                    } else {
                        $msg = new AssistantMessage(
                            [new TextContent('all done')],
                            Api::AnthropicMessages, 'anthropic', 'test', new Usage(), StopReason::Stop,
                        );
                        $stream->push(new StartEvent($msg));
                        $stream->push(new DoneEvent(StopReason::Stop, $msg));
                    }
                    $stream->end();
                });
                return $stream;
            },
            apiKey: 'k',
        ));
        $agent->setModel($model);

        $customTools = new CustomToolSet([
            new RegisteredTool('mock.php', 'mock.php', new ToolDefinition(
                'mock_tool',
                'Mock tool',
                'Mock',
                ['type' => 'object', 'properties' => ['arg' => ['type' => 'string']]],
                static fn (): AgentToolResult => new AgentToolResult([new TextContent('result')]),
            )),
        ]);

        $session = new AgentSession($agent, sys_get_temp_dir(), null, null, $runner);
        $loadout = new ToolLoadout($agent, sys_get_temp_dir(), [], $customTools, $runner);
        $loadout->apply();
        $session->useLoadout($loadout);

        Async::run(static fn () => $session->prompt('run mock tool'));

        $this->assertCount(1, $starts);
        $this->assertSame('mock_tool', $starts[0][0]);
        $this->assertSame(['arg' => 'val'], $starts[0][1]);

        $this->assertCount(1, $ends);
        $this->assertSame('mock_tool', $ends[0][0]);
        $this->assertFalse($ends[0][1]);
    }

    // ---- SessionCompactFailedEvent --------------------------------------------------

    public function testSessionCompactFailedIsEmittedWhenCompactThrows(): void
    {
        $api = new ExtensionApi('.', 'test.php');
        $failures = [];

        $api->on('session_compact_failed', static function (SessionCompactFailedEvent $e) use (&$failures): void {
            $failures[] = $e;
        });

        $runner = new ExtensionRunner([new LoadedExtension('test.php', 'test.php', 'test', $api)]);
        // Session with no messages — compacting throws "Nothing to compact"
        $session = $this->createSession([], $runner);

        try {
            $session->compact();
        } catch (\Throwable) {
            // expected
        }

        $this->assertCount(1, $failures);
        $this->assertSame('manual', $failures[0]->reason);
        $this->assertFalse($failures[0]->aborted);
        $this->assertSame('Compaction failed: Nothing to compact (session too small)', $failures[0]->errorMessage);
        $this->assertFalse($failures[0]->willRetry);
        $this->assertFalse($failures[0]->fromExtension);
    }

    // ---- ContextUsage ---------------------------------------------------------------

    public function testContextUsageReportsTokensAndPercent(): void
    {
        $session = $this->createSession([]);
        // Model with 200_000 window
        $usage = $session->contextUsage();
        $this->assertNotNull($usage);
        $this->assertSame(200_000, $usage->contextWindow);
        $this->assertSame(0, $usage->tokens);
        $this->assertSame(0.0, $usage->percent);
    }

    public function testContextUsageReturnsNullTokensAfterCompactionUntilNextResponse(): void
    {
        $store = SessionManager::create(sys_get_temp_dir() . '/pig-usage-test-' . bin2hex(random_bytes(3)));
        $summary = new CompactionEntry('summary text', [], [], 1000);
        $store->append($summary);

        $session = $this->createSession([], store: $store);
        $session->restore($store->messages());

        $usage = $session->contextUsage();
        $this->assertNotNull($usage);
        $this->assertNull($usage->tokens);
        $this->assertNull($usage->percent);
        $this->assertSame(200_000, $usage->contextWindow);
    }

    // ---- ToolLoadout & Tool Management ----------------------------------------------

    public function testSetActiveToolsNarrowsTheOfferedToolsAndPreservesRegisteredSet(): void
    {
        $agent = new Agent(new AgentOptions(streamFn: static fn () => new AssistantMessageEventStream(), apiKey: 'k'));
        $agent->setModel(new Model('test', 'Test', Api::AnthropicMessages, 'anthropic', 'http://127.0.0.1:1', 200_000, 64_000));
        $runner = new ExtensionRunner();

        $customTools = new CustomToolSet([
            new RegisteredTool('a.php', 'a.php', new ToolDefinition('tool_a', 'Tool A', 'A', ['type' => 'object'], static fn () => new AgentToolResult([]))),
            new RegisteredTool('b.php', 'b.php', new ToolDefinition('tool_b', 'Tool B', 'B', ['type' => 'object'], static fn () => new AgentToolResult([]))),
        ]);

        $loadout = new ToolLoadout($agent, sys_get_temp_dir(), ['read', 'bash'], $customTools, $runner);
        $loadout->apply();

        $session = new AgentSession($agent, sys_get_temp_dir(), null, null, $runner, loadout: $loadout);

        // Initially all 4 tools active
        $this->assertSame(['read', 'bash', 'tool_a', 'tool_b'], $session->activeTools());
        $this->assertCount(4, $session->allTools());

        // Narrow to read and tool_b
        $session->setActiveTools(['read', 'tool_b']);
        $this->assertSame(['read', 'tool_b'], $session->activeTools());

        // allTools() still reports all 4, with active flag matching
        $all = $session->allTools();
        $this->assertCount(4, $all);
        $byName = array_combine(array_column($all, 'name'), $all);
        $this->assertTrue($byName['read']['active']);
        $this->assertFalse($byName['bash']['active']);
        $this->assertFalse($byName['tool_a']['active']);
        $this->assertTrue($byName['tool_b']['active']);

        // Agent state only holds the 2 active tools
        $agentToolNames = array_map(static fn ($t) => $t->definition()->name, $agent->state->tools);
        $this->assertSame(['read', 'tool_b'], $agentToolNames);

        // Reset to all: existing selections keep their positions and newly active names append.
        $session->setActiveTools($session->loadout()->names());
        $this->assertSame(['read', 'tool_b', 'bash', 'tool_a'], $session->activeTools());
        $prompt = $loadout->systemPrompt();
        $session->setActiveTools(['tool_a', 'bash', 'tool_b', 'read']);
        $this->assertSame($prompt, $loadout->systemPrompt());
        $this->assertSame(['read', 'tool_b', 'bash', 'tool_a'], $session->activeTools());
        $this->assertSame($session->activeTools(), array_map(static fn ($tool) => $tool->definition()->name, $agent->tools()));
    }

    public function testDuplicateCustomRegistrationsUseTheSameWinningDefinitionForPromptAndExecution(): void
    {
        $agent = new Agent(new AgentOptions());
        $runner = new ExtensionRunner();
        $set = new CustomToolSet([
            new RegisteredTool('first.php', 'first.php', new ToolDefinition('fixture', 'Fixture', 'First definition', ['type' => 'object'],
                static fn () => new AgentToolResult([new TextContent('first')]), promptSnippet: 'First snippet', promptGuidelines: ['First guideline'])),
            new RegisteredTool('second.php', 'second.php', new ToolDefinition('fixture', 'Fixture', 'Second definition', ['type' => 'object'],
                static fn () => new AgentToolResult([new TextContent('second')]), promptSnippet: 'Second snippet', promptGuidelines: ['Second guideline'])),
        ]);
        $loadout = new ToolLoadout($agent, $this->home, [], $set, $runner);
        $loadout->apply();
        $session = new AgentSession($agent, $this->home, extensionRunner: $runner, loadout: $loadout);
        $this->assertSame(['fixture'], $session->activeTools());
        $this->assertCount(1, $agent->tools());
        $this->assertSame('First definition', $session->allTools()[0]['description']);
        $this->assertCount(1, $session->allTools());
        $this->assertStringContainsString('First snippet', $loadout->systemPrompt());
        $this->assertStringNotContainsString('Second snippet', $loadout->systemPrompt());
        $this->assertStringNotContainsString('Second guideline', $loadout->systemPrompt());
        $this->assertSame('first', $session->executeTool('fixture', [])->content[0]->text);
        $session->dispose();
    }

    public function testGetAllToolsReturnsCurrentDeclaredAnnotationsWithoutActivatingTools(): void
    {
        $agent = new Agent(new AgentOptions());
        $api = new ExtensionApi($this->home, 'fixture.php');
        $loaded = new LoadedExtension('fixture.php', 'fixture.php', 'fixture', $api);
        $runner = new ExtensionRunner([$loaded]);
        $api->registerTool(new ToolDefinition('read', 'Fixture read', 'Replacement read', ['type' => 'object'],
            static fn () => new AgentToolResult([]),
            promptGuidelines: ['Fixture guideline'], defaultActive: false,
            annotations: ['readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => false]));
        $set = new CustomToolSet([new RegisteredTool('fixture.php', 'fixture.php', $api->tools()[0])]);
        $set->adopt($loaded);
        $loadout = new ToolLoadout($agent, $this->home, ['read', 'bash'], $set, $runner);
        $loadout->apply();
        $session = new AgentSession($agent, $this->home, null, null, $runner, loadout: $loadout);
        $runner->wire($session, null);
        $rows = $api->getAllTools();
        $this->assertCount(2, $rows, 'a replacement tool must not also describe the built-in');
        $byName = array_column($rows, null, 'name');
        $this->assertSame('Replacement read', $byName['read']['description']);
        $this->assertSame(['readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => false], $byName['read']['annotations']);
        $this->assertSame(['Fixture guideline'], $byName['read']['promptGuidelines']);
        $this->assertFalse($byName['read']['active']);
        $this->assertArrayNotHasKey('annotations', $byName['bash']);
        $this->assertSame(ToolSet::promptGuidelines('bash'), $byName['bash']['promptGuidelines']);
        $this->assertSame(['bash'], $api->getActiveTools());
        // Returned arrays are snapshots, not a way to modify the registered declaration.
        $byName['read']['annotations']['readOnlyHint'] = true;
        $this->assertFalse(array_column($api->getAllTools(), null, 'name')['read']['annotations']['readOnlyHint']);
        $api->registerTool(new ToolDefinition('read', 'Fixture read', 'Replaced again', ['type' => 'object'],
            static fn () => new AgentToolResult([]), exposure: 'hidden'));
        $row = array_column($api->getAllTools(), null, 'name')['read'];
        $this->assertSame('hidden', $row['exposure']);
        $this->assertFalse($row['active']);
        $this->assertArrayNotHasKey('annotations', $row);
        $session->dispose();
    }

    public function testPrepareLoadoutReceivesTheUpstreamMetadataQueries(): void
    {
        $agent = new Agent(new AgentOptions());
        $runner = new ExtensionRunner();
        $seen = null;
        $namespace = ['name' => 'fixture', 'description' => 'Fixture tools'];
        $customTools = new CustomToolSet([
            new RegisteredTool('a.php', 'a.php', new ToolDefinition('fixture', 'Fixture', 'Fixture tool', ['type' => 'object'],
                static fn () => new AgentToolResult([]), promptGuidelines: ['  Fixture rule ', '', 'Fixture rule'],
                exposure: 'hidden', namespace: $namespace)),
            new RegisteredTool('b.php', 'b.php', new ToolDefinition('inspect', 'Inspect', 'Inspect metadata', ['type' => 'object'],
                static fn () => new AgentToolResult([]), prepareLoadout: static function (\Pig\CodingAgent\Tools\LoadoutView $view) use (&$seen): array {
                    $seen = $view;
                    return [];
                })),
        ]);
        $loadout = new ToolLoadout($agent, $this->home, ['read'], $customTools, $runner);
        $loadout->apply();
        $this->assertInstanceOf(\Pig\CodingAgent\Tools\LoadoutView::class, $seen);
        $this->assertSame('hidden', $seen->getExposure('fixture'));
        $this->assertSame($namespace, $seen->getNamespace('fixture'));
        $this->assertSame(['Fixture rule'], $seen->getPromptGuidelines('fixture'));
        $this->assertSame(ToolSet::promptGuidelines('read'), $seen->getPromptGuidelines('read'));
        $this->assertSame([], $seen->getPromptGuidelines('unknown'));
        $this->assertSame(['read', 'inspect'], array_map(static fn ($tool) => $tool->definition()->name, $seen->declared));
        $this->assertSame(['read', 'inspect'], array_map(static fn ($tool) => $tool->definition()->name, $seen->callable));
    }

    public function testToolExecutionRendererIsAbsentWithoutAnInteractiveHost(): void
    {
        $this->assertNull((new ExtensionContext('.'))->toolExecutionRenderer());
        $session = $this->createSession([]);
        $runner = new ExtensionRunner();
        $session->setExtensionRunner($runner);
        $runner->wire($session, new \Pig\CodingAgent\Extensions\NoUi());
        $this->assertNull($runner->context()->toolExecutionRenderer());
    }

    public function testExecuteToolRunsToolThroughHookedGateAndValidatesSchema(): void
    {
        $api = new ExtensionApi('.', 'test.php');
        $calls = [];
        $inputs = [];
        $preparations = 0;
        $api->on('tool_call', static function (\Pig\CodingAgent\Extensions\Events\ToolCallEvent $e) use (&$calls, &$inputs) {
            $calls[] = $e->toolName;
            $inputs[] = $e->input;
            if ($e->input['forbidden'] ?? false) {
                return new \Pig\CodingAgent\Extensions\Results\ToolCallEventResult(block: true, reason: 'blocked by test');
            }
            return null;
        });

        $runner = new ExtensionRunner([new LoadedExtension('test.php', 'test.php', 'test', $api)]);
        $agent = new Agent(new AgentOptions(streamFn: static fn () => new AssistantMessageEventStream(), apiKey: 'k'));
        $agent->setModel(new Model('test', 'Test', Api::AnthropicMessages, 'anthropic', 'http://127.0.0.1:1', 200_000, 64_000));

        $customTools = new CustomToolSet([
            new RegisteredTool('calc.php', 'calc.php', new ToolDefinition(
                'my_calc',
                'Calculator',
                'add',
                ['type' => 'object', 'properties' => ['n' => ['type' => 'integer'], 'forbidden' => ['type' => 'boolean']], 'required' => ['n']],
                static function (string $id, array $params, ?\Pig\Async\AbortSignal $signal = null, ?\Closure $onUpdate = null): AgentToolResult {
                    $onUpdate?->__invoke(new AgentToolResult([new TextContent('working')]));
                    return new AgentToolResult([new TextContent((string) ($params['n'] + 1))]);
                },
                prepareArguments: static function (array $args) use (&$preparations): array {
                    $preparations++;
                    foreach (['value' => 'n', 'deny' => 'forbidden'] as $alias => $field) {
                        if (array_key_exists($alias, $args)) {
                            $args[$field] = $args[$alias];
                            unset($args[$alias]);
                        }
                    }
                    return $args;
                },
            )),
        ]);

        $loadout = new ToolLoadout($agent, sys_get_temp_dir(), [], $customTools, $runner);
        $loadout->apply();

        $session = new AgentSession($agent, sys_get_temp_dir(), null, null, $runner, loadout: $loadout);

        // Success execution
        $res = $session->executeTool('my_calc', ['value' => 41]);
        $this->assertSame('42', $res->content[0]->text);
        $this->assertSame(['my_calc'], $calls);
        $this->assertSame([['n' => 41]], $inputs, 'the guard sees normalized arguments');
        $this->assertSame(1, $preparations);

        // Schema validation failure
        $this->assertThrows(\Pig\Agent\InvalidToolArguments::class, static function () use ($session): void {
            $session->executeTool('my_calc', ['value' => 'not an int']);
        });

        // Hook blocked execution
        $this->assertThrows(\Pig\Agent\AgentError::class, static function () use ($session): void {
            $session->executeTool('my_calc', ['value' => 10, 'deny' => true]);
        });

        // Non-existent tool
        $this->assertThrows(\Pig\Agent\AgentError::class, static function () use ($session): void {
            $session->executeTool('does_not_exist', []);
        });

        // An ordinary event receives no writable session or nested execution entry point.
        $this->assertArrayNotHasKey('session', get_object_vars($runner->context()));
        $this->assertFalse(method_exists($runner->context(), 'executeTool'));

        // The wrapper supplies the tool-only context for this call, with outcome-based errors.
        $probe = new \Pig\CodingAgent\Extensions\WrappedCustomTool(new ToolDefinition(
            'probe', 'Probe', 'Tests nested calls.', ['type' => 'object'],
            function (string $id, array $params, ?\Pig\Async\AbortSignal $signal, ?\Closure $update, \Pig\CodingAgent\Extensions\ExtensionToolContext $ctx): AgentToolResult {
                $this->assertSame(['my_calc'], array_map(static fn ($tool) => $tool->definition()->name, $ctx->tools));
                $this->assertArrayNotHasKey('session', get_object_vars($ctx));
                $updates = [];
                $outcome = $ctx->executeTool('my_calc', ['value' => 41], [
                    'onUpdate' => static function (AgentToolResult $partial) use (&$updates): void {
                        $updates[] = $partial->content[0]->text;
                    },
                ]);
                $this->assertSame(['working'], $updates);
                $this->assertSame('parent/1', $outcome->toolCall->id);
                $this->assertFalse($outcome->isError);
                $this->assertSame('42', $outcome->result->content[0]->text);
                foreach ([['my_calc', ['value' => 'bad']], ['my_calc', ['value' => 10, 'deny' => true]], ['missing', []]] as [$name, $arguments]) {
                    $this->assertTrue($ctx->executeTool($name, $arguments)->isError);
                }

                return new AgentToolResult([]);
            },
        ), $runner->toolContext(...));
        $probe->execute('parent', []);
        $record = $session->takeNestedCalls('parent');
        $this->assertNotNull($record);
        $this->assertNotNull($record['calls']);
    }

    public function testReturnedNestedFailureKeepsStructuredResultAndPreAbortedCallsNeverReachTheGuard(): void
    {
        $api = new ExtensionApi('.', 'fixture.php');
        $guards = 0;
        $late = null;
        $api->on('tool_call', static function () use (&$guards): void { $guards++; });
        $api->on('tool_result', static function () use (&$late): void {
            $late?->__invoke(new AgentToolResult([new TextContent('too late')]));
        });
        $runner = new ExtensionRunner([new LoadedExtension('fixture.php', 'fixture.php', 'fixture', $api)]);
        $agent = new Agent(new AgentOptions());
        $usage = new Usage(input: 3);
        $definition = new ToolDefinition('fixture_fail', 'Fixture', 'A fixture failure', ['type' => 'object'],
            static function (string $id, array $params, $signal, $update) use (&$late, $usage): AgentToolResult {
                $late = $update;
                $update(new AgentToolResult([new TextContent('working')]));
                return new AgentToolResult([new TextContent('failed fixture')], ['detail' => 1], $usage, ['machine' => true], isError: true);
            });
        $loadout = new ToolLoadout($agent, $this->home, [], new CustomToolSet([new RegisteredTool('fixture.php', 'fixture.php', $definition)]), $runner);
        $loadout->apply();
        $session = new AgentSession($agent, $this->home, extensionRunner: $runner, loadout: $loadout);
        $runner->wire($session, null);
        $ctx = $runner->toolContext('parent');
        $abort = new \Pig\Async\AbortController();
        $abort->abort();
        $refused = $ctx->executeTool('fixture_fail', [], ['signal' => $abort->signal]);
        $this->assertTrue($refused->isError);
        $this->assertTrue($refused->result->isError);
        $this->assertNull($refused->durationMs);
        $this->assertSame(0, $guards);
        $updates = [];
        $outcome = $ctx->executeTool('fixture_fail', [], ['onUpdate' => static function (AgentToolResult $partial) use (&$updates): void {
            $updates[] = $partial->content[0]->text;
        }]);
        $late?->__invoke(new AgentToolResult([new TextContent('after result')]));
        $this->assertSame(['working'], $updates);
        $this->assertSame(1, $guards);
        $this->assertTrue($outcome->isError);
        $this->assertTrue($outcome->result->isError);
        $this->assertSame(['detail' => 1], $outcome->result->details);
        $this->assertSame(['machine' => true], $outcome->result->structuredContent);
        $this->assertSame($usage, $outcome->result->usage);
        $record = $session->takeNestedCalls('parent');
        $this->assertSame(['error', 'error'], array_map(static fn ($call) => $call->status, $record['calls']->calls));
        $this->assertSame($usage, $record['usage']);
        $session->dispose();
    }

    public function testOnlyUserCommandsReceiveTheCommandContextAndBasePromptOptions(): void
    {
        $api = new ExtensionApi($this->home, 'command.php');
        $seen = [];
        $api->registerCommand('inspect', ['handler' => static function (string $args, ExtensionContext $ctx) use (&$seen): void {
            $seen[] = [$args, $ctx];
        }]);
        $runner = new ExtensionRunner([new LoadedExtension('command.php', 'command.php', 'command', $api)], $this->home);
        $agent = new Agent(new AgentOptions());
        $file = new \Pig\CodingAgent\Prompt\ContextFile($this->home . '/AGENTS.md', 'Fixture rules.');
        $loadout = new ToolLoadout($agent, $this->home, ['read'], new CustomToolSet(), $runner, contextFiles: [$file]);
        $loadout->apply();
        $session = new AgentSession($agent, $this->home, extensionRunner: $runner, loadout: $loadout);
        $runner->wire($session, null);

        Async::run(static function () use ($session): void {
            $session->prompt('/inspect user');
            $session->prompt('/inspect background', source: 'extension');
        });
        $this->assertSame('user', $seen[0][0]);
        $this->assertInstanceOf(ExtensionCommandContext::class, $seen[0][1]);
        $options = $seen[0][1]->getSystemPromptOptions();
        $this->assertSame($this->home, $options['cwd']);
        $this->assertSame(['read'], $options['selectedTools']);
        $this->assertSame([$file], $options['contextFiles']);
        $options['contextFiles'] = [];
        $this->assertSame([$file], $seen[0][1]->getSystemPromptOptions()['contextFiles']);
        $this->assertSame('background', $seen[1][0]);
        $this->assertNotInstanceOf(ExtensionCommandContext::class, $seen[1][1]);
        $this->assertFalse(method_exists($runner->context(), 'waitForIdle'));
        $this->assertFalse(method_exists($runner->toolContext('call'), 'getSystemPromptOptions'));
        $this->assertThrows(\LogicException::class, static fn () => $seen[0][1]->newSession(), 'not available in this mode');
        $runner->invalidate();
        $this->assertThrows(\LogicException::class, static fn () => $seen[0][1]->getSystemPromptOptions(), 'stale');
        $this->assertThrows(\LogicException::class, static fn () => $seen[0][1]->waitForIdle(), 'stale');
        $session->dispose();
    }

    public function testAUserCommandCanWaitForTheCurrentRunToSettle(): void
    {
        $api = new ExtensionApi($this->home, 'wait.php');
        $entered = new \Pig\Async\Deferred();
        $release = new \Pig\Async\Deferred();
        $finished = false;
        $api->registerCommand('wait', ['handler' => static function (string $args, ExtensionCommandContext $ctx) use ($entered, &$finished): void {
            $entered->complete(null);
            $ctx->waitForIdle();
            $finished = true;
        }]);
        $runner = new ExtensionRunner([new LoadedExtension('wait.php', 'wait.php', 'wait', $api)], $this->home);
        $agent = new Agent(new AgentOptions(streamFn: static function () use ($release): AssistantMessageEventStream {
            $stream = new AssistantMessageEventStream();
            Async::spawn(static function () use ($stream, $release): void {
                $release->future->await();
                $message = new AssistantMessage([new TextContent('done')], Api::AnthropicMessages, 'anthropic', 'test', new Usage(), StopReason::Stop);
                $stream->push(new StartEvent($message));
                $stream->push(new DoneEvent(StopReason::Stop, $message));
                $stream->end();
            });
            return $stream;
        }, apiKey: 'k'));
        $agent->setModel(new Model('test', 'Test', Api::AnthropicMessages, 'anthropic', 'http://127.0.0.1:1', 200_000, 64_000));
        $session = new AgentSession($agent, $this->home, extensionRunner: $runner);
        $runner->wire($session, null);
        Async::run(function () use ($session, $release, $entered, &$finished): void {
            $turn = Async::spawn(static fn () => $session->prompt('work'));
            while (!$session->isStreaming()) {
                Async::delay(0.001);
            }
            $command = Async::spawn(static fn () => $session->prompt('/wait', source: 'rpc'));
            $entered->future->await();
            $this->assertFalse($finished);
            $release->complete(null);
            $turn->await();
            $command->await();
            $this->assertTrue($finished);
        });
        $session->dispose();
    }

    public function testReloadedToolLoadoutUsesTheNewPermissionHooks(): void
    {
        $old = new ExtensionRunner([], $this->home);
        $agent = new Agent(new AgentOptions());
        $tools = new CustomToolSet();
        $loadout = new ToolLoadout($agent, $this->home, ['read'], $tools, $old, [], []);
        $loadout->apply();
        $session = new AgentSession($agent, $this->home, extensionRunner: $old, loadout: $loadout);
        $api = new ExtensionApi($this->home, 'guard.php');
        $api->on('tool_call', static fn () => new \Pig\CodingAgent\Extensions\Results\ToolCallEventResult(block: true, reason: 'new guard'));
        $new = new ExtensionRunner([new LoadedExtension('guard.php', 'guard.php', 'guard', $api)], $this->home);
        $session->setExtensionRunner($new);
        $new->wire($session, null);
        $loadout->reloaded($tools, [], [], $new);
        $this->assertThrows(\Pig\Agent\AgentError::class, static fn () => $session->executeTool('read', ['path' => 'fixture.txt']), 'new guard');
        $session->dispose();
    }

    public function testReloadPlanKeepsItsAllowlistDisabledNamesAndProjectTrust(): void
    {
        $project = $this->home . '/project';
        mkdir($this->home . '/extensions');
        mkdir($project . '/.pig/extensions', 0700, true);
        foreach (['allowed', 'outside-allowlist', 'disabled'] as $name) {
            file_put_contents($this->home . "/extensions/{$name}.php", '<?php return static function ($pig): void {};');
        }
        file_put_contents($project . '/.pig/extensions/project-only.php', '<?php return static function ($pig): void {};');
        $settings = \Pig\CodingAgent\Settings::inMemory();
        $plan = new \Pig\CodingAgent\Extensions\ReloadPlan($project, $settings, null, false, disabled: ['disabled'], only: ['allowed', 'disabled', 'project-only'], withContextFiles: false, withSkills: false, withPromptTemplates: false, resolvePackages: false);
        $session = new AgentSession(new Agent(new AgentOptions()), $project, settings: $settings, projectTrusted: false);
        (new ExtensionApi($project, 'old.php'))->registerLocale('fixture-old', 'Old locale', ['key' => 'old']);
        $reloaded = $plan->prepare($session, null);
        $this->assertSame(['allowed'], array_map(static fn (LoadedExtension $ext): string => $ext->name, $reloaded['extensions']));
        $this->assertSame([], $reloaded['extensionProblems']);
        $this->assertSame([], $reloaded['contextFiles']);
        $this->assertSame([], $reloaded['skills']);
        $this->assertArrayNotHasKey('fixture-old', ExtensionApi::registeredLocales());
        $session->dispose();
    }

    // ---- Shutdown & Mode & ProjectTrust ---------------------------------------------

    public function testShutdownRequestTriggersImmediatelyWhenIdle(): void
    {
        $session = $this->createSession([]);
        $called = false;
        $session->onShutdownRequest(static function () use (&$called): void {
            $called = true;
        });

        $session->requestShutdown();
        $this->assertTrue($called);
    }

    public function testHookContextReflectsModeAndProjectTrustAndSystemPrompt(): void
    {
        $agent = new Agent(new AgentOptions(streamFn: static fn () => new AssistantMessageEventStream(), apiKey: 'k'));
        $agent->setModel(new Model('test', 'Test', Api::AnthropicMessages, 'anthropic', 'http://127.0.0.1:1', 200_000, 64_000));
        // The prompt is the transcript's system message now (upstream's read-only
        // `state.systemPrompt`), so it is set by one.
        $agent->replaceMessages([new \Pig\Ai\SystemMessage('You are a test pig.')]);

        $session = new AgentSession($agent, '/workspace', null, null, projectTrusted: false);
        $session->setMode('tui');

        $ctx = new ExtensionContext('/workspace', session: $session);

        $this->assertSame('tui', $ctx->mode());
        $this->assertFalse($ctx->isProjectTrusted());
        $this->assertSame('You are a test pig.', $ctx->getSystemPrompt());
    }

    // ---- Group B: Registries -------------------------------------------------------

    public function testRegisterShortcutOnExtensionApiAggregatesAndExecutesOnMatchingKey(): void
    {
        $api = new ExtensionApi('/work', 'probe.php');
        $executed = false;

        $api->registerShortcut('ctrl+x', [
            'handler' => static function () use (&$executed): void {
                $executed = true;
            },
            'description' => 'Custom action',
        ]);

        $this->assertArrayHasKey('ctrl+x', $api->shortcuts());
        $this->assertSame('Custom action', $api->shortcuts()['ctrl+x']['description']);

        $runner = new ExtensionRunner([new LoadedExtension('probe.php', 'probe.php', 'probe', $api)]);
        $shortcuts = $runner->shortcuts();
        $this->assertArrayHasKey('ctrl+x', $shortcuts);

        // CustomEditor matching
        $editor = new \Pig\CodingAgent\Interactive\CustomEditor(new \Pig\Tui\Components\Editor());
        $editor->registerShortcut('ctrl+x', static fn () => ($api->shortcuts()['ctrl+x']['handler'])());

        // Ctrl+X is ASCII 24 (\x18)
        $editor->handleInput("\x18");
        $this->assertTrue($executed);
    }

    public function testRegisterMarkdownTransformerTransformsUserAndAssistantText(): void
    {
        $api = new ExtensionApi('/work', 'probe.php');
        $api->registerMarkdownTransformer(static function (string $text, array $ctx): string {
            return "[{$ctx['messageType']}] " . strtoupper($text);
        });

        $runner = new ExtensionRunner([new LoadedExtension('probe.php', 'probe.php', 'probe', $api)]);
        $transformers = $runner->markdownTransformers();
        $this->assertCount(1, $transformers);

        $userComp = new \Pig\CodingAgent\Interactive\UserMessageComponent('hello user', $transformers);
        $userRender = implode("\n", $userComp->render(80));
        $this->assertStringContainsString('[user] HELLO USER', $userRender);

        $asstMsg = new AssistantMessage([new TextContent('hello assistant')], Api::AnthropicMessages, 'anthropic', 'test', new Usage(), StopReason::Stop);
        $asstComp = new \Pig\CodingAgent\Interactive\AssistantMessageComponent($asstMsg, false, $transformers);
        $asstRender = implode("\n", $asstComp->render(80));
        $this->assertStringContainsString('[assistant] HELLO ASSISTANT', $asstRender);
    }

    public function testMarkdownContextUsesActualWidthAndRecomputesWhenStreamingEnds(): void
    {
        $contexts = [];
        $api = new ExtensionApi('/work', 'probe.php');
        $api->registerMarkdownTransformer(static function (string $text, array $context) use (&$contexts): string {
            $contexts[] = [$text, $context];
            return $text . ($context['isStreaming'] ? ' (streaming)' : ' (final)');
        }, ['messageTypes' => ['user', 'assistant', 'assistant-thinking', 'custom', 'summary']]);
        $transformers = $api->markdownTransformers();
        $user = new \Pig\CodingAgent\Interactive\UserMessageComponent('user text', $transformers, 3, 'persisted-user', '2025-06-01T00:00:00.000Z');
        $user->render(40);
        $this->assertSame(['messageType' => 'user', 'isStreaming' => false, 'availableWidth' => 34, 'messageId' => 'persisted-user', 'timestamp' => '2025-06-01T00:00:00.000Z'], $contexts[0][1]);
        $user->render(40);
        $this->assertCount(1, $contexts);
        $user->setOutputPad(2);
        $user->render(30);
        $this->assertSame(26, end($contexts)[1]['availableWidth']);
        $message = new AssistantMessage([new TextContent('same text')], Api::AnthropicMessages, 'anthropic', 'test', new Usage(), StopReason::Stop);
        $assistant = new \Pig\CodingAgent\Interactive\AssistantMessageComponent($message, transformers: $transformers, outputPad: 2, isStreaming: true);
        $this->assertStringContainsString('same text (streaming)', implode("\n", $assistant->render(40)));
        $this->assertTrue(end($contexts)[1]['isStreaming']);
        $this->assertArrayNotHasKey('messageId', end($contexts)[1]);
        $this->assertArrayNotHasKey('timestamp', end($contexts)[1]);
        $assistant->update($message, false);
        $this->assertStringContainsString('same text (final)', implode("\n", $assistant->render(40)));
        $this->assertFalse(end($contexts)[1]['isStreaming']);
        $this->assertSame(36, end($contexts)[1]['availableWidth']);
        $summary = new \Pig\CodingAgent\Interactive\BranchSummaryComponent(new \Pig\CodingAgent\Session\BranchSummaryEntry('summary body'), true, 4, transformers: $transformers);
        $summary->render(40);
        $this->assertSame('summary body', end($contexts)[0]);
        $this->assertSame(32, end($contexts)[1]['availableWidth'], 'box padding is already removed');
    }

    public function testAMarkdownTransformerRunsOnTheSurfacesItAskedFor(): void
    {
        // Upstream #11756: by default user, assistant and thinking; `messageTypes` opts into
        // custom messages, skill blocks, summaries and the changelog, or out of the defaults.
        $plain = new ExtensionApi('/work', 'plain.php');
        $plain->registerMarkdownTransformer(static fn (string $text, array $ctx): string => "[{$ctx['messageType']}] {$text}");
        $surfaces = new ExtensionApi('/work', 'surfaces.php');
        // One per extension, as upstream's: registering again replaces the first.
        $surfaces->registerMarkdownTransformer(static fn (string $text): string => "replaced {$text}", ['messageTypes' => ['custom']]);
        $surfaces->registerMarkdownTransformer(
            static fn (string $text, array $ctx): string => "<{$ctx['messageType']}> {$text}",
            ['messageTypes' => ['custom', 'summary', 'changelog']],
        );
        // One that throws costs its own change and nothing else.
        $broken = new ExtensionApi('/work', 'broken.php');
        $broken->registerMarkdownTransformer(static function (): string {
            throw new \RuntimeException('broken');
        }, ['messageTypes' => ['custom']]);
        $transformers = (new ExtensionRunner([
            new LoadedExtension('plain.php', 'plain.php', 'plain', $plain),
            new LoadedExtension('surfaces.php', 'surfaces.php', 'surfaces', $surfaces),
            new LoadedExtension('broken.php', 'broken.php', 'broken', $broken),
        ]))->markdownTransformers();
        $this->assertCount(3, $transformers);
        $render = static fn (\Pig\Tui\Component $component): string => \Pig\Tui\Ansi::strip(implode("\n", $component->render(100)));

        $this->assertStringContainsString('[user] hi', $render(new \Pig\CodingAgent\Interactive\UserMessageComponent('hi', $transformers)));
        $thinking = new AssistantMessage([new \Pig\Ai\ThinkingContent('pondering'), new TextContent('said')], Api::AnthropicMessages, 'anthropic', 'test', new Usage(), StopReason::Stop);
        $assistant = $render(new \Pig\CodingAgent\Interactive\AssistantMessageComponent($thinking, false, $transformers));
        $this->assertStringContainsString('[assistant-thinking] pondering', $assistant);
        $this->assertStringContainsString('[assistant] said', $assistant);

        $custom = new \Pig\CodingAgent\Interactive\CustomMessageComponent(new \Pig\CodingAgent\Session\CustomMessage('note', [new TextContent('from a hook')]), transformers: $transformers);
        $this->assertStringContainsString('<custom> from a hook', $render($custom));
        $this->assertStringNotContainsString('[custom]', $render($custom));
        $this->assertStringNotContainsString('replaced', $render($custom));

        $skill = new \Pig\CodingAgent\Interactive\SkillInvocationMessageComponent(new \Pig\CodingAgent\Prompt\SkillBlock('review', '/s/SKILL.md', 'Read the diff.'), true, transformers: $transformers);
        $this->assertStringContainsString('<custom> Read the diff.', $render($skill));

        $summary = new \Pig\CodingAgent\Interactive\BranchSummaryComponent(new \Pig\CodingAgent\Session\BranchSummaryEntry('what happened'), true, transformers: $transformers);
        $this->assertStringContainsString('<summary> what happened', $render($summary));
        $this->assertStringContainsString('Branch Summary', $render($summary), 'pig\'s header is not handed over');
    }

    public function testARendersOptionsNameTheKeysAsThePersonBoundThem(): void
    {
        // Upstream #11630: `keyText()` and `keyHint()` on every render context.
        $home = sys_get_temp_dir() . '/pig-keys-' . bin2hex(random_bytes(4));
        mkdir($home);
        file_put_contents($home . '/keybindings.json', json_encode(['app.tools.expand' => 'ctrl+e']));
        \Pig\Tui\Keybindings::setKeybindings(\Pig\CodingAgent\Keybindings::load($home)->tuiKeybindings());

        try {
            $options = new \Pig\CodingAgent\Extensions\MessageRenderOptions();
            $this->assertSame('ctrl+e', $options->keyText('app.tools.expand'));
            $this->assertSame('ctrl+e to expand', \Pig\Tui\Ansi::strip($options->keyHint('app.tools.expand', 'to expand')));
        } finally {
            \Pig\Tui\Keybindings::reset();
            unlink($home . '/keybindings.json');
            rmdir($home);
        }
    }

    public function testRegisterToolRendererResolvesInOnionOrder(): void
    {
        $api1 = new ExtensionApi('/work', 'ext1.php');
        $api2 = new ExtensionApi('/work', 'ext2.php');

        $api1->registerToolRenderer(static function (string $name, \Closure $next): ?array {
            if ($name === 'special_tool') {
                return ['renderCall' => static fn () => new \Pig\Tui\Components\Text('ext1 heading', 0, 0)];
            }
            return $next();
        });

        $api2->registerToolRenderer(static function (string $name, \Closure $next): ?array {
            if ($name === 'fallback_tool') {
                return ['renderCall' => static fn () => new \Pig\Tui\Components\Text('ext2 heading', 0, 0)];
            }
            return $next();
        });

        $runner = new ExtensionRunner([
            new LoadedExtension('ext1.php', 'ext1.php', 'ext1', $api1),
            new LoadedExtension('ext2.php', 'ext2.php', 'ext2', $api2),
        ]);

        $res1 = $runner->resolveToolRenderers('special_tool');
        $this->assertNotNull($res1);
        $this->assertArrayHasKey('renderCall', $res1);

        $res2 = $runner->resolveToolRenderers('fallback_tool');
        $this->assertNotNull($res2);
        $this->assertArrayHasKey('renderCall', $res2);

        $resNone = $runner->resolveToolRenderers('unhandled_tool');
        $this->assertNull($resNone);
    }

    public function testRegisterEntryRendererAggregatesOnExtensionRunner(): void
    {
        $api = new ExtensionApi('.', 'test.php');
        $api->registerEntryRenderer('my-entry', static fn () => new \Pig\Tui\Components\Text('custom entry', 0, 0));

        $runner = new ExtensionRunner([new LoadedExtension('test.php', 'test.php', 'test', $api)]);
        $renderers = $runner->entryRenderers();

        $this->assertArrayHasKey('my-entry', $renderers);
    }

    // ---- Group C: UI Context Methods ------------------------------------------------

    public function testTerminalUiPasteTitleAndWorkingControls(): void
    {
        $term = new \Pig\Tui\Test\FakeTerminal();
        $tui = new \Pig\Tui\TuiMainScreen($term);
        $chat = new \Pig\Tui\Container();
        $overlay = new \Pig\Tui\Container();
        $editor = new \Pig\CodingAgent\Interactive\CustomEditor(new \Pig\Tui\Components\Editor());
        $footer = new \Pig\CodingAgent\Interactive\FooterComponent($this->createSession([]), '/work');

        $workingMsg = null;
        $workingVis = null;
        $expanded = false;

        $ui = new \Pig\CodingAgent\Interactive\TerminalUi(
            $tui, $chat, $overlay, static fn () => $editor, $footer,
            onWorkingMessage: function (?string $m) use (&$workingMsg): void { $workingMsg = $m; },
            onWorkingVisible: function (bool $v) use (&$workingVis): void { $workingVis = $v; },
            getToolsExpanded: function () use (&$expanded): bool { return $expanded; },
            setToolsExpanded: function (bool $v) use (&$expanded): void { $expanded = $v; },
            setTheme: fn (string|\Pig\CodingAgent\Theme\Theme $t): array => $t === 'dark'
                ? ['success' => true]
                : ['success' => false, 'error' => "Theme not found: {$t}"],
        );

        // pasteToEditor
        $ui->pasteToEditor('pasted text');
        $this->assertSame('pasted text', $ui->getEditorText());

        // setTitle
        $ui->setTitle('My Agent');
        $this->assertStringContainsString("\033]0;My Agent\007", $term->output());

        // setWorkingMessage & setWorkingVisible
        $ui->setWorkingMessage('Crunching numbers...');
        $this->assertSame('Crunching numbers...', $workingMsg);
        $ui->setWorkingVisible(true);
        $this->assertTrue($workingVis);

        // toolsExpanded
        $this->assertFalse($ui->getToolsExpanded());
        $ui->setToolsExpanded(true);
        $this->assertTrue($expanded);
        $this->assertTrue($ui->getToolsExpanded());

        // themes
        $this->assertContains('dark', array_map(
            static fn (\Pig\CodingAgent\Theme\ThemeInfo $info): string => $info->name,
            $ui->getAllThemes(),
        ));
        $this->assertNotNull($ui->getTheme('dark'));
        $this->assertSame(['success' => true], $ui->setTheme('dark'));
        $this->assertFalse($ui->setTheme('invalid_theme_name')['success']);
    }

    public function testTerminalUiWidgetsAndHeaderFooter(): void
    {
        $term = new \Pig\Tui\Test\FakeTerminal();
        $tui = new \Pig\Tui\TuiMainScreen($term);
        $chat = new \Pig\Tui\Container();
        $overlay = new \Pig\Tui\Container();
        $widgetsAbove = new \Pig\Tui\Container();
        $widgetsBelow = new \Pig\Tui\Container();
        $customHeader = new \Pig\Tui\Container();
        $customFooter = new \Pig\Tui\Container();
        $editor = new \Pig\CodingAgent\Interactive\CustomEditor(new \Pig\Tui\Components\Editor());
        $footer = new \Pig\CodingAgent\Interactive\FooterComponent($this->createSession([]), '/work');

        $ui = new \Pig\CodingAgent\Interactive\TerminalUi(
            $tui, $chat, $overlay, static fn () => $editor, $footer,
            widgetsAbove: $widgetsAbove,
            widgetsBelow: $widgetsBelow,
            customHeader: $customHeader,
            customFooter: $customFooter,
        );

        // Widget above
        $ui->setWidget('status_widget', ['Status: Active']);
        $this->assertCount(1, $widgetsAbove->children());

        // Widget below
        $ui->setWidget('footer_widget', ['Bottom Info'], ['placement' => 'below']);
        $this->assertCount(1, $widgetsBelow->children());

        // A transcript widget is the chat's last entry, so new entries scroll above it.
        $ui->setWidget('stream_widget', ['Streaming answer'], ['placement' => 'transcript']);
        $this->assertStringContainsString('Streaming answer', implode("\n", $chat->children()[array_key_last($chat->children())]->render(80)));
        $chat->addChild(new \Pig\Tui\Components\Text('later entry', 0, 0));
        $ui->setWidget('stream_widget', ['Streaming answer, part two'], ['placement' => 'transcript']);
        $last = $chat->children()[array_key_last($chat->children())]->render(80);
        $this->assertStringContainsString('part two', implode("\n", $last), 'the live entry is the transcript tail');
        $ui->setWidget('stream_widget', null);
        $this->assertStringContainsString('later entry', implode("\n", $chat->children()[array_key_last($chat->children())]->render(80)));

        // Remove widget
        $ui->setWidget('status_widget', null);
        $this->assertCount(0, $widgetsAbove->children());

        // Header and Footer factories
        $ui->setHeader(static fn () => new \Pig\Tui\Components\Text('Custom Header', 0, 0));
        $this->assertCount(1, $customHeader->children());

        $ui->setFooter(static fn () => new \Pig\Tui\Components\Text('Custom Footer', 0, 0));
        $this->assertCount(1, $customFooter->children());

        // Clear them
        $ui->setHeader(null);
        $this->assertCount(0, $customHeader->children());
        $ui->setFooter(null);
        $this->assertCount(0, $customFooter->children());
    }

    public function testTerminalUiOnTerminalInputCanInterceptRawInput(): void
    {
        $term = new \Pig\Tui\Test\FakeTerminal();
        $tui = new \Pig\Tui\TuiMainScreen($term);
        $editor = new \Pig\CodingAgent\Interactive\CustomEditor(new \Pig\Tui\Components\Editor());
        $chat = new \Pig\Tui\Container();
        $overlay = new \Pig\Tui\Container();
        $footer = new \Pig\CodingAgent\Interactive\FooterComponent($this->createSession([]), '/work');

        $tui->setFocus($editor);
        $tui->start();

        $intercepted = [];
        $ui = new \Pig\CodingAgent\Interactive\TerminalUi(
            $tui, $chat, $overlay, static fn () => $editor, $footer,
        );

        $off = $ui->onTerminalInput(static function (string $data) use (&$intercepted) {
            $intercepted[] = $data;
            if ($data === 'X') {
                return true; // consume
            }
            return null;
        });

        // Type 'a'
        $term->type('a');
        $this->assertSame('a', $editor->text());
        $this->assertSame(['a'], $intercepted);

        // Type 'X' — consumed, so editor does NOT see it
        $term->type('X');
        $this->assertSame('a', $editor->text());
        $this->assertSame(['a', 'X'], $intercepted);

        // Unsubscribe
        $off();
        $term->type('X');
        $this->assertSame('aX', $editor->text());

        $tui->stop();
    }

    // ---- helpers --------------------------------------------------------------------

    /** @param list<string> $answers */
    private function createSession(array $answers, ?ExtensionRunner $extensionRunner = null, ?SessionManager $store = null): AgentSession
    {
        $index = 0;
        $agent = new Agent(new AgentOptions(
            streamFn: function () use ($answers, &$index): AssistantMessageEventStream {
                $stream = new AssistantMessageEventStream();
                $ans = $answers[$index++] ?? '';
                Async::spawn(static function () use ($stream, $ans): void {
                    $msg = new AssistantMessage([new TextContent($ans)], Api::AnthropicMessages, 'anthropic', 'test', new Usage(), StopReason::Stop);
                    $stream->push(new StartEvent($msg));
                    $stream->push(new DoneEvent(StopReason::Stop, $msg));
                    $stream->end();
                });
                return $stream;
            },
            apiKey: 'k',
        ));
        $agent->setModel(new Model('test', 'Test', Api::AnthropicMessages, 'anthropic', 'http://127.0.0.1:1', 200_000, 64_000));

        return new AgentSession($agent, sys_get_temp_dir(), $store, null, $extensionRunner);
    }
}
