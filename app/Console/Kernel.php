<?php

namespace App\Console;

use App\Http\Services\Admin\Health\QueueStatus;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Cache;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Schedule commands to run periodically.
        $schedule->command('invites:send-initial')->everyTenMinutes();
        $schedule->command('invites:resend')->dailyAt('08:00');
        $schedule->command('invites:expire')->dailyAt('01:00')->withoutOverlapping()->onOneServer();
        $schedule->command('budget-item:reminders')->daily();
        $schedule->command('admin:audit-prune')->dailyAt('03:00')->withoutOverlapping()->onOneServer();
        $schedule->command('modules:prune-overrides')->dailyAt('03:30')->withoutOverlapping()->onOneServer();
        $schedule->command('impersonation:close-expired')->everyMinute()->withoutOverlapping()->onOneServer();
        $schedule->call(fn () => Cache::put(QueueStatus::HEARTBEAT_KEY, now()->toIso8601String(), 600))->name('health-heartbeat')->everyMinute();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__ . '/Commands');

        require base_path('routes/console.php');
    }
}
