<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Latido del worker: si este job se ejecuta, la cola, la base
 * de datos y el worker están funcionando de punta a punta.
 */
class WorkerHeartbeat implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public const CACHE_KEY = 'assistant:heartbeat:worker';

    public int $tries = 1;

    public int $timeout = 30;

    // Evita acumular latidos mientras el worker está detenido.
    public int $uniqueFor = 600;

    public function __construct()
    {
        $this->onConnection('database');
        $this->onQueue('telegram');
    }

    public function handle(): void
    {
        Cache::forever(
            self::CACHE_KEY,
            now()->toIso8601String()
        );
    }
}
