<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Extensions;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Api;
use Pig\Ai\Context;
use Pig\Ai\Extension\Provider;
use Pig\Ai\Extension\ProviderRegistry;
use Pig\Ai\Http\HttpClient;
use Pig\Ai\Http\Request;
use Pig\Ai\Model;
use Pig\Ai\Models;
use Pig\Ai\Pricing;
use Pig\Ai\UserMessage;
use Pig\Ai\TranscriptContext;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\Events\AfterProviderResponseEvent;
use Pig\CodingAgent\Extensions\Events\BeforeProviderHeadersEvent;
use Pig\CodingAgent\Extensions\Events\BeforeProviderRequestEvent;
use Pig\CodingAgent\Extensions\Events\ProviderStreamEvent;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\LoadedExtension;
use Pig\CodingAgent\Extensions\Results\BeforeProviderRequestResult;
use Pig\CodingAgent\McpServerRegistry;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Settings;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Agent\ThinkingLevel;
use Pig\Test\AssertsThrows;
use Pig\Test\CannedServer;

/**
 * What `ExtensionApi` grew to close the gap with upstream's `ExtensionAPI`: the provider
 * registration, the two provider-traffic hooks, flags, and the session seen from an extension.
 */
final class ExtensionApiTest extends TestCase
{
    use AssertsThrows;

