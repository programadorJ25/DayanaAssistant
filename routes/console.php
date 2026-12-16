<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Jobs\WorkerHeartbeat;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('assistant:notify')
    ->everyMinute()
    ->withoutOverlapping(10);

// Latido de punta a punta: scheduler -> cola -> worker.
Schedule::job(new WorkerHeartbeat)
    ->everyFiveMinutes();

// Comprobación de salud, alertas y ping al monitor externo.
Schedule::command('assistant:health --alert --ping')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);
