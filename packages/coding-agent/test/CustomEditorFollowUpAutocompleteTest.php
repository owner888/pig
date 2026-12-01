<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Interactive\CustomEditor;
use Pig\CodingAgent\Keybindings;
use Pig\CodingAgent\Theme\Themes;
use Pig\Tui\Autocomplete\AutocompleteItem;
use Pig\Tui\Autocomplete\AutocompleteProvider;
use Pig\Tui\Autocomplete\Completion;
use Pig\Tui\Autocomplete\Suggestions;
use Pig\Tui\Components\Editor;
use Pig\Tui\Keybindings as TuiKeybindings;

/** Upstream 27157503: Alt+Enter (follow-up) applies the highlighted completion first, as Enter does. */
final class CustomEditorFollowUpAutocompleteTest extends TestCase
{
    use GlobalThemeFixture;

    /** The kitty form: `\e\r` is Apple Terminal's Shift+Enter, a new line (see the TUI traps). */
    private const string ALT_ENTER = "\x1b[13;3u";

    #[\Override]
    protected function setUp(): void
    {
        $this->setUpGlobalTheme();
    }

    #[\Override]
    protected function tearDown(): void
    {
        TuiKeybindings::reset();
        $this->tearDownGlobalTheme();
    }

    /** @param list<string> $followUps */
    private static function editor(AutocompleteProvider $provider, array &$followUps): CustomEditor
    {
        $keybindings = new Keybindings(['app.message.followUp' => 'alt+enter']);
        TuiKeybindings::setKeybindings($keybindings);
        $editor = new CustomEditor(new Editor(Themes::getEditorTheme()), $keybindings);
        $editor->on('app.message.followUp', static function () use ($editor, &$followUps): void {
            $followUps[] = trim($editor->text());
            $editor->setText('');
        });
        $editor->setAutocompleteProvider($provider);

        return $editor;
    }

    private static function type(CustomEditor $editor, string $text): void
    {
        foreach (mb_str_split($text) as $char) {
            $editor->handleInput($char);
        }
    }

    public function testCompletesASuggestedSlashCommandBeforeRunningTheFollowUp(): void
    {
        $provider = new class implements AutocompleteProvider {
            #[\Override]
            public function suggestions(array $lines, int $cursorLine, int $cursorCol): ?Suggestions
            {
                $prefix = substr($lines[$cursorLine] ?? '', 0, $cursorCol);

                return str_starts_with($prefix, '/') ? new Suggestions([new AutocompleteItem('proof', 'proof')], $prefix) : null;
            }

            #[\Override]
            public function apply(array $lines, int $cursorLine, int $cursorCol, AutocompleteItem $item, string $prefix): Completion
            {
                $lines[$cursorLine] = "/{$item->value} ";

                return new Completion($lines, $cursorLine, strlen($item->value) + 2);
            }
        };
        $followUps = [];
        $editor = self::editor($provider, $followUps);

        self::type($editor, '/pro');
        $this->assertTrue($editor->capturesViewportInput(), 'the completion list is open');

        $editor->handleInput(self::ALT_ENTER);

        $this->assertFalse($editor->capturesViewportInput());
        $this->assertSame(['/proof'], $followUps);
    }

    public function testAppliesANonCommandCompletionWithoutSubmittingTheFollowUp(): void
    {
        $provider = new class implements AutocompleteProvider {
            #[\Override]
            public function suggestions(array $lines, int $cursorLine, int $cursorCol): ?Suggestions
            {
                $before = substr($lines[$cursorLine] ?? '', 0, $cursorCol);
                if (preg_match('/@\S*$/', $before, $match) !== 1) {
                    return null;
                }

                return new Suggestions([new AutocompleteItem('@src/foo.php', 'src/foo.php')], $match[0]);
            }

            #[\Override]
            public function apply(array $lines, int $cursorLine, int $cursorCol, AutocompleteItem $item, string $prefix): Completion
            {
                $line = $lines[$cursorLine] ?? '';
                $start = $cursorCol - strlen($prefix);
                $lines[$cursorLine] = substr($line, 0, $start) . "{$item->value} " . substr($line, $cursorCol);

                return new Completion($lines, $cursorLine, $start + strlen($item->value) + 1);
            }
        };
        $followUps = [];
        $editor = self::editor($provider, $followUps);

        self::type($editor, 'check @src/fo');
        $this->assertTrue($editor->capturesViewportInput(), 'the completion list is open');

        // The first Alt+Enter confirms the file completion.
        $editor->handleInput(self::ALT_ENTER);
        $this->assertFalse($editor->capturesViewportInput());
        $this->assertSame('check @src/foo.php ', $editor->text());
        $this->assertSame([], $followUps);

        // The second submits the follow-up.
        $editor->handleInput(self::ALT_ENTER);
        $this->assertSame(['check @src/foo.php'], $followUps);
    }
}
