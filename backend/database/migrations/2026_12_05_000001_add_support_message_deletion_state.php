<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_messages', function (Blueprint $table) {
            $table->timestamp('deleted_for_everyone_at')->nullable()->after('body');
        });

        Schema::create('support_message_user_deletions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_message_id')->constrained('support_messages')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['support_message_id', 'user_id'], 'support_message_user_deletions_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_message_user_deletions');
        Schema::table('support_messages', function (Blueprint $table) {
            $table->dropColumn('deleted_for_everyone_at');
        });
    }
};
