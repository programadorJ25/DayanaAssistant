<?php

namespace Tests\Feature;

use App\Exceptions\AiBudgetExceededException;
use App\Exceptions\OpenAIUnavailableException;
use App\Jobs\ProcessTelegramUpdate;
use App\Models\Task;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\AssistantService;
use App\Services\ErrorReporter;
use App\Services\HealthService;
use App\Services\NotificationService;
use App\Services\OpenAIService;
use App\Services\TaskService;
use App\Services\TelegramMessageHandler;
use App\Support\ErrorCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use RuntimeException;
use Tests\Concerns\CreatesAssistantUser;
use Tests\TestCase;

/**
 * Regresión del incidente del 1 y 2 de diciembre: operaciones masivas,
 * resultados parciales, seguimientos diarios, zonas horarias, errores
 * centralizados y alertas. Todo con datos ficticios; la IA y Telegram se
 * simulan (sin llamadas reales ni gasto).
 */
class ReliabilityTest extends TestCase
{
    use CreatesAssistantUser;
    use RefreshDatabase;

    protected User $user;

    /** @var array<int,array> */
    protected array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureAssistant();
        Cache::flush();
        config(['assistant.health.state_store' => 'array']);

        $this->user = $this->createAssistantUser();
        $this->user->update(['timezone' => 'America/Panama']);
        $this->user->refresh();
    }

    // ----------------------------- helpers -----------------------------

    protected function toolCall(string $name, array $args, string $id = 'c1'): array
    {
        return ['output' => [[
            'type' => 'function_call',
            'call_id' => $id,
            'name' => $name,
            'arguments' => json_encode($args, JSON_UNESCAPED_UNICODE),
        ]]];
    }

    protected function finalText(string $text = 'Listo.'): array
    {
        return ['output' => [[
            'type' => 'message',
            'content' => [['type' => 'output_text', 'text' => $text]],
        ]]];
    }

    /** @param array<int,array|Throwable> $responses */
    protected function fakeAi(array $responses): void
    {
        $this->calls = [];
        $queue = $responses;

        $openai = Mockery::mock(OpenAIService::class)->makePartial();
        $openai->shouldReceive('respond')->andReturnUsing(
            function ($input, $instructions, $tools) use (&$queue) {
                $this->calls[] = compact('input', 'tools');

                $next = array_shift($queue) ?? $this->finalText('Fin.');

                if ($next instanceof \Throwable) {
                    throw $next;
                }

                return $next;
            }
        );

        $this->app->instance(OpenAIService::class, $openai);
    }

    protected function process(string $text, int $updateId): string
    {
        return app(AssistantService::class)
            ->respond($this->user->fresh(), $text, $updateId);
    }

    protected function newItem(string $title, array $extra = []): array
    {
        return array_merge([
            'workspace' => 'termsa',
            'title' => $title,
            'description' => null,
            'priority' => 'medium',
            'due_at' => null,
            'remind_at' => null,
            'follow_up_at' => null,
            'follow_up_every' => null,
            'follow_up_time' => null,
            'service_visit_id' => null,
        ], $extra);
    }

    /** Seis pendientes ficticios "Iberostar" (ids correlativos). */
    protected function sixTasks(): array
    {
        $ids = [];

        foreach (range(1, 6) as $n) {
            $ids[] = app(TaskService::class)->createTask(
                $this->user,
                'termsa',
                "Iberostar Club Golf — pendiente {$n}"
            )->id;
        }

        return $ids;
    }

    protected function changes(): array
    {
        return [
            ['field' => 'due_at', 'value' => '2026-12-04 17:00:00'],
            ['field' => 'follow_up_every', 'value' => 'daily'],
            ['field' => 'follow_up_time', 'value' => '09:00'],
        ];
    }

    // ------------------- 1–3: operación masiva y seguimiento -------------------

    public function test_six_tasks_are_updated_in_one_call_with_a_daily_follow_up_at_nine(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(14, 0));

        $ids = $this->sixTasks();

        $this->fakeAi([
            $this->toolCall('update_tasks', [
                'task_ids' => $ids,
                'changes' => $this->changes(),
            ]),
            $this->finalText('Actualicé los seis.'),
        ]);

        $text = $this->process('Actualiza los seis de Iberostar', 5001);

        $this->assertSame('Actualicé los seis.', $text);
        $this->assertCount(2, $this->calls, 'Una sola ronda de herramienta, no una por pendiente.');

        foreach ($ids as $id) {
            $task = Task::find($id);

            $this->assertSame('daily', $task->follow_up_every);
            $this->assertSame('09:00', $task->follow_up_time);
            $this->assertSame(
                '09:00',
                $task->follow_up_at->copy()->timezone('America/Panama')->format('H:i')
            );
            $this->assertSame(
                '2026-12-04',
                $task->due_at->copy()->timezone('America/Panama')->format('Y-m-d')
            );
        }
    }

    public function test_a_seventh_task_in_the_same_instruction_is_created_once_and_does_not_alter_the_rest(): void
    {
        $ids = $this->sixTasks();

        $this->fakeAi([
            $this->toolCall('update_tasks', [
                'task_ids' => $ids,
                'changes' => $this->changes(),
            ], 'c1'),
            $this->toolCall('create_tasks', [
                'tasks' => [$this->newItem('Cotizar kit de reparación de válvula de alivio')],
            ], 'c2'),
            $this->finalText('Hecho.'),
        ]);

        $this->process('Actualiza y agrega cotizar el kit', 5002);

        $this->assertSame(7, Task::count());
        $this->assertSame(6, Task::where('follow_up_every', 'daily')->count());
        $this->assertSame(
            1,
            Task::where('title', 'Cotizar kit de reparación de válvula de alivio')->count()
        );
    }

    public function test_creating_tasks_in_two_calls_of_the_same_message_works_and_does_not_duplicate(): void
    {
        $this->fakeAi([
            $this->toolCall('create_tasks', ['tasks' => [$this->newItem('Tarea A')]], 'c1'),
            $this->toolCall('create_tasks', ['tasks' => [
                $this->newItem('Tarea A'),
                $this->newItem('Tarea B'),
            ]], 'c2'),
            $this->finalText('Listo.'),
        ]);

        $this->process('Crea A y B', 5003);

        $this->assertSame(['Tarea A', 'Tarea B'], Task::orderBy('id')->pluck('title')->all());
    }

    public function test_no_daily_claim_is_possible_without_recurrence_data(): void
    {
        $id = app(TaskService::class)->createTask($this->user, 'termsa', 'Solo fecha')->id;

        $this->fakeAi([
            $this->toolCall('update_task', [
                'task_id' => $id,
                'changes' => [['field' => 'follow_up_at', 'value' => '2026-12-05 09:00:00']],
            ]),
            $this->finalText('Ok.'),
        ]);

        $this->process('Seguimiento el 5', 5004);

        $task = Task::find($id);
        $this->assertNull($task->follow_up_every);
        $this->assertNotNull($task->follow_up_at);
    }

    public function test_an_invalid_recurrence_is_reported_per_item_and_the_others_still_apply(): void
    {
        $ids = $this->sixTasks();

        $this->fakeAi([
            $this->toolCall('update_tasks', [
                'task_ids' => [$ids[0], 99999, $ids[1]],
                'changes' => [['field' => 'priority', 'value' => 'high']],
            ]),
            $this->finalText('Resumen.'),
        ]);

        $this->process('Sube prioridad', 5005);

        $this->assertSame('high', Task::find($ids[0])->priority);
        $this->assertSame('high', Task::find($ids[1])->priority);

        $output = json_decode(end($this->calls[1]['input'])['output'], true);
        $this->assertFalse($output['success']);
        $this->assertSame(2, $output['updated']);
        $this->assertSame(1, $output['failed']);
    }

    // ----------------------- 5–6: cambio de zona horaria -----------------------

    public function test_timezone_change_keeps_the_daily_follow_up_at_nine_local_time(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(14, 0));

        $id = app(TaskService::class)->createTask($this->user, 'termsa', 'Seguimiento diario', [
            'follow_up_every' => 'daily',
            'follow_up_time' => '09:00',
        ])->id;

        $before = Task::find($id)->follow_up_at;
        $this->assertSame('09:00', $before->copy()->timezone('America/Panama')->format('H:i'));

        $outcome = app(TaskService::class)
            ->changeTimezone($this->user, 'America/Mexico_City');

        $this->assertSame(1, $outcome['recurring_rescheduled']);

        $after = Task::find($id)->follow_up_at;
        $this->assertSame('09:00', $after->copy()->timezone('America/Mexico_City')->format('H:i'));
    }

    public function test_timezone_change_keeps_absolute_instants_by_default_and_local_times_when_asked(): void
    {
        $deadline = '2026-12-04 15:00:00'; // UTC

        $a = app(TaskService::class)->createTask($this->user, 'termsa', 'Instante', ['due_at' => $deadline]);
        $b = app(TaskService::class)->createTask($this->user, 'termsa', 'Hora local', ['due_at' => $deadline]);

        // Por defecto: mismo instante.
        app(TaskService::class)->changeTimezone($this->user, 'America/Mexico_City');
        $this->assertSame($deadline, $a->fresh()->due_at->format('Y-m-d H:i:s'));

        // Volver y pedir conservar la hora de reloj (10:00 Panamá → 10:00 CDMX).
        app(TaskService::class)->changeTimezone($this->user->fresh(), 'America/Panama');
        $outcome = app(TaskService::class)
            ->changeTimezone($this->user->fresh(), 'America/Mexico_City', 'local_times');

        $this->assertGreaterThanOrEqual(2, $outcome['local_times_shifted']);
        $this->assertSame(
            '10:00',
            $b->fresh()->due_at->copy()->timezone('America/Mexico_City')->format('H:i')
        );
    }

    public function test_changing_timezone_with_an_unknown_mode_or_zone_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(TaskService::class)->changeTimezone($this->user, 'Mars/Olympus');
    }

    public function test_a_delivered_daily_follow_up_advances_once_and_is_not_duplicated(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response($this->telegramOk(), 200)]);

        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(14, 0)); // 09:00 Panamá

        $task = app(TaskService::class)->createTask($this->user, 'termsa', 'Diario', [
            'follow_up_every' => 'daily',
            'follow_up_time' => '09:00',
            'due_at' => '2026-12-10 23:00:00',
        ]);

        // Primer seguimiento: mañana 09:00 Panamá (14:00 UTC).
        $this->assertSame(
            '2026-12-03 09:00',
            $task->fresh()->follow_up_at->copy()->timezone('America/Panama')->format('Y-m-d H:i')
        );

        $this->travelTo(now()->setDate(2026, 12, 3)->setTime(14, 5)); // 09:05 Panamá

        app(NotificationService::class)->processFollowUps($this->user->fresh());
        app(NotificationService::class)->processFollowUps($this->user->fresh());

        $task->refresh();

        Http::assertSentCount(1);
        $this->assertSame(
            '2026-12-04 09:00',
            $task->follow_up_at->copy()->timezone('America/Panama')->format('Y-m-d H:i')
        );
    }

    public function test_a_daily_follow_up_stops_after_the_deadline(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(14, 0));

        $next = app(TaskService::class)->nextFollowUpAt(
            $this->user,
            '09:00',
            '2026-12-01 20:00:00'
        );

        $this->assertNull($next);
    }

    // --------------------- 7–9: duplicados, cambio de tema, límite ---------------------

    public function test_the_round_limit_returns_a_structured_partial_report_and_a_retry_does_not_repeat_it(): void
    {
        $ids = $this->sixTasks();

        // Siete llamadas de una sola tarea: el modelo agotaría las 6 rondas.
        $responses = [];
        foreach (range(0, 6) as $i) {
            $responses[] = $this->toolCall('update_task', [
                'task_id' => $ids[$i % 6],
                'changes' => [['field' => 'priority', 'value' => 'high']],
            ], "c{$i}");
        }

        $this->fakeAi($responses);

        $text = $this->process('Sube todas', 5010);

        $this->assertStringContainsString('DAY-AI-003', $text);
        $this->assertStringContainsString('#' . $ids[0], $text);
        $this->assertStringNotContainsString('Exception', $text);
        $this->assertCount(6, $this->calls, 'No se aumentan las rondas.');

        // Reintento del mismo update: respuesta guardada, sin IA.
        $this->fakeAi([]);
        $again = $this->process('Sube todas', 5010);

        $this->assertSame($text, $again);
        $this->assertCount(0, $this->calls);
    }

    public function test_a_sudden_topic_change_does_not_touch_existing_tasks(): void
    {
        $ids = $this->sixTasks();
        $before = Task::all()->mapWithKeys(fn($t) => [$t->id => $t->updated_at->format('Y-m-d H:i:s.u')])->all();

        $this->fakeAi([$this->finalText('Un chiste.')]);

        $this->process('Cuéntame un chiste', 5011);

        $this->assertSame(6, Task::count());
        $after = Task::all()->mapWithKeys(fn($t) => [$t->id => $t->updated_at->format('Y-m-d H:i:s.u')])->all();
        $this->assertSame($before, $after);
    }

    // --------------- 10: OpenAI caído antes y a mitad de la solicitud ---------------

    public function test_openai_failure_mid_request_reports_what_was_done_and_never_confirms_the_rest(): void
    {
        $ids = $this->sixTasks();

        $this->fakeAi([
            $this->toolCall('update_tasks', [
                'task_ids' => $ids,
                'changes' => $this->changes(),
            ]),
            new OpenAIUnavailableException('timeout simulado sk-SECRETO123456789'),
        ]);

        $text = $this->process('Actualiza y crea el séptimo', 5012);

        $this->assertStringContainsString('DAY-AI-001', $text);
        $this->assertStringContainsString('#' . $ids[0], $text);
        $this->assertStringNotContainsString('SECRETO', $text);
        $this->assertSame(6, Task::where('follow_up_every', 'daily')->count());
        $this->assertSame(6, Task::count(), 'El séptimo no se creó ni se confirmó.');
    }

    public function test_budget_exhaustion_mid_request_reports_code_ai_002(): void
    {
        $ids = $this->sixTasks();

        $this->fakeAi([
            $this->toolCall('update_tasks', [
                'task_ids' => $ids,
                'changes' => [['field' => 'priority', 'value' => 'high']],
            ]),
            new AiBudgetExceededException('Se alcanzó el presupuesto diario.'),
        ]);

        $text = $this->process('Sube todas y cuenta', 5013);

        $this->assertStringContainsString('DAY-AI-002', $text);
    }

    // ------------------- 11–14: Telegram, /ping, /help, siguientes -------------------

    public function test_telegram_failure_after_persisting_does_not_repeat_the_action_nor_the_ai(): void
    {
        $update = TelegramUpdate::create([
            'update_id' => 6001,
            'telegram_user_id' => '111',
            'source' => 'webhook',
            'payload' => $this->telegramUpdate(6001, 'Crea el pendiente Prueba de entrega'),
            'status' => 'pending',
            'attempts' => 0,
        ]);

        $openaiCalls = 0;
        $queue = [
            $this->toolCall('create_tasks', ['tasks' => [$this->newItem('Prueba de entrega')]]),
            $this->finalText('Creé el pendiente.'),
        ];

        $openai = Mockery::mock(OpenAIService::class)->makePartial();
        $openai->shouldReceive('respond')->andReturnUsing(function () use (&$queue, &$openaiCalls) {
            $openaiCalls++;

            return array_shift($queue) ?? $this->finalText('Fin.');
        });
        $this->app->instance(OpenAIService::class, $openai);

        Http::fake([
            'api.telegram.org/*' => Http::sequence()
                ->push(['ok' => false], 500)
                ->push($this->telegramOk(), 200),
        ]);

        $handler = app(TelegramMessageHandler::class);

        try {
            (new ProcessTelegramUpdate($update->id))->handle($handler);
            $this->fail('La falla de entrega debía relanzarse.');
        } catch (\Throwable $e) {
            // Esperado: el job se reintenta.
        }

        $this->assertSame(1, Task::where('title', 'Prueba de entrega')->count());
        $callsAfterFirst = $openaiCalls;

        (new ProcessTelegramUpdate($update->id))->handle($handler);

        $this->assertSame(1, Task::where('title', 'Prueba de entrega')->count());
        $this->assertSame($callsAfterFirst, $openaiCalls, 'El reintento no vuelve a gastar IA.');
        $this->assertSame('processed', $update->fresh()->status);
    }

    public function test_ping_and_help_are_served_after_an_ai_failure_and_later_messages_still_run(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response($this->telegramOk(), 200)]);

        $this->fakeAi([new OpenAIUnavailableException('caído')]);

        $handler = app(TelegramMessageHandler::class);

        $messages = [7001 => 'Crea algo urgente', 7002 => '/ping', 7003 => '/help'];

        foreach ($messages as $id => $text) {
            $update = TelegramUpdate::create([
                'update_id' => $id,
                'telegram_user_id' => '111',
                'source' => 'webhook',
                'payload' => $this->telegramUpdate($id, $text),
                'status' => 'pending',
                'attempts' => 0,
            ]);

            (new ProcessTelegramUpdate($update->id))->handle($handler);

            $this->assertSame('processed', $update->fresh()->status, "update {$id}");
        }

        Http::assertSentCount(3);
        Http::assertSent(fn($r) => str_contains($r->body(), 'DAY-AI-001'));
    }

    public function test_exhausted_attempts_notify_the_user_without_technical_detail(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response($this->telegramOk(), 200)]);

        $update = TelegramUpdate::create([
            'update_id' => 7010,
            'telegram_user_id' => '111',
            'source' => 'webhook',
            'payload' => $this->telegramUpdate(7010, 'hola'),
            'status' => 'pending',
            'attempts' => 3,
        ]);

        (new ProcessTelegramUpdate($update->id))->failed(new RuntimeException(
            "SQLSTATE[HY000] select * from users where password='x' token 123456:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghij"
        ));

        $this->assertSame('failed', $update->fresh()->status);

        Http::assertSent(function ($request) {
            $body = $request->body();

            return str_contains($body, 'DAY-')
                && !str_contains($body, 'select *')
                && !str_contains($body, 'ABCDEFGHIJKLMNOP')
                && !str_contains($body, 'SQLSTATE');
        });
    }

    // ----------------------- 5.: catálogo y sanitización -----------------------

    public function test_the_error_reporter_returns_stable_codes_and_hides_secrets(): void
    {
        $reporter = app(ErrorReporter::class);

        $report = $reporter->report(
            new OpenAIUnavailableException('falló con Bearer abc.def.ghi y sk-AAAABBBBCCCCDDDD')
        );

        $this->assertSame(ErrorCatalog::AI_UNAVAILABLE, $report['code']);
        $this->assertTrue($report['retryable']);
        $this->assertNotEmpty($report['ref']);

        $text = $reporter->format($report['code'], $report['ref'], [
            'state' => 'Estado.',
            'completed' => ['#1 uno'],
            'failed' => ['#2 dos: falló'],
            'pending' => ['resto'],
        ]);

        $this->assertStringContainsString('DAY-AI-001', $text);
        $this->assertStringContainsString($report['ref'], $text);
        $this->assertStringContainsString('#1 uno', $text);
        $this->assertStringNotContainsString('sk-AAAA', $text);
        $this->assertStringNotContainsString('Bearer', $text);

        foreach ([
            ErrorCatalog::AI_UNAVAILABLE, ErrorCatalog::AI_BUDGET, ErrorCatalog::AI_ROUNDS,
            ErrorCatalog::DB, ErrorCatalog::TELEGRAM, ErrorCatalog::DRIVE_DISCONNECTED,
            ErrorCatalog::DRIVE_SAVE, ErrorCatalog::OCR, ErrorCatalog::MEMORY,
            ErrorCatalog::QUEUE, ErrorCatalog::VALIDATION, ErrorCatalog::INTERNAL,
        ] as $code) {
            $entry = ErrorCatalog::get($code);
            $this->assertNotEmpty($entry['message'], $code);
            $this->assertNotEmpty($entry['action'], $code);
        }
    }

    // --------------------- 15: alertas sin duplicados ---------------------

    public function test_ai_budget_alert_is_sent_once_then_recovers_without_failing_the_monitor_ping(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response($this->telegramOk(), 200)]);

        $health = app(HealthService::class);

        // Se aísla la comprobación del presupuesto del resto de la salud.
        $only = function () use ($health) {
            $checks = array_values(array_filter(
                $health->run()['checks'],
                fn($c) => $c['name'] === 'presupuesto_ia'
            ));

            return ['status' => 'ok', 'checks' => $checks, 'generated_at' => now()->toIso8601String()];
        };

        config(['assistant.ai.daily_budget_usd' => 0.0]);

        $exhausted = $only();
        $this->assertSame(HealthService::WARN, $exhausted['checks'][0]['status']);
        $this->assertTrue($exhausted['checks'][0]['notify']);

        $this->assertTrue($health->alert($exhausted));
        $this->assertFalse($health->alert($only()), 'Cooldown: no se repite.');
        Http::assertSentCount(1);

        config(['assistant.ai.daily_budget_usd' => 0.50]);

        $this->assertTrue($health->alert($only()), 'Aviso de recuperación.');
        Http::assertSentCount(2);
        $this->assertFalse($health->alert($only()));
    }

    public function test_persistent_openai_failures_and_a_disconnected_drive_raise_notices(): void
    {
        \App\Models\AiUsageLog::insert(array_map(fn($i) => [
            'request_uuid' => "uuid-{$i}",
            'provider' => 'openai',
            'model' => 'm',
            'operation' => 'text',
            'status' => 'uncertain',
            'created_at' => now(),
            'updated_at' => now(),
        ], [1, 2, 3]));

        \App\Models\GoogleConnection::create([
            'user_id' => $this->user->id,
            'google_email' => 'prueba@example.test',
            'access_token' => 'token-ficticio',
            'refresh_token' => 'refresh-ficticio',
            'scope' => 'drive.file',
            'status' => 'revoked',
        ]);

        $result = app(HealthService::class)->run();
        $notices = array_column(array_filter($result['checks'], fn($c) => !empty($c['notify'])), 'name');

        $this->assertContains('openai', $notices);
        $this->assertContains('google_drive', $notices);
    }

    // --------------------- 16: aislamiento ---------------------

    public function test_bulk_update_cannot_touch_another_users_or_workspaces_tasks(): void
    {
        $other = $this->createAssistantUser('222');
        $foreign = app(TaskService::class)->createTask($other, 'termsa', 'Ajena')->id;

        $ids = $this->sixTasks();

        $this->fakeAi([
            $this->toolCall('update_tasks', [
                'task_ids' => [$ids[0], $foreign],
                'changes' => [['field' => 'priority', 'value' => 'high']],
            ]),
            $this->finalText('Ok.'),
        ]);

        $this->process('Sube prioridad', 5020);

        $this->assertSame('high', Task::find($ids[0])->priority);
        $this->assertNotSame('high', Task::find($foreign)->priority);
    }
}
