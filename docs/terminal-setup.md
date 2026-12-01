# Configure your terminal

Most modern terminals work with pig without additional setup. Use this page when modified keys, scrolling, links, images, colors, or input-method editor (IME) positioning do not behave as expected.

pig uses extended-key protocols so terminals can distinguish combinations such as `Shift+Enter` and `Alt+Enter` from plain `Enter`. Terminal proxies, multiplexers, and built-in IDE terminals can change or discard that information.

## Troubleshooting

| Symptom | Start here |
|---|---|
| `Shift+Enter` submits instead of inserting a line | Your terminal's section below; for tmux, see [Run pig in tmux](/docs/latest/tmux) |
| `Alt+Enter` does not queue a follow-up | [WezTerm](#wezterm), [Alacritty](#alacritty), or [Windows Terminal](#windows-terminal) |
| Fullscreen scrolling is unusually slow | [iTerm2](#iterm2) |
| Links work but show no hover preview | [Ghostty](#ghostty) |
| Inline images or colors are not detected | [Override detected capabilities](#override-detected-capabilities) |
| An IME candidate window appears in the wrong place | [WezTerm](#wezterm) or [IntelliJ IDEA](#intellij-idea-integrated-terminal) |
| Modified keys fail only inside tmux | [Run pig in tmux](/docs/latest/tmux) |

Use `/hotkeys` to inspect pig's active shortcuts. See [Keybindings](/docs/latest/keybindings) to change them.

## Kitty

Kitty supports the required keyboard protocol without additional configuration.

## iTerm2

Regular terminal mode works without additional configuration.

### Fix slow fullscreen scrolling

In fullscreen mode, pig owns the viewport, so iTerm2 sends mouse-wheel reports instead of scrolling native terminal history. Fast trackpad gestures can then move only about one line at a time.

To change this behavior:

1. Open **iTerm2 > Settings > Advanced**.
2. Search for **Trackpad scrolls fast?**.
3. Set it to **No**.

This is an iTerm2-wide setting and can also change native trackpad scrolling. The underlying behavior is tracked in [iTerm2 issue 9619](https://gitlab.com/gnachman/iterm2/-/work_items/9619).

## Apple Terminal

pig enables enhanced key reporting when available. On local macOS sessions, pig reads the modifier state from CoreGraphics through PHP's FFI extension (pig-only; upstream pi has no equivalent):
- **Guaranteed `Shift+Enter` Newline**: Even if Terminal.app forwards `Shift+Enter` as a plain Return (`\r`), pig accurately detects the held Shift modifier and normalizes it to a newline, eliminating accidental message submission.
- **`Command+Enter` Queueing**: `Command+Enter` is bound to `app.message.followUp` next to `Alt+Enter`, so it queues a follow-up while pig works and submits when idle.
- **Hold `⌘` for Shortcuts HUD**: Similar to Blink Shell / iPadOS, holding the Command key on its own for ~0.85s reveals the shortcuts cheat sheet in the overlay, dismissing immediately upon release.

This mechanism activates automatically when pig runs on your local Mac and PHP has the FFI extension. It is off over SSH (`SSH_CONNECTION`, `SSH_CLIENT`, or `SSH_TTY` set), because pig cannot inspect the client's modifier state from a remote machine.

## Ghostty

Add this mapping to Ghostty's configuration if `Alt+Backspace` does not work:

```text
keybind = alt+backspace=text:\x1b\x7f
```

The configuration file is `~/Library/Application Support/com.mitchellh.ghostty/config` on macOS and `~/.config/ghostty/config` on Linux.

Older Claude Code configurations may contain:

```text
keybind = shift+enter=text:\n
```

This sends a raw linefeed, which pig cannot distinguish from `Ctrl+J`. Remove the mapping if an older Claude Code installation is the only reason you added it. pig already binds `Ctrl+J` as a newline alternative, so the mapping may appear to work while still preventing pig and tmux from receiving a real `Shift+Enter` event.

### Open links in fullscreen mode

Links remain clickable in fullscreen mode, but Ghostty does not show its normal hover underline or URL preview while pig captures mouse input. Hold `Shift+Command` on macOS or `Shift+Ctrl` on Linux to use Ghostty's native link handling.

## WezTerm

WezTerm normally reports `Shift+Enter` through xterm extended keys. To enable the Kitty keyboard protocol explicitly, create `~/.wezterm.lua`:

```lua
local wezterm = require 'wezterm'
local config = wezterm.config_builder()
config.enable_kitty_keyboard = true
return config
```

### Forward Alt+Enter on macOS

WezTerm binds `Option+Enter` to fullscreen by default on macOS. To use it for pig's follow-up queue, add this entry to your `config.keys` table:

```lua
{
  key = 'Enter',
  mods = 'ALT',
  action = wezterm.action.SendString('\x1b[13;3u'),
}
```

A complete minimal configuration is:

```lua
local wezterm = require 'wezterm'
local config = wezterm.config_builder()
config.keys = {
  {
    key = 'Enter',
    mods = 'ALT',
    action = wezterm.action.SendString('\x1b[13;3u'),
  },
}
return config
```

### Position an IME candidate window in WSL

If CJK IME candidates do not follow pig's text cursor in WSL, show the hardware cursor:

```bash
export PIG_HARDWARE_CURSOR=1
pig
```

You can instead set `showHardwareCursor` to `true` in pig settings.

## Alacritty

Alacritty normally reports `Shift+Enter`. On macOS, `Option+Enter` can arrive as plain `Enter`. Add this to `~/.config/alacritty/alacritty.toml` to forward it to pig:

```toml
[[keyboard.bindings]]
key = "Enter"
mods = "Alt"
chars = "\u001b[13;3u"
```

Restart Alacritty after changing the file.

## VS Code integrated terminal

VS Code 1.109.5 and newer enable the Kitty keyboard protocol in the integrated terminal by default.

For an older version, add a `Shift+Enter` terminal binding to `keybindings.json`:

```json
{
  "key": "shift+enter",
  "command": "workbench.action.terminal.sendSequence",
  "args": { "text": "\u001b[13;2u" },
  "when": "terminalFocus"
}
```

The user `keybindings.json` file is normally located at:

- macOS: `~/Library/Application Support/Code/User/keybindings.json`
- Linux: `~/.config/Code/User/keybindings.json`
- Windows: `%APPDATA%\\Code\\User\\keybindings.json`

## Zed integrated terminal

Add these bindings to Zed's `keymap.json`:

```json
{
  "context": "Terminal",
  "bindings": {
    "shift-enter": ["terminal::SendText", "\u001b[13;2u"],
    "ctrl--": ["terminal::SendText", "\u001b[45;5u"],
    "ctrl-alt-]": ["terminal::SendText", "\u001b[93;7u"]
  }
}
```

## Windows Terminal

Windows Terminal uses pig's Windows and WSL shortcut defaults. See [Keybindings](/docs/latest/keybindings) for the complete list.

### Forward Shift+Enter

Open Windows Terminal's `settings.json` with `Ctrl+Shift+,` or **Settings > Open JSON file**. Add this object to its `actions` array:

```json
{
  "command": { "action": "sendInput", "input": "\u001b[13;2u" },
  "keys": "shift+enter"
}
```

Fully close and reopen Windows Terminal, then verify that `Shift+Enter` inserts a new line in pig.

### Use Alt+Enter for follow-ups

Windows Terminal binds `Alt+Enter` to fullscreen by default. pig therefore uses `Ctrl+Q` for follow-ups on Windows and WSL.

To use `Alt+Enter` instead, configure Windows Terminal to forward the key and bind `app.message.followUp` to `alt+enter` in pig's `keybindings.json`. See [Keybindings](/docs/latest/keybindings#assign-keybindings).

## xfce4-terminal and Terminator

These terminals cannot reliably distinguish modified Enter keys from plain `Enter`. Custom bindings such as `Ctrl+Enter` or `Shift+Enter` therefore may not work.

Use a terminal with modern extended-key support when you need those shortcuts, such as Kitty, Ghostty, WezTerm, iTerm2, Windows Terminal, or a compatible Alacritty build.

## IntelliJ IDEA integrated terminal

IntelliJ IDEA's built-in terminal cannot reliably distinguish `Shift+Enter` from plain `Enter`. Use `Ctrl+J` for a newline or run pig in a terminal with modern extended-key support.

If an IME candidate window does not follow the text cursor, show the hardware cursor:

```bash
export PIG_HARDWARE_CURSOR=1
pig
```

## Override detected capabilities

pig automatically detects OSC 8 hyperlinks, inline image protocols, and truecolor support. A terminal proxy or multiplexer can make that detection inaccurate.

With hyperlinks, a link in pig's answers shows its text only and opens its target: Cmd+click (Ctrl+click on Linux) in most terminals, a plain click in fullscreen. A file pig made and linked as `[report.pdf](file:///…)` opens in its default app the same way. Without them, the target follows the text in parentheses. pig does not know Apple's Terminal to show hyperlinks; if yours does, set `PIG_HYPERLINKS=1`.

| Capability | Environment variable | Setting |
|---|---|---|
| Hyperlinks | `PIG_HYPERLINKS=1\|0\|auto` | `terminal.hyperlinks: true\|false\|"auto"` |
| Inline images | `PIG_IMAGE_PROTOCOL=kitty\|iterm2\|none\|auto` | `terminal.images: "kitty"\|"iterm2"\|false\|"auto"` |
| Truecolor | `PIG_TRUE_COLOR=1\|0\|auto` | `terminal.trueColor: true\|false\|"auto"` |

Settings take precedence over environment variables. An unset value or `auto` preserves automatic detection.

GNU screen forwards truecolor only with `truecolor on` in `~/.screenrc` (screen 4.7 or later), so pig uses 256 colors when `TERM` starts with `screen`. If you enabled it, set `PIG_TRUE_COLOR=1`.

Only force a capability supported by the complete terminal path. Unsupported escape sequences can corrupt rendering. See [Environment Variables](/docs/latest/environment-variables#pig-process-configuration) and [Settings](/docs/latest/settings) for the canonical value definitions.

## Program resume

pig tells the terminal how to bring the session back after the terminal restarts, with the [Program Resume Protocol (OSC 7577)](https://www.superlogical.com/rex/docs/build/program-resume). Terminals that support it set `OSC7577_TOKEN` in the environment; pig reports only when it is set.

The command contains everything needed to resume the session, because the terminal runs it without pig's environment: the session ID (or the file path for a session opened from outside the session directory), `--agent-dir` and `--session-dir` when those folders are not the default, and the restriction and resource flags pig was started with, as typed (tools, `--read-only`, extensions, skills, prompt templates, themes, context files, system prompts, project trust, `--models`). For example, `pig --session <id> -t read,grep`. The terminal runs it in the session's directory. Other flags are left out, because the session keeps its model, thinking level, and name. The command pig prints when you quit is the same without the repeated flags.

pig updates the command when you start, resume, or fork a session, and once a new session has its first exchange. It removes the command while a new session has no messages, when you quit (`Ctrl+D`, `Ctrl+C` twice, `/quit`), and, if pig was started with flags, when you open a session from another directory, because relative paths in the flags would point elsewhere. When the terminal closes or restarts and ends pig, pig leaves the command in place, so the terminal can resume it.

The terminal resumes a command only if a rule trusts it, so add one rule per flag combination you use, with the flags in the order you type them. A pig started with a combination no rule lists comes back as a plain shell, not without its flags.

pig removes `OSC7577_TOKEN` from its own environment at startup, so shells, editors, and extension processes it starts cannot replace its command or register commands of their own. Whether and when the terminal resumes a command is up to the terminal.
