<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Interactive;

use Closure;
use Pig\Ai\AssistantMessage;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\ThinkingContent;
use Pig\Ai\ToolCall;
use Pig\CodingAgent\Theme\Themes;
use Pig\Tui\Component;
use Pig\Tui\Components\DefaultTextStyle;
use Pig\Tui\Components\Markdown;
use Pig\Tui\Components\Spacer;
use Pig\Tui\Components\Text;
use Pig\Tui\Container;

/**
 * What the model said, redrawn every time more of it arrives.
 *
 * Read from the whole message rather than appended to, because a streamed message is
 * re-sent complete on every update — the last block grows and the ones before it do not.
 * Markdown cannot be rendered incrementally anyway: a `*` is emphasis or a bullet
 * depending on what follows it.
 *
 * **The components are not rebuilt, though**, and `$built` is why: every block but the last one
 * is set to the text it is already showing, which is free, and throwing the component away was
 * 20ms a delta on a long answer.
 *
 * Ported from upstream's `components/assistant-message.ts`.
 */
final class AssistantMessageComponent extends Container
{
    private const string OSC133_ZONE_START = "\x1b]133;A\x07";
    private const string OSC133_ZONE_END = "\x1b]133;B\x07";
    private const string OSC133_ZONE_FINAL = "\x1b]133;C\x07";

    /** Upstream's `hasToolCalls`: a message that calls tools is not wrapped in prompt marks. */
    private bool $hasToolCalls = false;

    private readonly Container $content;

    /**
     * What the last update built, each slot tagged with what it is for.
     *
     * The components are **kept and set again** rather than built afresh, which is the whole
     * of the difference: `Markdown` caches its laid-out lines against the text it was given,
     * and a component thrown away between frames can never hit that cache. Measured on a plain
     * answer, per delta, with the whole UI waiting on it: 0.5ms at 40 lines, 2.2 at 200, 8.8 at
     * 800, **20.6 at 2,000** — the same at 2,000 lines of ASCII, so it is the parsing and not
     * the character widths. The same text in the same component costs nothing.
     *
     * Reused by position, which holds because content blocks are appended and an existing one
     * never changes kind. The tag is what makes that safe when the shape *does* change: a
     * `Markdown` drawn in the thinking style is not one drawn in the message style, and every
     * slot below shifts by one the moment a spacer appears between them. A tag that does not
     * match is a component built again, which is the old behaviour for that one slot.
     *
     * @var list<array{0:string,1:Component}>
     */
    private array $built = [];

    /** Which slot `keep()` is filling, for the length of one update. */
    private int $slot = 0;

    /**
     * Upstream's `needsSpacer`: spacers are added lazily, right before the next visible block. That
     * puts a blank line before the first visible block and after each visible thought followed by
     * more, while a hidden thought without a label contributes nothing.
     */
    private bool $needsSpacer = true;

    private ?string $hiddenThinkingLabel = null;

    /** What `update()` was last given, so `invalidate()` can rebuild it in the current theme. */
    private ?AssistantMessage $lastMessage = null;

    /**
     * @param list<Closure(string, array<string, mixed>): mixed> $transformers
     */
    public function __construct(
        ?AssistantMessage $message = null,
        private bool $hideThinking = false,
        private readonly array $transformers = [],
        ?string $hiddenThinkingLabel = null,
        /** Upstream's `outputPad`: the blank column either side of the text. */
        private int $outputPad = 1,
        private readonly ?string $messageId = null,
        private readonly ?string $timestamp = null,
        private bool $isStreaming = false,
    ) {
        $this->hiddenThinkingLabel = $hiddenThinkingLabel;
        $this->content = new Container();
        $this->addChild($this->content);

        if ($message !== null) {
            $this->update($message);
        }
    }

    /** Wrapped in OSC 133 prompt marks, as upstream's is — see `UserMessageComponent::render()`. */
    #[\Override]
    public function render(int $width): array
    {
        $lines = parent::render($width);
        if ($this->hasToolCalls || $lines === []) {
            return $lines;
        }

        $lines[0] = self::OSC133_ZONE_START . $lines[0];
        $last = count($lines) - 1;
        $lines[$last] = self::OSC133_ZONE_END . self::OSC133_ZONE_FINAL . $lines[$last];

        return $lines;
    }

    /** Upstream's `setOutputPad()`: rebuilt, because every text here was made with the old one. */
    public function setOutputPad(int $outputPad): void
    {
        if ($outputPad === $this->outputPad) {
            return;
        }

        $this->outputPad = $outputPad;
        $this->invalidate();
    }

