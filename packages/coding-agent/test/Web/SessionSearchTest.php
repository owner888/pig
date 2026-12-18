<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Web;

use PHPUnit\Framework\TestCase;
use Pig\Async\AbortController;
use Pig\Async\AbortError;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Web\SessionSearch;

final class SessionSearchTest extends TestCase
{
    public function testOneReaderServesSuccessiveQueriesButCancellationDiscardsThePipe(): void
    {
        Loop::reset();
        $command = [PHP_BINARY, '-r', <<<'PHP'
            $count = 0;
            while (($line = fgets(STDIN)) !== false) {
                if (trim($line) === 'hold') {
                    echo 'partial';
                    sleep(10);
                }
                echo ++$count, ':', $line;
            }
            PHP];
        Async::run(static function () use ($command): void {
            $reader = new SessionSearch();
            $live = new AbortController();
            try {
                self::assertSame('1:first', $reader->query($command, 'first', $live->signal));
                self::assertSame('2:second', $reader->query($command, 'second', $live->signal));
                $cancel = new AbortController();
                Loop::get()->delay(0.02, $cancel->abort(...));
                try {
                    $reader->query($command, 'hold', $cancel->signal);
                    self::fail('expected cancellation');
                } catch (AbortError $e) {
                    self::assertFalse($reader->busy());
                }
                self::assertSame('1:new', $reader->query($command, 'new', $live->signal));
            } finally {
                $reader->close();
            }
        });
        Loop::get()->run();
        self::assertTrue(Loop::get()->isIdle());
    }
}
