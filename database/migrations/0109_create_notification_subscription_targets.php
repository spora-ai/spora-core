<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration {
    public function up(): void
    {
        $schema = Capsule::schema();
        if (!$schema->hasTable('notification_subscription_targets')) {
            $schema->create('notification_subscription_targets', static function (Blueprint $table): void {
                $table->string('target_type', 20);
                $table->unsignedBigInteger('target_id');
                $table->primary(['target_type', 'target_id']);
            });
        }

        // Existing subscriptions already establish the target's initial state.
        $columns = ['target_type', 'target_id'];
        Capsule::table('notification_subscription_targets')->insertOrIgnoreUsing(
            $columns,
            Capsule::table('notification_subscriptions')->select($columns)->where('target_type', 'principal')->distinct(),
        );
    }

    public function down(): void
    {
        Capsule::schema()->dropIfExists('notification_subscription_targets');
    }
};
