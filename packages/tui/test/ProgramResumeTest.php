<?php

declare(strict_types=1);

namespace Pig\Tui\Test;

use PHPUnit\Framework\TestCase;
use Pig\Tui\ProgramResume;

/** Upstream's `program-resume.test.ts` (#12557), with the spec's example reports and `mac` values. */
final class ProgramResumeTest extends TestCase
{
    // Token, pid and time of the examples in the spec, whose mac values are the real hashes.
    private const string TOKEN = 'dummy-token-replace-me';

    private const int PID = 74877;

    private const int TIME = 1795543200;

    /** @param list<string> $argv */
    private static function format(array $argv, ?string $cwd = null, int $pid = self::PID): ?string
    {
        return ProgramResume::format($argv, $cwd, self::TOKEN, $pid, self::TIME);
    }

    public function testMatchesTheSpecsNeovimExample(): void
    {
        $this->assertSame(
            "\x1b]7577;pid=74877:time=1795543200:argv=bnZpbQ==,LVM=,L2hvbWUvdXNlci8ubG9jYWwvc3RhdGUvbnZpbS9zZXNzaW9ucy84ZjJjMWQudmlt:mac=9dbb99bfb856749a87563839d7ce9062818d78cf25909db93f309e0cd3b1909b\x1b\\",
            self::format(['nvim', '-S', '/home/user/.local/state/nvim/sessions/8f2c1d.vim']),
        );
    }

    public function testMatchesTheSpecsLazygitExampleWithACwd(): void
    {
        $this->assertSame(
            "\x1b]7577;pid=74877:time=1795543200:argv=bGF6eWdpdA==:cwd=L2hvbWUvdXNlci9zcmMvcHJvamVjdA==:mac=35cb909805c380336efd3689a125acc774a9dec8422a1d21492ebec06ca758e1\x1b\\",
            self::format(['lazygit'], '/home/user/src/project'),
        );
    }

    public function testMatchesTheSpecsWrapperExample(): void
    {
        $this->assertSame(
            "\x1b]7577;pid=90412:time=1795543200:argv=cmVzdW1lLXdyYXA=,c3No,ZGV2Ym94:mac=e76149d0ba54a83570ffab0583867dacdfa23928ba9d18604f0badea88b62b65\x1b\\",
            self::format(['resume-wrap', 'ssh', 'devbox'], pid: 90412),
        );
    }

    public function testKeepsEmptyArgumentsAfterTheProgram(): void
    {
        $this->assertMatchesRegularExpression('/:argv=cGk=,:mac=/', (string) self::format(['pi', '']));
    }

    public function testReturnsNullForCommandsTheProtocolCannotCarry(): void
    {
        $unreportable = [
            [[], null],
            [[''], null],
            [['./run.sh'], null],
            [['bin/pi'], null],
            [['-pi'], null],
            [['pi', "line\nbreak"], null],
            [['pi', "c1\u{9b}control"], null],
            // A UTF-16 surrogate encoded on its own: not UTF-8, so nothing a terminal can decode.
            [['pi', "lone \xed\xa0\x80 surrogate"], null],
            [['pi'], 'project'],
            [['pi'], "/tmp/\x1b"],
            [['pi', ...array_fill(0, 64, 'x')], null],
            [['pi', str_repeat('x', 2048)], null],
        ];

        foreach ($unreportable as [$argv, $cwd]) {
            $this->assertNull(self::format($argv, $cwd), json_encode([$argv, $cwd], JSON_INVALID_UTF8_SUBSTITUTE) ?: '');
        }

        $this->assertNotNull(self::format(['/usr/local/bin/pi'], '/'));
    }

    public function testMatchesTheSpecsNeovimClearExample(): void
    {
        $this->assertSame(
            "\x1b]7577;pid=74877:time=1795543200:clear=1:mac=c30603369f98fef581a4098be889175b0c74f0641e49f8b25f4326cb38f97c93\x1b\\",
            ProgramResume::formatClear(self::TOKEN, self::PID, self::TIME),
        );
    }

    public function testTakeTokenReturnsItAndRemovesItFromTheEnvironment(): void
    {
        putenv('OSC7577_TOKEN=abc');

        $this->assertSame('abc', ProgramResume::takeToken());
        $this->assertFalse(getenv('OSC7577_TOKEN'));
    }

    public function testAMissingOrEmptyTokenIsNoSupport(): void
    {
        putenv('OSC7577_TOKEN=');

        $this->assertNull(ProgramResume::takeToken());
        $this->assertFalse(getenv('OSC7577_TOKEN'));
        $this->assertNull(ProgramResume::takeToken());
    }
}
