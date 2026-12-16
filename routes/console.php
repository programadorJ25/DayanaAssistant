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

// assistant:health NO se programa aquí: el scheduler usa el caché de la
// base de datos para sus candados y dejaría de correr justo cuando MySQL
// falla. Se ejecuta desde cron: deploy/cron/dayana-health.
