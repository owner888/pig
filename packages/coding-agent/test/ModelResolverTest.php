<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\Agent\ThinkingLevel;
use Pig\Ai\Models;
use Pig\CodingAgent\ModelResolver;
use Pig\Test\ProbeModels;

/**
 * Turning what someone typed into a model.
 *
 * **Against models this test owns, not against the catalogue.** Every case here used to name a
 * live id — `sonnet` resolves to `claude-sonnet-4-5`, `opus-4-1` resolves at all, Copilot resells
 * `gpt-5` — and the first regeneration of the registry from models.dev turned eleven of them red
 * with nothing wrong in the resolver: Anthropic had shipped a `claude-sonnet-5`, retired Opus 4.1,
 * and Copilot's catalogue had moved on. None of that is a fact about `ModelResolver`. The rules
 * are — an alias beats the dated build behind it, a bare id means the direct provider, a colon
 * sets the level — so `Pig\Test\ProbeModels` supplies a family to test them on and the rules stop
 * having an expiry date.
 *
 * What stays on the real table is the one thing that is about the real table: that a pattern
 * matching nothing is a warning and not a guess.
 */
final class ModelResolverTest extends TestCase
{
    use ProbeModels;

    #[\Override]
    protected function setUp(): void
    {
        self::registerProbeModels();
    }

    #[\Override]
    protected function tearDown(): void
    {
        // `Models::register()` is static, so a registration that outlives its test is a model
        // the next one can see.
        Models::forgetRegistered();
    }

    public function testAnExactIdIsTakenAsItIs(): void
    {
        $this->assertSame('zzp-alpha-20250101', ModelResolver::parse('zzp-alpha-20250101')?->model->id);
    }

    public function testCaseDoesNotMatter(): void
    {
        $this->assertSame('zzp-alpha', ModelResolver::parse('ZZP-ALPHA')?->model->id);
    }

    public function testAPartOfTheNameIsEnough(): void
    {
        // Otherwise `--model` is a list of ids nobody remembers.
        $this->assertSame('zzp-alpha', ModelResolver::parse('alpha')?->model->id);
        $this->assertSame('zzp-plain', ModelResolver::parse('plain')?->model->id);
    }

    public function testTheAliasWinsOverTheDatedBuildsBehindIt(): void
    {
        // Someone who types the family name wants the current one, not whichever dated build
        // happens to sort first.
        $this->assertSame('zzp-alpha', ModelResolver::parse('zzp-alpha')?->model->id);
    }

    public function testWithNoAliasTheNewestDatedBuildWins(): void
    {
        // Nothing but dated builds matches this one, so the newest is the answer.
        $this->assertSame('zzp-beta-20250101', ModelResolver::parse('zzp-beta')?->model->id);
    }

    public function testTheDisplayNameMatchesToo(): void
    {
        $this->assertSame('zzp-alpha', ModelResolver::parse('Probe Alpha')?->model->id);
    }

    public function testProviderSlashIdIsUnderstood(): void
    {
        $this->assertSame('zzp-plain', ModelResolver::parse('anthropic/zzp-plain')?->model->id);
    }

    public function testAProviderIdWithASlashInItIsNamedWhole(): void
    {
        // Upstream #11394: a provider named after its URL, `llama=http://host:10800`, split at the
        // first slash became a provider `llama=http:`, and `--model` said not found. The longest
        // known id wins, so the plain `llama` beside it does not take the reference either.
        \Pig\Ai\Models::register([
            self::probe('llama', 'zzp-local', 'Probe Local'),
            self::probe('llama=http://host:10800', 'zzp-local', 'Probe Local (URL)'),
        ]);

        $choice = ModelResolver::parse('llama=http://host:10800/zzp-local');
        $this->assertSame('llama=http://host:10800', $choice?->model->provider);
        $this->assertSame('zzp-local', $choice?->model->id);

        $thinking = ModelResolver::parse('llama=http://host:10800/zzp-local:high');
        $this->assertSame('llama=http://host:10800', $thinking?->model->provider);
        $this->assertSame(ThinkingLevel::High, $thinking?->thinking);

        $this->assertSame('llama', ModelResolver::parse('llama/zzp-local')?->model->provider);
    }