    public function setHideThinking(bool $hide): void
    {
        $this->hideThinking = $hide;
    }

    public function setHiddenThinkingLabel(?string $label): void
    {
        $this->hiddenThinkingLabel = $label;
    }

    /**
     * Rebuilt from the last message, as upstream's `invalidate()` does: the labels and errors here are
     * drawn in the theme that was current when they were built.
     */
    #[\Override]
    public function invalidate(): void
    {
        parent::invalidate();
        if ($this->lastMessage !== null) {
            $this->built = [];
            $this->update($this->lastMessage);
        }
    }

    public function update(AssistantMessage $message, ?bool $isStreaming = null): void
    {
        $isStreaming ??= $this->isStreaming;
        $streamingChanged = $this->isStreaming !== $isStreaming;
        $this->isStreaming = $isStreaming;
        $this->lastMessage = $message;
        if ($streamingChanged) {
            // A final delta can have identical text: the transform context itself changed.
            foreach ($this->built as [, $child]) {
                if ($child instanceof Markdown) {
                    $child->invalidate();
                }
            }
        }
        $this->slot = 0;
        $this->hasToolCalls = false;
        foreach ($message->content as $block) {
            if ($block instanceof ToolCall) {
                $this->hasToolCalls = true;
                break;
            }
        }

        $this->needsSpacer = true;

        foreach ($message->content as $index => $block) {
            if ($block instanceof TextContent && trim($block->text) !== '') {
                // paddingY = 0: a tool execution follows immediately after, and a blank
                // line between the sentence and the tool it describes reads as a gap.
                $parts = self::extractInlineThinking(trim($block->text));
                foreach ($parts as $part) {
                    $partText = trim($part['text']);
                    if ($partText === '') {
                        continue;
                    }

                    if ($part['type'] === 'thinking') {
                        $this->thinking($partText);

                        continue;
                    }

                    $said = $this->keepVisible('said', fn (): Component => new Markdown('', $this->outputPad, 0, Themes::getMarkdownTheme(),
                        transform: MarkdownTransform::create($this->transformers, 'assistant', fn (): bool => $this->isStreaming, $this->messageId, $this->timestamp),
                    ));

                    if ($said instanceof Markdown) {
                        $said->setText($partText);
                    }
                }

                continue;
            }

            // Upstream's: a run of thinking blocks is one thought, joined by a blank line.
            if ($block instanceof ThinkingContent && !($message->content[$index - 1] ?? null) instanceof ThinkingContent) {
                $run = [];

                for ($i = $index; ($message->content[$i] ?? null) instanceof ThinkingContent; $i++) {
                    if (trim($message->content[$i]->thinking) !== '') {
                        $run[] = trim($message->content[$i]->thinking);
                    }
                }

                if ($run !== []) {
                    $this->thinking(implode("\n\n", $run));
                }
            }
        }

        $this->ending($message);

        $this->built = array_slice($this->built, 0, $this->slot);
        $this->content->clear();

        foreach ($this->built as [, $child]) {
            $this->content->addChild($child);
        }
    }

    /**
     * The component for the next slot: the one that was there last time, or a new one.
     *
     * @param Closure(): Component $make
     */
    private function keep(string $tag, Closure $make): Component
    {
        $existing = $this->built[$this->slot] ?? null;
        $child = $existing !== null && $existing[0] === $tag ? $existing[1] : $make();

        $this->built[$this->slot] = [$tag, $child];
        $this->slot++;

        return $child;
    }

    /**
     * `keep()` for a block that shows, with the spacer owed before it.
     *
     * @param Closure(): Component $make
     */
    private function keepVisible(string $tag, Closure $make): Component
    {
        if ($this->needsSpacer) {
            $this->keep('gap', static fn (): Component => new Spacer(1));
            $this->needsSpacer = false;
        }

        return $this->keep($tag, $make);
    }

    private function thinking(string $thinking): void
    {
        if ($this->hideThinking) {
            $txt = $this->hiddenThinkingLabel ?? 'Thinking...';

            // A hidden thought with an empty label renders nothing, spacing included.
            if (trim($txt) === '') {
                return;
            }

            $label = Themes::theme()->fg('thinkingText', "\e[3m{$txt}\e[23m");
            $this->keepVisible('thought-label', fn (): Component => new Text($label, $this->outputPad, 0));
            // A gap only if another visible block follows: none above a tool's own block.
            $this->needsSpacer = true;

            return;
        }

        $thought = $this->keepVisible('thought', fn (): Component => new Markdown(
            '',
            $this->outputPad,
            0,
            Themes::getMarkdownTheme(),
            new DefaultTextStyle(colour: static fn (string $text): string => Themes::theme()->fg('thinkingText', $text), italic: true),
            transform: MarkdownTransform::create($this->transformers, 'assistant-thinking', fn (): bool => $this->isStreaming, $this->messageId, $this->timestamp),
        ));

        if ($thought instanceof Markdown) {
            $thought->setText($thinking);
        }

        // Only above something: a thought that ends the message leaves no hole under it.
        $this->needsSpacer = true;
    }

