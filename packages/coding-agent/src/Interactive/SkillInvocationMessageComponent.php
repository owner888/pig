<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Interactive;

use Pig\CodingAgent\Prompt\SkillBlock;
use Pig\CodingAgent\Theme\Themes;
use Pig\Tui\Components\Box;
use Pig\Tui\Components\DefaultTextStyle;
use Pig\Tui\Components\Markdown;
use Pig\Tui\Components\Spacer;
use Pig\Tui\Components\Text;
use Pig\Tui\Container;
use Pig\Tui\Style;

/**
 * Component that renders a skill invocation message with collapsed/expanded state.
 *
 * Uses the same background color (`customMessageBg`) as custom hook messages for consistency.
 * - Collapsed: single line — `[skill] name (ctrl+o to expand)`
 * - Expanded: `[skill]` label, bold skill name header, and full markdown content.
 *
 * Ported from upstream's `modes/interactive/components/skill-invocation-message.ts`.
 */
final class SkillInvocationMessageComponent extends Container
{
    private readonly Box $box;

    public function __construct(
        private readonly SkillBlock $skillBlock,
        private bool $expanded = false,
        private readonly string $expandKey = 'ctrl+o',
        int $outputPad = 1,
        /** @var list<\Closure(string, array<string, mixed>): mixed> the Markdown transformers, run on the content as `custom` */
        private readonly array $transformers = [],
        private readonly ?string $messageId = null,
        private readonly ?string $timestamp = null,
    ) {
        $this->box = new Box($outputPad, 1, static fn (string $text): string => Themes::theme()->bg('customMessageBg', $text));
        $this->addChild(new Spacer(1));
        $this->addChild($this->box);
        $this->updateDisplay();
    }

    /** Rebuilt so a theme change reaches the label, as upstream's components rebuild on `invalidate()`. */
    #[\Override]
    public function invalidate(): void
    {
        parent::invalidate();
        $this->updateDisplay();
    }

    /** Upstream's `setOutputPad()`: the box's own padding, which is where the pad lives here. */
    public function setOutputPad(int $outputPad): void
    {
        $this->box->setPaddingX($outputPad);
    }

    public function setExpanded(bool $expanded): void
    {
        if ($this->expanded === $expanded) {
            return;
        }

        $this->expanded = $expanded;
        $this->updateDisplay();
    }

    private function updateDisplay(): void
    {
        $this->box->clear();

        if ($this->expanded) {
            $label = Themes::theme()->fg('customMessageLabel', Style::bold('[skill]'));
            // Straight under the label, as upstream's: the bold name is the gap.
            $this->box->addChild(new Text($label, 0, 0));

            $header = "**{$this->skillBlock->name}**\n\n";
            $transform = MarkdownTransform::create($this->transformers, 'custom', messageId: $this->messageId, timestamp: $this->timestamp);
            $this->box->addChild(new Markdown(
                $this->skillBlock->content,
                0,
                0,
                Themes::getMarkdownTheme(),
                new DefaultTextStyle(colour: static fn (string $text): string => Themes::theme()->fg('customMessageText', $text)),
                transform: static fn (string $text, int $width): string => $header . $transform($text, $width),
            ));
        } else {
            $line = Themes::theme()->fg('customMessageLabel', Style::bold('[skill]') . ' ')
                . Themes::theme()->fg('customMessageText', $this->skillBlock->name)
                . Themes::theme()->fg('dim', " ({$this->expandKey} to expand)");

            $this->box->addChild(new Text($line, 0, 0));
        }
    }
}
