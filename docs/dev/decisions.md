# Decisions on record


| Decision | Choice | Why |
|---|---|---|
| Port fidelity | File-by-file literal | Class/file/method names track upstream so `git diff` against a newer upstream commit stays mechanical |
| Concurrency | Hand-written `Fiber` + `stream_select` loop | One `select()` must wait on the LLM socket and STDIN together — that is what makes Esc-to-interrupt and typing mid-stream possible |
| HTTP transport | Raw `tls://` streams, hand-written HTTP/1.1 and HTTP/2 (`Http\Http2\`, HPACK included) | Sockets and STDIN are then the same kind of thing; one loop, no `ext-curl`. `ext-curl` was weighed for HTTP/2 and left: PHP exposes neither `CURLMOPT_SOCKETFUNCTION` nor `curl_multi_fdset()`, so its sockets cannot be put in the loop's `stream_select()` and it would have to be polled |
| Unions | real union type where the arms are closed and few, marker interface otherwise | PHP has union types; what it lacks is naming one and typing an array's elements — see [Porting the unions](design/runtime.md#porting-the-unions) |
| Layout | one published package, five namespaces under `packages/` | Mirrors upstream's package split one-to-one; packagist.org cannot serve a package from a subdirectory, so the split is a layout rather than five packages — see the Packagist entry in the traps |
| Session file | pi's format exactly, in pi's directory layout | A conversation started in either tool opens in the other; `--resume` lists both — see [The session file is pi's file](design/session.md#the-session-file-is-pis-file) |
| Back-compatibility | none before a release | pig has never shipped, so there is nobody with an old file; a reader for one would be compatibility with nothing, exercised only by the test written to exercise it |

## Deliberate exceptions to "prefer the platform library over your own"

Both were chosen explicitly, not by default:

- **TUI is hand-written ANSI + `stty`, not `php-tui/php-tui`** (the Ratatui port, which already
  has differential rendering and widgets). Chosen to port `pi-tui` literally.
- **Event loop is hand-written, not `amphp/amp` v3** (also Fiber-based, with SSE-capable HTTP).
  Chosen to keep the core dependency-free.
- **Protocol framing is hand-written Workerman-style `ProtocolInterface`, not a framework.**
  `TcpConnection` manages non-blocking buffered socket transport while `Protocols\Http` and
  `Protocols\Websocket` decouple wire-framing (`input`), decoding (`decode`), and encoding (`encode`),
  providing pure PHP RFC 6455 full-duplex WebSocket RPC streaming with zero dependencies.
- **Fault Isolation Boundaries (inspired by Workerman's resilience without swallowing errors).**
  Rather than blanket try-catches that mask logical bugs, structural error guards are placed at process
  and event dispatch boundaries:
  1. `TcpConnection` & `HttpServer`: Decoupled `decode` and `onMessage` handlers are wrapped in try-catch.
     Unhandled client exceptions trigger `$connection->onError`, respond with clean 500 JSON or WebSocket error
     frames, and cleanly close the faulting connection while keeping the web daemon and event loop alive.
     `HttpServer::start()` registers `Loop::setErrorHandler()` to absorb unhandled timer/callback throws.
  2. `RpcMode`: Top-level pipe reading in `line()` wraps command execution to ensure any uncaught exception
     returns a structured JSON-RPC failure response (`{"id": ..., "type": "response", "success": false, "error": ...}`)
     rather than crashing child agent processes.
  3. Providers: a transport failure is worded as Node's fetch words it — `Connection error.` /
     `Request timed out.` before the response for Anthropic and OpenAI (`SdkRequest`), `fetch failed`
     for Gemini and Mistral, `terminated` mid-body — so upstream's retryable patterns
     (`Pig\Ai\Utils\Retry`) recognise it and the session retries.
- **Unified Zero-Dependency Logger (aligned with smart-book OmniPHP\Logger specifications).**
  `Pig\CodingAgent\Logger` (aliased as `Pig\Logger`) provides a static, zero-dependency logging suite:
  - 5 log levels with ANSI terminal colors: `VERBOSE` (34 blue, 0), `DEBUG` (36 cyan, 1), `INFO` (32 green, 2),
    `WARNING` (33 yellow, 3), `ERROR` (31 red, 4).
  - Configurable priority threshold via `PIG_LOG_LEVEL` or `LOG_LEVEL` (default: `INFO`).
  - Automatic daily log rotation (`~/.pig/agent/logs/pig-YYYY-MM-DD.log`) with configurable retention (default: 5 days,
    `PIG_LOG_KEEP_DAYS`).
  - Safe console toggling (`setConsoleOutput(false)`) during interactive TUI sessions to prevent screen buffer
    corruption while maintaining persistent disk logs.
  - Standard helpers: `dump($label, $data)`, `time($label)`, and `timeEnd($label)`.

`Pig\Async` has no counterpart in *upstream* at all — JS ships an event loop, PHP does not. It has a
reference all the same: it is read against workerman's `EventInterface` in the traps below, which is
where the three deliberate absences, the two places pig is ahead of it, and the one real gap are.

### `Future` + `Deferred` is the Promise, and `then()` is what fibers make unnecessary

Asked directly whether a fiber could be wrapped in a Promise class, the answer is that it already
is: `Future` is the read side, `Deferred` the write side, which is the promise/resolver split, and
`Future`'s own docblock says what it stands in for. What fibers make *unnecessary* is `.then()` —
that exists in JavaScript because a JavaScript function cannot stop in the middle, and `await()`
gives straight-line code instead. Adding `then()` would put two async styles in one codebase, half
the calls reading `$x = f()->await();` and half `f()->then(…)`, which the rule at the top of this
file forbids.

**The one genuinely inexpressible piece is the combinators** — `all`, `race`, `any`. Those are not
syntax sugar that a fiber replaces: "wait until all three finish" needs a counter and a shared
`Deferred`, written once. They are **not here**, and the reason is this project's usual standard
rather than an oversight: nothing in pig waits on more than one thing at a time. Outside
`packages/async` there is exactly one use of `Future::` at all — `Agent::waitForIdle()`'s
`Future::complete(null)`.

So this is the marker for the day that changes, because the shape of the API should be decided by
its first caller and not before. **The case to expect is fanning out to several providers at once**
— a `--model 'anthropic/*'` scope, a race between a fast model and a good one, or a settings screen
probing every signed-in provider's key. Any of those wants `all()` or `race()` on `Future`, and
that is new public surface in `Pig\Async`, so it is the developer's call: ask before adding it, and
write it once rather than letting the first caller hand-roll a counter of its own — which is this
file's commonest find, arriving early for once.

**The rule has a second edge, and it is the one that gets missed:** where upstream is *working
around* something JavaScript does not have, the port is the PHP call, not the workaround.
`Changelog` was written with upstream's split-into-three-and-subtract version comparison before
`version_compare()` replaced it, and the hand-rolled one was wrong about `0.2` and `0.2.0-beta`.
Copying the arithmetic is not the same as porting the behaviour. Same story as `Graphemes::split()`
being one `preg_match_all` where upstream needs `Intl.Segmenter` and a package.

## Where pig's TUI differs from upstream on purpose

pig follows upstream `main` (AGENTS.md); these are the developer's choices that a port must keep.

- **The loader shows how long it has been running**: `── ⠏ Working · 16s ──` (`· 1m15s` past a
  minute) — the turn, `/compact`, an automatic compaction, a branch summary and their retries
  (`InteractiveMode::showLoader(timer: true)`, `Loader::withTimer()`). Upstream's says `Working` and
  nothing else. Taken out in 0.6.75 when the TUI was aligned with upstream, and put back at the
  developer's request.

- **A resize re-wraps what is on screen first** (fullscreen mode). Upstream renders a scroll view's
  content whole every frame, and at a new width that means every message and tool call wraps its
  text again: a frame costs as much as the conversation is long. Measured on one session of 1,670
  tool calls (34,000 rows) at 120 columns: 270–320ms a frame in pig, 640–870ms in upstream pi 1.5.2
  on Node 22 — while the window is being dragged, so neither drew more than a frame or two of the
  drag. With a 1M-token context a session reaches that size before it is ever compacted.
  pig asks the content for the rows in view (`ViewportAware::renderWindow()`, called from
  `Layout`'s scroll node); `WindowedContainer` — the transcript and the document around it — draws
  the children that fill those rows and answers the others as they were last drawn, which keeps
  every child's height and so the scroll position. `TuiAltScreen` then re-wraps the rest
  (`refine()`) 120ms after the width last changed, 8ms at a time, moving a scrolled-up view by
  what changed above it. The same session: 20–25ms a frame, 39 of 40 frames of a drag.
  The developer's choice, made after measuring upstream. `render()` is unchanged, so regular mode,
  the transcript printed on exit and anything else that renders the tree get every row at the
  width they asked for. Not covered: a change that invalidates every child at the *same* width
  (a theme change, expanding all tool output) still renders them all.

- **The scrollbar remembers the rows it cut** (fullscreen mode). `Layout::replaceScrollbarCell()`
  cuts a row at the bar's column — four passes over the row — and a scroll frame paints the bar over
  every row in view. With upstream's view-only frames (#11968) that was what was left of a wheel
  frame: 5.9ms of 9.6ms on a 2,800-message session at 198×43, where V8 slices fast enough not to
  notice. A notch moves the view three rows, so most rows come back the next frame; the cut is
  remembered by its arguments (1,024 rows, then it starts over), and the frame took 4.1ms. Nothing
  but the arguments goes into the answer. The developer's choice, made after measuring.

- **Quitting fullscreen prints the transcript in the write that leaves the alternate screen**
  (`fullscreenExitOutput: "transcript"`, the default). Upstream's `stopInteractiveTui()` moves the
  tree to a regular renderer: `switchTuiMode()` leaves the alternate screen in a write of its own,
  invalidates every component, and `renderNow()` renders the whole conversation again before the
  second write. In between the terminal shows the normal screen as it was before pig started, for
  as long as that render takes — in PHP, on a long conversation, a visible jump on every `/quit`.
  pig stops the fullscreen renderer without `preserveScreen` instead, and
  `TuiAltScreen::afterTerminalStop()` (upstream's own, unused by upstream's quit) renders the
  document from the components' own caches, then leaves the alternate screen and prints it in one
  synchronized write. It renders the children as a regular renderer would (`parent::render()`),
  not the layout root: the root's `VStack::render()` gives the transcript its basis, 0, and
  printed only the input dock — which is why upstream's quit could not use it as it was. `TuiBase::stop()` flushes after it, since that write comes after the
  terminal's own flush. The developer's choice, made after comparing with upstream `main` on
  2026-11-19, where the quit path is unchanged since #7555.

## Extensions

`ext-mbstring`, `ext-json`, `ext-openssl` and `ext-pcre` are required and are in every build worth
running. `pig/tui` additionally requires **`ext-pcntl`**, because SIGWINCH is the only way to learn
that the window was resized; without it the UI would draw at the startup width forever, so
`ProcessTerminal` refuses to start rather than doing that quietly. `ext-intl` is deliberately *not*
required — see [Five upstream dependencies that are not needed here](design/tools.md#five-upstream-dependencies-that-are-not-needed-here).

**`shellPath` in the settings names the shell**, which is upstream's key and was a key pig stored
and nothing read — the `terminal.showImages` shape again. It earns its keep on macOS: `/bin/bash`
there is **3.2**, with no `mapfile` and no `${var^^}`, and `Shell::resolve()` prefers `/bin/bash`, so
installing a homebrew bash 5 does nothing without it. `~` and a `file://` URL are expanded
(`Settings::shellPath()`, upstream's `normalizePath()`), and a path that is not there is **refused by
name** (`Custom shell path not found: …`) rather than falling back to `/bin/bash`, because the
fallback is the bug the setting was written to work around. `Shell::useShellPath()` is static for `Models::register()`'s reason: `bash`, a typed
`!command` and a hook's `exec()` all reach one shell, and a shell only some of them could see is a
shell that works until you use another door.

**One required external binary: `stty`.** PHP core has no termios binding and ext-pcntl does not
add one, so raw mode and the window size go through `proc_open('stty …')` against `/dev/tty`.

Everything else is optional and probed, never assumed. `Pig\Tui\Process::capture()` answers
`null` for a missing program exactly as it does for an empty result, because the caller does the
same thing either way — "this machine has no `wl-paste`" is a capability, not an error:

| Binary | For | Where |
|---|---|---|
| `pbpaste`, `pngpaste`, `osascript` | clipboard text and images | macOS |
| `wl-paste`, `xclip` | clipboard text and images | Wayland, X11 |
| `termux-clipboard-set`, `termux-clipboard-get` | clipboard text | Termux, with the Termux:API app and its `termux-api` package; without them a copy goes out as OSC 52, which Termux's own terminal takes — upstream sends nothing there, so copying worked only with both installed |
| `powershell.exe`, `wslpath` | clipboard images | WSL |
| `fd` | the `@` file picker in `pig/tui` | anywhere; `@` offers nothing without it |
| `ext-gd` (an extension, not a binary) | fitting an image inside the provider's limits | anywhere; without it ImageMagick below |
| `magick`, or `convert` (ImageMagick 6) | fitting an image inside the provider's limits where PHP has no GD (Termux's) | the installer installs it, or Termux's `php-gd`, when GD is missing; with neither, an in-limits image goes through and an oversized one is left out, saying what is missing |

**`fd` and `rg` are required by the `find` and `grep` tools**, as upstream requires them. A PHP
walk with `.gitignore` support was written and measured first — about 220ms over a 100k-file
tree against fd's ~40 — and then deleted: matching upstream's search semantics exactly is worth
more than the saved dependency, and two implementations that can disagree about which files
exist is a bug the model would have to debug.

`ensureTool()` is ported too, so the same thing happens as in pi: `ExternalTool` looks in
`~/.pig/agent/bin/`, then the PATH (knowing that Debian calls `fd` `fdfind`), and only then has
`ToolInstaller` fetch the release from GitHub. Two differences, both of which upstream has at
HEAD or would be better for: `PIG_OFFLINE=1` turns fetching off, and the download says what it
is pulling and from where **before** it starts, because an executable arriving from the
internet should not arrive quietly. Nothing checks a signature — neither project publishes
one — so this trusts GitHub and those two repositories exactly as far as upstream does.

The archive names are upstream's table, copied per tool rather than tidied into one rule.
The two projects do not publish the same Linux builds — ripgrep has an x86_64 musl build but
only a gnu one for aarch64, fd publishes gnu for both — so a shared rule names an archive that
does not exist, which is a 404 at download time on a machine nobody is watching. `archive()`
and `url()` are public so the naming can be tested without a download; that was the only way
the first version's wrong names could have been caught.

The download goes through `pig/ai`'s own HTTP client, which grew `HttpClient::follow()` for it:
a release URL is answered with a 302 to GitHub's object store, and a streaming API never
redirects, so `send()` keeps its single-request behaviour and only downloads pay for the loop.

## The shell tools: one engine, a structured result, and the session in the environment

`Tools\ShellTool` is upstream's `createShellToolDefinition()` and the engine under both `bash`
(`BashTool`) and `powershell` (`PowerShellTool`); only the shell, the label and a command wrapper
differ. `BashTool`'s options are upstream's: `commandPrefix`, `shellPath`,
`exposeSessionEnvironment`, `sessionEnvironment` and `spawnHook` (a closure over a `SpawnContext`
{command, cwd, env} that may rewrite what is spawned). A timeout of zero or less, or above
2147483.647 seconds, is an error, and so is a working directory that is not there.

- **Two results, as upstream returns them.** The model reads text cut to 2000 lines / 50KB; a
  programmatic caller gets `structuredContent` matching `ShellTool::OUTPUT_SCHEMA` — `{output,
  truncated, full_output_path?, exit_code, wall_time_seconds}`, `output` up to 1 MiB (head and tail
  512 KiB around an omitted marker, from `Run::fullOutput()`). `AgentToolResult::$structuredContent`
  and `AgentError::$structuredContent` are agent-core's; `Ai\Tool::$outputSchema` is never sent to a
  provider; neither is written to the session (`details` is). `ExtensionGuardedTool` keeps `structuredContent`
  unless a hook replaced the content. A non-zero exit is an error to the model and still carries it.
- **The session is in the command's environment.** `Tools\SessionEnvironment` sets `PIG_SESSION_ID`,
  `PIG_SESSION_FILE`, `PIG_PROVIDER`, `PIG_MODEL` and `PIG_REASONING_LEVEL` (upstream's `PI_*`) on each
  command, re-read per command so a model switched between two commands reaches the second, and
  strips inherited copies. Not for `!` / `!!`, and a tool an extension builds gets none unless it is
  given `sessionEnvironment`. `bin/pig` also sets `PIG_CODING_AGENT=true` and `AI_AGENT=pig` at start,
  so every child knows — RPC included.
- **`powershell`** is in `ToolSet::ALL`, not the defaults (`--tools`, `defaultTools: ["+powershell"]`);
  `Shell::powerShellConfig()` prefers `pwsh.exe`, then `powershell.exe`; on anything but native Windows
  a call fails with upstream's "only available on Windows". **Untested on native Windows.**
- **Which bash** is `Shell::resolve()`, upstream's `getShellConfig()`: `shellPath` first, refused by
  name when missing (`Custom shell path not found: …`); on Windows Git Bash under `ProgramFiles` /
  `ProgramFiles(x86)`, then `bash.exe` on `PATH`; elsewhere `/bin/bash`, then `bash` on `PATH`, then
  `sh`. pig's old fixed Homebrew and `/usr/local` candidates are gone — `shellPath` is the way to a
  newer bash.

Rule: a new shell-shaped tool is a `ShellTool` configuration, not a copy of `BashTool`.

## Environment variables are `PIG_*`, and only `PIG_*`

Every variable upstream reads as `PI_X` is `PIG_X` here, with **no `PI_` fallback**: two names for one
switch is how a setting ends up on in one shell and off in the next. No compatibility spelling is
kept, as none was for `~/.pig` → `~/.pig/agent`.

- **Renamed**: `PIG_HOME` → `PIG_CODING_AGENT_DIR` (upstream's `PI_CODING_AGENT_DIR`, `~` expanded as
  `getAgentDir()` does), `PI_CACHE_RETENTION` → `PIG_CACHE_RETENTION`, `PIG_TUI_TRACE` →
  `PIG_TUI_WRITE_LOG`. `PIG_CLEAR_ON_SHRINK`, `PIG_HARDWARE_CURSOR`, `PIG_OFFLINE` (`1`/`true`/`yes`),
  `PIG_PROGRAM_STATUS`, `PIG_HYPERLINKS`, `PIG_IMAGE_PROTOCOL`, `PIG_TRUE_COLOR` and
  `PIG_OAUTH_CALLBACK_HOST` no longer fall back to their `PI_` names.
- **Not read at all**, because upstream reads none of them: `PIG_MODEL`, `PIG_PROVIDER`,
  `PIG_THINKING`, `PIG_TUI_MODE` and `PI_MODEL`, `PI_PROVIDER`, `PI_REASONING_LEVEL`, `PI_TUI_MODE`
  (`CodingAgent::session()` lost its `environment:` parameter). `ALL_PROXY` is not read either.
- **New, upstream's**: `PIG_PACKAGE_DIR` (`Config::packageDir()`, where `CHANGELOG.md` is),
  `PIG_TUI_ESC_TIMEOUT` (ms a lone ESC waits; 100 over SSH, else 10), `PIG_SKIP_VERSION_CHECK`,
  `PIG_SHARE_VIEWER_URL`, `PIG_CLIPBOARD_OSC52=1` (a copy also goes to the terminal as OSC 52, for
  a remote client without SSH markers). `--offline` sets `PIG_OFFLINE=1` and `PIG_SKIP_VERSION_CHECK=1` for the run.
- **New, pig's own**: `PIG_SHARE_SERVER`, where `/share` keeps a session (default
  `https://pigagent.dev`; see "Sharing on pigagent.dev"). `PIG_STALL_LOG=1` logs every moment the TUI loop is held for 0.3s or more
  (`Loop::watchStalls()`) to `~/.pig/agent/logs` — how long, which callback, where the coroutine it
  resumed had suspended (each coroutine's own suspension, kept per fiber: the last suspension of any
  coroutine named whatever else was waiting) and where it suspended next, which brackets the slow
  code, and how many cycle-collector runs fell inside and for how long, with the memory held — what
  a stall the bracketed code does not explain comes down to. A coroutine held before its first
  suspension has no `resumedFrom` and is named after the closure it runs (`Async.php:94 →
  ModelRefresh.php:120`), since `Async::spawn()`'s starter is the same callback for all of them.
  Web shares one loop across all terminals and tabs. Its warning threshold is 100 ms by default,
  20 ms with `PIG_STALL_LOG=1`; at 500 ms it reports an error.
  Watching stops when the interactive mode stops: quitting has no screen to keep responsive.
- **Set, not read**: `PIG_CODING_AGENT=true` and `AI_AGENT=pig` for every child, and the
  `PIG_SESSION_*` / `PIG_PROVIDER` / `PIG_MODEL` / `PIG_REASONING_LEVEL` a shell command is given
  (see the shell tools above). The last three share names with the dropped config variables; they
  describe the session to a command and are never read back.

The one `PI_` pair still read is pi's own directory (`PI_CODING_AGENT_DIR`, then `PI_HOME`), because
that is about finding pi's files, not about configuring pig.

## Reaching the provider through a proxy

`Ai\Http\Proxy` has **no upstream counterpart, and is not optional** where pig runs. Node's
`fetch()` is undici, which reads `HTTPS_PROXY` through an agent somebody else wrote; PHP's streams
connect to the address they are handed and to nothing else. On a network where
`api.anthropic.com` is unreachable directly — the developer's, among others — pig without this does
not talk to a provider at all, so "direct" is not a worse route, it is no route.

Two protocols, because a local Clash or v2ray offers both and people use whichever port they
remember: **HTTP CONNECT** (RFC 9110 §9.3.6) and **SOCKS5** (RFC 1928, with RFC 1929 for a
password). `--proxy <url>` first; otherwise the environment as upstream's undici `EnvHttpProxyAgent`
reads it — an `https://` target through `https_proxy`, else `HTTPS_PROXY`, else the plain-HTTP one;
an `http://` target through `http_proxy`, else `HTTP_PROXY`, else directly — with `httpProxy` in the
person's settings (upstream's key, never the project's) filling an unset `HTTP_PROXY` / `HTTPS_PROXY`
(`applyHttpProxySettings()`). `ALL_PROXY` is curl's, not undici's, and is not read. `no_proxy` matches
`*.example.com` and `.example.com` alike; a non-empty `proxy.bypass` replaces it and an empty one
leaves it alone. `--no-proxy` ignores all of it.

**The order inside `Proxy::open()` is the security property, not an implementation detail.** The
TCP connection goes to the proxy with TLS *off*; TLS starts only after the proxy has said the far
end is open, and it verifies the **provider's** certificate. That is why `Socket::enableTls()` had
to become public, and why it sets `peer_name` itself: a tunnelled socket was dialled to the proxy
and would otherwise be checked against the proxy's name. The proxy carries pig's bytes and can read
none of them.

Eight decisions worth the words:

- **A hostname is sent as a hostname**, so the *proxy* resolves it — `socks5h` behaviour for the
  `socks5` spelling too, deliberately. In the network that makes a proxy necessary, the local
  resolver is the other thing that does not work, and a name resolved here would already be the
  wrong address by the time the proxy saw it. `ProxyTest` asks for `provider.invalid` throughout:
  by RFC 2606 it cannot resolve, so a version of this that resolved locally fails the test rather
  than passing for the wrong reason.
- **Loopback is always direct, and that is not a convenience.** pig's own OAuth callback listens on
  `127.0.0.1:8085`; a tunnel through a proxy to reach the machine pig is on cannot work. It also
  means the whole test suite keeps talking to its own servers.
- **Nothing reads the environment on its own.** `bin/pig` and `bin/pig-ai` each do it once. The
  first draft had `HttpClient` do it in its constructor, and every test in this container — which
  has `HTTPS_PROXY` set — would then have tunnelled through the container's own agent proxy.
- **The default is process-wide**, which is `Models::register()`'s shape and for the same reason:
  `new HttpClient()` appears in thirteen places — five providers and four OAuth flows among them —
  and none of them is handed one. A provider that reached the network directly while the rest
  tunnelled would work right up until somebody switched to it.
- **A bad proxy URL is fatal at startup.** Falling back to a direct connection would report the
  *provider* as unreachable and send somebody looking at the wrong machine.
- **An unreachable proxy says it was the proxy.** The first version's message was `Cannot connect to
  127.0.0.1:7890`, which never says whose address that is; it now reads `Cannot reach the proxy
  socks5://127.0.0.1:7890: … (asked for api.anthropic.com:443)`.
- **`describe()` never prints the password**, and it is what every error message above uses.
- **`https://` as the proxy's own scheme is refused by name.** TLS to the proxy with TLS to the
  provider inside it is two crypto layers on one stream and
  `stream_socket_enable_crypto()` does one. Every proxy that speaks `https://` also speaks
  `http://` or `socks5://` on another port, so naming it *is* the fix. SOCKS4 is refused too: it
  cannot carry a hostname, which is the one thing that matters here.

An `http://` target is tunnelled with CONNECT rather than sent in absolute form: every provider pig
talks to is `https://`, and a plain-HTTP endpoint is usually a local server the loopback rule or
`no_proxy` sends direct anyway.

The tests forward for real, through `test/TunnelServer.php` — a loopback proxy that speaks both
protocols — because a handshake can be byte-perfect and still leave one byte unread on the socket.
That was not hypothetical: deleting the read of SOCKS5's bound address makes four tests fail with
`Malformed status line: "  8HTTP/1.1 200 OK"`, which is the bound address arriving where the
response was meant to be. Asserting only on the bytes pig *sends* would have passed.

## HTTP/3 is not implemented

Weighed after HTTP/2 and left, on purpose. Read this before starting it again.

- **PHP's OpenSSL streams cannot carry QUIC.** QUIC embeds the TLS 1.3 handshake in its own packets, and PHP
  exposes no way to do that, so it would mean TLS 1.3 written in PHP (handshake, key schedule, certificate
  chain, AEAD) plus QUIC's transport (packet number spaces, packet and header protection, loss recovery,
  congestion control, two levels of flow control, connection ids, retry) plus QPACK and HTTP/3 framing —
  five to eight thousand lines, an order of magnitude beyond `Http2\`, with a hand-written TLS in it.
- **Node does not do it either.** undici's `fetch` has no HTTP/3; the port's rule is upstream's behaviour, and
  this would go past it.
- **It buys little here.** A model request is one long connection, and HTTP/2 with the connection kept already
  removes the handshake; what HTTP/3 adds (one round trip fewer, no head-of-line blocking, connection
  migration) shows on lossy mobile links, not on an API call.
- **It does not reach where pig goes.** HTTP CONNECT and SOCKS5's TCP tunnel carry no QUIC (SOCKS5 UDP
  ASSOCIATE is rarely offered), and finding out a server speaks it needs `Alt-Svc` or an HTTPS DNS record and a
  fallback for networks that drop UDP. Bedrock does not offer it.
- **`ext-curl` is no way round.** It would need a libcurl built with ngtcp2 or quiche, and PHP exposes no socket
  callbacks to put it on the loop (see the HTTP transport row).

Reconsider if Node's `fetch` gains HTTP/3, or PHP's OpenSSL streams can do QUIC.

## Packages: upstream's package manager, with Composer where upstream has npm

`pig install | remove | update | list | config`, `-e <source>` and the `packages` setting are
upstream's `package-manager.ts` + `package-manager-cli.ts` + `config-selector.ts`, ported into
`packages/coding-agent/src/Packages/`, `Cli/PackageCommands.php` and `Cli/ConfigSelector.php`,
with the developer's three decisions on what PHP changes:

- **`composer:` in `npm:`'s place, and `npm:` refused by name.** `composer:vendor/name[@<constraint>]`
  is upstream's `npm:name[@version]` line for line: one shared Composer project per scope
  (`~/.pig/agent/composer`, `.pig/composer` for `-l`, `tmp/extensions/composer/<hash>` for `-e`)
  where upstream keeps its npm root, `composer require` / `composer remove` for install / remove,
  an exact version pinned and left by `update`, identity by name. The two reasons this was once
  reserved both have answers: Composer is how pig itself is installed, so it is on the machine,
  and the project's `composer.json` **replaces `pigagent/pig`** — upstream's `--omit=peer` — so a
  package that requires pig never puts a second copy in `vendor/`, whose autoloader (Composer
  prepends it) would otherwise win for every `Pig\` class the host had not loaded yet. Plugins
  are blocked (`allow-plugins: false`), since pig runs nothing a package brings. A missing
  Composer is refused by name rather than read as a failed install.
- **The manifest is `composer.json`'s `extra.pig`**, upstream's `package.json` `pi` key under the
  place composer keeps what is not its own. Same four fields, same globs and `!` / `+` / `-`
  patterns. No `composer.json` → the conventional `extensions/ skills/ prompts/ themes/`.
- **pig runs nothing inside a git or local package.** Upstream runs `npm install` in a cloned
  package; pig requires `vendor/autoload.php` beside an extension (or one level up) when the
  author shipped it, and otherwise loads the PHP that is there. A `composer:` package's libraries
  are the shared project's `vendor/`, which `ExtensionLoader` finds above the last `/vendor/` in
  the extension's path. `Pig\*` comes from the host and a git or local package's `require` must
  not name `pigagent/pig` — the docs say so; nothing checks.

What is upstream's to the line: the source grammar (`PackageSource`, `hosted-git-info`'s
shorthand table replaced by the five hosts a source string can use), the install layout
(`~/.pig/agent/git/<host>/<path>`, `.pig/git/…` for `-l`, `tmp/extensions/git/<hash>` for
`-e`), identity (host + path for git, resolved path for local), the two-scope reconciliation with
`autoload: false` deltas, the filters (`PackageFilter`), `ensureGitRef`'s fetch-then-reset and
the `@{upstream}` / `origin/HEAD` fallback, the CLI's parser and every refusal, `list`'s output,
and the startup `ls-remote` check (`PackageUpdateCheck`).

Where `composer:` differs from upstream's npm, and why: **an installed constraint is matched by
what the project was asked for**, not by what is installed — upstream checks the installed
version satisfies the range; here `resolve()` re-requires when the project's `require` holds a
different constraint than the settings, because comparing an installed version against a range
would be a second constraint solver beside Composer's. **The update check is two Composer
questions**: with a constraint, `composer update <name> --dry-run` (what `update` would actually
do); without one, `composer outdated <name>` (any newer release, since `update` requires the bare
name again). `composer outdated` alone reports the newest version and ignores the constraint.
Tests reach a path repository through `COMPOSER_HOME`'s `config.json` with Packagist switched off,
the way the git tests reach a bare repository through `GIT_CONFIG_*`.

What is not: **`.gitignore` is not read while discovering a package's files** — upstream uses
the `ignore` package; pig skips dot entries, `vendor` and `node_modules` and stops there, the
developer's call after weighing a port. A git-installed package is a clone, and a clone holds no
gitignored file to hide, so there the rule does nothing; a local-path package with its author's
drafts in it says what to leave out with the manifest's `!` patterns, which upstream has too. And
upstream's own matcher is not git's semantics either (`prefixIgnorePattern()` re-roots each nested
file's patterns), so porting it would be a third notion of "ignored" beside git's and `fd`'s.
**`resolve()` covers the packages
only**: the top-level `extensions` / `skills` settings and the auto-discovered directories stay
with the four loaders, which already had them, and a package's resources are appended after
theirs — `ResolvedPaths::rank()` is upstream's order, and "first wins" in each loader does the
rest. For the same reason **`pig config` shows package rows and the built-in extensions only**:
upstream's `toggleTopLevelResource()` has nothing to stand on here, and that `origin ===
'top-level'` arm is left out of `ConfigSelector` rather than carried as code nothing reaches; the
Built-in rows are upstream's (see [Built-in extensions](design/extensions.md#built-in-extensions)). What is there is upstream's to the line: the two write scopes on Tab, `+path` / `-path`
written into the package's entry, the project's inherit → load/unload cycle with an
`autoload: false` delta made and removed as needed, dimmed inherited rows, the search box.
**`update` keeps pig's own half**: `--extensions` also refreshes the bundled
extensions' copies under `~/.pig/agent/extensions` (`SelfUpdate::updateExtensions()`), which are
not packages and have no other updater — all but the four built-ins, which are not copied at all.

**Where the resources go in:** `bin/pig` resolves once trust is known (`$resolvePackages`),
hands the extension files to `ExtensionLoader::load(packageExtensions:)` — loaded last, in the
same `EventBus` as everything else — and the rest to `CodingAgent::session(packageResources:)`,
which appends skills (`Skills::fromFiles()`, by name, the local one winning), prompts
(`SlashCommands::fromFiles()`) and themes (`Themes::setPackageThemeFiles()`, listed after the
directories).

**`-e <source>` is upstream's temporary package**: every value goes through
`PackageManager::resolveExtensionSources(temporary: true)` — a git source is cloned under
`<home>/tmp/extensions/git/<hash>` and refreshed when unpinned, a directory with the package
shapes is read as a package, a file or a bare extension directory as one extension — and nothing
is written to the settings. The extensions go to the loader as the CLI paths; the skills, prompts
and themes join the configured packages' in `bin/pig`'s `$resolvePackages`. `Arguments::SHORT`
gained `e` for it.

**Local paths in the settings are relative** — `Paths::relativeTo()`, Node's `path.relative()` —
because a project's `.pig/settings.json` is committed and `../tools` is the same directory on every
checkout where an absolute path is one machine's. The developer's call, after a first version wrote
absolute paths for anything outside the settings directory.

Tests: `PackageSourceTest` (upstream's `git.test.ts` cases), `PackageManagerTest` (local
packages, manifest, filters, both scopes, and git against a bare repository reached through
`GIT_CONFIG_*` `url.<dir>.insteadOf`, so no network), `PackageCommandsTest` (the parser),
`ConfigSelectorTest` (what a toggle writes, in each scope).

**`pig <name> …` is a package's own command, declared in its manifest** — pig's own; upstream's
extensions add slash commands and flags, never a word after `pi`. The developer asked for it so a
package that runs a service (`pig-vless`) can be started on a server with nobody in a session:
`pig vless start -d`. `extra.pig.cli` maps a name to a file in the package that returns
`fn (array $args, Cli\CliContext $cli): int` (`PackageManifest::$cli`, `Cli\PackageCli`). Three
things decided:

- **Declared, not `registerCliCommand()` from the factory.** Telling `pig vless start -d` from
  `pig fix the bug` has to happen before `Arguments::parse()` (`-d` is an unknown short option, an
  error there), and asking the extensions would run every factory twice — once to look, once for the
  session — which is an MCP server connected twice (`ExtensionLoader::load()`). Reading the packages'
  `composer.json` runs nothing. So a single-file extension in `~/.pig/agent/extensions` cannot add
  one; a package can, and `pig install ./dir` makes any directory one.
- **After pig's own subcommands, and the project's packages only once trusted.** `auth`, the
  package commands, `web` and `mcp` are matched first, so none can be taken over; the project is
  not asked about, because a command is not a session and a cloned repository must not decide what
  `pig vless` runs. The first package to declare a name has it; the file must be inside the package.
- **`start -d` is `Cli\Daemon`, the recipe `pig web start -d` already had**, moved out of
  `WebDaemon` rather than copied: `CliContext::daemon()` gives a command `<home>/<name>.pid` and
  `.log`, and the background process is the same command exec'd (`[$cli->binary, $name, 'start']`).
  That exec'd process finds its own pid in the pid file — written before the exec — so a command's
  "already running" check skips `getmypid()`; `pig-vless` found it.

- The gallery at pigagent.dev/packages is GitHub topic `pig-package` (the smart-book site's
  `PigPackageGalleryService`), not anything pig reads; `extra.pig.image` / `extra.pig.video` exist
  only for it, so `PackageManifest` does not parse them — do not add write-only fields for the site.

## Version floor: PHP >= 8.3

`Fiber` arrived in 8.1 and the whole async runtime rests on it, so 8.1 is the absolute floor;
8.3 is the floor actually declared, because 8.1 is end-of-life and 8.2 loses security support at
the end of 2026. **`require.php` in the root `composer.json` is the source of truth**, because that
is the one Composer reads — the five under `packages/` declare their own and are structure
documentation now rather than manifests; see the Packagist entry in the traps. This line said "the
three composer.json files" for as long as there were three, and by the time anybody looked there
were six and only one of them was load-bearing.

Off-limits until the floor moves, even though the dev machine runs 8.4:

| Feature | Since |
|---|---|
| Property hooks, asymmetric visibility (`public private(set)`) | 8.4 |
| `new Foo()->bar()` without parentheses | 8.4 |
| `array_find` / `array_find_key` / `array_any` / `array_all` | 8.4 |

Where 8.4 would express something better, say so in a comment rather than leaving it unexplained —
`FutureState` reads that way, since on 8.4 its readers would collapse into `public private(set)`.

Verify against the floor, not just the dev version — `php8.3 test/lint.php`. That does two things,
because `php -l` only parses:

- linting with the **floor's own binary** rejects 8.4-only *syntax* at parse time;
- a grep catches 8.4-only *functions*, which `php -l` never resolves. `array_any()` lints clean on
  8.3 and fails only on the line that reaches it.

Neither catches a **missing `use`**: an unimported class is resolved at run time too, and shows up
only on the code path that touches it. Exercise every branch — `ThinkingStartEvent` went unimported
and only the thinking test found it.

## Configuration schemas: the JSON is the source

Upstream writes its configuration schemas in typebox (`settings-schema.ts`, `compat-schema.ts`,
`theme-schema.ts`, …), validates with `Compile(schema)` at runtime and generates the published
`schemas/*.schema.json` from the same objects. pig has no typebox and adds no package for it, so the
files in `packages/coding-agent/schemas/` are kept by hand and are the source: `ConfigSchemas`
reads them, `SchemaErrors` (typebox's `Errors()` written out — its keyword order, its `en_US`
messages, its eight-error cap) checks `models.json` and themes against them, and the error messages
are upstream's. What generation guaranteed upstream, `ConfigSchemasTest` checks instead: keybinding
ids and descriptions against `Keybindings::keybindingDefinitions()`, theme tokens against
`ThemeJson::COLOR_TOKENS`, settings defaults against what `Settings` answers for an empty file, the
key grammar against `Keys::isKeyName()`, and `SchemaErrors` against typebox itself through
`test/fixtures/schema-errors.json`, documents and the errors typebox 1.3.27 gave for them.

Where pig's schemas differ from upstream's: the `$id`s are `https://pigagent.dev/schemas/…`; the
settings schema leaves out what pig does not read (`npmCommand`, `enableAnalytics`, `trackingId`,
`deviceId`, the legacy `queueMode` and `websockets`) and adds pig's own keys (`fallbackModels`,
`disabledExtensions`, `toolExposure`, `proxy.bypass`, `update.check`, the legacy
`tui.mode`); the key grammar also reads `control`, `option`, `cmd`, `command`, `meta`, `pageup` and
`pagedown`; `mcp.schema.json` (upstream #12563) has no `auth` field and no project override entries,
which pig's MCP does not read, and its `authServerMetadataUrl` is https only, as `McpServers::validate()`
has it. A change to a setting, a binding, a theme token, a `models.json` field or an `mcp.json` field
is a change to the schema file in the same commit; the test names the file when it is forgotten. The files must be
uploaded to pigagent.dev for the `$schema` URLs to resolve.

`models.json` is checked piece by piece — the top of the file, each provider without its entries,
each `models` entry, each `modelOverrides` entry — so that, as before, an error refuses only what it
is in; upstream refuses the whole file.


## Incognito: a private session, in core

pig's own, after Chrome's incognito window: `pig --incognito` starts a private session,
`/incognito` makes the one on screen private part way through (its file goes to the trash, as
`/discard` sends it), and the web page's "New custom session", with Private chosen, starts a
`--incognito` child for a tab of its own. It is about **this machine**: what is sent to the provider is sent all the same, and
the notice says so.

What a private session leaves out: the session file (`AgentSession::goIncognito()` lets go of the
store; the id is kept, so the provider's prompt cache still recognises the conversation); the logs
(`Logger::setFileLog(false)` for the process — a web tab's child is a process of its own) and the
crash records, which are neither written nor marked told; a command's full output past the
truncation, which goes to the session's own `0700` temporary directory and is removed with it at
`dispose()` or at shutdown; and the default model `/login` would have chosen and saved on the
person's behalf. Settings the person changes on purpose — `/settings`, "save as default" in `/model`
and `/thinking` — are still saved: an incognito window keeps the bookmarks you add. The web page does
not keep a private tab among the tabs a reload reopens.

Extensions load as usual and are told: `isIncognito()` on `ExtensionApi`, asked at the moment of
writing because `/incognito` can come part way, and `artifactsDirectory()` on the same API, the place
for what an extension makes for the session — `<agent-dir>/artifacts` ordinarily, the session's
temporary directory in a private one.

**In core, not an extension.** The developer asked whether it should be one; most of it could be, but
the parts that matter most cannot be reached from an extension — the spill path inside `Run`, the
crash handler in `bin/pig`, `/login`'s automatic default, the web daemon's child arguments, the
editor's border — and opening a seam for each would have been more core than the feature itself.

A selected external Agent conversation cannot be converted in place: its remote history and
linked deletion are not pig's private storage. Start a new private session instead.

A private session stays private: `/new` starts another conversation in memory, `/resume` reads a file
without writing to it (another project's is rebuilt for its directory with `CodingAgent::session(…,
incognito: true, resume: …)`, which reads the file and keeps no store), and `/fork` and `/clone`
refuse as they do for `--no-session`. `--incognito` cannot be combined with `--continue`,
`--resume`, `--session`, `--session-id` or `--fork`: like an incognito window, it opens on nothing.

## Changelog versions: `version_compare()`, not upstream's three numbers

Which `CHANGELOG.md` entries are new since the version last seen — pig's own at startup, an
extension's after an update — is `Changelog::newerThan()`, and it compares with `version_compare()`.
Upstream (#11753) reads the first three numbers of the last-seen version and ignores the rest, and a
version it cannot read marks the current one as seen and shows nothing. The developer keeps pig's:

- **A pre-release is older than its release.** After `2.1.0-beta` the `2.1.0` entry is new, because
  the release can carry entries the beta did not have; upstream treats the two as the same version.
- **A setting that is no version shows everything once**, rather than nothing: a typo in
  `settings.json` costs one long changelog instead of silently hiding every entry after it.

## No pi services

pig talks to the providers a person chooses and to nothing of pi's. The developer's rule: no
request goes to a server Earendil runs. So upstream's **Radius** — the `radius.pi.dev` gateway with
its sign-in, its model catalogue, the `pi-messages` wire protocol it speaks and its `/share`
artifacts — is not ported, and the upstream commits that add to it are skipped (`upstream.md`):

- No `radius` provider: no `Models::RADIUS` rows, no `RADIUS_API_KEY`, no `pi-messages` API
  (`Api`, `Stream`, a `models.json` model's `"api"`), no `"oauth": "radius"` on a `models.json`
  provider, no catalogue refresh from the gateway.
- No sign-in: `/login` offers an account or an API key, not upstream's third "Sign in with Radius",
  and `pig auth login` lists no Radius row. An `auth.json` pi wrote with a `radius` entry is left
  as it is and not used.
- No preferred partner shimmer for Radius: `PreferredProviders::IDS` is `['openrouter']`.
- `/share` does not upload to Radius: `sessionShareDestination` is `auto` or `gist`, and a
  `"radius"` pi wrote there shares as `auto` does (next entry).

pigagent.dev is the developer's own server, so it is not a pi service.

## Sharing on pigagent.dev

Upstream's `/share` uploads the session to Radius when signed in, else makes a secret GitHub gist of
the HTML export. pig's default road is its own: the export kept on pigagent.dev, which the developer
runs, with privacy designed in rather than promised.

- **End to end encrypted.** `SessionShare::seal()` gzips the page and seals it with AES-256-GCM
  under a fresh 32-byte key; the body sent is `iv ‖ ciphertext ‖ tag`. The key goes only in the
  link's fragment, `https://pigagent.dev/s/<id>#<key>`, which browsers do not send to the server;
  the viewer page decrypts with WebCrypto. The server, its logs and its backups hold ciphertext.
  Whoever has the link reads the session, as with a secret gist — but GitHub can read a gist.
- **Expiry.** The person picks 30 (default), 7 or 1 days; the server deletes the share then. There
  is no "forever".
- **Taken down sooner.** The upload answers a delete token, kept with the link in `shares.json`
  (`ShareRecords`, mode `0600`, beside `auth.json`); `/unshare` lists this machine's live shares and
  deletes one. A share made elsewhere cannot be deleted from here: the token never left that machine.
- **Credentials are looked for first.** `SecretScan` searches the page for every value in
  `auth.json` (`Auth::storedSecrets()`), every environment variable named like a credential
  (`*_API_KEY`, `*_TOKEN`, `*_SECRET`, `*_PASSWORD`, `*_ACCESS_KEY`), and the providers' key
  shapes, and lists what it found, masked, to redact, send as it is, or cancel. It runs for the
  gist road too, which upstream does not do. It cannot know every secret: the list is a check, not
  a guarantee.
- **`auto` means pigagent.dev; `gist` is chosen.** The developer's call: the encrypted road is the
  safer one, so it is the default; `sessionShareDestination: "gist"` keeps upstream's gist road for
  someone who wants the page on GitHub. `PIG_SHARE_VIEWER_URL` is still the gist viewer;
  `PIG_SHARE_SERVER` points the encrypted road at another copy of the share API.

The server side is pigagent.dev's `POST /api/shares?days=N` (an `application/octet-stream` body; a
size cap; answers `{id, deleteToken, expiresAt}`), `GET /api/shares/<id>` (the ciphertext, until it
expires) and `DELETE /api/shares/<id>` with `Authorization: Bearer <deleteToken>`. It keeps a hash
of the token, not the token.

## Plan usage: `registerUsage()`, drawn by core

pig's own; upstream pi has no usage API. The developer asked for one way to show a subscription's
limits after pig-antigravity and pig-opencode-go-usage had each grown their own command, status
line and web panel, in two looks (one said what was left, the other what was used).

- **An extension only fetches** (`Closure(ModelRegistry): UsageReport`, thrown on failure); the
  registry resolves the runtime's provider auth even in the Web shell without a session. Core draws it:
  `/usage [id]` (`UsageView::text()`), the footer (`Interactive\UsageStatus`, sources registered
  with `status: true`, every `refreshSeconds`, at least 60), and `pig web`'s Usage panel
  (`Usage\UsagePanel`, added by core on the first registration, one lazy section per source).
- **Every bar is what is left** (`UsageMeter::$remaining`, 0–1, refused outside it), coloured
  success / warning / error at a half and a fifth — the look `/antigravity.usage` had first. A
  provider that reports what is used passes `1 - used`.
- **The footer's line is the terminal's only**: the web page draws no status lines and has the
  panel; a print or JSON run ends before a refresh.
- The registry is process-wide like web panels (`ExtensionApi::usageSources()`), forgotten and
  rebuilt on `/reload`.

Provider account management now belongs to core: `Provider(managedAccounts: true)` opts in through
`registerProvider()` and receives a provider-scoped `ProviderAccountAccess`, not the mutable `Auth`.
The former `ExtensionApi::auth()` and `Auth::useSecondStore()` are removed. Account selection is
explicit, not a request retry. Ordinary usage and model requests use `ModelRegistry`.
Native live-event rendering and native cards embedded in historical custom messages have distinct
callers; the historical card factory is not a second execution path.


## A read-only run is enforced by a hook, not by a prompt rule

The system prompt is upstream's, rule for rule, and upstream has no read-only rule — so neither
has pig. What pig had said in two lines is now a `tool_call` hook (`builtin:read-only`,
`extensions/pig-read-only`): when no active tool is `bash`, `powershell`, `edit` or `write`, a call
to a tool that is not read-only is refused with a reason the model can read.

- **Why a hook.** A sentence is advice; a hook is a gate, and it also covers what a sentence could
  not: a tool an extension or an MCP server declared in that run (`--tools read,mcp__db__drop`), which
  no missing declaration settles. Read-only is `ToolSet::READ_ONLY`'s four names or an extension
  tool's `readOnlyHint: true`; a tool that declares nothing counts as writing, as MCP's defaults
  have it. `powershell` counts as a way to write, which pig's first version of the prompt rule got
  wrong.
- **What it cannot do.** `read` with `bash` has no hook: no code tells a read-only shell command
  from a write (`git commit` and `git log` are one word apart). A run that must not write does not
  declare `bash`, as upstream leaves it; the prompt says nothing either way.
- **What it lets through.** `tool_search` and the MCP resource tools say `readOnlyHint: true`
  (the resource tools as upstream's do; `tool_search` because loading a declaration changes
  nothing, and a writing tool it loads is refused when called). `codemode` is let through by
  name: its sandbox cannot touch a file or run a command, and each tool a script calls is a call
  of its own through the hook — so a read-only run keeps the MCP servers codemode reaches.
- **Switchable**, like the other built-ins: `-builtin:read-only` in the `extensions` setting, for
  someone who wants an unannotated MCP read tool in a run with no writing tool.
