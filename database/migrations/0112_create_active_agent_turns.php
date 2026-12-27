<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration {
    public function up(): void
    {
        Capsule::schema()->create('active_agent_turns', static function (Blueprint $table): void {
            $table->string('lock_name', 48)->primary();
            $table->unsignedBigInteger('agent_id')->index();
            $table->foreign('agent_id')->references('id')->on('agents')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Capsule::schema()->dropIfExists('active_agent_turns');
    }
};
