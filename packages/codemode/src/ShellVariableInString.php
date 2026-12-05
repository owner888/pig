<?php

declare(strict_types=1);

namespace Pig\Codemode;

/**
 * What `Undefined variable $rc` really means when `$rc` sits in a `"..."` string or a heredoc —
 * pig's own; upstream runs JavaScript, whose template literals only read `${...}`.
 *
 * A shell command needs `'` for its own quoting, so a model puts it in `"..."`, and PHP takes the
 * shell's `rc=$?; ...; exit $rc` as its own `$rc`. The warning, made an error, is the better end:
 * left a warning, `exit $rc` became `exit ` and a failing test run reported success. Shown that PHP
 * read the shell's variable, the model moves the command into a nowdoc.
 */
final class ShellVariableInString
{
    /**
     * The sentence to add to the error, or null when `$message` is not an undefined variable, or
     * that variable is not read bare inside a `"..."` string or heredoc in `$code` — a `{$x}` is
     * PHP on purpose. Lines are counted as the script's error counts them: after a leading
     * `<?php`, as the sandbox takes it off.
     */
    public static function hint(string $message, string $code): ?string
    {
        if (preg_match('/^Undefined variable (\$[A-Za-z_][A-Za-z0-9_]*)/', $message, $match) !== 1) {
            return null;
        }

        $body = preg_replace('/^\s*<\?php\s*/', '', $code) ?? $code;
        // A space, not a newline, after the tag, so token lines are the body's lines.
        $tokens = token_get_all('<?php ' . $body);
        $inside = false;

        foreach ($tokens as $i => $token) {
            if ($token === '"') {
                $inside = !$inside;
            } elseif (is_array($token) && $token[0] === T_START_HEREDOC) {
                $inside = !str_contains($token[1], "'");
            } elseif (is_array($token) && $token[0] === T_END_HEREDOC) {
                $inside = false;
            } elseif ($inside && is_array($token) && $token[0] === T_VARIABLE && $token[1] === $match[1] && ($tokens[$i - 1][0] ?? null) !== T_CURLY_OPEN) {
                return "Line {$token[2]}: PHP read {$match[1]} inside \"...\" or a heredoc as its own variable; a shell's {$match[1]} goes in a nowdoc (<<<'TEXT' on its own line, the text, then TEXT).";
            }
        }

        return null;
    }
}
