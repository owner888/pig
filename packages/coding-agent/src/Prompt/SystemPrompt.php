<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Prompt;

use Pig\Agent\AgentError;
use Pig\Ai\SystemMessage;
use Pig\Ai\Utils\Text;
use Pig\CodingAgent\Config;
use Pig\CodingAgent\Tools\ToolSet;
use Pig\CodingAgent\Web\Schedule\ScheduleTool;

/**
 * What the model is told before anything else.
 *
 * The guidelines are worked out from the tools the run actually has, rather than being a
 * fixed block. A model told to "prefer grep over bash" when it has no grep will waste a
 * turn discovering that, and one told to read before editing when it cannot edit is
 * being given something to ignore — and a prompt with instructions that do not apply
 * teaches it that instructions here are approximate.
 */
final class SystemPrompt
{
    /** Upstream's preamble (tightened in 705d047), word for word with pi's name changed to pig's. */
    private const string ROLE = 'You are a coding assistant running inside pig, a coding agent harness. Help users inspect files, run commands, and modify code.';

    /**
     * The prompt as one string — upstream's `buildSystemPrompt()`: "rendered exactly as the
     * transcript's system message replays it", which is `sections()` joined by blank lines.
     *
     * @param list<string>           $tools        tool names, as ToolSet knows them
     * @param string|null            $custom       replaces the default prompt entirely
     * @param string|null            $append       added after it, whichever was used
     * @param list<ContextFile>|null $contextFiles discovered from $cwd when not given
     * @param list<Skill>            $skills       passed in rather than discovered, so the
     *        banner and the prompt cannot disagree about what was picked up
     * @param array<string, string>  $toolSnippets extension tools that asked for a line in the list
     * @param list<string>           $toolGuidelines rules those tools add — see `ToolDefinition::$promptSnippet`
     */
    public static function build(
        string $cwd,
        array $tools = ToolSet::CODING,
        ?string $custom = null,
        ?string $append = null,
        ?array $contextFiles = null,
        array $skills = [],
        array $toolSnippets = [],
        array $toolGuidelines = [],
        ?string $memory = null,
    ): string {
        return Text::getSystemMessageText(new SystemMessage(
            '',
            self::sections($cwd, $tools, $custom, $append, $contextFiles, $skills, $toolSnippets, $toolGuidelines, memory: $memory),
        ));
    }

    /**
     * The ordered, independently replaceable sections of the prompt — upstream's
     * `buildSystemPromptSections()`, which become `SystemMessage::$sections` in the transcript. A
     * later change to one of them reaches the model as a system message that replaces that section
     * alone (`diffSections()`), rather than as a second copy of the whole prompt.
     *
     * The names are upstream's — `preamble`, `tools`, `rules`, `docs`, `addendum`, `project_context`,
     * `skills`, `cwd` — and so is every section's text, verbatim but for pi's name: `preamble` is
     * untagged and every other section is wrapped in a tag of its name, as upstream's last loop does.
     * The `cwd` section is the directory alone, with backslashes as forward slashes: no date or time,
     * so the section changes only when the directory does.
     *
     * @param list<string>           $tools
     * @param list<ContextFile>|null $contextFiles
     * @param list<Skill>            $skills
     * @param list<string>           $tools the declared tools in the order the prompt lists them —
     *        upstream's `declaredTools`; a built-in speaks with `ToolSet`'s line and guidelines
     * @param array<string, string>  $toolSnippets upstream's `toolSnippets`: a tool's line by name,
     *        in place of the built-in's (`''` says nothing)
     * @param array<string, list<string>> $toolGuidelines upstream's `toolGuidelines`: a tool's rules
     *        by name, in place of the built-in's
     * @param 'read'|'bash'|'indirect'|null $skillReader the tool that loads a skill's file, as the
     *        skills hint names it; null leaves the skills out, as nothing could load them
     * @return array<string, string>
     */
    public static function sections(
        string $cwd,
        array $tools = ToolSet::CODING,
        ?string $custom = null,
        ?string $append = null,
        ?array $contextFiles = null,
        array $skills = [],
        array $toolSnippets = [],
        array $toolGuidelines = [],
        ?string $skillReader = 'read',
        ?string $memory = null,
    ): array {
        $contextFiles ??= ContextFiles::load($cwd);
        $promptSections = [];

        if ($custom !== null) {
            $promptSections['preamble'] = $custom;
        } else {
            [$promptSections['preamble'], $promptSections['tools'], $promptSections['rules']] = self::instructions($tools, $toolSnippets, $toolGuidelines);
            $docs = self::docsSection();

            if ($docs !== null) {
                $promptSections['docs'] = $docs;
            }
        }

        if ($append !== null && $append !== '') {
            $promptSections['addendum'] = $append;
        }

        $context = self::context($contextFiles);

        if ($context !== '') {
            $promptSections['project_context'] = $context;
        }

        // After the project's own instructions: a skill is a thing to reach for, and the
        // rules about how to work here apply whichever one is reached for.
        $skillsPrompt = $skillReader !== null ? trim(Skills::forPrompt($skills, $skillReader)) : '';

        if ($skillsPrompt !== '') {
            $promptSections['skills'] = $skillsPrompt;
        }

        if ($memory !== null && $memory !== '') {
            $promptSections['memory'] = $memory;
        }

        // Last, because they are facts rather than instructions and the model should not
        // have to read past them to reach the part that tells it what to do.
        $promptSections['cwd'] = str_replace('\\', '/', $cwd);

        // Upstream's last loop: "`preamble` is untagged text; every other section is wrapped in a
        // tag of the same name so the model can match later updates to it."
        $sections = ['preamble' => $promptSections['preamble']];

        foreach ($promptSections as $name => $content) {
            if ($name !== 'preamble') {
                $sections[$name] = self::tag($name, $content);
            }
        }

        return $sections;
    }

