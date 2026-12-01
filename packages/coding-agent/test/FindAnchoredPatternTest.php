<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use Pig\CodingAgent\Tools\ExternalTool;
use Pig\CodingAgent\Tools\FindOperations;
use Pig\CodingAgent\Tools\FindTool;
use Pig\CodingAgent\Tools\RunsElsewhere;

/**
 * Upstream #12116 (issue #12066): `find` path patterns are anchored at the search path.
 *
 * fd matches a `--full-path` glob against the absolute path, and `find` put `**\/` in front of a
 * path pattern, so with the project in `.../src/app`, `src/**\/*.ts` found every `.ts` file in it
 * through the `src` above. The first tests read the command `find` builds, so they run without fd;
 * the rest are upstream's regression test and need fd.
 */
final class FindAnchoredPatternTest extends ToolTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // Nothing here may reach GitHub: a test that downloads is a test that fails for
        // reasons unrelated to the code.
        putenv('PIG_OFFLINE=1');
        ExternalTool::forget();
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv('PIG_OFFLINE');
        ExternalTool::forget();
        parent::tearDown();
    }

    /**
     * The fd command `find` would run for $pattern searching $root, and nothing run.
     *
     * @return list<string>
     */
    private static function argv(string $root, string $pattern): array
    {
        $operations = new class implements FindOperations, RunsElsewhere {
            /** @var list<string> */
            public array $argv = [];

            public function exists(string $absolutePath): bool
            {
                return !str_ends_with($absolutePath, '/.git');
            }

            public function glob(string $pattern, string $cwd, array $ignore, int $limit): array
            {
                throw new \LogicException('fd is run elsewhere, glob() is not asked');
            }

            public function elsewhere(array $argv, ?string $cwd): array
            {
                $this->argv = $argv;

                return [['true'], null];
            }
        };

        (new FindTool($root, $operations))->execute('call-1', ['pattern' => $pattern]);

        return $operations->argv;
    }

    /** @param list<string> $argv */
    private static function patternOf(array $argv): string
    {
        return $argv[count($argv) - 2];
    }

    public function testAPathPatternIsPutAfterTheSearchPathAndNotAfterAnyDirectory(): void
    {
        $argv = self::argv('/tmp/src/app', 'src/**/*.ts');

        $this->assertSame('/tmp/src/app/src/**/*.ts', self::patternOf($argv));
        $this->assertContains('--full-path', $argv);
        $this->assertSame('/tmp/src/app/**/src/*.ts', self::patternOf(self::argv('/tmp/src/app', '**/src/*.ts')), 'a leading **/ still finds any src');
        $this->assertSame('/tmp/src/app/src/*.ts', self::patternOf(self::argv('/tmp/src/app', './src/*.ts')));
    }

    public function testNameAndAbsolutePatternsAreGivenAsWritten(): void
    {
        $name = self::argv('/tmp/src/app', '*.ts');
        $this->assertSame('*.ts', self::patternOf($name));
        $this->assertNotContains('--full-path', $name);
        $this->assertNotContains('--ignore-case', $name, "fd's own smart case for a name");

        $absolute = self::argv('/tmp/src/app', '/tmp/src/app/lib/*.ts');
        $this->assertSame('/tmp/src/app/lib/*.ts', self::patternOf($absolute));
        $this->assertNotContains('--ignore-case', $absolute);
    }

    public function testGlobCharactersInTheSearchPathAreLiteral(): void
    {
        $this->assertSame('/tmp/w\*\?\[1\]\{x,y\}\\\\z/src/src/*.ts', self::patternOf(self::argv('/tmp/w*?[1]{x,y}\z/src', 'src/*.ts')));
    }

    public function testCaseIsDecidedByThePatternAndNotByTheSearchPath(): void
    {
        // fd's smart case would see the `U` in the search path and match case-sensitively.
        $this->assertContains('--ignore-case', self::argv('/tmp/Upper', 'src/a.ts'));
        $this->assertNotContains('--ignore-case', self::argv('/tmp/Upper', 'src/B.ts'));
    }

    // ---- with fd: upstream's 12066-find-ancestor-glob.test.ts ------------------------------

    private function needsFd(): void
    {
        if (!ExternalTool::has('fd')) {
            $this->markTestSkipped('fd is not installed');
        }
    }

    private function project(string $root): void
    {
        foreach (['src/a.ts', 'lib/b.ts', 'test/c.ts', 'pkg/src/d.ts'] as $name) {
            $this->file("{$root}/{$name}");
        }
    }

    /** @return list<string> */
    private function find(string $root, string $pattern): array
    {
        $text = $this->textOf($this->execute(new FindTool($this->cwd . '/' . $root), ['pattern' => $pattern]));

        if ($text === 'No files found matching pattern') {
            return [];
        }

        $found = explode("\n", $text);
        sort($found);

        return $found;
    }

    public function testDoesNotMatchThroughAnAncestorWithTheSameName(): void
    {
        $this->needsFd();
        $this->project('src/app');

        $this->assertSame(['src/a.ts'], $this->find('src/app', 'src/**/*.ts'));
        $this->assertSame([], $this->find('src/app', 'app/**/*.ts'));
    }

    public function testPathPatternsAreAnchoredAndALeadingDoubleStarMatchesAtAnyDepth(): void
    {
        $this->needsFd();
        $this->project('src/app');

        $this->assertSame(['src/a.ts'], $this->find('src/app', 'src/*.ts'));
        $this->assertSame(['src/a.ts'], $this->find('src/app', './src/*.ts'));
        $this->assertSame(['pkg/src/d.ts'], $this->find('src/app', 'pkg/src/*.ts'));
        $this->assertSame(['pkg/src/d.ts', 'src/a.ts'], $this->find('src/app', '**/src/*.ts'));
        $this->assertSame(['pkg/src/d.ts', 'src/a.ts'], $this->find('src/app', '**/src/**/*.ts'));
        // Name and absolute patterns are unchanged.
        $this->assertSame(['lib/b.ts', 'pkg/src/d.ts', 'src/a.ts', 'test/c.ts'], $this->find('src/app', '*.ts'));
        $this->assertSame(['lib/b.ts'], $this->find('src/app', "{$this->cwd}/src/app/lib/*.ts"));
    }

    public function testGlobCharactersInTheSearchPathAreLiteralToFd(): void
    {
        $this->needsFd();
        $this->project('w*?[1]{x,y}/src');

        $this->assertSame(['src/a.ts'], $this->find('w*?[1]{x,y}/src', 'src/*.ts'));
    }

    public function testSmartCaseHoldsUnderAnUpperCaseSearchPath(): void
    {
        $this->needsFd();
        $this->file('Upper/src/A.ts');
        $this->file('Upper/src/b.ts');

        $this->assertSame(['src/A.ts'], $this->find('Upper', 'src/a.ts'));
        $this->assertSame([], $this->find('Upper', 'src/B.ts'));
    }

    public function testWorksThroughASymlinkedSearchPath(): void
    {
        $this->needsFd();
        $this->project('src/app');
        symlink($this->cwd . '/src/app', $this->cwd . '/src/link');

        $this->assertSame(['src/a.ts'], $this->find('src/link', 'src/**/*.ts'));
    }
}
