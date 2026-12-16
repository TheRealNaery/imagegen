<?php

use App\Models\ReferenceUpload;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The safety net for lost webhooks and unanswered submissions.
Schedule::command('pixelforge:reconcile')->everyMinute()->withoutOverlapping();

// Uploaded reference images, an hour after their signed links expire.
Schedule::command('model:prune', ['--model' => [ReferenceUpload::class]])->hourly()->withoutOverlapping();
