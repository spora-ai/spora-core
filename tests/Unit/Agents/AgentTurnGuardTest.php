<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Spora\Agents\AgentTurnGuard;
use Spora\Agents\Exceptions\AgentTurnLockException;
use Spora\Core\Config;
use Spora\Core\Database;

describe('AgentTurnGuard on a SQLite database file', function (): void {
    it('keeps an agent busy until every shared holder releases and isolates other agents', function (): void {
        $databasePath = tempnam(sys_get_temp_dir(), 'spora-agent-turn-');
        expect($databasePath)->not->toBeFalse();
        $databasePath = (string) $databasePath;

        $firstHolder = new AgentTurnGuard(712);
        $secondHolder = new AgentTurnGuard(712);
        $otherAgent = new AgentTurnGuard(713);

        try {
            Database::resetBootState();
            (new Database(new Config([
                'SPORA_DB_DRIVER' => 'sqlite',
                'SPORA_DB_PATH' => $databasePath,
            ])))->bootDatabaseConnectionOnly();

            $firstHolder->acquire();
            $firstHolder->acquire();
            $secondHolder->acquire();
            $otherAgent->acquire();

            expect(Capsule::connection()->getDatabaseName())->toBe($databasePath)
                ->and($firstHolder->stillHeld())->toBeTrue()
                ->and(AgentTurnGuard::isExecuting(712))->toBeTrue()
                ->and(AgentTurnGuard::isExecuting(713))->toBeTrue()
                ->and(AgentTurnGuard::isExecuting(714))->toBeFalse();

            $firstHolder->release();
            $firstHolder->release();

            expect(AgentTurnGuard::isExecuting(712))->toBeTrue()
                ->and($firstHolder->stillHeld())->toBeFalse()
                ->and(AgentTurnGuard::isExecuting(713))->toBeTrue();

            $secondHolder->release();
            $secondHolder->release();

            expect(AgentTurnGuard::isExecuting(712))->toBeFalse()
                ->and(AgentTurnGuard::isExecuting(713))->toBeTrue();

            $otherAgent->release();
            expect(AgentTurnGuard::isExecuting(713))->toBeFalse();

            // A lock path that cannot be opened must fail before any model call is made.
            mkdir($databasePath . '.agent-715.lock');
            try {
                expect(fn() => (new AgentTurnGuard(715))->acquire())->toThrow(AgentTurnLockException::class, 'Could not open the agent turn lock.');
            } finally {
                rmdir($databasePath . '.agent-715.lock');
            }
        } finally {
            $firstHolder->release();
            $secondHolder->release();
            $otherAgent->release();
            foreach ([
                $databasePath . '.agent-712.lock',
                $databasePath . '.agent-713.lock',
                $databasePath . '.agent-714.lock',
                $databasePath . '-shm',
                $databasePath . '-wal',
                $databasePath,
            ] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    });
});
