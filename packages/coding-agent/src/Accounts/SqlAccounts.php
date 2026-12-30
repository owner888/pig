<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Accounts;

use InvalidArgumentException;
use Pig\CodingAgent\Database\Database;

/**
 * Named accounts in the database the sessions are kept in (`storage`), for a server several people
 * log in to. Two tables, with the timestamps every table has (`Database`):
 *
 * - `users`: id, name, `password_hash`, admin, `runtime` (`User::RUNTIMES`: where the account's
 *   tools run), `options` (JSON, null for none: `folders`, `User::$folders`; `ssh`, `User::$ssh`; a column added in
 *   2.0.1, which `addColumn()` gives a 2.0.0 table). Removing one marks it deleted; a new account may
 *   take the name again. Names are unique among the accounts that are there, checked in a
 *   transaction rather than by an index, since the deleted keep theirs.
 * - `login_sessions`: by the SHA-256 of the cookie's token, whose, and until when. Logging out
 *   marks one deleted; those that ran out go as new ones come, as `web-login.json`'s did.
 */
final class SqlAccounts implements Accounts
{
    /**
     * Checked against when there is no such account, so a wrong name takes as long as a wrong
     * password (bcrypt at cost 12, PHP 8.4's default, of a random password nobody kept).
     */
    private const string NOBODY = '$2y$12$eqhn0sgBm5OPG0KZp1YjZufJ7iUZC6Zn76L2oigtGjsOdmj9kdJTK';

    private readonly string $users;

    private readonly string $sessions;

    public function __construct(private readonly Database $db)
    {
        $this->users = $db->table('users');
        $this->sessions = $db->table('login_sessions');
        $db->exclusively('accounts', function () use ($db): void {
            $db->createTable('users', [
                'id' => 'string',
                'name' => 'string',
                'password_hash' => 'string',
                'admin' => 'boolean',
                'runtime' => 'string',
            ], ['id'], ['name' => ['name']]);
            $db->createTable('login_sessions', [
                'token_hash' => 'string',
                'user_id' => 'string',
                'expires_at' => 'bigint',
            ], ['token_hash'], ['user_id' => ['user_id']]);
            $db->addColumn('users', 'options', '?text');
        });
    }

