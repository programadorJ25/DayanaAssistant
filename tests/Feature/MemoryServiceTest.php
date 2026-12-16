<?php

namespace Tests\Feature;

use App\Models\Memory;
use App\Models\MemoryEvent;
use App\Models\Project;
use App\Models\User;
use App\Services\MemoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Concerns\CreatesAssistantUser;
use Tests\TestCase;

class MemoryServiceTest extends TestCase
{
    use CreatesAssistantUser;
    use RefreshDatabase;

    protected MemoryService $memory;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureAssistant();

        $this->user = $this->createAssistantUser();
        $this->joinWorkspace($this->user, 'jh');
        $this->joinWorkspace($this->user, 'personal');

        $this->memory = app(MemoryService::class);
    }

    protected function remember(array $data, ?int $updateId = null)
    {
        return $this->memory->remember(
            $this->user,
            $data + [
                'category' => 'fact',
                'subject' => null,
                'workspace' => 'termsa',
                'project' => null,
            ],
            $updateId,
            'mensaje original del usuario'
        );
    }

    // ---------------- guardar, procedencia, duplicados ----------------

    public function test_remember_stores_the_fact_with_provenance(): void
    {
        $result = $this->remember([
            'content' => 'El cliente Peñoles prefiere cotizaciones en dólares.',
            'category' => 'client',
            'subject' => 'Peñoles',
        ], 4100);

        $this->assertTrue($result['success']);
        $this->assertTrue($result['created']);

        $memory = Memory::firstOrFail();

        $this->assertSame($this->user->id, $memory->user_id);
        $this->assertSame('client', $memory->category);
        $this->assertSame(4100, $memory->source_update_id);
        $this->assertSame(
            'mensaje original del usuario',
            $memory->source_excerpt
        );
        $this->assertSame(1, $memory->version);
        $this->assertSame('active', $memory->status);

        $event = MemoryEvent::firstOrFail();
        $this->assertSame('created', $event->action);
    }

    public function test_remembering_the_same_thing_twice_keeps_one_row(): void
    {
        $data = ['content' => 'La visita a la estación Norte es los martes.'];

        $first = $this->remember($data, 4101);
        $second = $this->remember($data, 4101);

        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertTrue($second['already_known']);
        $this->assertSame(1, Memory::count());
        $this->assertSame(1, MemoryEvent::count());
    }

    public function test_equivalent_text_with_accents_and_case_is_a_duplicate(): void
    {
        $this->remember(['content' => 'Proveedor Weg: entrega en 3 semanas']);
        $second = $this->remember([
            'content' => 'PROVEEDOR WEG - entrega en 3 semanas.',
        ]);

        $this->assertTrue($second['already_known']);
        $this->assertSame(1, Memory::count());
    }

    public function test_a_nearly_identical_memory_is_reported_not_duplicated(): void
    {
        $this->remember([
            'content' => 'El cliente prefiere recibir cotizaciones en dólares',
        ]);

        $second = $this->remember([
            'content' => 'El cliente prefiere recibir las cotizaciones en dolares',
        ]);

        $this->assertFalse($second['success']);
        $this->assertTrue($second['similar_exists']);
        $this->assertSame(1, Memory::count());

        $forced = $this->remember([
            'content' => 'El cliente prefiere recibir las cotizaciones en dolares',
            'distinct' => true,
        ]);

        $this->assertTrue($forced['created']);
        $this->assertSame(2, Memory::count());
    }

    public function test_different_numbers_are_not_treated_as_similar(): void
    {
        $this->remember(['content' => 'Bomba 3 opera a 480 V y 45 A']);
        $second = $this->remember(['content' => 'Bomba 4 opera a 480 V y 45 A']);

        $this->assertTrue($second['created']);
        $this->assertSame(2, Memory::count());
    }

    public function test_the_same_text_may_exist_in_different_workspaces(): void
    {
        $this->remember(['content' => 'Facturar los días 15', 'workspace' => 'termsa']);
        $second = $this->remember(['content' => 'Facturar los días 15', 'workspace' => 'jh']);

        $this->assertTrue($second['created']);
        $this->assertSame(2, Memory::count());
    }

    // ---------------- datos sensibles y validación ----------------

    public function test_credentials_are_never_stored(): void
    {
        foreach ([
            'La contraseña del PLC es abc123',
            'Mi API key es sk-abcdefghijklmnopqrstuvwxyz',
            'Tarjeta 4111 1111 1111 1111',
        ] as $text) {
            try {
                $this->remember(['content' => $text]);
                $this->fail("Se guardó un dato sensible: {$text}");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('No guardo', $e->getMessage());
            }
        }

        $this->assertSame(0, Memory::count());
    }

    public function test_invalid_input_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->remember(['content' => str_repeat('a ', 400)]);
    }

    public function test_an_invalid_category_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->remember([
            'content' => 'Dato cualquiera',
            'category' => 'secretos',
        ]);
    }

    public function test_disabled_memory_refuses_everything(): void
    {
        config(['assistant.memory.enabled' => false]);

        $this->expectException(InvalidArgumentException::class);

        $this->remember(['content' => 'Dato cualquiera']);
    }

    // ---------------- áreas y proyectos ----------------

    public function test_an_unauthorized_workspace_is_rejected(): void
    {
        $other = $this->createAssistantUser('222');
        $other->workspaces()->detach();
        $this->joinWorkspace($other, 'personal');

        $this->expectException(InvalidArgumentException::class);

        $this->memory->remember($other, [
            'content' => 'Dato de TERMSA',
            'category' => 'fact',
            'workspace' => 'termsa',
        ]);
    }

    public function test_a_project_must_belong_to_the_workspace(): void
    {
        $jh = $this->joinWorkspace($this->user, 'jh');

        Project::create([
            'workspace_id' => $jh->id,
            'name' => 'Tablero HYDROCORE',
        ]);

        $ok = $this->remember([
            'content' => 'El tablero usa PLC compacto',
            'workspace' => 'jh',
            'project' => 'tablero hydrocore',
        ]);

        $this->assertTrue($ok['created']);
        $this->assertSame(
            'Tablero HYDROCORE',
            $ok['memory']['project']
        );

        try {
            $this->remember([
                'content' => 'Mismo proyecto pero en otra área',
                'workspace' => 'termsa',
                'project' => 'Tablero HYDROCORE',
            ]);
            $this->fail('Aceptó un proyecto de otra área.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('No encontré el proyecto', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);

        $this->remember([
            'content' => 'Proyecto sin área',
            'workspace' => null,
            'project' => 'Tablero HYDROCORE',
        ]);
    }

    public function test_recall_is_isolated_by_workspace(): void
    {
        $this->remember(['content' => 'Margen objetivo del 30 por ciento', 'workspace' => 'jh']);
        $this->remember(['content' => 'Margen de servicio del 20 por ciento', 'workspace' => 'termsa']);

        $jh = $this->memory->recall($this->user, [
            'query' => 'margen',
            'workspace' => 'jh',
        ]);

        $this->assertSame(1, $jh['count']);
        $this->assertSame('jh', $jh['memories'][0]['workspace']);

        $all = $this->memory->recall($this->user, ['query' => 'margen']);

        $this->assertSame(2, $all['count']);
    }

    public function test_other_users_memories_are_never_visible(): void
    {
        $this->remember(['content' => 'Dato privado del primer usuario']);

        $other = $this->createAssistantUser('333');

        $result = $this->memory->recall($other, ['query' => 'privado']);

        $this->assertSame(0, $result['count']);

        $this->expectException(InvalidArgumentException::class);
        $this->memory->forget($other, Memory::firstOrFail()->id);
    }

    public function test_losing_access_to_a_workspace_hides_its_memories(): void
    {
        $this->remember(['content' => 'Dato de JH confidencial', 'workspace' => 'jh']);

        $jh = $this->joinWorkspace($this->user, 'jh');
        $this->user->workspaces()->detach($jh->id);

        $result = $this->memory->recall($this->user, ['query' => 'confidencial']);

        $this->assertSame(0, $result['count']);
        $this->assertSame(
            0,
            $this->memory->relevantFor($this->user, 'confidencial', null, 5)->count()
        );
    }

    // ---------------- consulta ----------------

    public function test_recall_finds_by_keywords_ignoring_accents(): void
    {
        $this->remember([
            'content' => 'Entregar el reporte antes del cierre mensual',
            'category' => 'decision',
            'subject' => 'Peñoles',
        ]);
        $this->remember(['content' => 'Comprar café para la oficina']);

        $result = $this->memory->recall($this->user, ['query' => 'penoles']);

        $this->assertSame(1, $result['count']);
        $this->assertSame('Peñoles', $result['memories'][0]['subject']);
    }

    public function test_recall_without_matches_says_so(): void
    {
        $result = $this->memory->recall($this->user, ['query' => 'inexistente']);

        $this->assertSame(0, $result['count']);
        $this->assertArrayHasKey('note', $result);
    }

    public function test_subject_matches_rank_first(): void
    {
        $this->remember(['content' => 'Mencionó a Grundfos de pasada en la junta']);
        $this->remember([
            'content' => 'Tiempo de entrega de 4 semanas',
            'subject' => 'Grundfos',
            'category' => 'supplier',
        ]);

        $result = $this->memory->recall($this->user, ['query' => 'grundfos']);

        $this->assertSame('Grundfos', $result['memories'][0]['subject']);
    }

    public function test_relevant_context_always_includes_preferences(): void
    {
        $this->remember([
            'content' => 'Prefiere respuestas muy breves',
            'category' => 'preference',
            'workspace' => null,
        ]);
        $this->remember(['content' => 'La bomba del cárcamo norte vibra mucho']);

        $items = $this->memory->relevantFor(
            $this->user,
            '¿Qué pasó con la bomba del cárcamo?',
            null,
            5
        );

        $this->assertCount(2, $items);
        $this->assertSame('preference', $items->first()->category);
    }

    public function test_relevant_context_respects_the_active_workspace(): void
    {
        $this->remember(['content' => 'Cotización de compresor aprobada', 'workspace' => 'jh']);
        $this->remember(['content' => 'Cotización de compresor pendiente', 'workspace' => 'termsa']);

        $jh = $this->joinWorkspace($this->user, 'jh');

        $items = $this->memory->relevantFor(
            $this->user,
            'cotización compresor',
            $jh->id,
            5
        );

        $this->assertCount(1, $items);
        $this->assertSame('jh', $items->first()->workspace->slug);
    }

    // ---------------- corregir ----------------

    public function test_update_changes_the_content_and_keeps_history(): void
    {
        $created = $this->remember(['content' => 'Pago a treinta días']);
        $id = $created['memory']['id'];

        $result = $this->memory->update(
            $this->user,
            $id,
            'Pago a cuarenta y cinco días',
            'El cliente lo corrigió',
            5001
        );

        $this->assertTrue($result['updated']);

        $memory = Memory::findOrFail($id);
        $this->assertSame('Pago a cuarenta y cinco días', $memory->content);
        $this->assertSame(2, $memory->version);

        $event = MemoryEvent::where('action', 'updated')->firstOrFail();
        $this->assertSame('Pago a treinta días', $event->previous_content);
        $this->assertSame('Pago a cuarenta y cinco días', $event->new_content);
        $this->assertSame('El cliente lo corrigió', $event->reason);

        // La búsqueda ya usa el texto corregido.
        $this->assertSame(
            0,
            $this->memory->recall($this->user, ['query' => 'treinta'])['count']
        );
        $this->assertSame(
            1,
            $this->memory->recall($this->user, ['query' => 'cuarenta'])['count']
        );
    }

    public function test_repeating_the_same_update_is_idempotent(): void
    {
        $id = $this->remember(['content' => 'Pago a 30 días'])['memory']['id'];

        $this->memory->update($this->user, $id, 'Pago a 45 días', null, 5002);
        $again = $this->memory->update($this->user, $id, 'Pago a 45 días', null, 5002);

        $this->assertTrue($again['unchanged']);
        $this->assertSame(2, Memory::findOrFail($id)->version);
        $this->assertSame(1, MemoryEvent::where('action', 'updated')->count());
    }

    public function test_update_rejects_secrets_and_duplicates(): void
    {
        $a = $this->remember(['content' => 'Dato A'])['memory']['id'];
        $this->remember(['content' => 'Dato B distinto']);

        try {
            $this->memory->update($this->user, $a, 'La contraseña es 1234');
            $this->fail('Aceptó una contraseña.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('No guardo', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->memory->update($this->user, $a, 'Dato B distinto');
    }

    // ---------------- olvidar ----------------

    public function test_forget_removes_the_content_everywhere(): void
    {
        $id = $this->remember([
            'content' => 'Dato que se debe olvidar',
            'subject' => 'Tema reservado',
        ])['memory']['id'];

        $this->memory->update($this->user, $id, 'Dato corregido que se olvida', 'motivo');

        $result = $this->memory->forget($this->user, $id, 5003);

        $this->assertTrue($result['forgotten']);

        $memory = Memory::findOrFail($id);
        $this->assertSame('forgotten', $memory->status);
        $this->assertSame('', $memory->content);
        $this->assertNull($memory->subject);
        $this->assertNull($memory->source_excerpt);

        foreach (MemoryEvent::where('memory_id', $id)->get() as $event) {
            $this->assertNull($event->previous_content);
            $this->assertNull($event->new_content);
            $this->assertNull($event->reason);
        }

        $this->assertSame(
            0,
            $this->memory->recall($this->user, ['query' => 'olvidar'])['count']
        );
    }

    public function test_forgetting_twice_is_idempotent_and_unknown_ids_fail(): void
    {
        $id = $this->remember(['content' => 'Dato temporal'])['memory']['id'];

        $this->memory->forget($this->user, $id);
        $again = $this->memory->forget($this->user, $id);

        $this->assertTrue($again['already_forgotten']);

        $this->expectException(InvalidArgumentException::class);
        $this->memory->forget($this->user, 99999);
    }

    public function test_a_forgotten_fact_can_be_remembered_again_as_new(): void
    {
        $id = $this->remember(['content' => 'Dato que vuelve'])['memory']['id'];
        $this->memory->forget($this->user, $id);

        $again = $this->remember(['content' => 'Dato que vuelve']);

        $this->assertTrue($again['created']);
        $this->assertNotSame($id, $again['memory']['id']);
    }
}
