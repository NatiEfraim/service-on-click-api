<?php

use App\Console\Commands\AdvanceWorkflowCommand;
use App\Console\Commands\ExportBookingStatusJsonBucketCommand;
use App\Console\Commands\ExportBookingStatusJsonFtpCommand;
use App\Console\Commands\ExportSysRefJsonBucketCommand;
use App\Console\Commands\ExportSysRefJsonFtpCommand;
use App\Console\Commands\ExportUsersJsonBucketCommand;
use App\Console\Commands\ExportUsersJsonFtpCommand;
use App\Console\Commands\ImportApplicationLogJsonBucketCommand;
use App\Console\Commands\ImportApplicationLogJsonFtpCommand;
use App\Console\Commands\ImportBookingJsonBucketCommand;
use App\Console\Commands\ImportBookingJsonFtpCommand;
use App\Console\Commands\ImportFileBucketCommand;
use App\Console\Commands\ImportFileFtpCommand;
use App\Console\Commands\VaticanSyncUnitsCommand;
use App\Console\Commands\VaticanSyncUsersCommand;
use Illuminate\Support\Facades\Schedule;

<<<<<<< HEAD
Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');


// These commands only queue jobs, so a queue worker must be running.

// Booking files in import-json/booking-data (ImportBookingJsonChunkJob).
Schedule::command(ImportBookingJsonCommand::class)
    ->cron(config('app.jobs.import_booking_json.cron'))
    ->timezone(config('app.timezone'))
    ->withoutOverlapping();

// Application logs; a minute after the bookings because a log belongs to a booking.
Schedule::command(ImportApplicationLogJsonCommand::class)
    ->cron(config('app.jobs.import_application_log_json.cron'))
    ->timezone(config('app.timezone'))
    ->withoutOverlapping();

// Sends decisions back to the mobile app as r2b files (BookingStatusExportService).
// Writes files itself (no queue worker); the lock expires after 10 minutes so a killed run cannot block the schedule.
// Schedule::command(ExportBookingStatusJsonCommand::class)
//     ->cron(config('app.export_json.cron'))
//     ->timezone(config('app.timezone'))
//     ->withoutOverlapping(10);

// // Nightly: a changed or removed audit row breaks its hash chain.
// Schedule::command(VerifyAuditLogCommand::class)
//     ->dailyAt('02:30')
//     ->timezone(config('app.timezone'))
//     ->withoutOverlapping(120);

// // Only the minutes after a double click matter; older keys are removed.
// Schedule::call(fn () => DB::table('idempotency_keys')->where('created_at', '<', now()->subDays(2))->delete())
//     ->name('idempotency-keys:prune')
//     ->dailyAt('03:00')
//     ->timezone(config('app.timezone'))
//     ->withoutOverlapping(10);
=======
Schedule::command(AdvanceWorkflowCommand::class)
    ->everyFiveMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(10);

// Vatican, nightly: the unit list at midnight, then the people of חט"ל a quarter of an hour later (they need the list).
Schedule::command(VaticanSyncUnitsCommand::class)
    ->dailyAt('00:00')
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(30);

Schedule::command(VaticanSyncUsersCommand::class)
    ->dailyAt('00:15')
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(60);



Schedule::command(ExportUsersJsonFtpCommand::class)
    ->everyFifteenMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(15);

Schedule::command(ExportBookingStatusJsonFtpCommand::class)
    ->everyThirtyMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(15);

Schedule::command(ExportSysRefJsonFtpCommand::class)
    ->everyFifteenMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(15);


// r2b: the users file to the bucket - every 10 minutes.
// Schedule::command(ExportUsersJsonBucketCommand::class)
//     ->everyTenMinutes()
//     ->timezone(config('app.timezone'))
//     ->onOneServer()
//     ->withoutOverlapping(10);

// Schedule::command(ExportBookingStatusJsonBucketCommand::class)
//     ->everyTenMinutes()
//     ->timezone(config('app.timezone'))
//     ->onOneServer()
//     ->withoutOverlapping(10);

// keeps an unchanged file from being written twice).
// Schedule::command(ExportSysRefJsonBucketCommand::class)
//     ->everyThirtyMinutes()
//     ->timezone(config('app.timezone'))
//     ->onOneServer()
//     ->withoutOverlapping(15);

// arrives before its booking simply waits for its next run.

Schedule::command(ImportBookingJsonFtpCommand::class)
    ->everyFifteenMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(15);

Schedule::command(ImportFileFtpCommand::class)
    ->cron('*/20 * * * *')
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(15);

Schedule::command(ImportApplicationLogJsonFtpCommand::class)
    ->cron('*/20 * * * *')
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(15);


// Schedule::command(ImportBookingJsonBucketCommand::class)
//     ->everyTenMinutes()
//     ->timezone(config('app.timezone'))
//     ->onOneServer()
//     ->withoutOverlapping(10);

// Schedule::command(ImportFileBucketCommand::class)
//     ->everyFifteenMinutes()
//     ->timezone(config('app.timezone'))
//     ->onOneServer()
//     ->withoutOverlapping(15);

// Schedule::command(ImportApplicationLogJsonBucketCommand::class)
//     ->everyFifteenMinutes()
//     ->timezone(config('app.timezone'))
//     ->onOneServer()
//     ->withoutOverlapping(15);
>>>>>>> e3c4e757eabb7565ca69cfefec5252e95b7bd336
