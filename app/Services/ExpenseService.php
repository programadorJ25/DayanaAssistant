<?php

namespace App\Services;

use App\Exceptions\AiBudgetExceededException;
use App\Exceptions\DriveApiException;
use App\Exceptions\ExtractionFailedException;
use App\Exceptions\GoogleNotConnectedException;
use App\Models\DriveFile;
use App\Models\Expense;
use App\Models\ExpensePreference;
use App\Models\Project;
use App\Models\User;
use App\Support\DriveDestination;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Módulo de gastos (etapa 3B).
 *
 * Flujo de un comprobante:
 *   recibido -> (guardado en Drive) pendiente de procesamiento
 *            -> (lectura con IA) pendiente de confirmación
 *            -> (usuario confirma) gasto confirmado, pendiente de comprobar
 *            -> (usuario lo marca) comprobado
 *
 * La evidencia se conserva SIEMPRE: si falla Drive, OpenAI o el presupuesto,
 * el gasto queda en un estado reintentable y nada se pierde.
 * Laravel decide estados y permisos; la IA solo propone datos.
 */
class ExpenseService
{
    public const PENDING_STATES = [
        Expense::RECEIPT_RECEIVED,
        Expense::PENDING_PROCESSING,
        Expense::PENDING_CONFIRMATION,
    ];

