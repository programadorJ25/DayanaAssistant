<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\ConversationSummaryService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Actualiza el resumen persistente de la conversación. Es opcional:
 * si falla (sin presupuesto de IA, error de red), no pasa nada y se
 * reintenta más adelante con un mensaje posterior. Nunca bloquea la
 * respuesta al usuario.
 */
class SummarizeConversation implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 1;

    // Menor que ProcessTelegramUpdate::TIMEOUT y que retry_after.
    public int $timeout = 120;

    public int $uniqueFor = 300;

    public function __construct(public int $userId)
    {
        $this->onConnection('database');
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(ConversationSummaryService $summaries): void
    {
        $user = User::find($this->userId);

        if (!$user) {
            return;
        }

        try {
            $summaries->summarize($user);
        } catch (Throwable $e) {
            Log::info('Dayana conversation summary skipped', [
                'type' => get_class($e),
            ]);
        }
    }
}
