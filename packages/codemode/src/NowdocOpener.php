<?php

declare(strict_types=1);

namespace Pig\Codemode;

use PhpToken;

/** The model wrote `<<'SH'` instead of `<<<'SH'`; PHP only reports an unexpected shift token. */
final class NowdocOpener
{
    public static function hint(string $code, string $stack): ?string
    {
        if (preg_match('/\AParseError: syntax error, unexpected token "<<"(?:,[^\r\n]*)? in script line (\d+)\b/', $stack, $error) !== 1) {
            return null;
        }

        $line = (int) $error[1];
        $source = '<?php ' . (preg_replace('/^\s*<\?php\s*/', '', $code) ?? $code);
        $previous = null;

        foreach (PhpToken::tokenize($source) as $token) {
            // A shift after an operand is not an opener, even if it ends in a quoted word.
            if (
                $token->line === $line && $token->is(T_SL)
                && $previous?->is([T_DOUBLE_ARROW, T_RETURN, '=', '(', '[', ','])
                && preg_match("/\\G<<[ \t]*('[A-Za-z_][A-Za-z0-9_]*')[ \t]*(?=\\r?\\n)/", $source, $label, 0, $token->pos) === 1
            ) {
                return "Line {$line}: the nowdoc opener is missing a `<`. Write `<<<{$label[1]}`.";
            }

            if (!$token->isIgnorable()) {
                $previous = $token;
            }
        }

        return null;
    }
}