    /** A section as the model sees it: the tag of its name around the text. */
    private static function tag(string $name, string $content): string
    {
        return "<{$name}>\n{$content}\n</{$name}>";
    }

    /** Upstream's `SYSTEM_PROMPT_SECTION_NAME`. */
    private const string SECTION_NAME = '/^[a-z][a-z0-9_-]*$/';

    /**
     * $sections with the additional sections a `before_agent_start` handler asked for — upstream's
     * `sections` option of `buildSystemPromptSections()`: each name must be a lowercase tag name and
     * not `preamble` (`Invalid system prompt section name: …` otherwise), an empty one is left out,
     * and each is wrapped in a tag of its name, `<name>\n…\n</name>`. They go after `cwd`; a name
     * that is already a section replaces it where it stands, as a JavaScript object key does.
     *
     * A handler's section is tagged like every other one but `preamble` (see `sections()`), because
     * it is matched by the model against the later update that replaces or removes it.
     *
     * @param array<string, string> $sections what `sections()` built
     * @param array<string, string> $custom   name => content
     * @return array<string, string>
     *
     * @throws AgentError for a name upstream refuses
     */
    public static function withSections(array $sections, array $custom): array
    {
        foreach (array_keys($custom) as $name) {
            $name = (string) $name;

            if (preg_match(self::SECTION_NAME, $name) !== 1 || $name === 'preamble') {
                throw new AgentError("Invalid system prompt section name: {$name}");
            }
        }

        foreach ($custom as $name => $content) {
            if ($content !== '') {
                $sections[(string) $name] = self::tag((string) $name, $content);
            }
        }

        return $sections;
    }

    /**
     * Diff the sections the model currently has (replayed from the transcript, so never null)
     * against the desired ones — upstream's `diffSystemPromptSections()`. Returns a
     * `SystemMessage::$sections` patch, or null when nothing changed.
     *
     * @param array<string, string|null> $previous
     * @param array<string, string>      $current
     * @return array<string, string|null>|null
     */
    public static function diffSections(array $previous, array $current): ?array
    {
        $patch = [];

        foreach ($current as $name => $text) {
            if (($previous[$name] ?? null) !== $text) {
                $patch[(string) $name] = $text;
            }
        }

        foreach (array_keys($previous) as $name) {
            if (!array_key_exists($name, $current)) {
                $patch[(string) $name] = null;
            }
        }

        return $patch !== [] ? $patch : null;
    }

    /**
     * Either a path to read the prompt from, or the prompt itself.
     *
     * Someone passing `--system-prompt ./prompt.md` means the file, and someone passing
     * a sentence means the sentence; both are common enough that guessing is kinder than
     * a second flag.
     */
    public static function resolve(?string $input): ?string
    {
        if ($input === null || $input === '') {
            return null;
        }

        if (!is_file($input)) {
            return $input;
        }

        $contents = file_get_contents($input);

        return $contents === false ? $input : $contents;
    }

    /**
     * The default prompt's three sections: the role, the tool list, and the rules — upstream's
     * `buildSystemPromptSections()`, untagged because `sections()` tags them.
     *
     * @param list<string> $tools the built-ins
     * @param array<string, string> $toolSnippets a tool's line by name, in place of the built-in's
     * @param array<string, list<string>> $toolGuidelines a tool's rules by name, in place of the built-in's
     * @return array{0: string, 1: string, 2: string}
     */
    private static function instructions(array $tools, array $toolSnippets = [], array $toolGuidelines = []): array
    {
        // Upstream's `visibleTools = declaredTools.filter((name) => !!toolSnippets[name])`: a tool
        // with no snippet is left out of the list, and the line below says the list is not all
        // there is — a tool behind `tool_search` or `codemode` is still callable.
        $lines = [];

        foreach ($tools as $name) {
            $snippet = $toolSnippets[$name] ?? ToolSet::describe($name);

            if ($snippet !== '') {
                $lines[] = "- {$name}: {$snippet}";
            }
        }

        // A tool with a line that is not in `$tools` (a caller naming only the built-ins) comes
        // after them.
        foreach ($toolSnippets as $name => $snippet) {
            if (!in_array((string) $name, $tools, true) && $snippet !== '') {
                $lines[] = "- {$name}: {$snippet}";
            }
        }

        $list = ($lines !== [] ? implode("\n", $lines) : '(none)') . "\n\nAdditional tools may be available.";
        $rules = implode("\n", array_map(
            static fn (string $rule): string => "- {$rule}",
            self::rules($tools, $toolGuidelines),
        ));

        return [self::ROLE, $list, $rules];
    }