    public function testNothingMatchingIsNullRatherThanAGuess(): void
    {
        // Falling back to "something close enough" would spend the person's money on a
        // model they did not ask for.
        $this->assertNull(ModelResolver::parse('no-such-model-anywhere'));
        $this->assertNull(ModelResolver::parse(''));
    }

    // ---- the thinking suffix ------------------------------------------------------------

    public function testAColonSetsTheThinkingLevelInTheSameBreath(): void
    {
        $choice = ModelResolver::parse('zzp-alpha:high');

        $this->assertSame('zzp-alpha', $choice?->model->id);
        $this->assertSame(ThinkingLevel::High, $choice?->thinking);
        $this->assertNull($choice?->warning);
    }

    public function testWithNoSuffixThinkingIsOff(): void
    {
        $this->assertSame(ThinkingLevel::Off, ModelResolver::parse('zzp-alpha')?->thinking);
    }

    public function testASuffixThatIsNotALevelIsSaidRatherThanGuessedAt(): void
    {
        $choice = ModelResolver::parse('zzp-alpha:hard');

        $this->assertSame('zzp-alpha', $choice?->model->id);
        $this->assertSame(ThinkingLevel::Off, $choice?->thinking);
        $this->assertStringContainsString('No thinking level called "hard"', (string) $choice?->warning);
    }

    public function testAnIdIsTriedWholeBeforeItIsSplitOnAColon(): void
    {
        // OpenRouter ids carry their own colons — `model:exacto` — so splitting first
        // would break every one of them the day that provider arrives.
        $choice = ModelResolver::parse('zzp-alpha-20250101');

        $this->assertSame('zzp-alpha-20250101', $choice?->model->id);
        $this->assertSame(ThinkingLevel::Off, $choice?->thinking);
    }

    public function testASuffixOnSomethingThatMatchesNothingIsStillNothing(): void
    {
        $this->assertNull(ModelResolver::parse('no-such-model-anywhere:high'));
    }

    // ---- an id two providers claim ------------------------------------------------------

    public function testABareIdMeansTheDirectProviderNotTheReseller(): void
    {
        // A reseller serves other companies' models under their own names, so a bare id had one
        // answer and now has two. The rule is `Models::RESOLD` and it lives in one place for
        // both readers.
        $this->assertSame('openai', ModelResolver::parse('zzp-shared')?->model->provider);
    }

    public function testTheResellerIsReachedByNamingIt(): void
    {
        $choice = ModelResolver::parse('github-copilot/zzp-shared');

        $this->assertSame('github-copilot', $choice?->model->provider);
        $this->assertSame('zzp-shared', $choice?->model->id);
    }

    public function testNamingTheResellerStillTakesAThinkingLevel(): void
    {
        $choice = ModelResolver::parse('github-copilot/zzp-shared:high');

        $this->assertSame('github-copilot', $choice?->model->provider);
        $this->assertSame(ThinkingLevel::High, $choice?->thinking);
    }

    public function testAnIdOnlyTheResellerHasStillResolves(): void
    {
        // A resold id is never the first answer, but it is still an answer.
        $this->assertSame('github-copilot', ModelResolver::parse('zzp-only')?->model->provider);
    }

    public function testASubstringMatchingBothPrefersTheDirectProvider(): void
    {
        // `shared` is in both providers' ids. The one an API key reaches wins.
        $this->assertSame('openai', ModelResolver::parse('shared')?->model->provider);
    }

    // ---- the next one along -------------------------------------------------------------

    public function testTheNextOneAlongWrapsRoundAtTheEnd(): void
    {
        [$one, $two, $three] = self::probeThree();
        $list = [$one, $two, $three];

        $this->assertSame($two, ModelResolver::next($list, $one));
        $this->assertSame($three, ModelResolver::next($list, $two));
        $this->assertSame($one, ModelResolver::next($list, $three), 'round the end');
    }

    public function testBackwardsWrapsRoundAtTheStart(): void
    {
        [$one, $two, $three] = self::probeThree();
        $list = [$one, $two, $three];

        $this->assertSame($one, ModelResolver::next($list, $two, backward: true));
        $this->assertSame($three, ModelResolver::next($list, $one, backward: true), 'round the start');
    }

