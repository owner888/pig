<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Closure;
use Pig\CodingAgent\Interactive\BlockedStatus;
use Pig\CodingAgent\Theme\Theme;
use Pig\CodingAgent\Theme\Themes;

/**
 * The UI when there isn't one.
 *
 * `examples/agent.php`, a test, anything that runs without a terminal. Upstream's
 * `noOpUIContext`, and the answers are its answers: nothing to choose from, so no choice;
 * nothing to type into, so no text; and `confirm()` is **false**, which is the only safe
 * direction — a hook that asks "may I run this?" and cannot be answered has not been told
 * yes.
 *
 * Every call is silent. A hook written for a terminal is not broken by running without
 * one; it is answered, and `hasUI` on the context is how it can tell the difference
 * beforehand.
 */
final readonly class NoUi implements ExtensionUi
{
    #[\Override]
    public function select(string $title, array $options, ?int $timeout = null, ?string $blockedKind = null): ?string
    {
        return null;
    }

    #[\Override]
    public function confirm(string $title, string $message, ?int $timeout = null, ?string $blockedKind = null): bool
    {
        return false;
    }

    #[\Override]
    public function input(string $title, string $placeholder = '', ?\Pig\Async\AbortSignal $signal = null, ?int $timeout = null, ?string $blockedKind = null): ?string
    {
        return null;
    }

    #[\Override]
    public function editor(string $title, string $prefill = ''): ?string
    {
        return null;
    }

    /** The factory is never called: there is no screen to put what it would build on. */
    #[\Override]
    public function custom(Closure $factory, ?BlockedStatus $blocked = null): mixed
    {
        return null;
    }

    #[\Override]
    public function notify(string $message, string $level = 'info'): void
    {
    }

    #[\Override]
    public function systemNotify(string $title, string $body = ''): void
    {
    }

    #[\Override]
    public function setStatus(string $key, ?string $text): void
    {
    }

    #[\Override]
    public function setEditorText(string $text): void
    {
    }

    #[\Override]
    public function getEditorText(): string
    {
        return '';
    }

    /** The global theme, as upstream's `noOpUIContext` answers: a hook styling a status line it will never show does not have to check for null first. */
    #[\Override]
    public function theme(): Theme
    {
        return Themes::theme();
    }

    #[\Override]
    public function pasteToEditor(string $text): void
    {
    }

    #[\Override]
    public function setTitle(string $title): void
    {
    }

    #[\Override]
    public function setWorkingMessage(?string $message = null): void
    {
    }

    #[\Override]
    public function setWorkingVisible(bool $visible): void
    {
    }

    #[\Override]
    public function setWorkingIndicator(?array $options = null): void
    {
    }

    #[\Override]
    public function setHiddenThinkingLabel(?string $label = null): void
    {
    }

    #[\Override]
    public function getToolsExpanded(): bool
    {
        return false;
    }

    #[\Override]
    public function setToolsExpanded(bool $expanded): void
    {
    }

    #[\Override]
    public function setWidget(string $key, array|Closure|null $content, array $options = []): void
    {
    }

    #[\Override]
    public function setHeader(?Closure $factory): void
    {
    }

    #[\Override]
    public function setFooter(?Closure $factory): void
    {
    }

    #[\Override]
    public function getAllThemes(): array
    {
        return [];
    }

    #[\Override]
    public function getTheme(string $name): ?Theme
    {
        return null;
    }

    #[\Override]
    public function setTheme(string|Theme $theme): array
    {
        return ['success' => false, 'error' => 'UI not available'];
    }

    #[\Override]
    public function onTerminalInput(callable $handler): Closure
    {
        return static fn () => null;
    }

    #[\Override]
    public function addAutocompleteProvider(Closure $factory): void
    {
    }

    #[\Override]
    public function setEditorComponent(?Closure $factory): void
    {
    }

    #[\Override]
    public function getEditorComponent(): ?Closure
    {
        return null;
    }
}
