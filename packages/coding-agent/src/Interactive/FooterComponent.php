<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Interactive;

use Closure;
use Pig\Agent\ThinkingLevel;
use Pig\Ai\AssistantMessage;
use Pig\Ai\Model;
use Pig\Ai\Models;
use Pig\Ai\StopReason;
use Pig\Ai\Stream;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Settings;
use Pig\CodingAgent\Theme\Themes;
use Pig\CodingAgent\Tools\Shell;
use Pig\Tui\Ansi;
use Pig\Tui\Component;
use Pig\Tui\Env;
use Pig\Tui\Width;

/**
 * Two dim lines under everything: where you are, and what this has cost.
 *
 * The one number that changes a decision is the context percentage — it is the
 * difference between "ask one more thing" and "start a new session" — so it is the only
 * thing here that takes a colour, and only once it is worth looking at.
 *
 * Ported from upstream's `components/footer.ts`. Not ported: the watcher on `.git/HEAD` — the
 * branch is re-read on every invalidate, which is what the watcher was arranging anyway.
 *
 * **The settings and the credentials are read on every frame, not pushed in.** Upstream has a
 * `setAutoCompactEnabled()` that whoever changes the setting has to remember to call, which is
 * one more thing wired at one end only; both of these are already stored somewhere the footer
 * can look, and looking costs an array lookup per frame.
 */
final class FooterComponent implements Component
{
    /** Past this, the context is worth worrying about. */
    private const float WARN_AT = 70.0;

    private const float ALARM_AT = 90.0;

    /** What the top line opens with in a private session (`AgentSession::isIncognito()`). */
    public const string INCOGNITO_LABEL = 'incognito';

    /** false once looked for and not found, null when it has not been looked for. */
    private string|false|null $branch = null;

    /** How many providers the models on offer come from; null until counted. */
    private ?int $providerCount = null;

    /** @var array<string, string> what hooks and custom tools have to say, by key */
    private array $statuses = [];

    /**
     * The one status key that belongs on the top line, after the session name, rather than
     * on a line of its own: the token-speed meter (`⚡ 90.8 tok/s · TTFT 8ms`), built in now as
     * `TokenSpeed` and still the key an extension that measures the same thing would use. It
     * began as the session name's suffix, until `SessionManager::cleanSessionName()` started
     * stripping telemetry out of what gets written to the file — right, since a speed is not a
     * name — and then had nowhere to go but `setStatus()`, which draws a third footer line. A
     * line appearing and vanishing with every turn is exactly what a transient reading should
     * not do, so it goes where it read well: `… (main) • <name> • ⚡ …`.
     */
    public const string INLINE_STATUS = 'token-speed';

    /** The session the inline reading was taken in: another session's speed is not this one's. */
    private ?string $inlineFor = null;

    /**
     * @param Settings|null $settings for the auto-compaction marker; absent means the default,
     *        which is on — the same answer `AgentSession::shouldCompact()` gives without one
     * @param Auth|null     $auth     for "(sub)" and for counting providers; absent means nothing
     *        is known about how this provider is paid for, which is not the same as knowing it is
     *        billed — and that every model in the table counts, which is what `Models::all()` says
     */
    public function __construct(
        private AgentSession $session,
        private string $cwd,
        private ?Settings $settings = null,
        private readonly ?Auth $auth = null,
    ) {
    }

    /**
     * The session a runtime factory built for another directory, in place of this one's —
     * `InteractiveMode::rebind()`: the footer upstream reads off `runtimeHost.session` each frame.
     */
    public function rebind(AgentSession $session, string $cwd, ?Settings $settings): void
    {
        $this->session = $session;
        $this->cwd = $cwd;
        $this->settings = $settings;
        $this->invalidate();
    }

    #[\Override]
    public function invalidate(): void
    {
        // Both of the cached things, and for the same reason: a checkout and a sign-in are
        // exactly the kind of thing that happens between two frames.
        $this->branch = null;
        $this->providerCount = null;
    }

    /**
     * What a hook or a custom tool wants kept on screen, under a key of its own.
     *
     * Keyed rather than appended so a hook that updates its line replaces it instead of
     * adding another, and null clears it. Newlines and tabs are flattened: this is one
     * line in a fixed layout, and a hook that sent two would push the editor off screen.
     */
    public function setStatus(string $key, ?string $text): void
    {
        if ($text === null || trim($text) === '') {
            unset($this->statuses[$key]);

            return;
        }

        $this->statuses[$key] = (string) preg_replace('/[\r\n\t]+/', ' ', $text);

        if ($key === self::INLINE_STATUS) {
            $this->inlineFor = $this->session->sessionId();
        }
    }

