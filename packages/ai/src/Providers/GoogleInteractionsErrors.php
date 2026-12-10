<?php

declare(strict_types=1);

namespace Pig\Ai\Providers;

/**
 * Error responses of the Google AI Ultra plan endpoint (`:createPerUserQuota`), turned into
 * messages for the user — upstream's `google-interactions-errors.ts`.
 *
 * "The message is always Google's own text, plus a hint where that text does not say what to do
 * (sign in again, upgrade, switch model). Only 429s need a retry decision: a per-minute limit is
 * retried, while the monthly allowance (one pool shared by all plan models) or a model the plan
 * does not include must fail at once."
 *
 * "Bodies come in three shapes: a JSON object, a JSON array of `google.rpc.Status` objects (401
 * and gateway 403s), and an SSE `event: error` frame (some errors of streaming requests)."
 */
final class GoogleInteractionsErrors
{
    private const string UPGRADE_URL = 'https://ai.dev/ultra';

    private const string GUIDE_URL = 'https://ai.dev/connect';

    private const string SIGN_IN_AGAIN = 'Run /login to sign in again.';

    /** "Google sends a short default Retry-After (such as 30 s) when it has no reset time; only longer values are a reset." */
    private const int MIN_RESET_SECONDS = 300;

    /** "Google's allowance text, e.g. 'You've reached your monthly Google AI Ultra allowance in third-party apps. ...'" */
    private const string ALLOWANCE_MESSAGE = '/reached (?:your monthly|today\'s) .*?(?:allowance|limit)/i';

    /**
     * Upstream's `classifyGoogleInteractionsError()`: Google's message plus a hint, and whether a
     * 429 must not be retried (`final`).
     *
     * @param array<string, string> $headers lowercased names
     * @return array{message: string, final: bool}
     */
    public static function classify(int $status, array $headers, string $body, string $modelId): array
    {
        $error = self::parseErrorBody($body);
        $message = static fn (?string $hint): string => implode(' ', array_filter([(string) $status, $error['message'], $hint], static fn (?string $part): bool => $part !== null && $part !== ''));

        if ($status === 429) {
            $limit = self::classifyRateLimit($error, $headers);

            if ($limit['kind'] === 'per-minute') {
                return ['message' => $message(null), 'final' => false];
            }

            if ($limit['kind'] === 'not-on-plan') {
                return ['message' => $message(self::notOnPlan($modelId)), 'final' => true];
            }

            $resetsIn = $limit['resetSeconds'] === null ? null : self::formatDuration($limit['resetSeconds']);
            $learnMore = 'Learn more: ' . self::GUIDE_URL;
            // "Google's text is kept as the explanation; we add only the reset time and the guide link
            // it lacks. No model switch or upgrade link: all plan models share the allowance."
            $hint = $limit['explained']
                ? implode(' ', array_filter([$resetsIn !== null ? "Resets in {$resetsIn}." : null, $learnMore]))
                : 'Monthly Google AI Ultra allowance reached' . ($resetsIn !== null ? " (resets in {$resetsIn})" : '') . ". Use a Gemini API key until then. {$learnMore}";

            return ['message' => $message($hint), 'final' => true];
        }

        return ['message' => $message(self::hintFor($status, $error, $modelId)), 'final' => false];
    }

    /**
     * @param array{message: string, reason?: string, quota?: array{allowance: bool, limit?: float}} $error
     * @param array<string, string> $headers
     * @return array{kind: 'per-minute'|'not-on-plan'|'allowance', explained: bool, resetSeconds: ?float}
     */
    private static function classifyRateLimit(array $error, array $headers): array
    {
        $retryAfter = $headers['retry-after'] ?? null;
        $wait = is_numeric($retryAfter) && (float) $retryAfter >= 0 ? (float) $retryAfter : null;
        $allowanceMessage = preg_match(self::ALLOWANCE_MESSAGE, $error['message']) === 1;
        $sanitized = preg_match('/rate limit exceeded(?: for model \S+)? \((?:limit: (\d+) )?(?:tokens|requests|usage|allowance) per (?:month|day)\)/i', $error['message'], $match) === 1;
        // "A tier-upgrade text with no retry time is Google's zero-limit answer for a model or feature outside the plan."
        $upgradeOnly = str_contains($error['message'], 'Please upgrade your tier') && !str_contains($error['message'], 'Please retry in') && $wait === null;
        $limit = $error['quota']['limit'] ?? null;

        if (($sanitized && ($match[1] ?? '') === '0') || (!$allowanceMessage && ($limit === 0.0 || $upgradeOnly))) {
            return ['kind' => 'not-on-plan', 'explained' => false, 'resetSeconds' => null];
        }

        $reset = $wait !== null && $wait >= self::MIN_RESET_SECONDS ? $wait : null;

        if ($allowanceMessage || $sanitized || ($error['quota']['allowance'] ?? false) || $reset !== null) {
            return ['kind' => 'allowance', 'explained' => $allowanceMessage, 'resetSeconds' => $reset];
        }

        return ['kind' => 'per-minute', 'explained' => false, 'resetSeconds' => null];
    }