    private CannedServer $server;

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
        ProviderRegistry::forget();
        ExtensionApi::forgetFlags();
        McpServerRegistry::reset();
        $this->server = new CannedServer();
    }

    #[\Override]
    protected function tearDown(): void
    {
        ProviderRegistry::forget();
        ExtensionApi::forgetFlags();
        ExtensionApi::useSettings(null);
        Models::forgetRegistered();
    }

    // ---- providers ----------------------------------------------------------------------

    // ---- registerMcpServer / unregisterMcpServer / getMcpServers (upstream's loader.ts) ------

    public function testARegisteredMcpServerIsListedAndTakenBackByItsOwnerOnly(): void
    {
        $jira = new ExtensionApi('/work', 'jira.php');
        $other = new ExtensionApi('/work', 'other.php');

        $jira->registerMcpServer('jira', ['url' => 'https://mcp.example.com/jira', 'exposure' => 'codemode']);
        $listed = $other->getMcpServers();
        $this->assertCount(1, $listed);
        $this->assertSame(['jira', 'jira.php', 'https://mcp.example.com/jira'], [$listed[0]->name, $listed[0]->extensionPath, $listed[0]->config['url']]);

        // Another extension's server is left alone; the owner's goes.
        $other->unregisterMcpServer('jira');
        $this->assertCount(1, $jira->getMcpServers());
        $jira->unregisterMcpServer('jira');
        $this->assertSame([], $jira->getMcpServers());

        // Registering the same name again replaces the earlier registration.
        $jira->registerMcpServer('jira', ['command' => 'x']);
        $jira->registerMcpServer('jira', ['command' => 'y']);
        $this->assertSame('y', $jira->getMcpServers()[0]->config['command']);
    }

    public function testAnInvalidAnotherExtensionsOrAClashingNameIsRefusedByName(): void
    {
        $jira = new ExtensionApi('/work', 'jira.php');
        $other = new ExtensionApi('/work', 'other.php');

        $error = $this->assertThrows(\InvalidArgumentException::class, static fn () => $jira->registerMcpServer('my server', ['command' => 'x']));
        $this->assertStringContainsString('Invalid MCP server registered by extension "jira.php": invalid server name', $error->getMessage());

        $jira->registerMcpServer('jira', ['command' => 'x']);
        $error = $this->assertThrows(\InvalidArgumentException::class, static fn () => $other->registerMcpServer('jira', ['command' => 'x']));
        $this->assertSame('MCP server "jira" is already registered by extension "jira.php"', $error->getMessage());

        // `-` and `_` share a tool namespace (`mcp__my_jira`), so the two cannot both be registered.
        $jira->registerMcpServer('my-jira', ['command' => 'x']);
        $error = $this->assertThrows(\InvalidArgumentException::class, static fn () => $jira->registerMcpServer('my_jira', ['command' => 'x']));
        $this->assertSame('MCP server "my_jira" conflicts with registered server "my-jira"', $error->getMessage());
    }

    public function testAChangeAfterTheHooksAreUpReachesMcpServersChangeAndNobodyConnectingIsReported(): void
    {
        $jira = new ExtensionApi('/work', 'jira.php');
        $heard = [];
        $jira->on('mcp_servers_change', static function (mixed $event) use (&$heard): null {
            $heard[] = array_map(static fn ($s) => $s->name, $event->servers);

            return null;
        });
        $runner = new ExtensionRunner([new LoadedExtension('jira.php', 'jira.php', 'jira', $jira)], '/work');
        $runner->initialize(static fn () => null);

        $jira->registerMcpServer('jira', ['command' => 'x']);
        $jira->unregisterMcpServer('jira');
        // Said on the loop, as upstream says it on a microtask: each change with the list as it was then.
        $this->assertSame([], $heard);
        Loop::get()->delay(0.0, static fn () => null);
        Loop::get()->tick();
        $this->assertSame([['jira'], []], $heard);

        // Without a handler the registration is reported once, as a loading complaint.
        $alone = new ExtensionApi('/work', 'alone.php');
        $runner = new ExtensionRunner([new LoadedExtension('alone.php', 'alone.php', 'alone', $alone)], '/work');
        $errors = [];
        $runner->onError(static function ($e) use (&$errors): void {
            $errors[] = $e->toText();
        });
        $runner->initialize(static fn () => null);
        $alone->registerMcpServer('alone', ['command' => 'x']);
        $alone->registerMcpServer('alone', ['command' => 'y']);
        Loop::get()->delay(0.0, static fn () => null);
        Loop::get()->tick();
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('MCP server "alone" is registered, but no loaded extension connects MCP servers', $errors[0]);
    }

    public function testRegisterProviderReachesTheRegistryAndUnregisterTakesItBack(): void
    {
        $api = new ExtensionApi('/work', 'probe.php');
        $api->registerProvider(new Provider('zzp', 'Probe', [new Model('m', 'M', Api::Extension, 'zzp', 'https://probe.invalid', 1, 1)]));

        $this->assertNotNull(Models::find('zzp', 'm'));

        $api->unregisterProvider('zzp');

        $this->assertNull(Models::find('zzp', 'm'));
    }

    // ---- provider traffic ---------------------------------------------------------------

    public function testTheProviderHooksSeeThePayloadTheHeadersTheResponseAndEachStreamEvent(): void
    {
        // Upstream wires its extension provider events through the request's options:
        // `before_provider_request` is `onPayload` (chained, each handler given what the last one
        // returned, the answer replacing the body), `before_provider_headers` is `transformHeaders`
        // (handlers mutate the headers in place), `after_provider_response` is `onResponse` (status
        // and headers before the body is read) and `provider_stream_event` is
        // `onProviderStreamEvent` (each parsed event). pig used to observe every `HttpClient`
        // request process-wide instead, sign-ins included, with a `Request` object for a payload.
        $api = new ExtensionApi('/work', 'probe.php');
        $seen = ['events' => []];
        $api->on('before_provider_request', static fn (BeforeProviderRequestEvent $e): BeforeProviderRequestResult
            => new BeforeProviderRequestResult([...$e->payload, 'max_tokens' => 77]));
        $api->on('before_provider_request', static function (BeforeProviderRequestEvent $e) use (&$seen): BeforeProviderRequestResult {
            $seen['chained'] = $e->payload['max_tokens'] ?? null;

            return new BeforeProviderRequestResult([...$e->payload, 'metadata' => ['user_id' => 'hooked']]);
        });
        $api->on('before_provider_headers', static function (BeforeProviderHeadersEvent $e): void {
            $e->headers['x-trace'] = 'abc';
        });
        $api->on('after_provider_response', static function (AfterProviderResponseEvent $e) use (&$seen): void {
            $seen['status'] = $e->status;
            $seen['header'] = $e->headers['x-answered'] ?? null;
        });
        $api->on('provider_stream_event', static function (ProviderStreamEvent $e) use (&$seen): void {
            $seen['events'][] = [$e->provider, $e->api, $e->model, $e->data['type'] ?? null];
        });

        $events = [
            ['message_start', ['message' => ['id' => 'msg_1', 'model' => 'claude-sonnet-4-6', 'usage' => ['input_tokens' => 1, 'output_tokens' => 0]]]],
            ['content_block_start', ['index' => 0, 'content_block' => ['type' => 'text', 'text' => '']]],
            ['content_block_delta', ['index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'ok']]],
            ['content_block_stop', ['index' => 0]],
            ['message_delta', ['delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]]],
            ['message_stop', []],
        ];
        $pieces = ["HTTP/1.1 200 OK\r\nx-answered: yes\r\nContent-Type: text/event-stream\r\nTransfer-Encoding: chunked\r\n\r\n"];

        foreach ($events as [$type, $data]) {
            $body = "event: {$type}\ndata: " . json_encode(['type' => $type] + $data) . "\n\n";
            $pieces[] = sprintf("%x\r\n%s\r\n", strlen($body), $body);
        }

        $pieces[] = "0\r\n\r\n";
        $url = $this->server->start($pieces);

        $agent = new Agent(new AgentOptions(apiKey: 'test-key'));
        $sonnet = Models::get('claude-sonnet-4-6') ?? throw new \RuntimeException('no sonnet');
        $agent->setModel(new Model($sonnet->id, $sonnet->name, $sonnet->api, $sonnet->provider, rtrim($url, '/'), $sonnet->contextWindow, $sonnet->maxTokens, $sonnet->reasoning, $sonnet->input, $sonnet->pricing, $sonnet->headers, $sonnet->compat, $sonnet->thinkingLevelMap));
        $extensionRunner = new ExtensionRunner([new LoadedExtension('probe.php', 'probe.php', 'probe', $api)], '/work');
        $session = new AgentSession($agent, '/work', null, Settings::inMemory(), $extensionRunner);

        Async::run(static fn () => $session->prompt('hi'));

        $head = $this->server->receivedHead();
        $body = $this->server->receivedJson();
        $this->assertStringContainsString("x-trace: abc\r\n", $head);
        $this->assertSame(77, $body['max_tokens']);
        $this->assertSame(['user_id' => 'hooked'], $body['metadata']);
        $this->assertSame(77, $seen['chained'], 'the second handler saw the first one\'s payload');
        $this->assertSame(200, $seen['status']);
        $this->assertSame('yes', $seen['header']);
        $this->assertSame(
            ['message_start', 'content_block_start', 'content_block_delta', 'content_block_stop', 'message_delta', 'message_stop'],
            array_column($seen['events'], 3),
        );
        $this->assertSame(['anthropic', 'anthropic-messages', 'claude-sonnet-4-6'], array_slice($seen['events'][0], 0, 3));

        $session->dispose();
    }

    public function testAHttpRequestOutsideAProviderCallIsNotSeenByTheProviderHooks(): void
    {
        // Upstream's provider events are per request, through the stream options; a sign-in's
        // token exchange, or any other `HttpClient` call, is not a provider request.
        $api = new ExtensionApi('/work', 'probe.php');
        $seen = false;
        $api->on('before_provider_request', static function () use (&$seen): null {
            $seen = true;

            return null;
        });
        $api->on('after_provider_response', static function () use (&$seen): void {
            $seen = true;
        });
        $session = $this->session(new ExtensionRunner([new LoadedExtension('probe.php', 'probe.php', 'probe', $api)], '/work'));

        $url = $this->server->start(["HTTP/1.1 200 OK\r\ncontent-length: 2\r\nconnection: close\r\n\r\nok"]);

        Async::run(function () use ($url): void {
            (new HttpClient())->send(new Request('GET', $url))->body->all();
        });

        $this->assertFalse($seen);

        $session->dispose();
    }

    // ---- flags --------------------------------------------------------------------------

    public function testAFlagIsDeclaredThenReadOffTheCommandLine(): void
    {
        $api = new ExtensionApi('/work', 'probe.php');
        $api->registerFlag('probe-on', ['type' => 'boolean', 'description' => 'turn the probe on']);
        $api->registerFlag('probe-name', ['type' => 'string', 'description' => 'what to call it', 'default' => 'default-name']);

        // Before the command line has been read: the defaults.
        $this->assertNull($api->getFlag('probe-on'));
        $this->assertSame('default-name', $api->getFlag('probe-name'));
        $this->assertNull($api->getFlag('nobody-declared-this'));

        // `bin/pig` hands over every option it saw; a boolean's presence is true.
        ExtensionApi::applyFlags(['probe-on' => '', 'probe-name' => 'typed', 'unrelated' => 'x']);

        $this->assertTrue($api->getFlag('probe-on'));
        $this->assertSame('typed', $api->getFlag('probe-name'));
        $this->assertArrayHasKey('probe-on', ExtensionApi::declaredFlags());
    }

    public function testAFlagTwoExtensionsDeclareIsTheSecondOnesMistake(): void
    {
        (new ExtensionApi('/work', 'a.php'))->registerFlag('shared', ['type' => 'boolean']);

        $this->assertThrows(
            \InvalidArgumentException::class,
            static fn (): mixed => (new ExtensionApi('/work', 'b.php'))->registerFlag('shared', ['type' => 'boolean']),
            'already declared',
        );
    }

    // ---- the session from an extension's side -------------------------------------------

    public function testTheSettingsAndTheSessionAreReachableOnceWired(): void
    {
        $api = new ExtensionApi('/work', 'probe.php');

        $this->assertNull($api->getSettings());
        $this->assertFalse($api->setModel(Models::get('claude-sonnet-4-6') ?? throw new \RuntimeException('no sonnet')), 'nothing to switch');

        $settings = Settings::inMemory(['theme' => 'light']);
        ExtensionApi::useSettings($settings);
        $this->assertSame('light', $api->getSettings()?->theme());
        $api->getSettings()->setTheme('dark');
        $this->assertSame('light', $settings->theme());

        $runner = new ExtensionRunner([new LoadedExtension('probe.php', 'probe.php', 'probe', $api)], '/work');
        $session = $this->session($runner);
        $runner->wire($session, null);
        $session->settings()->set('fixture.value', 'first');
        $snapshot = $api->getSettings();
        $snapshot->set('fixture.value', 'extension copy');
        $this->assertSame('first', $session->settings()->get('fixture.value'));
        $session->settings()->set('fixture.value', 'second');
        $this->assertSame('extension copy', $snapshot->get('fixture.value'));
        $this->assertSame('second', $api->getSettings()->get('fixture.value'));

        $this->assertSame('claude-sonnet-4-6', $runner->context()->model?->id);
        $this->assertSame(ThinkingLevel::Off, $api->getThinkingLevel());

        $api->setThinkingLevel(ThinkingLevel::High);
        $this->assertSame(ThinkingLevel::High, $session->thinkingLevel());

        $this->assertNull($api->getSessionName());
        $api->setSessionName('Extension title');
        $this->assertSame('Extension title', $api->getSessionName());
        $this->assertSame('Extension title', $session->getSessionName());

        $session->dispose();
    }

    public function testFlagDefaultMustMatchTheDeclaredType(): void
    {
        $api = new ExtensionApi('/work', 'probe.php');
        $this->assertThrows(\InvalidArgumentException::class, fn () => $api->registerFlag('bad', ['type' => 'boolean', 'default' => 'yes']));
        $api->registerFlag('good', ['type' => 'boolean', 'default' => false]);
        $this->assertFalse($api->getFlag('good'));
    }

    public function testSendUserMessageStartsATurnWhenIdle(): void
    {
        $api = new ExtensionApi('/work', 'probe.php');
        $runner = new ExtensionRunner([new LoadedExtension('probe.php', 'probe.php', 'probe', $api)], '/work');
        $session = $this->session($runner);
        $runner->wire($session, null);

        Async::run(static function () use ($api): void {
            $api->sendUserMessage('from the extension');
        });

        $messages = $session->messages();
        $this->assertInstanceOf(UserMessage::class, $messages[0]);
        $this->assertSame('from the extension', $messages[0]->content[0]->text);

        $session->dispose();
    }

    public function testSendUserMessageNormalizesTextAndImagesLikeUpstream(): void
    {
        $api = new ExtensionApi('/work', 'probe.php');
        $seen = [];
        $api->on('input', static function ($event) use (&$seen): \Pig\CodingAgent\Extensions\Results\InputEventResult {
            $seen[] = [$event->source, $event->text, count($event->images)];
            return \Pig\CodingAgent\Extensions\Results\InputEventResult::continue();
        });
        $runner = new ExtensionRunner([new LoadedExtension('probe.php', 'probe.php', 'probe', $api)], '/work');
        $session = $this->session($runner);
        $runner->wire($session, null);
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
        Async::run(static fn () => $api->sendUserMessage([
            new \Pig\Ai\TextContent('first'), new \Pig\Ai\ImageContent($png, 'image/png'), new \Pig\Ai\TextContent('second'),
        ]));
        $message = $session->messages()[0];
        $this->assertInstanceOf(UserMessage::class, $message);
        $this->assertSame("first\nsecond", $message->content[0]->text);
        $this->assertInstanceOf(\Pig\Ai\ImageContent::class, $message->content[1]);
        $this->assertSame([['extension', "first\nsecond", 1]], $seen);
        $session->dispose();
    }

    // ---- helpers ------------------------------------------------------------------------

    private function session(ExtensionRunner $extensionRunner): AgentSession
    {
        $agent = new Agent(new AgentOptions(
            streamFn: static function (Model $model, TranscriptContext $context): \Pig\Ai\Utils\AssistantMessageEventStream {
                $stream = new \Pig\Ai\Utils\AssistantMessageEventStream();
                $builder = new \Pig\Ai\Providers\AssistantMessageBuilder($model);
                Async::spawn(static function () use ($stream, $builder): void {
                    $i = $builder->startText(0);
                    $builder->append($i, 'text', 'ok');
                    $m = $builder->snapshot();
                    $stream->push(new \Pig\Ai\DoneEvent($m->stopReason, $m));
                    $stream->end();
                });

                return $stream;
            },
        ));
        $agent->setModel(Models::get('claude-sonnet-4-6') ?? throw new \RuntimeException('no sonnet'));

        $session = new AgentSession($agent, '/work', null, Settings::inMemory(), $extensionRunner);
        $extensionRunner->setSession($session);

        return $session;
    }
}
