<?php

namespace Tests\Feature;

use App\Models\FieldMeasurement;
use App\Models\FieldNote;
use App\Models\ServiceVisit;
use App\Models\Station;
use App\Models\User;
use App\Models\Workspace;
use App\Services\TechnicalHistoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesAssistantUser;
use Tests\TestCase;

/**
 * La memoria técnica reutiliza visitas, notas y mediciones existentes.
 * (Las pruebas usan texto sin acentos: SQLite no los ignora al comparar;
 * MySQL con utf8mb4_unicode_ci sí.)
 */
class TechnicalHistoryTest extends TestCase
{
    use CreatesAssistantUser;
    use RefreshDatabase;

    protected User $user;
    protected Workspace $termsa;
    protected TechnicalHistoryService $technical;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureAssistant();

        $this->user = $this->createAssistantUser();
        $this->termsa = Workspace::where('slug', 'termsa')->firstOrFail();
        $this->technical = app(TechnicalHistoryService::class);
    }

    protected function makeVisit(
        User $user,
        Workspace $workspace,
        string $stationName,
        string $title,
        string $date = '2026-11-10 09:00:00',
        ?string $client = null
    ): ServiceVisit {
        $station = Station::firstOrCreate(
            ['workspace_id' => $workspace->id, 'name' => $stationName],
            ['client_name' => $client, 'city' => 'Monterrey', 'is_active' => true]
        );

        return ServiceVisit::create([
            'station_id' => $station->id,
            'user_id' => $user->id,
            'title' => $title,
            'status' => 'completed',
            'started_at' => $date,
            'ended_at' => $date,
            'timezone' => 'America/Mexico_City',
        ]);
    }

    protected function addNote(
        ServiceVisit $visit,
        string $content,
        string $equipment = 'Bomba 1',
        string $type = 'observation'
    ): FieldNote {
        return FieldNote::create([
            'service_visit_id' => $visit->id,
            'user_id' => $visit->user_id,
            'type' => $type,
            'equipment' => $equipment,
            'content' => $content,
            'recorded_at' => $visit->started_at,
        ]);
    }

    protected function addMeasurement(
        ServiceVisit $visit,
        string $parameter,
        string $value,
        string $unit
    ): FieldMeasurement {
        return FieldMeasurement::create([
            'service_visit_id' => $visit->id,
            'user_id' => $visit->user_id,
            'equipment' => 'Motor 1',
            'parameter' => $parameter,
            'value' => $value,
            'unit' => $unit,
            'recorded_at' => $visit->started_at,
        ]);
    }

    public function test_search_by_station_returns_visits_notes_and_measurements(): void
    {
        $visit = $this->makeVisit(
            $this->user,
            $this->termsa,
            'Estacion Norte',
            'Cambio de sello',
            client: 'Cliente Uno'
        );
        $this->addNote($visit, 'Vibracion alta en el rodamiento lado acople');
        $this->addMeasurement($visit, 'Corriente', '45.500000000000', 'A');
        $this->addMeasurement($visit, 'Voltaje', '480.000000000000', 'V');

        $result = $this->technical->search($this->user, [
            'station' => 'norte',
        ]);

        $this->assertSame(1, $result['count']);

        $found = $result['visits'][0];

        $this->assertSame($visit->id, $found['visit_id']);
        $this->assertSame('Estacion Norte', $found['station']);
        $this->assertSame('Cliente Uno', $found['client']);
        $this->assertSame('2026-11-10', $found['date']);
        $values = array_column($found['measurements'], 'value');

        $this->assertContains('45.5', $values);
        $this->assertContains('480', $values);
        $this->assertStringContainsString(
            'Vibracion alta',
            $found['notes'][0]['content']
        );
    }

    public function test_search_by_keywords_matches_notes_and_measurements(): void
    {
        $a = $this->makeVisit($this->user, $this->termsa, 'Estacion A', 'Revision general', '2026-10-01 09:00:00');
        $b = $this->makeVisit($this->user, $this->termsa, 'Estacion B', 'Mantenimiento', '2026-11-01 09:00:00');

        $this->addNote($a, 'Motor con aislamiento bajo');
        $this->addNote($b, 'Tablero limpio sin novedades');

        $result = $this->technical->search($this->user, [
            'query' => 'aislamiento motor',
        ]);

        $this->assertSame(1, $result['count']);
        $this->assertSame($a->id, $result['visits'][0]['visit_id']);
    }

    public function test_search_never_leaves_authorized_workspaces(): void
    {
        $jh = Workspace::firstOrCreate(
            ['slug' => 'jh'],
            ['name' => 'JH', 'is_active' => true]
        );

        // El usuario NO pertenece a jh.
        $secret = $this->makeVisit($this->user, $jh, 'Estacion Secreta', 'Trabajo de JH');
        $this->addNote($secret, 'Dato interno de JH');

        $visible = $this->makeVisit($this->user, $this->termsa, 'Estacion Publica', 'Trabajo de TERMSA');

        $result = $this->technical->search($this->user, []);

        $ids = array_column($result['visits'], 'visit_id');

        $this->assertContains($visible->id, $ids);
        $this->assertNotContains($secret->id, $ids);

        $byText = $this->technical->search($this->user, ['query' => 'interno']);
        $this->assertSame(0, $byText['count']);
    }

    public function test_search_never_returns_another_users_visits(): void
    {
        $other = $this->createAssistantUser('444');
        $visit = $this->makeVisit($other, $this->termsa, 'Estacion Ajena', 'Trabajo ajeno');

        $result = $this->technical->search($this->user, ['station' => 'ajena']);

        $this->assertSame(0, $result['count']);
        $this->assertNotContains(
            $visit->id,
            array_column($result['visits'], 'visit_id')
        );
    }

    public function test_search_without_matches_says_so(): void
    {
        $result = $this->technical->search($this->user, [
            'query' => 'inexistente',
        ]);

        $this->assertSame(0, $result['count']);
        $this->assertStringContainsString('No inventes', $result['note']);
    }

    public function test_context_lines_appear_only_when_a_known_station_is_mentioned(): void
    {
        $visit = $this->makeVisit(
            $this->user,
            $this->termsa,
            'Estacion Norte',
            'Cambio de sello',
            client: 'Penoles'
        );
        $this->addNote($visit, 'Se cambio el sello mecanico');

        $lines = $this->technical->contextLines(
            $this->user,
            'Que hicimos la vez pasada en la estacion norte?'
        );

        $this->assertCount(1, $lines);
        $this->assertStringContainsString("visita #{$visit->id}", $lines[0]);
        $this->assertStringContainsString('1 notas', $lines[0]);
        $this->assertStringContainsString('sello mecanico', $lines[0]);

        // También por el nombre del cliente.
        $this->assertCount(1, $this->technical->contextLines(
            $this->user,
            'Necesito datos de Penoles'
        ));

        $this->assertSame([], $this->technical->contextLines(
            $this->user,
            'Compra de cafe para la oficina'
        ));
    }

    public function test_context_lines_ignore_unauthorized_workspaces(): void
    {
        $jh = Workspace::firstOrCreate(
            ['slug' => 'jh'],
            ['name' => 'JH', 'is_active' => true]
        );

        $this->makeVisit($this->user, $jh, 'Estacion Reservada', 'Trabajo de JH');

        $this->assertSame([], $this->technical->contextLines(
            $this->user,
            'Datos de la estacion reservada'
        ));
    }

    public function test_context_lines_respect_the_maximum(): void
    {
        $first = $this->makeVisit($this->user, $this->termsa, 'Estacion Centro', 'Uno', '2026-10-01 09:00:00');
        $second = $this->makeVisit($this->user, $this->termsa, 'Estacion Centro', 'Dos', '2026-11-01 09:00:00');

        $this->assertCount(2, $this->technical->contextLines(
            $this->user,
            'estacion centro',
            3
        ));
        $this->assertCount(1, $this->technical->contextLines(
            $this->user,
            'estacion centro',
            1
        ));

        // La visita más reciente va primero.
        $lines = $this->technical->contextLines($this->user, 'estacion centro');
        $this->assertStringContainsString("#{$second->id}", $lines[0]);
        $this->assertStringContainsString("#{$first->id}", $lines[1]);
    }
}
