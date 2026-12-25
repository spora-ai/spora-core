<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration {
    public function up(): void
    {
        Capsule::schema()->create('user_invitations', static function (Blueprint $table): void {
            $table->string('email', 249)->primary();
            $table->char('token_digest', 64)->unique();
            $table->unsignedInteger('expires_at')->index();
        });
    }

    public function down(): void
    {
        Capsule::schema()->dropIfExists('user_invitations');
    }
};
