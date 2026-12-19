<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *a
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        if (config('push.pull_chat')) {
            $schedule->command('chat:pull')->everyMinute()->withoutOverlapping(3);
        }

        // Keep both queues moving when a supervised worker is offline.
        foreach (['chats', 'push'] as $queue) {
            $schedule->command("queue:work push --queue={$queue} --stop-when-empty --max-time=20 --timeout=45 --tries=7 --sleep=0")
                ->everyMinute()
                ->withoutOverlapping(3)
                ->runInBackground();
        }

        $schedule->call(fn () => \Illuminate\Support\Facades\DB::table('push_events')
            ->where('created_at', '<', now()->subDays(3))->delete())->daily();
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