    public function testOneModelHasNowhereToGoAndNeitherHasNone(): void
    {
        [$one] = self::probeThree();

        // Which is a real state, not a guard against nothing: a machine with one provider key.
        $this->assertNull(ModelResolver::next([$one], $one));
        $this->assertNull(ModelResolver::next([], null));
    }

    public function testAModelThatIsNotOnTheListGoesToTheFirstForwardAndTheLastBackward(): void
    {
        [$one, $two, $three] = self::probeThree();

        // Upstream #11832. `--model` pinned to a provider whose key has since gone, or a model
        // outside the scope, is how somebody gets here. It used to count as being at position 0,
        // so ctrl+p skipped the first model on the list.
        $this->assertSame($two, ModelResolver::next([$two, $three], $one));
        $this->assertSame($three, ModelResolver::next([$two, $three], $one, backward: true));
    }

    public function testAScopeOfOneSelectsItsModelFromOutsideIt(): void
    {
        [$one, $two] = self::probeThree();

        // It said "Only one model in the scope" and kept the model outside it.
        $this->assertSame($two, ModelResolver::next([$two], $one));
        $this->assertSame($two, ModelResolver::next([$two], null, backward: true));
        $this->assertNull(ModelResolver::next([$two], $two), 'and once it is current, there is nowhere to go');
    }

    // ---- the scope `--models` sets ----------------------------------------------------------

    public function testEachPatternResolvesTheWayModelWouldAndTheOrderIsKept(): void
    {
        [$scope, $warnings] = ModelResolver::scope(['plain', 'zzp-beta'], Models::all());

        $this->assertSame([], $warnings);
        $this->assertSame(['zzp-plain', 'zzp-beta-20250101'], array_map(
            static fn (object $choice): string => $choice->model->id,
            $scope,
        ));
    }

    public function testAGlobTakesEveryModelItMatches(): void
    {
        [$scope, $warnings] = ModelResolver::scope(['anthropic/zzp-alpha*'], Models::all());

        $this->assertSame([], $warnings);
        $this->assertGreaterThan(1, count($scope));

        foreach ($scope as $choice) {
            $this->assertSame('anthropic', $choice->model->provider);
            $this->assertStringStartsWith('zzp-alpha', $choice->model->id);
        }
    }

    public function testAGlobMatchesTheBareIdAsWellAsProviderSlashId(): void
    {
        // So `*alpha*` works without anybody having to write `anthropic/*alpha*`, which is
        // `minimatch`'s two attempts upstream.
        [$scope] = ModelResolver::scope(['*zzp-plain*'], Models::all());

        $this->assertNotSame([], $scope);
        $this->assertContains('zzp-plain', array_map(
            static fn (object $choice): string => $choice->model->id,
            $scope,
        ));
    }

    public function testAThinkingLevelOnAGlobReachesEveryModelItMatched(): void
    {
        [$scope] = ModelResolver::scope(['anthropic/zzp-alpha*:high'], Models::all());

        $this->assertNotSame([], $scope);

        foreach ($scope as $choice) {
            $this->assertSame(ThinkingLevel::High, $choice->thinking);
        }
    }

    public function testASuffixThatIsNoLevelStaysPartOfTheGlob(): void
    {
        // An id can hold a colon — OpenRouter's `:exacto` — so a suffix is only stripped when it
        // is a level. `zzp-*:nonsense` is therefore a pattern matching nothing, not a pattern
        // for `zzp-*` with a bad level tacked on.
        [$scope, $warnings] = ModelResolver::scope(['anthropic/zzp-*:nonsense'], Models::all());

        $this->assertSame([], $scope);
        $this->assertSame(['No models match pattern "anthropic/zzp-*:nonsense"'], $warnings);
    }

    public function testTheSameModelReachedTwoWaysIsInTheScopeOnce(): void
    {
        [$scope] = ModelResolver::scope(['zzp-plain', 'anthropic/zzp-plain'], Models::all());

        $this->assertCount(1, $scope);
    }

