<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_conversations', function (Blueprint $table) {
            $table->string('conversation_type', 32)->default('platform')->after('tenant_id');
            $table->index(['tenant_id', 'conversation_type', 'updated_at'], 'support_conversations_inbox_index');
        });
    }

    public function down(): void
    {
        Schema::table('support_conversations', function (Blueprint $table) {
            $table->dropIndex('support_conversations_inbox_index');
            $table->dropColumn('conversation_type');
        });
    }
};
