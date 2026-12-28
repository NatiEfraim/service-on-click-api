<?php

use App\Console\Commands\AdvanceWorkflowCommand;
use App\Console\Commands\ExportBookingStatusJsonBucketCommand;
use App\Console\Commands\ExportBookingStatusJsonFtpCommand;
use App\Console\Commands\ExportSysRefJsonBucketCommand;
use App\Console\Commands\ExportSysRefJsonFtpCommand;
use App\Console\Commands\ExportOrgJsonBucketCommand;
use App\Console\Commands\ExportOrgJsonFtpCommand;
use App\Console\Commands\ExportUsersJsonBucketCommand;
use App\Console\Commands\ExportUsersJsonFtpCommand;
use App\Console\Commands\ImportApplicationLogJsonBucketCommand;
use App\Console\Commands\ImportApplicationLogJsonFtpCommand;
use App\Console\Commands\ImportBookingJsonBucketCommand;
use App\Console\Commands\ImportBookingJsonFtpCommand;
use App\Console\Commands\ImportFileBucketCommand;
use App\Console\Commands\ImportFileFtpCommand;
use App\Console\Commands\VaticanSyncRanksCommand;
use App\Console\Commands\VaticanSyncUnitsCommand;
use App\Console\Commands\VaticanSyncUsersCommand;
use Illuminate\Support\Facades\Schedule;

Schedule::command(AdvanceWorkflowCommand::class)
    ->everyFiveMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(10);

// Vatican, nightly: the unit list at midnight, the rank list at 00:05, then the people a quarter of an hour after midnight
// (they need the unit list): those of חט"ל are brought, and everybody here is checked for having moved or left.
Schedule::command(VaticanSyncUnitsCommand::class)
    ->dailyAt('00:00')
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(30);

Schedule::command(VaticanSyncRanksCommand::class)
    ->dailyAt('00:05')
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(30);

Schedule::command(VaticanSyncUsersCommand::class)
    ->dailyAt('00:15')
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(60);


// r2b: the organization file (units with their departments and booking types) - before the users file, whose people name
// their unit and department by the ids it carries. Commands due in the same minute run in the order they are written.
Schedule::command(ExportOrgJsonFtpCommand::class)
    ->everyFifteenMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(15);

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


// r2b: the organization file to the bucket - every 10 minutes, before the users file.
// Schedule::command(ExportOrgJsonBucketCommand::class)
//     ->everyTenMinutes()
//     ->timezone(config('app.timezone'))
//     ->onOneServer()
//     ->withoutOverlapping(10);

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
