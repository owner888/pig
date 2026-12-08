<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Closure;

/** Conversation-local widget state, independent of terminal components and RPC presentation. */
final class WidgetStore
{
    /** @var array<string, array{content: array|Closure, placement: string, title: string}> */
    private array $widgets = [];

    /** @return array{content: array|Closure|null, placement: string, title: string} */
    public function set(string $key, array|Closure|null $content, array $options = []): array
    {
        $placement = $options['placement'] ?? 'above';
        if (!in_array($placement, ['above', 'below', 'transcript', 'workspace'], true)) {
            throw new \InvalidArgumentException("No such widget placement: '{$placement}'. There is above, below, transcript and workspace.");
        }
        if ($placement === 'workspace' && $content instanceof Closure) {
            throw new \InvalidArgumentException('Workspace sections require text lines, not a terminal component factory.');
        }
        $title = (string) ($options['title'] ?? '');
        $widget = [
            'content' => is_array($content) ? array_values($content) : $content,
            'placement' => $placement,
            'title' => $title === '' ? $key : $title,
        ];
        if ($content === null) {
            unset($this->widgets[$key]);
        } else {
            $this->widgets[$key] = $widget;
        }

        return $widget;
    }

    /** @return array<string, array{content: array|Closure, placement: string, title: string}> */
    public function all(?string $placement = null): array
    {
        return $placement === null ? $this->widgets : array_filter(
            $this->widgets,
            static fn (array $widget): bool => $widget['placement'] === $placement,
        );
    }

    public function clear(): void
    {
        $this->widgets = [];
    }
}
