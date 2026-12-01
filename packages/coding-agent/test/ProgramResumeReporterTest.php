<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Api;
use Pig\Ai\AssistantMessage;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\Usage;
use Pig\Ai\UserMessage;
use Pig\CodingAgent\Interactive\ProgramResumeReporter;
use Pig\CodingAgent\Session\SessionManager;
use Pig\Tui\Test\FakeTerminal;

/**
 * Upstream's `program-resume-reporter.test.ts` (#12557) and the `getProgramResumeCommand` part of
 * `format-resume-command.test.ts` (#12595, #12602).
 */
final class ProgramResumeReporterTest extends TestCase
{
    private const string TOKEN = 'test-token-0123456789abcdef';

    private FakeTerminal $terminal;

    /** @var array{argv: list<string>, cwd: string}|null */
    private ?array $command = null;

    private ProgramResumeReporter $reporter;

    private string $home;

    #[\Override]
    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/pig-resume-' . bin2hex(random_bytes(4));
        putenv('PIG_CODING_AGENT_DIR=' . $this->home);
        putenv('PI_HOME=' . $this->home . '-pi');
        $this->terminal = new FakeTerminal();
        $this->reporter = new ProgramResumeReporter(self::TOKEN, fn (): FakeTerminal => $this->terminal, fn (): ?array => $this->command);
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv('PIG_CODING_AGENT_DIR');
        putenv('PI_HOME');
        SessionManager::useSessionDir(null);
    }

    /** @return array{argv: list<string>, cwd: string} */
    private static function session(string $id): array
    {
        return ['argv' => ['pig', '--session', $id], 'cwd' => '/home/user/project'];
    }

    /**
     * Each report decoded, its mac, pid and time checked as a terminal would.
     *
     * @return list<array{argv: list<string>, cwd: string}|'clear'>
     */
    private function reports(): array
    {
        $reports = [];

        foreach ($this->terminal->writes as $sequence) {
            $this->assertSame(1, preg_match('/^\x1b\]7577;(.*):mac=([0-9a-f]{64})\x1b\\\\$/', $sequence, $match));
            $this->assertSame(hash('sha256', $match[1] . ':' . self::TOKEN), $match[2]);
            $pairs = [];

            foreach (explode(':', $match[1]) as $pair) {
                [$key, $value] = explode('=', $pair, 2);
                $pairs[$key] = $value;
            }

            $this->assertSame((string) getmypid(), $pairs['pid']);
            $this->assertEqualsWithDelta(time(), (int) $pairs['time'], 2);

            $reports[] = ($pairs['clear'] ?? null) === '1' ? 'clear' : [
                'argv' => array_map(static fn (string $value): string => (string) base64_decode($value, true), explode(',', $pairs['argv'])),
                'cwd' => (string) base64_decode($pairs['cwd'], true),
            ];
        }

        return $reports;
    }

    public function testReportsTheResumeCommandWithAnAuthenticatedPidAndTime(): void
    {
        $this->command = self::session('a');
        $this->reporter->report();

        $this->assertSame([self::session('a')], $this->reports());
    }

    public function testReportsOnlyWhenTheCommandChanges(): void
    {
        $this->command = self::session('a');
        $this->reporter->report();
        $this->reporter->report();
        $this->command = self::session('b');
        $this->reporter->report();

        $this->assertSame([self::session('a'), self::session('b')], $this->reports());
    }

    public function testSendsNothingUntilThereIsASessionToResumeAndClearsWhenItGoesAway(): void
    {
        $this->reporter->report();
        $this->assertSame([], $this->reports());
        $this->command = self::session('a');
        $this->reporter->report();
        // For example /new: the new session has no file until its first message.
        $this->command = null;
        $this->reporter->report();

        $this->assertSame([self::session('a'), 'clear'], $this->reports());
    }

    public function testReportIfNoneChecksOnlyWhileNoCommandIsReported(): void
    {
        $asked = 0;
        $command = null;
        $reporter = new ProgramResumeReporter(self::TOKEN, fn (): FakeTerminal => $this->terminal, static function () use (&$asked, &$command): ?array {
            $asked++;

            return $command;
        });

        $reporter->reportIfNone();
        $this->assertSame([], $this->reports());
        // The first message creates the session file.
        $command = self::session('a');
        $reporter->reportIfNone();
        $reporter->reportIfNone();
        $reporter->reportIfNone();
        $this->assertSame([self::session('a')], $this->reports());
        $this->assertSame(2, $asked);
        // A session switch (/new) clears through report(); reportIfNone() checks again until the next file.
        $command = null;
        $reporter->report();
        $reporter->reportIfNone();
        $this->assertSame([self::session('a'), 'clear'], $this->reports());
        $this->assertSame(4, $asked);
    }

    public function testReportsAnUnchangedCommandAgainAfterASuspend(): void
    {
        $this->command = self::session('a');
        $this->reporter->report();
        $this->reporter->reportAgain();

        $this->assertSame([self::session('a'), self::session('a')], $this->reports());
    }

    public function testDoesNotReportAgainWhenThereWasAndIsNothingToResume(): void
    {
        $this->reporter->reportAgain();

        $this->assertSame([], $this->reports());
    }

    public function testClearsTheCommandOnQuitOnce(): void
    {
        $this->command = self::session('a');
        $this->reporter->clear();
        $this->assertSame([], $this->reports());
        $this->reporter->report();
        $this->reporter->clear();
        $this->reporter->clear();

        $this->assertSame([self::session('a'), 'clear'], $this->reports());
    }

    public function testClearsInsteadOfReportingACommandTheProtocolCannotCarry(): void
    {
        $this->command = self::session('a');
        $this->reporter->report();
        $this->command = ['argv' => ['pig', '--session', 'a'], 'cwd' => "/home/user/line\nbreak"];
        $this->reporter->report();

        $this->assertSame([self::session('a'), 'clear'], $this->reports());
    }

    private function persistedSession(string $cwd): SessionManager
    {
        $session = SessionManager::create($cwd);
        $session->append(new UserMessage([new TextContent('hi')]));
        $session->append(new AssistantMessage([new TextContent('hello')], Api::AnthropicMessages, 'anthropic', 'm', new Usage(), StopReason::Stop));

        return $session;
    }

    public function testTheCommandIsNullWithoutASessionFile(): void
    {
        $this->assertNull(ProgramResumeReporter::command(SessionManager::create('/work/project'), [], '/work/project'));
        $this->assertNull(ProgramResumeReporter::command(null, [], '/work/project'));
    }

    public function testAppendsTheFlagsAsTypedAfterTheSessionInTheSessionsDirectory(): void
    {
        $home = getenv('HOME');
        putenv('PIG_CODING_AGENT_DIR');
        putenv('HOME=' . $this->home . '-home');
        $session = $this->persistedSession('/work/project');

        try {
            $this->assertSame(
                ['argv' => ['pig', '--session', $session->id, '-t', 'read', '-e', './ext.ts'], 'cwd' => '/work/project'],
                ProgramResumeReporter::command($session, ['-t', 'read', '-e', './ext.ts'], '/work/project'),
            );
            // The command printed on exit is unchanged.
            $this->assertSame("pig --session {$session->id}", ProgramResumeReporter::formatResumeCommand($session));
        } finally {
            putenv($home === false ? 'HOME' : 'HOME=' . $home);
        }
    }

    public function testIsNullWhenFlagsWereTypedInAnotherDirectoryThanTheSessions(): void
    {
        $session = $this->persistedSession('/tmp/other-project');

        $this->assertNull(ProgramResumeReporter::command($session, ['-e', './ext.ts'], '/work/project'));
    }

    public function testResumesASessionFromAnotherDirectoryWhenPigWasStartedWithoutFlags(): void
    {
        $session = $this->persistedSession('/tmp/other-project');

        $command = ProgramResumeReporter::command($session, [], '/work/project');

        $this->assertSame('/tmp/other-project', $command['cwd'] ?? null);
        $this->assertSame(['--session', $session->id], array_slice($command['argv'] ?? [], -2));
    }

    /** Upstream 9063e9d1: `--session <id>` only finds files in the session directory. */
    public function testAFileFromOutsideTheSessionDirectoryIsResumedByItsPath(): void
    {
        $path = $this->home . '/kept/elsewhere.jsonl';
        $session = SessionManager::create('/work/project', $path);
        $session->append(new UserMessage([new TextContent('hi')]));
        $session->append(new AssistantMessage([new TextContent('hello')], Api::AnthropicMessages, 'anthropic', 'm', new Usage(), StopReason::Stop));

        $this->assertSame(['pig', '--agent-dir', $this->home, '--session', $path], ProgramResumeReporter::resumeArgs($session));
    }

    /** Upstream #12595: a terminal resumes the command without the environment pig was started in. */
    public function testCarriesAnAgentDirAndASessionDirThatAreNotTheDefault(): void
    {
        SessionManager::useSessionDir($this->home . '/elsewhere');
        $session = $this->persistedSession('/work/project');

        $this->assertSame(
            ['pig', '--agent-dir', $this->home, '--session-dir', $this->home . '/elsewhere', '--session', $session->id],
            ProgramResumeReporter::resumeArgs($session),
        );
    }
}
