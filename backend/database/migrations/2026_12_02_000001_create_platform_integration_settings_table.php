<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_integration_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('n8n_webhook_url', 2048)->nullable();
            $table->text('n8n_webhook_token')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_integration_settings');
    }
};
