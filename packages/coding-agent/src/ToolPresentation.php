<?php

declare(strict_types=1);

namespace Pig\CodingAgent;

use Pig\CodingAgent\Tools\EditTool;
use Pig\CodingAgent\Tools\Paths;
use Pig\CodingAgent\Tools\Truncate;
use Pig\CodingAgent\Tools\Truncation;

/** Tool-specific display rules, independent of terminal and browser drawing. */
final class ToolPresentation
{
    private const array RESOURCE_FILES = ['AGENTS.override.md', 'AGENTS.md', 'AGENTS.MD', 'CLAUDE.md', 'CLAUDE.MD'];

    public static function rawPath(array $args): string
    {
        $path = $args['file_path'] ?? $args['path'] ?? '';
        return is_string($path) ? $path : '';
    }

    /** @return list<array{oldText: string, newText: string}>|null */
    public static function edits(array $args): ?array
    {
        $edits = EditTool::prepare($args)['edits'] ?? null;
        if (!is_array($edits) || $edits === [] || !array_is_list($edits)) {
            return null;
        }
        foreach ($edits as $edit) {
            if (!is_array($edit) || !is_string($edit['oldText'] ?? null) || !is_string($edit['newText'] ?? null)) {
                return null;
            }
        }
        return array_map(static fn (array $edit): array => ['oldText' => $edit['oldText'], 'newText' => $edit['newText']], $edits);
    }

    /** @return list<array{0: string, 1: string}> Colored text segments, without ANSI or HTML. */
    public static function heading(string $tool, array $args, ?string $cwd = null, bool $expanded = false): array
    {
        $path = self::rawPath($args);
        $home = Paths::expand('~');
        if ($home !== '~' && str_starts_with($path, $home)) {
            $path = '~' . substr($path, strlen($home));
        }
        $title = [[$tool, 'toolTitle']];
        $limit = $args['limit'] ?? null;
        $limitText = !is_scalar($limit) ? '' : ($tool === 'grep' ? ' limit ' . (string) $limit : ' (limit ' . (string) $limit . ')');
        $target = [$path === '' ? '...' : $path, $path === '' ? 'toolOutput' : 'accent'];
        switch ($tool) {
            case 'bash':
                $command = is_string($args['command'] ?? null) ? $args['command'] : '';
                $timeout = $args['timeout'] ?? null;
                return [['$ ' . ($command === '' ? '...' : $command), 'toolTitle'], [is_numeric($timeout) && $timeout > 0 ? " (timeout {$timeout}s)" : '', 'muted']];
            case 'read':
                $range = self::readRange($args['offset'] ?? null, $limit);
                $compact = $expanded ? null : self::compactRead(self::rawPath($args), $cwd);
                return [...($compact ?? [...$title, [' ', 'toolOutput'], $target]), [$range, 'warning']];
            case 'write':
            case 'edit':
                return [...$title, [' ', 'toolOutput'], $target];
            case 'ls':
                return [...$title, [' ', 'toolOutput'], [$path ?: '.', 'accent'], [$limitText, 'toolOutput']];
            case 'find':
            case 'grep':
                $pattern = is_string($args['pattern'] ?? null) ? $args['pattern'] : '';
                $glob = $args['glob'] ?? null;
                return [...$title, [' ', 'toolOutput'], [$tool === 'grep' ? "/{$pattern}/" : $pattern, 'accent'], [' in ' . ($path ?: '.'), 'toolOutput'], [$tool === 'grep' && is_string($glob) && $glob !== '' ? " ({$glob})" : '', 'toolOutput'], [$limitText, 'toolOutput']];
            default:
                return self::genericHeading($tool, $args, $expanded);
        }
    }

