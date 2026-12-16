<?php

namespace App\Console\Commands;

use App\Models\AiUsageLog;
use Illuminate\Console\Command;

class ExpensesUsage extends Command
{
    protected $signature = 'expenses:usage {--last=20 : Cuántas lecturas mostrar}';

    protected $description = 'Consumo de IA por lectura de comprobante (operación receipt_ocr)';

    public function handle(): int
    {
        $limit = max(1, min(200, (int) $this->option('last')));

        $logs = AiUsageLog::where('operation', 'receipt_ocr')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        if ($logs->isEmpty()) {
            $this->info('Todavía no hay lecturas de comprobantes registradas.');

            return self::SUCCESS;
        }

        $this->table(
            ['id', 'fecha', 'estado', 'tokens entrada', 'tokens salida', 'costo USD'],
            $logs->map(fn($l) => [
                $l->id,
                $l->created_at?->format('Y-m-d H:i:s'),
                $l->status,
                $l->input_tokens,
                $l->output_tokens,
                number_format((float) $l->estimated_cost_usd, 6),
            ])->all()
        );

        $done = $logs->where('status', 'completed');

        if ($done->isNotEmpty()) {
            $this->line(sprintf(
                'Completadas: %d · costo promedio por comprobante: %s USD · total: %s USD',
                $done->count(),
                number_format((float) $done->avg('estimated_cost_usd'), 6),
                number_format((float) $done->sum('estimated_cost_usd'), 6)
            ));
        }

        return self::SUCCESS;
    }
}
