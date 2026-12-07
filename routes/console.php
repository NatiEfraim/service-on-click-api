<?php

use App\Console\Commands\AdvanceWorkflowCommand;
use App\Console\Commands\ExportBookingStatusJsonBucketCommand;
use App\Console\Commands\ExportBookingStatusJsonFtpCommand;
use App\Console\Commands\ExportOrgJsonBucketCommand;
use App\Console\Commands\ExportOrgJsonFtpCommand;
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

Schedule::command(AdvanceWorkflowCommand::class)
    ->everyFiveMinutes()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping(10);



// Schedule::command(ExportUsersJsonFtpCommand::class)
//     ->everyFifteenMinutes()
//     ->timezone(config('app.timezone'))
//     ->onOneServer()
//     ->withoutOverlapping(15);

// Schedule::command(ExportBookingStatusJsonFtpCommand::class)
//     ->everyThirtyMinutes()
//     ->timezone(config('app.timezone'))
//     ->onOneServer()
//     ->withoutOverlapping(15);

// Schedule::command(ExportSysRefJsonFtpCommand::class)
//     ->everyFifteenMinutes()
//     ->timezone(config('app.timezone'))
//     ->onOneServer()
//     ->withoutOverlapping(15);

// r2b: the organization file (every unit with its departments) through the hatch - the tree changes rarely, so once an
// hour at minute 5 is enough. ONLY FOR THE PROD BRANCH: keep it commented here and uncomment it on prod, and only ONE
// of the two org lines (this one or the :bucket one below) - they share the units.is_exported / departments.is_exported
// flag, so whichever runs first takes the delta.
// Schedule::command(ExportOrgJsonFtpCommand::class)
//     ->hourlyAt(5)
//     ->timezone(config('app.timezone'))
//     ->onOneServer()
//     ->withoutOverlapping(15);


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

// r2b: the organization file to the bucket alone (export-json/org), for when HATCH_ENABLED=false. ONLY FOR THE PROD
// BRANCH, and never together with the :ftp line above: while the hatch is on this one steps aside by itself
// (skipped=digital_hatch), so the two can live side by side, but one is all prod needs.
// Schedule::command(ExportOrgJsonBucketCommand::class)
//     ->hourlyAt(35)
//     ->timezone(config('app.timezone'))
//     ->onOneServer()
//     ->withoutOverlapping(15);

// arrives before its booking simply waits for its next run.

// Schedule::command(ImportBookingJsonFtpCommand::class)
//     ->everyFifteenMinutes()
//     ->timezone(config('app.timezone'))
//     ->onOneServer()
//     ->withoutOverlapping(15);

// Schedule::command(ImportFileFtpCommand::class)
//     ->cron('*/20 * * * *')
//     ->timezone(config('app.timezone'))
//     ->onOneServer()
//     ->withoutOverlapping(15);

// Schedule::command(ImportApplicationLogJsonFtpCommand::class)
//     ->cron('*/20 * * * *')
//     ->timezone(config('app.timezone'))
//     ->onOneServer()
//     ->withoutOverlapping(15);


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
