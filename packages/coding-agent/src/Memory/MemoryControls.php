<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Memory;

use Pig\CodingAgent\Extensions\ExtensionUi;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Settings;
use Pig\CodingAgent\Tools\ToolSet;
use RuntimeException;

/** Controls for the current conversation. File names are keys from discovery, never client paths. */
final readonly class MemoryControls
{
    public function __construct(private AgentSession $session, private Settings $settings)
    {
    }

    private function checkAvailable(): void
    {
        if ($this->session->isIncognito() || MemoryPaths::isDisabledByEnv() || ToolSet::operations() !== null) {
            throw new RuntimeException('Persistent memory is unavailable in this session.');
        }
    }

    private function checkWrite(string $cwd): void
    {
        $this->checkAvailable();
        if (!$this->settings->memoryEnabled() || !$this->session->isIdle() || $this->session->cwd() !== $cwd) {
            throw new RuntimeException('The session changed. Reopen /memory and try again.');
        }
    }

    public function dreamPrompt(): string
    {
        if (!$this->settings->memoryEnabled() || MemoryPaths::isDisabledByEnv()) {
            throw new RuntimeException('Persistent memory is disabled (enable it in /memory or unset PIG_DISABLE_MEMORY).');
        }
        $this->checkAvailable();
        if (array_intersect(['Consolidation', 'Extraction'], $this->session->memoryTasks()) !== []) {
            throw new RuntimeException('Memory is being updated. Wait or cancel the task in /memory first.');
        }

        return $this->session->manualDreamPrompt();
    }

    public function set(string $name, bool $enabled): void
    {
        match ($name) {
            'memory' => $this->settings->setMemoryEnabled($enabled),
            'autoRecall' => $this->settings->setMemoryAutoRecall($enabled),
            'autoExtract' => $this->settings->setMemoryAutoExtract($enabled),
            'autoDream' => $this->settings->setAutoDreamEnabled($enabled),
            default => throw new RuntimeException('Unknown memory setting.'),
        };
        $this->session->syncMemorySettings($name);
    }

    /** @return list<string> */
    public function tasks(): array
    {
        $tasks = $this->session->memoryTasks();
        if ($this->session->hasPendingMemoryBatch() && !in_array('Extraction', $tasks, true)) {
            $tasks[] = 'Pending batch';
        }

        return $tasks;
    }

    /** @param array<string,mixed> $command @return array<string,mixed> */
    public function handle(array $command, ExtensionUi $ui): array
    {
        $this->checkAvailable();
        $action = $command['action'] ?? 'status';
        if ($action === 'set') {
            if (!is_string($command['setting'] ?? null) || !is_bool($command['enabled'] ?? null)) {
                throw new RuntimeException('Expected a memory setting and a boolean enabled value.');
            }
            // Another tab or the Packages panel can have updated the same settings file.
            $this->settings->reload();
            $this->set($command['setting'], $command['enabled']);
        } elseif ($action === 'cancel') {
            $this->session->cancelMemoryTasks();
        } elseif (!in_array($action, ['status', 'preview', 'check', 'edit', 'delete'], true)) {
            throw new RuntimeException('Unknown memory action.');
        }

        if (!$this->settings->memoryEnabled()) {
            if (!in_array($action, ['status', 'set', 'cancel'], true)) {
                throw new RuntimeException('Persistent memory is disabled.');
            }
            return ['settings' => ['memory' => false]];
        }

        $cwd = $this->session->cwd();
        $dirs = array_filter(['global' => MemoryPaths::globalDir(), 'project' => MemoryPaths::projectDir($cwd)]);
        if (in_array($action, ['preview', 'check', 'edit', 'delete'], true)) {
            $scope = $command['scope'] ?? null;
            if (!is_string($scope) || !isset($dirs[$scope])) {
                throw new RuntimeException('Unknown memory scope.');
            }
            $dir = $dirs[$scope];
            if ($action === 'check') {
                return ['issues' => MemoryIndex::issues($dir)];
            }
            $name = $command['name'] ?? null;
            if (!is_string($name)) {
                throw new RuntimeException('Expected a memory file name.');
            }
            $path = MemoryIndex::file($cwd, $dir, $name);
            $limit = MemoryStore::MAX_ENTRYPOINT_BYTES;
            $raw = is_file($path) ? file_get_contents($path, length: $limit + 1) : '';
            if ($raw === false) {
                throw new RuntimeException('Cannot read memory file.');
            }
            $truncated = strlen($raw) > $limit;
            if ($action === 'preview') {
                return ['text' => mb_scrub(mb_strcut($raw, 0, $limit, 'UTF-8'), 'UTF-8'), 'truncated' => $truncated];
            }
            if (!$this->session->isIdle()) {
                throw new RuntimeException('Wait for the current turn to finish before editing memory.');
            }
            if ($action === 'edit') {
                if ($truncated || !mb_check_encoding($raw, 'UTF-8')) {
                    throw new RuntimeException('Only complete UTF-8 previews can be edited in Web.');
                }
                $text = $ui->editor("$scope: $name", $raw);
                if ($text !== null && $text !== $raw) {
                    $this->checkWrite($cwd);
                    MemoryIndex::save($cwd, $dir, $name, $raw, $text);
                    $this->session->loadout()?->invalidateMemoryCache();
                }
            } elseif ($name === MemoryStore::ENTRYPOINT_NAME) {
                throw new RuntimeException('Cannot delete the memory index.');
            } elseif ($ui->confirm("Delete $name and its index entry?", $dir)) {
                $this->checkWrite($cwd);
                $this->session->deleteMemoryTopic($dir, $name);
            }
        }

        $files = [];
        foreach ($dirs as $scope => $dir) {
            $files[$scope] = [MemoryStore::ENTRYPOINT_NAME, ...array_keys(MemoryStore::topicFiles($dir))];
        }
        return [
            'settings' => [
                'memory' => true,
                'autoRecall' => $this->settings->memoryAutoRecall(),
                'autoExtract' => $this->settings->memoryAutoExtract(),
                'autoDream' => $this->settings->autoDreamEnabled(),
            ],
            'files' => $files,
            'lastDream' => DreamLock::readLastConsolidatedAt($dirs['project'] ?? $dirs['global']),
            'tasks' => $this->tasks(),
            'results' => $this->session->memoryResults(),
        ];
    }
}