    /**
     * How the turn ended, when that is not obvious.
     *
     * Only when there were no tool calls: with them, each tool's own component carries
     * the error, and saying it twice makes one failure look like two.
     */
    private function ending(AssistantMessage $message): void
    {
        // Upstream's: a length stop can land before a tool call is complete, so it is said
        // whether or not there are tool calls.
        if ($message->stopReason === StopReason::Length) {
            $this->keep('length-gap', static fn (): Component => new Spacer(1));
            $length = $this->keep('length', fn (): Component => new Text('', $this->outputPad, 0));

            if ($length instanceof Text) {
                $length->setText(Themes::theme()->fg('error', 'Response was truncated before completion.'));
            }

            return;
        }

        foreach ($message->content as $block) {
            if ($block instanceof ToolCall) {
                return;
            }
        }

        if ($message->stopReason === StopReason::Aborted) {
            $aborted = $this->keep('aborted', fn (): Component => new Text('', $this->outputPad, 0));

            if ($aborted instanceof Text) {
                $abortMessage = $message->errorMessage !== null && $message->errorMessage !== '' && $message->errorMessage !== 'Request was aborted'
                    ? $message->errorMessage
                    : 'Operation aborted';
                $aborted->setText(Themes::theme()->fg('error', "\n" . $abortMessage));
            }

            return;
        }

        if ($message->stopReason === StopReason::Error) {
            $this->keep('error-gap', static fn (): Component => new Spacer(1));
            $error = $this->keep('error', fn (): Component => new Text('', $this->outputPad, 0));

            if ($error instanceof Text) {
                $error->setText(Themes::theme()->fg('error', 'Error: ' . ($message->errorMessage ?? 'Unknown error')));
            }
        }
    }

    /**
     * Separate embedded <thinking>...</thinking> pseudo-tags in text into thinking parts.
     *
     * Models that mimic literal thinking tags or streaming pseudo-tags in text are cleanly
     * separated so the thought process renders in the dedicated thinking style rather than
     * printing raw HTML-like tags.
     *
     * @return list<array{type: 'text'|'thinking', text: string}>
     */
    public static function extractInlineThinking(string $text): array
    {
        if (!str_contains($text, '<thinking>')) {
            return [['type' => 'text', 'text' => $text]];
        }

        $parts = [];
        $pattern = '/<thinking>(.*?)<\/thinking>/s';
        $lastOffset = 0;

        if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $i => $fullMatch) {
                $matchStr = $fullMatch[0];
                $matchOffset = $fullMatch[1];
                $thinkingContent = trim($matches[1][$i][0]);

                if ($matchOffset > $lastOffset) {
                    $prefix = trim(substr($text, $lastOffset, $matchOffset - $lastOffset));
                    if ($prefix !== '') {
                        $parts[] = ['type' => 'text', 'text' => $prefix];
                    }
                }

                if ($thinkingContent !== '') {
                    $parts[] = ['type' => 'thinking', 'text' => $thinkingContent];
                }

                $lastOffset = $matchOffset + strlen($matchStr);
            }

            if ($lastOffset < strlen($text)) {
                $suffix = trim(substr($text, $lastOffset));
                if ($suffix !== '') {
                    $parts[] = ['type' => 'text', 'text' => $suffix];
                }
            }

            return $parts !== [] ? $parts : [['type' => 'text', 'text' => $text]];
        }

        // Unclosed <thinking> tag during streaming
        if (preg_match('/<thinking>([\s\S]*)$/', $text, $m, PREG_OFFSET_CAPTURE)) {
            $prefix = trim(substr($text, 0, $m[0][1]));
            if ($prefix !== '') {
                $parts[] = ['type' => 'text', 'text' => $prefix];
            }
            $streamThinking = trim($m[1][0]);
            if ($streamThinking !== '') {
                $parts[] = ['type' => 'thinking', 'text' => $streamThinking];
            }

            return $parts !== [] ? $parts : [['type' => 'text', 'text' => $text]];
        }

        return [['type' => 'text', 'text' => $text]];
    }
}
