# Web UI Interface

In addition to its fast and responsive terminal TUI, `pig` features a modern, lightweight **Web UI mode** built right in.

Whether you prefer a graphical chat workspace in your desktop browser or need remote collaboration from mobile devices and tablets, Web mode provides a native-grade interactive experience.

---

## Key Features

- **No external application server**: Built entirely on native PHP networking protocols (RFC 6455 WebSocket and HTTP/1.1), ready to run out of the box without any third-party application servers or external frameworks.
- **Native Interactive PTY Terminal Drawer**: Zero-C-extension pseudo-terminal engine integrated with `xterm.js`, accessible anytime via <code>Ctrl+`</code> or <code>Cmd+`</code>, supporting full ncurses tools (`vim`, `nvim`, `nano`, `htop`, `tmux`, `less`).
- **SSH Node Workbench & SFTP Remote File Explorer**: Server inventory, SHA-256 host key fingerprint detection and trust prompts, OpenSSH `~/.ssh/config` discovery, remote PTY terminal streaming (`ssh -tt`), and SFTP remote directory browsing / online file editing (up to 512 KiB).
- **Process-Isolated Model (`SessionPool`)**: Every browser conversation tab runs as an isolated `pig --mode rpc` child subprocess. Multi-turn tasks execute concurrently without blocking each other, and single-session failures never affect other tabs.
- **Single Physical WebSocket Multiplexing**: All tabs in the browser share one physical WebSocket connection tagged with `tabId`, avoiding browser 6-socket connection limits and reverse proxy connection storms.
- **Background Daemon Support (`pig web start -d`)**: Detaches cleanly via double-forking and `posix_setsid()`, keeping the web interface accessible even after closing the terminal or logging out of SSH.
- **Responsive & Mobile Ready**: Seamlessly adapts to desktop monitors, tablets, and phones, automatically switching to a native slide-out hamburger drawer on mobile viewports.
- **Native Bilingual Multi-language Support (中 / EN)**: Built-in internationalization architecture with automatic browser language detection and instant zero-refresh language toggling in the top header.
- **Browser controls**: Use supported slash commands, fold thinking blocks and attach images. The browser and terminal have different shortcuts and commands.

---

## Launching the Web UI

`pig` offers two distinct ways to start the Web UI:

### Option 1: Persistent Background Daemon (Recommended)

When you want the Web UI running continuously in the background as a local or remote service that survives terminal closures, use the daemon management commands:

```bash
# 1. Start in the background as a daemon (default port: 8088 on 127.0.0.1)
pig web start -d

# Custom port and host (e.g. for LAN access)
pig web start -d --port=9000 --host=0.0.0.0

# 2. Check running status, PID, port, and active child processes
pig web status

# 3. Gracefully restart the web service
pig web restart -d

# 4. Stop the daemon and terminate all child session processes
pig web stop

# 5. Set or change an account's password (with no account yet, make the admin)
pig web password <name>

# 6. macOS exclusive: Configure as a login service (launchd LaunchAgent)
pig web install               # Write ~/Library/LaunchAgents/dev.pigagent.web.plist and bootstrap
pig web uninstall             # Unload and remove the login service
```

> **Note**: The daemon mode decouples from the controlling terminal via `pcntl_fork()` and `posix_setsid()`. Closing your terminal window or disconnecting SSH will not interrupt the service. `pig web install` takes this further on macOS by registering a launchd login service that restarts if it dies and survives reboots. While installed, `start`, `stop`, `status`, and `restart` automatically route through `launchctl`.

### Authentication & Cross-Origin Protection

Because the Web UI can launch terminals (PTY) and execute commands on your machine, it is protected by default:
- **Accounts**: You log in with a name and a password. On the first visit, while there is no account, the page asks you to make the admin account (or run `pig web password <name>` on the server). A password set before accounts existed becomes the account `admin`'s.
- **Persistent Sessions**: Login sessions last 30 days and survive daemon restarts; a logout button is accessible from the header and mobile menu.
- **Browser protections**: Cross-origin API and WebSocket requests are refused, and the login and workspace pages allow scripts only from this origin and cannot be embedded in frames. The server rechecks open WebSocket sessions on each heartbeat and closes expired or revoked sessions. For remote access, keep the service on loopback behind a private HTTPS tunnel or VPN; do not expose the terminal directly on a public interface.

### Option 2: Interactive Terminal Control & Preview

While working inside an interactive TUI session, you can manage and inspect the Web UI directly from the prompt:

```text
/web [port]                         # Start in foreground and automatically open default browser
/web restart [--port=8088]          # Restart the Web UI server (smooth reload)
/web status                         # Inspect Web UI running status, PID, and port
/web stop                           # Stop the running Web UI server
```

Running `/web` in your terminal automatically launches your default web browser once the port binds, eliminating the need to copy-paste URLs! Background operations (`/web start -d`, `/web status`, `/web restart`) operate quietly in the terminal without opening unwanted browser windows.

