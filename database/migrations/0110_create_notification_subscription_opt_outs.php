<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration {
    public function up(): void
    {
        $schema = Capsule::schema();
        if (!$schema->hasTable('notification_subscription_opt_outs')) {
            $schema->create('notification_subscription_opt_outs', static function (Blueprint $table): void {
                $table->unsignedBigInteger('user_id');
                $table->string('target_type', 20);
                $table->unsignedBigInteger('target_id');
                $table->primary(['user_id', 'target_type', 'target_id']);
                $table->foreign('user_id', 'fk_notification_opt_out_user')
                    ->references('id')->on('users')->onDelete('cascade');
            });
        }
    }

    public function down(): void
    {
        Capsule::schema()->dropIfExists('notification_subscription_opt_outs');
    }
};
