<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

/** @internal A host with conversation-local Workspace decorations. */
interface WorkspaceHost
{
    /** Withdraw the previous conversation's sections before session_start handlers republish them. */
    public function clearWorkspace(): void;
}