    /** @param array<string, mixed> $row */
    private static function user(array $row): User
    {
        $options = self::options($row);
        $folders = $options['folders'] ?? [];
        $ssh = $options['ssh'] ?? null;

        return new User((string) $row['id'], (string) $row['name'], (bool) (int) $row['admin'], (string) $row['runtime'], User::folders(is_array($folders) ? $folders : []), User::ssh(is_array($ssh) ? $ssh : null));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function options(array $row): array
    {
        $options = is_string($row['options'] ?? null) ? json_decode($row['options'], true) : null;

        return is_array($options) ? $options : [];
    }

    #[\Override]
    public function several(): bool
    {
        return true;
    }

    private function write(\Closure $work): mixed
    {
        return $this->db instanceof \Pig\CodingAgent\Database\SqliteDatabase && \Fiber::getCurrent() !== null
            ? $this->db->writeWhenReady($work)
            : $this->db->transaction($work);
    }

    #[\Override]
    public function any(): bool
    {
        return $this->db->from($this->users)->whereNull('deleted_at')->first('id') !== null;
    }

    #[\Override]
    public function add(string $name, string $password, bool $admin, string $runtime = User::HOST): User
    {
        self::checkRuntime($runtime);

        // Never suspend for bcrypt with the connection's write transaction open.
        $hash = Passwords::hash($password);
        return $this->write(function () use ($name, $hash, $admin, $runtime): User {
            if ($this->find($name, lock: true) !== null) {
                throw new InvalidArgumentException("There is already an account named {$name}.");
            }

            $id = bin2hex(random_bytes(8));
            $this->db->from($this->users)->insert([
                'id' => $id, 'name' => $name, 'password_hash' => $hash, 'admin' => (int) $admin, 'runtime' => $runtime,
            ]);

            return new User($id, $name, $admin, $runtime);
        });
    }

    private static function checkRuntime(string $runtime): void
    {
        if (!in_array($runtime, User::RUNTIMES, true)) {
            throw new InvalidArgumentException("Tools run on the host or in docker, not {$runtime}.");
        }
    }

    #[\Override]
    public function update(string $name, ?bool $admin = null, ?string $runtime = null): bool
    {
        if ($runtime !== null) {
            self::checkRuntime($runtime);
        }

        return $this->write(function () use ($name, $admin, $runtime): bool {
            $row = $this->find($name, lock: true);

            if ($row === null) {
                return false;
            }

            if ($admin === false && (bool) (int) $row['admin']) {
                $this->keepAnAdmin($name);
            }

            $this->db->from($this->users)->where('id', $row['id'])->update([
                'admin' => (int) ($admin ?? (bool) (int) $row['admin']),
                'runtime' => $runtime ?? (string) $row['runtime'],
            ]);

            return true;
        });
    }

    #[\Override]
    public function setFolders(string $name, array $folders): bool
    {
        return $this->setOption($name, 'folders', User::folders($folders));
    }

    #[\Override]
    public function setSsh(string $name, ?array $ssh): bool
    {
        return $this->setOption($name, 'ssh', User::ssh($ssh));
    }

    /** Set one of `$name`'s options, the others kept; null takes it away. False when there is no such account. */
    private function setOption(string $name, string $key, mixed $value): bool
    {
        return $this->write(function () use ($name, $key, $value): bool {
            $row = $this->find($name, lock: true);

            if ($row === null) {
                return false;
            }

            $options = [$key => $value] + self::options($row);
            $options = array_filter($options, static fn (mixed $v): bool => $v !== null);
            $this->db->from($this->users)->where('id', $row['id'])->update([
                'options' => $options === [] ? null : json_encode($options, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]);

            return true;
        });
    }

    /** @throws InvalidArgumentException when `$name` is the only admin there is */
    private function keepAnAdmin(string $name): void
    {
        $admins = (int) $this->db->from($this->users)->selectRaw('COUNT(*)')
            ->where('admin', 1)->whereNull('deleted_at')->lockForUpdate()->statement()->fetchColumn();

        if ($admins <= 1) {
            throw new InvalidArgumentException("{$name} is the last admin; make another admin first.");
        }
    }

    /** @return array<string, mixed>|null the account named `$name` that is there */
    private function find(string $name, bool $lock = false): ?array
    {
        $query = $this->db->from($this->users)->where('name', $name)->whereNull('deleted_at');
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first(['id', 'name', 'password_hash', 'admin', 'runtime', 'options']);
    }

    #[\Override]
    public function verify(string $name, string $password): ?User
    {
        $row = $this->find($name);

        if ($row === null) {
            Passwords::verify($password, self::NOBODY);

            return null;
        }

        $hash = (string) $row['password_hash'];
        if (!Passwords::verify($password, $hash)) {
            return null;
        }

        $new = password_needs_rehash($hash, PASSWORD_DEFAULT) ? Passwords::hash($password) : null;
        $current = $this->find($name);
        if ($current === null || $current['id'] !== $row['id'] || $current['password_hash'] !== $hash) {
            return null;
        }
        if ($new !== null) {
            $changed = $this->write(fn (): int => $this->db->from($this->users)
                ->where(['id' => $row['id'], 'password_hash' => $hash])->whereNull('deleted_at')
                ->update(['password_hash' => $new]));
            if ($changed !== 1) {
                return null;
            }
        }

        return self::user($current);
    }

    #[\Override]
    public function setPassword(string $name, string $password): bool
    {
        $hash = Passwords::hash($password);
        return $this->write(function () use ($name, $hash): bool {
            $row = $this->find($name, lock: true);

            if ($row === null) {
                return false;
            }

            $this->db->from($this->users)->where('id', $row['id'])->update(['password_hash' => $hash]);
            $this->endSessionsOf((string) $row['id']);

            return true;
        });
    }

    private function endSessionsOf(string $id): void
    {
        $this->db->from($this->sessions)->where('user_id', $id)->whereNull('deleted_at')
            ->update(['deleted_at' => $this->db->at()]);
    }

    #[\Override]
    public function openSession(User $user, string $key, int $expires, int $now): void
    {
        // The CLI can reset the password while a browser is waiting for the SQLite writer.
        // Never create a fresh login behind that reset.
        $before = $this->find($user->name);
        $this->write(function () use ($user, $key, $expires, $now, $before): void {
            $current = $this->find($user->name, lock: true);
            if ($current === null || $current['id'] !== $user->id || $current !== $before) {
                throw new \RuntimeException('Account changed during login.');
            }
            $this->db->from($this->sessions)->where('expires_at', '<=', $now)->delete();
            $this->db->from($this->sessions)->insert(['token_hash' => $key, 'user_id' => $user->id, 'expires_at' => $expires]);
        });
    }

    #[\Override]
    public function sessionUser(string $key, int $now): ?User
    {
        $row = $this->db->from($this->sessions . ' as s')->join($this->users . ' as u', 'u.id', '=', 's.user_id')
            ->where('s.token_hash', $key)->where('s.expires_at', '>', $now)
            ->whereNull('s.deleted_at')->whereNull('u.deleted_at')
            ->first(['u.id', 'u.name', 'u.admin', 'u.runtime', 'u.options']);

        return is_array($row) ? self::user($row) : null;
    }

    #[\Override]
    public function closeSession(string $key): void
    {
        $this->write(function () use ($key): void {
            $this->db->from($this->sessions)->where('token_hash', $key)->whereNull('deleted_at')
                ->update(['deleted_at' => $this->db->at()]);
        });
    }

    #[\Override]
    public function users(): array
    {
        return array_map(
            self::user(...),
            $this->db->from($this->users)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name', 'admin', 'runtime', 'options']),
        );
    }

    #[\Override]
    public function remove(string $name): bool
    {
        return $this->write(function () use ($name): bool {
            $row = $this->find($name, lock: true);

            if ($row === null) {
                return false;
            }

            if ((bool) (int) $row['admin']) {
                $this->keepAnAdmin($name);
            }

            $this->db->from($this->users)->where('id', $row['id'])->update(['deleted_at' => $this->db->at()]);
            $this->endSessionsOf((string) $row['id']);

            return true;
        });
    }
}
