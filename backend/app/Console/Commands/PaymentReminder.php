<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\DB;
use App\Notifications\SomePaymentReminder;
use App\Models\Payment;
use App\Models\User;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use App\Services\BrowserPushNotificationService;

class PaymentReminder extends Command
{

    protected $signature = 'some:payment';

    protected $description = 'Command description';

    public function __construct()
    {
        parent::__construct();
    }

    public function handle()
    {
        $now = now('Asia/Dhaka');
        $firstDay = $now->copy()->startOfMonth()->toDateString();
        $lastDay = $now->copy()->endOfMonth()->toDateString();
        $tenantContext = app(TenantContext::class);
        Tenant::query()->where('status', 'active')->eachById(function (Tenant $tenant) use ($tenantContext, $firstDay, $lastDay) {
            $tenantContext->set($tenant);
            $paymentsByToken = DB::table('payments')
                ->where('tenant_id', $tenant->getKey())
                ->whereIn('status', Payment::SETTLED_STATUSES)
                ->whereBetween('payment_date', [$firstDay, $lastDay])
                ->select('token_no')
                ->selectRaw('SUM(amount) as total_payment')
                ->groupBy('token_no')
                ->pluck('total_payment', 'token_no');

            User::where('role', 'user')->chunkById(500, function ($users) use ($paymentsByToken) {
                $reminderUsers = [];
                foreach ($users as $user) {
                    if ((float) $paymentsByToken->get($user->token_no, 0) < 1500) {
                        Notification::send($user, new SomePaymentReminder($user->name));
                        $reminderUsers[] = $user;
                    }
                }

                app(BrowserPushNotificationService::class)->sendToUsers($reminderUsers, [
                    'title' => 'Payment reminder',
                    'body' => 'Your monthly settled payment is below BDT 1,500. Please review your balance.',
                    'url' => '/payment_summary',
                ]);
            });
        });
    }
}
