<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Remember whether ordinary members of a group may edit or delete agents
 * owned by that group. The columns default off: owner/admin members can
 * always manage, everyone else can only when the group opts in. The
 * `down()` is idempotent (a re-apply leaves the schema as declared).
 */
return new class extends Migration {
    public function up(): void
    {
        $schema = Capsule::schema();

        if ($schema->hasTable('groups')) {
            // The filename names the deletion column; the edit column shares this migration.
            $schema->table('groups', static function (Blueprint $table) use ($schema): void {
                if (!$schema->hasColumn('groups', 'allow_member_agent_deletion')) {
                    $table->boolean('allow_member_agent_deletion')->default(false);
                }
                if (!$schema->hasColumn('groups', 'allow_member_agent_edit')) {
                    $table->boolean('allow_member_agent_edit')->default(false);
                }
            });
        }
    }

    public function down(): void
    {
        $schema = Capsule::schema();

        if ($schema->hasTable('groups')) {
            $columns = [];
            if ($schema->hasColumn('groups', 'allow_member_agent_deletion')) {
                $columns[] = 'allow_member_agent_deletion';
            }
            if ($schema->hasColumn('groups', 'allow_member_agent_edit')) {
                $columns[] = 'allow_member_agent_edit';
            }
            $schema->table('groups', static function (Blueprint $table) use ($columns): void {
                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }
    }
};
