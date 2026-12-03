<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Rpc;

use Closure;
use Pig\Agent\ToolExecutionEndEvent;
use Pig\Agent\ToolExecutionStartEvent;
use Pig\Agent\ToolExecutionUpdateEvent;
use Pig\CodingAgent\ToolExecutionRenderer;

/** Remote presentation: forward the native card events to the browser (or another RPC host). */
final readonly class RpcToolExecutionRenderer implements ToolExecutionRenderer
{
    /** @param Closure(array<string, mixed>): void $send */
    public function __construct(private Closure $send)
    {
    }

    #[\Override]
    public function start(ToolExecutionStartEvent $event): void
    {
        $this->emit($event);
    }

    #[\Override]
    public function update(ToolExecutionUpdateEvent $event): void
    {
        $this->emit($event);
    }

    #[\Override]
    public function finish(ToolExecutionEndEvent $event): void
    {
        $this->emit($event);
    }

    private function emit(ToolExecutionStartEvent|ToolExecutionUpdateEvent|ToolExecutionEndEvent $event): void
    {
        ($this->send)(RpcEvents::encode($event) ?? throw new \LogicException('Missing tool card event encoding'));
    }
}
