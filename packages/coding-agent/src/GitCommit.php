<?php

declare(strict_types=1);

namespace Pig\CodingAgent;

use Pig\Ai\Context;
use Pig\Ai\SimpleStreamOptions;
use Pig\Ai\StopReason;
use Pig\Ai\Stream;
use Pig\Ai\TextContent;
use Pig\Ai\UserMessage;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Tools\ToolSet;
use RuntimeException;

/** The terminal and Web /commit. Git always runs where the conversation's tools run. */
final class GitCommit
{
    public static function status(string $cwd): string
    {
        [$code, $out, $err] = ToolSet::run(['git', 'status', '--porcelain', '--untracked-files=all'], $cwd);
        if ($code !== 0) {
            throw new RuntimeException('git status failed: ' . trim($err));
        }

        return rtrim($out);
    }

    public static function generate(AgentSession $session, string $status): string
    {
        $model = $session->model() ?? throw new RuntimeException('No model selected to generate commit message.');
        $cwd = $session->cwd();
        [$code, $diff] = ToolSet::run(['git', 'diff', 'HEAD'], $cwd);
        if ($code !== 0 || trim($diff) === '') {
            [, $diff] = ToolSet::run(['git', 'diff'], $cwd);
        }
        if (trim($diff) === '') {
            $diff = $status;
        }

        if (strlen($diff) > 20000) {
            $diff = mb_strcut($diff, 0, 20000, 'UTF-8') . "\n... [diff truncated]";
        }

        $prompt = "Based on the following git changes, write a concise, precise git commit message following Conventional Commits format (e.g. 'feat(core): add feature' or 'fix(auth): fix token bug').\n"
            . "Output ONLY the commit message itself on 1-2 lines, with no quotes, no markdown fences, no extra explanations:\n\n"
            . $diff;

        $reply = Stream::simple(
            $model,
            new Context([new UserMessage($prompt)], systemPrompt: 'You are an expert software developer writing clean Conventional Commits git messages.'),
            new SimpleStreamOptions(temperature: 0.2, apiKey: $session->keyFor($model)),
        )->result()->await();
        if ($reply->stopReason !== StopReason::Stop) {
            throw new RuntimeException('Commit message generation stopped: ' . ($reply->errorMessage ?? $reply->stopReason->value));
        }

        $text = '';
        foreach ($reply->content as $part) {
            if ($part instanceof TextContent) {
                $text .= $part->text;
            }
        }
        $message = trim((string) preg_replace('/^```[a-z]*\n|```$/i', '', trim($text)));
        if ($message === '') {
            throw new RuntimeException('Failed to generate commit message.');
        }

        return $message;
    }

    public static function execute(string $cwd, string $message): string
    {
        [$code, , $err] = ToolSet::run(['git', 'add', '-A'], $cwd);
        if ($code !== 0) {
            throw new RuntimeException('git add failed: ' . trim($err));
        }

        [$code, $out, $err] = ToolSet::run(['git', 'commit', '-m', $message], $cwd);
        if ($code !== 0) {
            throw new RuntimeException('git commit failed: ' . trim($err !== '' ? $err : $out));
        }

        return trim($out);
    }
}
