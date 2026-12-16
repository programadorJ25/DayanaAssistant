<?php

namespace Tests\Feature;

use App\Services\HealthService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesAssistantUser;
use Tests\TestCase;

/**
 * Observación 5: assistant:health debe detectar una caída de MySQL y
 * avisar sin depender de esa misma base de datos. Aquí la conexión
 * "rota" apunta a un archivo SQLite que no existe, y la prueba no usa
 * RefreshDatabase a propósito: no hay base de datos que preparar.
 */
class HealthWithoutDatabaseTest extends TestCase
{
    use CreatesAssistantUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureAssistant();

        config([
            'database.default' => 'broken',
            'database.connections.broken' => [
                'driver' => 'sqlite',
                'database' => '/directorio-inexistente/dayana.sqlite',
                'prefix' => '',
                'foreign_key_constraints' => false,
            ],
            'assistant.health.state_store' => 'array',
            'assistant.health.maintenance_flag' =>
                sys_get_temp_dir() . '/dayana-no-existe.flag',
            'assistant.health.ping_url' => 'https://monitor.example.test/ping',
        ]);

        DB::purge();

        Http::fake([
            'api.telegram.org/*' =>
                Http::response($this->telegramOk(), 200),
            'monitor.example.test/*' => Http::response('ok', 200),
        ]);
    }

    protected function telegramMessages(): int
    {
        return collect(Http::recorded())
            ->filter(fn($pair) =>
                str_contains($pair[0]->url(), 'sendMessage'))
            ->count();
    }

    public function test_a_database_outage_is_reported_as_a_failure(): void
    {
        $result = app(HealthService::class)->run();

        $this->assertSame(HealthService::FAIL, $result['status']);
        $this->assertSame(
            'base_de_datos',
            $result['checks'][0]['name']
        );
        $this->assertSame(
            HealthService::FAIL,
            $result['checks'][0]['status']
        );
        // No se intentan las demás comprobaciones sin base de datos.
        $this->assertCount(1, $result['checks']);
    }

    public function test_the_alert_is_sent_without_touching_the_database(): void
    {
        $this->artisan('assistant:health', ['--alert' => true])
            ->assertExitCode(1);

        $this->assertSame(1, $this->telegramMessages());
        Http::assertSent(fn($request) =>
            str_contains($request['text'], 'base_de_datos'));
    }

    public function test_the_alert_cooldown_works_without_the_database(): void
    {
        $this->artisan('assistant:health', ['--alert' => true]);
        $this->artisan('assistant:health', ['--alert' => true]);

        $this->assertSame(1, $this->telegramMessages());
    }

    public function test_the_external_ping_is_not_sent_during_an_outage(): void
    {
        $this->artisan('assistant:health', [
            '--alert' => true,
            '--ping' => true,
        ]);

        Http::assertNotSent(fn($request) =>
            str_contains($request->url(), 'monitor.example.test'));
    }

    public function test_alert_state_defaults_to_the_file_store(): void
    {
        // En producción el estado de las alertas no usa MySQL.
        $this->assertStringContainsString(
            "env('ASSISTANT_HEALTH_STATE_STORE', 'file')",
            file_get_contents(config_path('assistant.php'))
        );
    }
}
