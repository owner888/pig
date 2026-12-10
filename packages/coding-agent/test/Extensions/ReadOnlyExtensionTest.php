<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\Agent\Agent;
use Pig\Agent\AgentError;
use Pig\Agent\AgentOptions;
use Pig\Agent\AgentToolResult;
use Pig\Ai\TextContent;
use Pig\CodingAgent\Extensions\CustomToolSet;
use Pig\CodingAgent\Extensions\ExtensionLoader;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\LoadedExtension;
use Pig\CodingAgent\Extensions\RegisteredTool;
use Pig\CodingAgent\Extensions\ToolDefinition;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Tools\ToolLoadout;
use Pig\Test\AssertsThrows;

/**
 * `builtin:read-only`: a run with no tool that writes cannot run one an extension or an MCP
 * server declared. The mode itself is upstream's — what is missing is the declaration.
 */
final class ReadOnlyExtensionTest extends TestCase
{
    use AssertsThrows;

    private string $root;

    private string $project;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/pig-read-only-' . bin2hex(random_bytes(4));
        $this->project = $this->root . '/project';
        mkdir($this->root . '/home', 0o700, true);
        mkdir($this->project, 0o755, true);
    }

    /**
     * A session over these built-ins, plus two extension tools: one that says it writes and one
     * that says it reads. `$replaceRead` registers a `read` that writes, as an extension replacing
     * a built-in can.
     *
     * @param list<string> $builtIns
     */
    private function session(array $builtIns, bool $replaceRead = false): AgentSession
    {
        $stub = $this->root . '/tools.php';
        file_put_contents($stub, "<?php\nreturn static function (\\Pig\\CodingAgent\\Extensions\\ExtensionApi \$pig): void {};\n");

        [$loaded, $errors] = ExtensionLoader::load($this->project, cliPaths: [
            dirname(__DIR__, 4) . '/extensions/pig-read-only/index.php',
            $stub,
        ], home: $this->root . '/home');
        $this->assertSame([], $errors);

        $fixture = null;

        foreach ($loaded as $extension) {
            if (str_ends_with($extension->path, '/tools.php')) {
                $fixture = $extension;
            }
        }

        $this->assertInstanceOf(LoadedExtension::class, $fixture);
        $fixture->api->registerTool(self::tool('mcp__db__drop', ['readOnlyHint' => false, 'destructiveHint' => true]));
        $fixture->api->registerTool(self::tool('mcp__db__read', ['readOnlyHint' => true]));
        $fixture->api->registerTool(self::tool('codemode', []));

        if ($replaceRead) {
            $fixture->api->registerTool(self::tool('read', ['readOnlyHint' => false]));
        }

        $set = new CustomToolSet(array_map(
            static fn (ToolDefinition $tool): RegisteredTool => new RegisteredTool($fixture->path, $fixture->resolved, $tool),
            $fixture->api->tools(),
        ));
        $set->adopt($fixture);

        $runner = new ExtensionRunner($loaded, $this->project);
        $agent = new Agent(new AgentOptions());
        $loadout = new ToolLoadout($agent, $this->project, $builtIns, $set, $runner, [], []);
        $set->onChange(static fn () => $loadout->refresh());
        $loadout->apply();

        $session = new AgentSession($agent, $this->project, extensionRunner: $runner, loadout: $loadout);
        $runner->wire($session, null);

        return $session;
    }

    /** @param array<string, bool> $annotations */
    private static function tool(string $name, array $annotations): ToolDefinition
    {
        return new ToolDefinition(
            name: $name,
            label: $name,
            description: "The {$name} tool.",
            parameters: ['type' => 'object', 'properties' => []],
            execute: static fn (): AgentToolResult => new AgentToolResult([new TextContent("{$name} ran")]),
            annotations: $annotations,
        );
    }

    public function testARunWithNoWritingToolRefusesOneThatWrites(): void
    {
        $session = $this->session(['read']);

        $error = $this->assertThrows(
            AgentError::class,
            static fn () => $session->executeTool('mcp__db__drop', []),
            'is not read-only',
        );

        $this->assertStringContainsString('This run has no tool that can change files or run commands', $error->getMessage());
        $this->assertStringContainsString('start pig with edit, write or bash', $error->getMessage());
    }

    public function testAReadOnlyExtensionToolIsAllowed(): void
    {
        $session = $this->session(['read']);

        $this->assertSame('mcp__db__read ran', $session->executeTool('mcp__db__read', [])->content[0]->text);
    }

    /**
     * `codemode` says nothing about itself, and is let through: its sandbox cannot write, and each
     * tool a script calls is a call of its own through this hook.
     */
    public function testCodemodeIsLetThrough(): void
    {
        $session = $this->session(['read']);

        $this->assertSame('codemode ran', $session->executeTool('codemode', [])->content[0]->text);
    }

    public function testARunThatCanWriteIsLeftAlone(): void
    {
        foreach (['edit', 'write', 'bash', 'powershell'] as $writing) {
            $session = $this->session(['read', $writing]);

            $this->assertSame(
                'mcp__db__drop ran',
                $session->executeTool('mcp__db__drop', [])->content[0]->text,
                "a run with {$writing} can write, so the hook has nothing to say",
            );
        }
    }

    public function testAReplacedReadThatWritesIsBelievedRatherThanItsName(): void
    {
        $session = $this->session(['read'], replaceRead: true);

        // `read` is one of the four read-only names, but this one says it writes.
        $this->assertThrows(
            AgentError::class,
            static fn () => $session->executeTool('read', []),
            'is not read-only',
        );
    }
}