    protected const MIME_EXT = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/heic' => 'heic',
        'image/heif' => 'heic',
        'application/pdf' => 'pdf',
    ];

    protected const FIELD_ALIASES = [
        'total' => 'total', 'importe' => 'total', 'monto' => 'total',
        'subtotal' => 'subtotal',
        'impuesto' => 'tax', 'iva' => 'tax',
        'moneda' => 'currency',
        'fecha' => 'date',
        'hora' => 'time',
        'comercio' => 'merchant', 'establecimiento' => 'merchant', 'tienda' => 'merchant',
        'concepto' => 'concept',
        'categoria' => 'category', 'categoría' => 'category',
        'folio' => 'folio',
        'pago' => 'payment', 'metodo' => 'payment', 'método' => 'payment',
        'tarjeta' => 'last4',
        'reembolso' => 'reimbursable', 'reembolsable' => 'reimbursable',
        'viaje' => 'trip',
        'area' => 'area', 'área' => 'area',
        'proyecto' => 'project',
    ];

    /** Cómo se pagó (lo que el usuario puede indicar; la IA solo sugiere "tarjeta"). */
    public const PAYMENT_LABELS = [
        'efectivo' => 'efectivo',
        'tarjeta_empresa' => 'tarjeta empresarial',
        'tarjeta_personal' => 'tarjeta personal',
        'tarjeta' => 'tarjeta (empresarial o personal: por definir)',
        'transferencia' => 'transferencia',
        'otro' => 'otro',
    ];

    protected const PAYMENT_ALIASES = [
        'efectivo' => 'efectivo',
        'empresa' => 'tarjeta_empresa', 'empresarial' => 'tarjeta_empresa',
        'tarjeta_empresa' => 'tarjeta_empresa',
        'personal' => 'tarjeta_personal', 'tarjeta_personal' => 'tarjeta_personal',
        'transferencia' => 'transferencia',
        'otro' => 'otro',
    ];

    public function __construct(
        protected DriveStorageService $storage,
        protected ReceiptExtractionService $extractor,
        protected TaskService $tasks,
        protected TelegramService $telegram
    ) {}

    // ------------------------------------------------------------
    // Preferencias: área y viaje activos
    // ------------------------------------------------------------

    public function preference(User $user): ExpensePreference
    {
        return ExpensePreference::firstOrCreate(['user_id' => $user->id]);
    }

    public function workspaceSlug(User $user): string
    {
        $slug = $this->preference($user)->workspace_slug
            ?: (string) config('assistant.expenses.default_workspace', 'personal');

        $ws = $user->workspaces()->where('slug', $slug)->where('is_active', true)->first()
            ?? $user->workspaces()->where('is_active', true)->orderBy('workspaces.id')->first();

        if (!$ws) {
            throw new InvalidArgumentException('No tienes ninguna área activa.');
        }

        return $ws->slug;
    }

    public function setWorkspace(User $user, string $slug): string
    {
        $slug = trim($slug);

        if ($slug === '') {
            $current = $this->tasks->getWorkspace($user, $this->workspaceSlug($user));

            return "🏷 Área de gastos: {$current->name} ({$current->slug}).\n\n"
                . 'Cámbiala con /gastoarea jh, termsa o personal.';
        }

        $ws = $this->tasks->getWorkspace($user, $slug);
        $this->preference($user)->update(['workspace_slug' => $ws->slug]);

        return "🏷 Los próximos gastos se guardarán en {$ws->name}.";
    }

    public function setTrip(User $user, string $name): string
    {
        $name = trim($name);

        if ($name === '') {
            $trip = $this->preference($user)->trip_name;

            return $trip
                ? "✈️ Viaje activo: {$trip}.\n\nQuítalo con /viaje ninguno."
                : "✈️ No hay viaje activo.\n\nActívalo con /viaje Nombre del viaje.";
        }

        if (in_array(mb_strtolower($name), ['ninguno', 'ninguna', 'no', 'fin', 'terminar'], true)) {
            $this->preference($user)->update(['trip_name' => null]);

            return '✈️ Viaje terminado. Los gastos nuevos irán a «'
                . config('assistant.expenses.no_trip_folder', 'Sin viaje') . '».';
        }

        $clean = $this->cleanName($name, 100);

        if ($clean === null) {
            throw new InvalidArgumentException('Nombre de viaje no válido.');
        }

        $this->preference($user)->update(['trip_name' => $clean]);

        return "✈️ Viaje activo: {$clean}.\n\nLos gastos nuevos se asociarán a este viaje.";
    }

    // ------------------------------------------------------------
    // Recepción de comprobantes (foto o documento)
    // ------------------------------------------------------------

    /**
     * @return array{text:string, expense:?Expense, buttons:?array}
     */
    public function receiveFile(User $user, array $message, int $updateId): array
    {
        if (!config('assistant.expenses.enabled', true)) {
            return $this->reply('Los gastos están desactivados.');
        }

        $file = $this->fileFromMessage($message);

        if ($file === null) {
            return $this->reply(
                "📎 Solo puedo recibir comprobantes como foto o como archivo "
                . "JPG, PNG, WEBP, HEIC o PDF."
            );
        }

        $maxMb = (int) config('assistant.drive.max_mb', 20);

        if ($file['size'] !== null && $file['size'] > $maxMb * 1024 * 1024) {
            return $this->reply("📎 El archivo supera el límite de {$maxMb} MB.");
        }

        // Reproceso del mismo update (reintento del job): continuar, no duplicar.
        $existing = Expense::where('user_id', $user->id)
            ->where('source_update_id', $updateId)
            ->first();

        if (!$existing) {
            $byFile = Expense::where('user_id', $user->id)
                ->where('telegram_file_unique_id', $file['unique'])
                ->first();

            if ($byFile && $byFile->status !== Expense::DISCARDED) {
                return $this->reply(
                    "ℹ️ Ya tenía este comprobante: gasto #{$byFile->id} — "
                    . $this->statusLabel($byFile) . ".\n\n"
                    . "Consúltalo con /gasto ver {$byFile->id}.",
                    $byFile,
                    $this->keyboard($byFile)
                );
            }

            if ($byFile) {
                // Descartado antes: se reabre con este nuevo envío.
                $byFile->update([
                    'source_update_id' => $updateId,
                    'status' => Expense::RECEIPT_RECEIVED,
                    'ocr_error' => null,
                ]);
                $existing = $byFile;
            }
        }

        if (!$existing) {
            $existing = $this->createReceiptRecord($user, $file, $updateId);
        }

        $caption = $this->extractor->cleanText($message['caption'] ?? null, 200);

        return $this->resume($existing, $caption);
    }

    /**
     * Continúa un gasto desde donde se quedó (descarga, Drive, lectura).
     *
     * @return array{text:string, expense:?Expense, buttons:?array}
     */
    public function resume(Expense $expense, ?string $caption = null): array
    {
        // Ya leído o resuelto (p. ej. el mismo update entregado dos veces):
        // no se vuelve a descargar ni a llamar a la IA.
        if (!in_array($expense->status, [Expense::RECEIPT_RECEIVED, Expense::PENDING_PROCESSING], true)) {
            return $this->reply($this->render($expense), $expense, $this->keyboard($expense));
        }

        $user = $expense->user;
        $contents = null;

        if (!$expense->drive_file_id) {
            try {
                $contents = $this->download($expense);
            } catch (Throwable $e) {
                $expense->update(['ocr_error' => 'download_failed']);
                Log::warning('Descarga de comprobante fallida', [
                    'expense_id' => $expense->id,
                    'error' => class_basename($e),
                ]);

                return $this->reply(
                    "⚠️ Recibí tu comprobante (gasto #{$expense->id}) pero no pude "
                    . "descargarlo de Telegram.\n\nReinténtalo con /gasto reintentar {$expense->id}.",
                    $expense
                );
            }

            $sha = hash('sha256', $contents);

            $twin = Expense::where('user_id', $user->id)
                ->where('receipt_sha256', $sha)
                ->where('id', '!=', $expense->id)
                ->where('status', '!=', Expense::DISCARDED)
                ->first();

            if ($twin) {
                // Mismos bytes = mismo comprobante enviado otra vez.
                $expense->delete();

                return $this->reply(
                    "ℹ️ Ese comprobante ya estaba registrado: gasto #{$twin->id} — "
                    . $this->statusLabel($twin) . '.',
                    $twin,
                    $this->keyboard($twin)
                );
            }

            $expense->update(['receipt_sha256' => $sha]);

            $stored = $this->storeEvidence($expense, $contents);

            if ($stored !== null) {
                return $stored;
            }

            $expense->refresh();
        }

        return $this->extractAndReply($expense, $contents, $caption);
    }

    /**
     * Guarda el comprobante en Drive. Devuelve una respuesta solo si hay
     * que detenerse (Drive sin conectar, archivo inválido…).
     */
    protected function storeEvidence(Expense $expense, string $contents): ?array
    {
        $user = $expense->user;
        $key = "expense-{$expense->id}";

        try {
            $record = $this->storage->store($user, [
                'contents' => $contents,
                'name' => $expense->receipt_name ?: 'comprobante',
                'destination' => $this->destination($expense),
                'idempotency_key' => $key,
            ]);
        } catch (GoogleNotConnectedException $e) {
            $expense->update(['ocr_error' => 'drive_not_connected']);

            return $this->reply(
                "⚠️ Recibí tu comprobante (gasto #{$expense->id}), pero Google Drive "
                . "no está conectado.\n\nUsa /drive conectar y luego "
                . "/gasto reintentar {$expense->id}.",
                $expense
            );
        } catch (DriveApiException|RuntimeException $e) {
            // El registro con el temporal ya existe: se reintentará solo.
            $record = $this->storage->recordFor($user, $key);

            if (!$record) {
                $expense->update(['ocr_error' => 'drive_failed']);

                return $this->reply(
                    "⚠️ Recibí tu comprobante (gasto #{$expense->id}) pero no pude "
                    . "guardarlo en Drive todavía.\n\nReinténtalo con /gasto reintentar {$expense->id}.",
                    $expense
                );
            }
        } catch (InvalidArgumentException $e) {
            $expense->update([
                'status' => Expense::DISCARDED,
                'ocr_error' => 'invalid_file',
            ]);

            return $this->reply('⚠️ ' . $e->getMessage(), $expense);
        }

        $expense->update([
            'drive_file_id' => $record->id,
            'status' => Expense::PENDING_PROCESSING,
            'ocr_error' => null,
        ]);

        return null;
    }

    /**
     * Lectura con IA y respuesta al usuario.
     */
    protected function extractAndReply(Expense $expense, ?string $contents, ?string $caption): array
    {
        if (!$expense->drive_file_id) {
            return $this->reply('⚠️ El comprobante aún no está guardado.', $expense);
        }

        if (!config('assistant.expenses.ocr_enabled', true) || !config('assistant.ai.enabled', true)) {
            $expense->update(['status' => Expense::PENDING_PROCESSING, 'ocr_error' => 'ocr_disabled']);

            return $this->reply(
                $this->evidenceSavedText($expense)
                . "\n\nLa lectura automática está desactivada. Captura los datos con "
                . "/corregir {$expense->id} total 350.50 comercio Nombre.",
                $expense
            );
        }

        $record = DriveFile::find($expense->drive_file_id);

        try {
            $contents ??= $this->storage->contents($expense->user, $record);

            $data = $this->extractor->extract(
                $contents,
                (string) ($expense->receipt_mime ?: $record->mime_type),
                $caption
            );
        } catch (AiBudgetExceededException $e) {
            return $this->extractionPending($expense, 'budget',
                'El presupuesto de IA se agotó por ahora.');
        } catch (ExtractionFailedException $e) {
            return $this->extractionPending($expense, $e->reason,
                'No pude leer el comprobante.');
        } catch (Throwable $e) {
            Log::warning('Lectura de comprobante fallida', [
                'expense_id' => $expense->id,
                'error' => class_basename($e),
            ]);

            return $this->extractionPending($expense, 'read_failed',
                'No pude obtener el comprobante para leerlo.');
        }

        $expense->increment('ocr_attempts');
        $this->applyExtraction($expense, $data);
        $expense->refresh();
        $this->syncDrive($expense);

        $head = "🧾 Leí tu comprobante.\n\n";

        return $this->reply(
            $head . $this->render($expense) . "\n\n¿Confirmas el gasto?",
            $expense,
            $this->keyboard($expense)
        );
    }

    protected function extractionPending(Expense $expense, string $reason, string $why): array
    {
        $expense->update([
            'status' => Expense::PENDING_PROCESSING,
            'ocr_error' => $reason,
        ]);

        return $this->reply(
            $this->evidenceSavedText($expense)
            . "\n\n{$why} Puedes reintentar con /gasto reintentar {$expense->id} "
            . "o capturar los datos con /corregir {$expense->id} total 350.50 "
            . 'comercio Nombre.',
            $expense
        );
    }

    protected function evidenceSavedText(Expense $expense): string
    {
        return "📥 Comprobante guardado (gasto #{$expense->id}) — "
            . $this->statusLabel($expense) . '.';
    }

    /**
     * Aplica el resultado normalizado sin pisar lo que el usuario ya corrigió.
     */
    protected function applyExtraction(Expense $expense, array $d): void
    {
        $tz = $this->tz($expense->user);
        $today = CarbonImmutable::now($tz)->toDateString();
        $defaultCurrency = (string) config('assistant.expenses.default_currency', 'MXN');

        $updates = [
            'extraction' => $d,
            'ocr_error' => null,
            'status' => Expense::PENDING_CONFIRMATION,
        ];

        foreach (['merchant', 'concept', 'category', 'folio'] as $f) {
            if ($expense->{$f} === null) {
                $updates[$f] = $d[$f];
            }
        }

        if ($expense->date_source !== 'user') {
            $updates['expense_date'] = $d['purchase_date'] ?? $today;
            $updates['date_source'] = $d['purchase_date'] ? 'receipt' : 'assumed';
            $updates['expense_time'] = $d['purchase_time'];
        }

        if ($expense->currency_source !== 'user') {
            $updates['currency'] = $d['currency'] ?? $defaultCurrency;
            $updates['currency_source'] = $d['currency'] ? 'receipt' : 'assumed';
        }

        if ($expense->total_amount === null) {
            $updates['total_amount'] = $d['total'];
            $updates['subtotal_amount'] = $d['subtotal'];
            $updates['tax_amount'] = $d['tax'];
        }

        if ($expense->payment_method === null) {
            $updates['payment_method'] = $d['payment_method'];
            $updates['payment_last4'] = $d['card_last4'];
        }

        $expense->update($updates);
    }

    // ------------------------------------------------------------
    // Gasto manual (sin comprobante)
    // ------------------------------------------------------------

    /**
     * /gasto 350 gasolina [MXN] [viaje:"Mérida"] [fecha:2026-03-14] [area:jh]
     *
     * El usuario dicta los datos: el gasto queda confirmado y pendiente de
     * comprobar (puede descartarlo o corregirlo después).
     */
    public function createManual(User $user, string $arguments, int $updateId): array
    {
        $opts = [];

        $rest = preg_replace_callback(
            '/\b(viaje|fecha|area|área):("[^"]+"|\S+)/iu',
            function ($m) use (&$opts) {
                $opts[mb_strtolower($m[1])] = trim($m[2], '"');

                return '';
            },
            $arguments
        ) ?? $arguments;

        $tokens = preg_split('/\s+/', trim($rest), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $amount = isset($tokens[0]) ? $this->extractor->amount($tokens[0]) : null;

        if ($amount === null) {
            return $this->reply($this->manualUsage());
        }

        array_shift($tokens);

        $currency = null;

        if (isset($tokens[0])
            && in_array(strtoupper($tokens[0]), config('assistant.expenses.currencies', []), true)) {
            $currency = strtoupper(array_shift($tokens));
        }

        $concept = $this->extractor->cleanText(implode(' ', $tokens), 255);

        if ($concept === null) {
            return $this->reply($this->manualUsage());
        }

        $existing = Expense::where('user_id', $user->id)
            ->where('source_update_id', $updateId)->first();

        if ($existing) {
            return $this->reply($this->render($existing), $existing, $this->keyboard($existing));
        }

        $tz = $this->tz($user);
        $date = isset($opts['fecha'])
            ? ($this->parseDate($opts['fecha']) ?? throw new InvalidArgumentException('Fecha no válida. Usa AAAA-MM-DD.'))
            : CarbonImmutable::now($tz)->toDateString();

        $area = $opts['area'] ?? $opts['área'] ?? null;
        $workspace = $this->tasks->getWorkspace($user, $area ?: $this->workspaceSlug($user));

        $trip = isset($opts['viaje'])
            ? $this->cleanName($opts['viaje'], 100)
            : $this->preference($user)->trip_name;

        try {
            $expense = Expense::create([
                'user_id' => $user->id,
                'workspace_id' => $workspace->id,
                'source' => Expense::SOURCE_MANUAL,
                'status' => Expense::CONFIRMED,
                'proof_status' => Expense::PROOF_PENDING,
                'concept' => $concept,
                'trip_name' => $trip,
                'expense_date' => $date,
                'date_source' => isset($opts['fecha']) ? 'user' : 'assumed',
                'total_amount' => $amount,
                'currency' => $currency ?? config('assistant.expenses.default_currency', 'MXN'),
                'currency_source' => $currency ? 'user' : 'assumed',
                'source_update_id' => $updateId,
                'confirmed_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            $expense = Expense::where('user_id', $user->id)
                ->where('source_update_id', $updateId)->firstOrFail();
        }

        return $this->reply(
            "✅ Gasto manual registrado (sin comprobante).\n\n"
            . $this->render($expense->refresh())
            . "\n\nSi te equivocaste: /corregir {$expense->id} total 350 o /descartar {$expense->id}.",
            $expense,
            $this->keyboard($expense)
        );
    }

    protected function manualUsage(): string
    {
        return "💸 Registrar un gasto sin comprobante:\n\n"
            . "/gasto 350 gasolina\n"
            . "/gasto 25.50 USD taxi aeropuerto viaje:\"Houston\"\n"
            . "/gasto 1200 hotel fecha:2026-03-14 area:termsa\n\n"
            . "Para un comprobante, envía la foto o el PDF por este chat.";
    }

    // ------------------------------------------------------------
    // Confirmación, corrección, descarte, comprobación
    // ------------------------------------------------------------

    public function confirm(User $user, int $id): array
    {
        $e = $this->find($user, $id);

        if ($e->status === Expense::DISCARDED) {
            return $this->reply("El gasto #{$e->id} fue descartado.", $e);
        }

        if ($e->status === Expense::CONFIRMED) {
            return $this->reply(
                "ℹ️ El gasto #{$e->id} ya estaba confirmado.\n\n" . $this->render($e),
                $e,
                $this->keyboard($e)
            );
        }

        if ($e->total_amount === null) {
            return $this->reply(
                "⚠️ Falta el importe del gasto #{$e->id}. "
                . "Captúralo con /corregir {$e->id} total 350.50.",
                $e
            );
        }

        $tz = $this->tz($user);

        $e->update([
            'status' => Expense::CONFIRMED,
            'proof_status' => Expense::PROOF_PENDING,
            'confirmed_at' => now(),
            'expense_date' => $e->expense_date ?? CarbonImmutable::now($tz)->toDateString(),
            'date_source' => $e->expense_date ? $e->date_source : 'assumed',
            'currency' => $e->currency ?? config('assistant.expenses.default_currency', 'MXN'),
            'currency_source' => $e->currency ? $e->currency_source : 'assumed',
        ]);

        $e->refresh();
        $this->syncDrive($e);

        return $this->reply(
            "✅ Gasto confirmado.\n\n" . $this->render($e)
            . "\n\nCuando lo hayas comprobado ante administración: /comprobado {$e->id}.",
            $e,
            $this->keyboard($e)
        );
    }

    public function discard(User $user, int $id): array
    {
        $e = $this->find($user, $id);

        if ($e->status === Expense::DISCARDED) {
            return $this->reply("ℹ️ El gasto #{$e->id} ya estaba descartado.", $e);
        }

        $e->update(['status' => Expense::DISCARDED]);

        return $this->reply(
            "🗑 Gasto #{$e->id} descartado. "
            . ($e->drive_file_id ? 'El comprobante se conserva en Drive.' : ''),
            $e
        );
    }

    public function markVerified(User $user, int $id): array
    {
        $e = $this->find($user, $id);

        if ($e->status !== Expense::CONFIRMED) {
            return $this->reply(
                "⚠️ Primero confirma el gasto #{$e->id} con /confirmar {$e->id}.",
                $e
            );
        }

        if ($e->proof_status !== Expense::PROOF_VERIFIED) {
            $e->update(['proof_status' => Expense::PROOF_VERIFIED, 'verified_at' => now()]);
        }

        return $this->reply("☑️ Gasto #{$e->id} marcado como comprobado.", $e->refresh());
    }

    /**
     * /corregir 12 total 350.50 moneda USD comercio Pemex
     */
    public function correct(User $user, int $id, string $arguments): array
    {
        $e = $this->find($user, $id);

        if ($e->status === Expense::DISCARDED) {
            return $this->reply("El gasto #{$e->id} fue descartado.", $e);
        }

        $pairs = $this->parseCorrections($arguments);

        if ($pairs === []) {
            return $this->reply($this->correctUsage($e->id), $e);
        }

        $updates = [];
        $moveDrive = false;

        foreach ($pairs as [$field, $value]) {
            switch ($field) {
                case 'total':
                case 'subtotal':
                case 'tax':
                    $amount = $this->extractor->amount($value);

                    if ($amount === null) {
                        throw new InvalidArgumentException("Importe no válido: «{$value}».");
                    }

                    $updates[$field . '_amount'] = $amount;
                    break;

                case 'currency':
                    $c = strtoupper($value);

                    if (!in_array($c, config('assistant.expenses.currencies', []), true)) {
                        throw new InvalidArgumentException(
                            'Moneda no válida. Usa: ' . implode(', ', config('assistant.expenses.currencies', [])) . '.'
                        );
                    }

                    $updates['currency'] = $c;
                    $updates['currency_source'] = 'user';
                    break;

                case 'date':
                    $d = $this->parseDate($value);

                    if ($d === null) {
                        throw new InvalidArgumentException('Fecha no válida. Usa AAAA-MM-DD o DD/MM/AAAA.');
                    }

                    $updates['expense_date'] = $d;
                    $updates['date_source'] = 'user';
                    $moveDrive = true;
                    break;

                case 'time':
                    if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $value)) {
                        throw new InvalidArgumentException('Hora no válida. Usa HH:MM.');
                    }

                    $updates['expense_time'] = str_pad($value, 5, '0', STR_PAD_LEFT);
                    break;

                case 'merchant':
                    $updates['merchant'] = $this->extractor->cleanText($value, 160);
                    break;

                case 'concept':
                    $updates['concept'] = $this->extractor->cleanText($value, 255);
                    break;

                case 'folio':
                    $updates['folio'] = $this->extractor->cleanText($value, 80);
                    break;

                case 'category':
                    $c = mb_strtolower($value);

                    if (!in_array($c, config('assistant.expenses.categories', []), true)) {
                        throw new InvalidArgumentException(
                            'Categoría no válida. Usa: ' . implode(', ', config('assistant.expenses.categories', [])) . '.'
                        );
                    }

                    $updates['category'] = $c;
                    break;

                case 'payment':
                    $m = self::PAYMENT_ALIASES[mb_strtolower($value)] ?? null;

                    if ($m === null) {
                        throw new InvalidArgumentException(
                            'Forma de pago no válida. Usa: empresa (tarjeta empresarial), '
                            . 'personal (tarjeta personal), efectivo, transferencia u otro.'
                        );
                    }

                    $updates['payment_method'] = $m;
                    break;

                case 'reimbursable':
                    $v = mb_strtolower($value);

                    if (in_array($v, ['si', 'sí', 'yes', 'true', '1'], true)) {
                        $updates['reimbursable'] = true;
                    } elseif (in_array($v, ['no', 'false', '0'], true)) {
                        $updates['reimbursable'] = false;
                    } elseif (in_array($v, ['pendiente', 'ninguno', 'indefinido'], true)) {
                        $updates['reimbursable'] = null;
                    } else {
                        throw new InvalidArgumentException('Reembolso: indica si, no o pendiente.');
                    }
                    break;

                case 'last4':
                    // Solo los últimos 4 dígitos; nunca el número completo.
                    if (!preg_match('/^\d{4}$/', $value)) {
                        throw new InvalidArgumentException(
                            'Indica solo los últimos 4 dígitos de la tarjeta.'
                        );
                    }

                    $updates['payment_last4'] = $value;
                    break;

                case 'trip':
                    $none = in_array(mb_strtolower($value), ['ninguno', 'ninguna', 'no'], true);
                    $updates['trip_name'] = $none ? null : $this->cleanName($value, 100);
                    $moveDrive = true;
                    break;

                case 'area':
                    $ws = $this->tasks->getWorkspace($user, $value);
                    $updates['workspace_id'] = $ws->id;
                    $updates['project_id'] = null;
                    $moveDrive = true;
                    break;

                case 'project':
                    $updates['project_id'] = $this->resolveProject($e, $updates['workspace_id'] ?? null, $value)?->id;
                    break;
            }
        }

        // Si el usuario capturó el importe y faltaba la lectura, ya se puede confirmar.
        $newTotal = $updates['total_amount'] ?? $e->total_amount;

        if ($newTotal !== null
            && in_array($e->status, [Expense::RECEIPT_RECEIVED, Expense::PENDING_PROCESSING], true)
            && $e->drive_file_id) {
            $updates['status'] = Expense::PENDING_CONFIRMATION;
        }

        $e->update($updates);
        $e->refresh();

        if ($moveDrive) {
            $this->syncDrive($e);
        }

        return $this->reply(
            "✏️ Gasto #{$e->id} actualizado.\n\n" . $this->render($e)
            . ($e->status === Expense::PENDING_CONFIRMATION ? "\n\n¿Confirmas el gasto?" : ''),
            $e,
            $this->keyboard($e)
        );
    }

    /**
     * @return array<int,array{0:string,1:string}>
     */
    protected function parseCorrections(string $arguments): array
    {
        $tokens = preg_split('/\s+/', trim($arguments), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $pairs = [];
        $field = null;
        $buffer = [];

        $flush = function () use (&$pairs, &$field, &$buffer) {
            if ($field !== null) {
                $value = trim(implode(' ', $buffer));

                if ($value === '') {
                    throw new InvalidArgumentException("Falta el valor de «{$field}».");
                }

                $pairs[] = [$field, $value];
            }

            $buffer = [];
        };

        foreach ($tokens as $token) {
            $alias = self::FIELD_ALIASES[mb_strtolower($token)] ?? null;

            if ($alias !== null) {
                $flush();
                $field = $alias;

                continue;
            }

            if ($field === null) {
                throw new InvalidArgumentException(
                    "No reconozco «{$token}». Campos: total, subtotal, impuesto, moneda, "
                    . 'fecha, hora, comercio, concepto, categoria, folio, pago, tarjeta, '
                    . 'viaje, area, proyecto.'
                );
            }

            $buffer[] = $token;
        }

        $flush();

        return $pairs;
    }

    protected function correctUsage(int $id): string
    {
        return "✏️ Corregir el gasto #{$id}:\n\n"
            . "/corregir {$id} total 350.50\n"
            . "/corregir {$id} moneda USD fecha 2026-03-14\n"
            . "/corregir {$id} comercio Pemex concepto Gasolina categoria combustible\n"
            . "/corregir {$id} viaje Houston area termsa\n"
            . "/corregir {$id} pago empresa reembolso no\n\n"
            . 'Campos: total, subtotal, impuesto, moneda, fecha, hora, comercio, '
            . 'concepto, categoria, folio, pago (empresa, personal, efectivo, transferencia, otro), '
            . 'reembolso (si, no, pendiente), tarjeta (últimos 4), viaje, area, proyecto.';
    }

    // ------------------------------------------------------------
    // Reintentos y botones
    // ------------------------------------------------------------

    /**
     * Reintenta descarga, Drive y lectura de los gastos que se quedaron a medias.
     */
    public function retry(User $user, ?int $id = null): array
    {
        $query = Expense::where('user_id', $user->id)
            ->whereIn('status', [Expense::RECEIPT_RECEIVED, Expense::PENDING_PROCESSING]);

        if ($id !== null) {
            $query->where('id', $id);
        }

        $items = $query->orderBy('id')->limit(5)->get();

        if ($items->isEmpty()) {
            return $this->reply('No tengo comprobantes pendientes de procesar.');
        }

        $texts = [];

        foreach ($items as $expense) {
            $texts[] = $this->resume($expense)['text'];
        }

        return $this->reply(implode("\n\n———\n\n", $texts), $items->count() === 1 ? $items->first() : null);
    }

    /**
     * Botones en línea: exp:c:ID (confirmar), exp:d:ID (descartar),
     * exp:v:ID (comprobado), exp:e:ID (cómo corregir).
     *
     * @return array{text:string, expense:?Expense, buttons:?array, remove_keyboard:bool}
     */
    public function handleCallback(User $user, string $data): array
    {
        if (!preg_match('/^exp:([cdve]):(\d{1,18})$/', $data, $m)) {
            return $this->reply('Acción no válida.') + ['remove_keyboard' => false];
        }

        $id = (int) $m[2];

        $result = match ($m[1]) {
            'c' => $this->confirm($user, $id),
            'd' => $this->discard($user, $id),
            'v' => $this->markVerified($user, $id),
            'e' => $this->reply($this->correctUsage($id)),
        };

        $result['remove_keyboard'] = $m[1] !== 'e';

        return $result;
    }

    // ------------------------------------------------------------
    // Consultas
    // ------------------------------------------------------------

    public function show(User $user, int $id): array
    {
        $e = $this->find($user, $id);

        return $this->reply($this->render($e), $e, $this->keyboard($e));
    }

    /**
     * /gastos [hoy|ayer|semana|mes|AAAA-MM|AAAA-MM-DD|A..B|viaje X|pendientes|porcomprobar]
     */
    public function listExpenses(User $user, string $arguments): string
    {
        $arg = trim($arguments);
        $lower = mb_strtolower($arg);
        $tz = $this->tz($user);
        $now = CarbonImmutable::now($tz);

        $query = Expense::where('user_id', $user->id);
        $title = '';

        if ($lower === 'pendientes') {
            $query->whereIn('status', self::PENDING_STATES);
            $title = 'POR CONFIRMAR O PROCESAR';
        } elseif (in_array($lower, ['porcomprobar', 'por comprobar', 'sincomprobar'], true)) {
            $query->where('status', Expense::CONFIRMED)
                ->where('proof_status', Expense::PROOF_PENDING);
            $title = 'PENDIENTES DE COMPROBAR';
        } elseif ($lower === 'reembolso' || $lower === 'reembolsos') {
            $query->where('status', Expense::CONFIRMED)->where('reimbursable', true);
            $title = 'POR REEMBOLSAR';
        } elseif (str_starts_with($lower, 'viaje')) {
            $trip = trim(mb_substr($arg, 5));

            if ($trip === '') {
                throw new InvalidArgumentException('Indica el viaje: /gastos viaje Houston');
            }

            $query->where('status', Expense::CONFIRMED)
                ->whereRaw('LOWER(trip_name) = ?', [mb_strtolower($trip)]);
            $title = "VIAJE {$trip}";
        } else {
            [$from, $to, $label] = $this->period($lower, $now);
            $query->where('status', Expense::CONFIRMED)
                ->whereDate('expense_date', '>=', $from)
                ->whereDate('expense_date', '<=', $to);
            $title = $label;
        }

        $rows = $query->orderByDesc('expense_date')->orderByDesc('id')->limit(500)->get();

        if ($rows->isEmpty()) {
            return "💸 GASTOS — {$title}\n\nSin gastos.";
        }

        $lines = [];

        foreach ($rows->take(30) as $e) {
            $lines[] = $this->line($e);
        }

        $text = "💸 GASTOS — {$title}\n\n" . implode("\n", $lines);

        if ($rows->count() > 30) {
            $text .= "\n… y " . ($rows->count() - 30) . ' más.';
        }

        $totals = [];
        $assumed = [];

        foreach ($rows as $e) {
            if ($e->total_amount === null) {
                continue;
            }

            $cur = $e->currency ?: '—';
            $totals[$cur] = ($totals[$cur] ?? 0) + $this->extractor->cents((string) $e->total_amount);

            if ($e->currency_source === 'assumed') {
                $assumed[$cur] = ($assumed[$cur] ?? 0) + 1;
            }
        }

        if ($totals) {
            $text .= "\n\nTotal:";

            foreach ($totals as $cur => $cents) {
                $text .= "\n• " . $this->money($this->fromCents($cents)) . " {$cur}"
                    . (isset($assumed[$cur]) ? " (incluye {$assumed[$cur]} con moneda supuesta*)" : '');
            }

            $text .= "\n(Las monedas no se mezclan.)";

            if ($assumed) {
                $text .= "\n* Moneda supuesta: no aparece en el comprobante ni la confirmaste. "
                    . 'Corrígela con /corregir N moneda MXN.';
            }
        }

        return $text;
    }

    /**
     * @return array{0:string,1:string,2:string}
     */
    protected function period(string $arg, CarbonImmutable $now): array
    {
        if ($arg === '' || $arg === 'hoy') {
            $d = $now->toDateString();

            return [$d, $d, 'HOY ' . $d];
        }

        if ($arg === 'ayer') {
            $d = $now->subDay()->toDateString();

            return [$d, $d, 'AYER ' . $d];
        }

        if ($arg === 'semana') {
            return [$now->startOfWeek()->toDateString(), $now->toDateString(), 'ESTA SEMANA'];
        }

        if ($arg === 'mes') {
            return [$now->startOfMonth()->toDateString(), $now->endOfMonth()->toDateString(),
                'MES ' . $now->format('Y-m')];
        }

        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $arg, $m)) {
            $start = CarbonImmutable::create((int) $m[1], (int) $m[2], 1);

            return [$start->toDateString(), $start->endOfMonth()->toDateString(), "MES {$arg}"];
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:\.\.(\d{4}-\d{2}-\d{2}))?$/', $arg, $m)) {
            $from = $this->parseDate($m[1]);
            $to = $this->parseDate($m[2] ?? $m[1]);

            if ($from && $to && $from <= $to) {
                return [$from, $to, $from === $to ? $from : "{$from} a {$to}"];
            }
        }

        throw new InvalidArgumentException(
            "Periodo no válido. Usa: hoy, ayer, semana, mes, AAAA-MM, AAAA-MM-DD, "
            . "AAAA-MM-DD..AAAA-MM-DD, viaje Nombre, pendientes o porcomprobar."
        );
    }

    protected function line(Expense $e): string
    {
        $icon = match (true) {
            $e->status === Expense::CONFIRMED && $e->proof_status === Expense::PROOF_VERIFIED => '☑️',
            $e->status === Expense::CONFIRMED => '✅',
            default => '⏳',
        };

        $amount = $e->total_amount !== null
            ? $this->money((string) $e->total_amount) . ' ' . ($e->currency ?? '')
                . ($e->currency_source === 'assumed' ? '*' : '')
            : 'importe sin capturar';

        $what = $e->merchant ?: ($e->concept ?: 'sin descripción');

        $ticket = $e->source === Expense::SOURCE_MANUAL || !$e->drive_file_id ? ' · sin ticket' : ' · 📎';
        $refund = $e->reimbursable === true ? ' · reembolso' : '';

        return trim("{$icon} #{$e->id} · " . ($e->expense_date?->toDateString() ?? 'sin fecha')
            . " · {$what} · {$amount}{$ticket}{$refund}");
    }

    // ------------------------------------------------------------
    // Presentación
    // ------------------------------------------------------------

    public function statusLabel(Expense $e): string
    {
        return match ($e->status) {
            Expense::RECEIPT_RECEIVED => 'Comprobante recibido',
            Expense::PENDING_PROCESSING => 'Pendiente de procesamiento',
            Expense::PENDING_CONFIRMATION => 'Pendiente de confirmación',
            Expense::DISCARDED => 'Descartado',
            // Datos confirmados; el comprobante y la comprobación
            // administrativa son estados aparte (ver render()).
            Expense::CONFIRMED => $e->proof_status === Expense::PROOF_VERIFIED
                ? 'Gasto confirmado · Comprobado'
                : 'Gasto confirmado',
            default => $e->status,
        };
    }

    public function render(Expense $e): string
    {
        $e->loadMissing(['workspace', 'driveFile', 'project']);

        $unknown = 'no identificado';

        $lines = ["🧾 GASTO #{$e->id} — " . $this->statusLabel($e), ''];

        $lines[] = 'Comercio: ' . ($e->merchant ?: $unknown);

        $date = $e->expense_date?->toDateString();

        if ($date) {
            $when = $date . ($e->expense_time ? " {$e->expense_time}" : '');
            $note = match ($e->date_source) {
                'assumed' => ' (supuesta: no aparece en el comprobante)',
                'user' => ' (corregida)',
                default => '',
            };
            $lines[] = "Fecha: {$when}{$note}";
        } else {
            $lines[] = 'Fecha: ' . $unknown;
        }

        if ($e->total_amount !== null) {
            $cur = $e->currency ?? '';
            $note = $e->currency_source === 'assumed' ? ' (moneda supuesta)' : '';
            $line = 'Importe: ' . $this->money((string) $e->total_amount) . " {$cur}{$note}";

            $extra = [];

            if ($e->subtotal_amount !== null) {
                $extra[] = 'subtotal ' . $this->money((string) $e->subtotal_amount);
            }

            if ($e->tax_amount !== null) {
                $extra[] = 'impuestos ' . $this->money((string) $e->tax_amount);
            }

            $lines[] = $line . ($extra ? ' (' . implode(' · ', $extra) . ')' : '');
        } else {
            $lines[] = 'Importe: ' . $unknown;
        }

        if ($e->folio) {
            $lines[] = "Folio: {$e->folio}";
        }

        $lines[] = 'Concepto: ' . ($e->concept ?: $unknown)
            . ($e->category ? " ({$e->category})" : '');

        if ($e->payment_method) {
            $lines[] = 'Pago: ' . (self::PAYMENT_LABELS[$e->payment_method] ?? $e->payment_method)
                . ($e->payment_last4 ? " ****{$e->payment_last4}" : '');
        }

        $lines[] = 'Reembolso: ' . match ($e->reimbursable) {
            true => 'sí, requiere reembolso',
            false => 'no',
            default => 'por definir',
        };

        $lines[] = 'Área: ' . ($e->workspace?->name ?? '—')
            . ' · Viaje: ' . ($e->trip_name ?: config('assistant.expenses.no_trip_folder', 'Sin viaje'))
            . ($e->project ? ' · Proyecto: ' . $e->project->name : '');

        // Tres estados independientes.
        $lines[] = 'Datos: ' . ($e->status === Expense::CONFIRMED ? 'confirmados' : 'por confirmar');
        $lines[] = 'Comprobante: ' . $this->evidenceLabel($e);

        if ($e->status === Expense::CONFIRMED) {
            $lines[] = 'Comprobación administrativa: '
                . ($e->proof_status === Expense::PROOF_VERIFIED ? 'comprobada' : 'pendiente de comprobar');
        }

        foreach ($this->warnings($e) as $w) {
            $lines[] = "⚠️ {$w}";
        }

        return implode("\n", $lines);
    }

    protected function evidenceLabel(Expense $e): string
    {
        if ($e->source === Expense::SOURCE_MANUAL) {
            return 'sin comprobante (gasto manual)';
        }

        $file = $e->driveFile;

        if (!$file) {
            // Nunca se presenta como guardado si el archivo no está a salvo.
            return 'NO guardado todavía' . match ($e->ocr_error) {
                'download_failed' => ' (falló la descarga desde Telegram)',
                'drive_not_connected' => ' (Google Drive no está conectado)',
                'drive_failed' => ' (falló Drive)',
                default => '',
            } . ". Reintenta con /gasto reintentar {$e->id}";
        }

        return $file->status === DriveFile::UPLOADED
            ? 'guardado en Drive'
            : 'guardado, pendiente de subir a Drive';
    }

    /**
     * @return string[]
     */
    protected function warnings(Expense $e): array
    {
        $out = $e->extraction['warnings'] ?? [];

        if ($e->status === Expense::DISCARDED) {
            return $out;
        }

        if ($e->total_amount === null && $e->status !== Expense::RECEIPT_RECEIVED) {
            $out[] = "Falta el importe: /corregir {$e->id} total 350.50";
        }

        if ($e->expense_date) {
            $today = CarbonImmutable::now($this->tz($e->user))->startOfDay();
            $date = CarbonImmutable::parse($e->expense_date->toDateString());

            if ($date->gt($today->addDays((int) config('assistant.expenses.future_days_warn', 1)))) {
                $out[] = 'La fecha es futura; verifícala.';
            }

            if ($date->lt($today->subDays((int) config('assistant.expenses.past_days_warn', 400)))) {
                $out[] = 'La fecha es muy antigua; verifícala.';
            }
        }

        if ($e->payment_method === 'tarjeta') {
            $out[] = "Indica si fue tarjeta empresarial o personal: /corregir {$e->id} pago empresa";
        }

        // Parecido (no bloquea: pueden existir gastos legítimos iguales).
        if ($e->total_amount !== null && $e->expense_date) {
            $similar = Expense::where('user_id', $e->user_id)
                ->where('id', '!=', $e->id)
                ->where('status', '!=', Expense::DISCARDED)
                ->where('total_amount', $e->total_amount)
                ->whereDate('expense_date', $e->expense_date->toDateString())
                ->when($e->merchant, fn($q) => $q->where('merchant', $e->merchant))
                ->when($e->folio, fn($q) => $q->where('folio', $e->folio))
                ->first();

            if ($similar && ($e->merchant || $e->folio)) {
                $out[] = "Se parece al gasto #{$similar->id} (mismo importe, fecha"
                    . ($e->merchant ? ' y comercio' : '') . ($e->folio ? ' y folio' : '')
                    . '). Si es otro gasto, ignóralo.';
            }
        }

        return array_values(array_unique($out));
    }

    public function keyboard(Expense $e): ?array
    {
        $row = match (true) {
            $e->status === Expense::PENDING_CONFIRMATION => [
                [['text' => '✅ Confirmar', 'callback_data' => "exp:c:{$e->id}"],
                    ['text' => '✏️ Corregir', 'callback_data' => "exp:e:{$e->id}"],
                    ['text' => '🗑 Descartar', 'callback_data' => "exp:d:{$e->id}"]],
            ],
            $e->status === Expense::CONFIRMED && $e->proof_status === Expense::PROOF_PENDING => [
                [['text' => '☑️ Comprobado', 'callback_data' => "exp:v:{$e->id}"],
                    ['text' => '🗑 Descartar', 'callback_data' => "exp:d:{$e->id}"]],
            ],
            default => null,
        };

        return $row ? ['inline_keyboard' => $row] : null;
    }

    // ------------------------------------------------------------
    // Utilidades
    // ------------------------------------------------------------

    /** @return array{text:string, expense:?Expense, buttons:?array} */
    protected function reply(string $text, ?Expense $expense = null, ?array $buttons = null): array
    {
        return ['text' => $text, 'expense' => $expense, 'buttons' => $buttons];
    }

    public function find(User $user, int $id): Expense
    {
        $e = Expense::where('user_id', $user->id)->where('id', $id)->first();

        if (!$e) {
            throw new InvalidArgumentException("No encontré el gasto #{$id}.");
        }

        return $e;
    }

    protected function tz(User $user): string
    {
        return $user->timezone ?: (string) config('app.timezone');
    }

    protected function createReceiptRecord(User $user, array $file, int $updateId): Expense
    {
        $pref = $this->preference($user);
        $workspace = $this->tasks->getWorkspace($user, $this->workspaceSlug($user));

        try {
            return Expense::create([
                'user_id' => $user->id,
                'workspace_id' => $workspace->id,
                'source' => Expense::SOURCE_RECEIPT,
                'status' => Expense::RECEIPT_RECEIVED,
                'proof_status' => Expense::PROOF_PENDING,
                'trip_name' => $pref->trip_name,
                'source_update_id' => $updateId,
                'telegram_file_unique_id' => $file['unique'],
                'telegram_file_id' => $file['file_id'],
                'receipt_name' => $file['name'],
                'receipt_mime' => $file['mime'],
            ]);
        } catch (UniqueConstraintViolationException $e) {
            return Expense::where('user_id', $user->id)
                ->where(fn($q) => $q->where('source_update_id', $updateId)
                    ->orWhere('telegram_file_unique_id', $file['unique']))
                ->firstOrFail();
        }
    }

    /**
     * @return array{file_id:string,unique:string,size:?int,name:string,mime:string}|null
     */
    protected function fileFromMessage(array $m): ?array
    {
        if (!empty($m['photo']) && is_array($m['photo'])) {
            $best = null;

            foreach ($m['photo'] as $p) {
                if (!is_array($p) || empty($p['file_id'])) {
                    continue;
                }

                $area = ((int) ($p['width'] ?? 0)) * ((int) ($p['height'] ?? 0));

                if ($best === null || $area >= $best['area']) {
                    $best = ['area' => $area, 'p' => $p];
                }
            }

            if ($best === null) {
                return null;
            }

            $p = $best['p'];

            return [
                'file_id' => (string) $p['file_id'],
                'unique' => (string) ($p['file_unique_id'] ?? $p['file_id']),
                'size' => isset($p['file_size']) ? (int) $p['file_size'] : null,
                'name' => 'foto.jpg',
                'mime' => 'image/jpeg',
            ];
        }

        $d = $m['document'] ?? null;

        if (is_array($d) && !empty($d['file_id'])) {
            $mime = mb_strtolower((string) ($d['mime_type'] ?? ''));

            if (!isset(self::MIME_EXT[$mime])) {
                return null;
            }

            $base = pathinfo((string) ($d['file_name'] ?? 'comprobante'), PATHINFO_FILENAME) ?: 'comprobante';

            return [
                'file_id' => (string) $d['file_id'],
                'unique' => (string) ($d['file_unique_id'] ?? $d['file_id']),
                'size' => isset($d['file_size']) ? (int) $d['file_size'] : null,
                'name' => mb_substr($base, 0, 100) . '.' . self::MIME_EXT[$mime],
                'mime' => $mime === 'image/heif' ? 'image/heic' : $mime,
            ];
        }

        return null;
    }

    protected function download(Expense $expense): string
    {
        if (!$expense->telegram_file_id) {
            throw new RuntimeException('Sin referencia de archivo.');
        }

        $info = $this->telegram->getFile($expense->telegram_file_id);

        return $this->telegram->downloadFile($info['file_path']);
    }

    protected function destination(Expense $expense): DriveDestination
    {
        $expense->loadMissing('workspace');

        $date = $expense->expense_date?->toDateString()
            ?? CarbonImmutable::now($this->tz($expense->user))->toDateString();

        return DriveDestination::expense(
            $expense->workspace?->slug ?? $this->workspaceSlug($expense->user),
            $date,
            $expense->trip_name ?: (string) config('assistant.expenses.no_trip_folder', 'Sin viaje'),
            'Comprobantes'
        );
    }

    /**
     * Acomoda el comprobante en la carpeta que corresponde a la fecha,
     * viaje y área actuales. Si falla, el gasto sigue y se registra el aviso.
     */
    protected function syncDrive(Expense $expense): void
    {
        if (!$expense->drive_file_id) {
            return;
        }

        $record = DriveFile::find($expense->drive_file_id);

        if (!$record) {
            return;
        }

        try {
            $this->storage->relocate($expense->user, $record, $this->destination($expense));
        } catch (Throwable $e) {
            Log::warning('No se pudo reubicar el comprobante', [
                'expense_id' => $expense->id,
                'error' => class_basename($e),
            ]);
        }
    }

    protected function resolveProject(Expense $e, ?int $workspaceId, string $name): ?Project
    {
        if (in_array(mb_strtolower($name), ['ninguno', 'ninguna', 'no'], true)) {
            return null;
        }

        $project = Project::where('workspace_id', $workspaceId ?? $e->workspace_id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->first();

        if (!$project) {
            throw new InvalidArgumentException("No encontré el proyecto «{$name}» en esa área.");
        }

        return $project;
    }

    protected function parseDate(string $value): ?string
    {
        $value = trim($value);

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{1,2})[/-](\d{1,2})[/-](\d{4})$#', $value, $m)) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }

        return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    protected function cleanName(string $value, int $max): ?string
    {
        $value = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', ' ', $value) ?? '';
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        if ($value === '' || $value === '.' || $value === '..') {
            return null;
        }

        return mb_substr($value, 0, $max);
    }

    /** "1234.50" -> "1,234.50" (sin pasar por float). */
    public function money(string $amount): string
    {
        [$int, $dec] = array_pad(explode('.', $amount, 2), 2, '00');

        return number_format((int) $int) . '.' . str_pad(substr($dec, 0, 2), 2, '0');
    }

    protected function fromCents(int $cents): string
    {
        $abs = abs($cents);

        return ($cents < 0 ? '-' : '') . intdiv($abs, 100) . '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }
}
