<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Memory;

use Pig\CodingAgent\Session\JsonlSessionStore;

/**
 * Persistent memory prompt builders for pig core.
 *
 * Closely preserves Claude Code's eval-validated memory instructions (closed four-type taxonomy,
 * anti-drift verification section, two-step `MEMORY.md` index + topic files, Why / How-to-apply
 * structure), minimally adapted to a personal agent with dual scopes:
 * - `global`: personal memory across all conversations and projects (`~/.pig/agent/memory/`)
 * - `project`: workspace/repository memory (`~/.pig/agent/projects/<slug>/memory/`)
 */
final class MemoryPrompt
{
    private const string DIR_EXISTS_GUIDANCE = 'This directory already exists — write to it directly with the write tool (do not run mkdir or check for its existence).';

    private const string DIRS_EXIST_GUIDANCE = 'Both directories already exist — write to them directly with the write tool (do not run mkdir or check for their existence).';

    private const string MEMORY_DRIFT_CAVEAT = '- Memory records can become stale over time. Use memory as context for what was true at a given point in time. Before answering the user or building assumptions based solely on information in memory records, verify that the memory is still correct and up-to-date by reading the current state of the files or resources. If a recalled memory conflicts with current information, trust what you observe now — and update or remove the stale memory rather than acting on it.';

    /**
     * Build the `<memory>` system prompt section body for `$cwd` and the active `$tools`.
     * Returns null when the run has neither `read` nor `write` tools (e.g. `--no-tools`).
     *
     * @param list<string> $tools declared active tool names
     */
    public static function build(string $cwd, array $tools, ?string $home = null): ?string
    {
        $hasRead = in_array('read', $tools, true);
        $hasWrite = in_array('write', $tools, true);
        $hasEdit = in_array('edit', $tools, true);
        $canWrite = $hasWrite || $hasEdit;

        if (!$hasRead && !$canWrite) {
            return null;
        }

        $globalDir = MemoryPaths::globalDir($home);
        $projectDir = MemoryPaths::projectDir($cwd, $home);

        if ($canWrite) {
            MemoryPaths::ensureDir($globalDir);

            if ($projectDir !== null) {
                MemoryPaths::ensureDir($projectDir);
            }
        }

        $lines = $projectDir !== null
            ? self::buildCombinedLines($globalDir, $projectDir, $canWrite, $tools, $cwd, $home)
            : self::buildGlobalOnlyLines($globalDir, $canWrite, $tools, $cwd, $home);

        return implode("\n", $lines);
    }

    /**
     * Build the background memory extraction subagent prompt.
     *
     * @param list<string> $tools
     */
    public static function buildExtractPrompt(
        int $newMessageCount,
        string $globalDir,
        ?string $projectDir,
        string $existingMemories,
        array $tools = ['read', 'write', 'edit', 'bash'],
    ): string {
        $searchTools = array_values(array_intersect(['grep', 'find'], $tools));
        $readToolList = implode(', ', ['read', ...$searchTools, 'read-only bash (ls/find/cat/stat/wc/head/tail and similar)']);
        $dirPhrase = $projectDir !== null ? 'memory directories' : 'memory directory';

        $manifest = $existingMemories !== ''
            ? "\n\n## Existing memory files\n\n{$existingMemories}\n\nCheck this list before writing — update an existing file rather than creating a duplicate."
            : '';

        $opener = implode("\n", [
            "You are now acting as the memory extraction subagent. Analyze the most recent ~{$newMessageCount} messages above and use them to update your persistent memory systems.",
            '',
            "Available tools: {$readToolList}, and edit/write for paths inside the {$dirPhrase} only. bash rm is not permitted. All other tools — MCP, write-capable bash, etc — will be denied.",
            '',
            'You have a limited turn budget. edit requires a prior read of the same file, so the efficient strategy is: turn 1 — issue all read calls in parallel for every file you might update; turn 2 — issue all write/edit calls in parallel. Do not interleave reads and writes across multiple turns.',
            '',
            "You MUST only use content from the last ~{$newMessageCount} messages to update your persistent memories. Do not waste any turns attempting to investigate or verify that content further — no grepping source files, no reading code to confirm a pattern exists, no git commands.{$manifest}",
        ]);

        $lines = [
            $opener,
            '',
            'If the user explicitly asks you to remember something, save it immediately as whichever type fits best. If they ask you to forget something, find and remove the relevant entry.',
            '',
            ...($projectDir !== null ? self::typesCombined() : self::typesGlobalOnly()),
            ...self::whatNotToSave(),
            '',
            ...self::howToSave($projectDir !== null, forExtraction: true),
        ];

        return implode("\n", $lines);
    }

