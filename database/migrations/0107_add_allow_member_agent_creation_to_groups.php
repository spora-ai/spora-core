<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Remember whether ordinary members of a group may create agents owned by
 * that group. The column defaults off: owner/admin members can always
 * create, everyone else can only when the group opts in. The `down()` is
 * idempotent (a re-apply leaves the schema as declared).
 */
return new class extends Migration {
    public function up(): void
    {
        $schema = Capsule::schema();

        if ($schema->hasTable('groups') && !$schema->hasColumn('groups', 'allow_member_agent_creation')) {
            $schema->table('groups', static function (Blueprint $table): void {
                $table->boolean('allow_member_agent_creation')->default(false);
            });
        }
    }

    public function down(): void
    {
        $schema = Capsule::schema();

        if ($schema->hasTable('groups') && $schema->hasColumn('groups', 'allow_member_agent_creation')) {
            $schema->table('groups', static function (Blueprint $table): void {
                $table->dropColumn('allow_member_agent_creation');
            });
        }
    }
};
