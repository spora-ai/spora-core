<?php

declare(strict_types=1);

namespace Spora\Agents;

use Closure;
use Illuminate\Database\Capsule\Manager as Capsule;
use PDO;
use PDOException;
use Spora\Agents\Exceptions\AgentTurnLockException;
use Spora\Agents\Exceptions\StaleTurnException;
use Spora\Models\Agent;
use Throwable;
use WeakMap;

/** Keeps a live turn and a change of its agent's owner mutually exclusive. */
final class AgentTurnGuard
{
    private const TABLE = 'active_agent_turns';

    /** @var WeakMap<PDO, array<int, int>>|null An in-memory SQLite database belongs to one PDO. */
    private static ?WeakMap $memoryTurns = null;

    /** @var (Closure(): void)|null */
    private ?Closure $unlock = null;
    private ?PDO $lockSession = null;

    public function __construct(private readonly int $agentId) {}

    public function acquire(): void
    {
        if ($this->unlock !== null && !$this->stillHeld()) {
            $this->release();
        }

        $connection = Capsule::connection();
        $this->unlock ??= match (true) {
            $connection->getDriverName() !== 'sqlite' => $this->acquireServerLock(),
            $connection->getDatabaseName() === ':memory:' => $this->acquireMemoryLock($connection->getPdo()),
            default => $this->acquireFileLock(),
        };
    }

    public function release(): void
    {
        $unlock = $this->unlock;
        $this->unlock = null;
        $this->lockSession = null;
        $unlock?->__invoke();
    }

    public function stillHeld(): bool
    {
        // A successful query after a reconnect does not carry the old session's lock.
        return $this->unlock !== null
            && ($this->lockSession === null || Capsule::connection()->getPdo() === $this->lockSession);
    }

    /** Called with the agent and its task rows locked by the transfer transaction. */
    public static function isExecuting(int $agentId): bool
    {
        $connection = Capsule::connection();
        if ($connection->getDriverName() !== 'sqlite') {
            return $connection->table(self::TABLE)->where('agent_id', $agentId)
                ->whereRaw('IS_FREE_LOCK(lock_name) = 0')->lockForUpdate()->first() !== null;
        }

        if ($connection->getDatabaseName() === ':memory:') {
            return (self::$memoryTurns[$connection->getPdo()][$agentId] ?? 0) > 0;
        }

        $file = self::openFile($agentId);
        try {
            return !flock($file, LOCK_EX | LOCK_NB);
        } finally {
            fclose($file);
        }
    }

    /** @return Closure(): void */
    private function acquireServerLock(): Closure
    {
        $connection = Capsule::connection();
        $pdo = $connection->getPdo();
        $name = 'spora-turn-' . bin2hex(random_bytes(16));
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$name]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new AgentTurnLockException('Could not protect the agent turn against ownership transfer.');
        }

        // Release on the PDO that acquired it, even if Laravel reconnected.
        $release = static function () use ($connection, $pdo, $name): void {
            try {
                $statement = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                $statement->execute([$name]);
            } catch (PDOException $e) {
                if ($connection->getPdo() === $pdo) {
                    throw $e;
                }
            }
        };

        try {
            // Register under the same row lock as transfer. Each turn has its own
            // connection-bound lock so other tasks for the agent can run in parallel.
            $connection->transaction(function () use ($name, $connection): void {
                if (Agent::query()->whereKey($this->agentId)->lockForUpdate()->first(['id']) === null) {
                    throw new StaleTurnException();
                }

                $turns = $connection->table(self::TABLE)->where('agent_id', $this->agentId);
                // A disconnected worker's lock is gone. Its row is only bookkeeping.
                (clone $turns)->whereRaw('IS_FREE_LOCK(lock_name) = 1')->delete();
                $turns->insert(['agent_id' => $this->agentId, 'lock_name' => $name]);
            });
        } catch (Throwable $e) {
            $release();
            throw $e;
        }

        $this->lockSession = $pdo;
        return static function () use ($connection, $name, $release): void {
            try {
                $connection->table(self::TABLE)->where('lock_name', $name)->delete();
            } finally {
                $release();
            }
        };
    }

    /** @return Closure(): void */
    private function acquireMemoryLock(PDO $pdo): Closure
    {
        $agentId = $this->agentId;
        $turns = self::$memoryTurns ??= new WeakMap();
        $counts = $turns[$pdo] ?? [];
        $counts[$agentId] = ($counts[$agentId] ?? 0) + 1;
        $turns[$pdo] = $counts;

        return static function () use ($turns, $pdo, $agentId): void {
            $counts = $turns[$pdo];
            if (--$counts[$agentId] === 0) {
                unset($counts[$agentId]);
            }
            $turns[$pdo] = $counts;
        };
    }

    /** @return Closure(): void */
    private function acquireFileLock(): Closure
    {
        $file = self::openFile($this->agentId);
        if (!flock($file, LOCK_SH)) {
            fclose($file);
            throw new AgentTurnLockException('Could not protect the agent turn against ownership transfer.');
        }

        return static function () use ($file): void {
            fclose($file);
        };
    }

    /** @return resource */
    private static function openFile(int $agentId)
    {
        $database = Capsule::connection()->getDatabaseName();
        $path = (realpath($database) ?: $database) . '.agent-' . $agentId . '.lock';
        // Keep the inode stable across processes. Closing the descriptor releases the lock.
        $file = @fopen($path, 'c');
        if ($file === false && is_file($path)) {
            // A worker running as a different user can lock a readable existing file.
            $file = @fopen($path, 'r');
        }
        if ($file === false) {
            throw new AgentTurnLockException('Could not open the agent turn lock.');
        }
        return $file;
    }
}
