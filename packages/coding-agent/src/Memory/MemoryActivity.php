<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Memory;

/** Last outcome per task and category, in this session only. Never store a query or provider error. */
final class MemoryActivity
{
    /** @var array<string, string> */
    private array $latest = [];

    public function record(string $task, string $result, string $reason = ''): void
    {
        $key = "$task: $result";
        unset($this->latest[$key]);
        $this->latest[$key] = date('H:i:s') . "  $key" . ($reason === '' ? '' : " — $reason");
    }

    /** @return list<string> */
    public function latest(): array
    {
        return array_reverse(array_values($this->latest));
    }

    public function clear(): void
    {
        $this->latest = [];
    }
}
