<?php

namespace App\Console\Commands;

use App\Services\HealthService;
use App\Services\TelegramService;
use App\Services\TelegramUpdateService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class TelegramListen extends Command
{
    protected $signature = 'telegram:listen';

    protected $description =
        'Escuchar y almacenar mensajes de Dayana';

    public function handle(
        TelegramService $telegram,
        TelegramUpdateService $updates
    ): int {
        if (!config('services.telegram.allowed_user_id')) {
            $this->error(
                'Usuario autorizado no configurado.'
            );

            return self::FAILURE;
        }

        if (
            config('services.telegram.mode') !== 'polling'
        ) {
            $this->error(
                'Dayana no está configurada en modo polling.'
            );

            return self::FAILURE;
        }

        // Si Telegram no responde al arrancar, esperar en lugar
        // de salir: salir rápido deja el proceso en FATAL.
        $webhook = $this->webhookInfoWithRetry($telegram);

        if (!empty($webhook['result']['url'])) {
            $this->error('Existe un webhook activo.');

            return self::FAILURE;
        }

        $this->info('====================================');
        $this->info(' DAYANA AI - TELEGRAM LISTENER');
        $this->info('====================================');

        $this->info('Modo: Long Polling');
        $this->info('Procesamiento: Database Queue');
        $this->info('Esperando mensajes...');
        $this->line('Presiona Ctrl+C para detener.');
        $this->newLine();

        // Conservar nuestro offset anterior.
        $offset = Cache::get('telegram_update_offset');

        $failures = 0;

        while (true) {
            try {
                $response = $telegram->getUpdates(
                    $offset,
                    20
                );

                // Latido para assistant:health.
                $failures = 0;

                Cache::forever(
                    HealthService::LISTENER_HEARTBEAT_KEY,
                    now()->toIso8601String()
                );

                foreach ($response['result'] ?? [] as $update) {
                    $updateId = $update['update_id'];

                    $record = $updates->receive(
                        $update,
                        'polling'
                    );

                    if ($record) {
                        $this->info(
                            '[' . now()->format('H:i:s') . '] '
                            . "Actualización {$updateId} almacenada."
                        );
                    } else {
                        $this->line(
                            "Actualización {$updateId} ignorada."
                        );
                    }

                    // Confirmar el mensaje únicamente
                    // después de almacenarlo correctamente.
                    $nextOffset = $updateId + 1;

                    Cache::forever(
                        'telegram_update_offset',
                        $nextOffset
                    );

                    $offset = $nextOffset;
                }

            } catch (Throwable $e) {
                $failures++;

                // Registrar el primer error y luego uno de cada
                // diez, para no saturar la bitácora.
                if ($failures === 1 || $failures % 10 === 0) {
                    $this->error(
                        'Error del listener: '
                        . get_class($e)
                        . " (fallo consecutivo {$failures})"
                    );
                }

                // Espera creciente: 5, 10, 20, 40 y 60 s.
                sleep(min(5 * (2 ** min($failures - 1, 4)), 60));
            }
        }
    }

    protected function webhookInfoWithRetry(
        TelegramService $telegram
    ): array {
        $delay = 5;

        while (true) {
            try {
                return $telegram->getWebhookInfo();
            } catch (Throwable $e) {
                $this->error(
                    'Telegram no disponible al iniciar ('
                    . get_class($e)
                    . "). Reintento en {$delay} s."
                );

                sleep($delay);

                $delay = min($delay * 2, 60);
            }
        }
    }
}
