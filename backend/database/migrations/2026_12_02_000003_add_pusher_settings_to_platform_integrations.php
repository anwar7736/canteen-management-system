<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_integration_settings', function (Blueprint $table) {
            $table->boolean('pusher_settings_configured')->default(false);
            $table->string('pusher_app_id', 100)->nullable();
            $table->string('pusher_app_key', 100)->nullable();
            $table->text('pusher_app_secret')->nullable();
            $table->string('pusher_app_cluster', 50)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('platform_integration_settings', function (Blueprint $table) {
            $table->dropColumn([
                'pusher_settings_configured',
                'pusher_app_id',
                'pusher_app_key',
                'pusher_app_secret',
                'pusher_app_cluster',
            ]);
        });
    }
};
