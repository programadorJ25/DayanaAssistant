<?php

namespace App\Console\Commands;

use App\Jobs\ProcessTelegramUpdate;
use App\Models\TelegramUpdate;
use Illuminate\Console\Command;

/**
 * Herramienta MANUAL para mensajes que quedaron guardados pero sin job.
 *
 * Por defecto solo lista (no cambia nada). Con --confirm vuelve a
 * encolar únicamente los mensajes en estado "pending". No toca los
 * "failed" ni los "processed", y no está programada en ningún lado.
 *
 * Es seguro repetirla: ProcessTelegramUpdate omite los mensajes ya
 * procesados y usa un candado por mensaje.
 */
class RequeuePendingUpdates extends Command
{
    protected $signature = 'assistant:requeue-pending
        {--older-than=30 : Minutos mínimos sin procesarse}
        {--limit=20 : Máximo de mensajes a tratar}
        {--confirm : Encolar de verdad (sin esto solo se lista)}';

    protected $description =
        'Listar o re-encolar mensajes pendientes sin procesar (manual)';

    public function handle(): int
    {
        $minutes = max(1, (int) $this->option('older-than'));
        $limit = max(1, min(200, (int) $this->option('limit')));

        $pending = TelegramUpdate::query()
            ->where('status', TelegramUpdate::STATUS_PENDING)
            ->where('created_at', '<=', now()->subMinutes($minutes))
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'update_id', 'attempts', 'created_at']);

        if ($pending->isEmpty()) {
            $this->info(
                "No hay mensajes pendientes de más de {$minutes} min."
            );

            return self::SUCCESS;
        }

        // Solo identificadores y fechas: nunca el contenido del mensaje.
        $this->table(
            ['id', 'update_id', 'intentos', 'recibido'],
            $pending->map(fn($u) => [
                $u->id,
                $u->update_id,
                $u->attempts,
                $u->created_at,
            ])->all()
        );

        if (!$this->option('confirm')) {
            $this->warn(
                'Solo listado. Para re-encolar agrega --confirm.'
            );

            return self::SUCCESS;
        }

        foreach ($pending as $update) {
            ProcessTelegramUpdate::dispatch($update->id)
                ->onConnection('database')
                ->onQueue('telegram');
        }

        $this->info($pending->count() . ' mensaje(s) re-encolado(s).');

        return self::SUCCESS;
    }
}
