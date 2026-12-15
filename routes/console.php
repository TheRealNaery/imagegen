<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The safety net for lost webhooks and unanswered submissions.
Schedule::command('pixelforge:reconcile')->everyMinute()->withoutOverlapping();
