<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Extensions;

use PHPUnit\Framework\TestCase;
use Pig\Async\AbortSignal;
use Pig\Async\Loop;
use Pig\CodingAgent\Test\GlobalThemeFixture;
use Pig\Extensions\Llama\HuggingFaceSearch;
use Pig\Tui\Keybindings;
use Pig\Tui\Test\FakeTerminal;
use Pig\Tui\TuiMainScreen;

foreach (['HuggingFaceClient', 'HuggingFaceSearch'] as $class) {
    require_once dirname(__DIR__, 4) . "/extensions/pig-llama/{$class}.php";
}

/** `/llama` → "Download model…": upstream's `llama-ui.test.ts`, "llama.cpp Hugging Face search". */
final class HuggingFaceSearchTest extends TestCase
{
    use GlobalThemeFixture;

    private const string DOWN = "\x1b[B";

    #[\Override]
    protected function setUp(): void
    {
        $this->setUpGlobalTheme();
        Loop::reset();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->tearDownGlobalTheme();
        Loop::reset();
    }

    /**
     * A search box whose results for "bartowski/Orn" are already cached, so they arrive as the
     * query is typed rather than after the debounce.
     *
     * @return array{HuggingFaceSearch, \ArrayObject<string, ?string>} the box, and what it was closed with
     */
    private static function search(): array
    {
        $cache = new \ArrayObject([
            'bartowski/orn' => [
                ['id' => 'bartowski/Orn-x-GGUF', 'downloads' => 10],
                ['id' => 'bartowski/Ornith-1.5-9B-GGUF', 'downloads' => 5],
            ],
        ]);
        $selected = new \ArrayObject();
        $search = new HuggingFaceSearch(
            new TuiMainScreen(new FakeTerminal(100, 30)),
            Keybindings::getKeybindings(),
            static fn (string $query, AbortSignal $signal): array => [],
            $cache,
            static function (?string $model) use ($selected): void {
                $selected['model'] = $model;
            },
        );

        foreach (mb_str_split('bartowski/Orn') as $char) {
            $search->handleInput($char);
        }

        return [$search, $selected];
    }

    /** Upstream #12465: Enter downloaded the typed `bartowski/Orn`, which does not exist. */
    public function testConfirmsTheHighlightedModelInsteadOfATypedOwnerRepositoryAfterBrowsing(): void
    {
        [$search, $selected] = self::search();
        $search->handleInput(self::DOWN);

        $search->handleInput("\r");

        $this->assertSame('bartowski/Ornith-1.5-9B-GGUF', $selected['model'] ?? null);
    }

    public function testConfirmsATypedOwnerRepositoryWhenTheUserDidNotBrowse(): void
    {
        [$search, $selected] = self::search();

        $search->handleInput("\r");

        $this->assertSame('bartowski/Orn', $selected['model'] ?? null);
    }
}
