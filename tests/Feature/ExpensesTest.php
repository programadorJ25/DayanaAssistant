<?php

namespace Tests\Feature;

use App\Models\AiUsageLog;
use App\Models\DriveFile;
use App\Models\Expense;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\DriveStorageService;
use App\Services\OpenAIService;
use App\Services\TelegramMessageHandler;
use App\Services\TelegramUpdateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesAssistantUser;
use Tests\Support\FakeDriveStorage;
use Tests\TestCase;

/**
 * Módulo de gastos con Telegram, Drive y OpenAI simulados.
 * No hay red ni credenciales reales.
 */
class ExpensesTest extends TestCase
{
    use CreatesAssistantUser;
    use RefreshDatabase;

    protected User $user;
    protected FakeDriveStorage $drive;

    /** Datos que "lee" la IA simulada. */
    protected array $ai = [];

    /** HTTP que devuelve OpenAI (200 = correcto). */
    protected int $aiStatus = 200;
    protected int $aiResponses = 0;

    /** Fallas de Telegram (solo getFile) y de conteo de tokens, configurables por prueba. */
    protected bool $getFileFails = false;
    protected bool $countFails = false;
    protected ?string $downloadBody = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureAssistant();

        $this->user = $this->createAssistantUser();
        $this->joinWorkspace($this->user, 'jh');
        $this->joinWorkspace($this->user, 'personal');

        $this->drive = new FakeDriveStorage();
        $this->app->instance(DriveStorageService::class, $this->drive);

        $this->ai = $this->aiData();

