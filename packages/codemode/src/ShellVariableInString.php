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
     * The sentence to add to the error, or null when `$message` is neither an undefined variable
     * read bare inside a `"..."` string or heredoc in `$code` — a `{$x}` is PHP on purpose — nor
     * PHP's deprecation of `${NAME}` in one. That deprecation, a thrown error here, says to write
     * `{$NAME}`, which for a shell's `${HOME}` is the wrong fix. Lines are counted as the script's
     * error counts them: after a leading `<?php`, as the sandbox takes it off.
     */
    public static function hint(string $message, string $code): ?string
    {
        if (preg_match('/^Undefined variable (\$[A-Za-z_][A-Za-z0-9_]*)/', $message, $match) === 1) {
            $variable = $match[1];
        } elseif (str_starts_with($message, 'Using ${var} in strings is deprecated')) {
            $variable = null;
        } else {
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
            } elseif (!$inside || !is_array($token)) {
                continue;
            } elseif ($variable !== null && $token[0] === T_VARIABLE && $token[1] === $variable && ($tokens[$i - 1][0] ?? null) !== T_CURLY_OPEN) {
                return self::sentence($token[2], $variable);
            } elseif ($variable === null && $token[0] === T_DOLLAR_OPEN_CURLY_BRACES && ($tokens[$i + 1][0] ?? null) === T_STRING_VARNAME) {
                return self::sentence($token[2], '${' . $tokens[$i + 1][1] . '}');
            }
        }

        return null;
    }

    private static function sentence(int $line, string $written): string
    {
        return "Line {$line}: PHP read {$written} inside \"...\" or a heredoc as its own variable; a shell's {$written} goes in a nowdoc (<<<'TEXT' on its own line, the text, then TEXT).";
    }
}
