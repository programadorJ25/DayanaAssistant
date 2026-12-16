<?php

namespace Tests\Feature;

use App\Exceptions\AiBudgetExceededException;
use App\Jobs\SummarizeConversation;
use App\Models\ConversationMessage;
use App\Models\ConversationSummary;
use App\Models\User;
use App\Services\ConversationService;
use App\Services\ConversationSummaryService;
use App\Services\OpenAIService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\Concerns\CreatesAssistantUser;
use Tests\TestCase;

class ConversationSummaryTest extends TestCase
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
            'assistant.memory.enabled' => true,
            'assistant.memory.summary_enabled' => true,
            'assistant.memory.window_messages' => 4,
            'assistant.memory.summary_min_messages' => 3,
        ]);
    }

    protected function seedMessages(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            ConversationMessage::create([
                'user_id' => $this->user->id,
                'role' => $i % 2 === 1 ? 'user' : 'assistant',
                'content' => "Mensaje número {$i}",
                'telegram_update_id' => 1000 + $i,
            ]);
        }
    }

    protected function aiReturns(string $text, int $times = 1)
    {
        $openai = Mockery::mock(OpenAIService::class)->makePartial();

        $openai->shouldReceive('respond')
            ->times($times)
            ->andReturn(['output' => [[
                'type' => 'message',
                'content' => [[
                    'type' => 'output_text',
                    'text' => $text,
                ]],
            ]]]);

        $this->app->instance(OpenAIService::class, $openai);

        return $openai;
    }

    // ---------------- ventana configurable ----------------

    public function test_the_window_size_is_configurable(): void
    {
        $this->seedMessages(10);
        $conversation = app(ConversationService::class);

        $this->assertCount(4, $conversation->history($this->user));

        config(['assistant.memory.window_messages' => 7]);
        $this->assertCount(7, $conversation->history($this->user));

        // Compatibilidad: un límite explícito sigue mandando.
        $this->assertCount(2, $conversation->history($this->user, 2));
    }

    public function test_the_window_returns_the_newest_messages_in_order(): void
    {
        $this->seedMessages(6);

        $history = app(ConversationService::class)->history($this->user);

        $this->assertSame('Mensaje número 3', $history[0]['content']);
        $this->assertSame('Mensaje número 6', $history[3]['content']);
    }

    public function test_the_window_hours_exclude_old_messages(): void
    {
        $this->seedMessages(3);

        ConversationMessage::query()->update([
            'created_at' => now()->subHours(30),
        ]);

        $this->assertSame(
            [],
            app(ConversationService::class)->history($this->user)
        );

        config(['assistant.memory.window_hours' => 48]);

        $this->assertCount(
            3,
            app(ConversationService::class)->history($this->user)
        );
    }

    // ---------------- cuándo resumir ----------------

    public function test_it_only_summarizes_after_enough_messages_left_the_window(): void
    {
        $summaries = app(ConversationSummaryService::class);

        // 6 mensajes, ventana de 4: solo 2 fuera. Mínimo 3.
        $this->seedMessages(6);
        $this->assertSame(2, $summaries->pendingCount($this->user));
        $this->assertFalse($summaries->shouldSummarize($this->user));

        $this->seedMessagesFrom(7, 8);
        $this->assertTrue($summaries->shouldSummarize($this->user));
    }

    protected function seedMessagesFrom(int $from, int $to): void
    {
        for ($i = $from; $i <= $to; $i++) {
            ConversationMessage::create([
                'user_id' => $this->user->id,
                'role' => $i % 2 === 1 ? 'user' : 'assistant',
                'content' => "Mensaje número {$i}",
                'telegram_update_id' => 1000 + $i,
            ]);
        }
    }

    public function test_it_does_nothing_when_disabled(): void
    {
        $this->seedMessages(12);
        config(['assistant.memory.summary_enabled' => false]);

        $openai = Mockery::mock(OpenAIService::class)->makePartial();
        $openai->shouldNotReceive('respond');
        $this->app->instance(OpenAIService::class, $openai);

        $summaries = app(ConversationSummaryService::class);

        $this->assertFalse($summaries->shouldSummarize($this->user));
        $this->assertFalse($summaries->summarize($this->user));
        $this->assertNull($summaries->current($this->user));
    }

    // ---------------- resumir ----------------

    public function test_summarizing_stores_the_summary_and_the_cursor(): void
    {
        $this->seedMessages(10);
        $this->aiReturns('El usuario organizó pendientes de TERMSA.');

        $summaries = app(ConversationSummaryService::class);

        $this->assertTrue($summaries->summarize($this->user));

        $row = ConversationSummary::firstOrFail();
        $lastOutside = ConversationMessage::orderBy('id')
            ->skip(5)->first();

        // 10 mensajes, ventana de 4: se resumieron los 6 primeros.
        $this->assertSame(6, $row->messages_summarized);
        $this->assertSame($lastOutside->id, $row->up_to_message_id);
        $this->assertSame(
            'El usuario organizó pendientes de TERMSA.',
            $summaries->current($this->user)
        );
    }

    public function test_running_twice_does_not_call_the_ai_again(): void
    {
        $this->seedMessages(10);
        $this->aiReturns('Resumen único.', 1);

        $summaries = app(ConversationSummaryService::class);

        $this->assertTrue($summaries->summarize($this->user));
        // Ya no quedan mensajes fuera de la ventana sin resumir.
        $this->assertFalse($summaries->summarize($this->user));
        $this->assertSame(1, ConversationSummary::count());
    }

    public function test_the_previous_summary_is_sent_to_be_merged(): void
    {
        $this->seedMessages(10);

        ConversationSummary::create([
            'user_id' => $this->user->id,
            'summary' => 'Resumen previo X',
            'up_to_message_id' => 0,
            'messages_summarized' => 0,
        ]);

        $openai = Mockery::mock(OpenAIService::class)->makePartial();
        $openai->shouldReceive('respond')
            ->once()
            ->with(
                Mockery::on(fn($input) =>
                    str_contains($input[0]['content'], 'Resumen previo X')
                    && str_contains($input[0]['content'], 'Mensaje número 1')
                    && !str_contains($input[0]['content'], 'Mensaje número 9')),
                Mockery::type('string'),
                []
            )
            ->andReturn(['output' => [[
                'type' => 'message',
                'content' => [[
                    'type' => 'output_text',
                    'text' => 'Resumen fusionado',
                ]],
            ]]]);
        $this->app->instance(OpenAIService::class, $openai);

        $this->assertTrue(
            app(ConversationSummaryService::class)->summarize($this->user)
        );
    }

    public function test_one_call_processes_only_a_bounded_chunk(): void
    {
        $this->seedMessages(30);
        config(['assistant.memory.summary_chunk_chars' => 500]);

        $this->aiReturns('Resumen parcial');

        $summaries = app(ConversationSummaryService::class);
        $before = $summaries->pendingCount($this->user);

        $this->assertSame(26, $before);
        $this->assertTrue($summaries->summarize($this->user));

        $row = ConversationSummary::firstOrFail();

        // Se avanzó, pero quedan mensajes para la siguiente corrida.
        $this->assertGreaterThan(0, $row->messages_summarized);
        $this->assertLessThan(26, $row->messages_summarized);
        $this->assertSame(
            26 - $row->messages_summarized,
            $summaries->pendingCount($this->user)
        );
    }

    public function test_a_summary_with_secrets_is_discarded_but_not_retried_forever(): void
    {
        $this->seedMessages(10);

        ConversationSummary::create([
            'user_id' => $this->user->id,
            'summary' => 'Resumen limpio anterior',
            'up_to_message_id' => 0,
            'messages_summarized' => 0,
        ]);

        $this->aiReturns('La contraseña del PLC es 1234.');

        $summaries = app(ConversationSummaryService::class);

        $this->assertTrue($summaries->summarize($this->user));
        $this->assertSame(
            'Resumen limpio anterior',
            $summaries->current($this->user)
        );
        $this->assertGreaterThan(
            0,
            ConversationSummary::firstOrFail()->up_to_message_id
        );
    }

    public function test_the_summary_is_trimmed_to_the_configured_size(): void
    {
        $this->seedMessages(10);
        config(['assistant.memory.summary_max_chars' => 200]);

        $this->aiReturns(str_repeat('texto largo ', 100));

        $summaries = app(ConversationSummaryService::class);
        $summaries->summarize($this->user);

        $this->assertLessThanOrEqual(
            200,
            mb_strlen($summaries->current($this->user))
        );
    }

    // ---------------- job y fallos ----------------

    public function test_the_job_never_fails_when_the_ai_is_unavailable(): void
    {
        $this->seedMessages(10);

        foreach ([
            new AiBudgetExceededException('sin presupuesto'),
            new RuntimeException('OpenAI caído'),
        ] as $error) {
            $openai = Mockery::mock(OpenAIService::class)->makePartial();
            $openai->shouldReceive('respond')->andThrow($error);
            $this->app->instance(OpenAIService::class, $openai);

            (new SummarizeConversation($this->user->id))
                ->handle(app(ConversationSummaryService::class));
        }

        $this->assertSame(0, ConversationSummary::count());
    }

    public function test_it_is_queued_once_when_needed(): void
    {
        Queue::fake();

        $summaries = app(ConversationSummaryService::class);

        $this->seedMessages(2);
        $this->assertFalse($summaries->dispatchIfNeeded($this->user));
        Queue::assertNothingPushed();

        $this->seedMessagesFrom(3, 10);
        $this->assertTrue($summaries->dispatchIfNeeded($this->user));
        // El enfriamiento evita encolar uno por cada mensaje.
        $this->assertFalse($summaries->dispatchIfNeeded($this->user));

        Queue::assertPushed(SummarizeConversation::class, 1);
    }

    public function test_clearing_the_conversation_also_clears_the_summary(): void
    {
        ConversationSummary::create([
            'user_id' => $this->user->id,
            'summary' => 'Algo',
            'up_to_message_id' => 5,
            'messages_summarized' => 5,
        ]);

        $this->seedMessages(3);

        app(ConversationService::class)->clear($this->user);

        $this->assertSame(0, ConversationMessage::count());
        $this->assertSame(0, ConversationSummary::count());
    }
}
