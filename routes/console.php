<?php

use App\Console\Commands\ExpireLoyaltyPointsCommand;
use App\Console\Commands\NotifyBranchSubscriptionExpiryCommand;
use App\Console\Commands\NotifyUpcomingDeliveriesCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command(NotifyUpcomingDeliveriesCommand::class)
    ->dailyAt('08:00')
    ->withoutOverlapping();

Schedule::command(NotifyBranchSubscriptionExpiryCommand::class)
    ->dailyAt('08:00')
    ->withoutOverlapping();

Schedule::command(ExpireLoyaltyPointsCommand::class)
    ->dailyAt('02:00')
    ->withoutOverlapping();

// Shared hosting without a permanent worker: the queue is emptied every minute on the scheduler's
// own cron.
Schedule::command('queue:work --stop-when-empty --max-time=600')
    ->everyMinute()
    ->withoutOverlapping(15)
    ->runInBackground();

// The ZIP files built by BuildMediaZipJob are deleted after 24 hours.
Schedule::call(function () {
    $disk = Storage::disk('local');
    foreach ($disk->allFiles('zips') as $file) {
        if ($disk->lastModified($file) < now()->subDay()->getTimestamp()) {
            $disk->deleteDirectory(dirname($file));
        }
    }
})->hourly()->name('prune-media-zips');
