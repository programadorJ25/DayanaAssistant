<?php

namespace Tests\Feature;

use App\Jobs\SummarizeConversation;
use App\Models\AiUsageLog;
use App\Models\ConversationMessage;
use App\Models\ConversationSummary;
use App\Models\Project;
use App\Models\User;
use App\Services\ConversationSummaryService;
use App\Services\MemoryContextService;
use App\Services\MemoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesAssistantUser;
use Tests\TestCase;

/**
 * Cierre técnico de la etapa 2: worker, presupuesto, olvido real y
 * aislamiento. Usa el OpenAIService real con HTTP simulado.
 */
class MemoryClosureTest extends TestCase
{
    use CreatesAssistantUser;
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureAssistant();
        $this->user = $this->createAssistantUser();

        config([
            'services.openai.model' => 'gpt-5-mini',
            'assistant.memory.enabled' => true,
            'assistant.memory.summary_enabled' => true,
            'assistant.memory.window_messages' => 4,
            'assistant.memory.summary_min_messages' => 3,
        ]);
    }

    protected function seedMessages(User $user, int $count, int $base = 1000): void
    {
        for ($i = 1; $i <= $count; $i++) {
            ConversationMessage::create([
                'user_id' => $user->id,
                'role' => $i % 2 === 1 ? 'user' : 'assistant',
                'content' => "Mensaje {$i} de {$user->id}",
                'telegram_update_id' => $base + $i,
            ]);
        }
    }

    protected function fakeOpenAi(string $summary = 'Resumen de prueba.'): void
    {
        Http::fake([
            'api.openai.com/v1/responses/input_tokens' =>
                Http::response(['input_tokens' => 200], 200),
            'api.openai.com/v1/responses' => Http::response([
                'model' => 'gpt-5-mini',
                'output' => [[
                    'type' => 'message',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => $summary,
                    ]],
                ]],
                'usage' => [
                    'input_tokens' => 200,
                    'output_tokens' => 50,
                ],
            ], 200),
        ]);
    }

    protected function openAiRequests(): int
    {
        return Http::recorded(fn($request) =>
            str_contains($request->url(), 'api.openai.com'))->count();
    }

    // ---------------- 1. El job tiene quién lo consuma ----------------

    public function test_the_summary_job_uses_a_queue_the_worker_consumes(): void
    {
        $job = new SummarizeConversation($this->user->id);

        $this->assertSame('database', $job->connection);
        $this->assertSame('default', $job->queue);

        $conf = file_get_contents(base_path('deploy/supervisor/dayana.conf'));

        preg_match('/queue:work\s+(\S+)\s+--queue=(\S+)/', $conf, $match);

        $this->assertSame('database', $match[1] ?? null);
        $this->assertContains(
            $job->queue,
            explode(',', $match[2] ?? ''),
            'El worker de Supervisor no consume la cola del resumen.'
        );

        // Y el job termina antes de que la cola lo reclame de nuevo.
        $this->assertLessThan(
            (int) config('queue.connections.database.retry_after'),
            $job->timeout
        );
    }

    // ---------------- 2. Presupuesto de IA ----------------

    public function test_the_summary_respects_the_exhausted_budget(): void
    {
        $this->fakeOpenAi();
        $this->seedMessages($this->user, 10);

        AiUsageLog::create([
            'request_uuid' => (string) Str::uuid(),
            'model' => 'gpt-5-mini',
            'operation' => 'text',
            'status' => 'completed',
            'estimated_cost_usd' => 0.50,
        ]);

        (new SummarizeConversation($this->user->id))
            ->handle(app(ConversationSummaryService::class));

        $this->assertSame(0, $this->openAiRequests());
        $this->assertSame(0, ConversationSummary::count());
    }

    public function test_the_summary_respects_the_monthly_budget(): void
    {
        $this->fakeOpenAi();
        $this->seedMessages($this->user, 10);

        config(['assistant.ai.monthly_budget_usd' => 0.01]);

        AiUsageLog::create([
            'request_uuid' => (string) Str::uuid(),
            'model' => 'gpt-5-mini',
            'operation' => 'text',
            'status' => 'completed',
            'estimated_cost_usd' => 0.02,
        ]);

        (new SummarizeConversation($this->user->id))
            ->handle(app(ConversationSummaryService::class));

        $this->assertSame(0, $this->openAiRequests());
    }

    public function test_a_summary_call_is_recorded_in_the_usage_log(): void
    {
        $this->fakeOpenAi('El cliente prefiere reportes cortos.');
        $this->seedMessages($this->user, 10);

        $this->assertTrue(
            app(ConversationSummaryService::class)->summarize($this->user)
        );

        $log = AiUsageLog::firstOrFail();

        $this->assertSame('completed', $log->status);
        $this->assertSame(
            'El cliente prefiere reportes cortos.',
            ConversationSummary::firstOrFail()->summary
        );
    }

    // ---------------- 3. Lo olvidado no reaparece ----------------

    protected function rememberFromMessage(int $updateId, string $content): int
    {
        return app(MemoryService::class)->remember($this->user, [
            'content' => $content,
            'category' => 'decision',
            'workspace' => 'termsa',
        ], $updateId, "Recuerda que {$content}")['memory']['id'];
    }

    public function test_forgetting_clears_the_summary_that_absorbed_it(): void
    {
        $this->seedMessages($this->user, 6);
        $secretFact = 'El descuento especial para Peñoles es del quince por ciento';

        $message = ConversationMessage::where('telegram_update_id', 1002)
            ->firstOrFail();
        $message->update(['content' => "Recuerda que {$secretFact}"]);

        $id = $this->rememberFromMessage(1002, $secretFact);

        ConversationSummary::create([
            'user_id' => $this->user->id,
            'summary' => 'Se acordó un descuento especial para Peñoles del quince por ciento.',
            'up_to_message_id' => $message->id + 2,
            'messages_summarized' => 4,
            'summarized_at' => now(),
        ]);

        app(MemoryService::class)->forget($this->user, $id, 1900);

        $this->assertNull(
            app(ConversationSummaryService::class)->current($this->user)
        );

        // El mensaje original ya no conserva el dato.
        $this->assertSame(
            '[eliminado por el usuario]',
            $message->fresh()->content
        );

        // El cursor se conserva: no se vuelve a resumir lo anterior.
        $this->assertSame(
            $message->id + 2,
            ConversationSummary::firstOrFail()->up_to_message_id
        );

        // Y el contexto automático tampoco lo trae.
        $context = app(MemoryContextService::class)
            ->build($this->user, 'descuento Peñoles', null);

        $this->assertStringNotContainsString('quince', $context);
    }

    public function test_forgetting_keeps_an_unrelated_summary(): void
    {
        $this->seedMessages($this->user, 6);
        $message = ConversationMessage::where('telegram_update_id', 1002)
            ->firstOrFail();

        $id = $this->rememberFromMessage(
            1002,
            'La cotización de bombas sumergibles vence en enero'
        );

        ConversationSummary::create([
            'user_id' => $this->user->id,
            'summary' => 'Se platicó sobre rutas de visita y viáticos.',
            'up_to_message_id' => $message->id - 1,
            'messages_summarized' => 2,
            'summarized_at' => now(),
        ]);

        app(MemoryService::class)->forget($this->user, $id, 1901);

        $this->assertSame(
            'Se platicó sobre rutas de visita y viáticos.',
            app(ConversationSummaryService::class)->current($this->user)
        );
    }

    public function test_a_forgotten_fact_is_not_resurrected_by_the_next_summary(): void
    {
        $this->seedMessages($this->user, 10);
        $message = ConversationMessage::where('telegram_update_id', 1002)
            ->firstOrFail();
        $message->update(['content' => 'Recuerda que la clave interna del tablero es verde']);

        $id = $this->rememberFromMessage(1002, 'La clave interna del tablero es verde');

        app(MemoryService::class)->forget($this->user, $id, 1902);

        $this->fakeOpenAi('Resumen sin el dato.');

        app(ConversationSummaryService::class)->summarize($this->user);

        // Lo que se envió a resumir ya no contiene el mensaje original.
        Http::assertSent(function ($request) {
            if (!str_ends_with($request->url(), '/v1/responses')) {
                return false;
            }

            return !str_contains(json_encode($request->data()), 'clave interna');
        });
    }

    public function test_a_forgotten_memory_never_appears_in_recall_or_context(): void
    {
        $memory = app(MemoryService::class);
        $id = $this->rememberFromMessage(1500, 'El horario de la planta es temporal');

        $memory->forget($this->user, $id, 1903);

        $this->assertSame(0, $memory->recall($this->user, ['query' => 'planta'])['count']);

        $context = app(MemoryContextService::class)
            ->build($this->user, 'horario planta temporal', null);

        $this->assertStringNotContainsString('temporal', $context);
    }

    // ---------------- 4. Aislamiento ----------------

    public function test_projects_are_isolated_inside_a_workspace(): void
    {
        $termsa = \App\Models\Workspace::where('slug', 'termsa')->firstOrFail();

        Project::create(['workspace_id' => $termsa->id, 'name' => 'Cárcamo Norte']);
        Project::create(['workspace_id' => $termsa->id, 'name' => 'Cárcamo Sur']);

        $memory = app(MemoryService::class);

        $memory->remember($this->user, [
            'content' => 'El norte usa variador de frecuencia',
            'category' => 'technical',
            'workspace' => 'termsa',
            'project' => 'Cárcamo Norte',
        ]);

        $memory->remember($this->user, [
            'content' => 'El sur usa arrancador suave',
            'category' => 'technical',
            'workspace' => 'termsa',
            'project' => 'Cárcamo Sur',
        ]);

        $north = $memory->recall($this->user, [
            'query' => 'usa',
            'project' => 'Cárcamo Norte',
        ]);

        $this->assertSame(1, $north['count']);
        $this->assertSame('Cárcamo Norte', $north['memories'][0]['project']);
        $this->assertStringContainsString('variador', $north['memories'][0]['content']);
    }

    public function test_summaries_and_context_are_isolated_between_users(): void
    {
        $other = $this->createAssistantUser('777');

        $this->seedMessages($this->user, 8, 1000);
        $this->seedMessages($other, 8, 5000);

        ConversationSummary::create([
            'user_id' => $other->id,
            'summary' => 'Resumen privado del otro usuario.',
            'up_to_message_id' => 1,
            'messages_summarized' => 1,
            'summarized_at' => now(),
        ]);

        $this->assertNull(
            app(ConversationSummaryService::class)->current($this->user)
        );

        app(MemoryService::class)->remember($other, [
            'content' => 'Dato exclusivo del otro usuario sobre bombas',
            'category' => 'fact',
            'workspace' => 'termsa',
        ]);

        $context = app(MemoryContextService::class)
            ->build($this->user, 'datos de bombas', null);

        $this->assertStringNotContainsString('otro usuario', $context);

        // El resumen de un usuario solo recibe sus propios mensajes.
        $this->fakeOpenAi();
        app(ConversationSummaryService::class)->summarize($this->user);

        Http::assertSent(function ($request) use ($other) {
            if (!str_ends_with($request->url(), '/v1/responses')) {
                return false;
            }

            return !str_contains(
                json_encode($request->data(), JSON_UNESCAPED_UNICODE),
                "de {$other->id}"
            );
        });
    }
}
