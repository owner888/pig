<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pig\Ai\Api;
use Pig\Ai\Model;
use Pig\CodingAgent\Interactive\ScopedModelsSelector;
use Pig\Tui\Keybindings;

final class ScopedModelsSelectorTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        Keybindings::setKeybindings(new \Pig\CodingAgent\Keybindings(platform: 'linux', env: []));
    }

    #[\Override]
    protected function tearDown(): void
    {
        Keybindings::reset();
    }

    /**
     * Every model enabled, so Enter on one disables it and `onChange` gets the rest.
     *
     * @param list<string> $ids
     * @param list<string> $keys
     * @return list<string>|null what `onChange` was last given
     */
    private static function toggleAfter(array $ids, array $keys): ?array
    {
        $changed = null;
        $models = array_map(static fn (string $id): Model => new Model($id, '', Api::AnthropicMessages, 'anthropic', 'http://127.0.0.1:1', 1_000, 100), $ids);
        $selector = new ScopedModelsSelector($models, null, static function (?array $ids) use (&$changed): void {
            $changed = $ids;
        }, static fn () => null, static fn () => null);

        foreach ($keys as $key) {
            $selector->handleInput($key);
        }

        return $changed;
    }

    /** Upstream #12245: typing a query selects the best match, not the row the cursor was on. */
    public function testAQuerySelectsTheBestMatchEvenAfterScrolling(): void
    {
        $this->assertSame(
            ['anthropic/gpt-4o-mini', 'anthropic/claude', 'anthropic/gemini'],
            self::toggleAfter(['gpt-4o', 'gpt-4o-mini', 'claude', 'gemini'], ["\e[B", "\e[B", "\e[B", ...str_split('gpt-4o'), "\r"]),
        );
    }

    /** Upstream 5bcf370a: Left moves the caret, not the selection. */
    public function testACursorKeyThatLeavesTheQueryAsItIsKeepsTheSelection(): void
    {
        $this->assertSame(
            ['anthropic/gpt-4o', 'anthropic/claude'],
            self::toggleAfter(['gpt-4o', 'gpt-4o-mini', 'claude'], ['g', 'p', 't', "\e[B", "\e[D", "\r"]),
        );
    }

    /** @return iterable<string, array{string, string, ?string}> */
    public static function names(): iterable
    {
        // Upstream #5916's cases: a name that only restates the id stays hidden…
        yield 'casing and separators' => ['claude-sonnet-4-5', 'Claude Sonnet 4.5', null];
        yield 'a namespace in the name' => ['openai/gpt-oss-120b', 'OpenAI: gpt-oss-120b', null];
        yield 'a version suffix dropped' => ['eu.anthropic.claude-sonnet-4-5-20250929-v1:0', 'Claude Sonnet 4.5 (EU)', null];
        yield 'no name' => ['gpt-5', '', null];
        // …one with words the id lacks is shown…
        yield 'a renamed override' => ['minimax/minimax-m3', 'MiniMax M3 [work@openrouter, parasail]', 'MiniMax M3 [work@openrouter, parasail]'];
        yield 'a marketing name' => ['gemini-3.1-flash-lite-image', 'Nano Banana 2 Lite', 'Nano Banana 2 Lite'];
        // …and a one-character word has to be a whole token of the id, not any digit in it.
        yield 'a lone digit' => ['mistral-small-2603', 'Mistral Small 4', 'Mistral Small 4'];
    }

    #[DataProvider('names')]
    public function testANameIsShownOnlyWhenItSaysMoreThanTheId(string $id, string $name, ?string $expected): void
    {
        $model = new Model($id, $name, Api::AnthropicMessages, 'anthropic', 'http://127.0.0.1:1', 1_000, 100);

        $this->assertSame($expected, ScopedModelsSelector::distinctName($model));
    }
}
