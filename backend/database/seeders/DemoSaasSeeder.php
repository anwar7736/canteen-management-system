<?php

namespace Database\Seeders;

use App\Models\User;
use App\Tenancy\TenantScope;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DemoSaasSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command->error('The demo SaaS seeder is not allowed in production.');
            return;
        }

        $email = trim((string) config('platform.admin_email'));
        $password = (string) config('platform.admin_password');
        if ($email === '' || $password === '') {
            $this->command->error('Set ADMIN_EMAIL and ADMIN_PASSWORD before seeding the platform admin.');
            return;
        }

        $admin = User::withoutGlobalScope(TenantScope::class)
            ->whereNull('tenant_id')
            ->where('email', $email)
            ->first();

        if ($admin && $admin->role !== 'platform_admin') {
            $this->command->error('The configured admin email is already assigned to a non-platform account.');
            return;
        }

        if (!$admin) {
            $admin = new User();
            $admin->tenant_id = null;
            $admin->name = 'Platform Admin';
            $admin->username = $email;
            $admin->email = $email;
            $admin->phone = '';
            $admin->token_no = random_int(111111, 999999);
        }

        $admin->role = 'platform_admin';
        $admin->status = 'active';
        $admin->password = Hash::make($password);
        $admin->save();

        $this->command->info('Platform admin: '.$email);
    }
}
