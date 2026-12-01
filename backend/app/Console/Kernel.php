<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\DB;
use Storage;
class Kernel extends ConsoleKernel
{

    protected function schedule(Schedule $schedule): void
    {
        //Daily order reminder
        // $schedule->command('daily:order')
        //          ->timezone('Asia/Dhaka')
        //          ->dailyAt('22:00'); 
        
        //Change daily meal status
        // $schedule->command('status:pending')
        //          ->timezone('Asia/Dhaka')
        //          ->dailyAt('21:44'); 

        // //Daily Database Backup
        // $schedule->command('backup:clean')->timezone('Asia/Dhaka')->dailyAt('22:09');
        // $schedule->command('backup:run')->timezone('Asia/Dhaka')->dailyAt('22:09');

        $schedule->command('some:payment')
                 ->timezone('Asia/Dhaka')
                 ->monthlyOn(11, '08:00');
                 
        $schedule->command('user:inactive')
                ->timezone('Asia/Dhaka')
                ->monthlyOn(16, '08:00');

        $schedule->command('monthly:report')
                ->timezone('Asia/Dhaka')
                ->lastDayOfMonth('22:00');

        $schedule->call(function (): void {
            DB::table('assistant_action_audits')
                ->whereIn('status', ['pending', 'expired'])
                ->where('expires_at', '<=', now())
                ->delete();
        })->dailyAt('03:15')
            ->timezone('Asia/Dhaka')
            ->name('purge-expired-assistant-action-drafts')
            ->withoutOverlapping();

    }


    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
