<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Session;

/**
 * Upstream's ReadonlySessionManager: the read side of a session, without methods that change it.
 * PHP cannot narrow an object's runtime surface with Pick<>; this facade does not expose the
 * underlying writer. Entries keep pig's SessionEntry representation.
 */
final readonly class ReadonlySessionManager
{
    public function __construct(private SessionManager $manager)
    {
    }

    public function getCwd(): string
    {
        return $this->manager->cwd;
    }

    public function getSessionDir(): string
    {
        return dirname($this->manager->path);
    }

    public function getSessionId(): string
    {
        return $this->manager->id;
    }

    public function getSessionFile(): string
    {
        return $this->manager->path;
    }

    public function getLeafId(): ?string
    {
        return $this->manager->leaf();
    }

    public function getLeafEntry(): ?SessionEntry
    {
        $id = $this->getLeafId();

        return $id === null ? null : $this->getEntry($id);
    }

    public function getEntry(string $id): ?SessionEntry
    {
        $entry = $this->manager->entry($id);

        return $entry === null ? null : new SessionEntry($id, $entry['parent'], $entry['message'], $entry['timestamp']);
    }

    public function getLabel(string $id): ?string
    {
        return $this->manager->labelOf($id);
    }

    /** @return list<SessionEntry> */
    public function getBranch(?string $fromId = null): array
    {
        return $this->manager->pathEntries($fromId ?? $this->manager->leaf());
    }

    /** @return list<SessionEntry> */
    public function buildContextEntries(): array
    {
        return array_map(static fn (ProjectedSessionEntry $entry): SessionEntry => $entry->sourceEntry, $this->buildSessionProjection());
    }

    /** @return list<ProjectedSessionEntry> */
    public function buildSessionProjection(): array
    {
        return SessionManager::buildSessionProjection($this->getBranch());
    }

    /** @return array<string, mixed> */
    public function getHeader(): array
    {
        return $this->manager->header();
    }

    /** @return list<SessionEntry> */
    public function getEntries(): array
    {
        return $this->manager->entries();
    }

    /** @return list<array<string, mixed>> */
    public function getTree(): array
    {
        return $this->manager->tree();
    }

    public function getSessionName(): ?string
    {
        return $this->manager->sessionName();
    }
}