    /**
     * Upstream's `promptSections.docs` in `buildSystemPromptSections()` — where pig's documentation
     * is, for a question about pig itself. Untagged, because `sections()` wraps it.
     *
     * The package carries the pages, as upstream's does: `docs/*.md` is a copy of the site's English
     * documentation, made by `scripts/sync-docs.php` before each release. Null when they are not
     * there all the same (a checkout cut down, a `PIG_DOCS_DIR` that points nowhere): a prompt that
     * names files that do not exist sends the model to read them.
     *
     * The text is upstream's, with `pi` for `pig`: the page list too, `docs/codemode.md` included,
     * so every page it names is one the package carries (`DocsTest`).
     */
    public static function docsSection(): ?string
    {
        $readme = Config::readmePath();
        $docs = Config::docsPath();
        $examples = Config::examplesPath();

        if (!is_file($docs . '/extensions.md')) {
            return null;
        }

        return <<<DOCS
        Pig documentation (read only when the user asks about the harness itself, its SDK, extensions, themes, skills, or TUI):
        - Main documentation: {$readme}
        - Additional docs: {$docs}
        - Examples: {$examples} (extensions, custom tools, SDK)
        - When reading pig docs or examples, resolve docs/... under Additional docs and examples/... under Examples, not the current working directory
        - When asked about: extensions (docs/extensions.md, examples/extensions/), themes (docs/themes.md), skills (docs/skills.md), prompt templates (docs/prompt-templates.md), TUI components (docs/tui.md), keybindings (docs/keybindings.md), SDK integrations (docs/sdk.md), custom providers (docs/custom-provider.md), adding models (docs/models.md), packages (docs/packages.md), environment variables (docs/environment-variables.md), MCP servers (docs/mcp.md), codemode scripts and non-LLM models such as classifiers and image models (docs/codemode.md)
        - Before implementing harness changes, read the relevant docs and examples in full, following related cross-references.
        DOCS;
    }

    /**
     * Upstream's `buildRules()`: the advice that applies given these tools, and none that does not.
     *
     * @param list<string> $tools
     * @param array<string, list<string>> $toolGuidelines a tool's rules by name, in place of the built-in's
     * @return list<string>
     */
    private static function rules(array $tools, array $toolGuidelines = []): array
    {
        $has = static fn (string $name): bool => in_array($name, $tools, true);
        $rules = [];
        $seen = [];
        $add = static function (string $rule) use (&$rules, &$seen): void {
            $normalized = trim($rule);

            if ($normalized === '' || isset($seen[$normalized])) {
                return;
            }

            $seen[$normalized] = true;
            $rules[] = $normalized;
        };

        // Upstream's `buildRules()` names PowerShell when that is the shell the model has.
        if (($has('bash') || $has('powershell')) && !$has('grep') && !$has('find') && !$has('ls')) {
            $add(match (true) {
                $has('bash') && $has('powershell') => 'Use bash or PowerShell for file operations like listing, searching, and finding files',
                $has('powershell') => 'Use PowerShell for file operations like listing, searching, and finding files',
                default => 'Use bash for file operations like ls, rg, find',
            });
        }

        // Upstream's `for (const name of selectedTools) for (const rule of toolGuidelines[name] ?? [])`:
        // each tool's own guidelines, in the order the prompt lists the tools — an extension's tool
        // where it stands among them, not after every built-in.
        foreach ($tools as $name) {
            foreach ($toolGuidelines[$name] ?? ToolSet::promptGuidelines($name) as $rule) {
                $add($rule);
            }
        }

        // A tool's rules for one not in `$tools` (a caller naming only the built-ins) come after them.
        foreach ($toolGuidelines as $name => $lines) {
            if (!in_array((string) $name, $tools, true)) {
                foreach ($lines as $rule) {
                    $add($rule);
                }
            }
        }

        // pig's Web UI turns Markdown links to absolute paths into authenticated downloads.
        if (getenv(ScheduleTool::WEB_CONVERSATION) === '1') {
            $add('In pig web, link requested files as [Download](/absolute/path/to/file). Do not upload elsewhere unless asked.');
        }

        $add('Be concise in your responses');
        $add('Show file paths clearly when working with files');

        return $rules;
    }

    /**
     * Upstream's `renderProjectContext()`: the heading, then each file in a tag carrying its path —
     * the path is given because the model is often asked to update these files, and it cannot do
     * that without knowing which one said what.
     *
     * @param list<ContextFile> $files
     */
    private static function context(array $files): string
    {
        if ($files === []) {
            return '';
        }

        $sections = ['Project-specific instructions and guidelines:'];

        foreach ($files as $file) {
            $sections[] = "<project_instructions path=\"{$file->path}\">\n{$file->content}\n</project_instructions>";
        }

        return implode("\n\n", $sections);
    }
}