    /** @param array{message: string, reason?: string} $error */
    private static function hintFor(int $status, array $error, string $modelId): ?string
    {
        $reason = $error['reason'] ?? null;

        if ($status === 400 && preg_match('/not supported for per-user quota|(?:isn\'t|aren\'t) supported for this request/i', $error['message']) === 1) {
            return self::notOnPlan($modelId);
        }

        if ($status === 401) {
            return self::SIGN_IN_AGAIN;
        }

        // "Flat error bodies carry no `ErrorInfo`, so Google's classifier also matches the message."
        if ($status === 403 && ($reason === 'ACCESS_TOKEN_SCOPE_INSUFFICIENT' || preg_match('/insufficient authentication scopes/i', $error['message']) === 1)) {
            return self::SIGN_IN_AGAIN;
        }

        // "Our project's API is disabled or the client is blocked (the kill switch); the user cannot fix that."
        if ($status === 403 && ($reason === 'SERVICE_DISABLED' || preg_match('/oauth client is not authorized/i', $error['message']) === 1)) {
            return 'The Google AI Ultra plan is currently unavailable in pig.';
        }

        if ($status === 402 || $status === 403) {
            return 'Your Google account does not have an eligible Google AI Ultra plan. Upgrade at ' . self::UPGRADE_URL . ', or use a Gemini API key.';
        }

        return null;
    }

    /** "is not available on the Google AI Ultra plan" marks the message as not retryable for the agent-level retry. */
    private static function notOnPlan(string $modelId): string
    {
        return "{$modelId} is not available on the Google AI Ultra plan. Choose another model.";
    }

    /** "'12d 4h', '5h 18m' or '7m' for a number of seconds, rounded up to whole minutes." */
    public static function formatDuration(float $seconds): string
    {
        $totalMinutes = (int) ceil($seconds / 60);
        $days = intdiv($totalMinutes, 1440);
        $hours = intdiv($totalMinutes % 1440, 60);
        $minutes = $totalMinutes % 60;

        if ($days > 0) {
            return "{$days}d {$hours}h";
        }

        return $hours > 0 ? "{$hours}h {$minutes}m" : "{$minutes}m";
    }

    /**
     * "Read message, `ErrorInfo.reason` and the quota violation from any of the three body shapes;
     * falls back to the raw text."
     *
     * @return array{message: string, reason?: string, quota?: array{allowance: bool, limit?: float}}
     */
    private static function parseErrorBody(string $body): array
    {
        $trimmed = trim($body);
        $json = null;

        if (preg_match('/^[\[{]/', $trimmed) === 1) {
            $json = $trimmed;
        } else {
            foreach (explode("\n", $trimmed) as $line) {
                if (str_starts_with($line, 'data:')) {
                    $json = trim(substr($line, 5));

                    break;
                }
            }
        }

        $parsed = json_decode($json ?? '', true);

        if (!is_array($parsed)) {
            return ['message' => $trimmed];
        }

        $first = array_is_list($parsed) ? ($parsed[0] ?? null) : $parsed;
        $error = is_array($first) ? ($first['error'] ?? null) : null;

        if (!is_array($error) || !is_string($error['message'] ?? null)) {
            return ['message' => $trimmed];
        }

        $details = is_array($error['details'] ?? null) ? array_values(array_filter($error['details'], 'is_array')) : [];
        $typed = static function (string $suffix) use ($details): ?array {
            foreach ($details as $detail) {
                if (str_ends_with((string) ($detail['@type'] ?? ''), $suffix)) {
                    return $detail;
                }
            }

            return null;
        };
        $reason = $typed('google.rpc.ErrorInfo')['reason'] ?? null;
        $violations = $typed('google.rpc.QuotaFailure')['violations'] ?? null;
        $list = is_array($violations) ? array_values(array_filter($violations, 'is_array')) : [];
        $isAllowance = static fn (array $v): bool => is_string($v['quotaId'] ?? null) && preg_match('/Month|Per30Days|Week|PerDay/', $v['quotaId']) === 1;
        $violation = array_values(array_filter($list, $isAllowance))[0] ?? $list[0] ?? null;
        // "`quotaValue` is an int64, which JSON carries as a string."
        $value = $violation['quotaValue'] ?? null;
        $limit = (is_int($value) || is_float($value) || (is_string($value) && trim($value) !== '' && is_numeric($value))) ? (float) $value : null;

        return [
            'message' => $error['message'],
            ...(is_string($reason) ? ['reason' => $reason] : []),
            ...($violation !== null ? ['quota' => ['allowance' => $isAllowance($violation), ...($limit !== null ? ['limit' => $limit] : [])]] : []),
        ];
    }
}
