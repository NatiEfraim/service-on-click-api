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
use Illuminate\Support\Facades\Schedule;

// Route types (the clearance grant): a request whose interview moment has passed moves on, and - when CLEARANCE_AUTO_CLOSE is on - a request
// the clearance registry confirms is closed. Runs in the process itself (no queue worker needed).
Schedule::command(AdvanceWorkflowCommand::class)
    ->everyFiveMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(10);



// r2b: the users file (people with their roles) goes to the FTP - every 15 minutes.
Schedule::command(ExportUsersJsonFtpCommand::class)
    ->everyFifteenMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(15);

// r2b: the booking status file goes to the FTP - every 30 minutes.
Schedule::command(ExportBookingStatusJsonFtpCommand::class)
    ->everyThirtyMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(15);

// r2b: the system references file goes to the FTP - every 15 minutes (the sha256 ledger skips an unchanged file).
Schedule::command(ExportSysRefJsonFtpCommand::class)
    ->everyFifteenMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(15);

// r2b, the BUCKET channel (2026-11-30): the same streams also go straight to the bucket, for the deployments where the
// two systems share it and no hatch sits between them. Each command queues one job; a stream whose own guard says the
// hatch owns it (the users file) simply skips itself, so having both channels on the clock is safe.

// r2b: the users file to the bucket - every 10 minutes.
Schedule::command(ExportUsersJsonBucketCommand::class)
    ->everyTenMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(10);

// r2b: the booking status file to the bucket - every 10 minutes.
Schedule::command(ExportBookingStatusJsonBucketCommand::class)
    ->everyTenMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(10);

// r2b: the system references file to the bucket - every 30 minutes (the references change rarely; the sha256 ledger
// keeps an unchanged file from being written twice).
Schedule::command(ExportSysRefJsonBucketCommand::class)
    ->everyThirtyMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(15);

// b2r: each import runs on its own clock, nothing chains. The bookings come most often; the files and the logs
// belong to bookings, so their 20-minute slots make sure the bookings are already loaded and saved, and one that
// arrives before its booking simply waits for its next run.

// b2r: the booking json files are taken from the FTP into the bucket and imported - every 15 minutes.
Schedule::command(ImportBookingJsonFtpCommand::class)
    ->everyFifteenMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(15);

// b2r: the attachment files - every 20 minutes (defined before the logs: in a shared minute the files run first).
Schedule::command(ImportFileFtpCommand::class)
    ->cron('*/20 * * * *')
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(15);

// b2r: the application logs - every 20 minutes, after the files; a log belongs to a booking that is already saved.
Schedule::command(ImportApplicationLogJsonFtpCommand::class)
    ->cron('*/20 * * * *')
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(15);

// b2r, the BUCKET channel (2026-11-30): what is already waiting in the bucket's import folders is taken on its own
// clock, hatch or no hatch. The same convention as the :ftp trio - bookings most often, and in a shared minute the
// definition order runs the bookings, then the files, then the logs.

// b2r: the booking json files waiting in the bucket - every 10 minutes.
Schedule::command(ImportBookingJsonBucketCommand::class)
    ->everyTenMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(10);

// b2r: the attachment files waiting in the bucket - every 15 minutes (before the logs).
Schedule::command(ImportFileBucketCommand::class)
    ->everyFifteenMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(15);

// b2r: the application logs waiting in the bucket - every 15 minutes, after the files.
Schedule::command(ImportApplicationLogJsonBucketCommand::class)
    ->everyFifteenMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(15);
