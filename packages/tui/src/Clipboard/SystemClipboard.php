<?php

declare(strict_types=1);

namespace Pig\Tui\Clipboard;

use Pig\Tui\Env;
use Pig\Tui\Process;

/**
 * The real clipboard, read by asking whatever tool this machine has.
 *
 * There is no portable way to do this. macOS has `pbpaste` for text and, for a picture,
 * either `pngpaste` if it happens to be installed or AppleScript, which is always there.
 * Linux has `wl-paste` under Wayland and `xclip` under X11, and WSL has neither for
 * images because a Windows screenshot never reaches the Linux clipboard — that one needs
 * PowerShell. Termux has Termux:API's `termux-clipboard-get` and `termux-clipboard-set`, for text only.
 *
 * Every one of them is optional. A machine with none of them has no clipboard as far as
 * this is concerned, which is a capability, not a failure: `null` comes back and the
 * caller carries on.
 */
final class SystemClipboard implements Clipboard
{
    /** In the order we would rather have them, best first. */
    private const array IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];

    /** Listing what is on the clipboard should be instant; fetching it may not be. */
    private const float LIST_TIMEOUT = 1.0;
    private const float POWERSHELL_TIMEOUT = 5.0;

    /** Copying a long answer is one process launch; five seconds is generous for it. */
    private const float WRITE_TIMEOUT = 5.0;

    /** Upstream's `MAX_OSC52_ENCODED_LENGTH`: the longest base64 an OSC 52 copy carries. */
    private const int MAX_OSC52_ENCODED_LENGTH = 100_000;

    /**
     * @param (\Closure(string): void)|null $toTerminal where an OSC 52 copy is written — the
     *        screen's own terminal, so the sequence goes out in order with the frames rather than
     *        into the middle of one still being written (`BufferedTerminal`); standard output
     *        when there is none
     */
    public function __construct(
        private readonly ?string $platform = null,
        private readonly ?\Closure $toTerminal = null,
    ) {
    }

    public static function default(): self
    {
        return new self();
    }

    /**
     * Upstream's `runClipboardCommand()` runs every clipboard tool from `/` (#11592): they ignore
     * the working directory, and WSL cannot start a Windows executable (`powershell.exe`,
     * `clip.exe`) from one whose `\\wsl.localhost\…` path passes MAX_PATH. It also keeps a
     * daemonized writer from pinning pig's directory.
     */
    private const string ROOT = '/';

    /** @param list<string> $command */
    private static function capture(array $command, float $timeout = Process::DEFAULT_TIMEOUT): ?string
    {
        return Process::capture($command, $timeout, self::ROOT);
    }

    /** @param list<string> $command */
    private static function feed(array $command, string $input, float $timeout, bool $detached = false): bool
    {
        return Process::feed($command, $input, $timeout, $detached, self::ROOT);
    }

    /** @var (\Closure(string): void)|null the screen's terminal, for a clipboard made without one */
    private static ?\Closure $screen = null;

    /**
     * Where an OSC 52 copy goes for every clipboard not given a terminal of its own — an
     * extension's `new SystemClipboard()` — so it too waits its turn behind a frame still being
     * written instead of landing in the middle of it. Set by the interactive mode; null again for
     * standard output.
     *
     * @param (\Closure(string): void)|null $terminal
     * @internal
     */
    public static function useScreen(?\Closure $terminal): void
    {
        self::$screen = $terminal;
    }

    #[\Override]
    public function text(): ?string
    {
        // Upstream's `readClipboardText()`: under Termux, `termux-clipboard-get` from Termux:API and
        // nothing else — Node reports Termux as `android`, so none of the Linux readers are tried
        // after it, and PHP calls it Linux, which is why it is asked here before the platform is.
        if (Env::isSet('TERMUX_VERSION')) {
            $text = self::capture(['termux-clipboard-get']);

            return $text === null || $text === '' ? null : $text;
        }

        $text = match ($this->platform()) {
            'darwin' => self::capture(['pbpaste']),
            'windows' => self::powerShell('Get-Clipboard -Raw'),
            default => $this->linuxText(),
        };

        return $text === null || $text === '' ? null : $text;
    }

    /**
     * Put text on the clipboard, with whatever this machine has.
     *
     * Wayland first on Linux, as in `text()`. Upstream's writer knows only about `xclip`
     * and `xsel`, which is the asymmetry this avoids: its own *reader* handles Wayland,
     * so a session that can paste but not copy would be a puzzle with no cause on screen.
     */
    #[\Override]
    public function write(string $text): bool
    {
        $platform = $this->platform();
        // "Direct writes precede OSC 52 so the terminal cannot race the native writer."
        $copied = match ($platform) {
            'darwin' => self::feed(['pbcopy'], $text, self::WRITE_TIMEOUT, detached: true),
            'windows' => self::feed(['clip.exe'], $text, self::WRITE_TIMEOUT),
            default => $this->linuxWrite($text),
        };

        // Upstream's `copyToClipboard()`: "OSC 52 cannot be verified, so a desktop session with a
        // display reports the failure instead. Without a display the terminal is the only clipboard
        // route (containers, WSL without WSLg), and remote sessions always emit it to reach the
        // client clipboard."
        $headless = $platform === 'linux' && !Env::isSet('DISPLAY') && !Env::isSet('WAYLAND_DISPLAY') && !Env::isSet('TERMUX_VERSION');
        // Not upstream: under Termux without Termux:API, OSC 52 rather than nothing. Upstream leaves
        // Termux out of the headless case because `termux-clipboard-set` is its clipboard, but that
        // needs a second app and a package, and Termux's own terminal takes an OSC 52 copy — so
        // `/copy` worked only for whoever had installed both.
        $termuxWithoutApi = !$copied && $platform === 'linux' && Env::isSet('TERMUX_VERSION');

        if (self::isRemoteSession() || (!$copied && $headless) || $termuxWithoutApi) {
            $copied = $this->emitOsc52($text) || $copied;
        }

        return $copied;
    }

    /**
     * Why a `write()` that answered false did not work — upstream's `copyToClipboard()` errors,
     * which name what to install: Termux:API on Termux, `wl-clipboard` under Wayland, `xclip` or
     * `xsel` under X11.
     */
    public static function unavailableReason(): string
    {
        return match (true) {
            Env::isSet('TERMUX_VERSION') => 'Clipboard unavailable: install the Termux:API app and `termux-api` package',
            PHP_OS_FAMILY === 'Linux' && Env::isSet('WAYLAND_DISPLAY') => 'Clipboard unavailable: install `wl-clipboard` (`wl-copy`) or check Wayland access',
            PHP_OS_FAMILY === 'Linux' && Env::isSet('DISPLAY') => 'Clipboard unavailable: install `xclip` or `xsel`, or check X11 access',
            PHP_OS_FAMILY === 'Linux' => 'Clipboard unavailable: on Linux this needs wl-copy, xclip or xsel',
            default => 'Clipboard unavailable',
        };
    }

    /**
     * Upstream's `isRemoteSession()`: "Remote sessions also emit OSC 52 so the client terminal
     * receives the copy. PI_CLIPBOARD_OSC52=1 covers remote clients that leave no SSH markers, such
     * as multiplexer attaches or IDE daemons" — `PIG_CLIPBOARD_OSC52=1` here.
     */
    private static function isRemoteSession(): bool
    {
        return Env::isSet('SSH_CONNECTION') || Env::isSet('SSH_CLIENT') || Env::isSet('MOSH_CONNECTION') || getenv('PIG_CLIPBOARD_OSC52') === '1';
    }

    /** Upstream's `emitOsc52()`: false, and nothing written, for text past the size limit. */
    private function emitOsc52(string $text): bool
    {
        $encoded = base64_encode($text);

        if (strlen($encoded) > self::MAX_OSC52_ENCODED_LENGTH) {
            return false;
        }

        $sequence = "\x1b]52;c;{$encoded}\x07";
        $terminal = $this->toTerminal ?? self::$screen;
        $terminal !== null ? $terminal($sequence) : fwrite(STDOUT, $sequence);

        return true;
    }

    private function linuxWrite(string $text): bool
    {
        // Upstream's `copyToClipboard()` tries `termux-clipboard-set` first when `TERMUX_VERSION` is
        // set, then whatever display tools there are.
        if (Env::isSet('TERMUX_VERSION') && self::feed(['termux-clipboard-set'], $text, self::WRITE_TIMEOUT, detached: true)) {
            return true;
        }

        // `-t text/plain`: this only ever sends plain text, and without a type wl-copy guesses one
        // from the content (`def foo` is application/x-ruby), which Klipper drops (upstream #12374).
        $wlCopy = ['wl-copy', '-t', 'text/plain'];
        $commands = Env::isSet('WAYLAND_DISPLAY')
            ? [$wlCopy, ['xclip', '-selection', 'clipboard'], ['xsel', '--clipboard', '--input']]
            : [['xclip', '-selection', 'clipboard'], ['xsel', '--clipboard', '--input'], $wlCopy];

        foreach ($commands as $command) {
            // Detached: the writer that stays behind to own the clipboard must not be stopped with
            // pig by Ctrl+Z (upstream #11179).
            if (self::feed($command, $text, self::WRITE_TIMEOUT, detached: true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Upstream's `readClipboardFilePaths()`, which asks its native clipboard for file URLs. On macOS
     * that is the general pasteboard's `NSURL`s, file URLs only, read here through JavaScript for
     * Automation — what Finder puts there when a file is copied, and what Telegram puts there for a
     * photo. Nothing elsewhere: upstream's native module is the only reader it has for them.
     */
    #[\Override]
    public function filePaths(): ?array
    {
        if ($this->platform() !== 'darwin' || Env::isSet('TERMUX_VERSION')) {
            return null;
        }

        $output = self::capture(['osascript', '-l', 'JavaScript', '-e', self::FILE_PATHS_SCRIPT]);

        if ($output === null) {
            return null;
        }

        $paths = array_values(array_filter(explode("\n", rtrim($output, "\n")), static fn (string $path): bool => $path !== ''));

        return $paths === [] ? null : $paths;
    }

    /** The pasteboard's file URLs, one path a line. */
    private const string FILE_PATHS_SCRIPT = <<<'JS'
        ObjC.import('AppKit');
        var pb = $.NSPasteboard.generalPasteboard;
        var options = $.NSDictionary.dictionaryWithObjectForKey($.NSNumber.numberWithBool(true), $.NSPasteboardURLReadingFileURLsOnlyKey);
        var urls = pb.readObjectsForClassesOptions($.NSArray.arrayWithObject($.NSURL), options);
        var paths = [];
        if (urls) { for (var i = 0; i < urls.count; i++) { paths.push(ObjC.unwrap(urls.objectAtIndex(i).path)); } }
        paths.join('\n');
        JS;

    #[\Override]
    public function image(): ?ClipboardImage
    {
        // Termux has a clipboard but no image on it, and asking costs a process launch
        // on every paste.
        if (Env::isSet('TERMUX_VERSION')) {
            return null;
        }

        return match ($this->platform()) {
            'darwin' => $this->macImage(),
            'windows' => $this->windowsImage(),
            default => $this->linuxImage(),
        };
    }

    private function platform(): string
    {
        if ($this->platform !== null) {
            return $this->platform;
        }

        return match (true) {
            PHP_OS_FAMILY === 'Darwin' => 'darwin',
            PHP_OS_FAMILY === 'Windows' => 'windows',
            default => 'linux',
        };
    }

    private function linuxText(): ?string
    {
        if (self::isWayland()) {
            $text = self::capture(['wl-paste', '--no-newline']);

            if ($text !== null) {
                return $text;
            }
        }

        $text = self::capture(['xclip', '-selection', 'clipboard', '-o']);

        if ($text !== null) {
            return $text;
        }

        // A Windows screenshot or copy never reaches the Linux clipboard under WSL.
        return self::isWsl() ? self::powerShell('Get-Clipboard -Raw') : null;
    }

    /**
     * A picture off the macOS clipboard.
     *
     * `pngpaste` writes it straight to stdout and is the fast path, but it is a Homebrew
     * package and most machines do not have it. AppleScript can do the same thing and
     * ships with the system, so it is the one that always works — by way of a temporary
     * file, because `osascript` has no way to put bytes on stdout.
     */
    private function macImage(): ?ClipboardImage
    {
        $bytes = self::capture(['pngpaste', '-']);

        if ($bytes !== null && $bytes !== '') {
            return new ClipboardImage($bytes, 'image/png');
        }

        return self::viaTemporaryFile(
            'pig-clip-',
            '.png',
            static fn (string $path): ?string => self::capture([
                'osascript',
                '-e', 'set png to (the clipboard as «class PNGf»)',
                '-e', 'set f to open for access POSIX file "' . $path . '" with write permission',
                '-e', 'set eof f to 0',
                '-e', 'write png to f',
                '-e', 'close access f',
            ]),
            'image/png',
        );
    }

    private function linuxImage(): ?ClipboardImage
    {
        if (self::isWayland() || self::isWsl()) {
            $image = $this->waylandImage();

            if ($image !== null) {
                return $image;
            }
        }

        $image = $this->x11Image();

        if ($image !== null) {
            return $image;
        }

        return self::isWsl() ? $this->windowsImage() : null;
    }

    private function waylandImage(): ?ClipboardImage
    {
        $types = self::capture(['wl-paste', '--list-types'], self::LIST_TIMEOUT);

        if ($types === null) {
            return null;
        }

        $type = self::preferred(preg_split('/\r?\n/', trim($types)) ?: []);

        if ($type === null) {
            return null;
        }

        $bytes = self::capture(['wl-paste', '--type', $type, '--no-newline']);

        return $bytes === null || $bytes === '' ? null : new ClipboardImage($bytes, $type);
    }

    /**
     * X11, which will hand over a format it never advertised.
     *
     * So the advertised list only decides what to ask for *first*; if that comes back
     * empty the rest are tried anyway, which is how a picture copied by an application
     * with an idiosyncratic TARGETS list still gets pasted.
     */
    private function x11Image(): ?ClipboardImage
    {
        $targets = self::capture(['xclip', '-selection', 'clipboard', '-t', 'TARGETS', '-o'], self::LIST_TIMEOUT);
        $advertised = $targets === null ? [] : (preg_split('/\r?\n/', trim($targets)) ?: []);
        $preferred = self::preferred($advertised);

        if ($targets !== null && $preferred === null) {
            return null;
        }

        $order = $preferred === null
            ? self::IMAGE_TYPES
            : [$preferred, ...array_diff(self::IMAGE_TYPES, [$preferred])];

        foreach ($order as $type) {
            $bytes = self::capture(['xclip', '-selection', 'clipboard', '-t', $type, '-o']);

            if ($bytes !== null && $bytes !== '') {
                return new ClipboardImage($bytes, $type);
            }
        }

        return null;
    }

    private function windowsImage(): ?ClipboardImage
    {
        return self::viaTemporaryFile(
            'pig-clip-',
            '.png',
            static function (string $path): ?string {
                $windowsPath = self::capture(['wslpath', '-w', $path], self::LIST_TIMEOUT);
                $target = $windowsPath === null ? $path : trim($windowsPath);

                return self::powerShell(implode('; ', [
                    'Add-Type -AssemblyName System.Windows.Forms',
                    'Add-Type -AssemblyName System.Drawing',
                    '$img = [System.Windows.Forms.Clipboard]::GetImage()',
                    "if (\$img) { \$img.Save('" . str_replace("'", "''", $target)
                        . "', [System.Drawing.Imaging.ImageFormat]::Png) }",
                ]), self::POWERSHELL_TIMEOUT);
            },
            'image/png',
        );
    }

    /**
     * Run something that writes an image to a path, then read the path back.
     *
     * Two of the three backends can only write to a file. The file is removed whatever
     * happens — a clipboard paste should not leave litter in the temp directory on every
     * key press.
     *
     * @param callable(string): ?string $write
     */
    private static function viaTemporaryFile(string $prefix, string $suffix, callable $write, string $mimeType): ?ClipboardImage
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);

        if ($path === false) {
            return null;
        }

        // tempnam() has no suffix argument, and the tools below pick their format from
        // the extension, so the real target is the same name with one added.
        $target = $path . $suffix;

        try {
            if ($write($target) === null || !is_file($target)) {
                return null;
            }

            $bytes = file_get_contents($target);

            return $bytes === false || $bytes === '' ? null : new ClipboardImage($bytes, $mimeType);
        } finally {
            foreach ([$path, $target] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    private static function powerShell(string $script, float $timeout = self::POWERSHELL_TIMEOUT): ?string
    {
        return self::capture(['powershell.exe', '-NoProfile', '-Command', $script], $timeout);
    }

    /**
     * The best image type in a list of what the clipboard is offering.
     *
     * @param list<string> $types
     */
    private static function preferred(array $types): ?string
    {
        $offered = array_values(array_filter(array_map(static fn (string $type): string => strtolower(
            trim(explode(';', $type)[0]),
        ), $types)));

        foreach (self::IMAGE_TYPES as $wanted) {
            if (in_array($wanted, $offered, true)) {
                return $wanted;
            }
        }

        foreach ($offered as $type) {
            if (str_starts_with($type, 'image/')) {
                return $type;
            }
        }

        return null;
    }

    private static function isWayland(): bool
    {
        return Env::isSet('WAYLAND_DISPLAY') || getenv('XDG_SESSION_TYPE') === 'wayland';
    }

    /**
     * Whether this process runs inside Windows Subsystem for Linux — upstream's `isWSL()`, the one
     * check the clipboard and `Keybindings::useWindowsKeybindings()` share.
     *
     * The WSL variables are only set in shells started through `wsl.exe`. Processes started by a
     * systemd service (a terminal running as a user service, for one) lack them, so the kernel
     * release is the fallback. A file that cannot be read says nothing about WSL, as upstream's
     * `catch` returns false.
     *
     * @param string|null                $platform upstream's `process.platform`; null is this machine
     * @param array<string, string>|null $env      null is this process's environment
     */
    public static function isWsl(?string $platform = null, ?array $env = null, string $procVersionPath = '/proc/version'): bool
    {
        if (($platform ?? (PHP_OS_FAMILY === 'Linux' ? 'linux' : PHP_OS_FAMILY)) !== 'linux') {
            return false;
        }

        foreach (['WSL_DISTRO_NAME', 'WSL_INTEROP', 'WSLENV'] as $name) {
            if ($env === null ? Env::isSet($name) : ($env[$name] ?? '') !== '') {
                return true;
            }
        }

        set_error_handler(static fn (): bool => true);
        try {
            $version = is_readable($procVersionPath) ? file_get_contents($procVersionPath) : false;
        } finally {
            restore_error_handler();
        }

        return $version !== false && preg_match('/microsoft|wsl/i', $version) === 1;
    }
}
