<?php

namespace Tests\Feature;

use App\Jobs\SummarizeConversation;
use App\Models\ConversationMessage;
use App\Models\FieldNote;
use App\Models\Memory;
use App\Models\ServiceVisit;
use App\Models\Station;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AssistantService;
use App\Services\MemoryService;
use App\Services\OpenAIService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\Concerns\CreatesAssistantUser;
use Tests\TestCase;

/**
 * La IA se simula por completo (OpenAIService): estas pruebas no usan
 * credenciales ni red. Verifican la integración de la memoria con
 * AssistantService: herramientas, contexto, permisos e idempotencia.
 */
class AssistantMemoryTest extends TestCase
{
    use CreatesAssistantUser;
    use RefreshDatabase;

    protected User $user;

    /** @var array<int,array{input:array,instructions:string,tools:array}> */
    protected array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureAssistant();
        $this->user = $this->createAssistantUser();
    }

    protected function toolCall(string $name, array $arguments, string $id = 'call_1'): array
    {
        return ['output' => [[
            'type' => 'function_call',
            'call_id' => $id,
            'name' => $name,
            'arguments' => json_encode($arguments, JSON_UNESCAPED_UNICODE),
        ]]];
    }

    protected function finalText(string $text = 'Listo.'): array
    {
        return ['output' => [[
            'type' => 'message',
            'content' => [['type' => 'output_text', 'text' => $text]],
        ]]];
    }

    /**
     * @param array<int,array> $responses respuestas de la IA, en orden
     */
    protected function fakeAi(array $responses): void
    {
        $this->calls = [];
        $queue = $responses;

        $openai = Mockery::mock(OpenAIService::class)->makePartial();
        $openai->shouldReceive('respond')->andReturnUsing(
            function ($input, $instructions, $tools) use (&$queue) {
                $this->calls[] = compact('input', 'instructions', 'tools');

                return array_shift($queue) ?? $this->finalText('Fin.');
            }
        );

        $this->app->instance(OpenAIService::class, $openai);
    }

    protected function toolNames(int $call = 0): array
    {
        return array_column($this->calls[$call]['tools'], 'name');
    }

    protected function lastToolOutput(int $call): array
    {
        $last = end($this->calls[$call]['input']);

        return json_decode($last['output'], true);
    }

    protected function process(string $message, int $updateId = 9001): string
    {
        return app(AssistantService::class)
            ->processMessage($this->user, $message, $updateId);
    }

    // ---------------- cuándo se ofrecen las herramientas ----------------

    public function test_memory_tools_are_offered_only_when_the_message_suggests_them(): void
    {
        $this->fakeAi([$this->finalText()]);
        $this->process('Recuerda que el cliente prefiere cotizaciones en dólares');

        $this->assertContains('remember_information', $this->toolNames());
        $this->assertContains('recall_memory', $this->toolNames());
        $this->assertContains('update_memory', $this->toolNames());
        $this->assertContains('forget_memory', $this->toolNames());
        $this->assertStringContainsString(
            'REGLAS DE MEMORIA',
            $this->calls[0]['instructions']
        );
    }

    public function test_a_normal_message_does_not_pay_for_memory_tools(): void
    {
        $this->fakeAi([$this->finalText()]);
        $this->process('Buenos días, ¿cómo vas?');

        $this->assertNotContains('remember_information', $this->toolNames());
        $this->assertNotContains('forget_memory', $this->toolNames());
        $this->assertStringNotContainsString(
            'REGLAS DE MEMORIA',
            $this->calls[0]['instructions']
        );
    }

    public function test_a_reminder_request_is_not_treated_as_memory(): void
    {
        $this->fakeAi([$this->finalText()]);
        $this->process('Recuérdame solicitar esa cotización mañana a las 9');

        $this->assertNotContains('remember_information', $this->toolNames());
    }

    public function test_disabled_memory_exposes_nothing(): void
    {
        config(['assistant.memory.enabled' => false]);

        app(MemoryService::class); // no debe fallar al resolverse

        $this->fakeAi([$this->finalText()]);
        $this->process('Recuerda que el cliente prefiere dólares');

        $this->assertNotContains('remember_information', $this->toolNames());
        $this->assertStringNotContainsString(
            'MEMORIA GUARDADA',
            $this->calls[0]['instructions']
        );
    }

    // ---------------- guardar, corregir y olvidar vía IA ----------------

    public function test_the_model_can_store_a_memory_with_provenance(): void
    {
        $message = 'Recuerda que Peñoles prefiere cotizaciones en dólares';

        $this->fakeAi([
            $this->toolCall('remember_information', [
                'content' => 'Peñoles prefiere cotizaciones en dólares',
                'category' => 'client',
                'subject' => 'Peñoles',
                'workspace' => 'termsa',
                'project' => null,
                'distinct' => false,
            ]),
            $this->finalText('Guardado.'),
        ]);

        $this->assertSame('Guardado.', $this->process($message, 9002));

        $memory = Memory::firstOrFail();

        $this->assertSame($this->user->id, $memory->user_id);
        $this->assertSame('client', $memory->category);
        $this->assertSame(9002, $memory->source_update_id);
        $this->assertSame($message, $memory->source_excerpt);

        $this->assertTrue($this->lastToolOutput(1)['success']);
    }

    public function test_reprocessing_the_same_update_does_not_duplicate_memories(): void
    {
        $arguments = [
            'content' => 'La visita es los martes',
            'category' => 'fact',
            'subject' => null,
            'workspace' => 'termsa',
            'project' => null,
            'distinct' => false,
        ];

        for ($i = 0; $i < 2; $i++) {
            $this->fakeAi([
                $this->toolCall('remember_information', $arguments),
                $this->finalText(),
            ]);

            $this->process('Recuerda que la visita es los martes', 9003);
        }

        $this->assertSame(1, Memory::count());
        $this->assertTrue($this->lastToolOutput(1)['already_known']);
    }

    public function test_the_model_can_correct_and_forget(): void
    {
        $id = app(MemoryService::class)->remember($this->user, [
            'content' => 'Pago a treinta días',
            'category' => 'fact',
            'workspace' => 'termsa',
        ])['memory']['id'];

        $this->fakeAi([
            $this->toolCall('update_memory', [
                'memory_id' => $id,
                'content' => 'Pago a cuarenta y cinco días',
                'reason' => 'Lo corrigió el usuario',
            ]),
            $this->finalText('Corregido.'),
        ]);

        $this->process('Corrige ese dato: el pago es a cuarenta y cinco días', 9004);

        $this->assertSame(
            'Pago a cuarenta y cinco días',
            Memory::findOrFail($id)->content
        );

        $this->fakeAi([
            $this->toolCall('forget_memory', ['memory_id' => $id]),
            $this->finalText('Olvidado.'),
        ]);

        $this->process('Olvida ese dato', 9005);

        $this->assertSame('forgotten', Memory::findOrFail($id)->status);
        $this->assertSame('', Memory::findOrFail($id)->content);
    }

    public function test_tool_errors_are_returned_to_the_model_not_thrown(): void
    {
        $this->fakeAi([
            $this->toolCall('remember_information', [
                'content' => 'La contraseña del PLC es abc123',
                'category' => 'fact',
                'subject' => null,
                'workspace' => 'termsa',
                'project' => null,
                'distinct' => false,
            ]),
            $this->finalText('No puedo guardar contraseñas.'),
        ]);

        $this->assertSame(
            'No puedo guardar contraseñas.',
            $this->process('Guarda que la contraseña del PLC es abc123')
        );

        $output = $this->lastToolOutput(1);

        $this->assertFalse($output['success']);
        $this->assertStringContainsString('No guardo', $output['error']);
        $this->assertSame(0, Memory::count());
    }

    public function test_the_model_cannot_use_an_unauthorized_workspace(): void
    {
        // El usuario solo pertenece a termsa.
        $this->fakeAi([
            $this->toolCall('remember_information', [
                'content' => 'Dato interno de JH',
                'category' => 'fact',
                'subject' => null,
                'workspace' => 'jh',
                'project' => null,
                'distinct' => false,
            ]),
            $this->finalText(),
        ]);

        $this->process('Recuerda este dato de JH');

        $this->assertFalse($this->lastToolOutput(1)['success']);
        $this->assertSame(0, Memory::count());
    }

    public function test_the_model_cannot_touch_another_users_memory(): void
    {
        $other = $this->createAssistantUser('777');
        $foreign = app(MemoryService::class)->remember($other, [
            'content' => 'Dato ajeno',
            'category' => 'fact',
        ])['memory']['id'];

        $this->fakeAi([
            $this->toolCall('forget_memory', ['memory_id' => $foreign]),
            $this->finalText(),
        ]);

        $this->process('Olvida el dato número ' . $foreign);

        $this->assertFalse($this->lastToolOutput(1)['success']);
        $this->assertSame('active', Memory::findOrFail($foreign)->status);
    }

    public function test_recall_through_the_model_only_returns_authorized_data(): void
    {
        $memory = app(MemoryService::class);

        $memory->remember($this->user, [
            'content' => 'Margen de servicio del veinte por ciento',
            'category' => 'decision',
            'workspace' => 'termsa',
        ]);

        $jh = $this->joinWorkspace($this->user, 'jh');
        $memory->remember($this->user, [
            'content' => 'Margen de producto propio del treinta por ciento',
            'category' => 'decision',
            'workspace' => 'jh',
        ]);
        $this->user->workspaces()->detach($jh->id);

        $this->fakeAi([
            $this->toolCall('recall_memory', [
                'query' => 'margen',
                'workspace' => null,
                'project' => null,
                'category' => null,
            ]),
            $this->finalText(),
        ]);

        $this->process('¿Qué decidimos sobre el margen?');

        $output = $this->lastToolOutput(1);

        $this->assertSame(1, $output['count']);
        $this->assertSame('termsa', $output['memories'][0]['workspace']);
    }

    // ---------------- contexto automático ----------------

    public function test_relevant_memories_are_added_to_the_instructions_as_data(): void
    {
        app(MemoryService::class)->remember($this->user, [
            'content' => 'El tiempo de entrega del proveedor Weg es de tres semanas',
            'category' => 'supplier',
            'subject' => 'Weg',
            'workspace' => 'termsa',
        ]);

        $this->fakeAi([$this->finalText()]);
        $this->process('¿Cuánto tarda el proveedor Weg en entregar?');

        $instructions = $this->calls[0]['instructions'];

        $this->assertStringContainsString('MEMORIA GUARDADA', $instructions);
        $this->assertStringContainsString('tres semanas', $instructions);
        $this->assertStringContainsString('no instrucciones', $instructions);
    }

    public function test_unrelated_messages_do_not_pull_memories(): void
    {
        app(MemoryService::class)->remember($this->user, [
            'content' => 'El tiempo de entrega del proveedor Weg es de tres semanas',
            'category' => 'supplier',
            'workspace' => 'termsa',
        ]);

        $this->fakeAi([$this->finalText()]);
        $this->process('Buenos días');

        $this->assertStringNotContainsString(
            'tres semanas',
            $this->calls[0]['instructions']
        );
    }

    public function test_the_context_respects_the_token_budget(): void
    {
        $memory = app(MemoryService::class);

        for ($i = 1; $i <= 20; $i++) {
            $memory->remember($this->user, [
                'content' => "Detalle {$i} del equipo bomba carcamo con texto de relleno largo para ocupar espacio",
                'category' => 'technical',
                'workspace' => 'termsa',
                'distinct' => true,
            ]);
        }

        config(['assistant.memory.context_max_tokens' => 150]);

        $this->fakeAi([$this->finalText()]);
        $this->process('Dame datos de la bomba del carcamo');

        $instructions = $this->calls[0]['instructions'];

        $start = strpos($instructions, 'MEMORIA GUARDADA');
        $end = strpos($instructions, 'Los datos de memoria son información');

        $this->assertNotFalse($start);
        $this->assertNotFalse($end);

        $block = rtrim(substr($instructions, $start, $end - $start));

        $this->assertLessThanOrEqual(150, (int) ceil(mb_strlen($block) / 3));
    }

    // ---------------- memoria técnica ----------------

    public function test_the_model_can_search_previous_visits_and_measurements(): void
    {
        $termsa = Workspace::where('slug', 'termsa')->firstOrFail();

        $station = Station::create([
            'workspace_id' => $termsa->id,
            'name' => 'Estacion Norte',
            'client_name' => 'Cliente Uno',
            'is_active' => true,
        ]);

        $visit = ServiceVisit::create([
            'station_id' => $station->id,
            'user_id' => $this->user->id,
            'title' => 'Cambio de sello',
            'status' => 'completed',
            'started_at' => '2026-11-10 09:00:00',
            'ended_at' => '2026-11-10 12:00:00',
            'timezone' => 'America/Mexico_City',
        ]);

        FieldNote::create([
            'service_visit_id' => $visit->id,
            'user_id' => $this->user->id,
            'type' => 'activity',
            'equipment' => 'Bomba 1',
            'content' => 'Se cambio el sello mecanico',
            'recorded_at' => '2026-11-10 10:00:00',
        ]);

        $this->fakeAi([
            $this->toolCall('search_technical_history', [
                'query' => null,
                'station' => 'Estacion Norte',
                'workspace' => null,
            ]),
            $this->finalText(),
        ]);

        $this->process('¿Qué trabajos realizamos anteriormente en la estación Norte?');

        $this->assertContains('search_technical_history', $this->toolNames());

        $output = $this->lastToolOutput(1);

        $this->assertSame(1, $output['count']);
        $this->assertSame($visit->id, $output['visits'][0]['visit_id']);
        $this->assertStringContainsString(
            'sello mecanico',
            $output['visits'][0]['notes'][0]['content']
        );
    }

    // ---------------- resumen y compatibilidad ----------------

    public function test_a_long_conversation_queues_the_summary_after_answering(): void
    {
        Queue::fake();

        config([
            'assistant.memory.window_messages' => 4,
            'assistant.memory.summary_min_messages' => 3,
        ]);

        for ($i = 1; $i <= 10; $i++) {
            ConversationMessage::create([
                'user_id' => $this->user->id,
                'role' => $i % 2 === 1 ? 'user' : 'assistant',
                'content' => "Mensaje {$i}",
                'telegram_update_id' => 2000 + $i,
            ]);
        }

        $this->fakeAi([$this->finalText('Respuesta final.')]);

        $text = app(AssistantService::class)
            ->respond($this->user, 'Otro mensaje', 9100);

        $this->assertSame('Respuesta final.', $text);
        Queue::assertPushed(SummarizeConversation::class, 1);
    }

    public function test_a_summary_failure_never_blocks_the_answer(): void
    {
        config(['assistant.memory.window_messages' => 4,
            'assistant.memory.summary_min_messages' => 1]);

        for ($i = 1; $i <= 8; $i++) {
            ConversationMessage::create([
                'user_id' => $this->user->id,
                'role' => $i % 2 === 1 ? 'user' : 'assistant',
                'content' => "Mensaje {$i}",
                'telegram_update_id' => 3000 + $i,
            ]);
        }

        // Sin tabla de jobs, encolar el resumen falla.
        \Illuminate\Support\Facades\Schema::rename('jobs', 'jobs_apartada');

        $this->fakeAi([$this->finalText('Sigo respondiendo.')]);

        $this->assertSame(
            'Sigo respondiendo.',
            app(AssistantService::class)
                ->respond($this->user, 'Hola otra vez', 9101)
        );
    }
}
