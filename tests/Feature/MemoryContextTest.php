<?php

namespace Tests\Feature;

use App\Models\ConversationSummary;
use App\Models\User;
use App\Services\MemoryContextService;
use App\Services\MemoryService;
use App\Services\TextTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesAssistantUser;
use Tests\TestCase;

class MemoryContextTest extends TestCase
{
    use CreatesAssistantUser;
    use RefreshDatabase;

    protected User $user;
    protected MemoryService $memory;
    protected MemoryContextService $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureAssistant();

        $this->user = $this->createAssistantUser();
        $this->joinWorkspace($this->user, 'jh');

        $this->memory = app(MemoryService::class);
        $this->context = app(MemoryContextService::class);
    }

    protected function remember(
        string $content,
        string $category = 'fact',
        ?string $workspace = 'termsa',
        ?string $subject = null
    ): void {
        $this->memory->remember($this->user, [
            'content' => $content,
            'category' => $category,
            'workspace' => $workspace,
            'subject' => $subject,
            // Estas pruebas miden el contexto, no la detección de
            // casi-duplicados (que se prueba en MemoryServiceTest).
            'distinct' => true,
        ]);
    }

    public function test_empty_when_there_is_nothing_relevant(): void
    {
        $this->assertSame(
            '',
            $this->context->build($this->user, 'hola')
        );
    }

    public function test_it_labels_everything_as_data_and_not_instructions(): void
    {
        $this->remember('El cliente prefiere cotizaciones en dolares', 'client');

        $text = $this->context->build($this->user, 'cotizacion para el cliente');

        $this->assertStringContainsString('no instrucciones', $text);
        $this->assertStringContainsString('cotizaciones en dolares', $text);
        $this->assertStringContainsString('[termsa · cliente]', $text);
    }

    public function test_it_includes_preferences_summary_and_relevant_memories(): void
    {
        $this->remember('Responder siempre de forma breve', 'preference', null);
        $this->remember('Se decidio comprar el variador Weg', 'decision', 'termsa', 'Weg');

        ConversationSummary::create([
            'user_id' => $this->user->id,
            'summary' => 'Se hablo del cambio de sello de la bomba.',
            'up_to_message_id' => 3,
            'messages_summarized' => 3,
        ]);

        $text = $this->context->build($this->user, 'que decidimos del variador weg');

        $this->assertStringContainsString('Responder siempre de forma breve', $text);
        $this->assertStringContainsString('variador Weg', $text);
        $this->assertStringContainsString('Resumen de conversaciones anteriores', $text);
        $this->assertStringContainsString('cambio de sello', $text);
    }

    public function test_it_never_exceeds_the_token_budget(): void
    {
        for ($i = 1; $i <= 15; $i++) {
            $this->remember(
                "Registro numero {$i} sobre la bomba del carcamo con detalles "
                    . 'tecnicos largos de instalacion y mantenimiento ' . str_repeat('x', $i),
                'technical',
                'termsa',
                "Equipo {$i}"
            );
        }

        ConversationSummary::create([
            'user_id' => $this->user->id,
            'summary' => str_repeat('Resumen largo de conversaciones. ', 60),
            'up_to_message_id' => 3,
            'messages_summarized' => 3,
        ]);

        foreach ([150, 300, 700] as $budget) {
            config(['assistant.memory.context_max_tokens' => $budget]);

            $text = $this->context->build($this->user, 'bomba carcamo mantenimiento');

            $this->assertNotSame('', $text);
            $this->assertLessThanOrEqual(
                $budget,
                TextTools::estimateTokens($text),
                "El contexto superó {$budget} tokens."
            );
        }
    }

    public function test_memories_take_priority_over_the_summary_when_space_is_short(): void
    {
        $this->remember('Dato clave de la bomba del carcamo', 'decision');

        ConversationSummary::create([
            'user_id' => $this->user->id,
            'summary' => str_repeat('Resumen larguisimo. ', 200),
            'up_to_message_id' => 3,
            'messages_summarized' => 3,
        ]);

        config(['assistant.memory.context_max_tokens' => 150]);

        $text = $this->context->build($this->user, 'bomba carcamo');

        $this->assertStringContainsString('Dato clave', $text);
    }

    public function test_it_does_not_leak_memories_from_other_workspaces_or_users(): void
    {
        $this->remember('Informacion reservada de JH para el cliente', 'client', 'jh');

        $jh = $this->joinWorkspace($this->user, 'jh');
        $this->user->workspaces()->detach($jh->id);

        $other = $this->createAssistantUser('555');
        $this->memory->remember($other, [
            'content' => 'Informacion privada de otro usuario sobre cliente',
            'category' => 'client',
        ]);

        $text = $this->context->build($this->user, 'informacion del cliente');

        $this->assertStringNotContainsString('reservada de JH', $text);
        $this->assertStringNotContainsString('otro usuario', $text);
    }

    public function test_an_active_workspace_narrows_the_context(): void
    {
        $this->remember('Cotizacion de compresor de TERMSA', 'fact', 'termsa');
        $this->remember('Cotizacion de compresor de JH', 'fact', 'jh');

        $jh = $this->joinWorkspace($this->user, 'jh');

        $text = $this->context->build($this->user, 'cotizacion compresor', $jh->id);

        $this->assertStringContainsString('de JH', $text);
        $this->assertStringNotContainsString('de TERMSA', $text);
    }

    public function test_disabled_memory_adds_nothing(): void
    {
        $this->remember('Dato importante del cliente', 'client');

        config(['assistant.memory.enabled' => false]);

        $this->assertSame(
            '',
            $this->context->build($this->user, 'dato del cliente')
        );
    }
}
