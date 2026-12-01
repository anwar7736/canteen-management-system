<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_delivery_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('default_charge')->default(10);
            $table->timestamps();
        });

        Schema::create('delivery_partners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('phone', 32);
            $table->string('status')->default('active');
            $table->timestamps();
            $table->index(['tenant_id', 'status']);
        });

        Schema::table('order_meals', function (Blueprint $table) {
            $table->foreignId('delivery_partner_id')
                ->nullable()
                ->after('delivery_charge')
                ->constrained('delivery_partners')
                ->nullOnDelete();
        });

        Schema::table('monthly_statements', function (Blueprint $table) {
            $table->decimal('total_delivery_charge', 12, 2)->default(0)->after('dinner_cost');
        });

        $now = now();
        DB::table('tenants')->select('id')->orderBy('id')->chunkById(100, function ($tenants) use ($now) {
            foreach ($tenants as $tenant) {
                DB::table('tenant_delivery_settings')->insertOrIgnore([
                    'tenant_id' => $tenant->id,
                    'default_charge' => 10,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });

        DB::table('monthly_statements')
            ->select(['id', 'tenant_id', 'token_no', 'year', 'month'])
            ->orderBy('id')
            ->chunkById(100, function ($statements) {
                foreach ($statements as $statement) {
                    $period = Carbon::createFromFormat('F Y', $statement->month.' '.$statement->year);
                    $deliveryCharge = DB::table('order_meals')
                        ->where('tenant_id', $statement->tenant_id)
                        ->where('token_no', $statement->token_no)
                        ->where('status', 'Completed')
                        ->whereNull('deleted_at')
                        ->whereBetween('meal_given_date', [
                            $period->copy()->startOfMonth()->toDateString(),
                            $period->copy()->endOfMonth()->toDateString(),
                        ])
                        ->sum('delivery_charge');

                    DB::table('monthly_statements')
                        ->where('id', $statement->id)
                        ->update(['total_delivery_charge' => $deliveryCharge]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('monthly_statements', function (Blueprint $table) {
            $table->dropColumn('total_delivery_charge');
        });

        Schema::table('order_meals', function (Blueprint $table) {
            $table->dropForeign(['delivery_partner_id']);
            $table->dropColumn('delivery_partner_id');
        });

        Schema::dropIfExists('delivery_partners');
        Schema::dropIfExists('tenant_delivery_settings');
    }
};
