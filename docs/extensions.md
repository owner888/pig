# Extensions

Extensions add executable capabilities to the pig coding agent using 100% pure PHP. Use an extension when a workflow requires custom Agent tools, slash commands, lifecycle hooks, custom message renderers, or interactive terminal confirmation dialogs (Terminal UI).

Extensions execute directly inside the pig process with the same permissions. They can inspect prompts, tools, files, credentials, and session histories, so load extensions only from trusted sources.

### 8. Transform Markdown Before It Is Drawn (`registerMarkdownTransformer`)

A transformer rewrites Markdown just before the terminal draws it; the session and the model still see the original. It receives the source Markdown and a context array (`messageType`, `isStreaming`, `availableWidth`, optional `messageId` and `timestamp`) and returns Markdown. `availableWidth` is the actual content width after all component padding. When rendering a persisted entry, `messageId` and the exact ISO entry `timestamp` identify its source; they are absent for live messages without replay metadata. Use `messageType`, not the removed `role` alias. By default it runs on the transcript's user, assistant and thinking text; `messageTypes` lists the surfaces instead: `user`, `assistant`, `assistant-thinking`, `custom` (custom messages without a renderer, expanded skill blocks), `summary` (expanded branch and compaction summaries) and `changelog` (What's New, `/changelog`, Extension Updates).

```php
// Show :warning: shortcodes in changelogs as a symbol.
$pig->registerMarkdownTransformer(
    fn (string $markdown, array $context): string => str_replace(':warning:', '⚠', $markdown),
    ['messageTypes' => ['changelog']],
);
```

An extension has one transformer; registering again replaces it. One that throws is skipped and the next runs on what came before. It runs when the source, width, streaming state or renderer is invalidated; unchanged frames reuse the rendered result. Keep it cheap. Headers of expanded skill blocks and summaries are not passed to the transformer.

### 9. Report a Plan's Usage (`registerUsage`)

