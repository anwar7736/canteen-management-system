<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_action_audits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('actor_id')->index();
            $table->string('actor_role', 32);
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 80);
            $table->string('status', 24)->default('pending');
            $table->json('payload');
            $table->unsignedInteger('recipient_count')->nullable();
            $table->unsignedSmallInteger('tenant_count')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->index(['actor_id', 'actor_role', 'status'], 'assistant_action_actor_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_action_audits');
    }
};
