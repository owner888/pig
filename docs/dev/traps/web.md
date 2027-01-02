# Known traps: pig web

The page, the WebSocket, tabs, login, the terminal drawer, the service. Moved out of `AGENTS.md` (then `CLAUDE.md`) as written — "this file" in the entries below means that file, where they were first written. The index is generated from the headings below.

- [A failed LLM send in Web mode showed no error at all (the error was swallowed)](#a-failed-llm-send-in-web-mode-showed-no-error-at-all-the-error-was-swallowed)
- [Web history replay must not have a second, narrower set of wire rules](#web-history-replay-must-not-have-a-second-narrower-set-of-wire-rules)
- [`PtyManager::input()` / `resize()` on an exited terminal id raised an Undefined array key warning](#ptymanagerinput--resize-on-an-exited-terminal-id-raised-an-undefined-array-key-warning)
- [vim unusable in the Web terminal (no first screen, no response to input, Ctrl+C ignored)](#vim-unusable-in-the-web-terminal-no-first-screen-no-response-to-input-ctrlc-ignored)
- [The web sidebar read two variables nothing declared, and an ES module throws on that](#the-web-sidebar-read-two-variables-nothing-declared-and-an-es-module-throws-on-that)
- [A web string in a loop over tabs called the tab, and a component's `data-i18n` was never applied](#a-web-string-in-a-loop-over-tabs-called-the-tab-and-a-components-data-i18n-was-never-applied)
- [Answering an extension's question in the page never reached the child](#answering-an-extensions-question-in-the-page-never-reached-the-child)
- [The web chat stopped short of the bottom when a new block came in](#the-web-chat-stopped-short-of-the-bottom-when-a-new-block-came-in)
- [The web page jumped on an iPad with a hardware keyboard](#the-web-page-jumped-on-an-ipad-with-a-hardware-keyboard)
- [`pig web` over Tailscale: a long conversation reconnected every few seconds](#pig-web-over-tailscale-a-long-conversation-reconnected-every-few-seconds)
- [A command the server sends itself is answered to its caller, not to the pool](#a-command-the-server-sends-itself-is-answered-to-its-caller-not-to-the-pool)
- [`pig web install` is a launchd LaunchAgent, and the service owns start/stop/status/restart](#pig-web-install-is-a-launchd-launchagent-and-the-service-owns-startstopstatusrestart)
- [A copy button over plain http threw and did nothing](#a-copy-button-over-plain-http-threw-and-did-nothing)
- [Many tabs in the web UI squeezed to nothing instead of scrolling](#many-tabs-in-the-web-ui-squeezed-to-nothing-instead-of-scrolling)
- [A screenshot from the web UI never reached the agent: WebSocket fragments were read as messages](#a-screenshot-from-the-web-ui-never-reached-the-agent-websocket-fragments-were-read-as-messages)
- [The web sidebar follows the window width](#the-web-sidebar-follows-the-window-width)
- [An extension rewrote `Origin` and the login page's own stylesheet was refused](#an-extension-rewrote-origin-and-the-login-pages-own-stylesheet-was-refused)
- [A language pack installed with `pig install` was not in the web page's language list](#a-language-pack-installed-with-pig-install-was-not-in-the-web-pages-language-list)
- [Chrome reached 20 GB of memory on a long `pig web` run with WebSocket reconnects](#chrome-reached-20-gb-of-memory-on-a-long-pig-web-run-with-websocket-reconnects)
- [Non-image files could not be picked or dragged into the web UI](#non-image-files-could-not-be-picked-or-dragged-into-the-web-ui)
- [`pig web restart` reset a `0.0.0.0` daemon back to `127.0.0.1`](#pig-web-restart-reset-a-0000-daemon-back-to-127001)
- [Over a lossy tunnel, `get_messages: no answer in 30s` looped forever](#over-a-lossy-tunnel-get_messages-no-answer-in-30s-looped-forever)
- [A pinch zoom left empty space under the prompt for good](#a-pinch-zoom-left-empty-space-under-the-prompt-for-good)
- [Over HTTPS with multiple devices, background tabs sometimes only chimed or stayed silent](#over-https-with-multiple-devices-background-tabs-sometimes-only-chimed-or-stayed-silent)
- [On macOS Chrome, the second notification for the same session never slid out a banner](#on-macos-chrome-the-second-notification-for-the-same-session-never-slid-out-a-banner)

## A failed LLM send in Web mode showed no error at all (the error was swallowed)

**Phenomenon**:
Every so often a question asked in the Web UI produced no reply: the spinner stopped, the view went back to blank with no red error, and the input had been cleared — the user assumed the request was lost or stuck.

**Cause**:
1. `RpcEvents.php`'s `agent_end` did not extract the failed message's `errorMessage`; the event was `{"type":"agent_end","messages":[...]}` with no top-level `error`, and the front end's `onEvent(evt)` only checked `evt.error`, so a failed turn passed straight through.
2. The streaming `ErrorEvent` in `RpcEvents::delta()` serialized only `stopReason`, not `$event->error->errorMessage`.
3. When `retry_end` reported all retries spent, the front end only hid the banner and refreshed state; it never rendered `evt.error` in the chat.
4. When `RpcMode::prompt()` threw asynchronously, the error response carried no `$id`; the front end's `onRpcEvent()` found no pending promise and dropped it, neither notifying the send nor rendering anything.
5. The front end cleared `promptInput.value` before the connection was ready or when the send failed, destroying the user's text on error.

**Countermeasure**:
1. `RpcEvents::encode(AgentEndEvent)` gained a `lastError` extractor that serializes the failed message's `errorMessage` into `agent_end.error`; the `ErrorEvent` delta includes `error`.
2. The front end's `onEvent(evt)` falls back to `evt.error || lastErrorMessage(evt.messages)`, so a failed `agent_end` always prints a red `msg-error` in the chat.
3. A failed `retry_end` (`!evt.succeeded`) prints the actual retry error.
4. `onRpcEvent` catches failed responses with no id or no match, ends the running state and calls `appendErrorMessage`.
5. `submitMessage` restores `text` and `pendingImages` to the input when the send or the connection fails.

## Web history replay must not have a second, narrower set of wire rules

**Phenomenon**: after the Web UI reopened a session or auto-compacted, several transcript blocks differed from the TUI or were missing outright: compaction summaries kept the old wording and ignored `tokensBefore`; the auto-compaction completion event carried a summary but appended no block; hook messages were not shown at all; historical tool results lost `details.diff`, the truncation notice and the full-output path; a replayed `!command` had no block of its own.

**Cause**: Web had two forks. The back end's `SessionCodec` encoded only the three app messages compaction / branch / bash and skipped `CustomMessage`, so hook messages became `null` on the RPC/Web event chain; the front end's history replay had its own hand-written tool cards and summary/hook HTML, read `result.diff` instead of the real `result.details.diff`, and dropped the tool result's `details`. That is the TUI, the session file, the RPC wire and the Web each answering the same question on their own.

**Rule**: Web replay consumes the full shape of `SessionCodec::encode()`; `ToolExecutionComponent` is the one place that decides how a result is drawn, with no second `formatToolResultBody()` in `app.js`; compaction, branch summaries and hook messages all use the same theme-token block rather than a hard-coded purple or old wording. `compaction_end.result.summary` and the `message_end` that follows may be the same summary, so the front end deduplicates by `role:timestamp`.

**Countermeasure**: `SessionCodec` encodes `CustomMessage` as `role: "custom"`; Web replay wraps a tool result as `{content, details}` for `ToolExecutionComponent`, `edit` prefers `details.diff`, `write` shows what was written, `bashExecution` takes the bash card; compaction / branch / hook use `.compaction-box` + theme tokens, hook messages preview five lines and expand on click; `compaction_end` (any reason) appends `result.summary` and deduplicates against `message_end`; a bash result's full-output path is `details.fullOutputPath`. The regression test generates the JSON from real PHP messages and runs the Web renderer under Node, so the test cannot invent a wire of its own.

## `PtyManager::input()` / `resize()` on an exited terminal id raised an Undefined array key warning

**Phenomenon**:
After a Web terminal had exited or its tab was closed, a late `terminal_resize` / `terminal_input` from xterm.js (a resize listener, or quick repeated clicks) produced
`PHP Warning: Undefined array key "term-..." in PtyManager.php on line 106` on the server.

**Cause**:
The nullsafe operator in `$this->terminals[$id]?->resize()` is only safe when the left side evaluates to `null` or an object; when `$id` is not in the array, evaluating `$this->terminals[$id]` itself raises the undefined-key warning first.

**Countermeasure**:
`($this->terminals[$id] ?? null)?->input($data)` and `($this->terminals[$id] ?? null)?->resize($cols, $rows)` — the null coalescing (`?? null`) reads the element safely, and an exited or unknown terminal is ignored without a warning.

## vim unusable in the Web terminal (no first screen, no response to input, Ctrl+C ignored)
**Symptom**: `vim file` in the terminal drawer of `pig web` left the screen on the command line (or a few scattered blocks); keys pressed afterwards reached vim (`:wq` saved) but nothing repainted; Ctrl+C could not stop `sleep`; bash printed "cannot set terminal process group … no job control" at startup; after `pig web` stopped, a leftover shell still held the port.
**Root cause** (three stacked):
- The vendored `xterm.js` was not the official build but someone's repackaging of 5.5 plus FitAddon into one ES module (exports minified to `D` / `o`). That repackaging broke `requestMode()` (DECRQM, the answer to `CSI ? Ps $ p`), assigning an enum into an undeclared `i`; the module is strict mode, so the first mode query threw a ReferenceError inside the parser and the rest of that write was lost. vim queries a mode on startup (`?12$p`, cursor blink), so the first screen and every later repaint vanished. Official 5.5.0 and 6.0.0 have no such code; it is now the official 6.0.0.
- pty output was sent as JSON text frames, and `json_encode()` returns false for the whole frame on any non-UTF-8 byte (`(string) false` is an empty frame). A pty is a byte stream: a read can split `你` in half, and vim's startup probing writes bytes that are not characters — the whole frame, vim's first screen included, disappeared.
- `proc_open` only pointed fds 0–2 at the pty; the child stayed in pig's session with no controlling terminal: ^C/^Z were plain bytes, resize sent no SIGWINCH, bash had no job control, `/dev/tty` either did not exist (daemon) or was the terminal that started `pig web`; closing the master sent no SIGHUP, and an interactive bash ignores SIGTERM. Worse, PHP's `proc_open` leaked the original master/slave fds from `openpty()` to the child (closing only its dup), along with the server's sockets that had no CLOEXEC: the shell held the master itself, so closing the terminal never produced a hangup and the shell kept the listening port after `pig web` stopped; the old `PtyTest` running to its full 300s timeout was the same thing (a leftover shell holding phpunit's output pipe). And on Linux, reading the master after the shell exits is EIO (`fread` returns false); the old code only recognized EOF, so the watcher spun at 100% CPU and never reported exit.
**Trap rules**:
- The shell is always started through `PtyProcess::launcher()` (setsid → open the slave to acquire the controlling terminal → `stty` the initial size → exec); do not go back to running `proc_open($shell)` directly. When it cannot create a session it says so on the terminal's first line, not silently.
- Terminal output sent to the browser must be complete UTF-8: `flushOutput()` holds back an unfinished tail and `mb_scrub`s to U+FFFD; `Websocket::encode()` uses `JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR` — no more empty frames.
- Reading the master, `false` and EOF both mean the end, and both `cleanup()`.
- The initial size is set on the slave by the launcher, which reports the slave name on fd 3 (it is the only process that knows fd 0 is already the slave; looking at `/proc/$pid/fd/0` / `lsof` from the parent right after fork may show the server's own terminal, and `stty` would resize the user's own window). A resize arriving before the report is remembered and applied again once it arrives, or the launcher's initial `stty` overwrites it.
- Before exec'ing the shell the launcher must close every inherited fd other than 0–2 (PHP cannot close raw fd numbers, so it goes through `/bin/bash -c 'exec N<&- …; exec "$0" "$@"'`; POSIX sh only knows up to 9).
- The xterm files under `vendor/` are copied verbatim from the official npm packages (`@xterm/xterm`'s `lib/xterm.mjs`, `css/xterm.css`, `@xterm/addon-fit`'s `lib/addon-fit.mjs`), never edited or repackaged; an upgrade swaps the files and updates the sha256 in `VendoredXtermTest`.
- Run `PtyProcessTest` (^C, foreground process group, initial size, half a character, invalid bytes, inherited fds, EIO exit) and `PtyTest` before touching the pty.

## The web sidebar read two variables nothing declared, and an ES module throws on that

**Symptom**: in `pig --mode web`, opening the sidebar showed nothing, "+ New Session" did nothing,
and every `agent_end` stopped half way through its handler — no error anywhere but the browser console.

**Cause**: `app.js` is `<script type="module">`, which is strict mode, and `currentView` /
`selectedWorkspace` were assigned and read but never declared: every read was a `ReferenceError`.
`node --check` passes it — an undeclared name is a runtime error, not a syntax one.

**Rule**: after touching `assets/js`, grep each new bare name for its `let`/`const`/`function`; the
sidebar is now `refreshSidebar()` with no view state at all.

## A web string in a loop over tabs called the tab, and a component's `data-i18n` was never applied

**Symptom**: the tab bar and the terminal's tab list drew nothing (`TypeError: t is not a function`);
the SSH node workbench showed Chinese in an English page.

**Cause**: `for (const t of tabs)` shadows the imported `t()`, so a `t("close_tab")` inside the loop
calls a tab. And `applyI18n()` runs once at startup, before `NodeWorkbench` builds its markup, so its
`data-i18n` elements kept their Chinese defaults.

**Rule**: inside a loop or callback whose variable is `t`, translate with `__t()`; a component that
builds `data-i18n` markup calls `applyI18n(itsElement)` after appending it. `WebI18nTest` checks
that every key used is in both languages — not shadowing, which only the browser shows.

## Answering an extension's question in the page never reached the child

**Symptom**: in `pig --mode web`, a hook's or tool's `confirm` / `input` / `editor` dialog closed on
Yes, and the tool stayed "Running…" for good — first seen as a `schedule` create that never saved.

**Cause**: `replyTo()` sent the answer with `tab?.send(…)`, and `Tab` has no `send` (it has `rpc()`)
since the move to ES modules: the click closed the dialog, then threw `TypeError`, and nothing was
sent. `tab.rpc()` would not do either — it puts its own id on the command, and the answer's id must be
the question's.

**Rule**: an `extension_ui_response` goes out as
`network.send({ type: "rpc_command", tabId, command: { type: "extension_ui_response", id: <question id>, … } })`.
After touching a dialog, answer one in a browser (the fake agent's `ask:` prompt) — no PHP test covers the page's side.

## The web chat stopped short of the bottom when a new block came in

**Symptom**: in `pig --mode web`, a new block (a tool card, a long reply, an image) often left the
view some way above the bottom, and it stayed there for the rest of the turn.

**Cause**: `.chat-scroll` had `scroll-behavior: smooth`, so `scrollTop = scrollHeight` became an
animation, and the tab's scroll listener read its first frames — more than 80px from the bottom — as
the user scrolling up and set `userScrolledUp`, which every later scroll then obeyed. Blocks that grow
after they are added (an image decoding) had no scroll at all.

**Rule**: no `scroll-behavior` on the chat scroller; only a scroll that moves up sets
`userScrolledUp`, and each tab's `ResizeObserver` on its blocks follows growth.

## The web page jumped on an iPad with a hardware keyboard

**Symptom**: on iPad Safari with a keyboard attached, focusing the prompt lifted it (later: jolted
the whole page up and back), and typing shook the page.

**Cause**: the floating input bar is ~68px. `viewport.js` shrank the page to `visualViewport.height`
for it, which is the lift. With the page at full height instead, Safari still panned: it keeps a
focused field **40px** clear of what covers the screen, and for one frame as the bar comes up it
reports `innerHeight` shrunk to the visible height with the visible part panned by the bar
(`inner=770 vv=770@68`, then `inner=838 vv=770@0`). That pan is not `scrollY`, so `scrollTo` cannot
undo it and a compensating transform arrives a frame late. Found with a temporary `?vvdebug` overlay
logging `innerHeight`, `visualViewport` height/offset, `scrollY` and the prompt's bottom per event
and per frame, then `?lift=N` until it stopped (55 panned, 56 did not: prompt bottom 730, visible 770).

**Rule**: the selectors row sits under the prompt. In Safari estimate keyboard coverage as
`max(innerHeight - vv.height, vv.offsetTop)`; below `KEYBOARD` (150), CSS keeps the full window
height (see the [Home Screen case](#the-ipad-home-screen-layout-must-not-change-on-focus)). The prompt is raised
(`--bar-lift`) until its bottom is `MARGIN` (40) above the visible bottom. Keep that lift across
blur in the same window, not in browser storage. Do not lower `MARGIN`. When an on-screen keyboard *is* up
(`covered >= KEYBOARD`), a portrait phone's visual viewport can stay panned down by the keyboard's
height (`vv.offsetTop > 0`, because the shrunk page's prompt still lies inside `[vv.offsetTop, full]`
and `scrollTo(0, 0)` cannot undo `vv.offsetTop` — leaving `.top-header` off the top of the screen
and an extra keyboard height of empty background above the keyboard): `<meta name="viewport">` sets
`interactive-widget=resizes-content` so Chromium resizes the layout viewport itself (the iPad
Home Screen app switches to `resizes-visual` for the hardware keyboard bar), and
`viewport.js` sets `--app-offset` (`top: var(--app-offset, 0px)` on `body`) to `vv.offsetTop` while
`keyboard` is true so `body` aligns with `[vv.offsetTop, vv.offsetTop + vv.height]`.

## `pig web` over Tailscale: a long conversation reconnected every few seconds

**Symptom**: a page on another machine (`http://100.x.x.x:8088`) with a long conversation open
reconnected its WebSocket every ~5 s for good; small conversations were fine. Along the way:
`get_messages: no answer in 30s`, `Future::await() must be called inside a coroutine`, and once
`Allowed memory size exhausted` in `TcpConnection::sendRaw()`.

**Cause**: macOS answers a `send()` a tunnel interface (`utun`) cannot queue yet with `ENOBUFS`
(errno 55). PHP counts only `EAGAIN` as "try again", so `fwrite()` returned false and
`TcpConnection` closed the socket — whenever megabytes went out, i.e. every load of a long
conversation, which the page asked for again on reconnect. The other errors were knock-ons: the
reconnects piled `get_messages` answers up (the OOM), and `RpcClient::relay()` waited for a full
child pipe outside a fiber (the await error). Three wrong guesses (send-buffer limit, memory,
payload size) came first; the session file was only 7.7 MB.

**Rule**: in `TcpConnection::flush()`, `ENOBUFS` (55 macOS, 105 Linux) is a full queue — retry
after `NO_BUFFER_RETRY` — and writes go out `WRITE_CHUNK` at a time. A close the server chooses
logs its reason (`[web] closing a connection: …`): read that before guessing at a reconnect loop.
`RpcClient::write()` queues and never awaits.

The log then showed the next one: `send buffer past 160 MB`, and an OOM in `RpcClient::flush()`
copying a 230 MB queue. A running command reported its whole tail (`Run::$onUpdate`, ≤50 KB) on
every read — megabytes a second for a build log. Updates are at most `Run::UPDATE_EVERY` apart (the
last always sent), a page that is behind is sent only the newest update per running command
(`HttpServer::$held`, flushed on `TcpConnection::onDrain()`), background tabs load their history
when opened, both write queues drain from an offset (a `substr()` of the rest after each small
write is quadratic), and the limits (8/32 MB to a page, 8 MB to a child) are brakes, not room.
Any queue that can grow without bound gets a limit and an offset, not a copy — and the producer
gets slowed or coalesced, not the limit raised.

## A command the server sends itself is answered to its caller, not to the pool

**Symptom**: a scheduled run's conversation opened from the page started a *second* child, and a
hook's question the run was parked on was never shown.

**Cause**: `SessionPool::observe()` learns a child's session file from a `get_state` response, but
`RpcClient::readOut()` hands a response to the `send()` waiting on its id and **not** to the event
listeners. A browser's `get_state` is relayed and reaches `observe()`; one the server sends with
`RpcClient::getState()` never does, so the child was never registered under its file.

**Rule**: whoever sends a command through `RpcClient::send()` and learns the session file says so
with `SessionPool::remember()`.

```php
$file = $client->getState()['sessionFile'] ?? null;
if (is_string($file) && $file !== '') { $this->pool->remember($managed, $file); }
```

Regression test: `WebModeTest::testAQuestionAScheduledRunAskedIsAskedAgainOfWhoeverOpensIt`.

## `pig web install` is a launchd LaunchAgent, and the service owns start/stop/status/restart

macOS only; the developer asked for the web UI to come back after a restart. `WebDaemon::install()`
writes `~/Library/LaunchAgents/dev.pigagent.web.plist` and runs `launchctl bootstrap gui/<uid>`;
`uninstall` is `bootout` and deleting the plist. Other systems are refused by name.

- **launchd runs `php pig --mode web … --no-browser` (`serverArgv()`), never `pig web start -d`.**
  launchd is the supervisor and `KeepAlive` restarts a job that exits; a double-forked daemon looks
  to it like a job that exited at once. `--no-browser` because `--mode web` opens a tab by default,
  which under launchd is a tab at every login and every restart.
- **The plist is a snapshot of the installing shell**: absolute `PHP_BINARY` and `pig`, `PATH`,
  the proxy variables pig reads, `PIG_CODING_AGENT_DIR` (always written, so the log, settings and
  web password are this command's), and `WorkingDirectory` = the cwd. launchd's own job has
  `PATH=/usr/bin:/bin:/usr/sbin:/sbin`, no proxy and `/`. **Provider keys are never copied**: a
  plist is world-readable; keys belong in `auth.json`.
- **While installed (`isInstalled()`: macOS and the plist exists), `start|stop|status|restart`
  ask launchctl**, because a launchd job has no pid file and a SIGTERM is a crash `KeepAlive`
  undoes. `stop` = `bootout` (holds until next login or `start`), `start` = `bootstrap` or
  `kickstart`, `restart` = `kickstart -k`, `status` reads `pid = N` from `launchctl print`. A
  `--port`/`--host` for one start is refused; `install` again changes them (it boots the old job
  out before rewriting the plist). A plist launchd refused is deleted again.
- **Tests never reach the machine's launchd or LaunchAgents**: every `WebDaemon` in
  `WebDaemonTest` gets its own LaunchAgents directory and a launchctl stand-in (`Launchd`), the
  plain helper's throwing if called — otherwise the suite's `stop` test would boot out a service
  installed on the Mac running it.

Regression tests: the service cases in `WebDaemonTest`.

## A copy button over plain http threw and did nothing

**Symptom**: the 📋 on a tool card (and a code block's Copy, the terminal drawer's folder badge) in
`pig web` did nothing when the page was opened from another machine — `http://<lan-ip>:8088`, a
Tailscale address.

**Cause**: `navigator.clipboard` exists only in a secure context (https, localhost). Over plain
http it is `undefined`, so `navigator.clipboard.writeText()` threw a `TypeError` inside a click
handler and nothing was shown. The session-file badge already had a fallback; these did not.

**Rule**: copy only through `copyText()` in `assets/js/utils.js` — the clipboard API in a secure
context, the selection and `execCommand('copy')` elsewhere, a rejection (shown as ✗) when the
browser refuses both. Read a card's text with `textContent`: a collapsed card's body is not
rendered.

Regression test: `WebModeTest::testTheCopyButtonsCopyWhereThereIsNoClipboardApi`.

## Many tabs in the web UI squeezed to nothing instead of scrolling

**Symptom**: with a dozen conversations open, every tab in the strip was an ellipsis with its ×
hidden, and the earlier ones could not be closed.

**Cause**: `.session-tabs` had `overflow-x: auto`, but the tabs were flex items free to shrink
(`min-width: 0`), so the strip never overflowed — the tabs shrank instead.

**Rule**: tabs are `flex: 0 0 auto` and the strip scrolls; `+` is `position: sticky` at the right.
`renderTabs()` empties the strip, so it carries `scrollLeft` over and reveals the active tab only
when the active tab changed — the strip is redrawn at every turn's start and end, and someone who
scrolled left to close an old tab must not be thrown back. A vertical wheel over the strip scrolls
it sideways. On a touch screen (`hover: none`) every tab shows its ×.

Verified in headless Chromium (see the CHANGELOG entry); no PHPUnit case — layout needs a browser.

## A screenshot from the web UI never reached the agent: WebSocket fragments were read as messages

**Symptom**: sending an image from `pig web` ended in `prompt: no answer in 30s`, or the page's
connection dropped; text-only prompts worked.

**Cause**: Chrome sends a message over about 128 KB as several frames — the first with its opcode
and FIN unset, then continuation frames (opcode 0), the last with FIN set. `Websocket::decode()`
ignored FIN and handed each frame on as a message, so the server read three pieces of broken JSON
and the prompt never reached the child. Measured: a 150 KB prompt arrived as frames of 130,500,
522 and 21,118 bytes.

**Rule**: `decode()` keeps the message in `TcpConnection::$websocketDataBuffer` (Workerman's name)
until a frame with FIN arrives; control frames may come between fragments; a continuation with
nothing to continue, or a new data frame mid-message, closes the connection (RFC 6455 §5.4).
Unmasking is one string XOR, not a byte loop. A large-message test drives `onReadable()` with
masked client frames as a browser sends them, not only `decode()` on one frame.

**Keep the test's first frame over 65,535 bytes.** It was once shrunk to 2 KB frames during a
release; every frame then fit the 16-bit length form, and breaking the 64-bit branch — the one
Chrome's 130,500-byte frame takes — left the test green. Smaller is not "the same test, faster".
Stream the frames non-blocking and pump `onReadable()` in the same loop: Unix domain sockets on
macOS default to an 8 KB send buffer, so a single blocking `fwrite()` of 70+ KB deadlocks waiting
for the server on the same thread to read.

Regression tests: `WebsocketProtocolTest::testAMessageSplitAcrossFramesArrivesWholeAndOnce`,
`testAContinuationWithNothingToContinueClosesTheConnection`.

## The web sidebar follows the window width

Open at ≥ 1024 px (MacBook, iPad landscape), closed below (phone, iPad portrait, where the
sidebar would cover or squeeze the chat). `sidebarFollowsWidth()` runs at `boot()` and on the
`matchMedia` change, so only crossing the width moves it; a toggle in between stays. It is called
from `boot()` and not where it is defined, because `refreshSidebar()` reads `let sidebarSeq`
further down the file and calling it earlier is a temporal-dead-zone `ReferenceError`.

## An extension rewrote `Origin` and the login page's own stylesheet was refused

**Symptom**: `/web` opened an unstyled login page; `theme.css`, `style.css`, `login.js` and
`favicon.svg` were 403 with `Requests from another site are refused.`

**Cause**: a browser extension set `Origin: http://127.0.0.1` — port gone — on every request,
including a stylesheet Chrome sends with no `Origin` at all (`Sec-Fetch-Mode: no-cors`,
`Sec-Fetch-Site: same-origin`). `SameOriginMiddleware` compared that `Origin` with
`Host: 127.0.0.1:8088` and refused it. Not an install problem: the same page was fine in a browser
without the extension.

**Rule**: `SameOriginMiddleware::allowed()` asks `Sec-Fetch-Site` first — the browser's verdict, which
a page cannot set: `same-origin` and `none` pass, `same-site` and `cross-site` are refused (another
port on 127.0.0.1 is same-site and cross-origin). Only without the header does it compare `Origin`
with `Host`. Debug a 403 there from the request headers, not the response.

Regression tests: `SameOriginMiddlewareTest`, and the two `theme.css` requests in
`WebModeTest::testNothingButTheLoginPageWithoutLoggingIn`.

## A language pack installed with `pig install` was not in the web page's language list

**Symptom**: `pig install git:…/pig-locale-th` succeeded and `pig list` showed its extension, but
**⋯ → Language** in the web UI did not offer Thai; `/api/locales` answered `{}`.

**Cause**: the web shell (`HttpServer::start()`) loaded `settings.extensions` and
`~/.pig/agent/extensions/` only, and `/api/locales` is the shell's endpoint. A package's
extensions were loaded by the children (`CodingAgent` passes `packageExtensions` to
`ExtensionLoader::load()`), where `registerLocale()` filled a registry nobody served.

**Rule**: the shell loads what a child loads. Anything an extension registers *for the page*
(a locale, an HTTP route, a provider for `/api/models`) must come from the shell's own
`ExtensionLoader::load()` call, so a new way of bringing extensions in goes there too.

## Chrome reached 20 GB of memory on a long `pig web` run with WebSocket reconnects

**Symptom**: leaving `pig web` open in Chrome over a long session with occasional network drops or
sleep/wake reconnections grew the Chrome renderer to ~20 GB of RAM.

**Cause** (four stacked):
1. `pigUnreachable()` scheduled a 3 s `setTimeout` with no deduplication and `pigReachable()` never
   cleared it. When a WebSocket drop rejected `loadMessages()` and `refreshState()`, `refreshState()`
   also fell through to `loadCommands()` while `this.bound === false`: all three called
   `pigUnreachable()`, and every 3 s each timer called `refreshState()` + `loadMessages()`, which
   failed 3 times again — a $3^N$ timer and RPC storm that flooded the socket with `get_messages`
   calls as soon as it reconnected, tripping `HARD_SEND_BUFFER` (32 MB) and repeating.
2. `onBound()` and `catchUpNow()` called `loadMessages()` before `refreshState()`, and `loadMessages()`
   on `LIVE_CAP` never refreshed state when `this.sessionFile` was still `null` on a tab started in
   this browser session, so `imageRefs()` sent `{}` instead of `{ images: "refs" }` and fetched 180
   messages with inline base64 screenshots.
3. `renderMessages()` and `backfill()` set `scrollTop = scrollHeight` on a shorter redrawn DOM without
   updating `tab.lastScrollTop`, so the next scroll event saw `top < this.lastScrollTop`, set
   `tab.userScrolledUp = true`, and permanently disabled `LIVE_CAP` (300 messages).
4. `ToolExecutionComponent.finish()` kept `this.result` (including inline base64 images), `this.rawOutput`,
   `this.args` and `dataset.args`, finished cards stayed in `tab.toolCards`, and a second leftover
   `Tab.close()` method shadowed the one that sent `detach_session`.

**Rule**: `pigUnreachable()` holds at most one timer (`unreachableTimer`), cleared by `pigReachable()`,
and a tab whose socket is not bound (`!this.bound`) leaves reconnects to `network.js`. `refreshState()`
runs before `loadMessages()` on bind/catch-up (and inside `loadMessages()` when an active conversation
has no `sessionFile` yet) so `images: "refs"` is always used. Every programmatic `scrollTop` change
updates `tab.lastScrollTop`. `ToolExecutionComponent.finish()` clears `result`, `rawOutput`, `args` and
`dataset.args`, and removes the finished card from `tab.toolCards`.

Regression test: `WebMessageBlocksTest::testUnreachableRetriesDoNotMultiplyAndClosingATabDetachesIt`.

## Non-image files could not be picked or dragged into the web UI

**Symptom**: clicking `📎` in `pig web` greyed out every non-image file in the macOS file dialog
(`.apk`, `.md`, `.zip`, `.csv`, `.ips`, `.json`), and dragging a non-image file into the browser
window did nothing.

**Cause**: `#file-input` in `index.html` had `accept="image/*"`, `handleFiles()` skipped anything
whose MIME did not start with `image/`, and `dragover`/`drop` registered in bubble phase without
`dropEffect = "copy"`.

**Rule**: `#file-input` has no `accept` filter, `dragover`/`drop` run in capture phase, raster
images (`png`, `jpeg`, `gif`, `webp`) join `pendingImages`, and any other file is staged in chunks
through `POST /api/upload` into `sys_get_temp_dir()/pig-upload-<id>/<filename>` and its path
inserted into `#prompt-input` (quoted in `!` commands, as `Editor::pasteFromClipboard()` does).

Regression tests: `WebModeTest::testUploadedFilesAreStagedUnderTheirSafeFilenameAndSupportChunkedAppend`,
`WebMessageBlocksTest::testAnyFileCanBePickedOrDroppedAndNonImagesInsertTheirStagedPath`.

## `pig web restart` reset a `0.0.0.0` daemon back to `127.0.0.1`

**Symptom**: a daemon started with `pig web start -d --host 0.0.0.0` came back on
`http://127.0.0.1:8088` after `pig web restart`.

**Cause**: `web.pid` recorded only the pid, and `WebDaemon::restart()` called `stop()` and then
`start($args)` with no record of the running daemon's host or port, falling back to
`DEFAULT_HOST` (`127.0.0.1`) and `DEFAULT_PORT` (`8088`).

**Rule**: `daemonise()` writes `"{$pid}\n{$host}\n{$port}\n"` to `web.pid` (`runningAddress()`
reads lines 2–3, or falls back to the startup banner in `web.log` for older pid files); `status()`
includes the address, and `restart()` prepends the running daemon's `--host` and `--port` before
`$args` so explicit flags override them and a plain `pig web restart` keeps them.

Regression test: `WebDaemonTest::testRestartKeepsTheRunningDaemonsHostAndPortUnlessOverridden`.

## Over a lossy tunnel, `get_messages: no answer in 30s` looped forever

**Symptom**: opening `pig web` over a high-loss Tailscale link (~25% packet loss, ~20 KB/s TCP
goodput) showed `Cannot reach pig: the conversation: get_messages: no answer in 30s — reconnecting…`
and never recovered, while the server logged `closing a connection: the peer has read nothing for 15 s`.

**Cause** (three stacked):
1. `Websocket` had no `permessage-deflate` (RFC 7692) and `RpcMode::imagesAsRefs()` kept opaque
   high-entropy provider signatures (`thoughtSignature`, `thinkingSignature`, `textSignature`) in the
   history payload. `FIRST_LOAD = 180` sent 485–868 KB of uncompressed JSON on initial tab open,
   taking >30 s over a 20 KB/s link.
2. When `get_state` timed out first, `pigUnreachable()` fired 3 s later and called `loadMessages()`
   again while the first `get_messages` was still streaming over the socket, queuing a second 868 KB
   response behind the first and guaranteeing every subsequent call timed out.
3. Neither `refreshState()` nor `loadMessages()` called `pigReachable()` on completion, so the error
   banner stayed up even after the RPC eventually arrived.

**Rule**: `Websocket` negotiates `permessage-deflate; server_no_context_takeover; client_no_context_takeover`
(RFC 7692) and compresses/decompresses with `deflate_init(ZLIB_ENCODING_RAW)` + `deflate_add(..., ZLIB_SYNC_FLUSH)`
and `inflate_init(ZLIB_ENCODING_RAW)` + `inflate_add(..., ZLIB_SYNC_FLUSH)` (**never** `gzdeflate` / `gzinflate`:
`gzdeflate` emits `Z_FINISH` with `BFINAL=1` and no `\x00\x00\xff\xff` trailer, while `gzinflate` rejects
a browser's `Z_SYNC_FLUSH` `BFINAL=0` stream with `data error`); `Http::encode()` gzip-compresses text/JSON responses ≥512 B; `RpcMode::imagesAsRefs()`
strips `thoughtSignature` / `thinkingSignature` / `textSignature`; `HttpServer::slimForBrowser()` drops
redundant full-message live events (`entry_appended`, `turn_end`, non-delta `message_update`s,
`agent_end.messages`, full `message_end` bodies); `TcpConnection::silentFor()` counts a draining
`$sendBuffer` (`$lastDrainAt`) as alive so queued pings do not trip `SILENT_LIMIT`; `network.js` binds
the active tab first on connect/reconnect; `FIRST_LOAD` equals `FIRST_DRAW` (60); and
`Tab.refreshState()`, `Tab.loadMessages()` and `Tab.loadCommands()` coalesce concurrent calls onto one
in-flight Promise and call `pigReachable()` when the active tab's state or messages arrive.

Regression tests: `WebsocketProtocolTest::testPermessageDeflateNegotiatesAndCompressesLargeFrames`,
`HttpProtocolTest::testEncodeGzipCompressesTextAndJsonResponsesWhenAccepted`,
`HttpProtocolTest::testSlimForBrowserStripsRedundantLivePayloads`,
`TcpConnectionTest::testDrainingSendBufferCountsAsActiveInSilentFor`,
`RpcModeTest::testHistoryRefsStripOpaqueProviderSignatures`,
`WebMessageBlocksTest::testUnreachableRetriesDoNotMultiplyAndClosingATabDetachesIt`.

## Android Chrome showed no notification, over https, with permission granted

**Symptom**: `pig web` on a phone over https (Tailscale): the permission prompt came and was
accepted, the title gained `(n) ✓`, but no system notification ever appeared. Desktop Chrome
showed them.

**Cause**: `attention.js` called the `Notification` constructor. Android Chrome has no such constructor for
a page — it throws `TypeError: Illegal constructor` — and the surrounding `catch {}` swallowed it.

**Rule**: the page shows a notification only through its service worker:
`navigator.serviceWorker.register("/assets/js/sw.js")`, then `registration.showNotification()`.
Never `navigator.serviceWorker.ready`: `sw.js`'s scope is `/assets/js/`, it controls no page, and
`ready` would never resolve. A click is `sw.js`'s `notificationclick`: it focuses the pig tab
looked at last and posts the notification's id to every pig tab, and the one that sent it opens its
conversation. `renotify: true`, or Android replaces a notification with the same tag silently.

Regression test: `WebNotificationTest::testNotificationsGoThroughTheServiceWorker`.

## An iPhone showed no notification, Service Worker or not

**Symptom**: with notifications allowed in a Home Screen pig on an iPhone, a turn that finished
after switching to another app said nothing; on an iPad beside another app, it did.

**Cause**: iOS freezes a page seconds after it is left. Its socket goes silent, the server closes
it after `SILENT_LIMIT`, and the `systemNotify()` the page was to show never reaches it. Anything
the page does itself (`attention.js`'s `showNotification()`) needs the page running.

**Rule**: what must reach someone who has left goes from the server, as Web Push
(`HttpServer::pushAway()`, design/web.md), and only while no page of theirs is looked at — the page
reports it (`attention`), and a page that has said nothing counts as looked at. A subscribed page
shows no system notification of its own. The service worker shows every push it gets: iOS drops a
subscription whose pushes show nothing.

Regression tests: `WebModeTest::testASystemNotifyIsPushedOnlyWhileNoPageIsLookedAt`,
`ScheduleManagerTest::testARunIsToldOnceWhenItIsDoneFailsOrWaitsForAnAnswer`, `Web\Push\*Test`.

## A pinch zoom left empty space under the prompt for good

**Symptom**: on a Mac, after pinch-zooming an image in the lightbox and closing it, the prompt and
its selectors sat ~100px above the bottom of the page, and stayed there after a reload.

**Cause**: a pinch zoom shrinks `visualViewport.height` by `scale` (`user-scalable=no` does not stop
a trackpad). The prompt kept focus under the lightbox, so `viewport.js` read the shrink as the iPad's
floating input bar and raised the prompt by it — and kept that lift in `localStorage`
(`pig_bar_lift`), which is the rule for the bar.

**Rule**: `fit()` does nothing while `vv.scale > 1`; a zoom is neither a keyboard nor a bar.
The old `pig_bar_lift` is no longer read.

## Over HTTPS with multiple devices, background tabs sometimes only chimed or stayed silent

**Symptom**: on a Tailscale HTTPS domain with multiple devices (e.g. a desktop browser in the
background and a locked iPad), `systemNotify()` sometimes popped a system notification, sometimes
only played the chime, and sometimes played neither sound nor notification.

**Cause**:
1. `attention.js`'s `showNotification()` returned early whenever `pushing` was true (assuming Web
   Push would deliver it), while `HttpServer::pushAway()` skipped Web Push whenever *any* open
   socket of the account had `wsLooking === true` — including another window or a locked iPad whose
   frozen socket stayed open until `SILENT_LIMIT` (60–85s). The background page chimed, skipped its
   local notification, and the server skipped Web Push.
2. `primeAttention()` only ran on `submitMessage()`, and `chime()` returned early when `AudioContext`
   was `suspended`. A tab where the prompt was sent from another device (or whose audio context had
   been suspended in the background) had no chime either.

**Rule**: `HttpServer::onSessionEvent()` tags each `systemNotify` event with `pushed: true|false`
per connection's account, and `showNotification()` only suppresses the local Service Worker
notification when `pushed && pushing`. `unlockAudio()` unlocks/resumes `AudioContext` on any
`pointerdown`/`keydown` gesture, and `chime()` resumes a suspended context before playing.

Regression tests: `WebModeTest::testASystemNotifyIsPushedOnlyWhileNoPageIsLookedAt`,
`WebNotificationTest::testNotificationsGoThroughTheServiceWorker`, `WebPushTest`.

## On macOS Chrome, the second notification for the same session never slid out a banner

**Symptom**: the first completion notification for a session popped a banner on macOS Chrome, but
every subsequent turn of the same session silently updated the existing entry in Notification Center
with no banner and no sound — even though `renotify: true` was set.

**Cause**: `HttpServer::onSessionEvent()`, `attention.js`, and `sw.js` all passed `tag: title`
(and `ScheduledTasks` passed `tag: "pig-scheduled-" + task.id`). macOS Chrome maps `tag` to
`UNNotificationRequest.identifier`, and `UNUserNotificationCenter` ignores `renotify: true` and
silently replaces any existing delivered notification with the same identifier without showing a
new banner.

**Rule**: do not reuse `title` or task id as a fixed `tag` on `systemNotify` or scheduled-run
notifications; omit `tag` (and `renotify`, since `renotify: true` without `tag` throws `TypeError`)
so each completed turn gets a fresh OS notification identifier and slides out a banner. Only set
`options.tag` + `options.renotify = true` when a caller explicitly supplies a `tag`. Also register
`sw.js` with `{ updateViaCache: "none" }`, call `reg.update()`, and call `self.skipWaiting()` on
`install` so upgrades to `sw.js` activate immediately without leaving browsers stuck on an old worker.

Regression test: `WebNotificationTest::testNotificationsGoThroughTheServiceWorker`.

**Test**: `WebAutoFocusTest::testAPinchZoomIsNotTakenForTheIpadsBar`.

## A scheduled run could inherit the previous run's answer after restart

The scheduler persisted the conversation path before sending the prompt. A crash between those
writes left `continue` looking at yesterday's finished turn. A path identifies the conversation,
not a run. `ScheduleManager::hasRunPrompt()` checks the current branch for both the run's request
receipt and its user message before calling `continue`. A receipt alone can predate the message.
`ScheduleManagerTest` covers both crash windows and retaining a waiting run across fifty skips.

## Editing a schedule abroad changed the next occurrence

The form used the viewer's local preview as its initial fields and submitted the browser timezone.
A Monday rule that crossed midnight was left unconverted, then saved under the wrong zone. Edit the
stored cron and zone together; an untouched `once` row keeps its original epoch milliseconds, not a
round trip through a minute-resolution local input. Browser regression: serve
`packages/coding-agent/test/fixtures/web-schedule-edit.html` and open it in `America/Los_Angeles`.

## A scheduler handed off its lock but lost its final edit

An arriving server read the file before trying the lock. If the owner saved and stopped during
that read, startup recovery wrote the stale snapshot back. `ScheduleManager::start()` now takes
the lock before loading; a server that failed to acquire it never writes that snapshot.
`ScheduleManagerTest::testHandoffCannotWriteBackASnapshotReadUnderThePreviousOwner` interleaves
both servers without sleeps.

## Skips hid confirmations and task edits changed their answer

An overlap skip is appended to history while an older turn is still waiting. `lastRun` then points
at the skip; use `lastExecution` for the task card, waiting indicator and notifications. Confirmations
must read the run's persisted `permissionMode`, not the editable task. `ScheduleManagerTest` covers
both edit directions, resumed runs without a snapshot, and completion after a skip. Browser check:
`packages/coding-agent/test/fixtures/web-schedule-attention.html`.

## A live standby stayed read-only and a lost child blocked every later trigger

The lock used to be tried only at startup. Reacquire under the same lock before loading, drain the
old children before unlocking, and reject launches queued under a previous ownership cycle.
`ScheduleManagerTest` exercises two contenders and a standby with a stale conversation.

A quiet scheduled child may still answer `get_state` while its tool never finishes. Count actual
turn events, not state responses. Check the run id again after a probe suspends: a pooled child
can already be on the next run. Detach the failed attempt before stopping the child, or its shutdown
events can settle the replacement. `testALostWorkerIsReplacedWithoutResendingItsPrompt` covers exit,
silence and a non-responsive worker.

## A failed launch write consumed a one-time task

`wake()` advanced the anchor and removed the timer, then the run save threw before the child was
started. Restore the old task and history and retry after a minute only when nothing has been sent.
`ScheduleManagerTest::testAnOccurrenceIsNotLostWhenItsFirstSaveFails` rejects exactly that write.
After a result has arrived, retry only its persistence on the next tick, not execution
(`testAResultWriteIsRetriedWithoutExecutingTheTaskAgain`).

## Every Git package in Web looked like it had an update

The button used to mean “can run `pig update`”, and the success notice ignored a successful
CLI no-op. `PackagesPanel` shows an Update button only after `PackageManager` confirms one; it
does not put a status label on every package. Only opening or refreshing the panel checks, with
concurrent requests sharing their in-flight probe. There is no startup check, cache timer, or
polling. Limit parallel probes as the upstream CLI does and never run an update to check
availability. `PackagesPanelTest` covers concurrent openings, failures, button visibility,
and the no-op notice.

## Enter to focus the terminal is not Enter to the shell

The page's bare-Enter shortcut puts focus back in the active xterm while the drawer is open.
It must not send a carriage return or let the same physical key's repeats run a command after
focus moves. `WebTerminal` blocks those repeats and lets the next fresh Enter through. Controls,
menus and modals keep their own Enter, and an exited tab does not take focus. Browser regression:
`packages/coding-agent/test/fixtures/web-terminal.html`.

## A finger could not scroll xterm 6.0's shell output

The bundled xterm 6.0 uses a virtual scrollback driven by wheel events, not a native overflow
element. Swiping had nothing to scroll. Both Web terminal surfaces use `bindTerminalTouchScroll()`
to translate single-finger moves into `Terminal.scrollLines()`. The adapter leaves multi-touch,
the alternate screen and application mouse tracking alone, and never sends keystrokes to the PTY.
Keep the official vendored files unchanged; revisit the adapter when xterm ships touch scrolling
in a stable build. Browser regression: `packages/coding-agent/test/fixtures/web-terminal.html`.

## A reconnect could leave a terminal on a dead prompt

A resize was doing double duty as reattach, from every successful API request. It could not
report a missing PTY or restore output that arrived while the browser was away. SSH tabs did
not subscribe to the terminal output or exit frames at all. Both terminal views now use the
same stream binding. `terminal_attach` runs on socket open with the last received byte offset;
it replays retained output only, never starts a shell, and reports exit when it has gone.
Count the cleaned UTF-8 bytes actually sent, not the raw PTY bytes or the browser's UTF-16
length. If the offset has fallen outside the retained window, queue a reset before the replay.

Tests: `WebPtyHttpTest::testReattachReplaysMissedPtyOutputWithoutRestartingTheShell`
and `packages/coding-agent/test/fixtures/web-terminal.html`.

## A short PTY write swallowed the tail of a paste

The non-blocking PTY stopped accepting bytes while a job was not reading; the old input loop
discarded the rest. A shell waiting for the missing newline or bracketed-paste terminator
looked hung. Keep the unwritten bytes in order until the writable watcher can send them.
Cancel that watcher before closing the PTY and reject a paste that would exceed the input
queue instead of dropping a suffix.

Test: `PtyProcessTest::testInputWaitsForRoomWhenThePtyIsNotYetReading`.

## Same-origin requests are not a framing policy

A top-level cross-origin GET navigation may open the login or workspace on purpose, but that
exception should not let another page frame controls that act on a signed-in user's machine.
Both HTML entry points send `Content-Security-Policy: frame-ancestors 'none'`; the login and
request-origin checks still own authentication and API access.

Test: `WebModeTest::testNothingButTheLoginPageWithoutLoggingIn`.

## The SSH header changed nodes while the terminal and file editor did not

The workbench shares one viewport across nodes. Switching to a node without a terminal used
to leave the previous shell visible. Directory state survived the switch too: a late read from
A opened under B and Save picked B from the selection. Show and focus only the current tab
across **all** nodes, including after a deferred fit. Match file replies by node and request;
save to the original target only. Disconnect closes the node's tabs via `terminal_kill`, not
a node action the server does not implement. A running SSH process is not proof of login.

`Process::feed()` returns a boolean, not the status tuple of `runAsync()`. Destructuring it
reported failure after a successful write. Use `feedAsync()` for the upload so the event
loop can still serve other sockets, and keep the editor until the matching success arrives.

Tests: `test/fixtures/web-terminal.html` under `packages/coding-agent`, `NodeManagerTest`,
`ProcessTest::testSlowStdinDoesNotBlockTheLoopOrLoseBytes`.

## Stopped terminal history outgrew the live terminal cap

Counting only running PTYs before pruning retained every sequential exit and its 200 KiB
replay window. Count all entries, reclaim only stopped ones, and forget ownership at removal,
not at exit: a disconnected owner can still replay a retained terminal. The attach request
carries current dimensions because a resize during a network outage is not delivered.

Tests: `PtyTest::testStoppedTerminalsAreEvictedBeforeLiveShells`, `WebPtyHttpTest`.

## Scanning a host key is not checking a connection

The workbench saved a SHA-256 fingerprint but told SSH to use the system's known hosts.
File operations could go straight to SSH without even that scan. `NodeManager::checkHost()`
offers an actual key for confirmation, or matches an existing fingerprint among the returned
keys. Only the server's pending offer can be trusted. Both terminal and file operations use
`buildSshCommand()` with that pinned public key, strict checking and no shared master.
This pinning path is for manual profiles. A live config alias uses OpenSSH’s own strict host verification.

## EOF can mean a partial remote save

A remote `cat > file` truncates immediately, and a broken upload can deliver a clean EOF.
Write in a private temporary directory next to the destination and verify length, mode and
ownership before rename. Refuse symbolic and multiple hard links: rename cannot preserve their
semantics. `NodeManagerTest` runs the actual remote shell fragment through a local SSH stand-in
that deliberately cuts a transfer short.

## A socket and a shell can each outlive their owner

A network change can leave an OPEN socket that never delivers, and a frozen tab can become
visible before the first timer tick. Probe on a browser offline event and on restore rather
than assuming a disconnect. Recheck login hashes against the account store on the server heartbeat.
A full reload loses the terminal ids; release disconnected PTYs after a grace period and cancel
the timer on attach, kill or eviction. Never let an older connection's close detach a newer one.

Tests: `WebModeTest`, `WebLoginTest`, `PtyTest::testDetachedShellsExpireUnlessTheBrowserReattaches`.

## A same-origin script policy also blocks inline event handlers

Markdown and tool output insert buttons after the page loads. Keep their handlers out of the
generated HTML. `app.js` delegates clicks in capture phase so copying a command does not also
toggle the tool header. Regression: `packages/coding-agent/test/fixtures/web-terminal.html`.

## An SSH config alias is not a copied profile

Copying `HostName`, `Port` and `User` lost the alias used to match `IdentityFile`, `ProxyJump`
and conditional settings. Direct key scans also miss hosts reachable only via a jump host.
List literal names without invoking `ssh -G` (even that may run `Match exec`). Resolve a
reserved `ssh-config:` id only from the current files. Pass the original alias to OpenSSH
with strict host checking for both shells and files. An alias can change while editing:
compare a digest of `ssh -G` at read and save, not just the alias, and keep the editor on error.

Tests: `NodeManagerTest`, `WebNodeHttpTest`, `packages/coding-agent/test/fixtures/web-terminal.html`.

## A macOS directory looked empty over SSH

`ls -l` can append `@`, `+` or `.` to the ten mode characters. Ignoring every such line
hid the entire test directory. `NodeManager::listRemoteDir()` accepts these markers and
uses the C locale and numeric owners for predictable fields. Test: `NodeManagerTest`.

## An exception reading config left a WebSocket waiting forever

On PHP 8.6, `SplFileObject` iteration returned `false` at EOF after a trailing newline.
`SshConfig` must not pass it to `preg_match()`. The WebSocket error paths then failed
again by calling a nonexistent `Websocket::send()`. Send arrays on the connection;
the protocol only encodes them. Regression: `WebNodeHttpTest` uses a newline-ended config.

## A page reload is not a new terminal

A reload loses xterm's buffers, not necessarily its shell. Use the page's existing `clientId`
for discovery only. The server checks the user and login session separately, including on
input and history replay. A duplicated tab can inherit session storage: do not auto-attach
another socket's live terminal. Restore through `terminal_attach`, never `terminal_create`
or `terminal_open`. Suppress input until xterm has parsed replayed terminal queries too.
On touch devices reset a pending modifier when the active terminal changes or disconnects.

Tests: `WebPtyHttpTest`, `WebModeTest`, `packages/coding-agent/test/fixtures/web-terminal.html`.

## A slow socket disconnected all terminals on the page

Three PTYs each writing 20 MiB to one unread socket exceeded the 32 MiB queue limit.
Pause each PTY's read watcher on backlog; resume through the same `onDrain` callback used
by held tool events. Also resume on detach or takeover: the original socket may never drain.
Test: `PtyTest::testBackpressureEndsOnDrainOrWhenThePageGoesAway`.

## Atomic replacement alone still lost a second editor's work

A successful rename could overwrite intervening edits. Hash the bytes returned at read time,
not the textarea's normalized text. The remote shell compares after staging, holding a
per-file directory lock across compare and rename. Exit 73 means conflict; the editor keeps
the draft. The lock coordinates workbench writers, not arbitrary external processes.
Test: `NodeManagerTest`.

## A new alias target appeared alongside the old shell

The original `ssh` process keeps its destination when an alias changes. A fresh `ls` or
second shell resolves it again. Compare the server's launch-time target with the new target
for every live shell of this login and node. A listing pins its entries too. Reserve the
terminal id before `ssh -G` yields and check ownership again before starting the PTY. A start
acknowledgment enables input, not a claim that the user authenticated. Do not guess from a
prompt, which the remote shell controls. Test: `WebNodeHttpTest`.

## An OPEN browser socket stopped delivering input

The page cannot see protocol pongs. A foreground round trip has to be acknowledged even
if output continues arriving. Leave suspended tabs to the existing sleep recovery. Conversely
a detached terminal has no socket left to recheck a revoked login for it. The server heartbeat
checks those logins too. Account edits invalidate a socket's cached User immediately.
Tests: `WebMessageBlocksTest`, `WebModeTest`.

## The phone drawer gave the tab strip ten pixels

Reserving 380px for desktop actions on a 390px phone left tabs and the add button clipped.
Let flex lay out the controls actually visible. The workbench inherits the modal backdrop's
padding; clear it for full viewport use. Phone text selection uses a snapshot of xterm's
visible lines, never HTML. Confirm even a trailing newline before xterm handles a paste.
Test: `packages/coding-agent/test/fixtures/web-terminal.html`.

## Two-byte writes failed during client disconnects

The PHP client sends CLOSE and releases TCP without waiting. A successful close reply used to
run `onDrain` and release more output; a late one reported EPIPE or ECONNRESET. Keep the
reply separate, with no drain callback. Match the handshake, never the length: an ordinary
two-byte write must still report failure. Test: `WebsocketProtocolTest`.

## A remote editor removed its first blank line

Parsing HTML inside a textarea drops a leading newline; its value also normalizes CRLF.
Assign `.value` directly, compare against that normalized initial value, restore the original
line endings on save, and keep the revision over the unmodified bytes. Attach `beforeunload`
only while dirty and remove it on save or explicit discard. Test: `fixtures/web-terminal.html`.

## The iPad Home Screen app blurred the first row

The status bar faded both the sidebar's first button and the toolbar, even at rest. This is
WebKit's scroll-edge effect, not the mobile drawer backdrop. The header alone is narrower
than the viewport when the sidebar is open. The opaque workspace body spans both columns.
In standalone WebKit, `position: sticky` on iPad kept the first row as clear as `fixed`
on the simulator without taking the body out of flow. iPhone still uses `fixed`.

Check with Safari → Add to Home Screen → Open as Web App, not just responsive mode. Cold
launch in landscape with the sidebar open, then focus the prompt and rotate with the keyboard
up. Reproduced and checked on an iPad mini simulator running iPadOS 27.2.

## A long press could not select terminal output

xterm 6.0 disables selection on its root and hit testing on its DOM rows. Enable both on
`.xterm-rows` for touch devices outside mouse tracking, not on the hidden input. Clear any
xterm mouse selection first: otherwise its copy handler replaces the native selection with
the old one. On iPadOS, if the input keeps focus and no native selection appears, a stationary
hold opens the visible-text snapshot instead.

A swipe now starts on a text span. The first scroll replaces it, and later moves still go
to the detached span, so listening only on the root stops scrolling after one line. In
`terminal-touch.js` follow the original target through end or cancel. Test: `fixtures/web-terminal.html`.
On an iPad also check the system Copy menu and clipboard after scrolling, with and without
the keyboard; synthetic touch events cannot open that menu.

## Streaming pulled a slow swipe back to the bottom

The first 80px were treated as still following. Every text or thinking delta set `scrollTop`
again, often followed by the block observer. On an iPad mini simulator, 40 growing deltas
during a 1.15s swipe pulled the page down 40 times.

In `app.js`, follow streamed growth through the tab's block observer, not each token.
Respect even small upward motion (allow 1px for rounding at the bottom). A message can
arrive after `scrollTop` has moved but before `scroll` runs. Check the live position too.
Defer following while a finger rests on the chat; listen for release on the touched node,
since rendering Markdown may detach it before `touchend`. Test: `fixtures/web-chat-scroll.html`.

## A signed-in browser flashed the login form

`/login` used to send a visible form even with a valid session. Redirect that request on the
server. A cross-site navigation can omit the `SameSite=Strict` cookie until the page makes
its own `/api/login/state` request. Keep the form hidden (including overriding `.login-card`'s
`display: flex`) and unfocused until that request confirms the browser is signed out. Do not
weaken the cookie. Test `WebModeTest::testNothingButTheLoginPageWithoutLoggingIn`; also navigate
from `localhost` to `127.0.0.1` in a signed-in browser with the state response delayed.

## Chat jumped during a swipe with zero writes to scrollTop

On iPadOS 27.2, switching from a long thought to text mid-swipe moved the conversation
560px in one step. The browser clamped the scroll position when the thought folded. A short
tool result replacing a long progress update did the same. Measure the actual scroll events
through the transition and after release, not just writes or the final scroll position.

`finishThinking()` leaves the thought open while touching or reading history. Before a tool
can shrink, `fitCollapsePad()` reserves space, keeping only what the reader needs afterwards.
That space is not the real bottom. Use a flex spacer, not padding: reserving a tall card with
padding grew a 380px viewport to 510px. Test: `fixtures/web-chat-scroll.html`.

## The agent uploaded a build instead of linking it in the chat

The browser already turns `[Download](/absolute/path/to/file)` into an authenticated
`/api/file` link. A model building a file does not see the browser or read the Web guide.
Tell it in the default `SystemPrompt::rules()` for `PIG_WEB_CONVERSATION=1`, not in a tool
that a custom tab can disable. Keep the marker out of nested shell commands and the test
environment. The link names a path, not a snapshot; keep separate builds at distinct paths.

## A non-blocking socket still buffered two copies of an APK

`/api/file` read a 66.8 MiB build and `Http::encode()` concatenated it with the headers.
The Web heap peaked at 139.59 MiB before the slow browser had read the first slice.

A regular file reported ready can still block in the filesystem; a chunk bounds bytes,
not time. `LocalDownload` uses one PHP stream for length, validator, range and bytes.
Wait for drain on backlog and yield between synchronous reads.
`FileDownload` watches a pipe only for thumbnails and remote files. A slow client's backlog
is not an idle worker; only time out while waiting on the pipe. Cancel the child on
client disconnect. Serialize pipelined requests through `TcpConnection::finishResponse()`.
After a short file or a failed remote `cat`, close instead of appending another response
or a successful final zero chunk. Tests: `FileDownloadTest`, `WebModeTest`.

An upload can also wait synchronously: `Process::runAsync()` outside a fiber falls back
to `run()`. Put both sandbox startup and `feedAsync()` in the fiber. `SessionHistory` moves the scan off
the loop, including the time inside a single line. Never yield inside the process-wide
`withSessionStore()` scope that restricts a database account to its own sessions.

## A sidebar row spent 156 ms looking for a name behind a screenshot

A reverse reader joined the last partial line to each 64 KiB block. One 16 MiB line
copied its tail 256 times. Track byte offsets and read a split line once in
`JsonlSessionStore::linesFromEnd()`. A checkpoint between lines cannot help inside one.
During search only the envelope of a tool result is needed, not its image data.
Tests: `SessionStoreConformance`, `WebModeTest`.

## One login stopped every terminal

Bcrypt used 170 ms in the socket callback. Move the calculation, not the account store,
to a child. Pass credentials on stdin. Queue account requests before authorization so
two setup requests cannot both make the first admin. Recheck after verification and
before opening a session: a password can change while a child runs or a writer waits.

Never hold a shared transaction across a suspension. SQLite account writes retry only a
busy `BEGIN IMMEDIATE`, restoring the busy timeout before yielding. Do not apply this to
scheduler snapshots or scoped session stores. Tests: `WebLoginTest`, `SqliteDatabaseTest`,
`WebModeTest::testConcurrentFirstVisitsKeepOneAdminAndLetTheLoopRun`.

## A timer could not release the lock a Web rename was waiting for

A 350 ms SQLite lock took over five seconds and the rename failed: the timer that would
release it ran on the very loop waiting for the write. A checkpoint between JSONL lines
also cannot interrupt a single 24 MiB user image. Run history work in a child, passing the
original store configuration over stdin, not through arguments or a reread of settings.
Install the same account view there and recheck the owner when the row is locked. Keep
in-memory stores and installed deletion handlers in their own process. Cancel reads on
disconnect, not mutations. Test: `WebModeTest::testAHistoryWriterWaitingForSqliteDoesNotHoldTheLoopOrAnotherAccountView`.

## Streaming the socket did not stream the compressor

A 4 MB response could occupy the loop for 80 ms in zlib before the first write. `Deflate`
uses one dictionary, no intermediate flush, and the protocol's own final flush. While a
WebSocket frame is being compressed, queue data messages behind it, count that queue as
backlog and let ping/pong through. Otherwise `onDrain` can resume a PTY in the middle of a
history message or its next event can overtake history. Tests: `TcpConnectionTest`.

## Deltas outpaced the browser's paints

A burst of 180 text deltas parsed the growing answer 180 times in one 146 ms task.
`Tab.queueText()` records the text immediately. Draw once per frame in that tab's
`render()` scope, flush before an event can replace the block, and cancel on redraw,
stale or close. Thinking is plain pre-wrapped text: `innerText` rebuilt two DOM nodes
per line on every delta. Append to one text node instead. Tests: `WebMessageBlocksTest`,
`fixtures/web-chat-scroll.html`.

## A new search read 748 MiB to match 3.6 MB of text

One JSONL search child can serve the next keystroke without crossing the pipe with
transcripts. Re-list files in order on every request. In `JsonlSearchIndex`, compare
device, inode, size, mtime and ctime before and after reading; never cache a file in
the current second because PHP stat cannot identify a same-length rewrite in that
second. Drop absent files. Cache at most 2,048 descriptions and 8 MiB of string data.
Never use this reader for SQL. Stop after 60 seconds idle, on server shutdown or
on cancellation: a half-read answer cannot be reused. Tests: `SessionSearchTest`,
`SessionManagerTest::testSearchIndexReusesOnlyUnchangedReadableFiles`.

## Stopped RPC children held their widgets until cycle collection

Once a minute the pool closed a child, the descriptor count stayed flat and the heap grew
by 4 KiB plus whatever the child had put in its widgets. Both RPC listeners captured the
`ManagedSession` that owned their client. `RpcClient::fail()` drops the one-shot close
listeners and `SessionPool` unsubscribes its event listener on close, including unexpected
EOF. Publish only a successfully started client: otherwise a failed launch gets reused.
Tests: `SessionPoolTest::testClosingAChildReleasesItsCachedUiWithoutWaitingForCycleCollection`,
`testFailedStartDoesNotLeaveADeadSessionForTheNextBind`, `RpcClientTest::testOneShotCloseListenersBelongToOneChild`.

## Tapping outside a tool question counted as an answer

A backdrop tap or a second question cancelled the first one. Closing the modal before
sending could also lose a reply while the socket was down. A blocking `openHookDialog`
must keep its own request ID and tab, have no backdrop or × dismissal, and only close on
an explicit reply, timeout or withdrawal. Native button activation matters: treating every
Enter as Yes approved even when No had focus. Only the top modal handles Escape.
Run `test/fixtures/web-hook-dialog.mjs` in a browser page backed by the fake RPC agent;
also send an `ask:` prompt and check both answers actually resume the waiting child.

## Switching apps replaced a healthy WebSocket

On iPad Safari, pausing the page timer in the background for 35 seconds left the socket
OPEN, but `network.js` closed it on return and rebound every tab. Neither a clock gap nor
`pageshow.persisted` proves a disconnect. The visible event, timer or first queued frame can
arrive first. Give the wake probe its own three-second foreground timeout: the normal clock
ticks only every five seconds. Cancel it on hide, last ack or connection loss. On expiry detach
the old socket's handlers and start its replacement without waiting for close. Count outstanding
probes in wire order: an ack queued before sleep cannot confirm a write after it.

After a long gap, `app.js` uses the same `catchup.js` path as a hidden page until the wake
ack. Skip chat draws, not RPC replies, tool questions or terminal frames. Reload the latest
page only for a stale chat. Tests: `WebMessageBlocksTest`, `WebModeTest`.

## A browser offline event bypassed the wake probe

Dispatching `offline` on a working socket immediately closed it, even on a hidden page.
Pause input without detaching: `SharedNetwork.resume()` checks the socket once visible.
Do not use `canSendInput()` to gate the probe itself, or replay keys pressed during the check.

`/doctor` shows the page's last 12 events, not frame payloads or close reason strings.
A 1006 alone cannot distinguish a network failure from an abrupt close. When the server
times out a silent peer, `closeWebSocket()` tries to send 4001 without waiting for delivery
or interrupting queued data. Keep the server warning even if the frame cannot go out.
Tests: `WebModeTest`, `TcpConnectionTest`, `WebMessageBlocksTest`.

## The chat could preview text but an APK said “Not logged in.”

A Home Screen app can have its own login. Text previews fetched `/api/file` in that page,
but `target="_blank"` could hand an APK to another browser without its session. Use
`fileLinkAttrs()` for both links and cards: native `download` on the same-origin URL, no
new tab for downloads. Keep preview targets, the Strict cookie and native streaming;
fetching the whole APK into a blob would lose the browser's range and resume path.
Tests: `WebModeTest::testLocalFileLinksInAnAnswerOpenThroughTheServerAndGetCards`,
`FileDownloadTest`. Also tap both links in a Home Screen app with only that app signed in.

## The Android file picker opened in Images when the user wanted a recording

An unrestricted file chooser can reopen the last image folder. Keep Browse files unrestricted
and offer a separate multiple `image/*,video/*` picker. Use distinct photo and video capture
inputs: a camera opened with mixed types might only take photos. Click the input directly in
the tap handler while user activation is live. All four paths go through `handleFiles()`;
a video uploads in chunks, not as a base64 image. Test: `WebMessageBlocksTest`.

## A phone's model selector left the page's theme for a native picker

A native select can open before its click handler. On touch screens `SelectSheet.js` covers
the control with a button and reuses `openModal()`. Call `attachSelectSheet()` when building
each form row too, not just at page load: account and schedule rows are rebuilt on changes.
Redirect labels to the trigger and stop its Enter reaching the enclosing modal's confirmation.
The node workbench is above normal dialogs, so its choice sheet must be above it too. The underlying
select still supplies the pill and the change event. Refreshes may rebuild its options during
search: redraw from the live options, not an index saved before filtering. Keep the input
still when the results shrink and focus the current row, not Search, on open. Browser test:
`packages/coding-agent/test/fixtures/web-select-sheet.html`.

## A gallery built from chat misses earlier pictures

The chat starts at the newest page and the agent context can start at a compaction.
Neither its DOM nor a context index addresses the entire saved branch. Keep page positions
and image refs on the same branch projection. Check the cursor after edits or branch changes;
an old position must not fetch the new picture there. Parse local links with the same Markdown
renderer, never by loading external URLs. Tests: `RpcModeTest::testConversationIndexSurvivesCompactionButNotBranchChanges`
and `packages/coding-agent/test/fixtures/web-gallery.html`.

## Resizing an iPad Home Screen window left a gap below the sidebar

A pixel `--app-height` overrides `100dvh`, even when the window has resized and WebKit's JS
viewport measurements still describe a different height. Do not pin the app to `innerHeight`.
Use CSS in a normal browser and the root layout height in the iPad Home Screen app. Listen to
both `window` and `visualViewport` so a layout-only resize is seen too. `WebAutoFocusTest` covers
the handoff and the panned keyboard case.

The iPad's window buttons overlay the upper-left corner without contributing a CSS safe-area
inset. The Home Screen layout reserves that corner on iPad: above the session actions when the
sidebar is open, beside the header when it is closed. Use the tablet's device dimensions, not
the window's current width, so a narrow tablet window doesn't lose the clearance.

## A focused iPad prompt could stop accepting hardware keys

On an iPad mini, switching to another app, typing there and returning left the caret visible
but no new keydown or input events reached the prompt. A standalone page with only a native
textarea and no script reproduced this; the same page worked in Safari. Neither cycling
blur/focus on a tap or Enter nor blurring on hide fixed it. DOM focus does not prove the OS
is delivering hardware keys, and a window resize does not prove it stopped.

Leave focus to the browser. A page Enter can focus the prompt; hardware Enter in a focused
prompt must not be swallowed after a resize or app switch. On iOS compare with the current
layout viewport, not a past height at the same width; Android still needs that past height
when the keyboard resizes both. `WebKeyboardTest` covers key dispatch, not OS input routing.

## A shortcut could act on the wrong layer

A capture-phase slash handler could send before the prompt checked the input method or
software keyboard. The prompt now owns key dispatch: native editing first, then completion
and a single submit. Ignore stale suggestions after programmatic changes to the draft.
A repeated Escape after closing suggestions must not abort the turn.

The shared modal gives focus to a non-editable container if nothing inside took it. Its
fallback Enter leaves native controls alone (Cancel is not Confirm), respects handled keys,
and cannot confirm again while a response is pending. A schedule card's capture listener
must leave the terminal's keys to xterm rather than answering a question in the chat.
Tests: `WebKeyboardTest`, `web-select-sheet.html`, `web-schedule-edit.html`.

## The iPad accessory bar counted twice

A landscape screenshot showed two gaps: 68 CSS pixels under the sidebar and another 79
above that, after subtracting the controls' normal 16px padding. Replaying a 724px window
with `100dvh` and `visualViewport.height` at 656 and an old `pig_bar_lift` of 79 in iPad
mini Safari reproduced both positions in 2.0.98. With the same simulated readings 2.0.97
kept the sidebar full height but still used the old lift. The screenshot alone does not
tell us what the device reported.

Never use `screen.height`: the window can be smaller. A maximum in local storage outlives
its geometry. Outside iPad, measure the prompt in the unpanned frame and retain the lift
only in the same window. Test: `WebAutoFocusTest::testNonTabletWebKitMeasuresTheBarWithoutReusingAnOldLift`.

## The iPad Home Screen layout must not change on focus

Testing only the focused state missed the first tap. In 2.0.99 a pair of iPad mini screenshots
showed the controls clipped at rest and a 100 CSS pixel jump on focus. In a 724px frame,
replaying `100lvh` at 756 then 656 and letting `innerHeight` shrink along with the visual
viewport reproduced both positions. Those are simulated readings, not an on-device trace.

`viewport.js` uses the root layout height and reserves the capsule's 68px below the controls
**before** focus. Do not remeasure the prompt when the capsule slides in. If the layout
height loses up to that strip during editing, keep the pre-focus height only to calculate
how much space is still needed. A full keyboard replaces the strip with the visual viewport.
Compare sidebar, message area, prompt and controls before focus, during the slide and after
blur, then repeat in a smaller window. Test: `WebAutoFocusTest::testIPadReservesTheBarInSafariAndOnTheHomeScreen`.

## A full-height iPad sidebar could still lose its bottom rows

In 2.0.100 the prompt stayed put, but the last two visible sessions disappeared behind
a blank strip. Measuring `getBoundingClientRect()` alone missed this. Shrinking a 724px
frame to 656px in iPad mini Safari left the fixed body, sidebar and list at 724px, but
`document.documentElement.scrollHeight` fell to 656px. A fixed body is out of flow.
The root minimum height in 2.0.101 restored `scrollHeight` but the developer still saw the
clipping. In the short frame, scrolling down 68px exposed session 29, not 30: the fixed
workspace didn't move with the document. This is a reachability test, not a reproduction
of the device's focus behavior. Check the actual last rows before and after a tap on device.

Keep the iPad workspace in flow with `position: sticky`. A sticky `top` can't move the
workspace past the end of its containing block. With a 320px software keyboard viewport
panned by 52px, the bottom must be 372px, not 320px. Apply `--app-offset` as `margin-top`
instead. Do not add another bar height or adjust the prompt.

## A 724px sidebar cannot scroll its last session into a 656px layout viewport

In 2.0.102 the iPad mini reported `innerHeight`, `clientHeight` and `visualViewport.height`
all falling from 724 to 656 on focus. `outerHeight` stayed 756, `scrollY` and `offsetTop`
stayed zero. The document, sidebar and list still ended at 724, the controls at 640.
The simulator only shortened the visual viewport. The old fixture scrolled the whole page
68px to reach the last row, a move `viewport.js` explicitly undoes.

In `viewport.js` request `interactive-widget=resizes-visual` on iPad, including Safari.
If WebKit still shortens the layout, use the actual `clientHeight` for the workspace.
Subtract the lost strip from the prompt reserve: 724 − 68 and 656 − 0 leave the same
room for chat. The sidebar must scroll independently to its last row with `scrollY` zero.
`test/fixtures/web-ipad-sidebar.html` runs the module at both sizes (serve `packages/coding-agent`).

## A close during the foreground probe waited for backoff

After 25 seconds in another app, the iPad reported visible, error and close (1006) in
one second. `onerror` tore down the wake probe before `onclose` could see it. Record
the error but handle loss once on close. Replace a socket lost during the probe immediately;
delay only the banner, not the connection. A failed replacement still backs off. Do not
infer which peer failed from 1006. Test: `WebMessageBlocksTest`.

The last history page can shift between binds. Keep the visible history index and its
offset, not a distance from the bottom. `get_messages` excludes unfinished answers:
`message_end` has the full text even if the connection missed deltas. In
`test/fixtures/web-chat-scroll.html` check a shifted page, a position older than that
page, a draft with a selection, and a disconnect mid-answer.

## The Safari sidebar stopped at the top of the floating keyboard bar

The iPad mini showed a blank strip below the sidebar in Safari but not in the Home Screen
app. Gating the viewport policy on `display-mode: standalone` left Safari with
`interactive-widget=resizes-content`, so WebKit could shrink the entire page for the bar.
Share the iPad viewport policy, not the standalone status bar CSS. Use the page's layout
height below Safari's tabs, not the screen height. Check `web-ipad-sidebar.html?safari`
and the same fixture without the query. The frame checks reachability and positions;
only the device can confirm how much space the browser actually leaves beside the bar.

## A disconnected Web session could be reaped during compaction

A long session can emit `compaction_start` from prompt preparation, before the child
acknowledges the prompt or emits `agent_start`. If the browser detaches, the pool's idle
TTL used to close the child and RPC shutdown cancelled the summary. The new prompt and
an aborted assistant response could then be written only after that cancellation, so
their timestamps do not measure how long the prompt waited.

Keep the child alive between `compaction_start` and `compaction_end`, independently of
the turn's `agent_start` / `agent_settled` lifetime. A summary after a turn starts must
not make that turn idle when the summary ends. Regression: `SessionPoolTest::testAnUnwatchedChildSurvivesCompactionBeforeItsTurnStarts`.

## A completed reply looked like a second task when compaction began

A successful reply can be written before the prompt has settled. The Web host must
display the summary as separate status, not a new assistant bubble or a new run. Use
the active `compaction_start` status from `get_state` if the live event was missed;
the session already knows whether it is preparing a prompt or cleaning up after a
successful reply. Keep network/retry notices separate and never let one tab clear
another tab’s status. Regression: `WebMessageBlocksTest::testCompactionStatusSeparatesTheFinishedReplyFromTheSummaryAndFollowsTheTab`.

## Slash completion is not dispatch

`/reload` completed in the browser but became a model prompt. `SlashAutocomplete` only
edits the input; RPC's extension context action is not a wire command. `submitMessage`
must send `reload` to the originating tab, return on failure too, and refresh that tab's
commands and resources after the reply. `ReloadPlan` must re-read settings before resolving
packages: the package panel writes them from another process. Test both ends with
`WebKeyboardTest` and `RpcClientTest::testWebReloadReplacesCommandsInTheSameConversation`.

## A fork left two file names pointing to the same child

`SessionPool::remember()` added the new file on `get_state` without retiring the old one.
Reopening the original through the sidebar could attach to the copy. Keep the anonymous
reconnect key, replace the file key, and reload the tab's state before fetching its new
history and image references. Other browsers sharing that child redraw too; only the
originator receives the draft. Scope RPC ids to the page and tab because responses fan
out. Test: `WebModeTest::testAfterForkTheOriginalFileNoLongerBindsToTheCopy`.

## Returning to a conversation erased a schedule confirmation

`get_messages` includes the `schedule` call but not its pending `extension_ui_request`.
Clearing the chat on catch-up removed the only buttons while the child waited. In
`renderMessages()` move unanswered cards back under their calls, or to the end if the
call is off the page. On a new bind discard old cards first: the server replays only
questions still pending. Test: `test/fixtures/web-hook-dialog.mjs` against the fake RPC agent.

## Streaming replaced pictures before they loaded

`drawStreamingText()` replaced every lazy image on every paint. Keep matching image
nodes and give previews and missing-file fallbacks the same frame: maximum dimensions
alone reserve no space. In `web-chat-scroll.html` check the nodes before decode, then
the whole chat height with portrait and landscape pictures and after a load error.

Replaying `fadeIn` on history also made pictures blink and moved the measured anchor.
With the animation removed, a row 12px down could only return to 10px: the gap was
larger than the top padding. Include a preceding message when restoring a reading
position, even when `jumpToMessage()` has to fetch an older page.

## A video upload is not a Markdown link

A sent attachment is a path on its own line. `HttpServer` stages it under `pig-upload-<id>`
on the host but `.pig-uploads/<id>` in Docker or SSH. Use `splitUploadLines()` in both chat
and Workspace, and `markdownFiles()` for local links. `FileViewer` calls `play()` in the
gesture and clears the source on close. Test: `test/fixtures/web-gallery.html`.

## A red first frame produced a black video cover

`loadeddata` fired during the seek to zero, before the video could paint that frame onto
a canvas. In `VideoCovers` wait for `seeked` if still seeking. Check range support before
loading metadata: a remote account can only stream the whole file. Keep the tile size
and play button independent of decoding. Test: `test/fixtures/web-gallery.html`.

## A ten-second double tap skipped twenty seconds

Chrome with touch emulation performed its native seek after the player handled a second
pointer-up. `VideoPlayer` cancels the second `touchend` only for a recognized double tap;
single taps and the native control strip stay with the browser. Send two real touch sequences
on each side and measure `currentTime`, not just synthetic clicks. Keep `play()` in the
opening gesture even when the conversation index is still loading.

## An in-memory session still has an ID

`get_state` returns `sessionId` even without a session file. Require `sessionFile` and a
non-private tab before writing video progress to browser storage. `test/fixtures/web-gallery.html`
checks unsaved, private and saved playback separately.

## Keep thumbnail decoding off the Web loop

A gallery can start many previews at once. Local thumbnail workers have their own two slots;
an image decode never runs in the Web loop. The browser also bounds visible grid requests,
including those served by the session child. Keep the original URL for playback and saving.
A failed or cancelled preview must not leave an animated placeholder or occupy the next tab's slots.

Run `FileDownloadTest` and `WebModeTest`, then open `test/fixtures/web-gallery.html` in a browser.

## A readable file stalled in open on macOS

An unanswered Downloads permission prompt for another app left `fopen` waiting even though
the PHP permission preflight had succeeded. Loop timers cannot interrupt a synchronous call.
`LocalDownload::blocking` uses a non-restarting alarm as a best effort, not a deadline on
uninterruptible I/O. Leave an existing signal handler alone. Never suspend a fiber while the
alarm or error handler is installed. Test `FileDownloadTest` with `proc_open` disabled for
the stream cases as well.

## Right-clicking a full-size picture opened the page menu

`pointer-events: none` on `.image-lightbox-img` made the gallery stage the target instead
of the image. Keep the image hittable for the browser's Copy Image command. `ImageLightbox.js`
already sets `draggable = false` and pointer events bubble to the stage for gestures.
`test/fixtures/web-gallery.html` checks the hit target.

## Closing a panel dialog jumped to the top of the list

A panel action returns blocks even when nothing changed. Rebuilding the tabs discarded the
scroll container and replaced a loaded section with its placeholder. Identical outer blocks
do not mean identical section data, though. `panels.js` compares the generated HTML separately
for each target and revalidates visible sections in place. Ignore older replies for a reused
element. `web-panels.mjs` exercises dismissal, an edit and reversed response order.

## A slow panel refresh reverted a saved edit

The full-panel GET and the action reply travel independently. Once an action returns, any
pending GET may still hold the old layout. Invalidate it before drawing the action result;
ignore stale GET errors too. `web-panels.mjs` tests both and checks that a later refresh still draws.

## A long scheduled-task prompt pushed the whole list sideways

The narrow layout used `1fr`, whose automatic minimum took the longest unbroken prompt as
its width. Clamping the preview's lines did not change that minimum. Give the grid a
zero-minimum track and let paths wrap; base columns on `.page-view`'s width, not the window,
because the sidebar takes space. `test/fixtures/web-schedule-layout.html` checks list, detail
and editor bounds with a long path, including a desktop-sized window with a narrow main column.
