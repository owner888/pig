# pig — PHP AI Agent

**English** · [简体中文](README.zh-CN.md) · **Website & Docs:** [pigagent.dev](https://pigagent.dev)

A complete, high-performance PHP port of [pi](https://github.com/earendil-works/pi). Same architecture, same file layout, written for PHP >= 8.3. SQL stores use the standalone `omniphp/query-builder` package, not the OmniPHP framework.

> **Status: 100% Production Ready.** `pig` delivers a sub-500ms time-to-first-frame startup, streaming answers, live tool execution, interactive diff inspection, mid-stream interruption via Escape, follow-up message queues, and bidirectional compatibility with upstream `pi` session formats (`.jsonl`), credentials (`auth.json`), custom models (`models.json`), project trusts (`trust.json`), and settings (`settings.json`).

---

## Highlights

- **Pure PHP**: Uses `ext-json`, `ext-mbstring`, `ext-openssl`, `ext-pcntl`, `ext-pcre` and PDO. SQL stores also need their PDO driver.
- **Sub-500ms Fast Startup (`pig -c`)**: Optimized O(1) session tree traversal and lightweight mtime header discovery; resumes massive 70MB+ sessions in under 0.5s.
- **Three Interaction Modes**:
  - **Terminal TUI**: Differential rendering ANSI interface with live spinners, visual diff views, keybindings, and IME-safe caret tracking.
  - **Persistent Web UI & PTY Workbench (`pig web start -d` / `/web`)**: Daemonized multi-tab browser interface with embedded xterm.js PTY terminal drawer, SSH node workbench, SFTP remote file explorer, and full-duplex WebSocket streaming.
  - **CLI & Automation**: Print mode (`-p`), JSON event streaming (`--mode json`), long-lived JSON-RPC socket mode (`--mode rpc`), and MCP server mode (`--mode mcp`) so another agent can call pig as a tool.
- **Comprehensive Built-in Extensions**:
  - `pig-codemode`: Batch multi-tool execution inside an isolated PHP sandbox to minimize context window usage.
  - Extensions can display live external tool events through `$ctx->toolExecutionRenderer()` in terminal and Web/RPC (with optional display-only history via `persist: true`), or reuse native terminal cards through `createToolExecutionComponent()`, without executing the tool again.
  - `pig-mcp`: Native Model Context Protocol (MCP) client supporting stdio and streamable HTTP servers with OAuth sign-in — pig's Client ID Metadata Document where the server takes one, dynamic registration elsewhere (`oauth.clientRegistration`, `oauth.clientName` in `mcp.json`).
- **Resilient Network & Logging**: Workerman-inspired fault isolation boundaries, auto-retry on transient SSL/socket drops, and a unified 5-tier colored logger (`Pig\Logger`).

---

## Installation & Quickstart

### Quick Install (Recommended)

```bash
curl -fsSL https://pigagent.dev/install.sh | sh
```

The installer verifies your PHP version (>= 8.3) and required extensions (prompting to install PHP via Homebrew on macOS if missing), automatically bootstraps and installs Composer via pure PHP if not found on your PATH, installs `pigagent/pig` globally via Composer, and ensures Composer's global bin directory is in your `PATH`.

### Composer Global Install

```bash
composer global require pigagent/pig
echo "export PATH=\"$(composer global config bin-dir --absolute):\$PATH\"" >> ~/.zshrc
exec $SHELL
```

### From Source

```bash
git clone https://github.com/owner888/pig.git && cd pig
composer install
./bin/pig
```

### Self Update

```bash
pig update               # Update pig only (packages are skipped, and it says so)
pig update --extensions  # Update installed packages, and the bundled extensions' copies
pig update --all         # Update pig and all packages
pig update <source>      # Update one package
pig update --models      # Refresh and update model catalogs
```

A pig installed by another tool (mise, Nix…) updates with your own command: `PIG_SELF_UPDATE_COMMAND`, or
`selfUpdateCommand` in `~/.pig/agent/settings.json` as argv, e.g. `["mise", "use", "-g", "composer:{packageName}@{version}"]`.
`{packageName}`, `{version}` (the newest release) and `{installSpec}` (`{packageName}:{version}`) are filled in.

**Upgrading to 2.0.68:** the upstream-aligned extension API has breaking changes. Use `pig update --all` to update the core and installed packages together. Custom extensions must follow the signature and behavior migration notes in [CHANGELOG.md](CHANGELOG.md) and the [extension documentation](https://pigagent.dev/docs/latest/extensions). To import old Antigravity accounts, stop other sessions and older extensions, then run `/antigravity.accounts migrate` explicitly and manage them through `/accounts`. The new pig-agy model cache and separate thinking selector require the matching core and extension release.

### Packages

Extensions, skills, prompt templates and themes travel together as a **package** — a Composer
package, a git repository or a local directory, as in pi, with Composer where pi has npm:

```bash
pig install composer:user/pig-tools              # composer require into ~/.pig/agent/composer
pig install composer:user/pig-tools@^1.2         # a constraint; an exact version (@1.2.3) is pinned
pig install git:github.com/user/pig-tools        # cloned under ~/.pig/agent/git/github.com/user/pig-tools
pig install git:github.com/user/pig-tools@v1     # pinned: updates reconcile to v1 and never past it
pig install https://github.com/user/pig-tools    # a URL is a git source
pig install ./my-tools                           # loaded from where it is
pig install git:github.com/user/pig-tools -l     # into the project's .pig/settings.json (trust required)
pig list                                         # what is configured, per scope, and where it is installed
pig remove git:github.com/user/pig-tools
pig config                                       # switch single resources on and off (Tab: project overrides)
pig -e git:github.com/user/pig-tools             # try a package for one run, nothing written to settings
```

A package is a directory with any of `extensions/` (`.php` files, or folders with `index.php`),
`skills/`, `prompts/` and `themes/`, or a `composer.json` naming them explicitly:

```json
{
  "name": "user/pig-tools",
  "keywords": ["pig-package"],
  "extra": {
    "pig": {
      "extensions": ["./src/Extension.php", "src/more/*.php", "!src/more/legacy.php"],
      "skills": ["./resources/skills"],
      "prompts": ["./prompts/*.md"],
      "themes": ["./themes/*.json"]
    }
  }
}
```

#### Publishing a package

The gallery at [pigagent.dev/packages](https://pigagent.dev/packages) is pi's `pi-package` npm keyword, for git:
every GitHub repository with the topic `pig-package` is listed, with no registration and no review.

1. Put the package in its own GitHub repository — the conventional directories above, or a `composer.json`
   with `extra.pig`. A package that needs libraries commits its own `vendor/`.
2. Check it installs: `pig install git:github.com/user/repo`, then `pig list` shows its resources.
3. Add the topic `pig-package` on the repository page (About → Topics). The list refreshes hourly; the card
   shows the repository description, stars and last push, so the description is the card's text.
4. Optionally submit it to [Packagist](https://packagist.org) as well, so it installs with
   `pig install composer:user/repo` and its version constraints — pi's `npm publish`. A package published
   this way declares its libraries in `require` and does not commit `vendor/`.

Optional `extra.pig.image` / `extra.pig.video` in `composer.json` (a path in the repository or an `https://`
URL) give the card a preview; pig itself ignores them. `extra.pig.changelogPath` (default `CHANGELOG.md`, `""`
for none) is shown under "Extension Updates" the first time pig starts after the package's version changes. Removing the topic removes the package. Only GitHub is
indexed — packages on other hosts install fine but are not listed.

A package can bring its own command: `extra.pig.cli` maps a name to a PHP file in the package that returns
`fn (array $args, Pig\CodingAgent\Cli\CliContext $cli): int`, and `pig <name> …` runs it — `pig vless start -d`
is `pig-vless`'s. `$cli->daemon()` gives it a pid file and a log under `~/.pig/agent/`, as `pig web start -d` has.
pig's own subcommands come first, and a project's packages count only once the project is trusted.

The settings entry can narrow what loads, with pi's syntax — omit a type to load all of it, `[]`
for none, `!glob` to exclude, `+path` / `-path` for one exact file:

```json
{ "packages": [{ "source": "git:github.com/user/pig-tools", "extensions": ["!extensions/legacy.php"], "skills": [] }] }
```

A `composer:` package is installed with Composer (it has to be on the PATH) into one shared
project per scope — `~/.pig/agent/composer`, or `.pig/composer` with `-l` — whose `composer.json`
replaces `pigagent/pig`, so a package that requires pig gets the running pig rather than a second
copy, and blocks Composer plugins. Its libraries come from that project's `vendor/`; two packages
that need incompatible versions of one library are refused at install, by Composer. `pig update`
requires an unpinned package again — within its constraint, or the newest release without one.

pig runs no package manager inside a git or local package: one that needs libraries ships its own
`vendor/` (pig requires `vendor/autoload.php` when it is there), and `Pig\*` comes from the host —
do not `require` `pigagent/pig` in such a package. Packages are PHP-only; `npm:` sources are
refused by name.

---

## Usage

### 1. Terminal Interactive Mode (Default)

Launch `pig` in your project directory:

```bash
pig
```

- **Set API Key**: Run with `ANTHROPIC_API_KEY=sk-... pig` (`ANTHROPIC_AUTH_TOKEN` is sent as a bearer token), or use `--api-key <key>` together with `--model` for a single run without persisting.
- **Google Vertex AI and Amazon Bedrock**: no key needed when the cloud's own credentials are there, as in pi. Vertex takes `GOOGLE_CLOUD_API_KEY`, or Application Default Credentials (`gcloud auth application-default login`, a service-account file in `GOOGLE_APPLICATION_CREDENTIALS`, or the metadata server) with `GOOGLE_CLOUD_PROJECT` and `GOOGLE_CLOUD_LOCATION`. Bedrock takes `AWS_BEARER_TOKEN_BEDROCK`, or the AWS SDK's credential chain — `AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY`, `AWS_PROFILE` and `~/.aws` (assumed roles, `credential_process`, SSO), web identity, ECS/EKS and EC2 roles — with the region from `AWS_REGION` or the profile. Pick a model as `google-vertex/gemini-2.5-pro` or `amazon-bedrock/us.anthropic.claude-sonnet-4-5-20250929-v1:0`.
- **Azure OpenAI**: as in pi. Azure takes `AZURE_OPENAI_API_KEY` and its endpoint from `AZURE_OPENAI_BASE_URL` or `AZURE_OPENAI_RESOURCE_NAME` (`https://<name>.openai.azure.com/openai/v1`), the API version from `AZURE_OPENAI_API_VERSION` (default `v1`), and deployments named differently from the model in `AZURE_OPENAI_DEPLOYMENT_NAME_MAP` (`gpt-5.4=prod,o3=reasoning`); pick a model as `azure/gpt-5.4`. pi's Radius gateway is not here: pig uses no pi service.
- **The other providers pi ships on these APIs**: each with pi's key variable, and a model picked as `<provider>/<id>` (a bare id is the maker's own provider). DeepSeek `DEEPSEEK_API_KEY`, OpenRouter `OPENROUTER_API_KEY` (`openrouter/moonshotai/kimi-k2.6`; with a key, only the models that key may use are listed, with its limits and prices), Vercel AI Gateway `AI_GATEWAY_API_KEY`, Together `TOGETHER_API_KEY`, Fireworks `FIREWORKS_API_KEY`, Baseten `BASETEN_API_KEY`, Hugging Face `HF_TOKEN`, NVIDIA `NVIDIA_API_KEY`, MiniMax `MINIMAX_API_KEY` / `MINIMAX_CN_API_KEY` (`minimax-cn`), Moonshot `MOONSHOT_API_KEY` (`moonshotai` defaults to `kimi-k3.1-pro`, `moonshotai-cn` to `kimi-k2.7-code`), Kimi For Coding `KIMI_API_KEY` (`kimi-coding`), Meta `META_API_KEY`, OpenCode Zen and Go `OPENCODE_API_KEY` (`opencode`, `opencode-go`), Xiaomi MiMo `XIAOMI_API_KEY` and its Token Plans `XIAOMI_TOKEN_PLAN_CN_API_KEY` / `_AMS_` / `_SGP_` (`xiaomi-token-plan-cn` …), Qwen's Token Plans `QWEN_TOKEN_PLAN_TEAM_API_KEY` (`qwen-token-plan`), `QWEN_TOKEN_PLAN_TEAM_CN_API_KEY` (`qwen-token-plan-cn`), `QWEN_TOKEN_PLAN_INDIVIDUAL_API_KEY` (`qwen-token-plan-individual`) and `QWEN_TOKEN_PLAN_INDIVIDUAL_CN_API_KEY` (`qwen-token-plan-individual-cn`), each falling back to the older `QWEN_TOKEN_PLAN_API_KEY` / `QWEN_TOKEN_PLAN_CN_API_KEY`, Z.ai's China Coding Plan `ZAI_CODING_CN_API_KEY` (`zai-coding-cn`), Ant Ling `ANT_LING_API_KEY`. The OpenRouter, Kimi, Meta and xAI sign-ins are not here; their keys are. xAI's models (`XAI_API_KEY`) speak its Responses API, as in pi.
- **Cloudflare Workers AI and AI Gateway**: `CLOUDFLARE_API_KEY` with `CLOUDFLARE_ACCOUNT_ID`, and for the gateway `CLOUDFLARE_GATEWAY_ID` too (pi's sign-in, which stores the ids, is not here); pick a model as `cloudflare-workers-ai/@cf/openai/gpt-oss-120b` or `cloudflare-ai-gateway/claude-sonnet-4-6`.
- **Classifiers and image models** (`Pig\Ai\Models::classify()`, `Models::generateImages()`, for code built on `pig/ai`): TypeSafe's System One `TYPESAFE_API_KEY` (`typesafe/jev-latest`, and the Jev and decision models of OpenRouter, Vercel AI Gateway, OpenCode Zen and Workers AI), a chat model on llama.cpp's `llama-server` read by its next-token probabilities (`llama-cpp-classify`), and OpenRouter's image models. They are not chat models, so `/model` does not list them.
- **Subscription Login**: Run `/login` inside pig to sign in with Claude Pro/Max, GitHub Copilot, a ChatGPT plan with Sign in with ChatGPT (for the `openai` models, through a client OpenAI registers for pig), ChatGPT Plus/Pro the older way (for the `openai-codex` models, e.g. `openai-codex/gpt-6.1-sol` — a browser that comes back to `localhost:1455`, or a device code for a headless machine), Kimi Code (for the `kimi-coding` models, by device code), the Google AI Ultra plan (for the `google-ai-ultra` models, with a Google client approved for it named in `PIG_GOOGLE_AI_ULTRA_CLIENT_ID` and `PIG_GOOGLE_AI_ULTRA_CLIENT_SECRET`: pig has none approved of its own yet), or — with the `pig-antigravity` package installed — Google Antigravity. Claude offers two ways in, as pi 1.0 does: a browser that comes back to `localhost:53692` (the default), or copying the code off Anthropic's page for a headless machine. Tokens are saved in `~/.pig/agent/auth.json` (or shared with `~/.pi/agent/auth.json`).
- **Resume Sessions**:
  - `pig -c` / `pig --continue`: Instantly resume the most recently modified session in the current directory.
  - `pig -r` / `pig --resume`: Open the interactive session picker — fuzzy words, `"phrases"` or `re:<pattern>`; Tab switches between this folder and all projects, `Ctrl+S` cycles threaded / recent / fuzzy order, `Ctrl+N` shows named sessions only, `Ctrl+D` deletes. Installed extensions can also clean up resources linked to that exact local session, such as an Antigravity conversation.
  - Installed extensions can register linked-session cleanup (`registerSessionDeletionHandler()`): after the usual deletion confirmation, an external conversation owned by the selected local session is cleaned up before its JSONL is removed. Failure retains the local session; external deletion may be permanent even when the JSONL goes to trash.
  - `pig --session <id|path>`: Open a specific session by ID prefix or file path; an ID found only in another project is offered as a fork into this one. A resumed session carries on in its own working directory.
  - `pig --fork <id|path>` copies a session into a new one here; `pig --session-id <id>` opens or creates a session with that exact id; `pig --no-session` runs without saving the conversation.
  - `/discard` decides it afterwards: it asks, quits, and moves the session's file to the trash — for a question not worth keeping in `/resume`.
  - `pig --incognito` is a private session, like Chrome's incognito window: no session file, no logs or crash records, and long tool output is removed when it ends; `/incognito` makes the session on screen private part way (its file goes to the trash), and the web UI's "New custom session" starts one when Private is chosen — the same dialog picks the built-in tools and the extensions a new session starts with. The footer and the editor's border say so. Requests still go to the model provider. A selected external Agent conversation cannot be converted in place; start a new private session instead. Extensions check `$pig->isIncognito()` and save what they make in `$pig->artifactsDirectory()`.
- **Model Selection**:
  - `pig --model sonnet`, `pig --model google/gemini-3.8-flash`, or `pig --provider openai --model gpt-5.5`
  - `pig --model sonnet:high` (sets model and thinking level simultaneously)
  - Press `Ctrl+L` to open the in-session model picker; press `Ctrl+P` / `Shift+Ctrl+P` to cycle models on the fly.
  - Installed extensions can offer external Agent choices in `/model` without registering a fake model Provider; the active Agent uses the existing footer model line and, when supported, separate `/thinking` and Web thinking selection using the Agent's live options.
  - `pig --list-models [query]`: View available models with context limits and pricing.
- **Interactive Shortcuts & Mid-Turn Controls**:
  - **Hold `⌘` (Command) for ~0.85s**: Pops up an interactive **Blink Shell / iPadOS style** shortcuts cheat sheet (HUD) in the center of the screen, automatically dismissing when released (supported in both TUI and Web UI).
  - Press **Shift+Enter**: Insert a **newline** in the editor (draft multiline prompts or paste code safely without accidental sending).
  - On a phone or tablet's **on-screen keyboard** (Web UI), which has no Shift: **Enter** inserts a newline and the **➔** button sends; with a hardware keyboard, Enter sends as below. If the iPad Home Screen app stops accepting hardware keyboard input after switching apps, try opening pig in Safari.
  - Press **Enter** or **Command+Enter** (`⌘+Enter` / `Ctrl+Enter`) when idle: Submit message.
  - Press **Command+Enter** (or **Ctrl+Enter**) while the model is answering: **Queue a follow-up** for after the turn ends.
  - Press **Enter** while the model is answering: **Steer** (interrupts right after current tool).
  - Press **Alt+Up**: Restore all queued messages back to the editor.
  - Press **Escape**: Interrupt the active turn or cancel retries.
  - Press **Ctrl+G**: Edit complex prompts in your external editor (supports `"externalEditor": "vim"` in `settings.json`, `$VISUAL` or `$EDITOR`, or auto-fallback to system-available editors).
  - The editor has upstream's editing keys — undo, a kill ring with yank / yank-pop, delete word forward, jump to character — and every key, editing keys included, can be rebound in `~/.pig/agent/keybindings.json` under pi's action ids.
- **Context & Session Commands**:
  - `/name <new-name>`: View or change the active session title (reflected in footer and Web UI).
  - `/label <name>`: Bookmark the current point in the session tree.
  - `/tree`: Visualize conversation branches as an interactive tree and jump between forks.
  - `/fork`: Pick one of your messages and fork the conversation up to before it into a new session file, with that message back in the prompt; `/clone` copies the conversation as it stands into a new file. The new file names the old one as its `parentSession`.
  - `/compact`: Manually trigger conversation summarization.
  - `/continue`: Carry on a run that stopped when pig did (crashed, killed, the machine slept). A conversation opened mid-run says so under it and nothing runs until you ask; a tool call it stopped in is run again only if the tool only reads, otherwise the model is told it was interrupted, with what it had printed. The Web UI shows the same line with a Continue button.
  - `/export [file.html|file.jsonl]`: Export the session as a standalone offline HTML document with syntax highlighting, or the current branch as a session file.
  - `/import <file.jsonl>`: Copy a session file into this project and resume it. `/share`: Share the HTML export. First it lists anything in it that looks like a key or token, to redact, keep or cancel. By default it is kept on pigagent.dev for 30, 7 or 1 days, encrypted on your machine, with the key only in the link (`https://pigagent.dev/s/<id>#<key>`), so the server cannot read it; `/unshare` deletes one of your shares before it expires. `sessionShareDestination: "gist"` (also a `/settings` row) makes a secret GitHub gist instead (needs `gh`).
  - `/scoped-models`: Choose which models `Ctrl+P` cycles through, and save the choice as `enabledModels`.
  - `/reload`: Hot-reload extensions, skills, prompt templates, themes, keybindings, tools, and context files without restarting `pig`. An extension that declares PHP classes keeps running the version loaded at startup (PHP cannot unload a class) and the reload says so when its files changed — restart `pig` to pick that up.
  - `/doctor`: Run system diagnostic checks on PHP extensions, tools, permissions, and network endpoints.
  - `/system-prompt`: Show what the model is given, in full: the system prompt as the next request sends it (skills and context files included), every tool it is offered with its parameters, and the skills, each marked if it is not in the prompt. The Web UI shows it in a dialog.

### 2. Web UI Interface (`pig web`)

`pig` includes a native web chat interface matching `pi-web` with workspace management, multi-tab execution, inline session rename/delete, and real-time streaming:

```bash
# Foreground ephemeral server (starts server and opens your default browser)
pig --mode web
# or type /web from inside any interactive terminal session to start and auto-launch browser

# Persistent background daemon (recommended)
pig web start -d              # Start daemon on 127.0.0.1:8088 (or specify --port / --host)
pig web status                # Check status and PID
pig web restart               # Restart daemon
pig web stop                  # Stop daemon gracefully
pig web password <name>       # Set or change an account's password (the first one is the admin)

# macOS: run it as a login service, so it is back after a restart
pig web install               # launchd LaunchAgent (--port / --host as above)
pig web uninstall             # remove it
```

`pig web install` writes `~/Library/LaunchAgents/dev.pigagent.web.plist` and loads it: launchd starts the server when you log in, restarts it if it dies, and runs it in the folder you typed `install` in, with that shell's `PATH` and proxy settings. API keys exported in your shell are not copied into the plist — sign in with `/login` or keep them in `auth.json`. While it is installed, `start`, `stop`, `status` and `restart` go through `launchctl`; `stop` lasts until the next login or `pig web start`, and `pig web install --port N` again changes the port.

Open `http://localhost:8088` in your browser or mobile phone:
- **Login**: the web UI runs a terminal and agents on your machine, so it always asks for a name and a password. The first time, the page asks you to make the admin account (or make it with `pig web password <name>` on the server); a password set before this version is the account `admin`'s. Requests from other websites are refused.
- **Interactive Local PTY Terminals**: Press <code>Ctrl+`</code> or <code>Cmd+`</code> (or click the terminal icon) to slide out a full multi-tab terminal drawer powered by `xterm.js` and a native Unix PTY engine, with full support for `vim`, `nvim`, `htop`, `tmux`, and `nano`. Reload the same browser tab to recover retained local and SSH terminals. On touchscreens, long-press output to select text or tap ⎘ for a snapshot and paste preview. The touch bar provides Esc, Tab, Ctrl, Alt and arrows. Both local and SSH terminals can fill the viewport.
- **SSH Node Workbench & SFTP File Explorer**: Click `🖥️ Nodes` to manage server inventory, open live `~/.ssh/config` aliases with system OpenSSH or verify manually added nodes by SHA-256 fingerprint (OpenSSH 8.5+), switch between SSH terminal tabs on each node, and view/edit remote files via SFTP (up to 512 KiB). If an alias changes, check and disconnect old shells before using the new target. **Disconnect** ends only the selected node’s terminals in this workbench.
- **Auto Browser Launch**: Running `/web` inside an interactive TUI session starts the server and automatically opens your default system browser.
- **Context compaction**: After a completed reply, Web says “Reply complete · compacting context” separately from task activity, including after reconnecting. Summaries keep a short handoff for the next turn, not an archive.
- **Model controls**: On touchscreens, tap a selector under the prompt to open a bottom sheet at the current choice. The same sheet works in forms and settings, including API keys. Providers and models are searchable. Desktop dropdowns stay anchored to the selector.
- **Attachments**: Click 📎 to pick photos and videos or browse all files. On touch devices, choose **Take photo or video** to open the camera if supported.
- **File downloads**: Ask for a file in the chat. The default Web prompt tells the agent to link it directly from the server, without uploading it elsewhere unless asked. Click an attachment such as an APK or ZIP to download it in the current browser or Home Screen app, using its login. Downloads stream at the browser’s pace. Host files support seeking and resuming. Pig Web reads local files in 256 KiB chunks without starting a process per download. Slow filesystem calls can stall other requests. The 4 MiB upload limit applies to each chunk, not the whole file.
- **Session history**: Reopen a conversation to see recent messages first. Scroll up for older ones. Changing the search cancels the previous request. Local JSONL searches reuse unchanged session summaries in memory for up to 60 seconds after the last search. With [SQLite storage](docs/sessions.md#sqlite-history-search), quote a phrase to search current titles and full user and assistant messages. In a saved local SQLite session with memory enabled, `session_search` returns up to eight excerpts from earlier conversations in the same folder and account, favoring different conversations and speakers. After compaction, JSONL and SQLite load older message bodies on demand. JSONL remains the default.
- **Switching apps**: On return, pig Web checks the existing connection. If it gets no reply within 3 seconds in the foreground, it opens a new one. Tapping outside a tool confirmation does not dismiss it. Choose Yes or No, or press Esc for No.
- **Returning from another app**: pig Web reuses a healthy connection. If the connection has closed, it reconnects immediately and keeps your draft and reading position. Recovery within 1.5 seconds shows no warning.
- **Connection diagnostics**: After a reconnect, run `/doctor` before reloading. Its WebSocket section shows the last 12 connection and visibility events from this page.
- **Slash commands**: Type `/help` to see what Web supports. `/reload` refreshes the current conversation without restarting the server. Use `/tree`, `/fork`, `/clone` or `/continue` to revisit work, `/memory` to manage saved memories and `/dream` to ask the model to consolidate them. `/commit` asks before staging or committing.
- **Diagnosing pauses**: Web logs callbacks that take 100 ms or longer. Start with `PIG_STALL_LOG=1 pig web` to lower the threshold to 20 ms.
- **Multiplexed Multi-Tab Execution**: Switch between workspaces and tabs without interrupting active runs; a new conversation can start in any folder you pick from its 📁 chip (recent folders, path completion, or folder browser), and its welcome lists what it loaded — context files, skills, prompt templates, extensions and the active tools — as the terminal does under its header.
- **Native Bilingual Multi-Language Support (中 / EN)**: Click the header `[中 / EN]` button for instant zero-refresh language toggling, auto-adapting to browser language.
- **Translate messages**, as Telegram has it, in the language settings: every answer gets a *Translate* button that shows it in the display language (and *Show original* back), or *Translate entire chats* does it as each answer arrives. Answers already in a *Do not translate* language (the display language unless you pick others) get no button. The session's own model translates, so a translation costs one extra request; questions get the button too; tool output and thinking are left as they are.
- **Claude-style Sidebar**: New session, Search (`⌘K`) and Scheduled at the top; every project's conversations below, grouped by Today / Yesterday / date with their folder beside them; "View all" and Search open one panel over names and contents. Hover (or tap on mobile) to rename (`✏️`) or delete (`🗑️`).
- **Web conversation history**: Search your messages and browse images and videos by sender in Workspace. Click a video’s first-frame thumbnail to play or resume it, change speed, skip ten seconds or switch videos. Chat and Workspace show placeholders until previews load. Resizing local thumbnails uses separate workers so it does not hold up downloads. Open a picture from chat or the grid, swipe or use arrow keys, zoom, download or jump back to the message.
- **Shared Workspace (Web and TUI)**: Extensions publish conversation-local text sections. Use the upper-left and upper-right header chevrons to toggle the Web sidebars, and drag the Workspace divider to resize it. In fullscreen TUI, click or drag the divider, or use `F2` / `Alt+W` to toggle and `Alt+Shift+Left` / `Right` to resize on wide terminals. Install the optional task-plan extension with `pig install git:github.com/owner888/pig-todo`, then use `/todo on` in a conversation. See the [extension contract](https://pigagent.dev/docs/latest/extensions) and [terminal controls](https://pigagent.dev/docs/latest/tui).
- **Scheduled Tasks**: Click Scheduled in the sidebar for the task list (search, filter, sort). Each row shows the next run and latest execution. Click the task name for details, a waiting, running or unread status to open the conversation, or a failure to see the error in history. Choose *New task* → *Create with pig* (a conversation that asks you what, how often and when) or *Set up manually*: a prompt with one or more triggers — hourly, daily, on weekdays, weekly, once, or a custom cron expression — a permission (*Auto* answers a run's confirmations so it never stops for approval; *Manual* waits for you), a model, and under *Advanced* the folder and thinking level. Each task has a conversation of its own, in the sidebar with a clock from the moment the task is saved — clicking it opens the task's page (history, instructions, schedule, permission, Run now and the on/off switch) — and every run carries on in it — so a run sees what the last one found (busy with your own turn when it comes due, it skips that one); a run that has finished puts a blue dot on its conversation until you open it; a run of a *Manual* task that stops on a hook's question waits for your answer and the sidebar shows a dot. Permission edits apply to the next run. A waiting turn keeps its indicator even when later occurrences are skipped. Editing a task while travelling keeps recurring rules in the task’s original timezone; one-time dates are shown in the browser’s local time. Other running servers sharing that home check once a minute for a released schedule lock. A lost or stalled worker gets one automatic replacement for the same verified turn. Tasks run while the web server is up — use `pig web start -d` — and a run missed while the machine slept happens once when it wakes, and a run the daemon was in the middle of when it stopped is carried on at restart only if the conversation records that run’s own prompt; otherwise it is marked failed rather than resent or credited with a previous answer (a tool call it stopped in is run again only if the tool only reads — `read`, `grep`, `find`, `ls`; any other is reported to the model as interrupted, with what it had printed, rather than run twice). Stored in `~/.pig/agent/scheduled-tasks.json`. You can also just ask in a conversation of the page — "every morning at 9, check what changed in owner/repo and tell me whether this checkout needs it": the `schedule` tool (`builtin:schedule`, in the page's conversations only, and only for creating) shows you the task to confirm — in the page, as a card in the conversation with Cancel (Esc) and Schedule (⌘/Ctrl+Enter) — and asks the running `pig web` to save it. Switching tabs or reconnecting brings back any unanswered confirmation.
- **Touchscreen & Mobile Parity**: Responsive layout optimized for smartphones and tablets. On iPad, Safari and the Home Screen app reserve space below the model controls so the hardware keyboard’s floating bar can appear and disappear without moving the conversation or prompt. Even if iPadOS shortens the window, you can scroll to the last session without scrolling the whole page. Root-relative text sizes keep conversation and input text at 16px with the usual browser root, in either orientation, without shrinking prose on narrow screens.
- **Notifications & Web Push**: When an extension such as `pig-notify` calls `systemNotify()` or a scheduled run finishes while you are away, the tab shows `(n) ✓` and a green dot, plays a chime, and (over `localhost` or HTTPS with permission granted) shows a Service Worker notification — or pushes it via Web Push (RFC 8291 / 8292, stored in `~/.pig/agent/web-push.json`) when no page of yours is open or iOS has frozen the tab.
- **File previews**: Click an attachment or local file link to play a video or preview HTML, PDF, text or code, with a fullscreen toggle and a download button. Images open in the fullscreen gallery. Right-click an image to copy it from the browser menu. See the [Web UI docs](https://pigagent.dev/docs/latest/web#12-attachments-and-downloads).
- **Web Packages**: Open **Packages** to check for extension updates on demand. Only packages with a confirmed update get an Update button. See the [Web UI docs](https://pigagent.dev/docs/latest/web).
- **Provider accounts**: `/accounts` opens the common OAuth account manager in the terminal or the Web header's ⋯ menu (Web admins only). Select or remove a named account; add one in the terminal with `/accounts add <provider>`. Stable identities are required, and accounts are never switched automatically.
- **Extension Web Panels**: An extension adds its own panel via `registerWebPanel()`; the page renders it in its own theme and users can move a panel between the header's ⋯ menu and sidebar. Built-in and extension panels share a wider desktop layout. On phones, actions wrap below each title. Local interactive panel actions can open a saved conversation or start a turn in it.

### 3. Non-Interactive CLI & Pipes

```bash
# Print mode: output final answer directly to stdout and exit
pig -p "summarize the architecture of this repo" | pbcopy
pig -p @error.log "what caused this crash?"
git diff | pig -p "review this"            # piped stdin comes first in the message

# Check a provider's credentials without starting a session
pig auth check --provider anthropic

# Explicit OAuth account management (providers with stable account IDs)
pig auth login openai-codex --add-account
pig auth accounts list openai-codex
# Select an exact ID from the list: pig auth accounts select openai-codex <account-id>

# JSON event stream: emit each turn event as a JSON line
pig --mode json -p "explain index.php"

# Long-lived JSON-RPC server over stdio
pig --mode rpc

# Serve this conversation to another agent as an MCP server (one tool: `ask`)
pig --mode mcp                            # Streamable HTTP at http://127.0.0.1:8089/mcp
pig --mode mcp --mcp-host 0.0.0.0 --mcp-port 9000
pig --mode mcp --mcp-stdio                # JSON-RPC lines on stdin/stdout, for a host that spawns it
pig --mode mcp --session <id>             # over an existing conversation (`-c` for the latest)
```

Register it where the other agent reads its MCP servers — for Claude Code,
`claude mcp add --transport http pig http://127.0.0.1:8089/mcp`, or
`claude mcp add pig -- pig --mode mcp --mcp-stdio` — and it gets an `ask` tool whose calls are turns
in one pig conversation, with pig's own tools, hooks and extensions behind it. Asks made while one
is running wait their turn rather than failing. Details: [Serve pig as an MCP Server](https://pigagent.dev/docs/latest/mcp-server).

### 4. A VLESS Inbound for Your Phone (`pig-vless`)

The `pig-vless` package (`pig install git:github.com/owner888/pig-vless`) opens a [VLESS](https://xtls.github.io/en/development/protocols/vless.html) inbound beside the agent, so a phone running Shadowrocket, v2rayNG or sing-box can route through the machine pig is on. TCP or WebSocket (`vless.wsPath`), one UUID, TLS when you give it a certificate, and non-blocking DNS.

```text
/vless start      # open the port (nothing listens until you ask)
/vless status     # configuration, state, and the vless:// link for the phone
/vless stop       # close it; the session ending does this too
/vless restart
```

On a server, with nobody in a session, the same from the shell — `start -d` in the background, as `pig web start -d`:

```bash
pig vless start -d   # pid and log in ~/.pig/agent/vless.pid, vless.log
pig vless status
pig vless stop
```

The first session writes `vless.listen` (`0.0.0.0:10086`) and a generated `vless.uuid` into `settings.json`; add `vless.cert` / `vless.key` (PEM) for TLS, and `vless.wsPath` (e.g. `"/vless"`) for WebSocket. Details: [Proxy a Phone Through pig](https://pigagent.dev/docs/latest/vless).

---

## Built-in Extension Ecosystem

All extensions in `pig` are **100% pure native PHP** with zero external npm or composer dependencies:

| Extension | Namespace / Location | Capabilities |
| :--- | :--- | :--- |
| **`pig-llama`** · `builtin:llama.cpp` | `extensions/pig-llama/` | The `llama.cpp` provider: models from a running `llama-server` router, `/login llama.cpp` for its URL and key, `/llama` to load, unload and download (Hugging Face search) models. |
| **`pig-codemode`** · `builtin:codemode` | `extensions/pig-codemode/` | Fast multi-tool execution in a sandboxed child PHP process (`open_basedir`, `disable_functions`). |
| **`pig-tool-search`** · `builtin:tool-search` | `extensions/pig-tool-search/` | `tool_search`: BM25 over the registered tools with `codemode` or `deferred` exposure that are not active (such as MCP tools), activating the matches. The `toolExposure` setting can defer any tool. |
| **`pig-mcp`** · `builtin:mcp` | `extensions/pig-mcp/` | Model Context Protocol client for stdio & streamable HTTP servers with dynamic OAuth (`mcp.json`). |
| **`pig-schedule`** · `builtin:schedule` | `extensions/pig-schedule/` | The `schedule` tool, in `pig web`'s conversations: scheduled tasks created by asking, each confirmed first, saved by the running `pig web`. pig's own. |

The five marked `builtin:` are **built in**, as pi's are (`schedule` is pig's own): they load from pig itself on every run, after every other extension, and `pig update` does not copy them anywhere. `-builtin:mcp` (or `!builtin:*`) in the `extensions` setting turns one off, a project's `+`/`-` entry decides over yours, `pig config` lists them under *Built-in*, `-e builtin:<name>` loads one under `--no-extensions`, and `--no-mcp` leaves out `mcp`. `codemode`, `tool-search` and `mcp` step aside, with a warning, for another extension that registers one of their tools or commands. A leftover copy of one of them in `~/.pig/agent/extensions` is not loaded — pig says so; delete it.

### What an extension can do

An extension is a PHP file (or a folder with `index.php`) returning `function (ExtensionApi $pig)`. The API tracks pi's `ExtensionAPI`:

| | |
| :--- | :--- |
| **Bring a provider** | `registerProvider(new Provider(id, name, models, api: StreamApi, oauth: OauthFlow, envKeys, resold, apiKeyAuth: ApiKeyAuth, classifiers))` — the models go into the registry, the protocol behind `Api::Extension`, the sign-in (OAuth or an api-key flow) into `/login`. `unregisterProvider()` takes it back. An OAuth provider can opt into core-managed accounts with `managedAccounts: true`; registration then returns a scoped `ProviderAccountAccess`, not `Auth`. |
| **Tools, commands, renderers** | `registerTool()` (upstream `execute(id, params, signal, onUpdate, ctx)` and optional `prepareArguments`; re-register with `hidden` exposure to withdraw), `registerCommand(name, options)`, `registerShortcut(key, options)`, `registerMessageRenderer()`, `registerLocale()`. |
| **Events** | `on('…')` for the session lifecycle, the agent loop, tool calls and results, `context`, and upstream's provider events — `before_provider_request` (replace the payload), `before_provider_headers` (edit the headers in place), `after_provider_response` (status and headers), `provider_stream_event` (each raw stream event) — plus `model_select`, `thinking_level_select`. |
| **Flags** | `registerFlag('name', ['type' => 'boolean'|'string', 'description' => ..., 'default' => ...])` declares `--name`; `getFlag()` reads it from a handler. |
| **The session** | `getSettings()` (detached effective settings snapshot), `isIncognito()`, `artifactsDirectory()`, `$ctx->model`, `setModel()`, `getThinkingLevel()`, `setThinkingLevel()`, `sendUserMessage(content, ['deliverAs' => 'steer'|'followUp', 'expandPromptTemplates' => bool])`, `sendMessage(message, options)`, `setLabel()`, `getCommands()` (command metadata with source), `exec(command, args, options)`, `$ctx->compact(options)`. |
| **The web UI** | `registerWebPanel(id, title, render, action, icon, commands, placement, label)` puts a panel in `pig web`'s sidebar or header (the person can move it): `render` returns blocks (text, lists with buttons, meters, cards, lazy sections) and the page draws them in its own theme; a button's `action` gets a `$ui` that asks the person like `$ctx->ui` (`confirm`, `select`, `input`, `notify`). |
| **Model registry** | `$ctx->modelRegistry` resolves request auth, exposes the current readonly `getProvider()` view, provider status and configuration diagnostics, and offers `stream()`, `streamSimple()`, `complete()`, `classify()` and `generateImages()` without exposing the mutable auth store. |
| **Extension model accounting** | Upstream's `appendUsage(new UsageRecord(kind, provider, model, usage, note))` counts independent model usage in the session and footer, outside LLM context. |
| **Plan usage** | `registerUsage(id, title, fn (ModelRegistry) => UsageReport, status: bool)` reports a subscription's limits — groups of meters, each the fraction left and when it resets — and pig draws them the same way for every extension: `/usage` in the terminal, a footer line with `status: true`, and the Usage panel in `pig web`. |

---

## Unified Logging (`Pig\Logger`)

`pig` includes an enterprise-grade static logger aligned with the `OmniPHP\Logger` standard:

```php
use Pig\Logger;

Logger::info("Session initialized", ['id' => $sessionId]);
Logger::debug("Executing tool call", ['tool' => 'bash']);
Logger::warning("Socket interrupted, scheduling retry...");
Logger::error("API request failed", ['error' => $e->getMessage()]);

// Performance profiling
Logger::time('benchmark');
// ... do work ...
Logger::timeEnd('benchmark');
```

- **5 Standard Levels**: `VERBOSE` (blue), `DEBUG` (cyan), `INFO` (green), `WARNING` (yellow), `ERROR` (red).
- **Environment Controlled**: Filter via `PIG_LOG_LEVEL=debug` or `LOG_LEVEL=info`.
- **Daily Rotation**: Persisted to `~/.pig/agent/logs/pig-YYYY-MM-DD.log` with automatic 5-day retention.
- **TUI Screen Safety**: Automatically mutes console output in TUI raw mode (`Logger::setConsoleOutput(false)`) to protect rendering while keeping disk logs active.

---

## Configuration & Compatibility

`pig` shares configuration and session structures seamlessly with upstream `pi`. The agent directory is `~/.pig/agent`, or `PIG_CODING_AGENT_DIR` when set (pi's `PI_CODING_AGENT_DIR`); environment variables are always the `PIG_*` spelling of pi's `PI_*` ones:

| Path | Purpose |
| :--- | :--- |
| `~/.pig/agent/settings.json` | Global preferences (theme, model, thinking, auto-compact, auto-retry). |
| `~/.pig/agent/auth.json` | Active provider API keys and OAuth tokens (shared with `~/.pi/agent/auth.json`). |
| `auth.json.accounts.json` (beside the resolved auth file) | Inactive core-managed OAuth accounts, private and never renewed until explicitly selected. |
| `~/.pig/agent/models.json` | Read after pi's `~/.pi/agent/models.json`, so providers declared for pi work here too; a provider named in both is taken whole from pig's file. Custom OpenAI-compatible endpoints, local models (llama.cpp, vLLM), and overrides for built-in providers (`modelOverrides`). `apiKey` and headers take `$NAME` / `${NAME}` for an environment variable or `!command` for a command's output; anything else, a bare name included, is the literal value. |
| `~/.pig/agent/mcp.json` | MCP server configurations (stdio & HTTP). |
| `~/.pig/agent/trust.json` | Project resource authorization records. |
| `~/.pig/agent/keybindings.json` | Custom keyboard shortcut mappings. |
| `~/.pig/agent/themes/` | Custom JSON themes directory (built-in `dark`, `light`, `labra`, plus any user-defined theme). |
| `~/.pig/agent/prompts/` | Prompt templates: `review.md` becomes `/review`, with `$1`, `$@`, `${1:-default}` and `${@:2}` filled in. |
| `~/.pig/agent/skills/`, `~/.agents/skills/` | Skills (folders with a `SKILL.md`); a trusted project's `.pig/skills` and `.agents/skills` up to the repository root are read too. |
| `~/.pig/agent/SYSTEM.md`, `APPEND_SYSTEM.md` | Replace or extend the system prompt (a trusted project's `.pig/` copy wins); `--system-prompt` / `--append-system-prompt` do it for one run. |
| `~/.pig/agent/memory/`, `~/.pig/agent/projects/<slug>/memory/` | Persistent file-based memory (global across all projects and per-project, sharing one directory across linked git worktrees); each directory keeps a `MEMORY.md` index (capped at 200 lines / 25 KB) and topic `.md` files. Relevant topic files are prefetched alongside the main request and added after tool calls only when ready (`memory.autoRecall`). Background extraction (`memory.autoExtract`) checks three eligible prompts at a time or recognized preferences, corrections and memory requests immediately. It sends only pending turns, excluding periods when memory or extraction was off. Unfinished batches resume on the same saved branch; cancelling or disabling extraction discards them. Consolidation (`autoDream`, after 24h and 5 sessions, or manual `/dream`) merges duplicates and prunes stale entries. Use `/memory` in the terminal to preview, edit or delete topics, check indexes, toggle automation, review results or cancel work. `/session` breaks down memory token usage and costs. Disable with `memory.enabled: false`, `/settings`, or `PIG_DISABLE_MEMORY=1`. |
| `~/.pig/agent/sessions/` | Saved session logs in standard `.jsonl` format. |

**Schemas.** `settings.json`, `models.json`, `keybindings.json`, `mcp.json` and theme files each have a JSON Schema, published at `https://pigagent.dev/schemas/settings.schema.json` (and `models`, `keybindings`, `mcp`, `theme`): put `"$schema": "https://pigagent.dev/schemas/settings.schema.json"` at the top of a file and an editor completes and checks it. pig ignores `$schema` everywhere else, checks `models.json` and themes against the same schemas when it reads them, and refuses a theme with a key the schema does not name. `mcp.json` keeps a field it does not know, so a mistyped one changes nothing silently; its schema flags it in the editor.

**Prompt cache warming.** While a long tool runs past the provider's cache lifetime (five minutes on Anthropic), pig re-sends the last request with a one-token cap just before the cache entry expires — only when the expected saving is at least $0.05 — so the next request reads the prompt from the cache instead of paying to write it again. Each refresh is in the session file and in `/session`'s cost. `cacheWarming` in the global `settings.json` (or the *Cache warming* row in `/settings`) is `idle` by default (while the agent runs and between runs too, for up to 30 minutes), `streaming` (only while the agent runs) or `off`. An extension can overrule each refresh with the `cache_warming_decision` event. `-p` never warms.

**What the cache cost you.** `notices.cacheMisses: true` adds a line when a prompt that should have been read from the cache was billed again (20,000 tokens or ten cents and up), `notices.cacheWarming` when a refresh warmed it, `notices.compactionCosts` when a compaction or branch summary was billed, and `notices.reasoningDrops` when a provider dropped reasoning from a request; `/session` shows the total re-billed. The older `showCacheMissNotices` still switches all four. Other display settings under pi's names: `quietStartup` (`true` or `header`), `autocompleteMaxVisible`, `doubleEscapeAction` (`tree`, `fork`, `none`), `treeFilterMode`, `markdown.codeBlockIndent`, `terminal.imageWidthCells`, `terminal.showTerminalProgress` (progress in the terminal tab) and `terminal.images` / `trueColor` / `hyperlinks` to override what pig detects.

**Per model, per tool.** `modelThinkingLevels` remembers a thinking level per `provider/id` (also a `/settings` row), `thinkingBudgets` replaces the token budget per level, `enabledModels` is the `--models` scope when none is typed, and `defaultTools` sets the built-in tools (`["read", "bash"]`, or modifiers like `["+grep", "-write"]`; a `-name` also removes a custom tool). `/skill:name args` sends a skill as the message (`enableSkillCommands`). `compaction.modelOverrides` sets the compaction budget per model, `branchSummary.reserveTokens` and `branchSummary.skipPrompt` the branch summary's, and `warnings.anthropicExtraUsage: false` silences the Claude-subscription warning. Compaction starts when the context passes the window less `reserveTokens`, and that is all `reserveTokens` does, so a model with a large window can be compacted early through it: `"compaction": {"modelOverrides": {"google/gemini-3.1-pro-preview": {"reserveTokens": 800000}}}` compacts a 1M-token Gemini at about 200k instead of sending most of a million tokens with every request. pi reads the same key.

**Images, the shell, sessions.** Pictures from `read`, `@file`, a prompt or any tool are fitted inside the provider's limits on the way in (2000×2000, or the model's own), which needs PHP's `gd` extension for anything that has to be shrunk; `images.autoResize: false` sends them as they are and `images.blockImages: true` sends none. `shellCommandPrefix` runs a line before every command (`shopt -s expand_aliases`, say), and `sessionDir`, `PIG_CODING_AGENT_SESSION_DIR` or `--session-dir <dir>` keeps every project's sessions in one directory, and `storage` (`"sqlite:pig.db"`, a `mysql:` DSN, or `{dsn, user, password}` with `$NAME` read from the environment) keeps them in a database instead, for a server. MySQL connections request native prepared statements and disable multi-statement execution. `defaultProjectTrust` (`ask`, `always`, `never`) decides a project nothing has decided about yet (and `-a`/`--approve` or `-na`/`--no-approve` decides for one run without saving anything), `collapseChangelog: true` shows one line after an upgrade instead of the release notes, `steeringMode` / `followUpMode` (`one-at-a-time` or `all`) say how queued messages are handed over, `httpProxy` is the proxy when neither `--proxy` nor the environment names one, and `transport` (`auto`, `websocket`, `websocket-cached`, `sse`) says how ChatGPT's Codex backend is reached — over a WebSocket kept for the session by default, SSE when that fails — with `websocketConnectTimeoutMs` for its handshake. `serviceTier` (`default`, `fast`, `ultrafast`, `priority`, `flex`, also `--service-tier`, `/service-tier`, and the Web speed selector) sets OpenAI Responses and Codex processing speed (`default` omits `service_tier`; other providers ignore it).

**Diagrams, flags, attribution.** A ```mermaid block in a message is drawn as a Unicode diagram (flowcharts, state diagrams with composite states, class, ER and sequence diagrams, pie, mindmap, timeline and gitGraph — a pure-PHP port of the renderer pi uses — plus pig's own journey and kanban; the author's `classDef` colours and `click` links come through); `markdown.mermaid` is `streaming` (the default), `final` or `off`. Every one of pi's short options works: `-t`/`-xt` choose tools, `-nt`/`--no-tools` starts with none at all and `-nbt`/`--no-builtin-tools` without the built-ins, `-ns`, `-np`, `-nc` and `-ne` leave out skills, prompt templates, `AGENTS.md`/`CLAUDE.md` and extensions, and `-n`/`--name` names the session. `--skill`, `--prompt-template` and `--theme` load a file or directory for one run (each repeatable, as `-e` now is, and `-e` still loads under `-ne`); the theme to start on is `--use-theme <name>`, and `--no-themes` looks for none but the built-ins and `--theme`'s. Also from pi: `--provider`, `--system-prompt`, `--append-system-prompt`, `--tui-mode regular|fullscreen`, `--verbose`, `--offline` (no startup network activity, as `PIG_OFFLINE=1`) and `--update-check`. The built-in model lists keep themselves current from pigagent.dev — each provider checked at most every four hours, and a list used only when it is newer than the one pig shipped with; `PIG_MODEL_CATALOG_URL` names another catalog server and `off` turns it off. `bash` commands see the session as `PIG_SESSION_ID`, `PIG_SESSION_FILE`, `PIG_PROVIDER`, `PIG_MODEL` and `PIG_REASONING_LEVEL`, and on Windows a `powershell` tool can be turned on with `--tools` or `defaultTools`. OpenRouter, NVIDIA NIM and OpenCode are told pig is calling them, and pig sends no telemetry anywhere.

### Signing in

`/login` asks how, as pi's does: **Sign in with an account** or **Sign in with an API key** (pi's third, Radius, is not here). The API-key list is every built-in provider (Anthropic, OpenAI, Gemini, DeepSeek, OpenRouter, Groq, Moonshot, Z.AI, …) and every extension's, searchable, each with whether it is configured and from where (`✓ env: OPENAI_API_KEY`, `✓ configured`); the key is kept in `auth.json`. Custom OpenAI-compatible endpoints can be added on the fly via `/login <name>` or `+ Add custom provider...`, which prompts for the base URL and API key and automatically discovers models. `/login <provider>` goes straight to that provider. With no model chosen yet, signing in switches to the provider's default model. Amazon Bedrock, Google Vertex AI and the Cloudflare providers are configured from the environment only.

The account sign-ins — `/login`, or `pig-ai login <provider>` from a shell with no terminal UI — each the way pi does it:

| Provider | How | Notes |
| :--- | :--- | :--- |
| **Anthropic (Claude Pro/Max)** | **Browser** (default): pig listens on `http://localhost:53692/callback`, opens `claude.ai`, and the code comes back by itself. A paste box stays open beside it — if the browser is on another machine, paste the final redirect URL there. **Copy code** (headless): the browser lands on Anthropic's own page showing `code#state`; paste that. | The token goes out as Claude Code's — `claude-cli` user agent, both betas, tool names spelled `Read`/`Bash`/`Edit`/`Write` — because that is the identity Anthropic issued it to. Port 53692 is registered with Anthropic and cannot be changed. |
| **GitHub Copilot** | Device flow: pig shows a code, you type it at `github.com/login/device`, pig polls until it is accepted. Blank at the Enterprise prompt means `github.com`. | Claude's and Grok's models are switched on for the account after signing in. |
| **OpenAI (ChatGPT Plus/Pro)** | **Browser** (default): pig listens on `http://localhost:1455/auth/callback` (on `PIG_OAUTH_CALLBACK_HOST` when set), opens `auth.openai.com`, and the code comes back by itself; a paste box stays open beside it for the redirect URL or the code. When port 1455 is taken (the Codex CLI shares it), the paste box alone finishes the sign-in. **Device code** (headless): pig shows a code to type at `auth.openai.com/codex/device` and polls until it is accepted. | For the `openai-codex` models only — ChatGPT's Codex backend, with the account id read off the token. |
| **OpenAI (ChatGPT subscription)** | Sign in with ChatGPT. **Browser**: pig listens on `http://127.0.0.1:1455/auth/callback`, opens `auth.openai.com`, and the sign-in comes back by itself; a paste box stays open beside it for the final redirect URL, whole. When port 1455 is taken (the Codex CLI shares it), pig says so instead of starting. | For the `openai` models, on the OpenAI API. OpenAI registers a client named `pig` for this installation (`deviceId` in `settings.json`), requests draw on the plan's usage, and ChatGPT's settings list pig, where it can be capped or disconnected. |
| **Kimi Code (subscription)** | Device code: pig shows the `kimi.com` address with the code in it, and polls `auth.kimi.com` until it is approved (`KIMI_CODE_OAUTH_HOST` points it at another host). | For the `kimi-coding` models, in place of `KIMI_API_KEY`. |
| **Google AI Ultra plan** | Browser: pig listens on a free port at `127.0.0.1:<port>/oauth2callback`, with a paste box beside it for the final URL. Offered only with `PIG_GOOGLE_AI_ULTRA_CLIENT_ID` and `PIG_GOOGLE_AI_ULTRA_CLIENT_SECRET` set: Google approves each app's own client, and pig has none approved yet. | For the `google-ai-ultra` models (Gemini 4 Hydrogen, Neon, Carbon, Gemini 3.5 Flash-Lite) on the plan's monthly allowance. |
| **Antigravity** (package) | Browser callback on `localhost:51121/oauth-callback`. The row is there only with the `pig-antigravity` package installed (`pig install git:github.com/owner888/pig-antigravity`) — it is that package's provider, not the core's. | Needs `ANTIGRAVITY_CLIENT_ID` / `ANTIGRAVITY_CLIENT_SECRET` in the environment or `antigravity.clientId` / `antigravity.clientSecret` in `settings.json`; pig does not ship them. |

Tokens are renewed automatically when they expire; the file is the same one pi reads, so a sign-in in either tool is a sign-in in both. `/logout` removes a stored sign-in or API key; environment variables and `models.json` are left as they are.

## What 1.0 Promises

From 1.0, pig follows semantic versioning for these, and only these — a minor release adds to them, only a major release takes away or changes:

- **The extension API**: `ExtensionApi` (`$pig` in an extension) and `ExtensionContext` (`$ctx` in a handler), `ToolDefinition`, the event names with their event classes under `Extensions/Events`, and the `Provider` / `StreamApi` / `OauthFlow` an extension implements. A public method marked `@internal` is the host's, not an extension's.
- **The files in `~/.pig/agent`**: `settings.json`, `models.json`, `keybindings.json` and themes, as their published JSON Schemas describe them; `auth.json`, `mcp.json` and `trust.json`.
- **The session file**: the `.jsonl` format, version 3, which is pi's — a session written by either opens in the other.
- **The RPC protocol** of `--mode rpc` (commands, responses, events) and the JSON lines of `--mode json`.
- **The command line**: flags, subcommands and the `PIG_*` environment variables.

Everything else — the PHP classes behind these, the Web UI's HTTP routes, the TUI components, log lines — is internal and may change in any release.

---

## Packages Architecture

`pig` is organized as clean decoupled namespaces under `packages/`:

- `packages/async/` (`Pig\Async\`): Coroutine runtime, non-blocking TLS Socket, Futures, Deferreds, and a native event loop with a scheduler interface for embedding in other hosts.
- `packages/ai/` (`Pig\Ai\`): Unified LLM protocol adapters (Anthropic, OpenAI Completions, OpenAI Responses, Gemini, Vertex AI, Mistral, Amazon Bedrock ConverseStream — with SigV4 and the AWS credential chain in plain PHP — Azure OpenAI Responses, the ChatGPT Codex backend, and pi's own `pi-messages` protocol), and `Pig\Ai\Extension\` — the `Provider`/`StreamApi`/`OauthFlow` an extension implements to bring a provider of its own.
- `packages/agent-core/` (`Pig\Agent\`): Agent loop, tool lifecycle, and JSON schema validation.
- `packages/tui/` (`Pig\Tui\`): Differential terminal rendering engine, ANSI styling, and key parser.
- `packages/coding-agent/` (`Pig\CodingAgent\`): CLI harness, session tree, auto-compaction, Web daemon, and tools.
- `packages/evals/` (`Pig\Evals\`): Behavioral and documentation-lift evaluation harness (`smoke`, `documentation-audit`, and paired `without_docs` vs `with_docs` suites).

---

## Requirements & Development

- **PHP >= 8.3**
- Required PHP extensions: `ext-json`, `ext-mbstring`, `ext-openssl`, `ext-pcntl`, `ext-pcre`, `ext-pdo`.
- Runs on macOS, Linux and Android (Termux). Native Windows is not supported — its PHP has no `ext-pcntl`, which the terminal UI needs — so on Windows run pig in WSL.
- Optional: `ext-posix` (required for daemonizing `pig web start -d`); `ext-gd`, or ImageMagick where PHP has no GD, to fit large pictures inside the provider's limits — the installer installs ImageMagick when GD is missing.
- External binaries: `stty`. (`fd` and `rg` downloaded automatically into `~/.pig/agent/bin/` if absent).

```bash
# Run unit test suite
vendor/bin/phpunit

# Run syntax lint across all packages
php test/lint.php

# Run live provider validation (requires API keys)
php test/live.php

# Run the agent evals (requires API keys; --host / --docs for packages/evals, or CASE.md under evals/)
php scripts/eval.php
php scripts/eval.php --host --provider anthropic --model claude-opus-5-5
php scripts/eval.php --docs --provider anthropic --model claude-opus-5-5
```

---

## Documentation

Full guides, configuration specifications, and SDK manuals are available on the official website:
- **Documentation**: [https://pigagent.dev/docs](https://pigagent.dev/docs). The same pages ship in `docs/`, which is what pig reads when you ask it about itself ("turn codemode on by default").
- **Model Catalog**: [https://pigagent.dev/models](https://pigagent.dev/models)
- **Extension Packages**: [https://pigagent.dev/packages](https://pigagent.dev/packages)
- **Changelog**: [https://pigagent.dev/changelog](https://pigagent.dev/changelog)

---

## License

MIT © [owner888](https://github.com/owner888)