    /** @return list<array{0: string, 1: string}> */
    public static function genericHeading(string $tool, array $args, bool $expanded = false): array
    {
        $title = [[$tool, 'toolTitle']];
        if ($expanded || $args === []) {
            return $title;
        }
        $pairs = implode(' ', array_map(static fn (string|int $key, mixed $value): string => "{$key}=" . json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), array_keys($args), $args));
        return [...$title, [' ' . (mb_strlen($pairs) > 100 ? mb_substr($pairs, 0, 97) . '...' : $pairs), 'muted']];
    }

    /** @return list<array{0: string, 1: string}>|null */
    private static function compactRead(string $raw, ?string $cwd): ?array
    {
        if ($raw === '') {
            return null;
        }
        $absolute = Paths::resolve($raw, $cwd ?? (getcwd() ?: '.'));
        $file = basename($absolute);
        if ($file === 'SKILL.md') {
            return [['[skill] ', 'customMessageLabel'], [basename(dirname($absolute)) ?: $file, 'customMessageText']];
        }
        $root = (string) realpath(dirname(__DIR__, 3));
        $relative = $root !== '' && str_starts_with($absolute, $root . '/') ? substr($absolute, strlen($root) + 1) : null;
        if ($relative !== null && ($relative === 'README.md' || str_starts_with($relative, 'docs/') || str_starts_with($relative, 'examples/'))) {
            return [['read docs', 'toolTitle'], [' ' . $relative, 'accent']];
        }
        if (in_array($file, self::RESOURCE_FILES, true)) {
            return [['read resource', 'toolTitle'], [' ' . ($cwd === null ? $absolute : Paths::relative($absolute, $cwd)), 'accent']];
        }
        return null;
    }

    private static function readRange(mixed $offset, mixed $limit): string
    {
        if ($offset === null && $limit === null) {
            return '';
        }
        $start = $offset === null ? 1 : (is_numeric($offset) ? (int) $offset : null);
        if ($start === null || ($limit !== null && !is_numeric($limit))) {
            return '';
        }
        $end = $limit === null ? 0 : $start + (int) $limit - 1;
        return ":{$start}" . ($end !== 0 ? "-{$end}" : '');
    }

    public static function truncation(mixed $value): ?array
    {
        return match (true) {
            $value instanceof Truncation => get_object_vars($value),
            is_array($value) => $value,
            default => null,
        };
    }

    /** The tool's own footer is already shown as a separate warning. */
    public static function bashOutput(string $output, array $details): string
    {
        $tr = self::truncation($details['truncation'] ?? null);
        $marker = $details['fullOutputPath'] ?? $details['fullOutputError'] ?? null;
        if (($tr['truncated'] ?? false) && is_string($marker) && str_ends_with(rtrim($output), ']')) {
            $footer = strrpos($output, "\n\n[");
            if ($footer !== false && str_contains(substr($output, $footer), $marker)) {
                return rtrim(substr($output, 0, $footer));
            }
        }
        return $output;
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> Translation keys and their values. */
    public static function warnings(string $tool, array $details): array
    {
        if (!in_array($tool, ['bash', 'read', 'ls', 'find', 'grep'], true)) {
            return [];
        }
        $tr = self::truncation($details['truncation'] ?? null);
        $cut = $tr['truncated'] ?? false;
        $size = Truncate::size((int) ($tr['maxBytes'] ?? Truncate::MAX_BYTES));
        $warnings = [];
        if ($tool === 'bash') {
            if (is_string($details['fullOutputPath'] ?? null)) {
                $warnings[] = ['full_output', ['path' => $details['fullOutputPath']]];
            } elseif (is_string($details['fullOutputError'] ?? null)) {
                $warnings[] = ['full_output_error', ['error' => $details['fullOutputError']]];
            }
        }
        if ($cut && in_array($tool, ['bash', 'read'], true)) {
            if ($tool === 'read' && ($tr['firstLineExceedsLimit'] ?? false)) {
                $warnings[] = ['first_line_exceeds', ['size' => $size]];
            } elseif (($tr['truncatedBy'] ?? null) === 'lines' && isset($tr['outputLines'], $tr['totalLines'])) {
                $lines = ['shown' => $tr['outputLines'], 'total' => $tr['totalLines']];
                $warnings[] = $tool === 'read' ? ['truncated_read_lines', [...$lines, 'max' => $tr['maxLines'] ?? Truncate::MAX_LINES]] : ['truncated_showing', $lines];
            } elseif (isset($tr['outputLines'])) {
                $warnings[] = ['truncated_shown', ['shown' => $tr['outputLines'], 'size' => $size]];
            }
        }
        if (in_array($tool, ['ls', 'find', 'grep'], true)) {
            [$field, $key] = match ($tool) {
                'ls' => ['entryLimitReached', 'limit_entries'],
                'find' => ['resultLimitReached', 'limit_results'],
                'grep' => ['matchLimitReached', 'limit_matches'],
            };
            if ($details[$field] ?? false) {
                $warnings[] = [$key, ['count' => $details[$field]]];
            }
            if ($cut) {
                $warnings[] = ['limit_size', ['size' => $size]];
            }
            if ($tool === 'grep' && ($details['linesTruncated'] ?? false)) {
                $warnings[] = ['limit_long_lines', []];
            }
        }
        return $warnings;
    }

    public static function warningText(string $tool, array $details): string
    {
        $parts = array_map(static function (array $warning): string {
            [$key, $v] = $warning;
            return match ($key) {
                'full_output' => "Full output: {$v['path']}",
                'full_output_error' => "Could not save the full output: {$v['error']}",
                'first_line_exceeds' => "First line exceeds {$v['size']} limit",
                'truncated_read_lines' => "Truncated: showing {$v['shown']} of {$v['total']} lines ({$v['max']} line limit)",
                'truncated_showing' => "Truncated: showing {$v['shown']} of {$v['total']} lines",
                'truncated_shown' => "Truncated: {$v['shown']} lines shown ({$v['size']} limit)",
                'limit_entries' => "{$v['count']} entries limit",
                'limit_results' => "{$v['count']} results limit",
                'limit_matches' => "{$v['count']} matches limit",
                'limit_size' => "{$v['size']} limit",
                'limit_long_lines' => 'some lines truncated',
            };
        }, self::warnings($tool, $details));
        if ($parts === []) {
            return '';
        }
        return in_array($tool, ['ls', 'find', 'grep'], true) ? '[Truncated: ' . implode(', ', $parts) . ']' : '[' . implode('. ', $parts) . ']';
    }
}