    /** Upstream's `footerDataProvider.clearExtensionStatuses()` on reload. */
    public function clearStatuses(): void
    {
        $this->statuses = [];
        $this->inlineFor = null;
    }

    /** Upstream's `ReadonlyFooterDataProvider::getGitBranch()`: current git branch, or null outside a repo. */
    public function getGitBranch(): ?string
    {
        $branch = $this->currentBranch();

        return $branch === false ? null : $branch;
    }

    /**
     * Upstream's `ReadonlyFooterDataProvider::getExtensionStatuses()`.
     *
     * @return array<string, string>
     */
    public function getExtensionStatuses(): array
    {
        return $this->statuses;
    }

    /** Upstream's `ReadonlyFooterDataProvider::getAvailableProviderCount()`. */
    public function getAvailableProviderCount(): int
    {
        return $this->providerCount();
    }

    /** Upstream's `ReadonlyFooterDataProvider::onBranchChange()`. */
    public function onBranchChange(Closure $callback): Closure
    {
        unset($callback);

        return static function (): void {
        };
    }

    #[\Override]
    public function render(int $width): array
    {
        $lines = [
            $this->topLine($width),
            $this->status($width),
        ];

        // A third line only when there is something on it, so a session with no hooks has
        // the footer it always had. The inline one is already on the top line.
        $own = array_diff_key($this->statuses, [self::INLINE_STATUS => true]);

        // Upstream's: sorted by key, one space between, cut with a dim `...`.
        if ($own !== []) {
            ksort($own, SORT_STRING);
            $line = implode(' ', $own);
            $lines[] = Width::visible($line) <= $width ? $line : Width::truncate($line, $width, Themes::theme()->fg('dim', '...'));
        }

        return $lines;
    }

    // ---- the top line ----------------------------------------------------------------

    /** The place, dim — after the word `incognito`, in the private session's colour, when it is one. */
    private function topLine(int $width): string
    {
        if (!$this->session->isIncognito()) {
            return Themes::theme()->fg('dim', $this->where($width));
        }

        $label = self::INCOGNITO_LABEL;

        if ($width <= Width::visible($label) + 1) {
            return Themes::theme()->fg('warning', Width::truncate($label, $width));
        }

        return Themes::theme()->fg('warning', $label) . ' ' . Themes::theme()->fg('dim', $this->where($width - Width::visible($label) - 1));
    }

    private function where(int $width): string
    {
        $home = Env::home();
        $path = $this->cwd;

        if ($home !== null && str_starts_with($path, $home)) {
            $path = '~' . substr($path, strlen($home));
        }

        $branch = $this->currentBranch();

        if ($branch !== false) {
            $path .= " ({$branch})";
        }

        $sessionName = $this->session->getSessionName();

        if ($sessionName !== null && $sessionName !== '') {
            $path .= " • {$sessionName}";
        }

        $speed = $this->statuses[self::INLINE_STATUS] ?? null;

        // Left behind by a `/new`, `/resume` or fork until the next answer replaces it otherwise.
        if ($speed !== null && $this->inlineFor === $this->session->sessionId()) {
            $path .= " • {$speed}";
        }

        // Upstream's: cut at the end, as every other footer line is.
        return Width::truncate($path, $width);
    }

    /**
     * The branch, read straight out of `.git/HEAD`.
     *
     * Not by running `git`: this is re-read whenever the footer is invalidated, which is
     * on nearly every frame, and a process launch per frame is not something to do for a
     * word in the corner.
     */
    private function currentBranch(): string|false
    {
        if ($this->branch !== null) {
            return $this->branch;
        }

        $head = $this->headFile();

        if ($head === null) {
            return $this->branch = false;
        }

        $content = file_get_contents($head);

        if ($content === false) {
            return $this->branch = false;
        }

        $content = trim($content);

        return $this->branch = str_starts_with($content, 'ref: refs/heads/')
            ? substr($content, 16)
            : 'detached';
    }

    /**
     * `.git/HEAD`, walking up from the cwd — upstream's `findGitPaths()`. `.git` is a directory
     * in a checkout and a **file** in a worktree or a submodule, one line `gitdir: <path>` naming
     * the directory that has the HEAD (relative to the file's directory when it is relative); a
     * worktree's branch read from the main checkout's HEAD was the main checkout's branch.
     */
    private function headFile(): ?string
    {
        $directory = $this->cwd;

        while (true) {
            $git = $directory . '/.git';

            if (is_dir($git)) {
                return is_file($git . '/HEAD') ? $git . '/HEAD' : null;
            }

            if (is_file($git)) {
                $content = trim((string) file_get_contents($git));

                if (!str_starts_with($content, 'gitdir: ')) {
                    return null;
                }

                $gitDir = trim(substr($content, 8));
                $gitDir = str_starts_with($gitDir, '/') ? $gitDir : $directory . '/' . $gitDir;

                return is_file($gitDir . '/HEAD') ? $gitDir . '/HEAD' : null;
            }

            $parent = dirname($directory);

            if ($parent === $directory) {
                return null;
            }

            $directory = $parent;
        }
    }

