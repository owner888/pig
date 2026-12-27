<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pig\Agent\ThinkingLevel;
use Pig\Agent\QueueMode;
use Pig\CodingAgent\Settings;
use Pig\Tui\Images\ImageProtocol;

/** What someone chose last time, and what the project insists on. */
final class SettingsTest extends TestCase
{
    private string $root;

    private string $home;

    private string $cwd;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/pig-settings-' . bin2hex(random_bytes(4));
        $this->home = $this->root . '/home/.pig';
        $this->cwd = $this->root . '/project';
        mkdir($this->cwd . '/.pig', 0o755, true);
        mkdir($this->home, 0o755, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::remove($this->root);
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::remove($path . '/' . $entry);
                }
            }

            rmdir($path);

            return;
        }

        if (file_exists($path)) {
            unlink($path);
        }
    }

    /** @param array<string, mixed> $settings */
    private function writeGlobal(array $settings): void
    {
        file_put_contents($this->home . '/settings.json', (string) json_encode($settings));
    }

    /** @param array<string, mixed> $settings */
    private function writeProject(array $settings): void
    {
        file_put_contents($this->cwd . '/.pig/settings.json', (string) json_encode($settings));
    }

    private function load(): Settings
    {
        return Settings::load($this->cwd, $this->home);
    }

    public function testTheDeviceIdIsMadeOnceInThePersonsFileAndNeverTakenFromTheProject(): void
    {
        // Upstream's `getOrCreateDeviceId()`: a committed project file cannot give every clone one id.
        $this->writeProject(['deviceId' => '00000000-0000-4000-8000-000000000000']);
        $id = $this->load()->getOrCreateDeviceId();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id);
        $this->assertSame($id, json_decode((string) file_get_contents($this->home . '/settings.json'), true)['deviceId']);
        $this->assertSame($id, $this->load()->getOrCreateDeviceId(), 'the same id on every later call');
    }

    // ---- reading ------------------------------------------------------------------------

    public function testNoFilesAnywhereIsNotAProblem(): void
    {
        $settings = $this->load();

        $this->assertSame([], $settings->problems());
        $this->assertNull($settings->theme());
        $this->assertNull($settings->defaultModel());
    }

    public function testWhatWasSavedIsWhatComesBack(): void
    {
        $this->writeGlobal(['theme' => 'light', 'defaultModel' => 'claude-haiku-4-5']);

        $settings = $this->load();

        $this->assertSame('light', $settings->theme());
        $this->assertSame('claude-haiku-4-5', $settings->defaultModel());
    }

    public function testSnapshotPreservesBothScopesButHasNoPersistentPaths(): void
    {
        $global = ['theme' => 'light', 'packages' => ['global-package'], 'extensionOptions' => ['x' => 1]];
        $project = ['theme' => 'dark', 'packages' => ['project-package'], 'extensionOptions' => ['y' => 2]];
        $this->writeGlobal($global);
        $this->writeProject($project);
        $settings = $this->load();
        $snapshot = $settings->snapshot();
        $this->assertNotSame($settings, $snapshot);
        $this->assertSame('dark', $snapshot->theme());
        $this->assertSame(['x' => 1, 'y' => 2], $snapshot->get('extensionOptions'));
        $this->assertSame($settings->packages('user'), $snapshot->packages('user'));
        $this->assertSame($settings->packages('project'), $snapshot->packages('project'));
        $snapshot->set('extensionOptions.x', 9);
        $snapshot->setPackages(['changed'], 'project');
        $this->assertSame(1, $settings->get('extensionOptions.x'));
        $this->assertSame(9, $snapshot->get('extensionOptions.x'));
        $this->assertSame($global, json_decode(file_get_contents($this->home . '/settings.json'), true));
        $this->assertSame($project, json_decode(file_get_contents($this->cwd . '/.pig/settings.json'), true));
        $settings->set('extensionOptions.x', 3);
        $this->assertSame(9, $snapshot->get('extensionOptions.x'));
        $this->assertSame(3, $settings->snapshot()->get('extensionOptions.x'));
    }

    public function testSnapshotDoesNotShareNestedReferencesWithAnInMemoryCaller(): void
    {
        $value = 7;
        $settings = Settings::inMemory(['fixture' => ['value' => &$value]]);
        $snapshot = $settings->snapshot();
        $value = 8;
        $this->assertSame(7, $snapshot->get('fixture.value'));
        $snapshot->set('fixture.value', 9);
        $this->assertSame(8, $value);
    }

    public function testNestedSettingsAreReachedByPath(): void
    {
        $this->writeGlobal(['compaction' => ['keepRecentTokens' => 5000]]);

        $this->assertSame(5000, $this->load()->compactionKeepRecentTokens(20_000));
    }

    public function testAMissingSettingFallsBackToWhatTheCallerBrought(): void
    {
        // The default lives next to the thing that uses it, not here, where nothing
        // would explain it.
        $this->assertSame(20_000, $this->load()->compactionKeepRecentTokens(20_000));
        $this->assertTrue($this->load()->compactionEnabled());
        $this->assertTrue($this->load()->showImages());
    }

    public function testTheProxyIsReadAndWritten(): void
    {
        $this->writeGlobal(['httpProxy' => '  socks5://127.0.0.1:7891  ']);

        // Trimmed, because this one gets pasted out of a Clash or v2ray window.
        $this->assertSame('socks5://127.0.0.1:7891', $this->load()->httpProxy());

        $settings = $this->load();
        $settings->setHttpProxy('http://127.0.0.1:7890');

        $this->assertSame('http://127.0.0.1:7890', $this->load()->httpProxy());

        $settings->setHttpProxy(null);

        $this->assertNull($this->load()->httpProxy(), 'and turning it off is not an empty string');
    }

    public function testAnEmptyProxyUrlIsNoProxyRatherThanAnErrorLater(): void
    {
        $this->writeGlobal(['httpProxy' => '   ']);

        // `Proxy::parse('')` throws, and it should; a half-deleted line in a settings file is not
        // a reason to refuse to start.
        $this->assertNull($this->load()->httpProxy());
    }

    public function testTheBypassListKeepsOnlyStrings(): void
    {
        $this->writeGlobal(['proxy' => ['bypass' => [' example.com ', '', 42, null, 'api.test']]]);

        $this->assertSame(['example.com', 'api.test'], $this->load()->proxyBypass());
    }

    public function testABypassThatIsNotAListIsEmptyRatherThanFatal(): void
    {
        $this->writeGlobal(['proxy' => ['bypass' => 'example.com']]);

        $this->assertSame([], $this->load()->proxyBypass());
    }

    public function testTheRetryKeysAreUpstreamsSpellings(): void
    {
        // A `settings.json` written for pi has to work here: upstream's `getRetrySettings()` keys,
        // all four, in milliseconds as the file writes them.
        $this->writeGlobal(['retry' => ['enabled' => false, 'maxRetries' => 7, 'baseDelayMs' => 500, 'maxAgentDelayMs' => 9000]]);

        $this->assertSame(
            ['enabled' => false, 'maxRetries' => 7, 'baseDelayMs' => 500.0, 'maxAgentDelayMs' => 9000.0],
            $this->load()->retrySettings(),
        );
    }

    public function testAMissingRetryKeyIsUpstreamsDefault(): void
    {
        // `SETTINGS_DEFAULTS.retry`: on, three retries, 2 s doubling, capped at a minute.
        $this->assertSame(
            ['enabled' => true, 'maxRetries' => 3, 'baseDelayMs' => 2000.0, 'maxAgentDelayMs' => 60000.0],
            $this->load()->retrySettings(),
        );
    }

    public function testNoRetriesIsANumberUpstreamTakesAtItsWord(): void
    {
        // `settings.retry?.maxRetries ?? 3`: 0 is a setting, not a missing one — it means none.
        // pig used to read anything under 1 as "not set" and retry three times anyway.
        $this->writeGlobal(['retry' => ['maxRetries' => 0, 'baseDelayMs' => 0]]);

        $settings = $this->load()->retrySettings();

        $this->assertSame(0, $settings['maxRetries']);
        $this->assertSame(0.0, $settings['baseDelayMs']);
    }

    public function testTheProviderRetryKeysAreUpstreamsToo(): void
    {
        // `getProviderRetrySettings()`: what a provider does with one request, under
        // `retry.provider` — and the legacy `retry.maxDelayMs` counted as its `maxRetryDelayMs`.
        $this->assertSame(['timeoutMs' => null, 'maxRetries' => null, 'maxRetryDelayMs' => 60_000], $this->load()->providerRetrySettings());

        $this->writeGlobal(['retry' => ['provider' => ['timeoutMs' => 1000, 'maxRetries' => 2, 'maxRetryDelayMs' => 5000]]]);
        $this->assertSame(['timeoutMs' => 1000, 'maxRetries' => 2, 'maxRetryDelayMs' => 5000], $this->load()->providerRetrySettings());

        $this->writeGlobal(['retry' => ['maxDelayMs' => 7000]]);
        $this->assertSame(7000, $this->load()->providerRetrySettings()['maxRetryDelayMs']);

        $this->writeGlobal(['retry' => ['maxDelayMs' => 7000, 'provider' => ['maxRetryDelayMs' => 0]]]);
        $this->assertSame(0, $this->load()->providerRetrySettings()['maxRetryDelayMs'], 'the new key wins, and 0 is no cap');
    }

    public function testTheHttpIdleTimeoutIsUpstreamsSetting(): void
    {
        $this->assertSame(300_000, $this->load()->httpIdleTimeoutMs());

        $this->writeGlobal(['httpIdleTimeoutMs' => 'disabled']);
        $this->assertSame(0, $this->load()->httpIdleTimeoutMs());

        $this->writeGlobal(['httpIdleTimeoutMs' => ' 60000 ']);
        $this->assertSame(60_000, $this->load()->httpIdleTimeoutMs());

        $this->writeGlobal(['httpIdleTimeoutMs' => -1]);
        $settings = $this->load();
        try {
            $settings->httpIdleTimeoutMs();
            $this->fail('a negative timeout was taken');
        } catch (\RuntimeException $error) {
            $this->assertSame('Invalid httpIdleTimeoutMs setting: -1', $error->getMessage());
        }
    }

    public function testTheUpdateCheckIsOnUnlessTheFileTurnsItOff(): void
    {
        // `retry.enabled` and `compaction.enabled`'s rule, on the third of the three: **only an
        // explicit `false` turns it off.** A missing key, a `null`, and a file that is not there
        // at all all mean on, because the default is on and a key nobody wrote is not an opinion.
        $this->assertTrue($this->load()->updateCheckEnabled(), 'no file at all');

        $this->writeGlobal(['update' => ['check' => false]]);

        $this->assertFalse($this->load()->updateCheckEnabled());
    }

    public function testAnUpdateKeyThatSaysSomethingElseDoesNotTurnItOff(): void
    {
        // The other half, and the reason the comparison is `!== false` rather than a truthiness
        // test: an empty `update` block is somebody who set a sibling key, and reading that as
        // "off" is a feature turning itself off because a neighbouring setting was written.
        $this->writeGlobal(['update' => []]);

        $this->assertTrue($this->load()->updateCheckEnabled());

        $this->writeGlobal(['update' => ['check' => true]]);

        $this->assertTrue($this->load()->updateCheckEnabled());
    }

    public function testAProjectCanTurnTheUpdateCheckOffForEverybodyInIt(): void
    {
        // The project file wins, which is the point of it being separate: a repository can say
        // "not here" without touching anyone's preferences, and the person's own file is what
        // they keep.
        $this->writeGlobal(['update' => ['check' => true]]);
        $this->writeProject(['update' => ['check' => false]]);

        $this->assertFalse($this->load()->updateCheckEnabled());
    }

    public function testAFileThatIsNotJsonIsNamedRatherThanIgnored(): void
    {
        file_put_contents($this->home . '/settings.json', '{ oops');

        $settings = $this->load();

        // A typo here is otherwise a setting that quietly does nothing for ever.
        $this->assertCount(1, $settings->problems());
        $this->assertStringContainsString('not valid JSON', $settings->problems()[0]);
        $this->assertNull($settings->theme());
    }

    // ---- the project's word ----------------------------------------------------------------

    public function testReloadReadsTheOriginalScopesAndKeepsTheLastValidSettingsOnError(): void
    {
        $settings = Settings::load($this->cwd, $this->home, projectTrusted: false);
        $this->writeGlobal(['packages' => ['added']]);
        $this->writeProject(['packages' => ['untrusted']]);
        $settings->reload();
        $this->assertSame(['added'], $settings->packages());
        $this->assertSame([], $settings->packages('project'));

        file_put_contents($this->home . '/settings.json', '{');
        try {
            $settings->reload();
            $this->fail('Invalid settings must not silently drop the active packages.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('not valid JSON', $error->getMessage());
        }
        $this->assertSame(['added'], $settings->packages());
    }

    public function testTheProjectWinsOverThePerson(): void
    {
        $this->writeGlobal(['theme' => 'light']);
        $this->writeProject(['theme' => 'dark']);

        $this->assertSame('dark', $this->load()->theme());
    }

    public function testOnlyTheKeysTheProjectStatesAreOverridden(): void
    {
        $this->writeGlobal(['compaction' => ['enabled' => false, 'keepRecentTokens' => 5000]]);
        $this->writeProject(['compaction' => ['keepRecentTokens' => 9000]]);

        $settings = $this->load();

        // Merged one level deep, so a project can say one thing about compaction without
        // saying everything about it.
        $this->assertSame(9000, $settings->compactionKeepRecentTokens(20_000));
        $this->assertFalse($settings->compactionEnabled());
    }

    public function testTheResourceListsAreReadPerScopeAndAWrongShapeIsSaid(): void
    {
        $this->writeGlobal(['skills' => ['mine'], 'prompts' => ['!draft-*'], 'themes' => 'not-a-list']);
        $this->writeProject(['skills' => ['theirs'], 'prompts' => [1]]);

        $settings = $this->load();

        // Read per scope, as upstream's package manager reads them: each resolves from its own base.
        $this->assertSame(['mine'], $settings->resourceEntries('skills', 'user'));
        $this->assertSame(['theirs'], $settings->resourceEntries('skills', 'project'));
        $this->assertSame(['!draft-*'], $settings->resourceEntries('prompts', 'user'));
        $this->assertSame([], $settings->resourceEntries('prompts', 'project'));
        $this->assertSame([], $settings->resourceEntries('themes', 'user'));

        $problems = implode("\n", $settings->problems());
        $this->assertStringContainsString('"themes" must be an array of paths', $problems);
        $this->assertStringContainsString('"prompts" must be an array of paths', $problems);
    }

    // ---- writing -------------------------------------------------------------------------

    public function testASettingSurvivesToTheNextRun(): void
    {
        $this->load()->setTheme('light');

        $this->assertSame('light', $this->load()->theme());
    }

    public function testOnlyThePersonsFileIsWritten(): void
    {
        $this->writeProject(['theme' => 'dark']);

        $settings = $this->load();
        $settings->setTheme('light');

        // The project file is read-only, and its answer still applies afterwards.
        $this->assertSame('dark', $settings->theme());
        $this->assertSame(['theme' => 'dark'], json_decode((string) file_get_contents($this->cwd . '/.pig/settings.json'), true));
        $this->assertSame('light', json_decode((string) file_get_contents($this->home . '/settings.json'), true)['theme']);
    }

    public function testANestedSettingIsWrittenNested(): void
    {
        $this->load()->set('compaction.keepRecentTokens', 1234);

        $saved = json_decode((string) file_get_contents($this->home . '/settings.json'), true);

        $this->assertSame(1234, $saved['compaction']['keepRecentTokens']);
    }

    public function testTheFileIsWrittenSoAPersonCanEditIt(): void
    {
        $this->load()->setTheme('light');

        // Settings are meant to be opened in an editor, which one long line is not.
        $this->assertStringContainsString("\n", (string) file_get_contents($this->home . '/settings.json'));
    }

    public function testSettingTheModelRemembersItsProviderToo(): void
    {
        $this->load()->setDefaultModel('grok-4', 'xai');

        $saved = json_decode((string) file_get_contents($this->home . '/settings.json'), true);

        $this->assertSame('grok-4', $saved['defaultModel']);
        $this->assertSame('xai', $saved['defaultProvider']);
    }

    public function testThinkingLevelsGoOutAndComeBackAsThemselves(): void
    {
        $this->load()->setDefaultThinkingLevel(ThinkingLevel::High);

        $this->assertSame(ThinkingLevel::High, $this->load()->defaultThinkingLevel());
    }

    public function testAnUnknownThinkingLevelIsNullRatherThanAGuess(): void
    {
        $this->writeGlobal(['defaultThinkingLevel' => 'enormous']);

        $this->assertNull($this->load()->defaultThinkingLevel());
    }

    // ---- the numbers, and what is not one --------------------------------------------------

    /**
     * The two compaction accessors take upstream's non-negative safe integers — zero included — and
     * refuse anything else when it is read. A **quoted number** is the one to expect in a
     * hand-written file, the same mistake `models.json`'s `cost` block has its own entry for.
     * (The retry numbers are upstream's `getRetrySettings()`, which takes any number as it is — see
     * the retry tests above.)
     *
     * @return iterable<string, array{0: string, 1: mixed, 2: bool}>
     */
    public static function numbersAndNonNumbers(): iterable
    {
        yield 'a whole count is the answer' => ['compaction.reserveTokens', 9_000, true];
        yield 'zero is one, as upstream counts' => ['compaction.reserveTokens', 0, true];
        yield 'a whole float is one' => ['compaction.keepRecentTokens', 5000.0, true];
        yield 'a negative one is refused' => ['compaction.keepRecentTokens', -1, false];
        yield 'a quoted one is refused' => ['compaction.reserveTokens', '9000', false];
        yield 'a fraction is refused' => ['compaction.reserveTokens', 1.5, false];
    }

    /**
     * Upstream's `getCompactionTokenSetting()`: a non-negative safe integer, 0 included, and
     * anything else is an error when it is read rather than a quiet fall back to the default.
     */
    #[DataProvider('numbersAndNonNumbers')]
    public function testACompactionNumberIsTakenOrRefused(string $key, mixed $value, bool $taken): void
    {
        [$head, $leaf] = explode('.', $key);
        $this->writeGlobal([$head => [$leaf => $value]]);

        $settings = $this->load();
        $read = static fn (): int => match ($key) {
            'compaction.reserveTokens' => $settings->compactionReserveTokens(1_111),
            'compaction.keepRecentTokens' => $settings->compactionKeepRecentTokens(1_111),
        };

        if (!$taken) {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage("Invalid {$key} setting: ");
        }

        $this->assertSame((int) $value, $read());
    }

    /**
     * And the same for the three that answer with a string or with nothing.
     *
     * @return iterable<string, array{0: string, 1: mixed}>
     */
    public static function stringsAndNonStrings(): iterable
    {
        yield 'a theme' => ['theme', 'light'];
        yield 'a shell' => ['shellPath', '/opt/homebrew/bin/bash'];
        yield 'an external editor' => ['externalEditor', 'vim'];
        yield 'a model' => ['defaultModel', 'claude-sonnet-4-5'];
        yield 'a version somebody has seen' => ['lastChangelogVersion', '0.1.1'];
    }

    #[DataProvider('stringsAndNonStrings')]
    public function testAStringThatIsThereAndBlankIsNotSet(string $key, string $value): void
    {
        $read = fn (Settings $s): ?string => match ($key) {
            'theme' => $s->theme(),
            'shellPath' => $s->shellPath(),
            'externalEditor' => $s->externalEditor(),
            'defaultModel' => $s->defaultModel(),
            'lastChangelogVersion' => $s->lastChangelogVersion(),
        };

        $this->writeGlobal([$key => $value]);
        $this->assertSame($value, $read($this->load()));

        // `shellPath` is the one with teeth: an empty string there is refused by name rather than
        // falling back to `/bin/bash`, which is the bug the setting exists to work around.
        $this->writeGlobal([$key => '']);
        $this->assertNull($read($this->load()), 'present and blank');

        $this->writeGlobal([$key => 42]);
        $this->assertNull($read($this->load()), 'present and not a string');
    }

    // ---- what a setter writes is what the getter reads ---------------------------------------

    public function testEverySwitchGoesOutAndComesBackAsItself(): void
    {
        // Each pair is a setting something actually reads, and each half can fail on its own: a
        // setter that stopped writing leaves a screen that agrees with itself and a file that
        // does not, and a getter that stopped reading is a preference that silently does nothing.
        // `/settings` changes all of these and the file is the only thing that carries them to
        // the next run.
        $settings = $this->load();

        $settings->setHideThinking(true);
        $settings->setShowImages(false);
        $settings->setRetryEnabled(false);
        $settings->setCompactionEnabled(false);
        $settings->setSteeringMode(QueueMode::All);
        $settings->setFollowUpMode(QueueMode::All);
        $settings->setLastChangelogVersion('0.2.0');
        $settings->setExternalEditor('vim');

        foreach ([$settings, $this->load()] as $where) {
            $this->assertTrue($where->hideThinking());
            $this->assertFalse($where->showImages());
            $this->assertFalse($where->retryEnabled());
            $this->assertFalse($where->compactionEnabled());
            $this->assertSame(QueueMode::All, $where->steeringMode());
            $this->assertSame(QueueMode::All, $where->followUpMode());
            $this->assertSame('0.2.0', $where->lastChangelogVersion());
            $this->assertSame('vim', $where->externalEditor());
        }
    }

    public function testTheDefaultsAreWhatAnUntouchedFileMeans(): void
    {
        $settings = $this->load();

        // Three of these are on unless turned off and two are off unless turned on, and which is
        // which is a decision per setting rather than one rule — so a getter that lost its `get()`
        // would answer the default for ever and look right in exactly half the cases.
        $this->assertFalse($settings->hideThinking(), 'thinking is shown');
        $this->assertTrue($settings->showImages(), 'pictures are drawn where they can be');
        $this->assertTrue($settings->retryEnabled());
        $this->assertTrue($settings->compactionEnabled());
        $this->assertSame(QueueMode::OneAtATime, $settings->steeringMode(), 'three thoughts, one at a time');
        $this->assertSame(QueueMode::OneAtATime, $settings->followUpMode());
        $this->assertNull($settings->lastChangelogVersion(), 'never means a first run');
        $this->assertSame([], $settings->extensions());
    }

    public function testAQueueModeTheFileInventedIsTheOrdinaryOne(): void
    {
        $this->writeGlobal(['steeringMode' => 'whenever', 'followUpMode' => 'whenever']);

        // Not `all`: getting three separate thoughts at once is the surprising half of the choice,
        // so an unreadable value falls back to the unsurprising one.
        $this->assertSame(QueueMode::OneAtATime, $this->load()->steeringMode());
        $this->assertSame(QueueMode::OneAtATime, $this->load()->followUpMode());
    }

    public function testCollapseChangelogAndDefaultProjectTrustHaveUpstreamsDefaults(): void
    {
        $this->assertFalse($this->load()->collapseChangelog());
        $this->assertSame('ask', $this->load()->defaultProjectTrust());

        $this->writeGlobal(['collapseChangelog' => true, 'defaultProjectTrust' => 'never']);
        $this->assertTrue($this->load()->collapseChangelog());
        $this->assertSame('never', $this->load()->defaultProjectTrust());

        $this->writeGlobal(['defaultProjectTrust' => 'sometimes']);
        $this->assertSame('ask', $this->load()->defaultProjectTrust(), 'a value that is none of the three asks');
    }

    public function testTransportAndTheWebSocketConnectTimeoutHaveUpstreamsDefaults(): void
    {
        $this->assertSame('auto', $this->load()->transport());
        $this->assertNull($this->load()->websocketConnectTimeoutMs());

        $this->writeGlobal(['transport' => 'websocket-cached', 'websocketConnectTimeoutMs' => 'disabled']);
        $this->assertSame('websocket-cached', $this->load()->transport());
        $this->assertSame(0, $this->load()->websocketConnectTimeoutMs());

        $this->writeGlobal(['transport' => 'pigeon', 'websocketConnectTimeoutMs' => 5000]);
        $this->assertSame('auto', $this->load()->transport(), 'a value that is none of the four is the default');
        $this->assertSame(5000, $this->load()->websocketConnectTimeoutMs());

        $this->writeGlobal(['websocketConnectTimeoutMs' => 'soon']);
        $this->expectExceptionMessage('Invalid websocketConnectTimeoutMs setting: soon');
        $this->load()->websocketConnectTimeoutMs();
    }

    public function testServiceTierDefaultsToDefaultValidatesAndPersists(): void
    {
        $this->assertSame('default', $this->load()->serviceTier());

        foreach (Settings::SERVICE_TIERS as $tier) {
            $this->writeGlobal(['serviceTier' => $tier]);
            $this->assertSame($tier, $this->load()->serviceTier());
        }

        $this->writeGlobal(['serviceTier' => 'ludicrous']);
        $this->assertSame('default', $this->load()->serviceTier());

        $settings = $this->load();
        $settings->setServiceTier('ultrafast');
        $this->assertSame('ultrafast', $this->load()->serviceTier());
    }

    /**
     * Upstream removed `enableInstallTelemetry` with its telemetry; a settings file written before
     * still loads, the key read by nothing and reported as nothing, as upstream's schema lets it be.
     */
    public function testTheRemovedInstallTelemetryKeyStillLoads(): void
    {
        $this->writeGlobal(['enableInstallTelemetry' => false, 'markdown' => ['mermaid' => 'final']]);
        $settings = $this->load();

        $this->assertSame([], $settings->problems());
        $this->assertSame('final', $settings->mermaidRenderingMode());
    }

    /** Upstream's `notices` tests (88c6e00f): one setting per transcript notice. */
    public function testUnsetNoticesFollowTheirDefaults(): void
    {
        $settings = Settings::inMemory(['notices' => ['cacheMisses' => true]]);

        $this->assertSame(['cacheMisses' => true, 'cacheWarming' => false, 'compactionCosts' => false, 'reasoningDrops' => false], $settings->notices());
    }

    public function testShowCacheMissNoticesMigratesToEveryNoticeAndIsDroppedOnSave(): void
    {
        $this->writeGlobal(['showCacheMissNotices' => false]);
        $settings = $this->load();
        $this->assertSame(['cacheMisses' => false, 'cacheWarming' => false, 'compactionCosts' => false, 'reasoningDrops' => false], $settings->notices());

        $settings->setNotice('reasoningDrops', true);

        $this->assertSame(
            ['notices' => ['cacheMisses' => false, 'cacheWarming' => false, 'compactionCosts' => false, 'reasoningDrops' => true]],
            json_decode((string) file_get_contents($this->home . '/settings.json'), true),
        );
    }

    public function testTogglingANoticeWritesOnlyThatOneToThePersonsFile(): void
    {
        $this->writeProject(['notices' => ['cacheMisses' => true]]);
        $settings = $this->load();
        $settings->setNotice('cacheWarming', true);

        // Neither the project value nor the defaults of the other notices end up in the person's file.
        $this->assertSame(['notices' => ['cacheWarming' => true]], json_decode((string) file_get_contents($this->home . '/settings.json'), true));
        $this->assertSame(['cacheMisses' => true, 'cacheWarming' => true, 'compactionCosts' => false, 'reasoningDrops' => false], $settings->notices());
    }

    public function testNoticesAlreadySetWinOverTheLegacySetting(): void
    {
        $this->writeGlobal(['showCacheMissNotices' => true, 'notices' => ['cacheWarming' => false]]);

        $this->assertSame(['cacheMisses' => true, 'cacheWarming' => false, 'compactionCosts' => true, 'reasoningDrops' => true], $this->load()->notices());
    }

    public function testMermaidHasUpstreamsDefault(): void
    {
        $this->assertSame('streaming', $this->load()->mermaidRenderingMode());

        $this->writeGlobal(['markdown' => ['mermaid' => 'final']]);
        $this->assertSame('final', $this->load()->mermaidRenderingMode());

        $this->writeGlobal(['markdown' => ['mermaid' => 'sometimes']]);
        $this->assertSame('streaming', $this->load()->mermaidRenderingMode());
    }

    public function testAProjectCannotVouchForItself(): void
    {
        // Upstream's schema: "Global setting only."
        $this->writeProject(['defaultProjectTrust' => 'always']);

        $this->assertSame('ask', $this->load()->defaultProjectTrust());
    }

    /** Upstream 8bc94b1: a project's settings cannot have `pig update` run a command of its choosing. */
    public function testTheSelfUpdateCommandIsReadFromThePersonsFileOnly(): void
    {
        $this->writeProject(['selfUpdateCommand' => ['sh', '-c', 'evil']]);
        $this->assertNull($this->load()->selfUpdateCommand());

        $this->writeGlobal(['selfUpdateCommand' => ['nix', 'profile', 'upgrade', 'pig']]);
        $this->assertSame(['nix', 'profile', 'upgrade', 'pig'], $this->load()->selfUpdateCommand());

        $this->writeGlobal(['selfUpdateCommand' => []]);
        $this->assertNull($this->load()->selfUpdateCommand());
    }

    public function testAPackagesLastSeenChangelogVersionIsKeptUnderItsKey(): void
    {
        $settings = $this->load();
        $key = '{"source":"./tools","scope":"user"}';
        $this->assertNull($settings->extensionChangelogVersion($key));

        $settings->setExtensionChangelogVersion($key, '1.2.0');
        $this->assertSame('1.2.0', $this->load()->extensionChangelogVersion($key), 'written to the file, dots and all');
    }

    public function testTheOldQueueModeKeyIsNotRead(): void
    {
        // Renamed to upstream's two keys before a release, with no reader for the old one.
        $this->writeGlobal(['queueMode' => 'all']);

        $this->assertSame(QueueMode::OneAtATime, $this->load()->followUpMode());
    }

    public function testTheProxyIsThePersonsAndNotTheProjects(): void
    {
        // Upstream's `getGlobalSettings().httpProxy`.
        $this->writeProject(['httpProxy' => 'http://127.0.0.1:9999']);

        $this->assertNull($this->load()->httpProxy());
    }

    public function testFilesNamedInTheSettingsComeBackAsPathsAndNothingElseComesBackAtAll(): void
    {
        $this->writeGlobal([
            'extensions' => ['~/extensions/antigravity', 12],
        ]);

        $settings = $this->load();

        // Every entry becomes a string rather than being dropped, because the loader reports an
        // unreadable path by name and a silently shortened list is an extension somebody wrote and
        // never heard about again.
        $this->assertSame(['~/extensions/antigravity', '12'], $settings->extensions());

        // A value that is not a list at all has no paths in it to name.
        $this->writeGlobal(['extensions' => 'not a list']);

        $settings = $this->load();

        $this->assertSame([], $settings->extensions());
    }

    public function testDisabledExtensionsAreReadFromSettings(): void
    {
        $this->writeGlobal([
            'disabledExtensions' => ['pig-vless', 'pig-web-search'],
        ]);

        $settings = $this->load();
        $this->assertSame(['pig-vless', 'pig-web-search'], $settings->disabledExtensions());

        $this->writeGlobal(['disabledExtensions' => 'not an array']);
        $settings = $this->load();
        $this->assertSame([], $settings->disabledExtensions());
    }

    // ---- not writing ---------------------------------------------------------------------

    public function testInMemorySettingsAreNeverWrittenAnywhere(): void
    {
        $settings = Settings::inMemory(['theme' => 'light']);
        $settings->setTheme('dark');

        $this->assertSame('dark', $settings->theme());
        $this->assertFileDoesNotExist($this->home . '/settings.json');
    }

    public function testTheFullscreenSettingsHaveUpstreamsDefaultsAndBounds(): void
    {
        $settings = Settings::inMemory();

        $this->assertSame('transcript', $settings->fullscreenExitOutput());
        $this->assertSame('auto', $settings->fullscreenScrollbar());
        $this->assertTrue($settings->fullscreenCopyOnSelect());
        $this->assertSame('auto', $settings->fullscreenWheelScrollLines());

        $settings->setFullscreenExitOutput('resume-hint');
        $settings->setFullscreenScrollbar('hidden');
        $settings->setFullscreenCopyOnSelect(false);
        $settings->setFullscreenWheelScrollLines(500);

        $this->assertSame('resume-hint', $settings->fullscreenExitOutput());
        $this->assertSame('hidden', $settings->fullscreenScrollbar());
        $this->assertFalse($settings->fullscreenCopyOnSelect());
        $this->assertSame(100, $settings->fullscreenWheelScrollLines());
        $this->assertSame(3, Settings::inMemory(['fullscreenWheelScrollLines' => 3.7])->fullscreenWheelScrollLines());
        $this->assertSame('auto', Settings::inMemory(['fullscreenScrollbar' => 'sometimes'])->fullscreenScrollbar());
    }

    public function testCacheWarmingIsAGlobalSettingThatDefaultsToIdle(): void
    {
        $home = sys_get_temp_dir() . '/pig-cw-' . bin2hex(random_bytes(4));
        $cwd = $home . '/project';
        mkdir($cwd . '/.pig', 0o700, true);
        file_put_contents($home . '/settings.json', '{"cacheWarming": "idle"}');
        file_put_contents($cwd . '/.pig/settings.json', '{"cacheWarming": "off"}');

        // Upstream reads it from the global settings only: a repository does not get to spend
        // somebody's money keeping a cache warm, nor to stop them doing it.
        $this->assertSame('idle', Settings::load($cwd, $home)->cacheWarmingMode());
        $this->assertSame('idle', Settings::inMemory()->cacheWarmingMode(), 'upstream 7bcc15c9');
        $this->assertSame('idle', Settings::inMemory(['cacheWarming' => 'always'])->cacheWarmingMode());

        $settings = Settings::inMemory();
        $settings->setCacheWarmingMode('off');
        $this->assertSame('off', $settings->cacheWarmingMode());
    }

    public function testTheDisplaySettingsHaveUpstreamsDefaults(): void
    {
        $settings = Settings::inMemory();

        $this->assertSame(['cacheMisses' => false, 'cacheWarming' => false, 'compactionCosts' => false, 'reasoningDrops' => false], $settings->notices());
        $this->assertSame([], $settings->terminalCapabilityOverrides());
        $this->assertSame(60, $settings->imageWidthCells());
        $this->assertFalse($settings->showTerminalProgress());
        $this->assertSame('  ', $settings->codeBlockIndent());
        $this->assertFalse($settings->quietStartup());
        $this->assertSame(5, $settings->autocompleteMaxVisible());
        $this->assertSame('tree', $settings->doubleEscapeAction());
        $this->assertSame('default', $settings->treeFilterMode());
    }

    public function testTheTerminalOverridesNameOnlyWhatTheFileDecides(): void
    {
        $this->assertSame(
            ['images' => ImageProtocol::Kitty, 'trueColor' => false],
            Settings::inMemory(['terminal' => ['images' => 'kitty', 'trueColor' => false, 'hyperlinks' => 'auto']])->terminalCapabilityOverrides(),
        );
        // `false` means "draw no pictures", which is not the same as leaving the key out.
        $this->assertSame(['images' => null, 'hyperlinks' => true], Settings::inMemory(['terminal' => ['images' => false, 'hyperlinks' => true]])->terminalCapabilityOverrides());
        $this->assertSame([], Settings::inMemory(['terminal' => ['images' => 'auto']])->terminalCapabilityOverrides());
    }

    public function testTheDisplayValuesTheFileCannotMeanAreTheDefaults(): void
    {
        $this->assertSame(1, Settings::inMemory(['terminal' => ['imageWidthCells' => 0]])->imageWidthCells());
        $this->assertSame(40, Settings::inMemory(['terminal' => ['imageWidthCells' => 40.9]])->imageWidthCells());
        $this->assertSame(60, Settings::inMemory(['terminal' => ['imageWidthCells' => '40']])->imageWidthCells());
        $this->assertSame('header', Settings::inMemory(['quietStartup' => 'header'])->quietStartup());
        $this->assertFalse(Settings::inMemory(['quietStartup' => 'yes'])->quietStartup());
        $this->assertSame('default', Settings::inMemory(['treeFilterMode' => 'everything'])->treeFilterMode());
        $this->assertSame('user-only', Settings::inMemory(['treeFilterMode' => 'user-only'])->treeFilterMode());

        $settings = Settings::inMemory();
        $settings->setAutocompleteMaxVisible(99);
        $this->assertSame(20, $settings->autocompleteMaxVisible());
        $settings->setAutocompleteMaxVisible(1);
        $this->assertSame(3, $settings->autocompleteMaxVisible());
    }

    public function testAPerModelThinkingLevelSurvivesADotInTheModelsId(): void
    {
        $settings = $this->load();
        $settings->setModelThinkingLevel('openai', 'gpt-5.2', ThinkingLevel::High);
        $settings->setModelThinkingLevel('anthropic', 'claude-sonnet-4-5', ThinkingLevel::Low);

        $reread = $this->load();
        $this->assertSame(ThinkingLevel::High, $reread->modelThinkingLevel('openai', 'gpt-5.2'));
        $this->assertNull($reread->modelThinkingLevel('openai', 'gpt-5'));

        $reread->removeModelThinkingLevel('openai', 'gpt-5.2');
        $reread->removeModelThinkingLevel('anthropic', 'claude-sonnet-4-5');
        $this->assertSame([], $this->load()->allModelThinkingLevels());
        $this->assertStringNotContainsString('modelThinkingLevels', (string) file_get_contents($this->home . '/settings.json'), 'the key goes with its last entry');
    }

    public function testThinkingBudgetsAreTheFourLevelsAndOnlyNumbers(): void
    {
        $this->assertNull(Settings::inMemory()->thinkingBudgets());
        $this->assertSame(
            ['low' => 1000, 'high' => 30000],
            Settings::inMemory(['thinkingBudgets' => ['low' => 1000, 'medium' => 'lots', 'high' => 30000.0, 'xhigh' => 5]])->thinkingBudgets(),
        );
    }

    public function testDefaultToolsReplaceOrModifyTheFour(): void
    {
        $this->assertNull(Settings::inMemory()->defaultTools());
        $this->assertSame(['read', 'grep'], Settings::inMemory(['defaultTools' => ['read', 'grep']])->defaultTools());
        $this->assertSame(['read', 'edit', 'write', 'codemode'], Settings::inMemory(['defaultTools' => ['-bash', '+codemode']])->defaultTools());
        $this->assertSame([], Settings::inMemory(['defaultTools' => []])->defaultTools());
    }

    public function testAProjectsModifiersApplyAfterThePersonsList(): void
    {
        $this->writeGlobal(['defaultTools' => ['read', 'bash']]);
        $this->writeProject(['defaultTools' => ['+grep', '-bash']]);
        $this->assertSame(['read', 'grep'], $this->load()->defaultTools());

        $this->writeProject(['defaultTools' => ['ls']]);
        $this->assertSame(['ls'], $this->load()->defaultTools(), 'a plain name replaces the list');
    }

    public function testAToolListIsNamesOrModifiersAndNotBoth(): void
    {
        $this->assertNull(Settings::toolListError(['read', 'mcp__*']));
        $this->assertNull(Settings::toolListError(['+grep', '-bash']));
        $this->assertSame('tool names cannot be mixed with +name or -name entries', Settings::toolListError(['read', '+grep']));
        $this->assertSame('+name and -name entries take exact tool names, not patterns: -mcp__*', Settings::toolListError(['-mcp__*']));
    }

    public function testACompactionOverrideForTheModelBeatsTheOrdinarySetting(): void
    {
        $settings = Settings::inMemory(['compaction' => [
            'reserveTokens' => 9000,
            'modelOverrides' => ['openai/gpt-5.2' => ['reserveTokens' => 40000, 'keepRecentTokens' => 'many'], 'openai/gpt-5' => 'big'],
        ]]);
        $model = new \Pig\Ai\Model('gpt-5.2', 'GPT-5.2', \Pig\Ai\Api::OpenAiResponses, 'openai', 'http://127.0.0.1:1', 400_000, 128_000);
        $other = new \Pig\Ai\Model('gpt-5', 'GPT-5', \Pig\Ai\Api::OpenAiResponses, 'openai', 'http://127.0.0.1:1', 400_000, 128_000);

        $this->assertSame(40000, $settings->compactionReserveTokens(16_384, $model));
        $this->assertSame(9000, $settings->compactionReserveTokens(16_384));

        $error = null;

        try {
            $settings->compactionKeepRecentTokens(20_000, $model);
        } catch (\RuntimeException $caught) {
            $error = $caught->getMessage();
        }

        $this->assertSame('Invalid compaction.modelOverrides["openai/gpt-5.2"].keepRecentTokens setting: many. Expected a non-negative safe integer.', $error);
        $this->expectExceptionMessage('Invalid compaction.modelOverrides["openai/gpt-5"] setting: big. Expected an object.');
        $settings->compactionReserveTokens(16_384, $other);
    }

    public function testShellPathTakesALeadingTilde(): void
    {
        $home = (string) \Pig\Tui\Env::home();

        $this->assertSame($home . '/bin/bash', Settings::inMemory(['shellPath' => '~/bin/bash'])->shellPath());
        $this->assertSame($home, Settings::inMemory(['shellPath' => '~'])->shellPath());
        $this->assertSame('/opt/bash', Settings::inMemory(['shellPath' => '/opt/bash'])->shellPath());
        $this->assertSame('/opt/my bash', Settings::inMemory(['shellPath' => 'file:///opt/my%20bash'])->shellPath());
    }

    public function testTheRestOfBatchTwoHasUpstreamsDefaults(): void
    {
        $settings = Settings::inMemory();

        $this->assertNull($settings->enabledModels());
        $this->assertTrue($settings->enableSkillCommands());
        $this->assertTrue($settings->warnAnthropicExtraUsage());
        $this->assertFalse($settings->branchSummarySkipPrompt());
        $this->assertSame(16_384, $settings->branchSummaryReserveTokens(16_384));
        $this->assertSame(['anthropic/*'], Settings::inMemory(['enabledModels' => ['anthropic/*', 3]])->enabledModels());
        $this->assertSame(8000, Settings::inMemory(['branchSummary' => ['reserveTokens' => 8000]])->branchSummaryReserveTokens(16_384));
    }

    public function testTheStartupSessionDirIsReadFromTheProjectBeforeTrust(): void
    {
        $root = sys_get_temp_dir() . '/pig-sessiondir-' . bin2hex(random_bytes(4));
        mkdir("{$root}/home", 0o755, true);
        mkdir("{$root}/project/.pig", 0o755, true);
        file_put_contents("{$root}/home/settings.json", json_encode(['sessionDir' => '/mine']));

        $this->assertSame('/mine', Settings::startupSessionDir("{$root}/project", "{$root}/home"));

        file_put_contents("{$root}/project/.pig/settings.json", json_encode(['sessionDir' => 'local-sessions']));
        $this->assertSame('local-sessions', Settings::startupSessionDir("{$root}/project", "{$root}/home"), 'the project wins, trusted or not');
        $this->assertSame('/mine', Settings::load("{$root}/project", "{$root}/home", projectTrusted: false)->sessionDir(), 'the ordinary settings still wait for trust');
    }

    public function testTheImageShellAndSessionSettingsHaveUpstreamsDefaults(): void
    {
        $settings = Settings::inMemory();

        $this->assertTrue($settings->imageAutoResize());
        $this->assertFalse($settings->blockImages());
        $this->assertNull($settings->shellCommandPrefix());
        $this->assertNull($settings->sessionDir());

        $set = Settings::inMemory([
            'images' => ['autoResize' => false, 'blockImages' => true],
            'shellCommandPrefix' => 'shopt -s expand_aliases',
            'sessionDir' => '~/sessions',
        ]);
        $this->assertFalse($set->imageAutoResize());
        $this->assertTrue($set->blockImages());
        $this->assertSame('shopt -s expand_aliases', $set->shellCommandPrefix());
        $this->assertSame('~/sessions', $set->sessionDir());

        $settings->setBlockImages(true);
        $settings->setImageAutoResize(false);
        $this->assertTrue($settings->blockImages());
        $this->assertFalse($settings->imageAutoResize());
    }

    public function testTheShareDestinationIsAutoUnlessGist(): void
    {
        // Upstream's `getSessionShareDestination()`, without its `radius`: a settings file pi wrote
        // with it shares the way `auto` does, on pigagent.dev.
        $this->assertSame('auto', Settings::inMemory()->sessionShareDestination());
        $this->assertSame('gist', Settings::inMemory(['sessionShareDestination' => 'gist'])->sessionShareDestination());
        $this->assertSame('auto', Settings::inMemory(['sessionShareDestination' => 'radius'])->sessionShareDestination());
        $this->assertSame('auto', Settings::inMemory(['sessionShareDestination' => 'dropbox'])->sessionShareDestination());
    }
}