**Diagnosing pauses:** `pig web` logs event-loop callbacks taking at least 100 ms, or 500 ms as errors. Start with `PIG_STALL_LOG=1 pig web` to lower the warning threshold to 20 ms; unset it to restore the default. These entries contain source locations, elapsed time, garbage collection time and memory use, not callback arguments or request bodies.

**History and directory requests:** A server accepts up to eight concurrent history, folder picker and terminal completion requests across its tabs. If they are all busy, retry after a second (HTTP 429). History workers have 60 seconds and a 32 MiB response limit; narrow the search or request a smaller page for a very large list. Host directory scans have 15 seconds and a 4 MiB response limit. The SSH folder picker rejects listings over 512 KiB. None of these limits applies to a file download.

---

## Interface Layout & Usage

```
┌──────────────────────────────────────────────────────────┐
│  [+] [Tab 1: Optimize Query (running)] [Tab 2: Fix Bug]    │ ── Multi-session Tab Bar
├────────────────────────────┬─────────────────────────────┤
│ 📁 Workspace Sessions      │  👤 User: Refactor this class│
│                            │                             │
│ 2026-10-04 Initial setup   │  🤖 Assistant: Sure, here...│ ── Chat Transcript
│ 2026-10-04 Fix injection   │                             │
│                            │  🛠️ bash: git status         │
├────────────────────────────┴─────────────────────────────┤
│ [ 📎 Attach ] [ Type your message, press Enter to send.. ] │ ── Prompt Input
└──────────────────────────────────────────────────────────┘
```

### 1. Multi-Tab Concurrency
- Click **`+`** to open a new conversation tab.
- A new conversation's welcome lists what it loaded, as the terminal does under its header: context files (by path), skills, prompt templates, extensions, and the tools active in it. A built-in extension's tool such as `codemode` appears under tools only when it is active.
- Each tab is an independent `pig --mode rpc` child process. Run extensive code generation in Tab 1 while discussing another task in Tab 2 simultaneously.
- Scroll up while a reply is streaming to read earlier messages without following new output. Scroll back to the bottom or click **↓ New messages** to resume following in that tab. A long thinking block stays open if it finishes while you are touching the conversation or reading earlier messages. Click its heading to fold it.
- Click **`×`** on any tab to close the conversation and terminate or reap its idle subprocess.

**Workspace:** The right-hand pane contains **Messages**, **Images**, **Videos** and any sections provided by extensions. It opens by default on wide screens (1280px and up); the chevron in the conversation header's upper-right corner collapses or opens it, and its left edge can be dragged to resize it. On smaller screens the button opens a dismissible drawer. Opening and width are remembered in the browser; sections follow the active conversation, not other tabs. Install the optional [pig-todo](https://github.com/owner888/pig-todo) package and use `/todo on` to enable the conversation's task plan; as the agent updates it, the Todo section shows progress, acceptance criteria and recorded verification evidence.

- **Messages** lists your prompts by date, including image-only messages. Search your text or select a message to jump to it in chat. For a distant jump, **Load newer messages** fills the gap without loading every intermediate tool result first.
- **Images** shows thumbnails for uploads, local pictures in replies and images returned by tools. Filter by sender. Use the download button at the top right of a thumbnail to save the original without opening it. A saved conversation includes the active branch before compaction, not other branches. An unsaved conversation can show only what it still holds. Moved or deleted local files can be unavailable.
- **Videos** shows uploaded videos and local video links in this conversation, newest first. Filter by sender. Click the center of a cover to play, or the download button at the top right to save the video without playing it. The browser extracts the first frame and duration as tiles come into view and caches covers in page memory. If decoding fails or the server cannot serve byte ranges (Docker or SSH), the play button still works without a cover.
- **Video player:** Choose a speed from 0.5× to 2× (default 1×). Double-tap the left or right side of the video, or use **−10** and **+10**, to jump ten seconds. Previous and next follow the filtered grid in Workspace, conversation order in chat, or attachment order in a draft. Unfinished videos resume in the same browser and conversation. The browser remembers up to 64 positions; private tabs keep theirs in memory only. Finishing a video clears its position.
- **Viewer:** Open a picture in chat or the workspace. Swipe left/right, tap a thumbnail or use the arrow keys. Pinch or double-tap to zoom, then drag to pan. To copy the picture, right-click it and choose **Copy Image** in the browser menu. Tap to toggle controls, download the original or return to its message. Swipe down at normal scale or press Esc to close. The grid follows the active filter, newest first; chat follows conversation order.
- **Chat previews** reserve space before images load. As a reply streams, pictures stay in place. A missing file keeps its place with the link text or a file tile.
- While the index loads, the gallery shows placeholders. As tiles approach the viewport, pictures and video covers replace their placeholders in place. Reduced motion keeps the placeholders still. With PHP GD, supported session pictures and local raster files are fitted to 256 pixels on the long edge. Small pictures, unsupported images, remote files, local files over 8 MiB and images over 12 megapixels use the original. No new public file URLs or external image requests are needed.
- Pig Web streams local downloads in the Web process, reading up to 256 KiB per turn. It supports HEAD and single-range requests. Slow filesystem calls can stall other requests. If `SIGALRM` is free, Pig tries to interrupt an operation after three seconds, returning 504 before headers or closing a partial transfer. Not all system calls can be interrupted. Local thumbnail resizing uses separate workers, not the Web event loop. Without `proc_open`, local tiles use the original image.

