<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web;

use Closure;
use Pig\Async\Loop;
use Pig\CodingAgent\Logger;
use Throwable;

/** Keep slow readers and image decoding in separate, bounded queues. */
final class DownloadQueue
{
    private int $active = 0;
    /** @var array<int, Closure> */
    private array $waiting = [];

    public function __construct(private readonly int $limit, private readonly bool $useEio = false)
    {
    }

    /** @param array<string, string> $headers */
    public function send(TcpConnection $conn, string $path, array $headers, bool $head, bool $thumbnail): void
    {
        if (count($this->waiting) >= 64) {
            $conn->sendResponse(503, ['Retry-After' => '1'], '');
            return;
        }
        $request = array_intersect_key($headers, array_flip(['if-none-match', 'if-range', 'range']));
        $id = spl_object_id($conn);
        $timer = Loop::get()->delay(30, function () use ($id, $conn): void {
            unset($this->waiting[$id]);
            $conn->sendResponse(503, ['Retry-After' => '1'], '');
        });
        $conn->beginResponse(function () use ($timer, $id): void {
            Loop::get()->cancel($timer);
            unset($this->waiting[$id]);
        });
        $this->waiting[$id] = function () use ($conn, $path, $request, $head, $thumbnail, $timer): void {
            Loop::get()->cancel($timer);
            $done = function (): void {
                --$this->active;
                $this->pump();
            };
            try {
                if ($this->useEio) {
                    (new EioDownload($conn))->send($path, $request, $head, $done);
                    return;
                }
                if (!function_exists('proc_open')) {
                    $conn->sendResponse(503, [], '');
                } elseif (FileDownload::local($conn, $path, $request, $head, $thumbnail, $done) !== null) {
                    return;
                }
            } catch (Throwable $e) {
                Logger::error('[web] could not start file reader: ' . $e::class);
                $conn->sendResponse(502, [], '');
            }
            $done();
        };
        $this->pump();
    }

    private function pump(): void
    {
        while ($this->active < $this->limit && $this->waiting) {
            $id = array_key_first($this->waiting);
            $start = $this->waiting[$id];
            unset($this->waiting[$id]);
            ++$this->active;
            $start();
        }
    }
}
