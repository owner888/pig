<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Packages;

/**
 * Where a resolved resource came from — upstream's `PathMetadata`.
 *
 * `source` is the package's source string for a package resource, or `local` / `auto` / `builtin`
 * for a top-level one; `scope` is whose settings named it; `origin` says which of the two it is.
 * The ranks in `ResolvedPaths::rank()` read these three to decide who wins a name collision.
 * `changelogPath` is the package's changelog, inside its root, when it has one.
 */
final readonly class PathMetadata
{
    /**
     * @param 'user'|'project'|'temporary' $scope
     * @param 'package'|'top-level'        $origin
     */
    public function __construct(
        public string $source,
        public string $scope,
        public string $origin,
        public ?string $baseDir = null,
        public ?string $packageRoot = null,
        public ?string $changelogPath = null,
    ) {
    }

    public function with(?string $baseDir = null, ?string $packageRoot = null): self
    {
        return new self($this->source, $this->scope, $this->origin, $baseDir ?? $this->baseDir, $packageRoot ?? $this->packageRoot, $this->changelogPath);
    }

    public function withChangelogPath(?string $changelogPath): self
    {
        return new self($this->source, $this->scope, $this->origin, $this->baseDir, $this->packageRoot, $changelogPath);
    }

    /** @return array{path:string,source:string,scope:string,origin:string,baseDir?:string,changelogPath?:string} Upstream's SourceInfo */
    public function sourceInfo(string $path): array
    {
        return [
            'path' => $path,
            'source' => $this->source,
            'scope' => $this->scope,
            'origin' => $this->origin,
            ...($this->baseDir === null ? [] : ['baseDir' => $this->baseDir]),
            ...($this->changelogPath === null ? [] : ['changelogPath' => $this->changelogPath]),
        ];
    }

    /** pig's short resource label for command completion and the resource list. */
    public static function displayLabel(array $sourceInfo): string
    {
        if (str_starts_with($sourceInfo['source'], 'extension:')) {
            return 'extension';
        }
        if ($sourceInfo['origin'] === 'package') {
            return 'package';
        }
        return match ($sourceInfo['scope']) {
            'project' => 'project',
            'user' => 'user',
            default => in_array($sourceInfo['source'], ['local', 'cli'], true) ? 'path' : $sourceInfo['source'],
        };
    }

    /**
     * Upstream's `getSourcePackageKey()`: one package in one scope, as the key its last-seen
     * changelog version is kept under in the settings.
     */
    public function packageKey(): string
    {
        return json_encode(['source' => $this->source, 'scope' => $this->scope], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