**Typography:** Text uses root-relative sizes. With the usual 16px browser root, conversation and input text is 16px in both orientations, and code, tool output and Workspace are 14px. Narrow viewports rearrange the layout without shrinking the conversation text. Supported browser font preferences scale the text; this is not a native iOS Dynamic Type setting.

### 2. Session History & Resume
- The chevron in the conversation header's upper-left corner toggles the left sidebar. It lists recent conversations across projects that the current account can see. Select one to resume in its working directory. The newest messages appear first; scroll up for older ones.
- Search checks conversation names and what you and the assistant said. Changing the query or closing Search cancels the previous request. For local JSONL files, one search process keeps descriptions of unchanged files in memory for up to 60 seconds after the last search. It does not write a separate index to disk. Database searches use the account's own view and do not use this cache.

If automatic compaction follows a finished answer, the conversation shows **Reply complete · compacting context**. This is a separate summary request, not another run of the task. The status follows the tab and is restored after a reconnect.

### 3. Folder Selection & Model Configuration
- **Start in Any Directory**: On an unstarted conversation tab, a folder chip appears above the prompt input (e.g. `📁 /path/to/project`). Clicking it opens a picker with previously used folders, an auto-completing path input, and an interactive folder browser. The session launches in that directory.
- **Model & Thinking Level Switching**: The header displays the active model and reasoning level (e.g. `(antigravity) gemini-3.8-flash • medium`). On touch devices, tap a provider, model, thinking level or service tier under the prompt to open a bottom sheet. The current choice is checked and scrolled into view. Tap Search to filter providers or models, tap a row to select it, or tap outside to cancel. The same sheet opens for custom session mode, account runtimes, SSH authentication, and scheduled task thinking levels and weekdays. In API Keys, search providers by name; choosing one updates the form without saving it. Desktop dropdowns remain anchored to their controls. With a model scope set — `enabledModels` in `settings.json`, which `/scoped-models` writes — the dropdown offers only those models, as `/model` in the terminal does: `"enabledModels": ["gpt-6*", "opencode-go/*"]` keeps GPT-6 and newer and every OpenCode Go model, and drops the rest. To drop a few models and keep every other provider's, name only those in `hiddenModels`: `["openai/gpt-[1-5]*", "openai/o*"]`. Switching native models picks the thinking level as the terminal does: the model's `modelThinkingLevels` entry, then `defaultThinkingLevel`, then the level already set. For an external Agent that exposes thinking selection, the model dropdown uses base model IDs and the thinking dropdown uses its live advertised levels. Changing it affects only that Agent, not native model preferences; it is disabled until a session advertises levels and while the Agent is busy. Reopening a model selector reads the child's cached Agent catalogue, including after a first background load or explicit refresh. When an OpenAI Responses or OpenAI Codex model is selected, a **Service Tier** dropdown (`Standard`, `Fast`, `Ultrafast`, `Priority`, `Flex`) appears beside the thinking selector (and `/service-tier` is available in the prompt); it is hidden for other providers.

### 4. Keyboard Shortcuts & Input Experience
- **`Enter`**: With the prompt focused, hardware Enter sends the message. While an input method is composing text, Enter confirms the candidate instead. With no control focused and the terminal closed, Enter focuses the prompt without sending.
- **`Shift+Enter`**: Insert a newline in the multiline input box with dynamic height expansion for composing code or long prompts.
- **On a phone or tablet's on-screen keyboard**: there is no Shift, so `Enter` inserts a newline and the **➔** button sends. With a hardware keyboard (an iPad's Magic Keyboard, say), `Enter` sends as above.
- **iPad Safari and Home Screen app**: Space below the model controls is reserved even before you tap the prompt. The floating hardware keyboard bar appears there without moving the conversation or prompt. The sidebar can use the space beside the bar. If iPadOS reduces the available height, the sidebar fits the shorter window. Scroll the sidebar, not the whole page, to reach the last session. A full on-screen keyboard still shortens the page. If hardware keys stop working in the Home Screen app after switching apps, try opening pig in Safari. Avoid testing with `Enter` while the prompt has focus: it can send your draft.
- **`Command+Enter` (`⌘+Enter`) or `Ctrl+Enter`**: Send, or queue a follow-up if a turn is running. A focused terminal keeps its own keys.
- **Hold `⌘` for Shortcuts HUD**: Similar to Blink Shell / iPadOS, holding the `⌘` (Command) key on its own for ~0.85s fades in a centered frosted-glass shortcut cheat sheet, which disappears the moment `⌘` is released.

### 5. Slash Commands
Type `/` for suggestions or `/help` for commands and keyboard shortcuts. Built-in Web commands run in the page or the conversation's RPC process. The terminal has additional commands: unknown text may be sent to the model.

