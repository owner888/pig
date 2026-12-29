<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Memory;

use Closure;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Agent\AgentTool;
use Pig\Agent\ThinkingLevel;
use Pig\Ai\AssistantMessage;
use Pig\Ai\Model;
use Pig\Ai\SimpleStreamOptions;
use Pig\Ai\StopReason;
use Pig\Ai\SystemMessage;
use Pig\Ai\Tool;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\TranscriptContext;
use Pig\Ai\Utils\AssistantMessageEventStream;
use Pig\Ai\Utils\Transcript;
use Pig\Async\Deferred;
use Pig\Async\Loop;
use Pig\CodingAgent\CodingAgent;
use Pig\CodingAgent\Prompt\SystemPrompt;
use Pig\CodingAgent\Tools\Paths;
use Pig\CodingAgent\Tools\ToolSet;
use RuntimeException;

/** One cancellable, bounded writer shared by background extraction and consolidation. */
final class MemoryWorker
{
    public const array TOOLS = ['read', 'bash', 'edit', 'write'];

    private ?Deferred $lockWait = null;
    private ?Agent $agent = null;
    private bool $cancelled = false;
    private string $stage = 'preparation';

    /** @param array<string, true> $excluded */
    public function __construct(private readonly int $since, private readonly array $excluded = [])
    {
    }

    public function failureStage(): string
    {
        return $this->stage;
    }

    public function cancel(): void
    {
        $this->cancelled = true;
        if ($this->lockWait !== null && !$this->lockWait->future->isComplete()) {
            $this->lockWait->complete(null);
        }
        $this->agent?->abort();
    }

    public function cancelled(): bool
    {
        return $this->cancelled;
    }

    /** @param resource $lock */
    private function acquire($lock): void
    {
        // Only retry local contention, never a model request. Bound the retained transcript
        // to about 30 seconds and let shutdown interrupt even the longest backoff.
        $scheduler = Loop::scheduler();
        for ($attempt = 0; !$this->cancelled; $attempt++) {
            if (flock($lock, LOCK_EX | LOCK_NB, $busy)) {
                return;
            }
            if (!$busy || $attempt === 10) {
                throw new RuntimeException('Could not acquire the memory writer lock');
            }
            $wait = $this->lockWait = new Deferred();
            $timer = $scheduler->delay(min(5.0, 0.1 * 2 ** $attempt), static function () use ($wait): void {
                if (!$wait->future->isComplete()) {
                    $wait->complete(null);
                }
            });
            try {
                $wait->future->await();
            } finally {
                $scheduler->cancel($timer);
                $this->lockWait = null;
            }
        }

        throw new RuntimeException('Memory writer cancelled');
    }

    /**
     * @param list<mixed> $messages Pending turns for extraction, empty for consolidation.
     * @return list<string> Distinct paths with confirmed writes.
     */
    public function run(
        string $cwd,
        Model $model,
        ?string $apiKey,
        array $messages,
        Closure $buildPrompt,
        int $maxTurns,
        Closure $stream,
        Closure $buildOptions,
        Closure $recordUsage,
        ?string $home,
        ?SessionSearchTool $history = null,
    ): array {
        $this->stage = 'writer lock';
        $lock = MemoryStore::openWriterLock($home);

        try {
            $this->acquire($lock);
            // Another process may have changed the manifest while we were waiting.
            $this->stage = 'preparation';
            $excluded = $this->excluded + MemoryIndex::deletedSince($cwd, $home, $this->since);
            $prompt = $buildPrompt();
            if ($excluded !== []) {
                $prompt .= "\nThe user deleted topics during this batch. Do not restore them or their links from the earlier conversation.";
            }

            $available = ToolSet::create($cwd, self::TOOLS);
            $names = self::TOOLS;
            // Only consolidation opts in. Extraction must never go beyond its pending batch.
            if ($history !== null) {
                $available[] = $history;
                $names[] = $history->definition()->name;
            }
            $tools = MemoryToolGuard::wrap($available, $cwd, $home, $excluded);
            $turns = 0;
            $this->agent = new Agent(new AgentOptions(
                apiKey: $apiKey,
                convertToLlm: CodingAgent::toLlm(...),
                streamFn: function (Model $m, TranscriptContext $context, SimpleStreamOptions $options) use ($stream, $buildOptions, $maxTurns, &$turns): AssistantMessageEventStream {
                    if ($this->cancelled || ++$turns > $maxTurns) {
                        throw new RuntimeException('Memory worker cancelled or turn limit reached');
                    }
                    $opts = $buildOptions($m, new SimpleStreamOptions(
                        maxTokens: $options->maxTokens,
                        apiKey: $options->apiKey,
                        signal: $options->signal,
                        maxRetries: 0,
                    ));
                    $options->signal?->throwIfAborted();

                    return $stream($m, $context, $opts);
                },
            ));
            $this->agent->setModel($model);
            $this->agent->setThinkingLevel(ThinkingLevel::Off);
            $this->agent->setTools($tools);

            $memory = MemoryPrompt::build($cwd, $names, $home);
            array_unshift($messages, new SystemMessage(
                '',
                SystemPrompt::sections($cwd, $names, contextFiles: [], memory: $memory),
                array_map(static fn (AgentTool $tool): Tool => Transcript::toToolDeclaration($tool->definition()), $tools),
                null,
                0,
            ));

            $this->agent->replaceMessages($messages);
            $this->stage = 'model request';
            $this->agent->prompt($prompt);
            $output = array_slice($this->agent->state->messages, count($messages));
            $last = null;
            foreach ($output as $message) {
                if (!$message instanceof AssistantMessage) {
                    continue;
                }
                $last = $message;
                $usage = $message->usage;
                if ($usage->totalTokens > 0 || $usage->input > 0 || $usage->output > 0) {
                    $recordUsage($message->provider, $message->responseModel ?? $message->model, $usage);
                }
            }

            if ($this->cancelled || $last?->stopReason !== StopReason::Stop) {
                throw new RuntimeException('Memory worker did not finish successfully');
            }

            $this->stage = 'memory write';

            return self::writtenPaths($output, $cwd, $home, requireSuccess: true);
        } finally {
            $this->agent = null;
            fclose($lock);
        }
    }

    /**
     * @param list<mixed> $messages
     * @return list<string>
     */
    public static function writtenPaths(array $messages, string $cwd, ?string $home = null, bool $requireSuccess = false): array
    {
        $calls = [];
        $written = [];
        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage) {
                foreach ($message->toolCalls() as $call) {
                    if (in_array($call->name, ['write', 'edit'], true)) {
                        $calls[$call->id] = $call->arguments['path'] ?? '';
                    }
                }
            } elseif ($message instanceof ToolResultMessage && isset($calls[$message->toolCallId])) {
                $path = $calls[$message->toolCallId];
                if (!$message->isError && is_string($path) && $path !== '') {
                    $absolute = Paths::resolve($path, $cwd);
                    if (MemoryPaths::isWithinMemoryDir($absolute, $cwd, $home)) {
                        $written[$absolute] = true;
                    }
                    unset($calls[$message->toolCallId]);
                }
            }
        }
        if ($requireSuccess && $calls !== []) {
            throw new RuntimeException('Memory write failed or did not return a result');
        }

        return array_keys($written);
    }
}