An extension for a subscription with limits (a 5-hour window, a weekly cap, a balance) reports what is left, and pig draws it, the same way for every extension. It shows in three places: `/usage` in the terminal, a dim line in the footer when `status: true` is set (refreshed every `refreshSeconds`, 300 by default and at least 60), and the **Usage** panel in `pig web` (the header's `⋯` menu, or `/usage` typed in the page). Each bar shows what is left and is coloured by it: green from half, yellow from a fifth, red below that.

```php
use Pig\CodingAgent\Usage\UsageGroup;
use Pig\CodingAgent\Usage\UsageMeter;
use Pig\CodingAgent\Usage\UsageReport;

$pig->registerUsage(
    'my-plan',
    ['en' => 'My Plan', 'zh-CN' => '我的套餐'],
    function (): UsageReport {
        $quota = fetchQuota(); // your HTTP call; throw on failure, and pig shows the error
        return new UsageReport([
            new UsageGroup([
                new UsageMeter('Rolling 5h', 1 - $quota['used5h'], new DateTimeImmutable($quota['reset5h']), short: '5h'),
                new UsageMeter('Weekly', 1 - $quota['usedWeek'], null, short: 'wk'),
            ]),
        ], plan: 'Pro');
    },
    status: true,
);
```

- `UsageMeter`: a label, the fraction **left** (0 to 1; pass `1 - used` if the provider reports what is used), when it resets (`null` if unknown), a `short` name for the footer, an optional `detail` shown after the reset, and `daysLeft` — how long what is left lasts at the pace so far, which pig words in the page's language. With `short` set to `5h`, `wk` or `mo` pig names the window itself (`5-hour limit`, `Weekly limit`, `Monthly limit`, translated), so the same window looks the same from every extension.
- `UsageGroup`: meters that are used up together, under an optional name (`Gemini Models`) with a `note` line. A plan with one pool passes one group with no name.
- `UsageReport::note('Not connected. Run /login …')` reports a note and nothing else.

The fetch runs in a fiber and may make network calls. A callback that needs provider auth can accept a `ModelRegistry` parameter, supplied by the current runtime even in the Web shell without a session. Commands use `$ctx->modelRegistry`; neither needs the mutable authentication store. Registering the same id again replaces the source. Only turn on `status` when a refresh every few minutes is acceptable to the provider.

## Run an extension command (`exec`)

Use upstream's command, arguments and options rather than a combined argv array:

```php
$result = $pig->exec('git', ['status', '--short'], ['timeout' => 5000]);
if ($result->code === 0) {
    $ctx->ui->notify($result->stdout);
}
```

`ExecResult` exposes `stdout`, `stderr`, `code`, `killed` and `truncated`. Arguments are passed directly, not through a shell. Optional `cwd` defaults to the extension runtime's working directory; `timeout` is in milliseconds (pig defaults to 30000, explicit zero disables the timer), and `maxBuffer` is the combined output cap in bytes (pig defaults to 128 MiB). `signal` is an optional AbortSignal, combined with the current turn's automatic cancellation so Escape still stops the command. A nonzero exit does not itself mean `killed`; launch errors are failures, not cancellations. This extension API's millisecond timeout is distinct from the host `BashOperations::exec()` timeout in seconds.

## Send a custom message (`sendMessage`)

Use the upstream message/options shape, not positional type, display and delivery arguments:

```php
$pig->sendMessage([
    'customType' => 'review-result',
    'content' => 'Independent review finished.',
    'display' => true,
    'details' => ['passed' => true],
], ['triggerTurn' => false]);
```

`content` is text or a list of text/image blocks (absent/null means an empty display-only message); `customType` and boolean `display` are required. `details` never reaches the model. The optional second array contains `triggerTurn` and `deliverAs` (`steer`, `followUp`, `nextTurn`). Idle messages append without starting a turn unless `triggerTurn` is true; streaming messages steer by default, or use the requested delivery mode. `ReplacedSessionContext::sendMessage()` uses the same shape.

## Send a user message (`sendUserMessage`)

Upstream's `sendUserMessage($content, $options = [])` accepts text or a list of `TextContent` and `ImageContent`. It joins text parts with newlines and uses the same image preparation and input hooks as a submitted prompt. The input source stays `extension`, not a user-entered command.

```php
$pig->sendUserMessage([new \Pig\Ai\TextContent('Review this image'), $image], [
    'deliverAs' => 'followUp',
]);
```

When streaming, explicitly choose `deliverAs: 'steer'` or `'followUp'`; an unspecified delivery mode is refused. Idle messages start a turn. `expandPromptTemplates` defaults to `false`: slash commands and skill/prompt template text are literal unless `['expandPromptTemplates' => true]` is passed. If enabled, an extension-origin slash command still gets ordinary event context, not user-command privileges. A message sent during `agent_settled` starts after that hook returns. `ReplacedSessionContext::sendUserMessage()` takes the same content and options.

## Record usage from an extension (`appendUsage`)

Upstream's `appendUsage()` records model usage that the session's own messages do not carry, for example a subagent's independent call. Pass a `UsageRecord` containing `kind`, `provider`, `model`, a `Pig\Ai\Usage` and optional `note`:

```php
$pig->appendUsage(new \Pig\CodingAgent\Extensions\UsageRecord(
    kind: 'subagent', provider: $model->provider, model: $model->id,
    usage: $response->usage, note: 'Independent review',
));
```

It counts in session totals, footer and `/session` accounting, and is never sent to the model. A stored session appends a normal `usage` entry and emits the existing RPC `entry_appended` event; a session without storage counts it only in memory until replaced or closed. Call it from an initialized runtime, not the extension factory. Do not append usage already carried by a native assistant/tool result, or it will be counted twice. This is separate from `registerUsage()`, which reports subscription limits.

---

## Report a stateful provider's context window (`registerProvider`)

If a provider manages its own conversation and its per-turn `Usage` can cover several requests, pass `contextWindowUsage: $read` to `new Provider(...)`. This optional callback takes the host session ID and returns the latest measured `['used' => int, 'size' => int]` in tokens, or `null` when unknown. Read cached state only; do not start I/O on this path. The footer and automatic compaction use this reading instead of cumulative billing. A missing reading disables the usage-based threshold, not explicit overflow recovery. Without a callback, the existing single-request usage behavior still applies.

## Core-managed provider accounts (`registerProvider`)

An OAuth provider can opt in with `new Provider(..., managedAccounts: true)` when calling the existing `registerProvider()` method (default `false`). Its login and refresh flow must supply and preserve a stable `accountId`. Explicit login then retains the previous account. Registration returns a `ProviderAccountAccess` capability only for that provider (`null` otherwise); it becomes invalid when the provider is replaced or unregistered. `ExtensionApi::auth()` and `Auth::useSecondStore()` are removed.

- `list()` returns account metadata (`id`, `label`, `active`, `expires`, `projectId`), not credentials.
- Selecting and removing accounts are host operations in the shared `/accounts` UI or CLI, not extension capability methods. Removing the active account leaves no active account.
- `importLegacy($decode, $legacyIdentity = null)` is an explicit, one-time import of the provider's old `<provider>-accounts.json` beside the credential file. The strict decoder returns a list of `OauthCredentials`; an optional provider identity callback accepts the old recorded email. The core retains the current credential, newer records and original backup. Unidentified or ambiguous records stop the import.
- `persistent()` reports whether the runtime has persistent credential storage. `identityForAccess($access)` matches an already-known token for account-scoped reporting; neither returns a storage path or raw credential.

Use `ModelRegistry::getProviderAuth()` for ordinary requests and usage, and `getSettings()` for configuration. `getSettings()` returns a detached effective `Settings` snapshot with the existing typed getters (or null when no settings are available). Mutating the snapshot changes only the copy and never the host's settings files or later snapshots. Extensions that persist their own preferences must use their own storage. Core owns storage and refresh; extensions must not keep a second live account store. See [Credential commands](/docs/latest/cli#credential-commands) for manual management. No automatic account switching is enabled.

## Add an external Agent to `/model` (`registerExternalAgent`)

An external Agent such as an ACP client is not a model Provider. Register an `ExternalAgentChoice` to add its action to the terminal `/model` picker and its command completion without inventing a `Model`. The selection callback receives the session context and an optional explicit model ID; `/model <agent-id>` selects the Agent and `/model <agent-id>/<model-id>` passes the latter. Once its local state is active, `/model` is delegated to that Agent and the existing footer model line displays its returned label and optional context text. The state callback must be cheap and must not perform I/O; null means inactive. The extension owns input routing and session policy. Native pig model registrations and global defaults are unchanged.

While the Agent owns the conversation, `/model` keeps listing that catalogue in one picker — native models are not offered, since the Agent runs the turn. A host with no escape key stops the turn with its Stop control: `abort` calls the choice's `cancel`, not the pig session's abort, and reads `busy` from the state callback to show the control only while that turn runs.

An Agent that publishes a catalogue adds its models as ordinary picker rows: pass a `models` closure returning `ExternalAgentModel`s, and `/model` lists one row per model (`/model <agent-id>/<model-id>`) instead of a single row that opens a second dialog. The same closure is served over RPC — `get_available_models.agents`, with the Agent's id as each entry's `provider` — so a Web host draws both kinds in one list, and `set_model {provider, modelId}` reaches the Agent. It must be cheap and never await the network or a subprocess: warm it before the picker opens. An empty answer keeps the single row. When the Agent's state also returns `model`, a host can mark the row it is on.

To separate thinking from model IDs, `ExternalAgentModel` accepts optional `thinkingLevels` (default empty) and `ExternalAgentChoice` accepts optional `setThinking($ctx, $level)` (default null). Return the base model ID, `thinkingLevel` and `thinkingLevels` from the active Agent's state. Catalogue levels are display hints only; the actual state levels authorize selection. Web's thinking dropdown, `/thinking` and the thinking-cycle command dispatch to `setThinking` while the Agent owns input; unsupported levels and busy Agents are refused. Native model preferences are never changed by these Agent operations.

```php
$pig->registerExternalAgent(new \Pig\CodingAgent\Extensions\ExternalAgentChoice(
    'example-agent', 'Example Agent', 'Official external Agent',
    fn ($ctx, $model) => chooseAgentModel($ctx, $model),
    fn ($ctx) => activeAgentLabel($ctx), // null or ['label' => 'Agent model', 'model' => 'model-id', 'thinkingLevel' => 'low', 'thinkingLevels' => ['low', 'high']]
    fn () => [new \Pig\CodingAgent\Extensions\ExternalAgentModel('model-id', 'Model label', thinkingLevels: ['low', 'high'])],
    fn ($ctx) => cancelAgentTurn($ctx), // the host's Stop while the Agent owns the turn
    setThinking: fn ($ctx, $level) => chooseAgentThinking($ctx, $level),
));
```

## Reuse native tool cards (`createToolExecutionComponent`)

An extension displaying a tool that actually ran in the current pig session can ask pig for the same `ToolExecutionComponent` used by the native transcript. It resolves the real registered tool definition and renderer chain, including custom `renderCall`/`renderResult`, using the current session settings. Creating the component never executes the tool. `createToolExecutionComponent($name, $arguments, $outputPad = 1, $toolCallId = null)` accepts the recorded call ID for historical render contexts; without it the component owns a local ID.

```php
$card = $pig->createToolExecutionComponent($toolName, $actualArguments, $options->outputPad);
$card->updateResult($actualResult, failed: $failed, partial: $partial, durationMs: $durationMs);
$card->setExpanded($options->expanded);
```

Pass the original `AgentToolResult` (content blocks, images and renderer details), not a separately formatted approximation. `AgentSession::executeTool()` can also receive an optional `onUpdate` callback for the actual partial results. Extensions must not replay tool execution merely to display a card.

## Display external tool execution (`$ctx->toolExecutionRenderer()`)

From an extension handler or command, obtain a `ToolExecutionRenderer` for an external operation. The terminal and RPC/Web use their existing native card renderer; the method returns null in non-interactive modes. Keep the returned renderer for the whole operation so its call IDs and nested parent IDs remain in the same scope.

```php
use Pig\Agent\ToolExecutionStartEvent;
use Pig\Agent\ToolExecutionUpdateEvent;
use Pig\Agent\ToolExecutionEndEvent;

$renderer = $ctx->toolExecutionRenderer(persist: true); // false (default): live only
$renderer?->start(new ToolExecutionStartEvent($callId, $toolName, $arguments));
// Forward real progress and completion from the operation that owns the tool call.
$renderer?->update(new ToolExecutionUpdateEvent($callId, $toolName, $arguments, $partialResult));
$renderer?->finish(new ToolExecutionEndEvent($callId, $toolName, $result, $isError, $durationMs));
```

This is **presentation only**: it neither runs a tool nor emits tool authorization hooks or starts a model turn. Finish each started call, also on failure or cancellation. The renderer scopes IDs away from native pig calls and ignores events after its session has been replaced or its extension has been unloaded. Do not forward execution events that pig already renders. By default cards are live only. With `persist: true`, completed root calls are kept as empty-content display-only custom messages; terminal and Web reuse native cards on replay without drawing another live copy. Include nested summaries in the actual parent result details. `createToolExecutionComponent()` remains available for custom terminal layouts. No setting is required.

A live view an extension updates while an external turn runs can be drawn in the transcript rather than in a fixed panel: `$ctx->ui->setWidget('key', $factory, ['placement' => 'transcript'])`. It stays the transcript's last entry, so the conversation scrolls above it, and `setWidget('key', null)` removes it — the same place another model's streaming answer appears. `'above'` (the default) and `'below'` remain the fixed slots around the prompt.

Workspace is a per-conversation collection of extension text sections shared by Web and TUI. Publish or replace a section with `$ctx->ui->setWidget('tasks', ['1. Inspect source', '2. Run tests'], ['placement' => 'workspace', 'title' => 'Tasks'])`; omit `title` to use the key, and clear it using `setWidget('tasks', null)`. Workspace accepts text lines with ANSI styles, not HTML or terminal component factories. Web displays the sections in a right pane or drawer and replays the active tab's latest widgets on bind. Fullscreen TUI displays a scrollable right column at widths of 110 columns or more, or a bounded scrolling area above the input dock at smaller widths; regular TUI displays them above the prompt. The host clears previous sections before session-start handlers run on a switch or reload. Extensions that persist task data should use their normal session state and republish the widget when the session starts.

An empty-content custom message may explicitly request native Web message display through `details['displayMessage'] = ['role' => 'assistant', 'content' => [...]]` (or role `user`), with text, thinking or image blocks. `replayOnly: true` skips that projection during live delivery, for example when the browser has already echoed the user's prompt. The projection is never model content; terminal custom-message renderers remain unchanged.

## Clean up a deleted session's external resources (`registerSessionDeletionHandler`)

Register a handler for the extension's custom entry type when a saved pig session owns an external conversation or resource. After the normal session deletion is confirmed, pig passes the **target session ID**, that type's custom entries, and the canonical path to the local JSONL file to the handler before removing it. A thrown error keeps the local session for retry. The handler must only act on resources whose ownership matches that exact session, be idempotent, and must not ask for a second confirmation. Compare the path as well as the ID if importing or copying the file must not copy its deletion authority. External cleanup can be permanent even when the local file goes to the system trash.

```php
$pig->registerSessionDeletionHandler('external-conversation', function (string $sessionId, array $entries, string $sessionFile): void {
    // Check the recorded owner, file path and exact external ID before asking the official service.
    // Throw on failure. Do not execute commands supplied by a session file.
});
```

The initial `pig -r` picker discovers installed user extensions in an isolated helper only on deletion, for files in the managed session directories; target-project extensions are not trusted or loaded for cleanup. Local JSONL sessions are supported, including local Web deletion with the extension loaded. Linked external cleanup for a server-owned SQL session is refused rather than using the daemon's credentials. Extensions must be installed and enabled to supply their handlers.

## Create and Load an Extension

An extension file returns a PHP closure receiving a `Pig\CodingAgent\Extensions\ExtensionApi` instance:

Create `~/.pig/agent/extensions/hello.php`:

```php
<?php

use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;

return function (ExtensionApi $pig): void {
    $pig->registerCommand('hello', [
        'description' => 'Display a friendly greeting',
        'handler' => function (string $args, ExtensionContext $ctx): void {
            $name = trim($args) !== '' ? trim($args) : 'world';
            $ctx->ui->notify("Hello, {$name}!");
        },
    ]);
};
```

The registration options match upstream. `registerCommand()` accepts optional `description` and `getArgumentCompletions` (a local callable receiving the argument prefix and returning a list of `Pig\Tui\Autocomplete\AutocompleteItem` or null). The PHP terminal invokes it synchronously; do not wait for network or subprocesses. `registerShortcut($key, ['handler' => $callback, 'description' => ...])` registers a key, and `registerFlag($name, ['type' => 'boolean'|'string', 'description' => ..., 'default' => ...])` declares a CLI flag whose optional default must match its type. All three require their options array rather than positional convenience arguments. `$pig->getCommands()` in a session returns the same `SlashCommandInfo` rows as RPC `get_commands` (`name`, optional `description`, `source`, `sourceInfo`), including extension commands, prompt templates and skill commands; it does not list terminal-only commands.

Launch pig and run `/hello`. During local development, you can also load an extension on the fly:

```bash
pig --extension ./hello.php
```

---

## Extension Locations and Conventions

pig automatically discovers and loads extensions from:

1. **User Global Extensions**: `~/.pig/agent/extensions/`
   - Single-file: `~/.pig/agent/extensions/my-ext.php`
   - Multi-file directory: `~/.pig/agent/extensions/my-ext/index.php`
2. **Project Local Extensions**: `<cwd>/.pig/extensions/` or `<cwd>/extensions/`, loaded only once the project is [trusted](/docs/latest/security#understand-project-trust)
3. **Settings and packages**: paths in the `extensions` setting and extensions of installed [packages](/docs/latest/packages)
4. **CLI Temporary Flag**: `pig --extension /path/to/ext.php`
5. **Built-in extensions**: `builtin:mcp`, `builtin:llama.cpp`, `builtin:codemode`, `builtin:tool-search`, and `builtin:schedule`, loaded from pig itself (see [Settings](/docs/latest/settings#resources))

A copy of a built-in extension's folder (for example `~/.pig/agent/extensions/pig-mcp`) is not loaded and is reported as stale; the built-in loads instead.

> **Note on PHP Reload Safety**:
> Always use scoped closures and `ExtensionContext` state storage. **Never declare top-level global named classes or named functions inside extension files**, ensuring `/reload` hot-reloads cleanly without PHP fatal redeclaration crashes.

---

## Core Capabilities

Read the current model from `$ctx->model`, the working directory from `$ctx->cwd`, and use `$ctx->modelRegistry->streamSimple()` for independent model calls. `$ctx->modelRegistry->getProvider($id)` returns the effective readonly `Provider` (or null for an unknown id): current chat `models`, `images`, `classifiers`, provider name, protocol and sign-in capabilities. It includes native and extension providers and uses the current catalogue after refresh or overrides. Native protocols remain on their model rows; use the registry for request auth and refresh, not the login adapter on the Provider. The model registry resolves provider auth through `getProviderAuth()` when an extension needs it. Standard `getProviderAuthStatus()` returns source/configuration metadata without credentials; `isUsingOAuth($model)` reports the selected stored OAuth source, and `getError()` reports model configuration and last explicit refresh diagnostics. `getApiKeyAndHeaders($model)` returns the upstream resolved request-auth shape (`ok`, optional key/headers/baseUrl/env, or `error`); `getApiKeyForProvider()` is the upstream key-only compatibility method. `stream($model, $context, $options)` accepts provider-specific stream options, and `complete()` returns its final assistant message. `streamSimple()` is the provider-neutral path, including virtual routing; credentials supplied for a virtual provider are never forwarded to a different routed provider. Image/classifier requests use the same request-auth preparation. These interfaces do not expose the mutable authentication store. Read and write the session name through `$pig->getSessionName()` and `$pig->setSessionName()`. `$ctx->sessionManager` is the read-only session facade (null in a session without storage); use `getBranch()` for the current branch, `getEntries()` for all entries, and `getEntry()` for a particular entry. Each entry holds its content in `$entry->message`. Write extension state through `$pig->appendEntry()`, not the session manager. For a binding that must survive before a native assistant reply, pass `persist: true` (requires a stored session), and `expectedSessionId: $ctx->sessionManager->getSessionId()` to reject a write after the conversation has changed. Check `$pig->isIncognito()` before persisting extension data and save session artifacts in `$pig->artifactsDirectory()` (the usual artifacts directory, or a temporary private-session directory). These pig-specific methods are on the extension API only. Keep extension state in the factory's captured variables or objects, as in pi. For Web UI, register a panel with `registerWebPanel()`; arbitrary extension HTTP routes are no longer supported.

### 1. Register Tools with the Model (`registerTool`)

```php
use Pig\CodingAgent\Extensions\ToolDefinition;
use Pig\Agent\AgentToolResult;
use Pig\Ai\TextContent;

$pig->registerTool(new ToolDefinition(
    name: 'fetch_stock_price',
    label: 'Get Stock Price',
    description: 'Fetch real-time stock quote for a given ticker symbol',
    parameters: [
        'type' => 'object',
        'properties' => [
            'symbol' => ['type' => 'string', 'description' => 'Ticker symbol, e.g. AAPL']
        ],
        'required' => ['symbol']
    ],
    execute: function ($id, $params, $signal, $onUpdate, $ctx) {
        $symbol = $params['symbol'];
        return new AgentToolResult([
            new TextContent("Current price for {$symbol} is $230.50")
        ]);
    }
));
```

Tool callbacks use upstream's `execute(toolCallId, params, signal, onUpdate, ctx)` order. An optional `prepareArguments` closure may normalize the arguments before ordinary schema validation and tool-call guards; invalid prepared values are still refused. Tool `execute` receives an `ExtensionToolContext`, which adds `$ctx->tools` (the callable tools) and `$ctx->executeTool($name, $arguments, $options = [])` to the ordinary event context. The latter returns an `AgentToolCallOutcome` with `toolCall`, `result`, `isError` and `durationMs`; tool failures are outcomes, not exceptions. Nested calls go through the usual validation and hooks. The optional third array contains `signal` (defaults to the calling tool's signal) and `onUpdate` for partial results, as upstream. Ordinary event handlers do not have nested execution, and neither context exposes the mutable `AgentSession`.

`$ctx->compact($options = [])` starts manual compaction in the background. Its optional fields are `customInstructions`, `onComplete` (receiving the actual `Pig\CodingAgent\Session\CompactionResult`, not the persisted entry) and `onError` (receiving a Throwable, including cancellation). pig refuses overlapping or busy compaction rather than interrupting an ongoing turn. It uses the same compaction engine and events as the terminal command.

A user-entered extension slash command receives an `ExtensionCommandContext`. It provides `waitForIdle()` and `getSystemPromptOptions()` (a snapshot of the base prompt construction options, not the current run's overrides). In terminal and RPC/Web modes it also provides `newSession()`, `fork()` and `navigateTree()`; their result is `['cancelled' => bool]`. `newSession()` accepts `parentSession`, a `setup` closure for the newly created persistent session, and a `withSession` closure; `fork()` accepts `position` (`before` or `at`) and `withSession`. After a successful replacement, `withSession` receives a fresh `ReplacedSessionContext`, including `sendMessage()` and `sendUserMessage()`. The old context becomes stale. `navigateTree()` accepts `summarize`, `customInstructions`, `replaceInstructions` and `label`. Background extension messages keep the ordinary event context. Session operations unavailable in a mode report an error. `switchSession($sessionPath, ['withSession' => $callback])` uses the existing terminal and RPC/Web session switching, including a fresh runtime for another directory. `reload()` is available in terminal and RPC/Web modes and invalidates the old command context. Reload uses the runtime's startup resource scope: extension discovery, explicit extension paths, disabled extensions and packages, sandbox allowlist, project trust, and the context-file, skill and prompt-template switches are preserved. It refreshes resources without installing packages.

Tools share their extension's session lifecycle. Register `session_start`, `session_shutdown` and `session_tree` handlers with `$pig->on()` as needed; keep state in variables or objects shared with `execute`. The separate `ToolDefinition.onSession` callback is no longer supported. Each `$pig->on($event, $handler)` returns an idempotent unsubscribe closure; call it to remove just that registration from subsequent event dispatches.

To withdraw a registered tool, register the same name again with `exposure: 'hidden'`, as pi does. The tool remains registered but cannot be activated or called, even by a `toolExposure` override. Register it again with its original exposure when it returns.

Pass `defaultActive: false` to register a tool inactive, as `codemode` is: it stays off until `--tools`, `defaultTools` or `setActiveTools()` names it. Returning `new AgentToolResult(..., terminate: true)` from `execute` ends the agent loop after the tool batch completes (when every call in the batch returned `terminate: true`), without making another model call.

A tool may return `new AgentToolResult($content, $details, isError: true)` instead of throwing. The failed outcome keeps the original content blocks, details, usage and structured content. A `tool_result` hook receives `isError`, `structuredContent` and `usage` and may replace a returned result's content/details/structured content/usage; replacing content alone drops stale structured content. pig deliberately does not allow a result hook to turn an actual failure into success. Exceptions remain supported, and pre-aborted nested calls do not reach guards.

While it runs, a tool reports through `$onUpdate(new AgentToolResult([new TextContent('Fetched 2/4 URLs...')], ['progress' => 0.5]))`: a `progress` from 0 to 1 in `details` is drawn as a bar with the text's first line, `[█████░░░░░] Fetched 2/4 URLs...` in the terminal and a bar under the tool's card in `pig web`. A tool with its own `renderResult` gets the bar by returning `null` while `$options->isPartial` is true. Retained progress callbacks invoked after execution settles are ignored, including during result hooks.

### Tool metadata

A `ToolDefinition` may declare `annotations: ['readOnlyHint' => true, 'openWorldHint' => false]`. The four optional boolean hints are `readOnlyHint`, `destructiveHint`, `idempotentHint` and `openWorldHint`, with upstream's MCP meanings. `getAllTools()` returns the declared hints, if any, and `promptGuidelines`, even for inactive tools. MCP adapters copy only valid boolean hints. They are unverified metadata: they do not authorize a call, change exposure, or make it safe to replay after interruption.

`getAllTools()` and registered commands carry upstream-shaped `sourceInfo`: `path`, `source`, `scope`, `origin`, and optional `baseDir` and `changelogPath`. These come from the actual extension loader or the built-in/SDK synthetic source; package and temporary extension metadata survive reload and late registration. `RegisteredCommand.extensionPath` is replaced by `sourceInfo['path']`. A namespace may specify `name`, `aliases` (a list of non-empty strings), `description` and `instructions`. Aliases name the same namespace, not additional tool declarations.

`Skill` and `PromptTemplate` now use `sourceInfo` instead of their old `source` label. Direct construction takes the metadata array; the display label is derived from it. Package, project, user, CLI and `resources_discover` paths retain their source through directory expansion and reload (`extension:<name>` for contributed resources). `Skill.baseDir` remains the skill file's directory, while `sourceInfo.baseDir` is the resource source's base directory. `Theme.sourceInfo` is available on loaded themes (optional for in-memory themes); `getAllThemes()` still lists names and file paths. Theme selection respects the resolved resource order and disabled patterns, also for package themes selected at CLI startup.

`prepareLoadout` receives the registered/declared/callable lists and upstream's `getExposure($name)`, `getNamespace($name)` and `getPromptGuidelines($name)` queries. The last returns normalized guidelines for that particular registered tool. `getActiveTools()` returns the applied logical active set, as upstream does before request projection: tools whose declarations are suppressed by `prepareLoadout.hiddenDeclarations` remain selected. They are not offered as direct model calls in pig, and their callable exposure is unchanged. `exposure: 'hidden'` is different and cannot be activated. `setActiveTools()` keeps the order of still-selected names and appends newly selected ones; reordering an unchanged set has no effect. Tools in a model batch still execute sequentially in pig; upstream's parallel `executionMode` override is not yet supported.

### Custom rendering

Tool declarations and `registerToolRenderer()` resolvers support `renderShell: 'default'` (the normal colored card) or `'self'` (the renderer supplies its own framing, with no host background or padding). The callback signatures follow upstream:

- `renderCall($args, $theme, ToolRenderContext $context)`
- `renderResult($result, ToolRenderResultOptions $options, $theme, ToolRenderContext $context)`

Both return a TUI component, or `null` to keep the normal fallback. `ToolRenderResultOptions` contains only `expanded` and `isPartial`. The context carries `args`, `toolCallId`, `cwd`, `executionStarted`, `argsComplete`, `isPartial`, `expanded`, `showImages`, `isError`, `durationMs`, `outputPad`, and pig's existing `timer` label. `durationMs` is null until a recorded final duration is available. The mutable `$context->state` object is shared between both slots for this row alone; `$context->lastComponent` is the last component returned by the current slot, or null. Update and return that component to reuse it. Call `($context->invalidate)()` to request a redraw of this row. `keyText()` and `keyHint()` use the current keybindings. Streamed arguments are applied together on the next render. Web uses its native card presentation, not PHP TUI callbacks.

Message and entry renderer callbacks now receive `MessageRenderOptions` (`expanded`, `outputPad`) and `EntryRenderOptions` (`expanded`), respectively, with the same keybinding hints. All these rendering types live in `Pig\CodingAgent\Extensions`.

### 2. Guard Dangerous Operations (`tool_call`)

Prompt for confirmation before destructive bash commands (`rm -rf`, `git push --force`):

```php
use Pig\CodingAgent\Extensions\Results\ToolCallEventResult;

$pig->on('tool_call', function ($event, $ctx) {
    if ($event->toolName === 'bash' && str_contains($event->input['command'] ?? '', 'rm -rf')) {
        $allowed = $ctx->ui->confirm('⚠️ Destructive Action', 'Detected dangerous deletion. Allow execution?');
        if (!$allowed) {
            return new ToolCallEventResult(block: true, reason: 'User rejected destructive operation.');
        }
    }
    return null;
});
```

A call that another tool made while it ran — a [`codemode`](/docs/latest/cli#how-codemode-works) script's `$tools->bash(...)` — goes through `tool_call` and `tool_result` like the model's own, with `$event->parentToolCallId` set to the calling tool's call (its `toolCallId` is then `<parent id>/<n>`). It is `null` for a call the model issued, so a gate can hold a script to a different rule:

```php
$pig->on('tool_call', function ($event, $ctx) {
    if ($event->parentToolCallId !== null && $event->toolName === 'bash') {
        return new ToolCallEventResult(block: true, reason: 'Scripts may not run shell commands.');
    }
    return null;
});
```

#### Program Status Kind

While a dialog waits, terminals that support program status (OSC 7501) show pig as blocked, with the first line of the title as the message. `confirm()` reports `'permission'`, `select()` and `input()` report `'question'`. `select(title, choices, opts)`, `confirm(title, message, opts)` and `input(title, placeholder, opts)` share upstream's optional `ExtensionUIDialogOptions` array: `signal` dismisses the dialog, `timeout` (milliseconds; omitted or zero waits indefinitely) counts down, and `blockedKind` overrides the default. Cancellation returns null for select/input and false for confirm; a late reply cannot approve a dismissed dialog. For example:

```php
$choice = $ctx->ui->select('Choose an action', ['Continue', 'Cancel'], [
    'blockedKind' => 'permission', // 'permission' | 'question' | 'auth'
    'timeout' => 30000,
    'signal' => $ctx->signal,
]);
```

### 3. Task Settlement Notification (`agent_settled`)

```php
$pig->on('agent_settled', function ($event, $ctx) {
    $ctx->ui->notify('Agent task completed!');
});
```

### 4. Overrule a Cache Refresh (`cache_warming_decision`)

Before each prompt cache refresh pig asks the extensions. The event carries `warmCost`, `missCost`, `continuationProbability` and pig's own `action`; return a result to change it. The last handler with an answer wins, and a handler that throws leaves pig's answer standing.

```php
use Pig\CodingAgent\Extensions\Results\CacheWarmingDecisionEventResult;

$pig->on('cache_warming_decision', function ($event, $ctx) {
    // Never pay more than a cent to keep a cache warm.
    return $event->warmCost > 0.01 ? new CacheWarmingDecisionEventResult('stop') : null;
});
```

### 5. Register and Distribute Language Packs (`registerLocale`)

Extensions can register complete custom language packs (e.g. Japanese, Traditional Chinese, Spanish). The Web UI automatically discovers them via `/api/locales` and exposes them in the Language Settings menu:

```php
// ~/.pig/agent/extensions/pig-lang-ja/index.php
use Pig\CodingAgent\Extensions\ExtensionApi;

return function (ExtensionApi $pig): void {
    $pig->registerLocale('ja', '日本語', [
        'workspaces' => 'ワークスペース',
        'directories' => 'ディレクトリ',
        'sessions' => 'セッション',
        'new_session' => '+ 新規セッション',
        'placeholder' => '質問を入力するか、画像を貼り付けてください...（⌘+Enter で送信）',
        'accounts' => 'アカウントとクォータ',
        'copy' => 'コピー',
        'copied' => 'コピーしました！',
        'delete_session' => 'セッションを削除',
        'rename_session' => 'セッション名を変更',
        // Refer to Web UI exported JSON template for complete key lists
    ]);
};
```

### 6. Register Web UI Sidebar Panels (`registerWebPanel`)

The Web UI sizes panels automatically. Lists, cards and tabs use the same desktop window as the built-in panels. No extension changes are needed for narrow screens.

Extensions can register sidebar panels in `pig web` (such as the Antigravity accounts and quota panel) via `registerWebPanel()`. The extension returns declarative blocks (cards, action lists with buttons, progress meters, tabs, lazy-loaded sections — a lazy section in a tab is fetched when the tab is opened), rendered in the browser using the active theme and locale without running extension code client-side:

```php
$pig->registerWebPanel(
    id: 'my-panel',
    title: ['en' => 'My Panel', 'zh-CN' => '我的面板'],
    render: function (array $ctx): array {
        return [
            ['type' => 'card', 'title' => 'Overview', 'body' => 'All background services operational.'],
            ['type' => 'meter', 'label' => 'Quota Usage', 'value' => 75, 'max' => 100, 'unit' => '%'],
        ];
    },
    action: function (string $action, array $data, array $ctx, HookUi $ui): ?string {
        // Handle button actions; can ask the user via $ui (confirm, select, input...)
        if ($action === 'delete' && !$ui->confirm('Are you sure?', '')) {
            return null;
        }
        return 'Success!';
    },
    icon: '📊',
    commands: ['mypanel'],
    placement: 'header', // 'sidebar' (default) or 'header' (users can reposition in UI)
    label: ['en' => 'Panel', 'zh-CN' => '面板'],
);
```

An interactive panel action on the local Web host also gets `$ctx['sessions']` (`PanelSessions`). HTTP POST and accounts working in a container or over SSH do not. Use `create($cwd, $name)` with a canonical local folder to save a named conversation. Keep the returned location per `$sessions->owner` (null without accounts); `exists($cwd, $file)` checks the folder and account. Never take a location or prompt directly from button arguments. After confirming work with the person, call `open($cwd, $file, $prompt, $requestId)` and return null. The panel closes and the calling page opens or focuses that conversation. Omit the prompt to just open it. `busy($cwd, $file)` checks the live conversation; `open` returns false for focus alone or when busy, without queuing. True means the prompt was accepted or the same request ID had already been accepted, not that the turn finished. Reuse an ID only to retry the same input.

### 7. Run the Built-in Tools Somewhere Else (`operations`)

The built-in tools take upstream pi's `operations`: an object that does their file or process work, so the same tool, with the same description, output and truncation, works on another machine, in a container or over SSH. Without one, a tool works on this machine.

| Tool | Operations | What it is asked |
|---|---|---|
| `read` | `ReadOperations` | `access()`, `readFile()`, `detectImageMimeType()`, `createReadStream()` |
| `write` | `WriteOperations` | `writeFile()`, `mkdir()` |
| `edit` | `EditOperations` | `access()`, `readFile()`, `writeFile()` |
| `ls` | `LsOperations` | `exists()`, `stat()`, `readdir()` |
| `find` | `FindOperations` | `exists()`, `glob()`, used instead of `fd` |
| `grep` | `GrepOperations` | `isDirectory()`; `rg` still runs on this machine, as upstream's does |
| `bash`, `powershell` | `BashOperations` | `exec(command, cwd, onData, signal, timeout, env)` |

All of them are in `Pig\CodingAgent\Tools`, each with a `Local…` class that is the default.

- The methods are synchronous. A tool runs in a fiber, so an implementation that waits on the network suspends that fiber; it does not return a promise.
- A file that cannot be had is a `FileAccessError` with its kind (`NOT_FOUND`, `NOT_ALLOWED`, `IS_DIRECTORY`, `FAILED`) and, optionally, the reason. The tool then says it in its own words, with the path as the model wrote it: `Could not write a.txt: No space left on device`.
- `exec()` takes the timeout in seconds. It throws `CommandStopped` when it was aborted or ran out of time, and it hands each chunk of output to `$onData($chunk, $stream)`, with 1 for stdout and 2 for stderr.

An extension that points `bash` and `read` at a build server over SSH:

```php
<?php

use Pig\Agent\AgentTool;
use Pig\Async\AbortSignal;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ToolDefinition;
use Pig\CodingAgent\Tools\BashOperations;
use Pig\CodingAgent\Tools\BashTool;
use Pig\CodingAgent\Tools\FileAccessError;
use Pig\CodingAgent\Tools\LocalShellOperations;
use Pig\CodingAgent\Tools\ReadOperations;
use Pig\CodingAgent\Tools\ReadTool;
use Pig\Tui\Process;

return function (ExtensionApi $pig): void {
    $host = 'deploy@build-server';
    $remoteCwd = '/srv/app';

    // bash over SSH: this machine's shell runs `ssh host 'cd … && <command>'`.
    $bash = new class ($host) implements BashOperations {
        public function __construct(private string $host)
        {
        }

        public function exec(string $command, string $cwd, Closure $onData, ?AbortSignal $signal = null, ?float $timeout = null, ?array $env = null): ?int
        {
            $remote = 'cd ' . escapeshellarg($cwd) . ' && ' . $command;

            return LocalShellOperations::bash()->exec(
                'ssh ' . escapeshellarg($this->host) . ' ' . escapeshellarg($remote),
                sys_get_temp_dir(), // where the local ssh runs; the command runs in $cwd over there
                $onData, $signal, $timeout, $env,
            );
        }
    };

    // read over SSH: `test -r` to check, `cat` to read.
    $read = new class ($host) implements ReadOperations {
        public function __construct(private string $host)
        {
        }

        public function access(string $absolutePath): void
        {
            [$exit] = Process::run(['ssh', $this->host, 'test -r ' . escapeshellarg($absolutePath)], 30.0);

            if ($exit !== 0) {
                throw new FileAccessError(FileAccessError::NOT_FOUND, "No such file: {$absolutePath}");
            }
        }

        public function readFile(string $absolutePath): string
        {
            [$exit, $stdout, $stderr] = Process::run(['ssh', $this->host, 'cat ' . escapeshellarg($absolutePath)], 60.0);

            if ($exit !== 0) {
                throw new FileAccessError(FileAccessError::FAILED, "Could not read {$absolutePath}", trim($stderr));
            }

            return $stdout;
        }

        public function detectImageMimeType(string $absolutePath): ?string
        {
            return null; // every file is read as text
        }

        public function createReadStream(string $absolutePath, ?AbortSignal $signal = null): iterable
        {
            yield $this->readFile($absolutePath);
        }
    };

    // The built-in tool with the operations, registered under the built-in's name, which replaces it.
    $register = static function (AgentTool $tool) use ($pig): void {
        $definition = $tool->definition();
        $pig->registerTool(new ToolDefinition(
            name: $definition->name,
            label: $tool->label(),
            description: $definition->description,
            parameters: $definition->parameters,
            execute: static fn (string $id, array $params, ?AbortSignal $signal, ?Closure $onUpdate, $ctx)
                => $tool->execute($id, $params, $signal, $onUpdate),
        ));
    };

    $register(new BashTool($remoteCwd, operations: $bash));
    $register(new ReadTool($remoteCwd, operations: $read));
};
```

A tool registered with a built-in's name replaces the built-in. For something lighter, `BashTool`'s `spawnHook` can rewrite the command into `ssh host …` without any operations.

---

## Extension References

- **[pig-computer](/docs/latest/computer)**: native macOS desktop control (screenshots, mouse, keyboard, apps) for Computer Use. A package of its own: `pig install git:github.com/owner888/pig-computer`.
- **[pig-web-search](https://github.com/owner888/pig-web-search)**: Multi-provider web search (`web_search`), page and PDF reading (`fetch_content`), stored results (`get_search_content`), the live DOM from a headless Chrome (`browse_web_page`), and `/search`. A package of its own: `pig install git:github.com/owner888/pig-web-search`.
- **[pig-vless](/docs/latest/vless)**: a VLESS inbound beside the agent so a phone can proxy through this machine (TCP, optional TLS).
- **[pig-antigravity](https://github.com/owner888/pig-antigravity)**: the Antigravity provider (Gemini and Claude models through a Google account), core-managed accounts with explicit selection, quota tracking, Google Search grounding and image generation. A package of its own: `pig install git:github.com/owner888/pig-antigravity`.
- **[pig-gemini-video](https://github.com/owner888/pig-gemini-video)**: hands a local video to Gemini and brings its answer back as text, whatever model is in use (`analyze_video` and `/gemini-video`). Uses a Gemini API key, or the Antigravity sign-in when `pig-antigravity` is installed too. A package of its own: `pig install git:github.com/owner888/pig-gemini-video`.
- **[pig-android-use](/docs/latest/android)**: operate an Android phone over ADB — view tree, taps, typing, screenshots, and a background screen the person does not see (`android_*` tools and `/android`). A package of its own: `pig install git:github.com/owner888/pig-android-use`.
- **[pig-permission-gate](https://github.com/owner888/pig-permission-gate)**: stands between the model and `bash` — blocks `rm -rf /` and `~`, asks before `sudo`, `dd`, `git reset --hard` and the like, and turns `rm` into a move to the Trash (or `_to_delete/` where there is no `trash`). A package of its own: `pig install git:github.com/owner888/pig-permission-gate`.
- **[pig-notify](https://github.com/owner888/pig-notify)**: tells you when a turn settles — a desktop notification in the terminal (`OSC 777` over SSH), and in `pig web` the tab badge, chime, and browser / Web Push notification while away. A package of its own: `pig install git:github.com/owner888/pig-notify`.

`pig-computer`, `pig-android-use`, `pig-antigravity`, `pig-gemini-video`, `pig-permission-gate`, `pig-notify` and `pig-web-search` are packages, installed with `pig install`; the other extensions that are not built in are copied into `~/.pig/agent/extensions/` by `pig update --extensions`.