- `/new`: Open a fresh tab in the current folder, keeping private mode and custom tool and extension choices. The original tab stays open.
- `/continue`: Resume an interrupted run. A finished answer is not repeated.
- `/tree`: Search this conversation's branches. Select an answer to continue from it, or a question to put its text back in the input. The optional summary of the branch you leave uses the model. Other branches remain in the file.
- `/fork` and `/clone`: Switch this tab to a separate conversation, leaving the original in history. Fork starts **before** the selected question and returns it as an unsent draft. Clone copies the current branch through its latest entry. Other browsers watching the same live conversation follow the switch.
- `/memory`: Toggle memory, recall, extraction or auto-dream. Inspect recent activity, cancel background work and discard its pending batch, check indexes, preview global or project topics, edit complete UTF-8 previews (up to 25 KB), or confirm deletion of a topic and its index links. These controls do not send a prompt.
- `/dream`: Ask the model to consolidate persistent memories in a normal, billable turn. Both memory commands are unavailable in private sessions, remote sandboxes and when `PIG_DISABLE_MEMORY=1`.
- `/name [title]`: Show the conversation name or set it. `/session` shows messages, tool calls, tokens and cost.
- `/model [provider/id]` and `/thinking [level]`: Open the corresponding selector, or switch directly with an ID or supported level. `/service-tier [tier]` shows or sets the service tier.
- `/theme [name]`: Open the theme picker or apply a theme to the page.
- `/skills` and `/tools`: Inspect the conversation's loaded skills or tools. `/changelog` shows release notes.
- `/compact [focus]`: Ask the model to summarize the conversation, optionally with a focus. This costs a model call when there is enough to compact.
- `/diff [--staged]`: Inspect the working tree or staged changes. `/commit [message]` shows the folder, file status and message **before** staging all changes and committing. Without a message, pig first sends a diff or status excerpt to the model to draft one. Cancel to leave the index untouched. No push.
- `/export [md|pr]`: Export HTML by default, Markdown with `md`, or a model-written pull request description with `pr`. `/bug [description]` prepares a bug report.

- `/reload`: When the conversation is idle, reload its extensions, tools, skills, prompt templates and context files, then refresh its command list. This does not send a prompt, restart the server or reload other conversations.
- `/system-prompt`: Inspect the prompt, tools and skills for the next request.
- `/doctor`: Run system diagnostics. The WebSocket section shows the last 12 connection and visibility events with local times, even when the agent is unreachable. This history stays in page memory and resets on reload. Code 4001 means pig closed a silent connection after a heartbeat timeout. Code 1006 means the browser received no close frame; it does not identify which end lost the connection.
- `/accounts`: Open **Provider accounts** (also in the header's `⋯` menu). This administrator-only panel lists stable OAuth accounts grouped by model provider, their active state and token expiry. Select or remove a named account explicitly; changes are refused while a tracked Web session is running. It is separate from Web user accounts. Use the terminal or terminal drawer for `/accounts add <provider>` to add an OAuth account; no automatic switching.

### 6. Internationalization & Language Pack Import/Export (Telegram-Style)
Click the **`[中 / EN]`** button in the top-right header to bring up the centered frosted-glass Language Settings modal:
- **Instant Display Language Switching**: Click any language row to toggle between Simplified Chinese (default), English, or imported/extension locales with zero page reload.
- **📤 Export Current Language Pack (.json)**: Download the active language as a flat JSON file, such as `pig-locale-en.json` (186 keys for the built-in `en` dictionary, plus `label`, `author`, `version`, and `exported_at` metadata), to serve as a translation template or offline backup.
- **📥 Import Custom Language Pack (.json)**: Choose or drag-and-drop any Telegram-style JSON file; the frontend validates and persists it to `localStorage`, applying the new language immediately.
- **Extension Integration**: Any language packs registered by pure PHP extensions via `$pig->registerLocale()` are automatically listed with an `[Extension]` badge.

### 7. Interactive Local PTY Terminal Drawer (`WebTerminal`)
Click the top-right **`Terminal`** button or press <code>Ctrl+`</code> (or <code>Cmd+`</code> on macOS) anywhere on the page to slide out a full-featured multi-tab terminal drawer:
- **True Unix PTY Support**: Driven by PHP's native pseudo-terminal engine with non-blocking micro-batching, providing full support for `vim`, `nvim`, `nano`, `htop`, `tmux`, and `less`.
- **Concurrent Terminals**: Click the **`+`** button on the tab bar to open multiple concurrent terminal tabs with individual renaming and closing.
- **Reconnect**: When you return from another app, wake your device or the browser reports going offline, pig Web checks the existing connection in the foreground instead of closing it. After an offline event, terminal input and tool confirmations pause until the connection answers or is replaced. If it responds, your conversations and terminals stay connected. If the socket has already closed or closes during the foreground check, pig Web reconnects immediately and waits 1.5 seconds before showing a warning. A silent socket still gets 3 seconds to respond. The page keeps your draft and restores your reading position as it loads missed messages. A draft left in the input is not sent automatically. Regular checks still run roughly every 15 seconds while the page is visible. If the server has not answered by the next check, the page reconnects even if the browser still reports an open socket. After a network interruption, the terminal reconnects to the same running shell and shows missed output still retained on the server. If the shell has ended, it says so instead of starting another one. The SSH terminal also resumes this way. Input is disabled while reconnecting and is never replayed. After 30 minutes without a browser connection the server closes the abandoned terminal, including any job still attached to it. Keep long jobs in `tmux` if you may be away longer. Hiding the drawer does not disconnect it. The server keeps up to 16 terminals including recent exit history, evicting stopped terminals first.
- **Page reload**: After a reload, reopen the drawer or select the SSH node to see the terminals retained for that browser tab and login. This uses the existing tab identifier in `sessionStorage`, not a saved copy of commands or output. The server replays up to 200 KiB per terminal without starting the process again. An exited terminal shows its status. Closing a tab permanently, restarting `pig web` or logging in again is not a way to resume work. **Signing out ends that login's terminals**, including detached ones.
- **Touch keyboard**: On touchscreens, the active local or SSH terminal shows Esc, Tab, Ctrl, Alt and four arrows. Tap Ctrl or Alt, then a key, e.g. Ctrl followed by C. The modifier clears after one key, on a tab switch or on disconnect. On narrow screens, use the back arrow to return to the node list without closing the shell.
- **Fullscreen and clipboard**: Use ⛶ in a local or SSH terminal to fill the viewport. In SSH, use ⊡ to bring navigation back. On touchscreens, long-press output, adjust the selection handles and choose **Copy**. If the keyboard keeps focus and no selection appears, a long press opens a snapshot instead. Tap ⎘ for a stable copy of the visible lines or a paste preview, especially when output is moving or an app captures the mouse. **Paste into terminal** sends it to that terminal only, without adding Enter. Switching terminals or disconnecting closes the preview. Both direct and preview pastes ask before sending line breaks or control characters that could run commands.
- **Native Terminal Feel**: Automatic copy-on-select, right-click/hotkey paste, and dynamic resize adaptation (`SIGWINCH`). With the drawer open and no control focused, **Enter** restores focus to the active terminal without sending a keystroke to the shell. On a touchscreen, swipe up or down to review shell output.

