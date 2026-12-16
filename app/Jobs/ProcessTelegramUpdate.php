<?php

namespace App\Jobs;

use App\Models\TelegramUpdate;
use App\Services\ErrorReporter;
use App\Services\TelegramMessageHandler;
use App\Services\TelegramService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ProcessTelegramUpdate implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    // Debe ser menor que retry_after de la cola (660 s en el VPS);
    // assistant:health lo verifica.
    public const TIMEOUT = 600;

    public int $timeout = self::TIMEOUT;

    public bool $failOnTimeout = true;

    public function __construct(
        public int $telegramUpdateId
    ) {}

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(
        TelegramMessageHandler $handler
    ): void {
        $lock = Cache::lock(
            'telegram:processing:' . $this->telegramUpdateId,
            650
        );

        if (!$lock->get()) {
            $this->release(15);

            return;
        }

        try {
            $update = TelegramUpdate::find(
                $this->telegramUpdateId
            );

            if (!$update) {
                return;
            }

            // No procesar mensajes ya terminados.
            if (
                $update->status ===
                TelegramUpdate::STATUS_PROCESSED
            ) {
                return;
            }

            $update->increment('attempts');

            $update->update([
                'status' =>
                    TelegramUpdate::STATUS_PROCESSING,
                'last_error' => null,
            ]);

            // Reutilizar nuestro procesador existente.
            $handler->handle($update->payload);

            $update->update([
                'status' =>
                    TelegramUpdate::STATUS_PROCESSED,
                'processed_at' => now(),
                'last_error' => null,
            ]);

        } catch (Throwable $e) {

            TelegramUpdate::whereKey(
                $this->telegramUpdateId
            )->update([
                'status' =>
                    TelegramUpdate::STATUS_PENDING,
                'last_error' => get_class($e),
            ]);

            // Laravel gestionará los reintentos.
            throw $e;

        } finally {
            $lock->release();
        }
    }

    /**
     * Se ejecuta cuando se agotan los intentos.
     */
    public function failed(?Throwable $exception): void
    {
        $changed = TelegramUpdate::whereKey(
            $this->telegramUpdateId
        )
            ->where(
                'status',
                '!=',
                TelegramUpdate::STATUS_PROCESSED
            )
            ->update([
                'status' =>
                    TelegramUpdate::STATUS_FAILED,
                'last_error' => $exception
                    ? get_class($exception)
                    : 'Unknown error',
            ]);

        if ($changed > 0) {
            $this->notifyUser($exception);
        }
    }

    /**
     * Una solicitud que se agotó no debe dejar al usuario sin respuesta.
     * Mejor esfuerzo: si Telegram tampoco responde, solo queda en el log.
     */
    protected function notifyUser(?Throwable $exception): void
    {
        try {
            $update = TelegramUpdate::find($this->telegramUpdateId);
            $payload = $update?->payload ?? [];

            $chatId = $payload['message']['chat']['id']
                ?? $payload['callback_query']['message']['chat']['id']
                ?? null;

            if ($chatId === null) {
                return;
            }

            $errors = app(ErrorReporter::class);

            $report = $errors->report(
                $exception ?? new \RuntimeException('Unknown error'),
                [
                    'update_id' => $update->update_id,
                    'operation' => 'job_failed',
                ]
            );

            app(TelegramService::class)->sendMessage(
                $chatId,
                $errors->format($report['code'], $report['ref'], [
                    'state' => 'Tu mensaje quedó registrado, pero no pude terminar '
                        . 'de procesarlo. No te confirmo ninguna acción porque no '
                        . 'pude verificarla.',
                ])
            );
        } catch (Throwable $e) {
            \Illuminate\Support\Facades\Log::warning(
                'Dayana failure notice not delivered',
                ['type' => get_class($e)]
            );
        }
    }
}
