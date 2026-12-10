<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Utils\Oauth\OauthProvider;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\Cli\SignIn;

/**
 * `pig-ai`, the second entry point.
 *
 * The file exists because the first version of this was inline in `bin/pig-ai` and had a closure
 * that captured nothing — so the moment Anthropic's flow asked for the pasted code, it called
 * null. A script ending in `exit()` cannot be reached twice by a test; this can.
 */
final class SignInTest extends TestCase
{
    /** @var list<string> */
    private array $said = [];

    /** @var list<string> */
    private array $warned = [];

    /** @var list<string> */
    private array $asked = [];

    /** @var list<?string> */
    private array $answers = [];

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
        $this->said = [];
        $this->warned = [];
        $this->asked = [];
        $this->answers = [];
    }

    /** @param list<string> $arguments */
    private function signIn(array $arguments, ?Auth $auth = null): int
    {
        $signIn = new SignIn(
            $auth ?? Auth::inMemory(),
            function (string $question): ?string {
                $this->asked[] = $question;

                return array_shift($this->answers);
            },
            function (string $line): void {
                $this->said[] = $line;
            },
            function (string $line): void {
                $this->warned[] = $line;
            },
        );

        // A fiber, as `bin/pig-ai` does: two of the four flows park one.
        return (int) Async::run(static fn (): int => $signIn->run($arguments));
    }

    private function said(): string
    {
        return implode("\n", $this->said);
    }

    // ---- the commands ---------------------------------------------------------------------

    public function testNoArgumentsIsTheUsage(): void
    {
        $this->assertSame(0, $this->signIn([]));
        $this->assertStringContainsString('pig-ai login <provider>', $this->said());
    }

    public function testHelpInAllThreeSpellings(): void
    {
        foreach (['help', '--help', '-h'] as $spelling) {
            $this->said = [];

            $this->assertSame(0, $this->signIn([$spelling]), $spelling);
            $this->assertStringContainsString('pig-ai list', $this->said(), $spelling);
        }
    }

    public function testTheUsageSaysWhereTheTokenGoes(): void
    {
        $this->signIn(['help']);

        // Which is the one thing somebody reading this on a fresh machine needs, and the one
        // place this differs from upstream — whose own writes `auth.json` into the current
        // directory.
        $this->assertStringContainsString('~/.pi/agent/auth.json', $this->said());
        $this->assertStringContainsString('~/.pig/agent/auth.json', $this->said());
    }

    public function testListNamesEveryProviderByIdAndLabel(): void
    {
        $this->assertSame(0, $this->signIn(['list']));

        $listed = $this->said();

        // Every sign-in pig can finish: the Google AI Ultra plan's needs a client (`available()`).
        foreach (array_filter(OauthProvider::cases(), static fn (OauthProvider $p): bool => $p->available()) as $provider) {
            $this->assertStringContainsString($provider->value, $listed, $provider->value);
            $this->assertStringContainsString($provider->label(), $listed, $provider->label());
        }
    }

    public function testACommandThatIsNotOneIsNamedAndFails(): void
    {
        $this->assertSame(1, $this->signIn(['frobnicate']));
        $this->assertStringContainsString("No command called 'frobnicate'", implode("\n", $this->warned));
    }

    // ---- choosing a provider ---------------------------------------------------------------

    public function testAProviderThatIsNotOneIsNamedAndFails(): void
    {
        $this->assertSame(1, $this->signIn(['login', 'nonsense']));
        $this->assertStringContainsString("No provider called 'nonsense'", implode("\n", $this->warned));
        $this->assertSame([], $this->asked, 'and nothing was asked');
    }

    public function testLoginWithNoProviderOffersANumberedList(): void
    {
        $this->answers = ['2'];

        $this->signIn(['login']);

        $this->assertStringContainsString('1. Anthropic (Claude Pro/Max)', $this->said());
        // Five built in — Antigravity is an extension's row, `pig-ai` loads no extensions, and
        // upstream's Radius is not here (`docs/dev/decisions.md`, "No pi services").
        $this->assertStringContainsString('2. GitHub Copilot', $this->said());
        $this->assertStringContainsString('3. OpenAI (ChatGPT Plus/Pro)', $this->said());
        $this->assertStringContainsString('4. OpenAI (ChatGPT subscription)', $this->said());
        $this->assertStringContainsString('5. Kimi Code (subscription)', $this->said());
        $this->assertStringNotContainsString('Radius', $this->said());
        $this->assertStringNotContainsString('Antigravity', $this->said());
        $this->assertStringContainsString('(1-5)', $this->asked[0], 'the numbered one comes first');

        // Two is Copilot, and reaching its own first question — which is what the second entry in
        // `asked` is — proves the number resolved to a flow rather than to a label.
        $this->assertStringContainsString('Signing in to GitHub Copilot', $this->said());
        $this->assertCount(2, $this->asked, 'and then the flow asked something of its own');
    }

    public function testANumberThatIsNotOnTheListSaysBothWaysWork(): void
    {
        $this->answers = ['9'];

        $this->assertSame(1, $this->signIn(['login']));
        $this->assertStringContainsString('pig-ai login <provider>', implode("\n", $this->warned));
    }

    public function testEndOfInputAtTheChoiceIsNotASignIn(): void
    {
        // A pipe that closed, which is what happens to a `pig-ai login` in a script.
        $this->answers = [null];

        $this->assertSame(1, $this->signIn(['login']));
        $this->assertSame([], array_filter($this->said, static fn (string $l): bool => str_contains($l, 'Signed in')));
    }

    // ---- the flow -------------------------------------------------------------------------

    public function testAnthropicAsksWhichWayInAndThenShowsAUrlAndAsksForThePaste(): void
    {
        // The bug this file was written for: the `$onPrompt` closure captured nothing, so the
        // first flow to ask a question called null. Escaping the paste box reaches it. The
        // method question comes first (pi 1.0): `2` is the copy-code way, the one with a paste.
        $this->answers = ['2', ''];

        $this->assertSame(1, $this->signIn(['login', 'anthropic']));

        $this->assertStringContainsString('Select Anthropic login method', $this->said());
        $this->assertStringContainsString('Open this in your browser:', $this->said());
        $this->assertStringContainsString('claude.ai/oauth/authorize', $this->said());
        $this->assertCount(2, $this->asked);
        $this->assertStringContainsString('code#state', $this->asked[1]);
        $this->assertStringContainsString('Nothing was signed in.', implode("\n", $this->warned));
    }

    public function testEscapingAnthropicsMethodQuestionSendsNobodyAnywhere(): void
    {
        $this->answers = [null];

        $this->assertSame(1, $this->signIn(['login', 'anthropic']));

        $this->assertStringNotContainsString('Open this in your browser:', $this->said());
        $this->assertStringContainsString('Nothing was signed in.', implode("\n", $this->warned));
    }

    public function testCopilotIsAskedWhichGitHubFirst(): void
    {
        // Escaped at the domain question, before any request is made — which is what makes this
        // testable without a server.
        $this->answers = [null];

        $this->assertSame(1, $this->signIn(['login', 'github-copilot']));
        $this->assertNotSame([], $this->asked);
        $this->assertStringContainsString('Nothing was signed in.', implode("\n", $this->warned));
    }

    public function testAProviderNoExtensionBroughtIsNotOne(): void
    {
        // `pig-ai login antigravity` with no extension loaded: the name means nothing here, and
        // saying so beats a flow that half-starts.
        $this->assertSame(1, $this->signIn(['login', 'antigravity']));

        $this->assertStringContainsString("No provider called 'antigravity'", implode("\n", $this->warned));
        $this->assertSame([], $this->asked, 'refused before anybody was sent anywhere');
    }
}
