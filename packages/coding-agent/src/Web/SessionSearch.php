<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web;

use Pig\Async\AbortSignal;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\Async\Socket;
use Pig\Tui\Process;

/**
 * Keep one JSONL reader warm for successive keystrokes. Only a result page ever
 * crosses the pipe. A simultaneous search gets a normal one-shot reader instead.
 */
final class SessionSearch
{
    private mixed $process = null;
    private Socket $input;
    private Socket $output;
    private ?string $idle = null;
    private bool $busy = false;

    public function busy(): bool
    {
        return $this->busy;
    }

    /** @param list<string> $command */
    public function query(array $command, string $request, AbortSignal $signal): string
    {
        $signal->throwIfAborted();
        if ($this->idle !== null) {
            Loop::get()->cancel($this->idle);
            $this->idle = null;
        }
        if (!is_resource($this->process)) {
            $this->process = proc_open(
                $command,
                [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
                $pipes,
            );
            if (!is_resource($this->process)) {
                throw new \RuntimeException('Cannot start history search');
            }
            try {
                $this->input = Socket::fromStream($pipes[0]);
                $this->output = Socket::fromStream($pipes[1]);
            } catch (\Throwable $error) {
                $this->close();
                throw $error;
            }
        }

        $this->busy = true;
        try {
            $this->input->write($request . "\n", 60.0, $signal);
            $body = '';
            while (($chunk = $this->output->read(65536, 60.0, $signal)) !== null) {
                $body .= $chunk;
                if (strlen($body) > TcpConnection::HARD_SEND_BUFFER) {
                    throw new \RuntimeException('History page too large');
                }
                if (str_ends_with($chunk, "\n")) {
                    $this->idle = Loop::get()->delay(60.0, $this->close(...));
                    return substr($body, 0, -1);
                }
            }
            throw new \RuntimeException('History reader stopped');
        } finally {
            $this->busy = false;
            // A cancelled or incomplete response must not become the next query's answer.
            if ($this->idle === null) {
                $this->close();
            }
        }
    }

    public function close(): void
    {
        if ($this->idle !== null) {
            Loop::get()->cancel($this->idle);
            $this->idle = null;
        }
        $process = $this->process;
        if (!is_resource($process)) {
            return;
        }
        $this->process = null;
        if (isset($this->input)) {
            $this->input->close();
        }
        if (isset($this->output)) {
            $this->output->close();
        }
        proc_terminate($process, 9);
        Async::spawn(static fn () => Process::awaitFinish($process));
    }
}
