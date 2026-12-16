<?php

namespace App\Services;

use App\Jobs\ProcessTelegramUpdate;
use App\Jobs\WorkerHeartbeat;
use App\Models\TelegramUpdate;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class HealthService
{
    public const OK = 'ok';
    public const WARN = 'warn';
    public const FAIL = 'fail';

    public const LISTENER_HEARTBEAT_KEY =
    'assistant:heartbeat:listener';

    protected const ALERTING_KEY = 'assistant:health:alerting';

    /**
     * Ejecutar todas las comprobaciones.
     *
     * @return array{status:string,checks:array<int,array{name:string,status:string,message:string}>,generated_at:string}
     */
    public function run(bool $includeTelegram = false): array
    {
        $checks = [];

        $database = $this->checkDatabase();
        $checks[] = $database;

        // Sin base de datos no se pueden evaluar las demás.
        if ($database['status'] === self::OK) {
            // Si la base de datos cae a mitad de la revisión, cada
            // comprobación falla de forma controlada en lugar de
            // abortar el comando.
            $checks[] = $this->safely(
                'configuracion_de_cola',
                fn() => $this->checkQueueConfig()
            );
            $checks[] = $this->safely(
                'latido_del_worker',
                fn() => $this->checkWorkerHeartbeat()
            );
            $checks[] = $this->safely(
                'cola_telegram',
                fn() => $this->checkQueueBacklog()
            );
            $checks[] = $this->safely(
                'latido_del_listener',
                fn() => $this->checkListenerHeartbeat()
            );
            $checks[] = $this->safely(
                'mensajes_sin_procesar',
                fn() => $this->checkStaleUpdates()
            );
            $checks[] = $this->safely(
                'jobs_fallidos',
                fn() => $this->checkFailedJobs()
            );
            $checks[] = $this->safely(
                'openai',
                fn() => $this->checkOpenAi()
            );
            $checks[] = $this->safely(
                'presupuesto_ia',
                fn() => $this->checkAiBudget()
            );
            $checks[] = $this->safely(
                'google_drive',
                fn() => $this->checkDrive()
            );

            if ($includeTelegram) {
                $checks[] = $this->safely(
                    'telegram',
                    fn() => $this->checkTelegram()
                );
            }
        }

        return [
            'status' => $this->overall($checks),
            'checks' => $checks,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Almacén para el estado de las alertas (cooldown y "en alerta").
     *
     * Por defecto es el almacén de archivos: así las alertas siguen
     * funcionando cuando MySQL está caído, que es justo cuando más
     * hacen falta. Las pruebas lo cambian a "array".
     */
    protected function state(): \Illuminate\Contracts\Cache\Repository
    {
        return Cache::store(
            (string) config('assistant.health.state_store', 'file')
        );
    }

    /**
     * Ejecutar una comprobación sin que una excepción aborte el resto.
     */
    protected function safely(string $name, callable $check): array
    {
        try {
            return $check();
        } catch (Throwable $e) {
            return $this->check(
                $name,
                self::FAIL,
                'No se pudo comprobar (' . get_class($e) . ').'
            );
        }
    }

    public function overall(array $checks): string
    {
        $statuses = array_column($checks, 'status');

        if (in_array(self::FAIL, $statuses, true)) {
            return self::FAIL;
        }

        if (in_array(self::WARN, $statuses, true)) {
            return self::WARN;
        }

        return self::OK;
    }

    /**
     * Mantenimiento activo: archivo de pausa o app en modo down.
     */
    public function inMaintenance(): bool
    {
        $flag = (string) config(
            'assistant.health.maintenance_flag'
        );

        if ($flag !== '' && file_exists($flag)) {
            return true;
        }

        return app()->isDownForMaintenance();
    }

    /**
     * Enviar (o limpiar) la alerta por Telegram.
     * Devuelve true si se envió un mensaje.
     */
    public function alert(array $result): bool
    {
        // Fallas, y avisos marcados para notificar (OpenAI, presupuesto,
        // Drive): no deben apagar el monitor externo, pero sí avisar al
        // administrador con la misma deduplicación y cooldown.
        $failing = array_values(array_filter(
            $result['checks'],
            fn($check) => $check['status'] === self::FAIL
                || !empty($check['notify'])
        ));

        if ($failing === []) {
            if ($this->state()->pull(self::ALERTING_KEY)) {
                return $this->send(
                    "✅ Dayana se recuperó. "
                        . "Las comprobaciones de salud vuelven a estar en orden."
                );
            }

            return false;
        }

        $names = array_column($failing, 'name');
        sort($names);

        $key = 'assistant:health:alert:'
            . sha1(implode('|', $names));

        $cooldown = max(1, (int) config(
            'assistant.health.alert_cooldown_minutes',
            60
        ));

        if (!$this->state()->add($key, 1, now()->addMinutes($cooldown))) {
            return false;
        }

        $lines = array_map(
            fn($check) => "• {$check['name']}: {$check['message']}",
            $failing
        );

        $sent = $this->send(
            "🚨 Dayana detectó una falla:\n"
                . implode("\n", $lines)
        );

        if ($sent) {
            $this->state()->forever(self::ALERTING_KEY, 1);
        } else {
            // Reintentar en la siguiente comprobación.
            $this->state()->forget($key);
        }

        return $sent;
    }

    /**
     * Ping al monitor externo, solo si todo está sin fallas.
     */
    public function ping(array $result): bool
    {
        $url = (string) config('assistant.health.ping_url');

        if ($url === '' || $result['status'] === self::FAIL) {
            return false;
        }

        try {
            return Http::timeout(10)->get($url)->successful();
        } catch (Throwable $e) {
            Log::warning('Dayana health ping failed', [
                'type' => get_class($e),
            ]);

            return false;
        }
    }

    protected function send(string $text): bool
    {
        try {
            app(TelegramService::class)->sendMessage(
                (string) config(
                    'services.telegram.allowed_user_id'
                ),
                $text
            );

            return true;
        } catch (Throwable $e) {
            Log::warning('Dayana health alert failed', [
                'type' => get_class($e),
            ]);

            return false;
        }
    }

    protected function check(
        string $name,
        string $status,
        string $message
    ): array {
        return [
            'name' => $name,
            'status' => $status,
            'message' => $message,
        ];
    }

    protected function notice(string $name, string $message): array
    {
        return $this->check($name, self::WARN, $message) + ['notify' => true];
    }

    /**
     * Fallas persistentes de OpenAI: solicitudes inciertas (sin respuesta
     * confirmada) recientes sin ninguna completada después.
     */
    protected function checkOpenAi(): array
    {
        $window = now()->subMinutes(30);
        $threshold = max(1, (int) config('assistant.health.openai_failures_threshold', 3));

        $uncertain = \App\Models\AiUsageLog::where('status', 'uncertain')
            ->where('created_at', '>=', $window)
            ->count();

        $lastOk = \App\Models\AiUsageLog::where('status', 'completed')
            ->where('created_at', '>=', $window)
            ->exists();

        if ($uncertain >= $threshold && !$lastOk) {
            return $this->notice(
                'openai',
                "{$uncertain} solicitudes sin respuesta en 30 min (DAY-AI-001)."
            );
        }

        return $this->check('openai', self::OK, 'Sin fallas persistentes.');
    }

    protected function checkAiBudget(): array
    {
        $totals = app(AiUsageService::class)->totals();

        if ($totals['monthly_remaining'] <= 0 || $totals['daily_remaining'] <= 0) {
            return $this->notice(
                'presupuesto_ia',
                'Presupuesto de IA agotado (DAY-AI-002); los comandos '
                    . 'deterministas siguen disponibles.'
            );
        }

        return $this->check('presupuesto_ia', self::OK, 'Presupuesto disponible.');
    }

    protected function checkDrive(): array
    {
        $revoked = \App\Models\GoogleConnection::where('status', '!=', 'connected')->count();

        if ($revoked > 0) {
            return $this->notice(
                'google_drive',
                'Google Drive desconectado o revocado (DAY-GD-001).'
            );
        }

        $stuck = \App\Models\DriveFile::whereIn('status', [
            \App\Models\DriveFile::PENDING,
            \App\Models\DriveFile::FAILED,
        ])->where('updated_at', '<=', now()->subMinutes(60))->count();

        if ($stuck > 0) {
            return $this->notice(
                'google_drive',
                "{$stuck} archivo(s) sin subir tras 60 min (DAY-GD-002)."
            );
        }

        return $this->check('google_drive', self::OK, 'Drive en orden.');
    }

    protected function minutesSince(string $iso): float
    {
        return (
            now()->getTimestamp()
            - Carbon::parse($iso)->getTimestamp()
        ) / 60;
    }

    protected function checkDatabase(): array
    {
        try {
            DB::select('select 1');

            return $this->check(
                'base_de_datos',
                self::OK,
                'Conexión correcta.'
            );
        } catch (Throwable $e) {
            return $this->check(
                'base_de_datos',
                self::FAIL,
                'Sin conexión (' . get_class($e) . ').'
            );
        }
    }

    protected function checkQueueConfig(): array
    {
        $retryAfter = (int) config(
            'queue.connections.database.retry_after'
        );

        $timeout = ProcessTelegramUpdate::TIMEOUT;

        if ($retryAfter > $timeout) {
            return $this->check(
                'configuracion_de_cola',
                self::OK,
                "retry_after {$retryAfter} s mayor que "
                    . "el timeout del job ({$timeout} s)."
            );
        }

        return $this->check(
            'configuracion_de_cola',
            self::FAIL,
            "retry_after {$retryAfter} s no supera el "
                . "timeout del job ({$timeout} s): un job largo "
                . 'podría entregarse a dos workers. '
                . 'Revisa DB_QUEUE_RETRY_AFTER en el .env.'
        );
    }

    protected function checkWorkerHeartbeat(): array
    {
        $max = (int) config(
            'assistant.health.worker_heartbeat_max_age_minutes'
        );

        $last = Cache::get(WorkerHeartbeat::CACHE_KEY);

        if ($last === null) {
            return $this->check(
                'latido_del_worker',
                self::WARN,
                'Aún no hay latido registrado '
                    . '(normal justo después de desplegar).'
            );
        }

        $age = $this->minutesSince($last);

        if ($age > $max) {
            return $this->check(
                'latido_del_worker',
                self::FAIL,
                'Último latido hace ' . round($age)
                    . " min (límite {$max} min)."
            );
        }

        return $this->check(
            'latido_del_worker',
            self::OK,
            'Último latido hace ' . round($age) . ' min.'
        );
    }

    protected function checkQueueBacklog(): array
    {
        $max = (int) config(
            'assistant.health.backlog_max_age_minutes'
        );

        $threshold = now()->subMinutes($max)->getTimestamp();

        $oldest = DB::table('jobs')
            ->where('queue', 'telegram')
            ->whereNull('reserved_at')
            ->where('available_at', '<=', $threshold)
            ->min('available_at');

        if ($oldest === null) {
            return $this->check(
                'cola_telegram',
                self::OK,
                'Sin jobs atrasados.'
            );
        }

        $count = DB::table('jobs')
            ->where('queue', 'telegram')
            ->whereNull('reserved_at')
            ->where('available_at', '<=', $threshold)
            ->count();

        $age = round(
            (now()->getTimestamp() - (int) $oldest) / 60
        );

        return $this->check(
            'cola_telegram',
            self::FAIL,
            "{$count} job(s) sin atender; el más antiguo "
                . "espera {$age} min. ¿Worker detenido?"
        );
    }

    protected function checkListenerHeartbeat(): array
    {
        if (config('services.telegram.mode') !== 'polling') {
            return $this->check(
                'latido_del_listener',
                self::OK,
                'No aplica (modo webhook).'
            );
        }

        $max = (int) config(
            'assistant.health.listener_heartbeat_max_age_minutes'
        );

        $last = Cache::get(self::LISTENER_HEARTBEAT_KEY);

        if ($last === null) {
            return $this->check(
                'latido_del_listener',
                self::FAIL,
                'Sin latido registrado. ¿Listener detenido?'
            );
        }

        $age = $this->minutesSince($last);

        if ($age > $max) {
            return $this->check(
                'latido_del_listener',
                self::FAIL,
                'Último latido hace ' . round($age)
                    . " min (límite {$max} min)."
            );
        }

        return $this->check(
            'latido_del_listener',
            self::OK,
            'Último latido hace ' . round($age) . ' min.'
        );
    }

    protected function checkStaleUpdates(): array
    {
        $max = (int) config(
            'assistant.health.backlog_max_age_minutes'
        );

        $stale = TelegramUpdate::query()
            ->whereIn('status', [
                TelegramUpdate::STATUS_PENDING,
                TelegramUpdate::STATUS_PROCESSING,
            ])
            ->where('created_at', '<=', now()->subMinutes($max))
            ->count();

        if ($stale > 0) {
            return $this->check(
                'mensajes_sin_procesar',
                self::FAIL,
                "{$stale} mensaje(s) llevan más de {$max} min "
                    . 'sin procesarse.'
            );
        }

        $failed = TelegramUpdate::query()
            ->where('status', TelegramUpdate::STATUS_FAILED)
            ->where('created_at', '>=', now()->subDay())
            ->count();

        if ($failed > 0) {
            return $this->check(
                'mensajes_sin_procesar',
                self::WARN,
                "{$failed} mensaje(s) fallaron en las últimas 24 h."
            );
        }

        return $this->check(
            'mensajes_sin_procesar',
            self::OK,
            'Sin mensajes atrasados ni fallidos.'
        );
    }

    protected function checkFailedJobs(): array
    {
        $threshold = max(1, (int) config(
            'assistant.health.failed_jobs_warn_threshold'
        ));

        $count = DB::table('failed_jobs')->count();

        if ($count >= $threshold) {
            return $this->check(
                'jobs_fallidos',
                self::WARN,
                "{$count} job(s) en failed_jobs."
            );
        }

        return $this->check(
            'jobs_fallidos',
            self::OK,
            'Sin jobs fallidos.'
        );
    }

    /**
     * Comprobación opcional contra la API de Telegram.
     */
    protected function checkTelegram(): array
    {
        try {
            $info = app(TelegramService::class)
                ->getWebhookInfo()['result'] ?? [];
        } catch (Throwable $e) {
            return $this->check(
                'telegram',
                self::FAIL,
                'No fue posible consultar Telegram ('
                    . get_class($e) . ').'
            );
        }

        $mode = config('services.telegram.mode');
        $hasWebhook = !empty($info['url']);

        if ($mode === 'polling' && $hasWebhook) {
            return $this->check(
                'telegram',
                self::FAIL,
                'Modo polling, pero Telegram tiene un webhook '
                    . 'activo: el listener no recibirá mensajes.'
            );
        }

        if ($mode === 'webhook' && !$hasWebhook) {
            return $this->check(
                'telegram',
                self::FAIL,
                'Modo webhook, pero Telegram no tiene webhook '
                    . 'registrado.'
            );
        }

        if (!empty($info['last_error_message'])) {
            return $this->check(
                'telegram',
                self::WARN,
                'Telegram reporta un error de entrega del webhook.'
            );
        }

        return $this->check(
            'telegram',
            self::OK,
            "Modo {$mode} coherente con Telegram."
        );
    }
}