    public function testOneTypoCostsItsOwnPatternAndNotTheRest(): void
    {
        [$scope, $warnings] = ModelResolver::scope(['plain', 'no-such-model-anywhere'], Models::all());

        // A session is still worth having: the other pattern is a scope, and the warning names
        // the one that found nothing.
        $this->assertCount(1, $scope);
        $this->assertSame('zzp-plain', $scope[0]->model->id);
        $this->assertSame(['No models match pattern "no-such-model-anywhere"'], $warnings);
    }

    // ---- one provider selection policy (upstream #10160) ----------------------------------

    public function testCredentialsChooseBetweenProvidersOfferingTheSameId(): void
    {
        [$choice] = ModelResolver::cli(null, 'zzp-shared', null, false, Models::all(), static fn (string $provider): bool => $provider === 'github-copilot');

        $this->assertSame('github-copilot', $choice?->model->provider, 'the only one with a key, reseller or not');
    }

    public function testWithNoCredentialsToDecideTheResoldRuleStillDoes(): void
    {
        [$choice, $error] = ModelResolver::cli(null, 'zzp-shared', null, false, Models::all(), static fn (): bool => false);

        $this->assertNull($error);
        $this->assertSame('openai', $choice?->model->provider);
    }

    public function testATieNothingBreaksIsReportedRatherThanDecidedByCatalogOrder(): void
    {
        $models = [self::model('alpha', 'same'), self::model('beta', 'same')];

        [$choice, $error] = ModelResolver::cli(null, 'same', null, false, $models, static fn (): bool => false);
        $this->assertNull($choice);
        $this->assertSame('Model "same" is ambiguous across providers: alpha/same, beta/same. No matching provider is authenticated. Use --provider or provider/model.', $error);

        [, $error] = ModelResolver::cli(null, 'same', null, false, $models, static fn (): bool => true);
        $this->assertStringContainsString('More than one matching provider is authenticated.', (string) $error);

        // "An inline key goes to whichever provider is selected, so stored credentials must not choose it"
        [, $error] = ModelResolver::cli(null, 'same', null, true, $models, static fn (string $provider): bool => $provider === 'alpha');
        $this->assertStringContainsString('--api-key does not choose a provider.', (string) $error);

        [$choice] = ModelResolver::cli('beta', 'same', null, false, $models, static fn (): bool => false);
        $this->assertSame('beta', $choice?->model->provider, '--provider settles it');
    }

    public function testAProviderPrefixIsAHintAGatewaysRawIdCanAnswer(): void
    {
        // Upstream's `selectReference()`: `alpha/glm` is alpha's `glm`, or a gateway's raw id `alpha/glm`.
        $models = [self::model('alpha', 'glm'), self::model('gw', 'alpha/glm')];

        $this->assertSame('alpha', ModelResolver::reference('alpha/glm', $models, static fn (string $p): bool => $p === 'alpha')->model?->provider);
        $this->assertSame('gw', ModelResolver::reference('alpha/glm', $models, static fn (string $p): bool => $p === 'gw')->model?->provider);
        $this->assertSame('alpha', ModelResolver::reference('alpha/glm', $models, static fn (): bool => false)->model?->provider, 'so --api-key can set alpha up');
    }

    public function testAnIdTheNamedProviderDoesNotListIsACustomModelIdOnIt(): void
    {
        [$choice, $error] = ModelResolver::cli(null, 'alpha/brand-new:high', null, false, [self::model('alpha', 'glm')], static fn (): bool => true);

        $this->assertNull($error);
        $this->assertSame('brand-new', $choice?->model->id);
        $this->assertSame('alpha', $choice?->model->provider);
        $this->assertTrue($choice?->model->reasoning, 'a level was asked for');
        $this->assertSame(ThinkingLevel::High, $choice?->thinking);
        $this->assertSame('Model "brand-new" not found for provider "alpha". Using custom model id.', $choice?->warning);

        [$choice] = ModelResolver::cli(null, 'alpha/brand-new:high', ThinkingLevel::Low, false, [self::model('alpha', 'glm')], static fn (): bool => true);
        $this->assertSame('brand-new:high', $choice?->model->id, 'with --thinking the suffix stays part of the id');

        [$choice, $error] = ModelResolver::cli(null, 'nowhere-at-all', null, false, [self::model('alpha', 'glm')], static fn (): bool => true);
        $this->assertNull($choice);
        $this->assertSame('Model "nowhere-at-all" not found. Use --list-models to see available models.', $error);
    }

