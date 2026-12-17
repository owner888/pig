<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use Pig\Agent\AgentError;
use Pig\CodingAgent\Config;
use Pig\CodingAgent\Prompt\ContextFile;
use Pig\CodingAgent\Prompt\ContextFiles;
use Pig\CodingAgent\Prompt\Skill;
use Pig\CodingAgent\Prompt\SystemPrompt;
use Pig\CodingAgent\Tools\BashTool;
use Pig\CodingAgent\Tools\ReadTool;
use Pig\CodingAgent\Tools\ToolSet;
use Pig\CodingAgent\Web\Schedule\ScheduleTool;
use Pig\Test\AssertsThrows;

final class SystemPromptTest extends ToolTestCase
{
    use AssertsThrows;

    private string $home;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // A real ~/.pig would make these tests depend on whoever is running them.
        $this->home = $this->cwd . '/pig-home';
        mkdir($this->home, 0o755, true);
        putenv('PIG_CODING_AGENT_DIR=' . $this->home);
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv('PIG_CODING_AGENT_DIR');
        parent::tearDown();
    }

    /** @param list<string> $tools */
    private function prompt(array $tools = ToolSet::CODING): string
    {
        return SystemPrompt::build($this->cwd, $tools);
    }

    // ---- the tool set --------------------------------------------------------------

    public function testTheDefaultSetIsEnoughToDoWork(): void
    {
        $tools = ToolSet::create($this->cwd);

        $this->assertCount(4, $tools);
        $this->assertInstanceOf(ReadTool::class, $tools[0]);
        $this->assertInstanceOf(BashTool::class, $tools[1]);
    }

    public function testTheReadOnlySetCannotChangeAnything(): void
    {
        $names = array_map(
            static fn (object $tool): string => $tool->definition()->name,
            ToolSet::create($this->cwd, ToolSet::READ_ONLY),
        );

        $this->assertSame(['read', 'grep', 'find', 'ls'], $names);
        // Stronger than asking the model not to.
        $this->assertNotContains('write', $names);
        $this->assertNotContains('bash', $names);
    }

    public function testEveryNamedToolCanBeBuilt(): void
    {
        foreach (ToolSet::ALL as $name) {
            $this->assertSame($name, ToolSet::one($this->cwd, $name)->definition()->name);
        }
    }

    public function testAnUnknownToolNameSaysWhatIsAvailable(): void
    {
        $error = $this->assertThrows(
            AgentError::class,
            fn () => ToolSet::one($this->cwd, 'telepathy'),
            "Unknown tool 'telepathy'",
        );

        $this->assertStringContainsString('read, bash, powershell, edit, write', $error->getMessage());
    }

    // ---- the prompt ----------------------------------------------------------------

    public function testThePromptListsTheToolsTheRunActuallyHas(): void
    {
        $prompt = $this->prompt(['read', 'ls']);

        $this->assertStringContainsString('- read: ', $prompt);
        $this->assertStringContainsString('- ls: ', $prompt);
        $this->assertStringNotContainsString('- bash: ', $prompt);
    }

    public function testTheListSaysItIsNotEveryToolAsUpstreamsDoes(): void
    {
        // Upstream's `buildSystemPromptSections()`: a tool without a snippet is declared all the
        // same, and one behind `tool_search` or `codemode` is callable, so the list says so.
        $this->assertStringContainsString("<tools>\n- read: Read file contents\n", $this->prompt());
        $this->assertStringContainsString("- write: Create or overwrite files\n", $this->prompt());
        $this->assertStringContainsString("\n\nAdditional tools may be available.\n</tools>", $this->prompt());
        $this->assertStringContainsString("<tools>\n(none)\n\nAdditional tools may be available.\n</tools>", $this->prompt([]));
    }

    public function testGuidelinesFollowFromTheToolsAndNotFromAFixedList(): void
    {
        $full = $this->prompt(ToolSet::CODING);

        $this->assertStringContainsString('Use read to examine files instead of cat or sed.', $full);
        $this->assertStringContainsString('Use write only for new files or complete rewrites.', $full);
        // Upstream's tightened edit guidelines (705d047), for `edits[]`.
        $this->assertStringContainsString(
            "- Use edit for targeted changes. Batch changes to one file in a single call.\n"
                . '- Each edits[].oldText must exactly and uniquely match the original file. Keep matches short '
                . "and non-overlapping; merge nearby changes without including large unchanged regions.\n",
            $full,
        );
        $this->assertStringStartsWith('You are a coding assistant running inside pig, a coding agent harness. Help users inspect files, run commands, and modify code.', $full);

        $readOnly = $this->prompt(ToolSet::READ_ONLY);

        // A model told to read before editing when it cannot edit learns that the
        // instructions here are approximate. The mode is not said: the prompt is upstream's, and
        // the run's refusal to write is `builtin:read-only`'s `tool_call` hook, not a sentence.
        $this->assertStringNotContainsString('before editing', $readOnly);
        $this->assertStringNotContainsString('READ-ONLY', $readOnly);
        $this->assertStringContainsString('Use read to examine files instead of cat or sed.', $readOnly);
        $this->assertStringNotContainsString('Use write only', $readOnly);
    }

    public function testAReadOnlyRunIsGivenUpstreamsRulesAndNothingElse(): void
    {
        // What the hook enforces is not said here: upstream has no read-only rule, and the rules a
        // run with `read` and `bash` gets are the same ones a run with `edit` gets, minus edit's.
        $this->assertSame(
            "<rules>\n"
                . "- Use bash for file operations like ls, rg, find\n"
                . "- Use read to examine files instead of cat or sed.\n"
                . "- You can inspect PIG_* environment variables for current model and session details.\n"
                . "- Be concise in your responses\n"
                . "- Show file paths clearly when working with files\n"
                . '</rules>',
            SystemPrompt::sections($this->cwd, ['read', 'bash'], contextFiles: [])['rules'],
        );
    }

    /**
     * Upstream's `buildRules()` walks the declared tools in their order, each with its own
     * guidelines: an extension's tool stands where the list names it, not after every built-in,
     * and one that replaced a built-in speaks with its own words.
     */
    public function testEachToolsGuidelinesComeWhereTheListNamesIt(): void
    {
        $sections = SystemPrompt::sections(
            $this->cwd,
            ['read', 'codemode', 'write'],
            contextFiles: [],
            toolSnippets: ['codemode' => 'Run PHP that calls other tools'],
            toolGuidelines: ['codemode' => ['Use codemode to batch calls.']],
        );

        $this->assertSame(
            "<tools>\n- read: Read file contents\n- codemode: Run PHP that calls other tools\n- write: Create or overwrite files\n\nAdditional tools may be available.\n</tools>",
            $sections['tools'],
        );
        $this->assertSame(
            "<rules>\n"
                . "- Use read to examine files instead of cat or sed.\n"
                . "- Use codemode to batch calls.\n"
                . "- Use write only for new files or complete rewrites.\n"
                . "- Be concise in your responses\n"
                . "- Show file paths clearly when working with files\n"
                . '</rules>',
            $sections['rules'],
        );

        // A `read` an extension replaced, saying nothing: neither the built-in's line nor its rule.
        $replaced = SystemPrompt::sections($this->cwd, ['read', 'write'], contextFiles: [], toolSnippets: ['read' => ''], toolGuidelines: ['read' => []]);
        $this->assertStringNotContainsString('- read:', $replaced['tools']);
        $this->assertStringNotContainsString('Use read', $replaced['rules']);
    }

    public function testTheRulesAreUpstreamsListForTheDefaultTools(): void
    {
        // Upstream's `buildRules()`, rule for rule and in its order: the shell rule (there is no
        // grep/find/ls here), then each tool's own guidelines in the order the list names them,
        // then the two closing lines. `PIG_*` is where upstream says `PI_*`.
        $this->assertSame(
            "<rules>\n"
                . "- Use bash for file operations like ls, rg, find\n"
                . "- Use read to examine files instead of cat or sed.\n"
                . "- You can inspect PIG_* environment variables for current model and session details.\n"
                . "- Use edit for targeted changes. Batch changes to one file in a single call.\n"
                . '- Each edits[].oldText must exactly and uniquely match the original file. Keep matches short '
                . "and non-overlapping; merge nearby changes without including large unchanged regions.\n"
                . "- Use write only for new files or complete rewrites.\n"
                . "- Be concise in your responses\n"
                . "- Show file paths clearly when working with files\n"
                . '</rules>',
            SystemPrompt::sections($this->cwd, ToolSet::CODING, contextFiles: [])['rules'],
        );
    }

    public function testOnlyTheDefaultWebPromptExplainsHowToDeliverFiles(): void
    {
        $link = '[Download](/absolute/path/to/file)';
        $plain = SystemPrompt::sections($this->cwd, contextFiles: []);
        $this->assertStringNotContainsString($link, $plain['rules']);

        putenv(ScheduleTool::WEB_CONVERSATION . '=1');

        try {
            $web = SystemPrompt::sections($this->cwd, contextFiles: []);
            $this->assertStringContainsString($link, $web['rules']);
            $this->assertSame(['rules' => $web['rules']], SystemPrompt::diffSections($plain, $web));
            $this->assertStringNotContainsString($link, SystemPrompt::build($this->cwd, custom: 'Custom.', contextFiles: []));
        } finally {
            putenv(ScheduleTool::WEB_CONVERSATION);
        }
    }

    public function testWithBashAndNoSearchToolsBashIsWhatToSearchWith(): void
    {
        $this->assertStringContainsString('Use bash for file operations like ls, rg, find', $this->prompt(['read', 'bash', 'edit']));
    }

    public function testWithSearchToolsTheShellIsNotToldToSearchForThem(): void
    {
        // Upstream's `buildRules()` gives that rule only to a run with no search tool of its own.
        $this->assertStringNotContainsString(
            'for file operations',
            $this->prompt(['read', 'bash', 'grep', 'find']),
        );
    }

    /**
     * Upstream's `docs` section, sent only when the documentation it names is on the machine: pig's
     * user documentation is not in the package, and a prompt naming files that are not there sent
     * the model to read them.
     */
    public function testTheDocsSectionIsSentOnlyWhenTheDocumentationIsThere(): void
    {
        $before = getenv('PIG_DOCS_DIR');
        $docs = $this->home . '/docs';
        mkdir($docs, 0o700, true);

        try {
            putenv("PIG_DOCS_DIR={$docs}");
            $this->assertNull(SystemPrompt::docsSection(), 'a directory without the documentation in it');
            $this->assertArrayNotHasKey('docs', SystemPrompt::sections('/work', ['read'], contextFiles: []));

            file_put_contents($docs . '/extensions.md', '# Extensions');
            $sections = SystemPrompt::sections('/work', ['read'], contextFiles: []);

            $this->assertSame(['preamble', 'tools', 'rules', 'docs', 'cwd'], array_keys($sections));
            $this->assertStringStartsWith("<docs>\nPig documentation (read only when the user asks about the harness itself", $sections['docs']);
            $this->assertStringEndsWith("\n</docs>", $sections['docs']);
            $this->assertStringContainsString("- Main documentation: " . Config::readmePath() . "\n- Additional docs: {$docs}\n- Examples: " . Config::examplesPath() . ' (extensions, custom tools, SDK)', $sections['docs']);
            // Upstream's list, page for page — `codemode.md` included, now that the package has it.
            $this->assertStringContainsString('codemode scripts and non-LLM models such as classifiers and image models (docs/codemode.md)', $sections['docs']);
            $this->assertStringNotContainsString('every page is named for what it covers', $sections['docs']);
            // A prompt of the person's own replaces the instructions, this section with them.
            $this->assertArrayNotHasKey('docs', SystemPrompt::sections('/work', ['read'], 'Custom.', contextFiles: []));
        } finally {
            putenv($before === false ? 'PIG_DOCS_DIR' : "PIG_DOCS_DIR={$before}");
        }
    }

    public function testAHandlersSectionsAreTaggedAfterTheRestAndDiffIntoAPatch(): void
    {
        // Upstream's "diffs sections into a patch" with `sections: { plan_mode }`.
        $base = SystemPrompt::sections($this->cwd, ['read'], contextFiles: []);
        $previous = SystemPrompt::withSections($base, ['plan_mode' => 'Plan only.']);
        $current = SystemPrompt::withSections($base, ['plan_mode' => 'Implementation allowed.']);

        $this->assertSame(['preamble', 'tools', 'rules', 'cwd', 'plan_mode'], array_keys($previous));
        $this->assertSame(['plan_mode' => "<plan_mode>\nImplementation allowed.\n</plan_mode>"], SystemPrompt::diffSections($previous, $current));
        $this->assertNull(SystemPrompt::diffSections($previous, $previous));
        $this->assertSame(['plan_mode' => null], SystemPrompt::diffSections($previous, $base));

        // Empty content is left out; a name that is already a section replaces it where it stands.
        $this->assertSame($base, SystemPrompt::withSections($base, ['plan_mode' => '']));
        $this->assertSame(['preamble', 'tools', 'rules', 'cwd'], array_keys(SystemPrompt::withSections($base, ['tools' => 'x'])));
        $this->assertSame("<tools>\nx\n</tools>", SystemPrompt::withSections($base, ['tools' => 'x'])['tools']);
    }

    public function testASectionNameUpstreamRefusesIsRefused(): void
    {
        foreach (['preamble', 'Plan', '1st', 'has space', ''] as $name) {
            $error = $this->assertThrows(AgentError::class, static fn () => SystemPrompt::withSections([], [$name => 'x']));
            $this->assertSame("Invalid system prompt section name: {$name}", $error->getMessage());
        }
    }

    public function testTheWorkingDirectoryComesLastAndNoDateOrTime(): void
    {
        // Upstream's `cwd` section is `cwd.replace(/\\/g, "/")` and nothing else: a clock in the
        // prompt changed the section every time the loadout was rebuilt.
        $prompt = $this->prompt();
        $lines = explode("\n", rtrim($prompt));

        $this->assertSame("</cwd>", $lines[count($lines) - 1]);
        $this->assertStringContainsString("<cwd>\n{$this->cwd}\n</cwd>", $prompt);
        $this->assertStringNotContainsString('Current date', $prompt);
        $this->assertSame("<cwd>\nC:/work/repo\n</cwd>", SystemPrompt::sections('C:\\work\\repo', [], contextFiles: [])['cwd']);
    }

    public function testACustomPromptReplacesTheDefaultButKeepsTheFacts(): void
    {
        $prompt = SystemPrompt::build($this->cwd, ToolSet::CODING, custom: 'Speak only in haiku.');

        $this->assertStringStartsWith('Speak only in haiku.', $prompt);
        $this->assertStringNotContainsString('You are a coding assistant running inside pig', $prompt);
        $this->assertStringContainsString("<cwd>\n{$this->cwd}\n</cwd>", $prompt);
    }

    public function testAppendedTextGoesAfterWhicheverPromptWasUsed(): void
    {
        $prompt = SystemPrompt::build($this->cwd, ToolSet::CODING, append: 'Always use tabs.');

        $this->assertStringContainsString('You are a coding assistant running inside pig', $prompt);
        $this->assertStringContainsString('Always use tabs.', $prompt);
    }

    public function testAPromptGivenAsAPathIsReadFromThatFile(): void
    {
        $path = $this->file('prompt.md', 'From a file.');

        // `--system-prompt ./prompt.md` means the file; a sentence means the sentence.
        $this->assertSame('From a file.', SystemPrompt::resolve($path));
        $this->assertSame('Just a sentence', SystemPrompt::resolve('Just a sentence'));
        $this->assertNull(SystemPrompt::resolve(null));
    }

    // ---- context files -------------------------------------------------------------

    public function testAContextFileIsIncludedWithItsPath(): void
    {
        $this->file('AGENTS.md', 'Run the tests with make check.');

        $prompt = $this->prompt();

        $this->assertStringContainsString('<project_context>', $prompt);
        $this->assertStringContainsString('Project-specific instructions and guidelines:', $prompt);
        $this->assertStringContainsString('Run the tests with make check.', $prompt);
        // The path is given because the model is often asked to update these files.
        $this->assertStringContainsString('<project_instructions path="' . $this->cwd . '/AGENTS.md">', $prompt);
    }

    public function testClaudeMdIsAcceptedUnderTheSameRules(): void
    {
        $this->file('CLAUDE.md', 'From CLAUDE.md.');

        $this->assertStringContainsString('From CLAUDE.md.', $this->prompt());
    }

    public function testADirectoryWithBothGetsOnlyAgentsMd(): void
    {
        $this->file('AGENTS.md', 'preferred');
        $this->file('CLAUDE.md', 'ignored');

        $prompt = $this->prompt();

        $this->assertStringContainsString('preferred', $prompt);
        $this->assertStringNotContainsString('ignored', $prompt);
    }

    public function testFilesUpTheTreeApplyOutermostFirst(): void
    {
        $this->file('AGENTS.md', 'ROOT RULES');
        mkdir($this->cwd . '/packages/thing', 0o755, true);
        file_put_contents($this->cwd . '/packages/thing/AGENTS.md', 'PACKAGE RULES');

        $files = ContextFiles::load($this->cwd . '/packages/thing');
        $contents = array_map(static fn (ContextFile $file): string => $file->content, $files);

        // The general rules, then the ones that narrow them.
        $this->assertSame(['ROOT RULES', 'PACKAGE RULES'], $contents);
    }

    public function testThePersonsOwnFileComesBeforeTheProjects(): void
    {
        file_put_contents($this->home . '/AGENTS.md', 'GLOBAL');
        $this->file('AGENTS.md', 'PROJECT');

        $contents = array_map(
            static fn (ContextFile $file): string => $file->content,
            ContextFiles::load($this->cwd),
        );

        // A project can override what the person set, not the other way round.
        $this->assertSame(['GLOBAL', 'PROJECT'], $contents);
    }

    public function testTheSameFileIsNotIncludedTwice(): void
    {
        // Running inside the config directory itself: the global file and the project
        // file are the same file.
        file_put_contents($this->home . '/AGENTS.md', 'ONCE');

        $this->assertCount(1, ContextFiles::load($this->home));
    }

    public function testNoContextFilesMeansNoSection(): void
    {
        $this->assertStringNotContainsString('<project_context>', $this->prompt());
    }

    // ---- skills ------------------------------------------------------------------------

    public function testSkillsAreListedForTheModelToReachFor(): void
    {
        $prompt = SystemPrompt::build(
            $this->cwd,
            ToolSet::CODING,
            skills: [new Skill('tidy', 'tidy up a file', '/skills/tidy/SKILL.md', '/skills/tidy', (new \Pig\CodingAgent\Packages\PathMetadata('local', 'user', 'top-level', '/skills/tidy'))->sourceInfo('/skills/tidy/SKILL.md'))],
        );

        $this->assertStringContainsString('<available_skills>', $prompt);
        $this->assertStringContainsString('<name>tidy</name>', $prompt);
        $this->assertStringContainsString('/skills/tidy/SKILL.md', $prompt);
    }

    public function testNoSkillsMeansNoSection(): void
    {
        // A hundred skills cost a hundred lines here; none should cost nothing at all.
        $this->assertStringNotContainsString('<available_skills>', $this->prompt());
    }

    public function testTheProjectsOwnInstructionsComeBeforeTheSkills(): void
    {
        $this->file('AGENTS.md', 'Run the tests with make check.');

        $prompt = SystemPrompt::build(
            $this->cwd,
            ToolSet::CODING,
            skills: [new Skill('tidy', 'tidy up a file', '/skills/tidy/SKILL.md', '/skills/tidy', (new \Pig\CodingAgent\Packages\PathMetadata('local', 'user', 'top-level', '/skills/tidy'))->sourceInfo('/skills/tidy/SKILL.md'))],
        );

        // A skill is a thing to reach for; the rules about how to work here apply
        // whichever one is reached for, so they are not read past to get to it.
        $this->assertLessThan(
            strpos($prompt, '<available_skills>'),
            strpos($prompt, '<project_context>'),
        );
    }

    public function testGivenContextFilesAreUsedInsteadOfLookingForThem(): void
    {
        $this->file('AGENTS.md', 'ON DISK');

        $prompt = SystemPrompt::build(
            $this->cwd,
            ToolSet::CODING,
            contextFiles: [new ContextFile('/made/up.md', 'PASSED IN')],
        );

        $this->assertStringContainsString('PASSED IN', $prompt);
        $this->assertStringNotContainsString('ON DISK', $prompt);
    }

    public function testTheConfigDirectoryCanBeMoved(): void
    {
        $this->assertSame($this->home, Config::home());
    }
}
