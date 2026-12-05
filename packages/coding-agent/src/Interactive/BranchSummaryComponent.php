<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Interactive;

use Pig\CodingAgent\Session\BranchSummaryEntry;
use Pig\CodingAgent\Theme\Themes;
use Pig\Tui\Components\Box;
use Pig\Tui\Components\DefaultTextStyle;
use Pig\Tui\Components\Markdown;
use Pig\Tui\Components\Spacer;
use Pig\Tui\Components\Text;
use Pig\Tui\Container;

/**
 * The line in the transcript where a branch was left behind, and what came of it.
 *
 * `CompactionComponent`'s sibling, and deliberately not the same class: what they mean is
 * different enough that one line saying the wrong one would be worse than two components.
 * A compaction says "the last hour was rewritten"; this says "an hour that happened
 * somewhere else is now in front of you". Collapsed, one line; ctrl+o opens the handover.
 *
 * Ported from upstream's `components/branch-summary-message.ts`.
 */
final class BranchSummaryComponent extends Container
{
    private readonly Box $box;

    private readonly Text $label;

    private readonly Text $detail;

    private readonly Markdown $body;

    private bool $expanded = false;

    public function __construct(
        private readonly BranchSummaryEntry $summary,
        bool $expanded = false,
        int $outputPad = 1,
        /** `keyText("app.tools.expand")`, for the collapsed line. */
        private readonly string $expandKey = 'ctrl+o',
        /** @var list<\Closure(string, array<string, mixed>): mixed> the Markdown transformers, run on the summary as `summary` */
        array $transformers = [],
        ?string $messageId = null,
        ?string $timestamp = null,
    ) {
        $transform = MarkdownTransform::create($transformers, 'summary', messageId: $messageId, timestamp: $timestamp);
        $this->box = new Box($outputPad, 1, static fn (string $text): string => Themes::theme()->bg('customMessageBg', $text));
        $this->label = new Text('', 0, 0);
        $this->detail = new Text('', 0, 0);
        $this->body = new Markdown(
            '',
            0,
            0,
            Themes::getMarkdownTheme(),
            new DefaultTextStyle(colour: static fn (string $text): string => Themes::theme()->fg('customMessageText', $text)),
            transform: static fn (string $text, int $width): string => "**Branch Summary**\n\n" . $transform($text, $width),
        );

        $this->addChild(new Spacer(1));
        $this->addChild($this->box);
        $this->setExpanded($expanded);
    }

    /** Rebuilt so a theme change reaches the label and the summary line, as upstream's components rebuild on `invalidate()`. */
    #[\Override]
    public function invalidate(): void
    {
        parent::invalidate();
        $this->body->invalidate();
        $this->setExpanded($this->expanded);
    }

    /** Upstream's `setOutputPad()`: the box's own padding, which is where the pad lives here. */
    public function setOutputPad(int $outputPad): void
    {
        $this->box->setPaddingX($outputPad);
    }

    /**
     * Upstream's: the label in bold, then collapsed `Branch summary (ctrl+o to expand)`, or
     * expanded the summary under a bold header of its own.
     */
    public function setExpanded(bool $expanded): void
    {
        $this->expanded = $expanded;
        $this->label->setText(Themes::theme()->fg('customMessageLabel', "\x1b[1m[branch]\x1b[22m"));

        $this->box->clear();
        $this->box->addChild($this->label);
        $this->box->addChild(new Spacer(1));

        if ($expanded) {
            $this->body->setText($this->summary->summary);
            $this->box->addChild($this->body);

            return;
        }

        $this->detail->setText(
            Themes::theme()->fg('customMessageText', $this->line() . ' (')
            . Themes::theme()->fg('dim', $this->expandKey)
            . Themes::theme()->fg('customMessageText', ' to expand)'),
        );
        $this->box->addChild($this->detail);
    }

    private function line(): string
    {
        return 'Branch summary';
    }
}