        Http::fake([
            'api.telegram.org/file/*' => fn(Request $r) => Http::response(
                $this->downloadBody ?? ('IMG:' . basename($r->url()) . str_repeat('x', 64)),
                200
            ),
            'api.telegram.org/*' => function (Request $r) {
                if (str_contains($r->url(), '/getFile')) {
                    if ($this->getFileFails) {
                        return Http::response(['ok' => false, 'description' => 'boom'], 500);
                    }

                    return Http::response([
                        'ok' => true,
                        'result' => [
                            'file_path' => 'photos/' . $r['file_id'] . '.jpg',
                            'file_size' => 5000,
                        ],
                    ], 200);
                }

                return Http::response($this->telegramOk(), 200);
            },
            'api.openai.com/v1/responses/input_tokens' => fn() => $this->countFails
                ? Http::response([], 500)
                : Http::response(['input_tokens' => 1500], 200),
            'api.openai.com/v1/responses' => fn() => $this->aiStatus === 200
                ? Http::response($this->openAiResponse($this->ai), 200)
                : Http::response(['error' => ['code' => 'boom']], $this->aiStatus),
        ]);
    }

    // ---------------- utilidades ----------------

    protected function aiData(array $override = []): array
    {
        return array_merge([
            'is_receipt' => true,
            'legibility' => 'good',
            'merchant' => 'Pemex Estación 123',
            'purchase_date' => '2026-03-14',
            'purchase_time' => '16:20',
            'total' => '1,234.50',
            'subtotal' => '1064.22',
            'tax' => '170.28',
            'currency' => 'MXN',
            'folio' => 'A-98765',
            'concept' => 'Gasolina Magna',
            'category' => 'combustible',
            'payment_method' => 'tarjeta',
            'card_last4' => '4321',
        ], $override);
    }

    protected function openAiResponse(array $args): array
    {
        return [
            // OpenAI entrega un id distinto por respuesta (la columna es única).
            'id' => 'resp_test_' . (++$this->aiResponses),
            'model' => 'gpt-5-mini',
            'usage' => ['input_tokens' => 1500, 'output_tokens' => 120, 'total_tokens' => 1620],
            'output' => [[
                'type' => 'function_call',
                'name' => 'record_receipt',
                'call_id' => 'call_1',
                'arguments' => json_encode($args),
            ]],
        ];
    }

    protected function photoUpdate(int $updateId, string $unique = 'AAA', ?string $caption = null, int $userId = 111): array
    {
        $message = [
            'message_id' => $updateId,
            'from' => ['id' => $userId],
            'chat' => ['id' => $userId, 'type' => 'private'],
            'photo' => [
                ['file_id' => "small-{$unique}", 'file_unique_id' => "{$unique}s", 'width' => 90, 'height' => 90, 'file_size' => 1000],
                ['file_id' => "big-{$unique}", 'file_unique_id' => $unique, 'width' => 1280, 'height' => 960, 'file_size' => 50000],
            ],
        ];

        if ($caption !== null) {
            $message['caption'] = $caption;
        }

        return ['update_id' => $updateId, 'message' => $message];
    }

    protected function callbackUpdate(int $updateId, string $data, int $messageId = 55): array
    {
        return [
            'update_id' => $updateId,
            'callback_query' => [
                'id' => "cb-{$updateId}",
                'from' => ['id' => 111],
                'data' => $data,
                'message' => [
                    'message_id' => $messageId,
                    'chat' => ['id' => 111, 'type' => 'private'],
                ],
            ],
        ];
    }

    protected function handle(array $update): void
    {
        app(TelegramMessageHandler::class)->handle($update);
    }

    protected function say(string $text, int $updateId): void
    {
        $this->handle($this->telegramUpdate($updateId, $text));
    }

    protected function sentTexts(): array
    {
        return Http::recorded()
            ->filter(fn($pair) => str_contains($pair[0]->url(), '/sendMessage'))
            ->map(fn($pair) => (string) $pair[0]['text'])
            ->values()
            ->all();
    }

    protected function lastText(): string
    {
        $all = $this->sentTexts();

        return (string) end($all);
    }

    protected function openAiCalls(): int
    {
        return Http::recorded()
            ->filter(fn($pair) => str_ends_with($pair[0]->url(), '/v1/responses'))
            ->count();
    }

    protected function receipt(int $updateId = 1001, string $unique = 'AAA'): Expense
    {
        $this->handle($this->photoUpdate($updateId, $unique));

        return Expense::where('user_id', $this->user->id)
            ->where('source_update_id', $updateId)->firstOrFail();
    }

    protected function manual(string $args, int $updateId): Expense
    {
        $this->say("/gasto {$args}", $updateId);

        return Expense::where('source_update_id', $updateId)->firstOrFail();
    }

    // ---------------- recepción y lectura ----------------

    public function test_photo_is_stored_read_and_waits_for_confirmation(): void
    {
        $e = $this->receipt();

        $this->assertSame(Expense::PENDING_CONFIRMATION, $e->status);
        $this->assertSame(Expense::PROOF_PENDING, $e->proof_status);
        $this->assertSame('Pemex Estación 123', $e->merchant);
        $this->assertSame('2026-03-14', $e->expense_date->toDateString());
        $this->assertSame('receipt', $e->date_source);
        $this->assertSame('16:20', $e->expense_time);
        $this->assertSame('1234.50', (string) $e->total_amount);
        $this->assertSame('1064.22', (string) $e->subtotal_amount);
        $this->assertSame('170.28', (string) $e->tax_amount);
        $this->assertSame('MXN', $e->currency);
        $this->assertSame('receipt', $e->currency_source);
        $this->assertSame('A-98765', $e->folio);
        $this->assertSame('combustible', $e->category);
        $this->assertSame('tarjeta', $e->payment_method);
        $this->assertSame('4321', $e->payment_last4);

        // Evidencia en Drive con la jerarquía de gastos.
        $file = DriveFile::findOrFail($e->drive_file_id);
        $this->assertSame(DriveFile::UPLOADED, $file->status);
        $this->assertSame('gastos', $file->category);
        $this->assertSame(
            ['Dayana Assistant', 'Gastos', '2026', '03 - Marzo', 'Sin viaje', 'Comprobantes'],
            $file->drive_path
        );

        // El área por defecto es "personal" (usuario pertenece a ella).
        $this->assertSame('personal', $e->workspace->slug);

        // La respuesta lleva botones de confirmar / corregir / descartar.
        $sent = Http::recorded()
            ->first(fn($pair) => str_contains($pair[0]->url(), '/sendMessage')
                && isset($pair[0]['reply_markup']));
        $this->assertNotNull($sent);
        $callbacks = collect($sent[0]['reply_markup']['inline_keyboard'][0])->pluck('callback_data')->all();
        $this->assertSame(["exp:c:{$e->id}", "exp:e:{$e->id}", "exp:d:{$e->id}"], $callbacks);
    }

    public function test_the_image_is_sent_to_the_model_with_a_forced_structured_tool(): void
    {
        $this->receipt();

        Http::assertSent(function (Request $r) {
            if (!str_ends_with($r->url(), '/v1/responses')) {
                return false;
            }

            $parts = $r['input'][0]['content'];

            return $parts[1]['type'] === 'input_image'
                && str_starts_with($parts[1]['image_url'], 'data:image/jpeg;base64,')
                && $r['tool_choice']['name'] === 'record_receipt'
                && $r['tools'][0]['strict'] === true
                && $r['store'] === false;
        });

        // Quedó registrado en el control de gasto de IA, con operación propia.
        $this->assertSame(1, AiUsageLog::where('status', 'completed')->count());
        $this->assertSame(1, AiUsageLog::where('operation', 'receipt_ocr')->count());
    }

    public function test_unreadable_data_is_not_invented(): void
    {
        $this->ai = $this->aiData([
            'merchant' => null, 'purchase_date' => null, 'purchase_time' => null,
            'total' => null, 'subtotal' => null, 'tax' => null, 'currency' => null,
            'folio' => null, 'concept' => null, 'category' => null,
            'payment_method' => null, 'card_last4' => null, 'legibility' => 'poor',
        ]);

        $e = $this->receipt();

        $this->assertSame(Expense::PENDING_CONFIRMATION, $e->status);
        $this->assertNull($e->merchant);
        $this->assertNull($e->total_amount);
        $this->assertNull($e->folio);
        $this->assertNull($e->payment_method);

        // Fecha y moneda "supuestas", marcadas como tales.
        $this->assertSame('assumed', $e->date_source);
        $this->assertSame('assumed', $e->currency_source);

        // Sin importe no se puede confirmar.
        $this->say("/confirmar {$e->id}", 2001);
        $this->assertStringContainsString('Falta el importe', $this->lastText());
        $this->assertSame(Expense::PENDING_CONFIRMATION, $e->fresh()->status);
    }

    public function test_invalid_model_values_are_discarded(): void
    {
        $this->ai = $this->aiData([
            'total' => 'mil pesos', 'purchase_date' => '2026-02-31',
            'currency' => 'XXX', 'category' => 'viajes-a-marte', 'card_last4' => '4111111111111111',
        ]);

        $e = $this->receipt();

        $this->assertNull($e->total_amount);
        $this->assertSame('assumed', $e->date_source);
        $this->assertSame('MXN', $e->currency);
        $this->assertSame('assumed', $e->currency_source);
        $this->assertNull($e->category);
        $this->assertNull($e->payment_last4);
    }

    public function test_card_numbers_and_cvv_are_never_stored(): void
    {
        $this->ai = $this->aiData([
            'concept' => 'Cena tarjeta 4111 1111 1111 1111 CVV 123',
            'merchant' => 'Restaurante 5500-0000-0000-0004',
            'folio' => 'NIP 4821',
        ]);

        $e = $this->receipt();

        $all = json_encode([$e->concept, $e->merchant, $e->folio, $e->extraction]);

        $this->assertStringNotContainsString('4111', $all);
        $this->assertStringNotContainsString('5500', $all);
        $this->assertStringNotContainsString('123', (string) $e->concept);
        $this->assertStringNotContainsString('4821', $all);
        $this->assertStringContainsString('[omitido]', (string) $e->concept);

        // Tampoco se acepta capturar un número completo a mano.
        $this->say("/corregir {$e->id} tarjeta 4111111111111111", 2002);
        $this->assertStringContainsString('últimos 4 dígitos', $this->lastText());
        $this->assertSame('4321', $e->fresh()->payment_last4);
    }

    public function test_totals_inconsistent_with_subtotal_and_tax_raise_a_warning(): void
    {
        $this->ai = $this->aiData(['total' => '2000.00']);

        $e = $this->receipt();

        $this->assertStringContainsString('no coincide con el total', $this->lastText());
        $this->assertNotEmpty($e->extraction['warnings']);
    }

    public function test_a_non_receipt_image_is_flagged(): void
    {
        $this->ai = $this->aiData(['is_receipt' => false, 'total' => null]);

        $this->receipt();

        $this->assertStringContainsString('no parece un comprobante', $this->lastText());
    }

    public function test_pdf_documents_are_accepted(): void
    {
        $update = [
            'update_id' => 3001,
            'message' => [
                'message_id' => 3001,
                'from' => ['id' => 111],
                'chat' => ['id' => 111, 'type' => 'private'],
                'document' => [
                    'file_id' => 'doc-1', 'file_unique_id' => 'D1', 'file_size' => 4000,
                    'file_name' => 'Factura marzo.PDF', 'mime_type' => 'application/pdf',
                ],
            ],
        ];

        $this->handle($update);

        $e = Expense::where('source_update_id', 3001)->firstOrFail();

        $this->assertSame('Factura-marzo.pdf', str_replace(' ', '-', $e->receipt_name));
        $this->assertSame('application/pdf', $e->receipt_mime);
        $this->assertSame(Expense::PENDING_CONFIRMATION, $e->status);

        Http::assertSent(fn(Request $r) => str_ends_with($r->url(), '/v1/responses')
            && $r['input'][0]['content'][1]['type'] === 'input_file');
    }

    public function test_unsupported_documents_and_oversized_files_are_refused_before_download(): void
    {
        config(['assistant.drive.max_mb' => 1]);

        $doc = fn(int $id, string $mime, int $size) => [
            'update_id' => $id,
            'message' => [
                'message_id' => $id, 'from' => ['id' => 111],
                'chat' => ['id' => 111, 'type' => 'private'],
                'document' => ['file_id' => "d{$id}", 'file_unique_id' => "U{$id}",
                    'file_size' => $size, 'file_name' => 'x', 'mime_type' => $mime],
            ],
        ];

        $this->handle($doc(3101, 'application/zip', 100));
        $this->assertStringContainsString('foto', $this->lastText());

        $this->handle($doc(3102, 'application/pdf', 5 * 1024 * 1024));
        $this->assertStringContainsString('supera el límite', $this->lastText());

        $this->assertSame(0, Expense::count());
        Http::assertNotSent(fn(Request $r) => str_contains($r->url(), '/getFile'));
    }

    // ---------------- autorización ----------------

    public function test_unauthorized_users_cannot_send_receipts_or_buttons(): void
    {
        $this->handle($this->photoUpdate(3201, 'ZZZ', null, 999));

        $foreign = $this->callbackUpdate(3202, 'exp:c:1');
        $foreign['callback_query']['from']['id'] = 999;
        $foreign['callback_query']['message']['chat']['id'] = 999;
        $this->handle($foreign);

        $this->assertSame(0, Expense::count());
        $this->assertSame([], $this->sentTexts());

        // Un callback de usuario no autorizado tampoco entra a la cola.
        Queue::fake();
        $cb = $this->callbackUpdate(3203, 'exp:c:1');
        $cb['callback_query']['from']['id'] = 999;
        $cb['callback_query']['message']['chat']['id'] = 999;

        $this->assertNull(app(TelegramUpdateService::class)->receive($cb, 'webhook'));
        Queue::assertNothingPushed();
    }

    public function test_button_presses_from_the_authorized_user_are_queued(): void
    {
        Queue::fake();

        $record = app(TelegramUpdateService::class)
            ->receive($this->callbackUpdate(3301, 'exp:c:1'), 'webhook');

        $this->assertInstanceOf(TelegramUpdate::class, $record);
        $this->assertSame('111', $record->telegram_user_id);
    }

    public function test_a_user_cannot_touch_another_users_expenses(): void
    {
        $other = $this->createAssistantUser('222');
        $theirs = Expense::create([
            'user_id' => $other->id, 'source' => 'manual', 'status' => Expense::CONFIRMED,
            'total_amount' => '10.00', 'currency' => 'MXN', 'expense_date' => '2026-03-14',
        ]);

        $this->say("/confirmar {$theirs->id}", 3401);
        $this->say("/descartar {$theirs->id}", 3402);
        $this->say("/corregir {$theirs->id} total 99", 3403);
        $this->handle($this->callbackUpdate(3404, "exp:d:{$theirs->id}"));

        $this->assertSame(Expense::CONFIRMED, $theirs->fresh()->status);
        $this->assertSame('10.00', (string) $theirs->fresh()->total_amount);
        $this->assertStringContainsString('No encontré el gasto', $this->lastText());
    }

    // ---------------- confirmar / botones ----------------

    public function test_confirm_button_confirms_once_and_removes_the_keyboard(): void
    {
        $e = $this->receipt();

        $this->handle($this->callbackUpdate(4001, "exp:c:{$e->id}", 77));

        $e->refresh();
        $this->assertSame(Expense::CONFIRMED, $e->status);
        $this->assertSame(Expense::PROOF_PENDING, $e->proof_status);
        $this->assertNotNull($e->confirmed_at);
        $this->assertStringContainsString('pendiente de comprobar', $this->lastText());

        Http::assertSent(fn(Request $r) => str_contains($r->url(), '/answerCallbackQuery')
            && $r['callback_query_id'] === 'cb-4001');
        Http::assertSent(fn(Request $r) => str_contains($r->url(), '/editMessageReplyMarkup')
            && $r['message_id'] === 77);

        // Pulsar otra vez no cambia nada.
        $confirmedAt = $e->confirmed_at;
        $this->handle($this->callbackUpdate(4002, "exp:c:{$e->id}", 77));

        $this->assertSame(Expense::CONFIRMED, $e->fresh()->status);
        $this->assertEquals($confirmedAt, $e->fresh()->confirmed_at);
        $this->assertStringContainsString('ya estaba confirmado', $this->lastText());
    }

    public function test_full_lifecycle_to_verified(): void
    {
        $e = $this->receipt();

        $this->say("/comprobado {$e->id}", 4101);
        $this->assertStringContainsString('Primero confirma', $this->lastText());

        $this->say("/confirmar {$e->id}", 4102);
        $this->assertSame(Expense::CONFIRMED, $e->fresh()->status);

        $this->handle($this->callbackUpdate(4103, "exp:v:{$e->id}"));

        $e->refresh();
        $this->assertSame(Expense::PROOF_VERIFIED, $e->proof_status);
        $this->assertNotNull($e->verified_at);
        $this->assertStringContainsString('Comprobado', app(\App\Services\ExpenseService::class)->statusLabel($e));
    }

    public function test_discard_keeps_the_evidence_in_drive(): void
    {
        $e = $this->receipt();

        $this->say("/descartar {$e->id}", 4201);

        $e->refresh();
        $this->assertSame(Expense::DISCARDED, $e->status);
        $this->assertNotNull(DriveFile::find($e->drive_file_id));
        $this->assertStringContainsString('se conserva en Drive', $this->lastText());

        // Un gasto descartado no se confirma ni se corrige.
        $this->say("/confirmar {$e->id}", 4202);
        $this->assertSame(Expense::DISCARDED, $e->fresh()->status);
    }

    public function test_invalid_button_data_is_harmless(): void
    {
        $e = $this->receipt();

        foreach (['exp:x:1', 'exp:c:abc', 'DROP TABLE', "exp:c:{$e->id}; --", 'exp:c:1:2'] as $i => $data) {
            $this->handle($this->callbackUpdate(4300 + $i, $data));
        }

        $this->assertSame(Expense::PENDING_CONFIRMATION, $e->fresh()->status);
    }

    // ---------------- correcciones ----------------

    public function test_corrections_update_fields_and_move_the_receipt(): void
    {
        $e = $this->receipt();

        $this->say(
            "/corregir {$e->id} total 1,500.75 moneda usd fecha 20/04/2026 comercio Taller Ruiz "
            . 'concepto Refacciones categoria material viaje Houston area jh',
            5001
        );

        $e->refresh();
        $this->assertSame('1500.75', (string) $e->total_amount);
        $this->assertSame('USD', $e->currency);
        $this->assertSame('user', $e->currency_source);
        $this->assertSame('2026-04-20', $e->expense_date->toDateString());
        $this->assertSame('user', $e->date_source);
        $this->assertSame('Taller Ruiz', $e->merchant);
        $this->assertSame('Refacciones', $e->concept);
        $this->assertSame('material', $e->category);
        $this->assertSame('Houston', $e->trip_name);
        $this->assertSame('jh', $e->workspace->slug);

        // El comprobante se movió a la carpeta correspondiente.
        $this->assertNotEmpty($this->drive->relocations);
        $this->assertSame(
            ['Dayana Assistant', 'Gastos', '2026', '04 - Abril', 'Houston', 'Comprobantes'],
            DriveFile::find($e->drive_file_id)->drive_path
        );
    }

    public function test_invalid_corrections_are_rejected_without_changes(): void
    {
        $e = $this->receipt();
        $before = $e->fresh()->toArray();

        foreach ([
            'total abc', 'moneda ZZZ', 'fecha 2026-13-45', 'categoria nada',
            'pago bitcoin', 'area inexistente', 'hora 25:99', 'cosa rara', 'total',
        ] as $i => $args) {
            $this->say("/corregir {$e->id} {$args}", 5100 + $i);
            $this->assertStringStartsWith('⚠️', $this->lastText(), $args);
        }

        $this->assertSame($before['total_amount'], $e->fresh()->toArray()['total_amount']);
        $this->assertSame($before['currency'], $e->fresh()->currency);
    }

    public function test_correcting_a_receipt_the_ai_could_not_read_lets_the_user_confirm(): void
    {
        $this->aiStatus = 500;
        $e = $this->receipt();
        $this->assertSame(Expense::PENDING_PROCESSING, $e->status);

        $this->say("/corregir {$e->id} total 89.90 comercio OXXO fecha 2026-03-01", 5201);

        $this->assertSame(Expense::PENDING_CONFIRMATION, $e->fresh()->status);

        $this->say("/confirmar {$e->id}", 5202);

        $e->refresh();
        $this->assertSame(Expense::CONFIRMED, $e->status);
        $this->assertSame('89.90', (string) $e->total_amount);
    }

    // ---------------- evidencia ante fallas ----------------

    public function test_evidence_is_kept_when_openai_fails(): void
    {
        $this->aiStatus = 500;

        $e = $this->receipt();

        $this->assertSame(Expense::PENDING_PROCESSING, $e->status);
        $this->assertNotNull($e->drive_file_id);
        $this->assertSame(DriveFile::UPLOADED, DriveFile::find($e->drive_file_id)->status);
        $this->assertSame('api_error', $e->ocr_error);
        $this->assertStringContainsString('Comprobante guardado', $this->lastText());

        // Después puede reintentarse sin volver a descargar ni subir.
        $this->aiStatus = 200;
        $storeCalls = $this->drive->storeCalls;

        $this->say('/gasto reintentar', 6001);

        $e->refresh();
        $this->assertSame(Expense::PENDING_CONFIRMATION, $e->status);
        $this->assertNull($e->ocr_error);
        $this->assertSame($storeCalls, $this->drive->storeCalls);
        $this->assertSame(1, DriveFile::count());
    }

    public function test_evidence_is_kept_when_the_ai_budget_is_spent(): void
    {
        AiUsageLog::create([
            'request_uuid' => (string) Str::uuid(),
            'model' => 'gpt-5-mini',
            'operation' => 'text',
            'status' => 'completed',
            'estimated_cost_usd' => 0.50,
        ]);

        $e = $this->receipt();

        $this->assertSame(Expense::PENDING_PROCESSING, $e->status);
        $this->assertSame('budget', $e->ocr_error);
        $this->assertNotNull($e->drive_file_id);
        $this->assertSame(0, $this->openAiCalls());
        $this->assertStringContainsString('presupuesto de IA', $this->lastText());
    }

    public function test_ocr_can_be_disabled_and_the_receipt_is_still_saved(): void
    {
        config(['assistant.expenses.ocr_enabled' => false]);

        $e = $this->receipt();

        $this->assertSame(Expense::PENDING_PROCESSING, $e->status);
        $this->assertNotNull($e->drive_file_id);
        $this->assertSame(0, $this->openAiCalls());
    }

    public function test_heic_is_stored_but_not_sent_to_the_model(): void
    {
        $this->handle([
            'update_id' => 6101,
            'message' => [
                'message_id' => 6101, 'from' => ['id' => 111],
                'chat' => ['id' => 111, 'type' => 'private'],
                'document' => ['file_id' => 'h1', 'file_unique_id' => 'H1', 'file_size' => 4000,
                    'file_name' => 'IMG_1.HEIC', 'mime_type' => 'image/heic'],
            ],
        ]);

        $e = Expense::where('source_update_id', 6101)->firstOrFail();

        $this->assertSame(Expense::PENDING_PROCESSING, $e->status);
        $this->assertSame('unsupported', $e->ocr_error);
        $this->assertNotNull($e->drive_file_id);
        $this->assertSame(0, $this->openAiCalls());
    }

    public function test_drive_not_connected_keeps_the_record_and_retry_completes_it(): void
    {
        $this->drive->connected = false;

        $e = $this->receipt();

        $this->assertSame(Expense::RECEIPT_RECEIVED, $e->status);
        $this->assertNull($e->drive_file_id);
        $this->assertSame('drive_not_connected', $e->ocr_error);
        $this->assertSame(0, $this->openAiCalls());
        $this->assertStringContainsString('/drive conectar', $this->lastText());

        $this->drive->connected = true;
        $this->say("/gasto reintentar {$e->id}", 6201);

        $e->refresh();
        $this->assertSame(Expense::PENDING_CONFIRMATION, $e->status);
        $this->assertNotNull($e->drive_file_id);
        $this->assertSame(1, Expense::count());
    }

    public function test_a_pending_drive_upload_does_not_block_reading(): void
    {
        $this->drive->deferUpload = true;

        $e = $this->receipt();

        $this->assertSame(Expense::PENDING_CONFIRMATION, $e->status);
        $this->assertSame(DriveFile::PENDING, DriveFile::find($e->drive_file_id)->status);
        $this->assertStringContainsString('pendiente de subir a Drive', $this->lastText());
    }

    public function test_telegram_download_failure_keeps_a_retryable_record(): void
    {
        $this->getFileFails = true;

        $this->handle($this->photoUpdate(6301));

        $e = Expense::where('source_update_id', 6301)->firstOrFail();

        $this->assertSame(Expense::RECEIPT_RECEIVED, $e->status);
        $this->assertSame('download_failed', $e->ocr_error);
        $this->assertSame('big-AAA', $e->telegram_file_id);

        // Nunca se presenta como evidencia almacenada y el aviso es claro.
        $this->assertNull($e->drive_file_id);
        $this->assertSame(0, DriveFile::count());
        $this->assertSame(0, $this->openAiCalls());
        $this->assertStringContainsString('no pude descargarlo', $this->lastText());
        $this->assertStringContainsString("/gasto reintentar {$e->id}", $this->lastText());

        $this->say("/gasto ver {$e->id}", 6302);
        $this->assertStringContainsString('NO guardado todavía (falló la descarga desde Telegram)', $this->lastText());
        $this->assertStringNotContainsString('guardado en Drive', $this->lastText());

        // Al reintentar con Telegram disponible queda guardado, sin duplicar.
        $this->getFileFails = false;
        $this->say("/gasto reintentar {$e->id}", 6303);

        $this->assertSame(1, Expense::count());
        $this->assertSame(1, DriveFile::count());
        $this->assertSame(Expense::PENDING_CONFIRMATION, $e->fresh()->status);
    }

    // ---------------- duplicados ----------------

    public function test_the_same_update_processed_twice_creates_one_expense(): void
    {
        $update = $this->photoUpdate(7001);

        $this->handle($update);
        $this->handle($update);

        $this->assertSame(1, Expense::count());
        $this->assertSame(1, DriveFile::count());
        $this->assertSame(1, $this->openAiCalls());
    }

    public function test_the_same_telegram_file_sent_again_is_not_duplicated(): void
    {
        $first = $this->receipt(7101, 'SAME');

        $this->handle($this->photoUpdate(7102, 'SAME'));

        $this->assertSame(1, Expense::count());
        $this->assertStringContainsString("gasto #{$first->id}", $this->lastText());
        $this->assertSame(1, $this->openAiCalls());
    }

    public function test_identical_bytes_under_a_new_file_id_are_the_same_evidence(): void
    {
        $first = $this->receipt(7201, 'ONE');

        // Telegram entrega otro file_unique_id pero los mismos bytes.
        $this->downloadBody = 'IMG:big-ONE.jpg' . str_repeat('x', 64);

        $this->handle($this->photoUpdate(7202, 'TWO'));

        $this->assertSame(1, Expense::count());
        $this->assertStringContainsString("gasto #{$first->id}", $this->lastText());
    }

    public function test_different_receipts_with_the_same_amount_are_both_kept(): void
    {
        $a = $this->receipt(7301, 'R1');
        $b = $this->receipt(7302, 'R2');

        $this->assertSame(2, Expense::count());
        $this->assertNotSame($a->id, $b->id);
        $this->assertSame((string) $a->total_amount, (string) $b->total_amount);

        // Se avisa que se parecen, pero no se bloquea ni se fusiona.
        $this->assertStringContainsString("Se parece al gasto #{$a->id}", $this->lastText());

        $this->say("/confirmar {$a->id}", 7303);
        $this->say("/confirmar {$b->id}", 7304);

        $this->assertSame(2, Expense::where('status', Expense::CONFIRMED)->count());
    }

    public function test_a_discarded_receipt_can_be_sent_again(): void
    {
        $e = $this->receipt(7401, 'BACK');
        $this->say("/descartar {$e->id}", 7402);

        $this->handle($this->photoUpdate(7403, 'BACK'));

        $this->assertSame(1, Expense::count());
        $this->assertSame(Expense::PENDING_CONFIRMATION, $e->fresh()->status);
    }

    // ---------------- gastos manuales ----------------

    public function test_manual_expense_is_registered_without_receipt(): void
    {
        $this->travelTo('2026-03-15 03:00:00'); // UTC: en Ciudad de México aún es 14 de marzo

        $e = $this->manual('350 gasolina camioneta', 8001);

        $this->assertSame(Expense::SOURCE_MANUAL, $e->source);
        $this->assertSame(Expense::CONFIRMED, $e->status);
        $this->assertSame(Expense::PROOF_PENDING, $e->proof_status);
        $this->assertSame('350.00', (string) $e->total_amount);
        $this->assertSame('MXN', $e->currency);
        $this->assertSame('assumed', $e->currency_source);
        $this->assertSame('gasolina camioneta', $e->concept);
        $this->assertNull($e->drive_file_id);
        // Zona America/Mexico_City: la fecha local, no la UTC.
        $this->assertSame('2026-03-14', $e->expense_date->toDateString());
        $this->assertStringContainsString('sin comprobante', $this->lastText());
    }

    public function test_manual_expense_with_currency_trip_date_and_area(): void
    {
        $e = $this->manual('25.5 usd taxi aeropuerto viaje:"Houston 2026" fecha:2026-03-10 area:jh', 8101);

        $this->assertSame('25.50', (string) $e->total_amount);
        $this->assertSame('USD', $e->currency);
        $this->assertSame('user', $e->currency_source);
        $this->assertSame('taxi aeropuerto', $e->concept);
        $this->assertSame('Houston 2026', $e->trip_name);
        $this->assertSame('2026-03-10', $e->expense_date->toDateString());
        $this->assertSame('user', $e->date_source);
        $this->assertSame('jh', $e->workspace->slug);
    }

    public function test_manual_expense_is_idempotent_per_update_but_equal_amounts_are_allowed(): void
    {
        $this->say('/gasto 100 comida', 8201);
        $this->say('/gasto 100 comida', 8201); // reproceso del mismo update
        $this->assertSame(1, Expense::count());

        $this->say('/gasto 100 comida', 8202); // otro mensaje, mismo importe: gasto legítimo
        $this->assertSame(2, Expense::count());
    }

    public function test_manual_expense_usage_and_bad_input(): void
    {
        $this->say('/gasto', 8301);
        $this->assertStringContainsString('sin comprobante', $this->lastText());

        foreach (['gasolina', '0 comida', '-5 comida', '350', 'abc 100', '99999999999 x', '100 comida fecha:2026-02-31'] as $i => $args) {
            $this->say("/gasto {$args}", 8310 + $i);
        }

        $this->assertSame(0, Expense::count());
    }

    public function test_manual_card_numbers_in_the_concept_are_masked(): void
    {
        $e = $this->manual('500 compra con tarjeta 4111111111111111 cvv 456', 8401);

        $this->assertStringNotContainsString('4111', (string) $e->concept);
        $this->assertStringNotContainsString('456', (string) $e->concept);
    }

    public function test_money_is_stored_as_decimal_without_float_errors(): void
    {
        $e = $this->manual('0.10 dulce', 8501);
        $f = $this->manual('0.20 dulce', 8502);

        $this->assertSame('0.10', (string) $e->total_amount);

        $this->say('/gastos hoy', 8503);
        // 0.10 + 0.20 exacto (no 0.30000000000000004).
        $this->assertStringContainsString('0.30 MXN', $this->lastText());
    }

    // ---------------- viaje y área activos ----------------

    public function test_active_trip_and_workspace_drive_new_receipts(): void
    {
        $this->say('/viaje Monterrey Mayo', 9001);
        $this->say('/gastoarea jh', 9002);

        $e = $this->receipt(9003);

        $this->assertSame('Monterrey Mayo', $e->trip_name);
        $this->assertSame('jh', $e->workspace->slug);
        $this->assertSame(
            ['Dayana Assistant', 'Gastos', '2026', '03 - Marzo', 'Monterrey Mayo', 'Comprobantes'],
            DriveFile::find($e->drive_file_id)->drive_path
        );

        $this->say('/viaje ninguno', 9004);
        $this->assertNull(\App\Models\ExpensePreference::where('user_id', $this->user->id)->first()->trip_name);
    }

    public function test_workspace_must_belong_to_the_user(): void
    {
        $this->say('/gastoarea inexistente', 9101);

        $this->assertStringStartsWith('⚠️', $this->lastText());
    }

    // ---------------- consultas ----------------

    protected function seedExpenses(): void
    {
        $mk = fn(array $a) => Expense::create(array_merge([
            'user_id' => $this->user->id,
            'workspace_id' => $this->user->workspaces()->first()->id,
            'source' => 'manual',
            'status' => Expense::CONFIRMED,
            'proof_status' => Expense::PROOF_PENDING,
            'currency' => 'MXN',
            'currency_source' => 'user',
        ], $a));

        $mk(['concept' => 'Gasolina', 'total_amount' => '500.00', 'expense_date' => '2026-03-14', 'trip_name' => 'Houston']);
        $mk(['concept' => 'Hotel', 'total_amount' => '1200.50', 'expense_date' => '2026-03-14', 'trip_name' => 'Houston']);
        $mk(['concept' => 'Taxi', 'total_amount' => '20.00', 'currency' => 'USD', 'expense_date' => '2026-03-13', 'trip_name' => 'Houston',
            'proof_status' => Expense::PROOF_VERIFIED]);
        $mk(['concept' => 'Comida', 'total_amount' => '150.00', 'expense_date' => '2026-02-20']);
        $mk(['concept' => 'Pendiente de confirmar', 'status' => Expense::PENDING_CONFIRMATION,
            'total_amount' => '999.00', 'expense_date' => '2026-03-14']);
        $mk(['concept' => 'Descartado', 'status' => Expense::DISCARDED,
            'total_amount' => '777.00', 'expense_date' => '2026-03-14']);
    }

    public function test_daily_query_sums_by_currency_and_ignores_unconfirmed_and_discarded(): void
    {
        $this->seedExpenses();

        $this->say('/gastos 2026-03-14', 9201);

        $text = $this->lastText();
        $this->assertStringContainsString('Gasolina', $text);
        $this->assertStringContainsString('Hotel', $text);
        $this->assertStringNotContainsString('Pendiente de confirmar', $text);
        $this->assertStringNotContainsString('Descartado', $text);
        $this->assertStringContainsString('1,700.50 MXN', $text);

        $this->say('/gastos 2026-03-13..2026-03-14', 9202);
        $text = $this->lastText();
        $this->assertStringContainsString('1,700.50 MXN', $text);
        $this->assertStringContainsString('20.00 USD', $text);
    }

    public function test_period_trip_and_pending_queries(): void
    {
        $this->seedExpenses();

        $this->say('/gastos 2026-02', 9301);
        $this->assertStringContainsString('Comida', $this->lastText());
        $this->assertStringNotContainsString('Gasolina', $this->lastText());

        $this->say('/gastos viaje houston', 9302);
        $this->assertStringContainsString('Taxi', $this->lastText());
        $this->assertStringNotContainsString('Comida', $this->lastText());

        $this->say('/gastos pendientes', 9303);
        $this->assertStringContainsString('Pendiente de confirmar', $this->lastText());
        $this->assertStringNotContainsString('Gasolina', $this->lastText());

        $this->say('/gastos porcomprobar', 9304);
        $text = $this->lastText();
        $this->assertStringContainsString('Gasolina', $text);
        $this->assertStringContainsString('Comida', $text);
        $this->assertStringNotContainsString('Taxi', $text); // ya comprobado
    }

    public function test_today_uses_the_users_timezone_and_empty_results_are_clear(): void
    {
        $this->travelTo('2026-03-15 03:00:00'); // 14 de marzo en Ciudad de México
        $this->seedExpenses();

        $this->say('/gastos hoy', 9401);
        $this->assertStringContainsString('2026-03-14', $this->lastText());
        $this->assertStringContainsString('Gasolina', $this->lastText());

        $this->say('/gastos 2030-01-01', 9402);
        $this->assertStringContainsString('Sin gastos', $this->lastText());

        $this->say('/gastos cualquier-cosa', 9403);
        $this->assertStringContainsString('Periodo no válido', $this->lastText());
    }

    public function test_show_command_displays_status_and_buttons(): void
    {
        $e = $this->receipt();

        $this->say("/gasto ver {$e->id}", 9501);

        $this->assertStringContainsString('Pendiente de confirmación', $this->lastText());
    }

    // ---------------- estimación de tokens con imágenes ----------------

    public function test_image_requests_use_a_bounded_token_estimate_when_counting_fails(): void
    {
        // El conteo exacto falla: el respaldo no debe usar el tamaño base64
        // (3 MB de texto serían ~3 M de tokens y agotarían el presupuesto).
        $this->countFails = true;

        $big = 'data:image/png;base64,' . str_repeat('A', 3_000_000);

        $result = app(OpenAIService::class)->respond(
            [['role' => 'user', 'content' => [
                ['type' => 'input_text', 'text' => 'lee'],
                ['type' => 'input_image', 'image_url' => $big],
            ]]],
            'instrucciones'
        );

        $this->assertStringStartsWith('resp_test_', $result['id']);

        // La imagen original sí viajó completa a OpenAI.
        Http::assertSent(fn(Request $r) => str_ends_with($r->url(), '/v1/responses')
            && strlen($r['input'][0]['content'][1]['image_url']) === strlen($big));
    }

    // ---------------- estados separados, pago y reembolso ----------------

    public function test_data_receipt_and_administrative_proof_are_separate_states(): void
    {
        $e = $this->receipt();

        $this->assertStringContainsString('Datos: por confirmar', $this->lastText());
        $this->assertStringContainsString('Comprobante: guardado en Drive', $this->lastText());
        $this->assertStringNotContainsString('Comprobación administrativa', $this->lastText());

        $this->say("/confirmar {$e->id}", 10001);

        $text = $this->lastText();
        $this->assertStringContainsString('Datos: confirmados', $text);
        // Con ticket guardado nunca aparece como gasto sin evidencia.
        $this->assertStringContainsString('Comprobante: guardado en Drive', $text);
        $this->assertStringNotContainsString('sin comprobante', $text);
        $this->assertStringContainsString('Comprobación administrativa: pendiente de comprobar', $text);

        $this->say('/gastos porcomprobar', 10002);
        $this->assertStringContainsString("#{$e->id}", $this->lastText());
        $this->assertStringContainsString('📎', $this->lastText());
        $this->assertStringNotContainsString('sin ticket', $this->lastText());

        $this->say("/comprobado {$e->id}", 10003);

        $text = $this->lastText();
        $this->assertStringContainsString('Comprobación administrativa: comprobada', $text . app(\App\Services\ExpenseService::class)->render($e->fresh()));
        $this->assertStringContainsString('Comprobante: guardado en Drive', app(\App\Services\ExpenseService::class)->render($e->fresh()));
    }

    public function test_manual_expenses_are_marked_without_ticket(): void
    {
        $this->manual('80 estacionamiento', 10101);

        $this->say('/gastos hoy', 10102);

        $this->assertStringContainsString('sin ticket', $this->lastText());
    }

    public function test_payment_source_and_reimbursement_can_be_set_and_queried(): void
    {
        $e = $this->receipt();

        // La IA solo sabe que fue "tarjeta": se pide definir cuál.
        $this->assertSame('tarjeta', $e->payment_method);
        $this->assertStringContainsString('tarjeta empresarial o personal', $this->lastText());
        $this->assertStringContainsString('Reembolso: por definir', $this->lastText());

        $this->say("/corregir {$e->id} pago personal reembolso si", 10201);

        $e->refresh();
        $this->assertSame('tarjeta_personal', $e->payment_method);
        $this->assertTrue($e->reimbursable);
        $this->assertSame('4321', $e->payment_last4);
        $this->assertStringContainsString('tarjeta personal ****4321', $this->lastText());
        $this->assertStringContainsString('sí, requiere reembolso', $this->lastText());

        $this->say("/confirmar {$e->id}", 10202);
        $other = $this->manual('50 taxi', 10203);
        $this->say("/corregir {$other->id} pago empresa reembolso no", 10204);

        $this->assertSame('tarjeta_empresa', $other->fresh()->payment_method);
        $this->assertFalse($other->fresh()->reimbursable);

        $this->say('/gastos reembolso', 10205);
        $this->assertStringContainsString("#{$e->id}", $this->lastText());
        $this->assertStringNotContainsString("#{$other->id}", $this->lastText());

        $this->say("/corregir {$e->id} reembolso pendiente", 10206);
        $this->assertNull($e->fresh()->reimbursable);

        foreach (['reembolso quizas', 'pago bitcoin', 'pago tarjeta'] as $i => $args) {
            $this->say("/corregir {$e->id} {$args}", 10210 + $i);
            $this->assertStringStartsWith('⚠️', $this->lastText(), $args);
        }
    }

    public function test_cash_and_transfer_payment_values(): void
    {
        $a = $this->manual('10 agua', 10301);

        $this->say("/corregir {$a->id} pago efectivo", 10302);
        $this->assertSame('efectivo', $a->fresh()->payment_method);

        $this->say("/corregir {$a->id} pago transferencia", 10303);
        $this->assertSame('transferencia', $a->fresh()->payment_method);
    }

    // ---------------- nada inferido sin confirmar ----------------

    public function test_total_is_never_inferred_from_subtotal_and_tax(): void
    {
        $this->ai = $this->aiData(['total' => null, 'subtotal' => '100.00', 'tax' => '16.00']);

        $e = $this->receipt();

        $this->assertNull($e->total_amount);
        $this->assertSame('100.00', (string) $e->subtotal_amount);

        $this->say("/confirmar {$e->id}", 10401);
        $this->assertStringContainsString('Falta el importe', $this->lastText());
        $this->assertSame(Expense::PENDING_CONFIRMATION, $e->fresh()->status);
    }

    public function test_assumed_currency_is_flagged_in_lists_and_totals(): void
    {
        $this->manual('100 comida', 10501);          // moneda supuesta
        $this->manual('20 usd propina', 10502);      // moneda indicada
        $this->manual('50 mxn gasolina', 10503);     // moneda indicada

        $this->say('/gastos hoy', 10504);

        $text = $this->lastText();
        $this->assertStringContainsString('100.00 MXN*', $text);
        $this->assertStringNotContainsString('20.00 USD*', $text);
        $this->assertStringNotContainsString('50.00 MXN*', $text);
        $this->assertStringContainsString('incluye 1 con moneda supuesta', $text);
        $this->assertStringContainsString('150.00 MXN', $text);
        $this->assertStringContainsString('20.00 USD', $text);
        $this->assertStringContainsString('Moneda supuesta', $text);

        // Al corregirla el marcador desaparece.
        $e = Expense::where('source_update_id', 10501)->firstOrFail();
        $this->say("/corregir {$e->id} moneda MXN", 10505);
        $this->say('/gastos hoy', 10506);
        $this->assertStringNotContainsString('MXN*', $this->lastText());
    }

    // ---------------- consumo de IA ----------------

    public function test_usage_command_reports_cost_per_receipt(): void
    {
        $this->artisan('expenses:usage')
            ->expectsOutputToContain('Todavía no hay lecturas')
            ->assertSuccessful();

        $this->receipt(10601, 'U1');
        $this->receipt(10602, 'U2');

        $this->artisan('expenses:usage')
            ->expectsOutputToContain('costo promedio por comprobante')
            ->assertSuccessful();

        $this->assertSame(2, AiUsageLog::where('operation', 'receipt_ocr')->count());
    }
}
