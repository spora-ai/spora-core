<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;

/**
 * Give every existing user the console and creation roles.
 *
 * The gate rolls out active: without this backfill an upgrade would
 * lock every non-admin user out of the console. The bits are ORed in,
 * so the migration is idempotent and a user who already holds one
 * keeps it. `down()` is a no-op — a real reversal would strip bits an
 * operator granted explicitly after the upgrade.
 */
return new class extends Migration {
    /** CONSOLE (2^22) | CREATE_GROUP (2^23) | CREATE_AGENT (2^24). */
    private const BUNDLE = 4194304 | 8388608 | 16777216;

    public function up(): void
    {
        $schema = Capsule::schema();
        if (!$schema->hasTable('users') || !$schema->hasColumn('users', 'roles_mask')) {
            return;
        }

        Capsule::table('users')
            ->update(['roles_mask' => Capsule::raw('roles_mask | ' . self::BUNDLE)]);
    }

    public function down(): void
    {
        // Intentionally empty: removing the bits would strip roles an
        // operator granted explicitly after this migration ran.
    }
};