    // ---- the bottom line --------------------------------------------------------------

    private function status(int $width): string
    {
        $external = $this->session->extensionRunner()?->activeExternalAgent();
        if ($external !== null) {
            $state = $external['state'];
            $context = is_string($state['context'] ?? null) ? Shell::sanitize($state['context']) : '';
            return $this->justify(Width::truncate($context, $width), Shell::sanitize($state['label']), $width);
        }
        $usage = self::usage($this->session, $this->settings, $this->auth);
        $parts = $usage['parts'];
        $parts[] = match ($usage['level']) {
            'error' => Themes::theme()->fg('error', $usage['context']),
            'warning' => Themes::theme()->fg('warning', $usage['context']),
            default => $usage['context'],
        };

        $left = implode(' ', $parts);
        $right = $this->model();

        if (Width::visible($left) > $width) {
            $left = Width::truncate(Ansi::strip($left), $width);
        }

        // Upstream's order, and it is load-bearing: the left side is cut first and its width
        // measured again, because whether the provider prefix fits is asked against the cut
        // width and not the width it wanted.
        return $this->justify($left, $this->withProvider($right, Width::visible($left), $width), $width);
    }

    /**
     * Left and right on one line, both dimmed.
     *
     * Dimmed in two pieces rather than one, because the context percentage carries its
     * own colour and the reset that ends it would cancel a dim wrapped around the whole
     * line — leaving everything after it bright.
     */
    private function justify(string $left, string $right, int $width): string
    {
        $leftWidth = Width::visible($left);
        $rightWidth = Width::visible($right);

        if ($leftWidth + 2 + $rightWidth <= $width) {
            $gap = str_repeat(' ', $width - $leftWidth - $rightWidth);

            return Themes::theme()->fg('dim', $left) . Themes::theme()->fg('dim', $gap . $right);
        }

        $room = $width - $leftWidth - 2;

        if ($room <= 3) {
            return Themes::theme()->fg('dim', $left);
        }

        // Cut and measured in columns. `substr()` here was two bugs rather than one: it could
        // end inside a character, and `strlen()` then sized the gap in bytes — so a model whose
        // name is not ASCII made this line *wider* than the terminal, which `TuiBase::checkWidth()`
        // refuses to draw at all. The `max(0, …)` is for the same arithmetic going the other way.
        $cut = Width::truncate(Ansi::strip($right), $room, '');
        $gap = str_repeat(' ', max(0, $width - $leftWidth - Width::visible($cut)));

        return Themes::theme()->fg('dim', $left) . Themes::theme()->fg('dim', $gap . $cut);
    }

    /**
     * The bottom line's left half as text, without colour: the counts (`↑ ↓ R W`), the cache hit
     * rate, the cost, and the context — with how loud the context should be. Also the web page's
     * telemetry line (`RpcMode`'s `get_state`), so the two say the same thing the same way.
     *
     * @return array{parts: list<string>, context: string, level: 'warning'|'error'|null}
     */
    public static function usage(AgentSession $session, ?Settings $settings, ?Auth $auth): array
    {
        $stats = $session->stats();
        $parts = [];

        foreach ([['↑', $stats->input], ['↓', $stats->output], ['R', $stats->cacheRead], ['W', $stats->cacheWrite]] as [$mark, $count]) {
            if ($count > 0) {
                $parts[] = $mark . self::tokens($count);
            }
        }

        if (($stats->cacheRead > 0 || $stats->cacheWrite > 0) && ($hitRate = self::latestCacheHitRate($session)) !== null) {
            $parts[] = 'CH' . number_format($hitRate, 1) . '%';
        }

        // Upstream's condition, and the `||` is the point: on a subscription the interesting
        // fact is there before any money is, because the number beside it is notional.
        // Whether this model is reached with a signed-in account rather than a key is upstream's
        // `ModelRegistry::isUsingOAuth()`, the same lookup: a model with nothing stored answers
        // false — it is paid for by an environment variable, or it is not working.
        $model = $session->model();
        $subscription = $model !== null && $auth?->kind($model->provider) === 'oauth';

        if ($stats->cost > 0 || $subscription) {
            $parts[] = '$' . number_format($stats->cost, 3) . ($subscription ? ' (sub)' : '');
        }

        // Under a virtual model, the window is the physical model's that answered last.
        $window = ($session->routedModel()?->model ?? $model)?->contextWindow ?? 0;
        // Upstream's `getContextUsage()`: the last count plus an estimate of what was said since;
        // null right after a compaction, when nothing has measured the new context yet — shown
        // as `?` like upstream, not `0.0%`, which reads as the conversation having been emptied.
        $used = $session->contextUsage()?->tokens;
        $percent = $used !== null && $window > 0 ? $used / $window * 100 : 0.0;

        // What reaching the top *means*: a pause and a summary, or a request that gets refused.
        // `/settings` can change it mid-session, so it is read here rather than remembered.
        $auto = ($settings?->compactionEnabled() ?? true) ? ' (auto)' : '';

        return [
            'parts' => $parts,
            'context' => ($used === null ? '?' : number_format($percent, 1) . '%') . '/' . self::tokens($window) . $auto,
            'level' => match (true) {
                $percent > self::ALARM_AT => 'error',
                $percent > self::WARN_AT => 'warning',
                default => null,
            },
        ];
    }

