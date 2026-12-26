# Settings Reference

This reference lists user-configurable settings, their types, defaults, and purposes. Project settings override agent-directory settings. Objects merge one level deep: keys directly inside an object such as `compaction` merge, but a nested object such as `compaction.modelOverrides` in project settings replaces the user's whole object. Resource lists are combined. See [Configuration](/docs/latest/configuration) for file locations and trust behavior.

## Model and thinking

<a id="model-cycling"></a>

| Setting | Type | Default | Description |
|---|---|---|---|
| `defaultProvider` | string | Automatic | Startup AI provider. |
| `defaultModel` | string | Automatic | Startup model ID. |
| `defaultThinkingLevel` | `"off" \| "minimal" \| "low" \| "medium" \| "high" \| "xhigh" \| "max"` | `"medium"` | Startup thinking level, clamped to what the model supports. |
| `modelThinkingLevels` | object | None | Per-model startup thinking levels keyed by exact `provider/modelId`. |
| `thinkingBudgets` | object | Built-in budgets | Token budgets for `minimal`, `low`, `medium`, and `high` thinking levels. |
| `enabledModels` | `string[]` | All available models | Model patterns used for startup selection, model cycling, and the models `/model` and the web UI's model picker offer. Uses the same format as `--models`. `/scoped-models` writes it. |
| `hiddenModels` | `string[]` | None | Model patterns left out of `/model`, Ctrl+P, `/scoped-models` and the web UI's model picker; every other model stays. Globs match `provider/id` or the bare id, case-insensitively: `["openai/gpt-[1-5]*", "openai/o*"]` hides OpenAI's models before GPT-6. A hidden model is still reachable with `--model` or `/model <name>`. pig's own. |
| `fallbackModels` | `string[]` | None | pig-only. Model patterns, in `--models` format, that a turn moves on to, in order, when the current model has run out of quota. |
| `hideThinkingBlock` | boolean | `false` | Hide thinking blocks in the transcript. In the web UI they start collapsed. |
| `notices.cacheMisses` | boolean | `false` | Show a notice when a response re-bills a significant part of the prompt cache (20,000 tokens or $0.10 and up), such as after a model switch or an idle gap; `/session` adds the total re-billed. |
| `notices.cacheWarming` | boolean | `false` | Show the cost of cache warming requests. |
| `notices.compactionCosts` | boolean | `false` | Show the cost of compactions and branch summaries. |
| `notices.reasoningDrops` | boolean | `false` | Show a notice when a provider drops reasoning items from a request, such as Anthropic thinking blocks during recovery. |
| `cacheWarming` | `"off" \| "streaming" \| "idle"` | `"idle"` | Keep eligible provider prompt caches warm during active runs and, with `"idle"`, for up to 30 minutes between runs. `"streaming"` warms only during active runs. Global setting only. |

