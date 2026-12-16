<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class WaitForDatabase extends Command
{
    protected $signature = 'assistant:wait-for-db
        {--timeout=120 : Segundos máximos de espera}
        {--interval=2 : Segundos entre intentos}
        {--connection= : Conexión a comprobar (por defecto la principal)}';

    protected $description =
        'Esperar a que la base de datos acepte consultas';

    public function handle(): int
    {
        $timeout = max(1, (int) $this->option('timeout'));
        $interval = max(1, (int) $this->option('interval'));
        $connection = $this->option('connection') ?: null;

        $deadline = time() + $timeout;
        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                DB::connection($connection)
                    ->select('select 1');

                $this->info(
                    "Base de datos disponible (intento {$attempt})."
                );

                return self::SUCCESS;
            } catch (Throwable $e) {
                // Descartar la conexión fallida para que el
                // siguiente intento abra una nueva.
                DB::purge($connection);

                // No imprimimos el mensaje de la excepción
                // para no exponer datos de conexión.
                if ($attempt === 1 || $attempt % 5 === 0) {
                    $this->warn(
                        'Base de datos no disponible '
                            . "(intento {$attempt}, "
                            . get_class($e) . ').'
                    );
                }
            }

            $remaining = $deadline - time();

            if ($remaining <= 0) {
                $this->error(
                    'La base de datos no estuvo disponible '
                        . "tras {$timeout} s."
                );

                return self::FAILURE;
            }

            sleep(min($interval, $remaining));
        }
    }
}
