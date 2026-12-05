<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_notice_groups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('platform_admin_id')->constrained('users')->cascadeOnDelete();
            $table->string('title');
            $table->text('body');
            $table->unsignedInteger('tenant_count');
            $table->unsignedInteger('recipient_count');
            $table->timestamps();
            $table->index(['platform_admin_id', 'created_at'], 'platform_notice_owner_created_index');
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->uuid('platform_notice_group_id')->nullable()->after('tenant_id');
            $table->foreign('platform_notice_group_id', 'notifications_platform_notice_group_fk')
                ->references('id')
                ->on('platform_notice_groups')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropForeign('notifications_platform_notice_group_fk');
            $table->dropColumn('platform_notice_group_id');
        });

        Schema::dropIfExists('platform_notice_groups');
    }
};