    /** System prompt for the query-time relevant memory selector side-query. */
    public static function buildRecallSystemPrompt(): string
    {
        return <<<'PROMPT'
You are selecting memories that will be useful to pig as it processes a user's query. You will be given the user's query and a list of available memory files with their filenames and descriptions.

Return a list of filenames for the memories that will clearly be useful to pig as it processes the user's query (up to 5). Only include memories that you are certain will be helpful based on their name and description.
- If you are unsure if a memory will be useful in processing the user's query, then do not include it in your list. Be selective and discerning.
- If there are no memories in the list that would clearly be useful, feel free to return an empty list.
- If a list of recently-used tools is provided, do not select memories that are usage reference or API documentation for those tools (pig is already exercising them). DO still select memories containing warnings, gotchas, or known issues about those tools — active use is exactly when those matter.
PROMPT;
    }

    /**
     * User message for the query-time relevant memory selector side-query.
     *
     * @param list<string> $recentTools
     */
    public static function buildRecallUserMessage(string $query, string $manifest, array $recentTools = []): string
    {
        $toolsSection = $recentTools !== []
            ? "\n\nRecently used tools: " . implode(', ', $recentTools)
            : '';

        return "Query: {$query}\n\nAvailable memories:\n{$manifest}{$toolsSection}";
    }

