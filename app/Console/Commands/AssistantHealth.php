<?php

namespace App\Console\Commands;

use App\Services\HealthService;
use Illuminate\Console\Command;
use Throwable;

class AssistantHealth extends Command
{
    protected $signature = 'assistant:health
        {--telegram : Consultar también la API de Telegram}
        {--alert : Avisar por Telegram si hay fallas}
        {--ping : Hacer ping al monitor externo si no hay fallas}
        {--json : Mostrar el resultado en JSON}';

    protected $description =
        'Comprobar el estado de base de datos, cola, worker y listener';

    public function handle(HealthService $health): int
    {
        $result = $health->run((bool) $this->option('telegram'));
        $maintenance = $health->inMaintenance();

        if ($this->option('json')) {
            $this->line(json_encode(
                $result + ['maintenance' => $maintenance],
                JSON_UNESCAPED_UNICODE
                    | JSON_UNESCAPED_SLASHES
            ));
        } else {
            $this->table(
                ['Comprobación', 'Estado', 'Detalle'],
                array_map(fn($check) => [
                    $check['name'],
                    $check['status'],
                    $check['message'],
                ], $result['checks'])
            );

            $this->line('Resultado general: ' . $result['status']);

            if ($maintenance) {
                $this->warn(
                    'Mantenimiento activo: alertas pausadas.'
                );
            }
        }

        if ($this->option('alert') && !$maintenance) {
            try {
                $health->alert($result);
            } catch (Throwable $e) {
                $this->error(
                    'No se pudo procesar la alerta: '
                        . get_class($e)
                );
            }
        }

        if ($this->option('ping')) {
            $health->ping($result);
        }

        return $result['status'] === HealthService::FAIL
            ? self::FAILURE
            : self::SUCCESS;
    }
}