### 8. SSH Remote Node Workbench & SFTP File Explorer (`NodeWorkbench`)
Click the top-right **`🖥️ Nodes`** button to open the full-featured SSH and SFTP workbench modal:
- **Node Asset Inventory**: Grouped tree view on the left for managing servers, with search, add, edit, and delete capabilities; saved passwords and passphrases are stored separately in `~/.pig/agent/nodes-secrets.json` (mode `0600`, **not encrypted**). Prefer SSH keys or an agent.
- **`~/.ssh/config`**: The workbench lists the Web server user's literal `Host` aliases (including multiple names and top-level `Include` files) in a read-only group. Open the workbench or click **Refresh ~/.ssh/config** to reread it. Wildcards and negated patterns aren't nodes. Select an alias on the terminal tab to connect or return to its shell. No import is needed; older imported copies remain separate manual nodes. Edit the SSH config on the server to add or remove aliases. Refreshing does not restart existing shells.
- **System OpenSSH**: Both terminals and files use the alias, so `User`, `Port`, `IdentityFile`, `ProxyJump` and an agent available to `pig web` work without copying credentials. The destination must already be trusted by OpenSSH. For a new host, independently verify its fingerprint in the local terminal before using the workbench. File access requires noninteractive authentication, disables the remote TTY, forwards and `RemoteCommand`, and checks the effective SSH settings again before saving. If they changed, reopen the file.
- **SSH keepalives**: For a running config alias, the workbench shows the interval and count reported by OpenSSH at launch. These are settings, not a live connection test. They apply to the SSH hop, not the browser socket. Pig never overrides them for aliases. To have OpenSSH disconnect an unresponsive server, set `ServerAliveInterval 15` and `ServerAliveCountMax 3` on separate lines under the relevant `Host` and open a new connection. `ServerAliveInterval 0` disables these probes (OpenSSH's default). Manual nodes use 15 seconds and 3 attempts. Pig does not log back in automatically.
- **Target changes**: The workbench compares effective SSH settings before opening another shell or accessing files. If they differ from a live shell for the same node and login, the old shell stays open and the operation stops. Check active jobs and disconnect those shells before using the new settings. A file or subdirectory selected from an outdated listing also requires a directory refresh. This checks configuration, not changes in DNS behind an unchanged hostname.
- **Manually added nodes (SHA-256)**: Before first use, compare the displayed fingerprint with one obtained independently from the server administrator. The workbench requires OpenSSH 8.5+ (`KnownHostsCommand`) and pins the confirmed public key for terminal and file connections. A failed check or changed key blocks access. For a planned key rotation, verify the new fingerprint independently, then remove and re-add the node.
- **Remote SSH Terminal**: Use **+** to open another SSH tab, select a tab to switch, or **×** to close it. **Disconnect** ends all SSH tabs for the selected node in this workbench. Hiding the workbench or switching nodes keeps running shells alive. The workbench waits for the PTY before accepting input and distinguishes startup, a running process and exit (including SSH status 255). A running process does not prove login succeeded. Swipe on a touchscreen to scroll history.
- **SFTP file explorer and editor**: Browse and edit UTF-8 text up to 512 KiB per file. Directory listings over 512 KiB are refused rather than shown incompletely. Invalid UTF-8 and files containing NUL are refused. The editor preserves leading blank lines and LF or CRLF endings. It asks before discarding changes and requests a browser warning on reload or navigation. Mobile browsers may skip the warning. Drafts are not persisted. Switching nodes clears the old listing. The editor saves only to the original node and stays open if saving fails. It stages the upload beside the file and verifies its length and permissions. Before renaming, it checks the original content with `sha256sum` or `shasum` on the server. A concurrent workbench save or a changed file blocks replacement. Copy your edits before reopening the file to reconcile them. Other applications do not share the workbench lock. This requires a writable parent directory and a regular file without symbolic or hard links. If the connection drops during a save, check the remote file before retrying.

### 9. Scheduled Tasks
Click **`Scheduled`** in the sidebar. Each row shows the next run in your local time and the latest execution separately. Wide views also show the project folder. On phones the time and status sit below the name. Search still matches task instructions.

Click the name for details and use the back button to return to your place. **Reply needed**, **Running** and **View result** open the corresponding conversation when available. **Last run failed** highlights the failed run in history, even if a later occurrence was skipped.

- **Create by asking**: In a Web conversation, `schedule` shows the folder, instructions, schedule and permission for you to confirm once. Use the Scheduled page to edit, pause, run or delete the task. Switching tabs or reconnecting restores a pending question. On the card, choose Schedule (⌘/Ctrl+Enter) or Cancel (Esc). If a dialog appears instead, choose Yes or No; tapping outside does not dismiss it.
- **Dedicated Task Conversations (Claude-style)**: Each scheduled task has its own persistent conversation, appearing in the sidebar with a clock icon the moment it is created. Subsequent runs continue within the same conversation, allowing the model to inspect previous outputs; finished runs display a blue unread dot (cleared upon opening); runs due while you are actively speaking in the conversation are skipped.
- **Flexible Scheduling**: Supports manual-only, hourly, daily, weekdays, weekly, once, or custom 5-field `cron` expressions. New tasks use the browser's timezone. Editing a recurring rule keeps the task's original timezone, even when travelling. One-time dates and the next-run preview are shown in your browser's local time.
- **Run without repeated approval**: Specify the scope at creation: “check and report” does not authorize edits; “fix and test” does. New tasks default to `auto`, which answers confirmation dialogs yes. Choose `ask` to answer them yourself. Each run keeps the permission it started with, even after a restart; edits apply to the next run. An interrupted run from before this was recorded waits for confirmation. Skipped occurrences remain in history without hiding a waiting run in the list or sidebar. A question requiring text or a choice still waits in either mode. Scope is an instruction, not a per-tool permission filter.
- **Service**: Keep `pig web start -d` running. Only the instance holding the schedule lock runs tasks. Other running instances sharing that home check once a minute. When the lock is released, one takes over and reloads the schedule. On macOS, `pig web install` also restarts the service if no other instance is running.
- **Worker recovery**: A scheduled turn gets one automatic replacement if its worker dies, stops answering a health check or goes idle without finishing. A quiet worker is checked about every five minutes. Even if it answers, six hours of awake checks without progress count as a stall. Waiting for your input does not count. Recovery continues from the saved turn, never a fresh prompt. If the turn cannot be verified or the replacement fails, that run fails and the next scheduled occurrence can still run. An interrupted external action may have taken effect; verify it before repeating it.
- **Temporary storage failures**: If the scheduler cannot record a due occurrence, it waits a minute and retries before dispatch. It retries saving a finished result without repeating the task while that server remains up.
- **Sleep Catch-Up Recovery**: Runs missed while the machine slept or the web daemon was stopped execute once upon waking, rather than replaying every missed occurrence. On restart, pig resumes an interrupted run only if its own prompt can be verified in the conversation. Otherwise the run is marked failed, not resent or credited with a previous answer. This includes in-flight runs from before receipts were recorded; saved tasks and future occurrences are unaffected.

---

### 10. Notifications & Push to Your Phone
When a turn finishes, a scheduled run is done or fails, or something waits for your answer, the page lets you know:
- **While you are away from the tab**: the tab title gains a `(n) ✓` mark, the tab gets a dot, and a short chime plays; the mark clears when you come back.
- **System notifications**: allowed the first time you send a message. They need a secure context — `https://` or `localhost`; a plain `http://` LAN address cannot show them. For a phone or another machine, serve pig over HTTPS, e.g. with Tailscale: `tailscale serve --bg 8088`, then open `https://<machine>.<tailnet>.ts.net`.
- **Web Push, even with the page closed or the phone locked**: once notifications are allowed, the browser is also subscribed to its push service. While none of your pages is being looked at, the server sends the notification itself, so it reaches a phone whose page has been frozen or closed; while one is open in front of you, that page says it and nothing is sent twice. Clicking a notification opens its conversation. Pure PHP, no extra service; the key and subscriptions are kept in `~/.pig/agent/web-push.json` (owner-only).
- **iPhone / iPad**: notifications only work in a Home Screen web app (iOS 16.4+). In Safari, choose **Share → Add to Home Screen**, open pig from the Home Screen, and log in there once (it keeps its own cookies). The server must be able to reach `web.push.apple.com`.

---

### 11. Packages

Packages, Provider accounts and extension panels use the same layout. On desktop, panels open up to 960 pixels wide and keep their size while content loads. On narrow screens, swipe the tab bar sideways to see more tabs. List actions wrap below the title.

The **Packages** entry in the header's `⋯` menu (or `/packages` typed in the page) has two tabs. **Installed** lists the packages — name, what each brings (extensions, skills, prompts, themes), its git tag or commit, and a label for project-only packages — with **Install…** and **Remove**. The server checks installed, unpinned packages only when the panel opens or refreshes, not at startup or on a timer. **Update** appears only for a confirmed update, and **Update all** only when there is at least one. Offline mode skips the check. The **Market** tab lists every GitHub repository with the topic `pig-package` — the same list as [pigagent.dev/packages](https://pigagent.dev/packages) — most stars first. Each row shows its name, description when present, star count, and **Install** (or that it is installed). GitHub is asked only when the tab is opened. GitHub answers a few searches a minute without a sign-in; when it says no, the panel says so. The buttons run `pig install`, `pig update` and `pig remove`, so they do exactly what the commands do: **Remove** asks first, then deletes the package's files and takes back what its install wrote to `settings.json` (its `packages` entry, and its extensions' names in `disabledExtensions`). The page itself picks a change up at once — a removed package's panels and usage go, an installed one's appear; new conversations load it, and `/reload` loads it in an open one. With several accounts the panel is the admin's.

---

### 12. Attachments and downloads

Click 📎 beside the prompt. **Photos and videos** lets you select several items, including screen recordings. **Browse files** accepts any file type. On touch devices, expand **Take photo or video** and choose **Take photo** or **Record video**. The browser may open a file picker instead of the camera. Wait for the upload to finish before sending. A video is attached as a file, not converted into images.

Ask for a download in the conversation. The default Web prompt tells the agent to use a link like `[Download](/tmp/out/app.apk)` rather than upload the file elsewhere unless you ask. This is guidance, not a restriction on tools. The link reads the file at that path when clicked, not a saved copy. Keep the file there for as long as you need it.

Downloads stream as the browser reads. For files on the host, browsers can request a single byte range to seek in media or resume a download. If the file may have changed, start again: the server's weak ETag can validate a preview but not an `If-Range` request. Docker and SSH accounts stream the whole file from their own environment. The Web page splits uploads into requests of at most 4 MiB each; this Web request limit is not a file size limit. The separate one-shot `/api/terminal/exec` endpoint stops commands whose combined output exceeds 4 MiB. Interactive terminals stream without that limit.

When pig links to a file it wrote — `[report.pdf](file:///…/report.pdf)`, or an absolute path such as `[chart](/tmp/out/chart.png)` — the link opens the file from the server: a browser can't follow `file://` from a web page, and the page is often open on another machine. Each linked file also gets a card under the answer, the way an attachment is shown: a picture for an image, a tile with the name and folder for anything else. Images open in the fullscreen lightbox. HTML, PDF, text and code open in the file viewer. Use the button beside Close to fill the browser window or return to the dialog. You can download the original file; if your browser does not show the whole PDF in the viewer, use **Open PDF in new tab**. Text and code previews are limited to 4 MiB. Click a video attachment, link or card to play it in the same viewer. Playback depends on browser support for the format and codec. If playback fails, use the download button. Audio links open in a new tab. Other files, including APKs and ZIPs, download directly from the chat. In a Home Screen app, tap the link or card normally: opening it in an external browser may require a separate login. An image written as a Markdown image, `![chart](/tmp/out/chart.png)`, is shown in the text itself instead of as a card; one from the web is a link, not loaded unless you click it. A Docker or SSH account's paths are its own: the file is read where its tools wrote it. HTML and SVG open sandboxed, so their scripts can't act as you on the page. HTML previews show self-contained pages (including inline styling and embedded images), without loading external or adjacent files.

---

## Several Accounts, Docker & SSH

With sessions kept in a database (`"storage": "sqlite:pig.db"` or a `mysql:` DSN, see [Keep sessions in a database](/docs/latest/sessions#keep-sessions-in-a-database)), one `pig web` serves several people:

- **Accounts**: changing permissions, runtime, shared folders or SSH settings ends that account’s current Web terminals and reconnects its pages with the new access. The first account is the admin. The admin adds the others under ⋯ → **Accounts**, and can set an account's password, make it an admin, or remove it.
- **Each to their own**: every account sees and opens only its own conversations, scheduled tasks and terminals — the admin cannot see anybody else's either. Conversations from before accounts are the admin's.
- **The server's things are the admin's**: the API keys (everybody's requests are billed to them), the SSH nodes, and the panels and endpoints extensions add to the page (the Antigravity sign-ins, say).
- **Host, Docker or SSH**: each account runs on the host, as the server's own system user, or — the default for new accounts — in a long-lived Docker container of its own, or (2.0.1) as a system user reached over SSH (below). A Docker account's tools, `!commands`, scheduled runs and web terminal all run in its container, in its own directory (`<workspaces>/<name>-<id>`, mounted at the same path inside). Nothing of its projects' `.pig/` is loaded, and the host's files and keys are out of its reach.
- **Folders of the server** (2.0.1): the admin can give a Docker account folders that are already on the server — ⋯ → **Accounts** → **Folders** on its row, each read-write or read-only. They are mounted in its container at the same path, listed in its folder picker beside its own directory, and it can start conversations, run commands and schedule tasks in them. pig's home (`~/.pig/agent`), the accounts' directories and the system's folders (`/etc`, `/usr`, …) cannot be given. After a change the account's container is made again the next time it is needed, which stops whatever was running in it. Files it writes there belong to the server's own system user. On macOS, Docker Desktop must be allowed to share the folder (Settings → Resources → File sharing).

Build the image once on the server:

```bash
docker build -t pig-sandbox "$(composer global config home)/vendor/pigagent/pig/docker/sandbox"
```

and, optionally, say where things go in `~/.pig/agent/settings.json`:

```json
{
  "storage": "sqlite:pig.db",
  "sandbox": { "image": "pig-sandbox", "workspaces": "/srv/pig", "docker": "docker" }
}
```

pig never pulls or builds the image itself. After rebuilding it, remove an account's container (`docker rm -f pig-<id>`) and its next conversation makes it again from the new image; its files stay in its directory.

> Docker keeps people who share a server apart; it shares the host's kernel, so it is not a defence against somebody determined to break out.

### Extensions for Docker and SSH accounts

An extension runs on the server, as its own system user, whichever account the conversation belongs to — its tools, its commands, the MCP servers `pig-mcp` starts. So the conversations of Docker and SSH accounts load only the extensions listed in `sandbox.extensions` in `~/.pig/agent/settings.json`, by name as in `disabledExtensions`. By default that is `pig-schedule` and `pig-tool-search`, which touch nothing but pig's own things:

```json
{
  "sandbox": { "extensions": ["pig-schedule", "pig-tool-search", "pig-antigravity"] }
}
```

Add one only if you are happy for those accounts to use everything it offers: `pig-antigravity` lets them use the Antigravity models (and its commands), `pig-mcp` the MCP servers running on the server, `pig-codemode` PHP scripts run on the server in a hardened `php`.

### SSH accounts

An SSH account (2.0.1) works as a system user reached over SSH — another user on the same server (`127.0.0.1`), whose own permissions then keep people apart without Docker, or another machine, such as a build or GPU box. Its tools, `!commands`, `/diff`, `AGENTS.md`, folder picker, file previews, uploads, scheduled tasks and web terminal all work there, as that user; its conversations, the models and the API keys stay on the pig server.

Under ⋯ → **Accounts**, set the account to **SSH** and open **Connection**:

- **Host** and **Port**, and the **User** there.
- **Private key path**: a key on the pig server (for example `/home/pig/.ssh/bob_ed25519`). Leave it empty to use the server user's own `~/.ssh` and agent. Put its public key in that user's `~/.ssh/authorized_keys` there.
- **Workspace**: the folder there, by its whole path, that its conversations start in. It is made if it does not exist.

**Save and test** connects and makes the workspace, or says what `ssh` said. pig keeps its own `~/.pig/agent/known_hosts`: a machine's host key is learnt the first time and a changed one is refused after (remove its line there if the machine was reinstalled). One connection per machine is shared, so each file the agent reads does not cost a new handshake.

That side needs a POSIX login shell, `bash`, coreutils, util-linux's `setsid`, and `rg` and `fd` (on Debian/Ubuntu: `apt install ripgrep fd-find && ln -s $(which fdfind) ~/.local/bin/fd`).

---

## Production Deployment & Reverse Proxy (Nginx)

When hosting `pig` on a remote server behind an Nginx reverse proxy with SSL, use this configuration:

```nginx
server {
    listen 443 ssl http2;
    server_name pig.your-domain.com;

    ssl_certificate     /path/to/fullchain.pem;
    ssl_certificate_key /path/to/privkey.pem;

    location / {
        proxy_pass http://127.0.0.1:8088;
        proxy_http_version 1.1;

        # WebSocket upgrade support
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";

        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;

        # Disable buffering for real-time SSE & WebSocket streaming
        proxy_buffering off;
        proxy_read_timeout 86400s;
        proxy_send_timeout 86400s;
    }
}
```