    /**
     * Cache hit rate of the latest assistant message, as a percentage.
     *
     * Upstream's `latestCacheHitRate` in `components/footer.ts`.
     */
    private static function latestCacheHitRate(AgentSession $session): ?float
    {
        foreach (array_reverse($session->messages()) as $message) {
            if (!$message instanceof AssistantMessage || $message->stopReason === StopReason::Aborted) {
                continue;
            }

            $promptTokens = $message->usage->input + $message->usage->cacheRead + $message->usage->cacheWrite;

            return $promptTokens > 0 ? ($message->usage->cacheRead / $promptTokens) * 100 : null;
        }

        return null;
    }

    private function model(): string
    {
        $model = $this->session->model();

        if ($model === null) {
            return 'no-model';
        }

        // A virtual model routes each request; show where the latest response went.
        $routed = $this->session->routedModel();
        $arrow = $routed === null ? '' : ' → ' . $routed->model->id . ($routed->thinkingLevel === null ? '' : ' • ' . $routed->thinkingLevel->value);
        $activeModel = $routed?->model ?? $model;
        $tier = Stream::supportsServiceTier($activeModel) && $this->session->serviceTier() !== 'default'
            ? ' • ' . $this->session->serviceTier()
            : '';

        if (!$model->reasoning) {
            return $model->id . $tier . $arrow;
        }

        // `• thinking off` and not nothing, which is upstream's wording and the more useful of
        // the two: a model that *can* think and is not thinking is a fact about this session,
        // and an empty corner cannot tell you which of the two reasons it is empty for.
        $level = $this->session->thinkingLevel();

        return $model->id . ' • ' . ($level === ThinkingLevel::Off ? 'thinking off' : $level->value) . $tier . $arrow;
    }

    /**
     * `(provider) ` in front, when there is more than one provider to tell apart and room to
     * say which.
     *
     * Both halves of that are upstream's. One provider makes the prefix noise — it cannot
     * distinguish anything — and when it does not fit, upstream drops the prefix rather than
     * the model id, because the id is the part you steer by. The whole thing is dropped and
     * not cut: half a provider name in parentheses reads as a different provider.
     */
    private function withProvider(string $right, int $leftWidth, int $width): string
    {
        $model = $this->session->model();

        if ($model === null || $this->providerCount() <= 1) {
            return $right;
        }

        $prefixed = '(' . $model->provider . ') ' . $right;

        return $leftWidth + 2 + Width::visible($prefixed) > $width ? $right : $prefixed;
    }

    /**
     * How many providers the models on offer here come from.
     *
     * Memoised because this line is drawn twelve times a second and the answer changes only
     * when a key does — upstream pushes the count into its footer from outside for the same
     * reason. Cleared by `invalidate()`, which is what a model switch or a sign-in calls.
     */
    private function providerCount(): int
    {
        return $this->providerCount ??= count(array_unique(array_map(
            static fn (Model $model): string => $model->provider,
            $this->session->modelsOnOffer($this->auth?->availableModels() ?? Models::all()),
        )));
    }

    /** Upstream's `formatTokens()`: short enough to sit in a corner — 950, 9.5k, 95k, 9.5M. */
    public static function tokens(int $count): string
    {
        return match (true) {
            $count < 1_000 => (string) $count,
            $count < 10_000 => number_format($count / 1_000, 1) . 'k',
            $count < 1_000_000 => round($count / 1_000) . 'k',
            $count < 10_000_000 => number_format($count / 1_000_000, 1) . 'M',
            default => round($count / 1_000_000) . 'M',
        };
    }
}
