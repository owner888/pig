<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\Async\Loop;
use Pig\CodingAgent\Cli\StartupSelector;
use Pig\Tui\Test\FakeTerminal;

/** Upstream's `startup-ui-program-status.test.ts` (#12487) for the selector `bin/pig` asks with. */
final class StartupSelectorTest extends TestCase
{
    use GlobalThemeFixture;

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
    }

    public function testReportsBlockedOnAQuestionWithTheTitlesFirstLine(): void
    {
        $terminal = new FakeTerminal(100, 24);
        $terminal->queue("\r");

        $chosen = StartupSelector::ask("Session folder is missing\n/Users/dev/gone", ['Continue', 'Fork', 'Cancel'], $terminal);

        $this->assertSame('Continue', $chosen);
        $this->assertNotSame([], $terminal->programStatuses);
        $blocked = $terminal->programStatuses[0];
        $this->assertSame(['blocked', 'pig', 'question', 'Session folder is missing'], [$blocked->state, $blocked->app, $blocked->kind, $blocked->message]);
    }

    public function testTheCallerSetsTheKind(): void
    {
        $terminal = new FakeTerminal(100, 24);
        $terminal->queue("\e");

        $this->assertNull(StartupSelector::ask('Allow?', ['Yes', 'No'], $terminal, 'permission'));
        $this->assertSame('permission', $terminal->programStatuses[0]->kind);
    }
}
