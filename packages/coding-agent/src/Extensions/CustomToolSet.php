<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Closure;
use Pig\Agent\AgentTool;

/**
 * The custom tools this session has, with the execution context wired once a mode is running.
 * Extensions receive session lifecycle events through ExtensionApi::on(), just as in pi.
 */
final class CustomToolSet
{
    /** @var list<RegisteredTool> */
    private array $tools;

    private ?Closure $context = null;

    /** Told after the set changed — what re-sets the agent's tools. */
    private ?Closure $changed = null;

    /** `--tools` / `--exclude-tools`, applied to what is here now and to whatever arrives later. */
    private ?Closure $keep = null;

    /** @var list<RegisteredTool> everything adopted, before `$keep` — so a filter set later still sees it */
    private array $all;

    /** @param list<RegisteredTool> $tools */
    public function __construct(array $tools = [])
    {
        $this->all = $tools;
        $this->tools = $tools;
    }

    /**
     * Narrow the set to the tools `$which` says yes to, now and after every later change.
     *
     * What `--tools` and `--exclude-tools` reach for. Kept on the set rather than applied once
     * because an MCP server's tools are adopted after startup, and a filter the agent's
     * `onChange()` listener had to remember to apply is one it would forget — the shape this
     * repository calls "wired at one end only".
     *
     * @param Closure(string): bool $which given a tool's name
     */
    /** The filter `keep()` set, for `/reload` to carry over to the set it builds. */
    public function filter(): ?Closure
    {
        return $this->keep;
    }

    public function keep(Closure $which): void
    {
        $this->keep = $which;
        $this->tools = $this->filtered($this->all);
    }

    /**
     * Say how to build the session context a tool's `execute` is given.
     *
     * Separate from the constructor because the tools are loaded before there is a
     * session to describe — and a closure rather than a value, so a tool that asks which
     * model is answering is told the current one rather than the one at startup.
     *
     * @param Closure(string, ?\Pig\Async\AbortSignal): ExtensionContext $context
     */
    public function withContext(Closure $context): void
    {
        $this->context = $context;
    }

    /**
     * Follow an extension's tools as they change after load.
     *
     * The loader copied `$api->tools()` into this set once, at startup. An MCP server's tools
     * only exist once it has connected, which is later and in a fiber, so the extension's API is
     * told to call back here, and this set replaces whatever that extension had contributed with
     * what it offers now — then tells whoever wired `onChange()`, which is the agent.
     */
    public function adopt(\Pig\CodingAgent\Extensions\LoadedExtension $extension): void
    {
        $extension->api->onToolsChanged(function (\Pig\CodingAgent\Extensions\ExtensionApi $api) use ($extension): void {
            $this->all = array_values(array_filter(
                $this->all,
                static fn (RegisteredTool $one): bool => $one->resolvedPath !== $extension->resolved,
            ));

            foreach ($api->tools() as $tool) {
                $this->all[] = new RegisteredTool($extension->path, $extension->resolved, $tool, $extension->sourceInfo);
            }

            $this->tools = $this->filtered($this->all);

            if ($this->changed !== null) {
                ($this->changed)($this);
            }
        });
    }

    /**
     * @param list<RegisteredTool> $tools
     * @return list<RegisteredTool>
     */
    private function filtered(array $tools): array
    {
        $keep = $this->keep;

        if ($keep === null) {
            return $tools;
        }

        return array_values(array_filter($tools, static fn (RegisteredTool $one): bool => $keep($one->tool->name)));
    }

    /** @param Closure(self): void $listener */
    public function onChange(Closure $listener): void
    {
        $this->changed = $listener;
    }

    /**
     * What the tools in the set want the system prompt to say — upstream's `toolSnippets` and
     * `toolGuidelines`: `ToolDefinition::$promptSnippet` and `$promptGuidelines` by tool name, `''`
     * and `[]` for a tool that says nothing.
     *
     * @param list<string>|null $names only these tools — what `ToolLoadout` has active — or all
     * @return array{0: array<string, string>, 1: array<string, list<string>>}
     */
    public function promptContributions(?array $names = null): array
    {
        $snippets = [];
        $guidelines = [];
        $seen = [];

        foreach ($this->tools as $one) {
            if (isset($seen[$one->tool->name]) || ($names !== null && !in_array($one->tool->name, $names, true))) {
                continue;
            }

            $seen[$one->tool->name] = true;
            // Every tool here gets an entry, empty when it says nothing: a tool that replaced a
            // built-in of its name speaks for itself, and the built-in's line is not borrowed.
            $snippets[$one->tool->name] = $one->tool->promptSnippet ?? '';
            $guidelines[$one->tool->name] = array_values($one->tool->promptGuidelines);
        }

        return [$snippets, $guidelines];
    }

    /** What each tool is called, in load order. @return list<string> */
    public function names(): array
    {
        return array_map(static fn (RegisteredTool $one): string => $one->tool->name, $this->tools);
    }

    /**
     * The declaration behind a tool name, or null when it is a built-in.
     *
     * For the transcript: it is the declaration that carries `renderCall` and
     * `renderResult`, and the component drawing a call only knows the name.
     */
    public function find(string $name): ?ToolDefinition
    {
        foreach ($this->tools as $one) {
            if ($one->tool->name === $name) {
                return $one->tool;
            }
        }

        return null;
    }

    /** @return list<RegisteredTool> */
    public function loaded(): array
    {
        return $this->tools;
    }

    /** These tools as the agent takes them. @return list<AgentTool> */
    public function agentTools(): array
    {
        return WrappedCustomTool::wrap($this->tools, $this->contextFn());
    }

    /** @return Closure(string, ?\Pig\Async\AbortSignal): ExtensionContext */
    private function contextFn(): Closure
    {
        // A context with nothing wired up rather than null: a tool reading
        // `$ctx->isIdle()` outside a session should get an answer, not a TypeError.
        //
        // **A mode that reaches this has forgotten to call `withContext()`**, which is what
        // `PrintMode` had done: the stub answers every question without a session behind it,
        // so a tool got no model, no conversation, an `abort()` that does nothing and a
        // working directory of `.`. Nothing distinguishes that from a tool being asked
        // something legitimately early, which is why it went unnoticed — the three modes all
        // wire it now, and `PrintModeTest::testACustomToolGetsTheRealSessionHereToo` is what
        // keeps the third one honest.
        return fn (string $id, ?\Pig\Async\AbortSignal $signal): ExtensionContext => $this->context === null
            ? new ExtensionToolContext($id, $signal, ['cwd' => '.'])
            : ($this->context)($id, $signal);
    }
}
