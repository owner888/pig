<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Pig\Ai\Extension\ProviderRegistry;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\CodingAgent;
use Pig\CodingAgent\Extensions\Events\SessionShutdownEvent;
use Pig\CodingAgent\McpServerRegistry;
use Pig\CodingAgent\Packages\PackageError;
use Pig\CodingAgent\Packages\PackageManager;
use Pig\CodingAgent\Packages\ResolvedPaths;
use Pig\CodingAgent\Packages\ResolvedResource;
use Pig\CodingAgent\Prompt\ContextFiles;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Settings;
use Pig\CodingAgent\Tools\ToolLoadout;
use Pig\CodingAgent\VirtualModelRegistry;

/** @internal The resource scope the session started with; both interactive modes reload within it. */
final readonly class ReloadPlan
{
    public function __construct(
        private string $cwd,
        private Settings $settings,
        private ?Auth $auth,
        private bool $projectTrusted,
        private bool $discoverExtensions = true,
        private array $cliPaths = [],
        private array $disabled = [],
        private array $builtins = [],
        private ?array $only = null,
        private bool $withContextFiles = true,
        private bool $withSkills = true,
        private bool $withPromptTemplates = true,
        private array $skillPaths = [],
        private array $promptPaths = [],
        private ?ResolvedPaths $initialPackages = null,
        private bool $resolvePackages = true,
        private array $excludedPackages = [],
        private array $flags = [],
    ) {
    }

    /** @return array<string, mixed> fresh resources and runner, before binding the mode's UI */
    public function prepare(AgentSession $session, ?CustomToolSet $previousTools): array
    {
        $packages = $this->resolvePackages ? null : $this->initialPackages;
        $packageWarning = null;
        if ($this->resolvePackages) {
            // The Web package panel and `pig install` write settings in another process.
            $this->settings->reload();
            try {
                $packages = (new PackageManager($this->cwd, $this->settings))->resolve(static fn (): string => 'skip');
            } catch (PackageError $error) {
                $packageWarning = "packages: {$error->getMessage()}";
            }
        }
        if ($this->resolvePackages && $this->initialPackages !== null) {
            // Temporary CLI resources are not in the configured package list. Keep only those
            // already present at startup, beside the freshly resolved configured packages.
            $of = fn (string $type): array => [
                ...($packages?->of($type) ?? []),
                ...array_values(array_filter($this->initialPackages->of($type), static fn (ResolvedResource $resource): bool => $resource->metadata->scope === 'temporary')),
            ];
            $packages = new ResolvedPaths($of('extensions'), $of('skills'), $of('prompts'), $of('themes'));
        }
        // Startup exclusions are a ceiling, even when settings changed during the session.
        $disabled = array_values(array_unique([...$this->disabled, ...$this->settings->disabledExtensions()]));
        $packages = $packages?->withoutPackagesOf($this->excludedPackages);
        [$contextFiles, $contextWarnings] = $this->withContextFiles ? ContextFiles::loadWithWarnings($this->cwd) : [[], []];
        $resources = CodingAgent::resources($this->cwd, $this->settings, $this->projectTrusted, $packages, $this->withSkills, $this->withPromptTemplates, $this->skillPaths, $this->promptPaths);

        $session->extensionRunner()?->emit(new SessionShutdownEvent('reload'));
        ProviderRegistry::forget();
        ExtensionApi::forgetRegistrations();
        McpServerRegistry::reset();
        VirtualModelRegistry::reset();
        ExtensionApi::useSettings($this->settings);
        [$extensions, $extensionProblems] = ExtensionLoader::load(
            $this->cwd,
            $this->settings->extensionResources($this->cwd),
            $this->cliPaths,
            auth: $this->auth,
            projectTrusted: $this->projectTrusted,
            disabled: $disabled,
            packageExtensions: static fn (): array => $packages?->enabledResources('extensions') ?? [],
            discover: $this->discoverExtensions,
            builtins: array_values(array_intersect($this->builtins, $this->settings->builtinExtensions())),
            only: $this->only,
        );
        ExtensionApi::applyFlags($this->flags);

        $loadedTools = [];
        foreach ($extensions as $extension) {
            foreach ($extension->api->tools() as $tool) {
                $loadedTools[] = new RegisteredTool($extension->path, $extension->resolved, $tool, $extension->sourceInfo);
            }
        }
        $tools = new CustomToolSet($loadedTools);
        foreach ($extensions as $extension) {
            $tools->adopt($extension);
        }
        $filter = $previousTools?->filter();
        if ($filter !== null) {
            $tools->keep($filter);
        }
        $runner = new ExtensionRunner($extensions, $this->cwd, $session->store());
        $session->setExtensionRunner($runner);
        $session->setFileCommands($resources['fileCommands']);

        return [...$resources, 'contextFiles' => $contextFiles, 'contextWarnings' => $contextWarnings, 'packageWarning' => $packageWarning,
            'extensions' => $extensions, 'extensionProblems' => $extensionProblems, 'runner' => $runner, 'tools' => $tools];
    }

    /** @internal Install the reloaded set, after the mode has wired the new runner. */
    public static function applyTools(AgentSession $session, array $reloaded, array $builtIn = []): void
    {
        $tools = $reloaded['tools'];
        $runner = $reloaded['runner'];
        $tools->withContext($runner->toolContext(...));
        $loadout = $session->loadout();
        if ($loadout === null) {
            $loadout = new ToolLoadout($session->agent, $session->cwd(), $builtIn, $tools, $runner, $reloaded['contextFiles'], $reloaded['skills']);
            $session->useLoadout($loadout);
            $loadout->apply();
        } else {
            $loadout->reloaded($tools, $reloaded['contextFiles'], $reloaded['skills'], $runner);
        }
        $tools->onChange(static fn () => $loadout->refresh());
    }
}