    public function testAScopePatternSeveralProvidersOfferAddsEachWithAWarning(): void
    {
        [$scope, $warnings] = ModelResolver::scope(['same'], [self::model('beta', 'same'), self::model('alpha', 'same')]);

        $this->assertSame(['beta', 'alpha'], array_map(static fn ($choice): string => $choice->model->provider, $scope));
        $this->assertSame(['Pattern "same" matches several providers: alpha, beta. Use provider/id to choose one.'], $warnings);
    }

    public function testAnIdWithBracketsIsNotAGlob(): void
    {
        [$scope, $warnings] = ModelResolver::scope(['model[1m]'], [self::model('alpha', 'model[1m]'), self::model('alpha', 'model1')]);

        $this->assertSame(['model[1m]'], array_map(static fn ($choice): string => $choice->model->id, $scope));
        $this->assertSame([], $warnings);
    }

    /** Upstream's "openai defaults track current models" (e56d35ce). */
    public function testOpenAisDefaultModelIsGpt62SolAndIsInTheCatalogue(): void
    {
        $this->assertSame('gpt-6.2-sol', ModelResolver::DEFAULT_MODEL_PER_PROVIDER['openai']);
        $this->assertSame('gpt-6.2-sol', ModelResolver::DEFAULT_MODEL_PER_PROVIDER['azure']);
        $this->assertSame('gpt-6.2-sol', ModelResolver::DEFAULT_MODEL_PER_PROVIDER['openai-codex']);
        $this->assertNotNull(Models::find('openai', ModelResolver::DEFAULT_MODEL_PER_PROVIDER['openai']));
    }

    /** Upstream's "built-in chat providers have defaults in their generated catalogs" (#12449, #12552, #11800). */
    public function testEveryProvidersDefaultIsInTheCatalogue(): void
    {
        foreach (Models::providers() as $provider) {
            $default = ModelResolver::DEFAULT_MODEL_PER_PROVIDER[$provider] ?? null;
            $this->assertNotNull($default, "{$provider} has no default");
            $this->assertNotNull(Models::find($provider, $default), "{$provider} default {$default} should exist in its catalogue");
        }
    }

    /**
     * `hiddenModels` names only what goes: a glob against `provider/id` or the bare id, any case,
     * and a plain name only that model — `gpt-6` is not `gpt-6.1`.
     */
    public function testHiddenModelsLeaveEveryOtherModelInTheList(): void
    {
        $models = [
            self::model('openai', 'gpt-4.1'),
            self::model('openai', 'gpt-5.4'),
            self::model('openai', 'o3'),
            self::model('openai', 'gpt-6'),
            self::model('openai', 'gpt-6.1'),
            self::model('opencode-go', 'gpt-5.4'),
            self::model('anthropic', 'claude-opus-5'),
        ];
        $ids = static fn (array $list): array => array_map(static fn ($m): string => "{$m->provider}/{$m->id}", $list);

        $this->assertSame($models, ModelResolver::visible($models, []));
        $this->assertSame(
            ['openai/gpt-6', 'openai/gpt-6.1', 'opencode-go/gpt-5.4', 'anthropic/claude-opus-5'],
            $ids(ModelResolver::visible($models, ['OpenAI/GPT-[1-5]*', 'openai/o*'])),
        );
        $this->assertSame(
            ['openai/gpt-4.1', 'openai/o3', 'openai/gpt-6', 'openai/gpt-6.1', 'anthropic/claude-opus-5'],
            $ids(ModelResolver::visible($models, ['gpt-5.4'])),
            'a bare id is every provider\'s',
        );
        $this->assertSame(['openai/gpt-6.1'], array_values(array_diff($ids($models), $ids(ModelResolver::visible($models, ['openai/gpt-6.1'])))));
    }

    private static function model(string $provider, string $id): \Pig\Ai\Model
    {
        return new \Pig\Ai\Model($id, $id, \Pig\Ai\Api::OpenAiCompletions, $provider, 'http://127.0.0.1:1', 100_000, 8_000);
    }
}
