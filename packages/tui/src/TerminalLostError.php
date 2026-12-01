<?php

declare(strict_types=1);

namespace Pig\Tui;

use RuntimeException;

/**
 * The terminal went away: a read or a write failed the way only a dead terminal fails (`EIO`,
 * `EPIPE`, `ENOTCONN`, `ENOTTY` — upstream's `DEAD_TERMINAL_ERROR_CODES`), or its input ended. The
 * message is upstream's shape, the operation and the code: `write EPIPE`, `read EIO`.
 */
final class TerminalLostError extends RuntimeException
{
}
