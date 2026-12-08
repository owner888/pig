<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Interactive;

use Pig\Tui\Component;
use Pig\Tui\Components\HStack;
use Pig\Tui\Components\ScrollView;
use Pig\Tui\Components\StackEntry;
use Pig\Tui\Container;
use Pig\Tui\LayoutComponent;
use Pig\Tui\LayoutViewport;
use Pig\Tui\StackLayoutNode;

/** Responsive terminal layout; child identities stay stable while the divider moves. */
final class WorkspaceLayout extends Container implements LayoutComponent
{
    public function __construct(
        private readonly Component $conversation,
        private readonly Component $narrowConversation,
        private readonly WorkspaceView $workspace,
        private readonly ScrollView $sidebar,
        private readonly WorkspaceDivider $divider,
    ) {
        foreach ([$conversation, $narrowConversation, $divider, $sidebar] as $child) {
            $this->addChild($child);
        }
    }

    private function isWide(LayoutViewport $viewport): bool
    {
        return $viewport->width >= WorkspaceView::WIDE_THRESHOLD && $this->workspace->hasSections();
    }

    private function stack(): HStack
    {
        return new HStack([
            new StackEntry($this->conversation, basis: 0, grow: 1, shrink: 0, minSize: WorkspaceView::MIN_CHAT_WIDTH,
                visible: $this->isWide(...)),
            new StackEntry($this->narrowConversation, basis: 0, grow: 1, minSize: 1,
                visible: fn (LayoutViewport $viewport): bool => !$this->isWide($viewport)),
            new StackEntry($this->divider, basis: WorkspaceView::DIVIDER_WIDTH, shrink: 0, visible: $this->isWide(...)),
            new StackEntry($this->sidebar, basis: $this->workspace->preferredWidth(), minSize: WorkspaceView::MIN_WIDTH,
                shrink: 1, visible: fn (LayoutViewport $viewport): bool => $this->isWide($viewport) && $this->workspace->isOpen()),
        ]);
    }

    #[\Override]
    public function layoutNode(): StackLayoutNode
    {
        return $this->stack()->layoutNode();
    }

    #[\Override]
    public function render(int $width): array
    {
        return $this->stack()->render($width);
    }
}