Cache warming runs only when the model declares a cache lifetime and pig estimates at least $0.05 in avoided cache-miss cost. Refresh usage counts toward session totals but does not enter model context. `/session` shows the next decision; extensions can override it with `cache_warming_decision`. Only the interactive terminal and `--mode rpc` warm; `-p` and `--mode json` end with their answer and never do. See [Prompt Cache Lifetimes](/docs/latest/models#prompt-cache-lifetimes).

See [Choose a Model](/docs/latest/models) for model selection and thinking controls.

## Interaction

| Setting | Type | Default | Description |
|---|---|---|---|
| `steeringMode` | `"all" \| "one-at-a-time"` | `"one-at-a-time"` | How queued steering messages are delivered. |
| `followUpMode` | `"all" \| "one-at-a-time"` | `"one-at-a-time"` | How queued follow-up messages are delivered. |
| `externalEditor` | string | `$VISUAL`, `$EDITOR`, then platform default | Command opened by the external-editor keybinding. |
| `doubleEscapeAction` | `"tree" \| "fork" \| "none"` | `"tree"` | Action for double Escape with an empty editor. |
| `treeFilterMode` | `"default" \| "no-tools" \| "user-only" \| "labeled-only" \| "all"` | `"default"` | Initial filter used by `/tree`. |
| `defaultProjectTrust` | `"ask" \| "always" \| "never"` | `"ask"` | Fallback project-trust behavior. **Can only be set in agent-directory settings.** |

## Tools

| Setting | Type | Default | Description |
|---|---|---|---|
| `defaultTools` | `string[]` | `read`, `bash`, `edit`, `write` | Tools enabled at startup. Plain names replace the defaults; `+name` adds a tool and `-name` removes one. An empty array disables all built-in tools but not extension or SDK tools. Extension tools are active unless a `-name` removes them, except tools registered inactive, such as `codemode`, which are on only when named. |
| `codemode.mode` | `"on"` \| `"only"` | `"on"` | How the `codemode` tool presents tools while it is active. `on`: declared tools get their `codemode` declaration appended to their description, and `codemode` lists only tools that are not declared (MCP `codemode` exposure). `only`: `codemode` lists every tool scripts can call, and active built-in and extension tools are hidden from the model, so it reaches them through `codemode`. |
| `codemode.inlineBudget` | number | `0` | Estimated tokens (characters / 4) the `codemode` prompt section may spend on tool declarations. Tools that do not fit are named, or only their namespace is listed, and scripts look up their APIs with `api()`. |

Available built-in tools are `read`, `bash`, `powershell`, `edit`, `write`, `grep`, `find`, and `ls`. `codemode` is registered inactive, so naming it turns it on:

```json
{
  "defaultTools": ["+codemode"]
}
```

After installing the optional `pig-todo` package, its `todo` tool is registered inactive; add `+todo` to `defaultTools` only if you want it available in every new session. `/todo on` enables it just for the current conversation.

`tool_search` is registered automatically while any `deferred` MCP tool is listed.

A list of only `+name` and `-name` entries changes the inherited selection instead of replacing it. For example, this replaces `bash` with `powershell` and enables `grep`: `["-bash", "+powershell", "+grep"]`. Project settings apply on top of user settings: a project list with only `+name` and `-name` entries changes the user's selection, and a project list with a plain name replaces it. In one list, plain names form the selection, and `+name` and `-name` then apply in order.

CLI tool options override this setting for one invocation. See [Command Line](/docs/latest/cli#tools).

## Sessions and context

| Setting | Type | Default | Description |
|---|---|---|---|
| `sessionDir` | string | Agent session directory | Session storage directory. Relative paths resolve from the working directory. `PIG_CODING_AGENT_SESSION_DIR` and `--session-dir` override this setting. |
| `storage` | string or object | `"jsonl"` | Where sessions are kept: `"jsonl"` (pi's session files), a `mysql:` DSN or a `sqlite:` path, or `{dsn, user, password, prefix}`. Global setting only. See [Keep sessions in a database](/docs/latest/sessions#keep-sessions-in-a-database). |
| `sandbox` | object | `{"image": "pig-sandbox", "workspaces": "workspaces"}` | Where the Docker accounts of `pig web` work: `image` (built from `docker/sandbox` in pig's package, never pulled by pig), `workspaces` (the directory the accounts' directories go in; relative to `~/.pig/agent`) and `docker` (the command), `ssh`, the command SSH accounts connect with (2.0.1), and `extensions`, the extensions Docker and SSH accounts' conversations load (default `["pig-schedule", "pig-tool-search"]`). Global setting only. See [Several Accounts, Docker & SSH](/docs/latest/web). |
| `autoSessionName.enabled` | boolean | `true` | Name a session after its first prompt: the session's model is asked once, in the background, for a short title in the language you write in. Never replaces a name given with `/name`; not in `-p`. |
| `memory.enabled` | boolean | `true` | Load and save persistent file-based memories across conversations (`~/.pig/agent/memory/` for global personal memory and `~/.pig/agent/projects/<slug>/memory/` for project memory, shared across linked git worktrees). Manage with `/memory` in the terminal. Turning memory off or entering `/incognito` cancels background memory tasks and removes the memory prompt for subsequent requests; it does not erase previous messages or files. Disabled in private sessions and remote sandboxes; `PIG_DISABLE_MEMORY=1` overrides this setting. |
| `memory.autoRecall` | boolean | `true` | Prefetch up to 5 relevant memory files alongside the main request. After tool calls, pig adds ready results once to a subsequent request without waiting. A direct answer skips them. Simple acknowledgements such as “OK” skip the search. Set to `false` to disable the extra request without disabling memory. Off in `-p` and `--incognito`. |
| `memory.autoExtract` | boolean | `true` | Check for missed memories every three eligible completed prompts in saved sessions. Simple acknowledgements do not count. Recognized preferences, memory requests and corrections trigger an immediate check. The extraction request includes only pending turns, not the earlier conversation or turns from when memory or extraction was off. Directly saved turns are skipped. On clean exit or session switch, pig records the unfinished batch size, not the text. Deleting a topic via `/memory` stores its path fingerprint and deletion time in `.deleted-topics.json` in that scope, so older batches in other sessions cannot restore the file or its index link. Other sessions refresh changed indexes at the next prompt. Resume that branch and send another eligible prompt to finish the check; exit never waits for a model. Cancelling background work or turning off memory or extraction discards that branch’s pending batch, even after restart. Notifications count saved topics, not index edits. Off in `-p` and `--incognito`. |
| `autoDream.enabled` | boolean | `true` | Consolidate and prune persistent memories in the background once enough time and sessions have elapsed since the last consolidation (uses read-only bash and writes only inside memory directories; not in `-p` or `--incognito`). |
| `autoDream.minHours` | number | `24` | Minimum hours since the last consolidation before `autoDream` runs again. |
| `autoDream.minSessions` | number | `5` | Minimum other sessions touched since the last consolidation before `autoDream` runs again. |

### Compaction

| Setting | Type | Default | Description |
|---|---|---|---|
| `compaction.enabled` | boolean | `true` | Enable automatic compaction. |
| `compaction.reserveTokens` | number | `16384` | Tokens reserved for the model response. |
| `compaction.keepRecentTokens` | number | `20000` | Recent tokens retained without summarization. |
| `compaction.modelOverrides` | object | None | Per-model token settings keyed by exact `provider/modelId`. |

<a id="per-model-compaction-overrides"></a>

Compaction token values must be non-negative safe integers; `0` is allowed, and an invalid value is an error when it is read. Each value resolves independently from the matching model override, then the ordinary compaction setting, then the built-in default. A project `compaction.modelOverrides` object replaces the user's rather than merging with it.

See [Compaction Reference](/docs/latest/compaction) for trigger, summarization, and validation behavior.

### Branch summaries

| Setting | Type | Default | Description |
|---|---|---|---|
| `branchSummary.reserveTokens` | number | `16384` | Tokens reserved when summarizing branch history. |
| `branchSummary.skipPrompt` | boolean | `false` | Skip the branch-summary prompt and default to no summary. |

## Terminal and display

| Setting | Type | Default | Description |
|---|---|---|---|
| `theme` | string | `"system"` | Built-in or custom theme name. `system` derives colors from the terminal theme. |
| `quietStartup` | `boolean \| "header"` | `false` | `true` hides the startup header and loaded resources; `"header"` keeps the header and hides the resources. Either one also leaves the resource list off a new conversation in the web UI. |
| `tuiMode` | `"regular" \| "fullscreen"` | `"regular"` | Interactive terminal UI mode (`tui.mode` is also read). |
| `fullscreenExitOutput` | `"transcript" \| "resume-hint"` | `"transcript"` | Output printed when fullscreen mode exits. |
| `fullscreenScrollbar` | `"auto" \| "always" \| "hidden"` | `"auto"` | Fullscreen transcript scrollbar behavior. |
| `tui.workspace.open` | boolean | `true` | Whether terminal Workspace is expanded when sections are available; changed by its toggle. |
| `tui.workspace.width` | integer | `36` | Preferred Workspace width in terminal columns, 24–72; updated after dragging or keyboard resizing in wide fullscreen mode. |
| `fullscreenCopyOnSelect` | boolean | `true` | Copy selected text automatically in fullscreen mode. |
| `fullscreenWheelScrollLines` | `"auto"` \| number | `"auto"` | Lines per mouse-wheel event in fullscreen mode, from 1 to 100. `"auto"` moves one line per event in local macOS terminals, which already accelerate wheel and trackpad input; elsewhere, and over SSH, it speeds up fast wheel spins to at most 6 lines per event. Alt+wheel moves five times as far. |
| `editorPaddingX` | number | `0` | Horizontal editor padding from 0 to 3 cells. |
| `outputPad` | `0 \| 1` | `1` | Horizontal transcript padding. |
| `autocompleteMaxVisible` | number | `5` | Visible autocomplete entries, from 3 to 20. |
| `showHardwareCursor` | boolean | `false` | Show the terminal cursor while pig positions it for input methods. |
| `terminal.showImages` | boolean | `true` | Display inline images when supported. |
| `terminal.imageWidthCells` | number | `60` | Preferred inline image width in terminal cells. |
| `terminal.clearOnShrink` | boolean | `false` | Clear empty rows when rendered content shrinks. |
| `terminal.showTerminalProgress` | boolean | `false` | Show OSC 9;4 progress in the terminal tab. |
| `terminal.hyperlinks` | `boolean \| "auto"` | `"auto"` | Override OSC 8 hyperlink detection. |
| `terminal.images` | `"kitty" \| "iterm2" \| "auto" \| false` | `"auto"` | Override inline-image protocol detection. |
| `terminal.trueColor` | `boolean \| "auto"` | `"auto"` | Override true-color detection. |
| `images.autoResize` | boolean | `true` | Resize images to at most 2000 by 2000 pixels before sending them to a model. |
| `images.blockImages` | boolean | `false` | Prevent images from being sent to models. |
| `markdown.codeBlockIndent` | string | `"  "` | Prefix used to indent rendered code blocks. |
| `markdown.mermaid` | `"off" \| "final" \| "streaming"` | `"streaming"` | Mermaid rendering mode. |

See [Themes](/docs/latest/themes) and [Terminal Setup](/docs/latest/terminal-setup) for format and platform details.

## Network and retries

| Setting | Type | Default | Description |
|---|---|---|---|
| `transport` | `"auto" \| "sse" \| "websocket" \| "websocket-cached"` | `"auto"` | Preferred transport for AI providers that support multiple transports. |
| `serviceTier` | `"default" \| "fast" \| "ultrafast" \| "priority" \| "flex"` | `"default"` | Processing speed tier sent as `service_tier` for OpenAI Responses and Codex Responses (`"default"` omits it; `"fast"`/`"priority"` ~2x cost, `"ultrafast"` ~6x cost, `"flex"` ~0.5x cost). Ignored by other providers. |
| `httpProxy` | string | None | Proxy URL that fills an unset `HTTP_PROXY` or `HTTPS_PROXY` for pig-managed HTTP clients. **Can only be set in agent-directory settings.** |
| `proxy.bypass` | `string[]` | `[]` | Hosts to reach directly, added to `no_proxy`. An empty list leaves `no_proxy` as it is. Loopback is always direct. |
| `httpIdleTimeoutMs` | number | `300000` | HTTP header and body idle timeout in milliseconds. Set to `0` to disable. |
| `websocketConnectTimeoutMs` | number | `15000` | WebSocket connection timeout in milliseconds. Set to `0` to disable. |
| `retry.enabled` | boolean | `true` | Enable automatic agent-level retry for transient failures. |
| `retry.maxRetries` | number | `3` | Maximum agent-level retry attempts. |
| `retry.baseDelayMs` | number | `2000` | Initial exponential-backoff delay in milliseconds. |
| `retry.maxAgentDelayMs` | number | `60000` | Maximum agent-level retry delay in milliseconds. |
| `retry.provider.timeoutMs` | number | `httpIdleTimeoutMs` | Provider request timeout in milliseconds. |
| `retry.provider.maxRetries` | number | `0` | Provider-level retry attempts. |
| `retry.provider.maxRetryDelayMs` | number | `60000` | Maximum server-requested delay in milliseconds. Set to `0` to disable the limit. |

Keep `retry.provider.maxRetries` at `0` unless provider-level retries are required. Provider retries can delay pig from handling quota and usage-limit errors itself.

## Shell

| Setting | Type | Default | Description |
|---|---|---|---|
| `shellPath` | string | Platform default | Custom shell executable path. Supports a leading `~` and `file://` URLs. A path that does not exist is an error (`Custom shell path not found`). |
| `shellCommandPrefix` | string | None | Prefix prepended to every shell command. |

Without `shellPath`, pig uses `/bin/bash`, then `bash` on `PATH`, then `sh` on Unix, and Git Bash (under `ProgramFiles` or `ProgramFiles(x86)`) or `bash.exe` on `PATH` on Windows. See [Shell aliases](/docs/latest/shell-aliases) for shell setup.

## Resources

Resource paths in user settings resolve from the agent directory. Paths in project settings resolve from the project `.pig` directory. Absolute paths and `~` are supported.

| Setting | Type | Default | Description |
|---|---|---|---|
| `packages` | array | `[]` | Git or local pig package sources. See [pig Packages](/docs/latest/packages). |
| `extensions` | `string[]` | `[]` | Extension files or directories. |
| `disabledExtensions` | `string[]` | `[]` | Bundled or installed extensions not to load, by directory name. |
| `skills` | `string[]` | `[]` | Skill files or directories. |
| `prompts` | `string[]` | `[]` | Prompt-template files or directories. |
| `themes` | `string[]` | `[]` | Theme files or directories. |
| `enableSkillCommands` | boolean | `true` | Register skills as `/skill:name` commands. |

`skills`, `prompts`, and `themes` are lists of strings. Resource arrays support glob exclusions with `!pattern`, exact inclusion with `+path`, and exact exclusion with `-path`. pig loads resources listed in both user-level and project settings. The older object form of `skills` is reported as a problem and ignored; `enableSkillCommands` is a top-level setting.

The built-in extensions are named `builtin:mcp`, `builtin:llama.cpp`, `builtin:codemode`, `builtin:tool-search`, and `builtin:schedule` in `extensions`. They load by default; `-builtin:mcp` disables one. A `+builtin:<name>` or `-builtin:<name>` entry in project settings overrides the user setting. `pig config` lists them under Built-in. `--no-extensions` disables them too, and `-e builtin:<name>` loads one explicitly.

## Updates and warnings

| Setting | Type | Default | Description |
|---|---|---|---|
| `collapseChangelog` | boolean | `false` | After an update pig shows the newest version's notes and counts the versions before it in one line; `true` shows only `Updated to vX`. `/changelog` shows them all either way. |
| `selfUpdateCommand` | `string[]` | `[]` | Command argv to update pig itself (e.g. `["mise", "use", "-g", "composer:{packageName}@{version}"]`). Expands `{packageName}`, `{version}`, and `{installSpec}`. |
| `update.check` | boolean | `true` | Ask Packagist at startup whether a newer pig exists. `--no-update-check` and `--update-check` override it for one run. |
| `deviceId` | string | Created when needed | A random UUID naming this installation, written the first time a sign-in needs one: Sign in with ChatGPT sends it to OpenAI as the installation (`urn:uuid:…`). Read from agent-directory settings only, so a project file cannot give every clone the same id. |
| `sessionShareDestination` | string | `"auto"` | Where `/share` goes: `auto`, pigagent.dev, encrypted with the key only in the link; or `gist`, a secret GitHub gist (needs `gh`). pi's `radius` is read as `auto`. Also a `/settings` row. |
| `warnings.anthropicExtraUsage` | boolean | `true` | Warn when Anthropic subscription authentication may use paid extra usage. |
