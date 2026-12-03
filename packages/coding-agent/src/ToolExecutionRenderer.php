<?php

declare(strict_types=1);

namespace Pig\CodingAgent;

use Pig\Agent\ToolExecutionEndEvent;
use Pig\Agent\ToolExecutionStartEvent;
use Pig\Agent\ToolExecutionUpdateEvent;

/** Presentation lifecycle over the existing tool events; rendering never executes a tool. */
interface ToolExecutionRenderer
{
    public function start(ToolExecutionStartEvent $event): void;

    public function update(ToolExecutionUpdateEvent $event): void;

    public function finish(ToolExecutionEndEvent $event): void;
}
