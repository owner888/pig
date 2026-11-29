<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Cli;

/**
 * What a package's command is handed beside its arguments (`PackageCli`): where it was typed,
 * which `pig` typed it, and a `Daemon` of its own for `start -d`.
 */
final readonly class CliContext
{
    /**
     * @param string $name the command, `vless` for `pig vless …`
     * @param string $cwd the directory the command was typed in
     * @param string $binary the `pig` that ran it, absolute: what a daemon execs to run the
     *        command again in the background (`[$binary, $name, 'start']`)
     * @param string|null $home the agent directory, `Config::home()` when null
     */
    public function __construct(
        public string $name,
        public string $cwd,
        public string $binary,
        public ?string $home = null,
    ) {
    }

    /** `<home>/<name>.pid` and `<home>/<name>.log`, as `pig web` keeps `web.pid` and `web.log`. */
    public function daemon(): Daemon
    {
        return new Daemon($this->name, $this->home);
    }
}