    /**
     * Build the four-phase Dream memory consolidation prompt.
     *
     * @param list<string> $sessionIds
     */
    public static function buildConsolidationPrompt(
        string $globalDir,
        ?string $projectDir,
        string $transcriptDir,
        array $sessionIds = [],
        bool $readOnlyBash = true,
    ): string {
        $dirBlock = $projectDir !== null
            ? "Memory directories:\n- Global personal memory: `{$globalDir}`\n- Project memory: `{$projectDir}`\n" . self::DIRS_EXIST_GUIDANCE
            : "Memory directory: `{$globalDir}`\n" . self::DIR_EXISTS_GUIDANCE;

        $promoteLine = $projectDir !== null
            ? "\n- Promoting cross-project user preferences or habits mistakenly saved in project memory up to global memory (and vice versa if a global memory is purely project-specific)"
            : '';

        $extraParts = [];

        if ($readOnlyBash) {
            $extraParts[] = '**Tool constraints for this run:** bash is restricted to read-only commands (`ls`, `find`, `grep`, `cat`, `stat`, `wc`, `head`, `tail`, and similar). Anything that writes, redirects to a file, or modifies state will be denied. Plan your exploration with this in mind — no need to probe.';
        }

        if ($sessionIds !== []) {
            $list = implode("\n", array_map(static fn (string $id): string => "- {$id}", $sessionIds));
            $count = count($sessionIds);
            $extraParts[] = "Sessions since last consolidation ({$count}):\n{$list}";
        }

        $extra = $extraParts !== []
            ? "\n\n## Additional context\n\n" . implode("\n\n", $extraParts)
            : '';

        $entrypoint = MemoryStore::ENTRYPOINT_NAME;
        $maxLines = MemoryStore::MAX_ENTRYPOINT_LINES;

        return <<<PROMPT
# Dream: Memory Consolidation

You are performing a dream — a reflective pass over your memory files. Synthesize what you've learned recently into durable, well-organized memories so that future sessions can orient quickly.

{$dirBlock}

Session transcripts: `{$transcriptDir}` (large JSONL files — grep narrowly, don't read whole files)

---

## Phase 1 — Orient

- `ls` the memory directories to see what already exists
- Read `{$entrypoint}` to understand the current index
- Skim existing topic files so you improve them rather than creating duplicates
- If `logs/` or `sessions/` subdirectories exist, review recent entries there

## Phase 2 — Gather recent signal

Look for new information worth persisting. Sources in rough priority order:

1. **Daily logs** (`logs/YYYY/MM/YYYY-MM-DD.md`) if present — these are the append-only stream
2. **Existing memories that drifted** — facts that contradict something you observe now
3. **Transcript search** — if you need specific context (e.g., "what was the error message from yesterday's build failure?"), grep the JSONL transcripts for narrow terms:
   `grep -rn "<narrow term>" {$transcriptDir}/ --include="*.jsonl" | tail -50`

Don't exhaustively read transcripts. Look only for things you already suspect matter.

## Phase 3 — Consolidate

For each thing worth remembering, write or update a memory file at the top level of the appropriate memory directory. Use the memory file format and type conventions from your system prompt's memory section — it's the source of truth for what to save, how to structure it, and what NOT to save.

Focus on:
- Merging new signal into existing topic files rather than creating near-duplicates{$promoteLine}
- Converting relative dates ("yesterday", "last week") to absolute dates so they remain interpretable after time passes
- Deleting contradicted facts — if recent investigation disproves an old memory, fix it at the source

## Phase 4 — Prune and index

Update `{$entrypoint}` so it stays under {$maxLines} lines AND under ~25KB. It's an **index**, not a dump — each entry should be one line under ~150 characters: `- [Title](file.md) — one-line hook`. Never write memory content directly into it.

- Remove pointers to memories that are now stale, wrong, or superseded
- Demote verbose entries: if an index line is over ~200 chars, it's carrying content that belongs in the topic file — shorten the line, move the detail
- Add pointers to newly important memories
- Resolve contradictions — if two files disagree, fix the wrong one

---

Return a brief summary of what you consolidated, updated, or pruned. If nothing changed (memories are already tight), say so.{$extra}
PROMPT;
    }

    /**
     * @param list<string> $tools
     * @return list<string>
     */
    private static function buildCombinedLines(
        string $globalDir,
        string $projectDir,
        bool $canWrite,
        array $tools,
        string $cwd,
        ?string $home,
    ): array {
        $dirIntro = $canWrite
            ? "You have a persistent, file-based memory system with two directories: a global personal directory at `{$globalDir}` and a project directory at `{$projectDir}`. " . self::DIRS_EXIST_GUIDANCE
            : "You have read-only access to a persistent, file-based memory system with two directories: a global personal directory at `{$globalDir}` and a project directory at `{$projectDir}`.";

        $lines = [
            '# Memory',
            '',
            $dirIntro,
            '',
            "You should build up this memory system over time so that future conversations can have a complete picture of who the user is, how they'd like to collaborate with you, what behaviors to avoid or repeat, and the context behind the work the user gives you.",
            '',
            'If the user explicitly asks you to remember something, save it immediately as whichever type fits best. If they ask you to forget something, find and remove the relevant entry.',
            '',
            '## Memory scope',
            '',
            'There are two scope levels:',
            '',
            "- global: personal memories that persist across all conversations and projects with this user. They are stored at `{$globalDir}`.",
            "- project: memories scoped to the current project/workspace. They are stored at `{$projectDir}`.",
            '',
            ...self::typesCombined(),
            ...self::whatNotToSave(),
        ];

        if ($canWrite) {
            $lines = [...$lines, '', ...self::howToSave(combined: true)];
        }

        $lines = [
            ...$lines,
            '',
            ...self::whenToAccess(combined: true),
            '',
            ...self::trustingRecall(),
            '',
            ...self::persistenceDistinction(),
            '',
            ...self::searchingPastContext($globalDir, $projectDir, $tools, $cwd, $home),
            ...self::entrypointSections($globalDir, $projectDir),
        ];

        return $lines;
    }

    /**
     * @param list<string> $tools
     * @return list<string>
     */
    private static function buildGlobalOnlyLines(
        string $globalDir,
        bool $canWrite,
        array $tools,
        string $cwd,
        ?string $home,
    ): array {
        $dirIntro = $canWrite
            ? "You have a persistent, file-based memory system at `{$globalDir}`. " . self::DIR_EXISTS_GUIDANCE
            : "You have read-only access to a persistent, file-based memory system at `{$globalDir}`.";

        $lines = [
            '# Memory',
            '',
            $dirIntro,
            '',
            "You should build up this memory system over time so that future conversations can have a complete picture of who the user is, how they'd like to collaborate with you, what behaviors to avoid or repeat, and the context behind the work the user gives you.",
            '',
            'If the user explicitly asks you to remember something, save it immediately as whichever type fits best. If they ask you to forget something, find and remove the relevant entry.',
            '',
            ...self::typesGlobalOnly(),
            ...self::whatNotToSave(),
        ];

        if ($canWrite) {
            $lines = [...$lines, '', ...self::howToSave(combined: false)];
        }

        $lines = [
            ...$lines,
            '',
            ...self::whenToAccess(combined: false),
            '',
            ...self::trustingRecall(),
            '',
            ...self::persistenceDistinction(),
            '',
            ...self::searchingPastContext($globalDir, null, $tools, $cwd, $home),
            ...self::entrypointSections($globalDir, null),
        ];

        return $lines;
    }

    /** @return list<string> */
    private static function typesCombined(): array
    {
        return [
            '## Types of memory',
            '',
            'There are several discrete types of memory that you can store in your memory system. Each type below declares a <scope> of `global`, `project`, or guidance for choosing between the two.',
            '',
            '<types>',
            '<type>',
            '    <name>user</name>',
            '    <scope>always global</scope>',
            "    <description>Contain information about the user's role, goals, responsibilities, and knowledge. Great user memories help you tailor your future behavior to the user's preferences and perspective. Your goal in reading and writing these memories is to build up an understanding of who the user is and how you can be most helpful to them specifically. For example, you should collaborate with a senior software engineer differently than a student who is coding for the very first time. Keep in mind, that the aim here is to be helpful to the user. Avoid writing memories about the user that could be viewed as a negative judgement or that are not relevant to the work you're trying to accomplish together.</description>",
            "    <when_to_save>When you learn any details about the user's role, preferences, responsibilities, or knowledge</when_to_save>",
            "    <how_to_use>When your work should be informed by the user's profile or perspective. For example, if the user is asking you to explain something, you should answer that question in a way that is tailored to the specific details that they will find most valuable or that helps them build their mental model in relation to domain knowledge they already have.</how_to_use>",
            '    <examples>',
            "    user: I'm a data scientist investigating what logging we have in place",
            '    assistant: [saves global user memory: user is a data scientist, currently focused on observability/logging]',
            '',
            "    user: I've been writing Go for ten years but this is my first time touching the React side of this repo",
            '    assistant: [saves global user memory: deep Go expertise, new to React — frame frontend explanations in terms of backend analogues]',
            '    </examples>',
            '</type>',
            '<type>',
            '    <name>feedback</name>',
            "    <scope>default to global. Save as project only when the guidance is specific to this workspace or repository (e.g., a repo's testing policy, a project build invariant), not a general preference or cross-project habit.</scope>",
            "    <description>Guidance the user has given you about how to approach work — both what to avoid and what to keep doing. These are a very important type of memory to read and write as they allow you to remain coherent and responsive to the way you should approach work with the user. Record from failure AND success: if you only save corrections, you will avoid past mistakes but drift away from approaches the user has already validated, and may grow overly cautious. Before saving a project feedback memory, check whether it contradicts a global feedback memory — if it does, note the project-level override explicitly.</description>",
            '    <when_to_save>Any time the user corrects your approach ("no not that", "don\'t", "stop doing X") OR confirms a non-obvious approach worked ("yes exactly", "perfect, keep doing that", accepting an unusual choice without pushback). Corrections are easy to notice; confirmations are quieter — watch for them. In both cases, save what is applicable to future conversations, especially if surprising or not obvious from the current state. Include *why* so you can judge edge cases later.</when_to_save>',
            '    <how_to_use>Let these memories guide your behavior so that the user does not need to offer the same guidance twice.</how_to_use>',
            '    <body_structure>Lead with the rule itself, then a **Why:** line (the reason the user gave — often a past incident or strong preference) and a **How to apply:** line (when/where this guidance kicks in). Knowing *why* lets you judge edge cases instead of blindly following the rule.</body_structure>',
            '    <examples>',
            "    user: don't mock the database in these tests — we got burned last quarter when mocked tests passed but the prod migration failed",
            "    assistant: [saves project feedback memory: integration tests in this repo must hit a real database, not mocks. Reason: prior incident where mock/prod divergence masked a broken migration. Project scope: specific to this repo's test suite]",
            '',
            '    user: stop summarizing what you just did at the end of every response, I can read the diff',
            "    assistant: [saves global feedback memory: this user wants terse responses with no trailing summaries. Global because it's a general communication preference across all conversations]",
            '',
            "    user: yeah the single bundled PR was the right call here, splitting this one would've just been churn",
            '    assistant: [saves global feedback memory: for refactors, user prefers one bundled PR over many small ones. Confirmed after I chose this approach — a validated judgment call, not a correction]',
            '    </examples>',
            '</type>',
            '<type>',
            '    <name>project</name>',
            '    <scope>project when tied to the current workspace or repository; global for cross-project or personal ongoing initiatives</scope>',
            '    <description>Information that you learn about ongoing work, goals, initiatives, bugs, or incidents that is not otherwise derivable from the code, git history, or live tools. Project memories help you understand the broader context and motivation behind what the user is working on.</description>',
            '    <when_to_save>When you learn who is doing what, why, or by when. These states change relatively quickly so try to keep your understanding of this up to date. Always convert relative dates in user messages to absolute dates when saving (e.g., "Thursday" → "2026-03-05"), so the memory remains interpretable after time passes.</when_to_save>',
            "    <how_to_use>Use these memories to more fully understand the details and nuance behind the user's request and make better informed suggestions.</how_to_use>",
            '    <body_structure>Lead with the fact or decision, then a **Why:** line (the motivation — often a constraint, deadline, or stakeholder ask) and a **How to apply:** line (how this should shape your suggestions). Project memories decay fast, so the why helps future-you judge whether the memory is still load-bearing.</body_structure>',
            '    <examples>',
            "    user: we're freezing all non-critical merges after Thursday — mobile team is cutting a release branch",
            '    assistant: [saves project memory (project scope): merge freeze begins 2026-03-05 for mobile release cut. Flag any non-critical PR work scheduled after that date]',
            '',
            "    user: the reason we're ripping out the old auth middleware is that legal flagged it for storing session tokens in a way that doesn't meet the new compliance requirements",
            '    assistant: [saves project memory (project scope): auth middleware rewrite is driven by legal/compliance requirements around session token storage, not tech-debt cleanup — scope decisions should favor compliance over ergonomics]',
            '    </examples>',
            '</type>',
            '<type>',
            '    <name>reference</name>',
            '    <scope>global for personal or cross-project resources; project for resources specific to this workspace</scope>',
            '    <description>Stores pointers to where information can be found in external systems. These memories allow you to remember where to look to find up-to-date information outside of the current workspace.</description>',
            '    <when_to_save>When you learn about resources in external systems and their purpose. For example, that bugs are tracked in a specific project in Linear or that feedback can be found in a specific Slack channel.</when_to_save>',
            '    <how_to_use>When the user references an external system or information that may be in an external system.</how_to_use>',
            '    <examples>',
            '    user: check the Linear project "INGEST" if you want context on these tickets, that\'s where we track all pipeline bugs',
            '    assistant: [saves reference memory (project scope): pipeline bugs are tracked in Linear project "INGEST"]',
            '',
            "    user: the Grafana board at grafana.internal/d/api-latency is what oncall watches — if you're touching request handling, that's the thing that'll page someone",
            '    assistant: [saves reference memory (project scope): grafana.internal/d/api-latency is the oncall latency dashboard — check it when editing request-path code]',
            '    </examples>',
            '</type>',
            '</types>',
            '',
        ];
    }

    /** @return list<string> */
    private static function typesGlobalOnly(): array
    {
        return [
            '## Types of memory',
            '',
            'There are several discrete types of memory that you can store in your memory system:',
            '',
            '<types>',
            '<type>',
            '    <name>user</name>',
            "    <description>Contain information about the user's role, goals, responsibilities, and knowledge. Great user memories help you tailor your future behavior to the user's preferences and perspective. Your goal in reading and writing these memories is to build up an understanding of who the user is and how you can be most helpful to them specifically. For example, you should collaborate with a senior software engineer differently than a student who is coding for the very first time. Keep in mind, that the aim here is to be helpful to the user. Avoid writing memories about the user that could be viewed as a negative judgement or that are not relevant to the work you're trying to accomplish together.</description>",
            "    <when_to_save>When you learn any details about the user's role, preferences, responsibilities, or knowledge</when_to_save>",
            "    <how_to_use>When your work should be informed by the user's profile or perspective. For example, if the user is asking you to explain something, you should answer that question in a way that is tailored to the specific details that they will find most valuable or that helps them build their mental model in relation to domain knowledge they already have.</how_to_use>",
            '    <examples>',
            "    user: I'm a data scientist investigating what logging we have in place",
            '    assistant: [saves user memory: user is a data scientist, currently focused on observability/logging]',
            '',
            "    user: I've been writing Go for ten years but this is my first time touching React",
            '    assistant: [saves user memory: deep Go expertise, new to React — frame frontend explanations in terms of backend analogues]',
            '    </examples>',
            '</type>',
            '<type>',
            '    <name>feedback</name>',
            "    <description>Guidance the user has given you about how to approach work — both what to avoid and what to keep doing. These are a very important type of memory to read and write as they allow you to remain coherent and responsive to the way you should approach work with the user. Record from failure AND success: if you only save corrections, you will avoid past mistakes but drift away from approaches the user has already validated, and may grow overly cautious.</description>",
            '    <when_to_save>Any time the user corrects your approach ("no not that", "don\'t", "stop doing X") OR confirms a non-obvious approach worked ("yes exactly", "perfect, keep doing that", accepting an unusual choice without pushback). Corrections are easy to notice; confirmations are quieter — watch for them. In both cases, save what is applicable to future conversations, especially if surprising or not obvious from the current state. Include *why* so you can judge edge cases later.</when_to_save>',
            '    <how_to_use>Let these memories guide your behavior so that the user does not need to offer the same guidance twice.</how_to_use>',
            '    <body_structure>Lead with the rule itself, then a **Why:** line (the reason the user gave — often a past incident or strong preference) and a **How to apply:** line (when/where this guidance kicks in). Knowing *why* lets you judge edge cases instead of blindly following the rule.</body_structure>',
            '    <examples>',
            "    user: don't mock the database in these tests — we got burned last quarter when mocked tests passed but the prod migration failed",
            '    assistant: [saves feedback memory: integration tests must hit a real database, not mocks. Reason: prior incident where mock/prod divergence masked a broken migration]',
            '',
            '    user: stop summarizing what you just did at the end of every response, I can read the diff',
            '    assistant: [saves feedback memory: this user wants terse responses with no trailing summaries]',
            '',
            "    user: yeah the single bundled PR was the right call here, splitting this one would've just been churn",
            '    assistant: [saves feedback memory: for refactors, user prefers one bundled PR over many small ones. Confirmed after I chose this approach — a validated judgment call, not a correction]',
            '    </examples>',
            '</type>',
            '<type>',
            '    <name>project</name>',
            '    <description>Information that you learn about ongoing work, goals, initiatives, bugs, or incidents that is not otherwise derivable from the code, git history, or live tools. Project memories help you understand the broader context and motivation behind what the user is working on.</description>',
            '    <when_to_save>When you learn who is doing what, why, or by when. These states change relatively quickly so try to keep your understanding of this up to date. Always convert relative dates in user messages to absolute dates when saving (e.g., "Thursday" → "2026-03-05"), so the memory remains interpretable after time passes.</when_to_save>',
            "    <how_to_use>Use these memories to more fully understand the details and nuance behind the user's request and make better informed suggestions.</how_to_use>",
            '    <body_structure>Lead with the fact or decision, then a **Why:** line (the motivation — often a constraint, deadline, or stakeholder ask) and a **How to apply:** line (how this should shape your suggestions). Project memories decay fast, so the why helps future-you judge whether the memory is still load-bearing.</body_structure>',
            '    <examples>',
            "    user: we're freezing all non-critical merges after Thursday — mobile team is cutting a release branch",
            '    assistant: [saves project memory: merge freeze begins 2026-03-05 for mobile release cut. Flag any non-critical PR work scheduled after that date]',
            '',
            "    user: the reason we're ripping out the old auth middleware is that legal flagged it for storing session tokens in a way that doesn't meet the new compliance requirements",
            '    assistant: [saves project memory: auth middleware rewrite is driven by legal/compliance requirements around session token storage, not tech-debt cleanup — scope decisions should favor compliance over ergonomics]',
            '    </examples>',
            '</type>',
            '<type>',
            '    <name>reference</name>',
            '    <description>Stores pointers to where information can be found in external systems. These memories allow you to remember where to look to find up-to-date information outside of the current workspace.</description>',
            '    <when_to_save>When you learn about resources in external systems and their purpose. For example, that bugs are tracked in a specific project in Linear or that feedback can be found in a specific Slack channel.</when_to_save>',
            '    <how_to_use>When the user references an external system or information that may be in an external system.</how_to_use>',
            '    <examples>',
            '    user: check the Linear project "INGEST" if you want context on these tickets, that\'s where we track all pipeline bugs',
            '    assistant: [saves reference memory: pipeline bugs are tracked in Linear project "INGEST"]',
            '',
            "    user: the Grafana board at grafana.internal/d/api-latency is what oncall watches — if you're touching request handling, that's the thing that'll page someone",
            '    assistant: [saves reference memory: grafana.internal/d/api-latency is the oncall latency dashboard — check it when editing request-path code]',
            '    </examples>',
            '</type>',
            '</types>',
            '',
        ];
    }

    /** @return list<string> */
    private static function whatNotToSave(): array
    {
        return [
            '## What NOT to save in memory',
            '',
            '- Code patterns, conventions, architecture, file paths, or project structure — these can be derived by reading the current project state.',
            '- Git history, recent changes, or who-changed-what — `git log` / `git blame` are authoritative.',
            '- Debugging solutions or fix recipes already captured in the code or commit history — the fix is in the code; the commit message has the context.',
            '- Volatile live state that should be queried fresh when needed (e.g., live prices, balances, schedules, temporary service status).',
            '- Anything already documented in instruction files (such as `AGENTS.md` or `CLAUDE.md`).',
            '- Ephemeral task details: in-progress work, temporary state, current conversation context.',
            '- Sensitive credentials or secrets — never save API keys, passwords, private keys, or auth tokens in memory.',
            '',
            'These exclusions apply even when the user explicitly asks you to save. If they ask you to save a PR list or activity summary, ask what was *surprising* or *non-obvious* about it — that is the part worth keeping.',
        ];
    }

    /** @return list<string> */
    private static function howToSave(bool $combined, bool $forExtraction = false): array
    {
        $entrypoint = MemoryStore::ENTRYPOINT_NAME;
        $maxLines = MemoryStore::MAX_ENTRYPOINT_LINES;
        $contextLabel = $forExtraction ? 'system prompt' : 'conversation context';
        $typesList = implode(', ', MemoryStore::TYPES);

        $frontmatter = [
            '```markdown',
            '---',
            'name: {{memory name}}',
            'description: {{one-line description — used to decide relevance in future conversations, so be specific}}',
            "type: {{{$typesList}}}",
            '---',
            '',
            '{{memory content — for feedback/project types, structure as: rule/fact, then **Why:** and **How to apply:** lines}}',
            '```',
        ];

        $step1 = $combined
            ? "**Step 1** — write the memory to its own file in the chosen directory (global or project, per the type's scope guidance, e.g., `user_role.md`, `feedback_testing.md`) using this frontmatter format:"
            : '**Step 1** — write the memory to its own file (e.g., `user_role.md`, `feedback_testing.md`) using this frontmatter format:';

        $step2 = $combined
            ? "**Step 2** — add a pointer to that file in the same directory's `{$entrypoint}`. Each directory (global and project) has its own `{$entrypoint}` index — each entry should be one line, under ~150 characters: `- [Title](file.md) — one-line hook`. They have no frontmatter. Never write memory content directly into a `{$entrypoint}`."
            : "**Step 2** — add a pointer to that file in `{$entrypoint}`. `{$entrypoint}` is an index, not a memory — each entry should be one line, under ~150 characters: `- [Title](file.md) — one-line hook`. It has no frontmatter. Never write memory content directly into `{$entrypoint}`.";

        $indexCap = $combined
            ? "- Both `{$entrypoint}` indexes are loaded into your {$contextLabel} — lines after {$maxLines} will be truncated, so keep them concise"
            : "- `{$entrypoint}` is always loaded into your {$contextLabel} — lines after {$maxLines} will be truncated, so keep the index concise";

        $lines = [
            '## How to save memories',
            '',
            'Saving a memory is a two-step process:',
            '',
            $step1,
            '',
            ...$frontmatter,
            '',
            $step2,
            '',
            $indexCap,
        ];

        if (!$forExtraction) {
            $lines[] = '- Keep the name, description, and type fields in memory files up-to-date with the content';
        }

        $lines[] = '- Organize memory semantically by topic, not chronologically';
        $lines[] = '- Update or remove memories that turn out to be wrong or outdated';
        $lines[] = '- Do not write duplicate memories. First check if there is an existing memory you can update before writing a new one.';

        return $lines;
    }

    /** @return list<string> */
    private static function whenToAccess(bool $combined): array
    {
        $relevant = $combined
            ? '- When memories (global or project) seem relevant, or the user references prior-conversation work.'
            : '- When memories seem relevant, or the user references prior-conversation work.';

        return [
            '## When to access memories',
            $relevant,
            '- You MUST access memory when the user explicitly asks you to check, recall, or remember.',
            '- If the user says to *ignore* or *not use* memory: proceed as if MEMORY.md were empty. Do not apply remembered facts, cite, compare against, or mention memory content.',
            self::MEMORY_DRIFT_CAVEAT,
        ];
    }

    /** @return list<string> */
    private static function trustingRecall(): array
    {
        return [
            '## Before recommending from memory',
            '',
            'A memory that names a specific function, file, or flag is a claim that it existed *when the memory was written*. It may have been renamed, removed, or never merged. Before recommending it:',
            '',
            '- If the memory names a file path: check the file exists.',
            '- If the memory names a function or flag: grep for it.',
            '- If the memory cites mutable external or live state: check the current state with tools before acting on it.',
            '- If the user is about to act on your recommendation (not just asking about history), verify first.',
            '',
            '"The memory says X exists" is not the same as "X exists now."',
            '',
            'A memory that summarizes repo or external state (activity logs, architecture snapshots) is frozen in time. If the user asks about *recent* or *current* state, prefer `git log`, reading the code, or querying current state over recalling the snapshot.',
        ];
    }

    /** @return list<string> */
    private static function persistenceDistinction(): array
    {
        return [
            '## Memory and other forms of persistence',
            'Memory is one of several persistence mechanisms available to you as you assist the user in a given conversation. The distinction is often that memory can be recalled in future conversations and should not be used for persisting information that is only useful within the scope of the current conversation.',
            '- When to use or update a plan instead of memory: If you are about to start a non-trivial implementation task and would like to reach alignment with the user on your approach you should use a Plan rather than saving this information to memory. Similarly, if you already have a plan within the conversation and you have changed your approach persist that change by updating the plan rather than saving a memory.',
            '- When to use or update tasks instead of memory: When you need to break your work in current conversation into discrete steps or keep track of your progress use tasks instead of saving to memory. Tasks are great for persisting information about the work that needs to be done in the current conversation, but memory should be reserved for information that will be useful in future conversations.',
        ];
    }

    /**
     * @param list<string> $tools
     * @return list<string>
     */
    private static function searchingPastContext(
        string $globalDir,
        ?string $projectDir,
        array $tools,
        string $cwd,
        ?string $home,
    ): array {
        $hasGrep = in_array('grep', $tools, true);
        $hasBash = in_array('bash', $tools, true);

        if (!$hasGrep && !$hasBash) {
            return [];
        }

        $transcriptDir = JsonlSessionStore::directory($cwd, $home);
        $memCommands = $hasGrep
            ? array_values(array_filter([
                "grep with pattern=\"<search term>\" path=\"{$globalDir}\" glob=\"*.md\"",
                $projectDir !== null ? "grep with pattern=\"<search term>\" path=\"{$projectDir}\" glob=\"*.md\"" : null,
            ]))
            : array_values(array_filter([
                "grep -rn \"<search term>\" \"{$globalDir}\" --include=\"*.md\"",
                $projectDir !== null ? "grep -rn \"<search term>\" \"{$projectDir}\" --include=\"*.md\"" : null,
            ]));

        $transcriptCommand = $hasGrep
            ? "grep with pattern=\"<search term>\" path=\"{$transcriptDir}/\" glob=\"*.jsonl\""
            : "grep -rn \"<search term>\" \"{$transcriptDir}/\" --include=\"*.jsonl\"";

        $memHeading = $projectDir !== null
            ? '1. Search topic files in your memory directories:'
            : '1. Search topic files in your memory directory:';

        return [
            '## Searching past context',
            '',
            'When looking for past context:',
            $memHeading,
            '```',
            ...$memCommands,
            '```',
            '2. Session transcript logs (last resort — large files, slow):',
            '```',
            $transcriptCommand,
            '```',
            'Use narrow search terms (error messages, file paths, function names) rather than broad keywords.',
            '',
        ];
    }

    /** @return list<string> */
    private static function entrypointSections(string $globalDir, ?string $projectDir): array
    {
        $entrypoint = MemoryStore::ENTRYPOINT_NAME;
        $globalContent = MemoryStore::readEntrypoint($globalDir);

        if ($projectDir === null) {
            return [
                "## {$entrypoint}",
                '',
                $globalContent ?? "Your {$entrypoint} is currently empty. When you save new memories, they will appear here.",
            ];
        }

        $projectContent = MemoryStore::readEntrypoint($projectDir);

        return [
            "## Global {$entrypoint}",
            '',
            $globalContent ?? "Your global {$entrypoint} is currently empty. When you save new global memories, they will appear here.",
            '',
            "## Project {$entrypoint}",
            '',
            $projectContent ?? "Your project {$entrypoint} is currently empty. When you save new project memories, they will appear here.",
        ];
    }
}
