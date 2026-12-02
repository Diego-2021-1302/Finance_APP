<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('finance:send-due-reminders')
    ->dailyAt('08:00')
    ->timezone('America/Santo_Domingo')
    ->withoutOverlapping();

Schedule::command('finance:generate-income-occurrences')
    ->dailyAt('00:10')
    ->timezone('America/Santo_Domingo')
    ->withoutOverlapping();

Schedule::command('finance:generate-occurrences')
    ->daily()
    ->timezone('America/Santo_Domingo')
    ->withoutOverlapping();

Schedule::command('finance:capture-debt-history')
    ->monthlyOn(28, '23:55')
    ->timezone('America/Santo_Domingo')
    ->withoutOverlapping();

Schedule::command('finance:process-card-cutoffs')
    ->dailyAt('00:05')
    ->timezone('America/Santo_Domingo')
    ->withoutOverlapping();

Schedule::command('finance:accrue-loan-interest')
    ->dailyAt('00:20')
    ->timezone('America/Santo_Domingo')
    ->withoutOverlapping();

