<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Web;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Pig\Ai\UserMessage;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Accounts\User;
use Pig\CodingAgent\Database\Databases;
use Pig\CodingAgent\Rpc\RpcClient;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\SqlSessionStore;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Web\ManagedSession;
use Pig\CodingAgent\Web\Schedule\ScheduledTask;
use Pig\CodingAgent\Web\Schedule\ScheduleManager;
use Pig\CodingAgent\Web\Schedule\ScheduleStore;
use Pig\CodingAgent\Web\Schedule\SqlScheduleStore;
use Pig\CodingAgent\Web\SessionPool;
use RuntimeException;

final class ScheduleManagerTest extends TestCase
{
    private const string FAKE = __DIR__ . '/../fixtures/fake-rpc-agent.php';

    /** 2026-10-11 09:00:00 in Singapore, in milliseconds. */
    private const int NINE_AM = 1791680400000;

    private string $dir;

    private int $now = self::NINE_AM;

    private int $changes = 0;

    /** @var list<ScheduleManager> */
    private array $managers = [];

    /** @var list<SessionPool> */
    private array $pools = [];

    private string|false $previousHome = false;

    /** @var list<array{owner: ?string, environment: array<string, string>}> what each child was started as */
    private array $spawned = [];

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
        $this->dir = sys_get_temp_dir() . '/pig-schedule-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
        // A task's conversation is a session file, written under the agent directory's `sessions/`.
        $this->previousHome = getenv('PIG_CODING_AGENT_DIR');
        putenv('PIG_CODING_AGENT_DIR=' . $this->dir);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->managers as $manager) {
            $manager->stop();
        }

        Async::run(function (): void {
            foreach ($this->pools as $pool) {
                $pool->shutdown();
            }
        });

        putenv($this->previousHome === false ? 'PIG_CODING_AGENT_DIR' : 'PIG_CODING_AGENT_DIR=' . $this->previousHome);
        exec('rm -rf ' . escapeshellarg($this->dir));
        Loop::reset();
    }

    /**
     * @param (Closure(?string): array<string, string>)|null $environmentFor
     * @param (Closure(?string): bool)|null $elsewhere
     */
    private function manager(
        ?string $url = null,
        ?ScheduleStore $store = null,
        ?Closure $environmentFor = null,
        ?Closure $elsewhere = null,
        ?Closure $onFinished = null,
        float $timeout = 5.0,
        float $tick = 0.02,
    ): ScheduleManager {
        $manager = null;
        $pool = new SessionPool(
            spawn: function (string $cwd, ?string $file, ?string $theme = null, bool $incognito = false, ?string $owner = null, array $environment = []) use ($timeout): RpcClient {
                $this->spawned[] = ['owner' => $owner, 'environment' => $environment];

                return new RpcClient(
                    cwd: $cwd,
                    binary: self::FAKE,
                    arguments: $file !== null ? ['--session', $file] : [],
                    timeout: $timeout,
                );
            },
            onEvent: static function (ManagedSession $managed, array $event) use (&$manager): void {
                $manager?->observe($managed, $event);
            },
            idleTtl: 0.2,
        );

        $manager = new ScheduleManager(
            $pool,
            function (): void {
                $this->changes++;
            },
            $this->dir,
            fn (): int => $this->now,
            $tick,
            $url,
            $store,
            $environmentFor,
            $elsewhere,
            $onFinished,
        );

        $this->pools[] = $pool;
        $this->managers[] = $manager;

        return $manager;
    }

    /** @return array<string, mixed> */
    private function task(array $changes = []): array
    {
        return [
            'name' => 'Morning brief',
            'prompt' => 'say hello',
            'cwd' => $this->dir,
            'schedule' => 'cron',
            'cron' => '0 9 * * *',
            'timezone' => 'Asia/Singapore',
            ...$changes,
        ];
    }

    /** Turn the loop until `$done` says so, or fail after two seconds. */
    private function until(Closure $done, string $what): void
    {
        $deadline = microtime(true) + 2.0;

        while (!$done()) {
            if (microtime(true) > $deadline) {
                self::fail("Timed out waiting for {$what}");
            }

            Async::delay(0.01);
        }
    }

    /** @return array<string, mixed> */
    private static function lastRun(ScheduleManager $manager, string $id): array
    {
        return $manager->runs($id)[0] ?? [];
    }

    // ---- firing --------------------------------------------------------------------------------

    public function testADueTaskRunsOnceAndTheRunSaysHowItWent(): void
    {
        Async::run(function (): void {
            $manager = $this->manager();
            $manager->start();
            $id = $manager->save($this->task())->id;

            $this->now = self::NINE_AM + 86_400_000; // the next morning
            $this->until(static fn (): bool => ($manager->runs($id)[0]['status'] ?? null) === ScheduleManager::DONE, 'the run to finish');

            $run = self::lastRun($manager, $id);
            self::assertCount(1, $manager->runs($id));
            self::assertSame('schedule', $run['trigger']);
            self::assertNull($run['error']);
            self::assertSame($manager->list()[0]['sessionFile'], $run['sessionFile'], 'a turn in the task\'s conversation');
            self::assertSame([basename($run['sessionFile']) => 'Morning brief'], $manager->sessionTasks());
        });
    }

    public function testAWeekOfMissedMorningsIsOneRunAndTheNextIsTomorrow(): void
    {
        Async::run(function (): void {
            $manager = $this->manager();
            $manager->start();
            $id = $manager->save($this->task())->id;

            $this->now = self::NINE_AM + 7 * 86_400_000 + 3_600_000; // a week later, at ten
            $this->until(static fn (): bool => ($manager->runs($id)[0]['status'] ?? null) === ScheduleManager::DONE, 'the run');

            self::assertCount(1, $manager->runs($id));
            self::assertSame(self::NINE_AM + 8 * 86_400_000, $manager->list()[0]['nextRunAt']);
        });
    }

    public function testNothingRunsBeforeItsTime(): void
    {
        Async::run(function (): void {
            $manager = $this->manager();
            $manager->start();
            $id = $manager->save($this->task())->id;

            $this->now = self::NINE_AM + 86_400_000 - 1;
            Async::delay(0.1);

            self::assertSame([], $manager->runs($id));
        });
    }

    public function testAOnceTaskIsSwitchedOffAfterItRuns(): void
    {
        Async::run(function (): void {
            $manager = $this->manager();
            $manager->start();
            $id = $manager->save($this->task(['schedule' => 'once', 'cron' => null, 'runAt' => self::NINE_AM + 60_000]))->id;

            $this->now = self::NINE_AM + 60_000;
            $this->until(static fn (): bool => ($manager->runs($id)[0]['status'] ?? null) === ScheduleManager::DONE, 'the run');

            self::assertFalse($manager->list()[0]['enabled']);
            self::assertNull($manager->list()[0]['nextRunAt']);
        });
    }

    public function testATaskWithTwoTriggersRunsAtTheEarlierAndKeepsTheOther(): void
    {
        // The Claude app's "+" in the form: a task can have more than one trigger.
        Async::run(function (): void {
            $manager = $this->manager();
            $manager->start();
            $id = $manager->save($this->task([
                'schedule' => null,
                'triggers' => [
                    ['type' => 'cron', 'cron' => '0 9 * * *'],
                    ['type' => 'once', 'runAt' => self::NINE_AM + 60_000],
                ],
            ]))->id;

            self::assertSame(self::NINE_AM + 60_000, $manager->list()[0]['nextRunAt'], 'the sooner of the two');

            $this->now = self::NINE_AM + 60_000;
            $this->until(static fn (): bool => ($manager->runs($id)[0]['status'] ?? null) === ScheduleManager::DONE, 'the run');

            $task = $manager->list()[0];
            self::assertSame([['type' => 'cron', 'cron' => '0 9 * * *']], $task['triggers'], 'the once trigger is spent');
            self::assertTrue($task['enabled'], 'the daily one is still there');
        });
    }

    public function testATaskWrittenWithOneScheduleReadsAsOneTriggerAndAsks(): void
    {
        $task = \Pig\CodingAgent\Web\Schedule\ScheduledTask::fromArray($this->task());

        self::assertSame([['type' => 'cron', 'cron' => '0 9 * * *']], $task->triggers);
        self::assertSame(['cron', '0 9 * * *'], [$task->schedule, $task->cron]);
        self::assertSame('ask', $task->permissionMode, 'as runs always did before there was a choice');
    }

    public function testRunNowLeavesTheScheduleAlone(): void
    {
        Async::run(function (): void {
            $manager = $this->manager();
            $manager->start();
            $id = $manager->save($this->task())->id;
            $next = $manager->list()[0]['nextRunAt'];

            $manager->runNow($id);
            $this->until(static fn (): bool => ($manager->runs($id)[0]['status'] ?? null) === ScheduleManager::DONE, 'the run');

            self::assertSame('manual', self::lastRun($manager, $id)['trigger']);
            self::assertSame($next, $manager->list()[0]['nextRunAt']);
        });
    }

    // ---- the task's conversation -------------------------------------------------------------

    public function testATaskHasItsConversationInTheSidebarFromTheMomentItIsSaved(): void
    {
        $manager = $this->manager();
        $manager->start();
        $task = $manager->save($this->task());

        self::assertNotNull($task->sessionFile);
        self::assertFileExists($task->sessionFile);
        self::assertStringStartsWith(SessionManager::directory($this->dir), $task->sessionFile, 'in its folder\'s sessions');
        self::assertSame('Morning brief', SessionManager::open($task->sessionFile)->getSessionName());
        self::assertSame([basename($task->sessionFile) => 'Morning brief'], $manager->sessionTasks(), 'the sidebar\'s clock');
        self::assertSame($task->sessionFile, $this->manager()->list()[0]['sessionFile'] ?? null, 'kept in the tasks file');
    }

    public function testEveryRunIsATurnInTheSameConversation(): void
    {
        Async::run(function (): void {
            $manager = $this->manager();
            $manager->start();
            $task = $manager->save($this->task(['schedule' => 'manual', 'cron' => null]));

            foreach ([1, 2] as $n) {
                $manager->runNow($task->id);
                $this->until(static fn (): bool => count($manager->runs($task->id)) === $n && $manager->runs($task->id)[0]['status'] === ScheduleManager::DONE, "run {$n}");
            }

            self::assertSame([$task->sessionFile, $task->sessionFile], array_column($manager->runs($task->id), 'sessionFile'));
        });
    }

    public function testAnEditKeepsTheConversationAndAnotherFolderStartsOneThere(): void
    {
        $manager = $this->manager();
        $manager->start();
        $first = $manager->save($this->task());

        $renamed = $manager->save($this->task(['id' => $first->id, 'name' => 'Evening brief', 'sessionFile' => '/etc/passwd']));
        self::assertSame($first->sessionFile, $renamed->sessionFile, 'the same conversation, and not one a client names');

        mkdir($this->dir . '/elsewhere');
        $moved = $manager->save($this->task(['id' => $first->id, 'cwd' => $this->dir . '/elsewhere']));
        self::assertNotSame($first->sessionFile, $moved->sessionFile);
        self::assertStringStartsWith(SessionManager::directory($this->dir . '/elsewhere'), (string) $moved->sessionFile);
        self::assertFileExists((string) $first->sessionFile, 'the old one is a conversation like any other, and stays');
    }

    public function testAConversationThatWasDeletedIsStartedAgainAtTheNextRun(): void
    {
        Async::run(function (): void {
            $manager = $this->manager();
            $manager->start();
            $task = $manager->save($this->task(['schedule' => 'manual', 'cron' => null]));
            unlink((string) $task->sessionFile);

            $manager->runNow($task->id);
            $this->until(static fn (): bool => ($manager->runs($task->id)[0]['status'] ?? null) === ScheduleManager::DONE, 'the run');

            $now = $manager->list()[0]['sessionFile'];
            self::assertNotSame($task->sessionFile, $now);
            self::assertFileExists($now);
            self::assertSame($now, self::lastRun($manager, $task->id)['sessionFile']);
        });
    }

    public function testARunThatFindsItsConversationBusyIsSkipped(): void
    {
        Async::run(function (): void {
            $manager = $this->manager();
            $manager->start();
            $task = $manager->save($this->task(['schedule' => 'manual', 'cron' => null]));

            // Somebody is in the middle of a turn in the task's conversation — parked on a question.
            $theirs = end($this->pools)->open($this->dir, (string) $task->sessionFile);
            $theirs->client->prompt('ask: mine');
            $this->until(static fn (): bool => $theirs->running, 'their turn to start');

            $manager->runNow($task->id);
            $this->until(static fn (): bool => ($manager->runs($task->id)[0]['status'] ?? null) === ScheduleManager::SKIPPED, 'the run to be let go');
            self::assertSame('Its conversation was busy with another turn.', self::lastRun($manager, $task->id)['error']);
        });
    }

    public function testAFinishedRunIsUnreadUntilItsConversationIsOpened(): void
    {
        Async::run(function (): void {
            $manager = $this->manager();
            $manager->start();
            $task = $manager->save($this->task(['schedule' => 'manual', 'cron' => null]));
            self::assertSame([], $manager->unread());
            self::assertFalse($manager->list()[0]['unread']);

            $manager->runNow($task->id);
            self::assertSame([], $manager->unread(), 'not while it is going');
            $this->until(static fn (): bool => ($manager->runs($task->id)[0]['status'] ?? null) === ScheduleManager::DONE, 'the run');

            $file = basename((string) $task->sessionFile);
            self::assertSame([$file => true], $manager->unread());
            self::assertTrue($manager->list()[0]['unread']);

            $changes = $this->changes;
            $manager->markSeen('some-other.jsonl');
            self::assertSame($changes, $this->changes, 'a conversation no task has changes nothing');

            $manager->markSeen($file);
            self::assertSame([], $manager->unread());
            self::assertSame($changes + 1, $this->changes, 'every page hears it');
            self::assertSame([], $this->manager()->unread(), 'kept in the tasks file');

            $manager->markSeen($file);
            self::assertSame($changes + 1, $this->changes, 'read twice is one change');
        });
    }

    public function testRunsFromBeforeUnreadWasKeptCountAsRead(): void
    {
        file_put_contents($this->dir . '/scheduled-tasks.json', json_encode([
            'tasks' => [[...$this->task(), 'id' => 'told', 'createdAt' => self::NINE_AM, 'anchorAt' => self::NINE_AM, 'sessionFile' => $this->dir . '/x.jsonl']],
            'runs' => ['told' => [['id' => 'r1', 'status' => 'done', 'startedAt' => self::NINE_AM, 'finishedAt' => self::NINE_AM]]],
        ]));

        $manager = $this->manager();
        $manager->start();
        self::assertSame([], $manager->unread());
    }

    public function testAHookHandledPromptFinishesWithoutWaitingForAgentSettled(): void
    {
        Async::run(function (): void {
            $manager = $this->manager();
            $manager->start();
            $id = $manager->save($this->task(['prompt' => 'handled:']))->id;
            $manager->runNow($id);
            $this->until(fn (): bool => $manager->runs($id)[0]['status'] === ScheduleManager::DONE, 'the handled prompt');
            self::assertFalse($manager->list()[0]['running']);
        });
    }

    public function testATurnThatEndsInAnErrorIsAFailedRunThatSaysWhy(): void
    {
        Async::run(function (): void {
            $manager = $this->manager();
            $manager->start();
            $id = $manager->save($this->task(['prompt' => 'fail: on purpose']))->id;

            $manager->runNow($id);
            $this->until(static fn (): bool => ($manager->runs($id)[0]['status'] ?? null) === ScheduleManager::ERROR, 'the failure');

            self::assertSame('boom', self::lastRun($manager, $id)['error']);
        });
    }

    public function testAFolderThatHasGoneIsAFailedRunAndNotASilentOne(): void
    {
        Async::run(function (): void {
            $manager = $this->manager();
            $manager->start();
            $gone = $this->dir . '/gone';
            mkdir($gone);
            $id = $manager->save($this->task(['cwd' => $gone]))->id;
            rmdir($gone);

            $manager->runNow($id);
            $this->until(static fn (): bool => ($manager->runs($id)[0]['status'] ?? null) === ScheduleManager::ERROR, 'the failure');

            self::assertStringContainsString('Could not start the agent', self::lastRun($manager, $id)['error']);
        });
    }

    /** What a phone is pushed (`HttpServer::pushRun()`): each run once, as it comes to how it went. */
    public function testARunIsToldOnceWhenItIsDoneFailsOrWaitsForAnAnswer(): void
    {
        Async::run(function (): void {
            $told = [];
            $manager = $this->manager(onFinished: static function (ScheduledTask $task, array $run) use (&$told): void {
                $told[] = [$task->name, $run['status'], $run['error'] ?? null];
            });
            $manager->start();
            $done = $manager->save($this->task())->id;
            $failed = $manager->save($this->task(['name' => 'Broken', 'prompt' => 'fail: on purpose']))->id;
            $asking = $manager->save($this->task(['name' => 'Asking', 'prompt' => 'ask: may I?']))->id;

            foreach ([$done, $failed, $asking] as $i => $id) {
                $manager->runNow($id);
                $this->until(static function () use (&$told, $i): bool {
                    return count($told) === $i + 1;
                }, "run {$i}");
            }
            Async::delay(0.1);

            usort($told, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
            self::assertSame([
                ['Asking', ScheduleManager::NEEDS_INPUT, null],
                ['Broken', ScheduleManager::ERROR, 'boom'],
                ['Morning brief', ScheduleManager::DONE, null],
            ], $told);
        });
    }

    // ---- a question nobody is there to answer ----------------------------------------------

    public static function lostWorkers(): iterable
    {
        yield 'stopped responding' => ['deaf'];
        yield 'process exited' => ['exit'];
        yield 'answers probes but never progresses' => ['silent'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lostWorkers')]
    public function testALostWorkerIsReplacedWithoutResendingItsPrompt(string $mode): void
    {
        Async::run(function () use ($mode): void {
            $manager = $this->manager(timeout: 0.4, tick: $mode === 'silent' ? 0.002 : 0.02);
            $manager->start();
            $task = $manager->save($this->task(['prompt' => "stall: {$mode}"]));
            $manager->runNow($task->id);
            $this->until(fn (): bool => ($this->pools[0]->all()[0]->running ?? false), 'the stuck turn');
            $run = self::lastRun($manager, $task->id);
            // The fixture speaks RPC but does not persist messages. Write the real recovery receipt.
            $file = SessionManager::open($run['sessionFile']);
            $file->appendCustomEntry(AgentSession::REQUEST_ENTRY, ['requestId' => 'schedule:' . $run['id']]);
            $file->append(new UserMessage($task->prompt));
            $child = $this->pools[0]->all()[0];
            if ($mode === 'exit') {
                $child->client->relay(['type' => 'die']);
            }
            $this->until(fn (): bool => !$manager->list()[0]['running'], 'a replacement to finish');
            $after = self::lastRun($manager, $task->id);
            self::assertSame(ScheduleManager::DONE, $after['status'], $after['error'] ?? '');
            self::assertSame($run['id'], $after['id']);
            self::assertArrayHasKey('workerRestartedAt', $after);
            self::assertFalse($child->client->isRunning());
            self::assertCount(2, $this->spawned);
            self::assertCount(1, $manager->runs($task->id));
        });
    }

    public function testAStallWithoutAReceiptFailsButDoesNotBlockTheNextOccurrence(): void
    {
        Async::run(function (): void {
            $manager = $this->manager(timeout: 0.4);
            $manager->start();
            $task = $manager->save($this->task(['prompt' => 'stall: deaf']));
            $manager->runNow($task->id);
            $this->until(fn (): bool => !$manager->list()[0]['running'], 'unverified stall to fail');
            self::assertSame(ScheduleManager::ERROR, self::lastRun($manager, $task->id)['status']);
            self::assertStringContainsString('No matching prompt', self::lastRun($manager, $task->id)['error']);
            $manager->save([...$task->toArray(), 'prompt' => 'working again']);
            $this->now += 86_400_000;
            $this->until(fn (): bool => self::lastRun($manager, $task->id)['status'] === ScheduleManager::DONE, 'tomorrow');
            self::assertCount(2, $this->spawned);
        });
    }

    public function testAReplacementIsBoundedAndAWaitingQuestionHasNoExpiry(): void
    {
        Async::run(function (): void {
            $manager = $this->manager(tick: 0.001);
            $manager->start();
            $task = $manager->save($this->task(['prompt' => 'ask: ASK_ON_RESUME']));
            $manager->runNow($task->id);
            $this->until(fn (): bool => self::lastRun($manager, $task->id)['status'] === ScheduleManager::NEEDS_INPUT, 'a question');
            $run = self::lastRun($manager, $task->id);
            $file = SessionManager::open($run['sessionFile']);
            $file->appendCustomEntry(AgentSession::REQUEST_ENTRY, ['requestId' => 'schedule:' . $run['id']]);
            $file->append(new UserMessage($task->prompt));
            $this->pools[0]->all()[0]->client->relay(['type' => 'die']);
            $this->until(fn (): bool => count($this->spawned) === 2 && self::lastRun($manager, $task->id)['status'] === ScheduleManager::NEEDS_INPUT, 'the resumed question');
            $slow = $manager->save($this->task(['prompt' => 'stall: silent']));
            $manager->runNow($slow->id);
            $this->until(fn (): bool => ($this->pools[0]->find($slow->cwd, $slow->sessionFile)?->running === true), 'another long turn');
            $working = $this->pools[0]->find($slow->cwd, $slow->sessionFile);
            // Let more than 360 maintenance ticks elapse, without sleeping for six hours.
            $ticks = 0;
            $timer = Loop::get()->repeat(0.001, static function () use (&$ticks, $manager, $working): void {
                if (++$ticks % 40 === 0) {
                    $manager->observe($working, ['type' => 'tool_execution_update']);
                }
            });
            $this->until(static function () use (&$ticks): bool {
                return $ticks > 365;
            }, 'the inactivity limit');
            Loop::get()->cancel($timer);
            self::assertSame(ScheduleManager::RUNNING, self::lastRun($manager, $slow->id)['status']);
            self::assertSame(ScheduleManager::NEEDS_INPUT, self::lastRun($manager, $task->id)['status']);
            $this->pools[0]->all()[0]->client->relay(['type' => 'die']);
            $this->until(fn (): bool => !$manager->list()[0]['running'], 'the second loss to stop retrying');
            self::assertSame(ScheduleManager::ERROR, self::lastRun($manager, $task->id)['status']);
            self::assertCount(3, $this->spawned);
        });
    }

    public function testAQuestionParksTheRunUntilSomebodyAnswersIt(): void
    {
        Async::run(function (): void {
            $manager = $this->manager();
            $manager->start();
            $id = $manager->save($this->task(['prompt' => 'ask: may I?']))->id;

            $manager->runNow($id);
            $this->until(static fn (): bool => ($manager->runs($id)[0]['status'] ?? null) === ScheduleManager::NEEDS_INPUT, 'the question');

            self::assertTrue($manager->list()[0]['running']);

            $this->expectExceptionObject(new InvalidArgumentException('This task is already running.'));
            $manager->runNow($id);
        });
    }

    public function testAnOccurrenceWhileTheLastRunIsStillGoingIsWrittenDownAsSkipped(): void
    {
        Async::run(function (): void {
            $manager = $this->manager();
            $manager->start();
            $id = $manager->save($this->task(['prompt' => 'ask: may I?']))->id;

            $manager->runNow($id);
            $this->until(static fn (): bool => ($manager->runs($id)[0]['status'] ?? null) === ScheduleManager::NEEDS_INPUT, 'the question');

            $this->now = self::NINE_AM + 86_400_000;
            $this->until(static fn (): bool => ($manager->runs($id)[0]['status'] ?? null) === ScheduleManager::SKIPPED, 'the skip');

            self::assertSame('The previous run was still going.', self::lastRun($manager, $id)['error']);
            self::assertSame(ScheduleManager::NEEDS_INPUT, $manager->runs($id)[1]['status']);
            $summary = $manager->list()[0];
            self::assertSame(ScheduleManager::SKIPPED, $summary['lastRun']['status']);
            self::assertSame($manager->runs($id)[1], $summary['lastExecution']);

            $this->pools[0]->all()[0]->client->relay(['type' => 'extension_ui_response', 'id' => 'q1', 'confirmed' => true]);
            $this->until(fn (): bool => !$manager->list()[0]['running'], 'the waiting run to finish');
            self::assertSame(ScheduleManager::DONE, $manager->list()[0]['lastExecution']['status']);
            self::assertSame(ScheduleManager::SKIPPED, $manager->runs($id)[0]['status']);
        });
    }

    public function testAPermissionEditOnlyAffectsTheNextRun(): void
    {
        Async::run(function (): void {
            $manager = $this->manager();
            $manager->start();
            foreach (['ask' => 'auto', 'auto' => 'ask'] as $original => $edited) {
                $task = $manager->save($this->task(['prompt' => 'ask: may I?', 'permissionMode' => $original]));
                $manager->runNow($task->id);
                // The run is already registered, but its child has not asked for confirmation yet.
                $manager->save([...$task->toArray(), 'permissionMode' => $edited]);
                foreach ([$original, $edited] as $i => $mode) {
                    if ($i === 1) {
                        $manager->runNow($task->id);
                    }
                    $this->until(fn (): bool => self::lastRun($manager, $task->id)['status'] !== ScheduleManager::RUNNING, 'the confirmation');
                    $run = self::lastRun($manager, $task->id);
                    self::assertSame($mode === 'ask' ? ScheduleManager::NEEDS_INPUT : ScheduleManager::DONE, $run['status']);
                    self::assertSame($mode, $run['permissionMode']);
                    if ($mode === 'ask') {
                        $child = $this->pools[0]->find($task->cwd, $task->sessionFile);
                        $child->client->relay(['type' => 'extension_ui_response', 'id' => 'q1', 'confirmed' => true]);
                        $this->until(fn (): bool => self::lastRun($manager, $task->id)['status'] === ScheduleManager::DONE, 'the approved run');
                    }
                }
            }
        });
    }

    public function testFiftySkippedOccurrencesDoNotEvictTheRunWaitingForInput(): void
    {
        Async::run(function (): void {
            $manager = $this->manager();
            $manager->start();
            $id = $manager->save($this->task(['prompt' => 'ask: may I?', 'cron' => '* * * * *']))->id;
            $manager->runNow($id);
            $this->until(fn (): bool => $manager->runs($id)[0]['status'] === ScheduleManager::NEEDS_INPUT, 'the question');
            $waiting = $manager->runs($id)[0];
            for ($i = 0; $i < ScheduleManager::MAX_RUNS; $i++) {
                $this->now += 60_000;
                $this->until(fn (): bool => $manager->runs($id)[0]['startedAt'] === $this->now, 'the skip');
            }

            $runs = $manager->runs($id);
            self::assertCount(ScheduleManager::MAX_RUNS, $runs);
            self::assertSame($waiting, $runs[array_key_last($runs)]);
        });
    }

    public function testAnImpossibleCronCannotDisarmAnotherTriggerSilently(): void
    {
        $manager = $this->manager();
        $manager->start();
        $original = $manager->save($this->task());
        try {
            $manager->save($this->task(['id' => $original->id, 'triggers' => [
                ['type' => 'once', 'runAt' => $this->now + 60_000], ['type' => 'cron', 'cron' => '0 0 30 2 *'],
            ]]));
            self::fail('Expected the impossible date to be refused.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('never matches', $e->getMessage());
        }
        self::assertSame($original->nextRunAt(), $manager->list()[0]['nextRunAt']);
    }

    public function testTheQuestionIsKeptForWhoeverOpensTheConversationAndAnAnswerCarriesOn(): void
    {
        Async::run(function (): void {
            $managed = null;
            $manager = null;
            $pool = new SessionPool(
                spawn: static fn (string $cwd, ?string $file): RpcClient => new RpcClient(cwd: $cwd, binary: self::FAKE, timeout: 5.0),
                onEvent: static function (ManagedSession $m, array $event) use (&$manager, &$managed): void {
                    $managed = $m;
                    $manager?->observe($m, $event);
                },
                idleTtl: 0.2,
            );
            $manager = new ScheduleManager($pool, static fn () => null, $this->dir, fn (): int => $this->now, 0.02);
            $this->pools[] = $pool;
            $this->managers[] = $manager;
            $manager->start();
            $id = $manager->save($this->task(['prompt' => 'ask: may I?']))->id;

            $manager->runNow($id);
            $this->until(static fn (): bool => ($manager->runs($id)[0]['status'] ?? null) === ScheduleManager::NEEDS_INPUT, 'the question');

            self::assertSame(['q1'], array_keys($managed->pendingUi));
            self::assertSame('confirm', $managed->pendingUi['q1']['method']);

            $managed->client->relay(['type' => 'extension_ui_response', 'id' => 'q1', 'confirmed' => true]);
            $this->until(static fn (): bool => ($manager->runs($id)[0]['status'] ?? null) === ScheduleManager::DONE, 'the run to finish');

            self::assertSame([], $managed->pendingUi, 'a settled turn has nothing left to ask');
        });
    }

    // ---- saving --------------------------------------------------------------------------------

    public function testATimeThatHasPassedIsRefused(): void
    {
        $manager = $this->manager();
        $manager->start();

        $this->expectExceptionObject(new InvalidArgumentException('That time has already passed.'));
        $manager->save($this->task(['schedule' => 'once', 'runAt' => self::NINE_AM - 1]));
    }

    public function testAnExpressionThatIsNotOneIsRefusedNamingTheField(): void
    {
        $manager = $this->manager();
        $manager->start();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('hour field is out of range');
        $manager->save($this->task(['cron' => '0 25 * * *']));
    }

    public function testSavingCountsFromNowSoAnEditIsNeverACatchUpRun(): void
    {
        $manager = $this->manager();
        $manager->start();
        $task = $manager->save($this->task());

        $this->now = self::NINE_AM + 3 * 86_400_000 + 1;
        $manager->save([...$task->toArray(), 'name' => 'Renamed']);

        self::assertSame(self::NINE_AM + 4 * 86_400_000, $manager->list()[0]['nextRunAt']);
        self::assertSame($task->createdAt, $manager->list()[0]['createdAt'], 'an edit keeps when it was made');
    }

    public function testATaskOffHasNoNextRunAndOnAgainCountsFromNow(): void
    {
        $manager = $this->manager();
        $manager->start();
        $id = $manager->save($this->task())->id;

        $manager->setEnabled($id, false);
        self::assertNull($manager->list()[0]['nextRunAt']);

        $this->now = self::NINE_AM + 5 * 86_400_000 + 1;
        $manager->setEnabled($id, true);
        self::assertSame(self::NINE_AM + 6 * 86_400_000, $manager->list()[0]['nextRunAt']);
    }

    public function testEveryChangeIsToldToThePage(): void
    {
        $manager = $this->manager();
        $manager->start();
        $id = $manager->save($this->task())->id;
        $manager->setEnabled($id, false);
        $manager->delete($id);

        self::assertSame(3, $this->changes);
        self::assertSame([], $manager->list());
    }

    // ---- the file ------------------------------------------------------------------------------

    public function testTheTasksSurviveARestart(): void
    {
        $manager = $this->manager();
        $manager->start();
        $manager->save($this->task());
        $manager->stop();

        $again = $this->manager();
        $again->start();

        self::assertSame('Morning brief', $again->list()[0]['name']);
    }

    public function testARunTheLastServerLeftGoingIsAFailureNotAForeverSpinner(): void
    {
        file_put_contents($this->dir . '/scheduled-tasks.json', json_encode([
            'tasks' => [ScheduledTask::fromArray($this->task(['id' => 'tx']))->toArray()],
            'runs' => ['tx' => [['id' => 'r1', 'trigger' => 'schedule', 'status' => 'running', 'startedAt' => 1]]],
        ]));

        $manager = $this->manager();
        $manager->start();

        self::assertSame(ScheduleManager::ERROR, self::lastRun($manager, 'tx')['status']);
        self::assertSame('The server stopped before this run wrote anything to carry on from.', self::lastRun($manager, 'tx')['error']);
        self::assertFalse($manager->list()[0]['running']);
    }

    /** A run the last server left going, whose conversation reads `$saved`, as the file records it. */
    private function leftGoing(string $saved, string $status = 'running', string $receipt = 'schedule:r1'): string
    {
        $session = SessionManager::create($this->dir);
        $session->persist();
        $session->appendCustomEntry(AgentSession::REQUEST_ENTRY, ['requestId' => $receipt]);
        $session->append(new UserMessage($saved));
        $file = $session->path;
        file_put_contents($this->dir . '/scheduled-tasks.json', json_encode([
            'tasks' => [ScheduledTask::fromArray($this->task(['id' => 'tx']))->toArray()],
            'runs' => ['tx' => [['id' => 'r1', 'trigger' => 'schedule', 'status' => $status, 'startedAt' => 1, 'sessionFile' => $file, 'cwd' => $this->dir]]],
        ]));

        return $file;
    }

    public function testARunWhoseConversationWasWrittenIsCarriedOnFromItAfterARestart(): void
    {
        Async::run(function (): void {
            $file = $this->leftGoing("{\"type\":\"session\"}\n");
            $manager = $this->manager();
            $manager->start();

            self::assertSame(ScheduleManager::RUNNING, self::lastRun($manager, 'tx')['status']);
            self::assertArrayHasKey('resumedAt', self::lastRun($manager, 'tx'));

            $this->until(static fn (): bool => (self::lastRun($manager, 'tx')['status'] ?? null) === ScheduleManager::DONE, 'the run to be carried on');

            self::assertNull(self::lastRun($manager, 'tx')['error']);
            self::assertSame($file, self::lastRun($manager, 'tx')['sessionFile']);
        });
    }

    public static function resumedPermissions(): iterable
    {
        yield 'old run never presumed automatic' => [null, 'auto', ScheduleManager::NEEDS_INPUT];
        yield 'ask remains ask' => ['ask', 'auto', ScheduleManager::NEEDS_INPUT];
        yield 'auto remains auto' => ['auto', 'ask', ScheduleManager::DONE];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('resumedPermissions')]
    public function testRecoveryUsesOnlyThePermissionSavedWithTheRun(?string $snapshot, string $taskMode, string $expected): void
    {
        Async::run(function () use ($snapshot, $taskMode, $expected): void {
            $this->leftGoing('ASK_ON_RESUME');
            $path = $this->dir . '/scheduled-tasks.json';
            $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $data['tasks'][0]['permissionMode'] = $taskMode;
            if ($snapshot !== null) {
                $data['runs']['tx'][0]['permissionMode'] = $snapshot;
            }
            file_put_contents($path, json_encode($data, JSON_THROW_ON_ERROR));
            $manager = $this->manager();
            $manager->start();
            $this->until(fn (): bool => self::lastRun($manager, 'tx')['status'] !== ScheduleManager::RUNNING, 'the resumed confirmation');
            self::assertSame($expected, self::lastRun($manager, 'tx')['status']);
        });
    }

    public function testARunParkedOnAQuestionIsCarriedOnToo(): void
    {
        Async::run(function (): void {
            $this->leftGoing("{\"type\":\"session\"}\n", 'needs_input');
            $manager = $this->manager();
            $manager->start();

            self::assertSame(ScheduleManager::RUNNING, self::lastRun($manager, 'tx')['status']);
            $this->until(static fn (): bool => (self::lastRun($manager, 'tx')['status'] ?? null) === ScheduleManager::DONE, 'the run to be carried on');
            self::assertNull(self::lastRun($manager, 'tx')['error']);
        });
    }

    public function testAnEarlierRunsAnswerIsNotCreditedToANewRun(): void
    {
        Async::run(function (): void {
            $this->leftGoing('FINISHED', receipt: 'schedule:previous');
            $manager = $this->manager();
            $manager->start();
            $this->until(fn (): bool => self::lastRun($manager, 'tx')['status'] === ScheduleManager::ERROR, 'missing receipt');
            self::assertSame([], $this->spawned);
        });
    }

    public function testAReceiptWrittenBeforeTheUserMessageCannotClaimThePreviousAnswer(): void
    {
        Async::run(function (): void {
            $file = $this->leftGoing('FINISHED', receipt: 'schedule:previous');
            SessionManager::open($file)->appendCustomEntry(AgentSession::REQUEST_ENTRY, ['requestId' => 'schedule:r1']);
            $manager = $this->manager();
            $manager->start();
            $this->until(fn (): bool => self::lastRun($manager, 'tx')['status'] === ScheduleManager::ERROR, 'missing prompt');
            self::assertSame([], $this->spawned);
        });
    }

    public function testAConversationThatHadAlreadyAnsweredIsAFinishedRun(): void
    {
        Async::run(function (): void {
            $this->leftGoing("FINISHED\n");
            $manager = $this->manager();
            $manager->start();

            $this->until(static fn (): bool => (self::lastRun($manager, 'tx')['status'] ?? null) === ScheduleManager::DONE, 'the run to be marked done');
            self::assertNull(self::lastRun($manager, 'tx')['error']);
            self::assertFalse($manager->list()[0]['running']);
        });
    }

    public function testARunTheChildRefusesIsAFailureThatSaysWhyAndIsNotRunAgain(): void
    {
        Async::run(function (): void {
            $this->leftGoing("NOTHING\n");
            $manager = $this->manager();
            $manager->start();

            $this->until(static fn (): bool => (self::lastRun($manager, 'tx')['status'] ?? null) === ScheduleManager::ERROR, 'the run to fail');

            self::assertStringStartsWith('Not carried on after the server stopped: ', self::lastRun($manager, 'tx')['error']);
            self::assertStringContainsString('nothing in this session', self::lastRun($manager, 'tx')['error']);
        });
    }

    public function testARunWhoseTaskIsGoneIsNotCarriedOn(): void
    {
        $file = $this->dir . '/left-going.jsonl';
        file_put_contents($file, "{\"type\":\"session\"}\n");
        file_put_contents($this->dir . '/scheduled-tasks.json', json_encode([
            'tasks' => [],
            'runs' => ['gone' => [['id' => 'r1', 'trigger' => 'schedule', 'status' => 'running', 'startedAt' => 1, 'sessionFile' => $file]]],
        ]));

        $manager = $this->manager();
        $manager->start();

        self::assertSame(ScheduleManager::ERROR, $manager->runs('gone')[0]['status']);
    }

    public function testAnEntryThatNoLongerReadsIsReportedAndKept(): void
    {
        $broken = ['id' => 'tb', 'name' => 'Old', 'prompt' => 'x', 'cwd' => '/nowhere/at/all', 'schedule' => 'manual', 'timezone' => 'UTC'];
        file_put_contents($this->dir . '/scheduled-tasks.json', json_encode(['tasks' => [$broken], 'runs' => []]));

        $manager = $this->manager();
        $manager->start();
        $manager->save($this->task());

        self::assertSame(["Old: The folder '/nowhere/at/all' does not exist."], $manager->problems());
        $written = json_decode((string) file_get_contents($this->dir . '/scheduled-tasks.json'), true);
        self::assertContains($broken, $written['tasks'], 'saving the others does not delete it');
    }

    public function testAFileThatIsNotJsonStopsTheScheduleAndSaysWhere(): void
    {
        file_put_contents($this->dir . '/scheduled-tasks.json', '{not json');

        $manager = $this->manager();
        try {
            $manager->start();
            self::fail('Expected an invalid schedule file to be refused.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('scheduled-tasks.json is not JSON', $e->getMessage());
        }

        self::assertNull(ScheduleManager::owner($this->dir), 'a failed startup must release the lock');
        file_put_contents($this->dir . '/scheduled-tasks.json', '{"tasks":[],"runs":{}}');
        $manager->start();
        self::assertTrue($manager->owns(), 'startup can be retried after repairing the file');
    }

    public function testASecondServerShowsTheTasksAndRefusesToChangeThem(): void
    {
        $owner = $this->manager();
        $owner->start();
        $owner->save($this->task());

        $other = $this->manager();
        $other->start();

        self::assertTrue($owner->owns());
        self::assertFalse($other->owns());
        self::assertSame('Morning brief', $other->list()[0]['name']);

        $this->expectExceptionObject(new RuntimeException('Another pig web server is running the scheduled tasks; change them there.'));
        $other->save($this->task());
    }

    public function testHandoffCannotWriteBackASnapshotReadUnderThePreviousOwner(): void
    {
        $first = $this->manager();
        $first->start();
        $who = new User('account-id', 'account', false);
        $task = $first->save($this->task(), $who);

        // While the second server validates the snapshot it just read, the owner edits and exits.
        $second = $this->manager(elsewhere: function () use ($first, $who, $task): bool {
            if ($first->owns()) {
                $first->save([...$task->toArray(), 'prompt' => 'updated at handoff'], $who);
                $first->stop();
            }
            return false;
        });
        $second->start();
        $second->stop();

        $next = $this->manager();
        $next->start();
        self::assertSame('updated at handoff', $next->list()[0]['prompt']);
    }

    public function testOnlyOneLiveStandbyTakesOverAndCatchesUpFromTheLastSave(): void
    {
        Async::run(function (): void {
            $owner = $this->manager();
            $first = $this->manager('http://first');
            $second = $this->manager('http://second');
            $stopped = $this->manager();
            foreach ([$owner, $stopped, $first, $second] as $server) {
                $server->start();
            }
            $stopped->stop();
            $id = $owner->save($this->task())->id;
            $owner->stop();
            $this->now += 7 * 86_400_000;
            $this->until(fn (): bool => $first->owns() || $second->owns(), 'an automatic handoff');
            [$winner, $other] = $first->owns() ? [$first, $second] : [$second, $first];
            self::assertFalse($other->owns());
            self::assertFalse($stopped->owns());
            self::assertSame($winner === $first ? 'http://first' : 'http://second', ScheduleManager::owner($this->dir)['url']);
            $this->until(fn (): bool => (self::lastRun($winner, $id)['status'] ?? null) === ScheduleManager::DONE, 'one catch-up');
            $winner->stop();
            $this->until($other->owns(...), 'a second automatic handoff');
            self::assertCount(1, $other->runs($id));
            self::assertCount(1, $this->spawned);
        });
    }

    public function testAStandbyDoesNotContinueAnIdleChildWithAnOutdatedBranch(): void
    {
        Async::run(function (): void {
            $owner = $this->manager();
            $other = $this->manager();
            $owner->start();
            $other->start();
            $file = $this->leftGoing('recover the new turn');
            $old = $this->pools[1]->open($this->dir, $file);
            $owner->stop();
            $this->until($other->owns(...), 'handoff with an open tab');
            $this->until(fn (): bool => self::lastRun($other, 'tx')['status'] === ScheduleManager::DONE, 'fresh session');
            self::assertFalse($old->client->isRunning());
            self::assertCount(2, $this->spawned);
        });
    }

    public function testTheLockIsHeldWhileTheOldChildrenAreWindingDown(): void
    {
        Async::run(function (): void {
            $owner = $this->manager();
            $other = $this->manager();
            $owner->start();
            $other->start();
            $owner->stop(static function () use ($other): void {
                Async::delay(0.08);
                self::assertFalse($other->owns());
            });
            $this->until($other->owns(...), 'handoff after the drain');
        });
    }

    private function unreliableStore(): ScheduleStore
    {
        return new class implements ScheduleStore {
            public bool $broken = false;
            public array $saved = [];

            public function load(): array
            {
                return ['tasks' => [], 'runs' => []];
            }

            public function save(array $tasks, array $runs): void
            {
                if ($this->broken) {
                    throw new RuntimeException('Temporarily unavailable');
                }
                $this->saved = $runs;
            }
        };
    }

    public function testAResultWriteIsRetriedWithoutExecutingTheTaskAgain(): void
    {
        Async::run(function (): void {
            $store = $this->unreliableStore();
            $manager = $this->manager(store: $store);
            $manager->start();
            $task = $manager->save($this->task(['prompt' => 'ask: save result']));
            $manager->runNow($task->id);
            $this->until(fn (): bool => self::lastRun($manager, $task->id)['status'] === ScheduleManager::NEEDS_INPUT, 'the question');
            $store->broken = true;
            $managed = $this->pools[0]->all()[0];
            try {
                $manager->observe($managed, ['type' => 'agent_settled']);
                self::fail('The write was not rejected');
            } catch (RuntimeException $e) {
                self::assertSame('Temporarily unavailable', $e->getMessage());
            }
            $store->broken = false;
            $this->until(fn (): bool => $store->saved[$task->id][0]['status'] === ScheduleManager::DONE, 'the result to be saved');
            self::assertCount(1, $this->spawned);
            self::assertCount(1, $store->saved[$task->id]);
        });
    }

    public function testAnOccurrenceIsNotLostWhenItsFirstSaveFails(): void
    {
        Async::run(function (): void {
            $store = $this->unreliableStore();
            $manager = $this->manager(store: $store);
            $manager->start();
            $task = $manager->save($this->task(['schedule' => 'once', 'runAt' => $this->now + 1000]));
            $store->broken = true;
            $errors = [];
            Loop::get()->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
                $errors[] = $error->getMessage();
            });
            $this->now += 1000;
            try {
                $this->until(static function () use (&$errors): bool {
                    return $errors !== [];
                }, 'the store to reject the launch');
            } finally {
                Loop::get()->setErrorHandler(null);
                $store->broken = false;
            }
            Async::delay(0.001); // Assert on a new dispatch, outside the temporary loop handler.
            self::assertSame(['Temporarily unavailable'], $errors);
            self::assertSame([], $this->spawned);
            self::assertSame([], $manager->runs($task->id), 'no phantom running record');
            $this->until(fn (): bool => (self::lastRun($manager, $task->id)['status'] ?? null) === ScheduleManager::DONE, 'the retried trigger');
            self::assertCount(1, $this->spawned);
            self::assertFalse($manager->list()[0]['enabled']);
        });
    }

    public function testARepairedScheduleIsRetriedWithoutRestartingWeb(): void
    {
        Async::run(function (): void {
            $path = $this->dir . '/scheduled-tasks.json';
            file_put_contents($path, '{');
            $manager = $this->manager();
            try {
                $manager->start();
                self::fail('Accepted an invalid schedule');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('scheduled-tasks.json', $error->getMessage());
            }
            self::assertSame('{', file_get_contents($path));
            file_put_contents($path, json_encode(['tasks' => [$this->task(['id' => 'restored'])], 'runs' => []]));
            $this->until($manager->owns(...), 'automatic retry after repair');
            self::assertSame('restored', $manager->list()[0]['id']);
        });
    }

    public function testStoppingBeforeTheLaunchFiberRunsCannotSendAnOldPrompt(): void
    {
        Async::run(function (): void {
            $owner = $this->manager();
            $owner->start();
            $id = $owner->save($this->task())->id;
            $owner->runNow($id);
            $owner->stop();
            $next = $this->manager();
            $next->start();
            Async::delay(0.05);
            self::assertSame([], $this->spawned);
            self::assertSame(ScheduleManager::ERROR, self::lastRun($next, $id)['status']);
        });
    }

    public function testStoppingLetsAnotherServerTakeTheSchedule(): void
    {
        $first = $this->manager();
        $first->start();
        $first->stop();

        $second = $this->manager();
        $second->start();

        self::assertTrue($second->owns());
    }

    public function testTheOwnerSaysWhereItListensWhileItHoldsTheLock(): void
    {
        self::assertNull(ScheduleManager::owner($this->dir), 'no server');

        $first = $this->manager('http://127.0.0.1:8088');
        $first->start();
        self::assertSame(['url' => 'http://127.0.0.1:8088', 'pid' => getmypid()], ScheduleManager::owner($this->dir));

        $second = $this->manager('http://127.0.0.1:8090');
        $second->start();
        self::assertSame('http://127.0.0.1:8088', ScheduleManager::owner($this->dir)['url'] ?? null, 'the one that does not own it writes nothing');

        $first->stop();
        self::assertNull(ScheduleManager::owner($this->dir), 'the address left behind is not believed once the lock is let go');

        $older = $this->manager();
        $older->start();
        self::assertSame(['url' => null, 'pid' => null], ScheduleManager::owner($this->dir), 'a server that wrote no address: held, but nowhere to ask');
    }

    // ---- accounts ------------------------------------------------------------------------------

    public function testAnSshAccountsTaskIsInAFolderThereThatIsNotLookedForHere(): void
    {
        $bob = new User('bob-id', 'bob', false, User::SSH);
        $elsewhere = static fn (?string $owner): bool => $owner === 'bob-id';
        $manager = $this->manager(elsewhere: $elsewhere);
        $manager->start();

        $manager->save($this->task(['cwd' => '/home/bob/app']), $bob);
        try {
            $manager->save($this->task(['cwd' => '/home/bob/app']));
            $this->fail('the server\'s own task is in a folder here');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('does not exist', $e->getMessage());
        }
        $manager->stop();

        $again = $this->manager(elsewhere: $elsewhere);
        $again->start();
        self::assertSame(['/home/bob/app'], array_column($again->list($bob), 'cwd'), 'and it still reads after a restart');
    }

    public function testEachAccountSeesAndChangesOnlyItsOwnTasks(): void
    {
        $ada = new User('ada-id', 'ada', true);
        $bob = new User('bob-id', 'bob', false);
        $manager = $this->manager();
        $manager->start();

        $old = $manager->save($this->task(['name' => 'From before accounts']));
        $adas = $manager->save($this->task(['name' => 'Ada\'s']), $ada);
        $bobs = $manager->save($this->task(['name' => 'Bob\'s', 'owner' => 'ada-id']), $bob);
        $names = static fn (array $list): array => array_column($list, 'name');

        $this->assertSame('bob-id', $bobs->owner, 'whose a task is, is not the page\'s to say');
        $this->assertNull($old->owner);
        $this->assertSame(['Bob\'s'], $names($manager->list($bob)));
        $this->assertSame(['From before accounts', 'Ada\'s'], $names($manager->list($ada)), 'the admin\'s, and nobody\'s');
        $this->assertCount(3, $manager->list(), 'the server itself sees them all');

        $this->assertSame([], $manager->runs($adas->id, $bob));
        $this->assertSame([], $manager->sessionTaskIds($bob)[basename((string) $adas->sessionFile)] ?? []);
        $this->assertArrayHasKey(basename((string) $bobs->sessionFile), $manager->sessionTaskIds($bob));

        foreach ([
            static fn () => $manager->delete($adas->id, $bob),
            static fn () => $manager->runNow($adas->id, $bob),
            static fn () => $manager->setEnabled($adas->id, false, $bob),
            fn () => $manager->save(['id' => $adas->id, ...$this->task()], $bob),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('somebody else\'s task');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString("There is no task '{$adas->id}'", $e->getMessage());
            }
        }

        $this->assertSame('ada-id', $manager->save(['id' => $adas->id, ...$this->task(['name' => 'Renamed'])], $ada)->owner, 'a task changed stays whose it was');

        $manager->disableAllOf('bob-id');
        $this->assertFalse($manager->list($bob)[0]['enabled'], 'a removed account\'s tasks stop');
        $this->assertTrue($manager->list($ada)[1]['enabled']);
    }

    public function testARunStartsItsChildAsTheTasksOwner(): void
    {
        $bob = new User('bob-id', 'bob', false, User::DOCKER);
        $manager = $this->manager(environmentFor: static fn (?string $owner): array => $owner === null ? [] : ['PIG_SANDBOX_CONTAINER' => "pig-{$owner}"]);
        $manager->start();
        $task = $manager->save($this->task(), $bob);

        Async::run(function () use ($manager, $task, $bob): void {
            $manager->runNow($task->id, $bob);
            $this->until(fn (): bool => $this->spawned !== [], 'the child');
        });

        $this->assertSame(['owner' => 'bob-id', 'environment' => ['PIG_SANDBOX_CONTAINER' => 'pig-bob-id']], $this->spawned[0]);
    }

    public function testWithSessionsInADatabaseTheTasksAreKeptThereTakenOverFromTheFileOnce(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('needs pdo_sqlite');
        }

        // The tasks of before, in the file.
        $before = $this->manager();
        $before->start();
        $old = $before->save($this->task(['name' => 'From the file']));
        $before->stop();
        $this->assertFileExists("{$this->dir}/scheduled-tasks.json");

        $db = Databases::open("sqlite:{$this->dir}/pig.db");
        $sessions = new SqlSessionStore($db);
        SessionManager::useSessionStore($sessions);

        try {
            $manager = $this->manager(store: new SqlScheduleStore($db, "{$this->dir}/scheduled-tasks.json"));
            $manager->start();
            $this->assertSame(['From the file'], array_column($manager->list(), 'name'));
            $this->assertFileDoesNotExist("{$this->dir}/scheduled-tasks.json");
            $this->assertFileExists("{$this->dir}/scheduled-tasks.json.imported", 'kept, under another name');

            $bob = new User('bob-id', 'bob', false);
            $bobs = $manager->save($this->task(['name' => 'Bob\'s']), $bob);
            $this->assertSame('bob-id', $sessions->ownerOf((string) $bobs->sessionFile), 'its conversation is his too');
            $manager->delete($old->id);
            $manager->stop();

            // Opened again: what is in the table, and the file is not taken over twice.
            file_put_contents("{$this->dir}/scheduled-tasks.json", (string) file_get_contents("{$this->dir}/scheduled-tasks.json.imported"));
            $again = $this->manager(store: new SqlScheduleStore($db, "{$this->dir}/scheduled-tasks.json"));
            $again->start();
            $this->assertSame(['Bob\'s'], array_column($again->list(), 'name'));
            $this->assertSame('bob-id', $again->list()[0]['owner']);
            $this->assertSame(1, (int) $db->query("SELECT COUNT(*) FROM {$db->table('scheduled_tasks')} WHERE deleted_at IS NOT NULL")->fetchColumn(), 'deleted the soft way');
        } finally {
            SessionManager::useSessionStore(null);
        }
    }
}
