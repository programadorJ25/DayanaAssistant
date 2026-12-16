<?php

namespace Tests\Feature;

use App\Jobs\WorkerHeartbeat;
use App\Models\TelegramUpdate;
use App\Services\HealthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesAssistantUser;
use Tests\TestCase;

class HealthCheckTest extends TestCase
{
    use CreatesAssistantUser;
    use RefreshDatabase;

    protected string $maintenanceFlag;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureAssistant();

        config(['services.telegram.mode' => 'polling']);

        // En producción el estado de las alertas vive en archivos;
        // en las pruebas, en memoria.
        config(['assistant.health.state_store' => 'array']);

        $this->maintenanceFlag = sys_get_temp_dir()
            . '/dayana-test-' . Str::random(8) . '.maintenance';

        config([
            'assistant.health.maintenance_flag' =>
                $this->maintenanceFlag,
        ]);

        $this->healthyHeartbeats();
    }

    protected function tearDown(): void
    {
        @unlink($this->maintenanceFlag);

        parent::tearDown();
    }

    protected function healthyHeartbeats(): void
    {
        Cache::forever(
            WorkerHeartbeat::CACHE_KEY,
            now()->toIso8601String()
        );

        Cache::forever(
            HealthService::LISTENER_HEARTBEAT_KEY,
            now()->toIso8601String()
        );
    }

    protected function findCheck(array $result, string $name): array
    {
        foreach ($result['checks'] as $check) {
            if ($check['name'] === $name) {
                return $check;
            }
        }

        $this->fail("No existe la comprobación {$name}.");
    }

    public function test_everything_is_ok_when_all_components_report_in(): void
    {
        $result = app(HealthService::class)->run();

        $this->assertSame('ok', $result['status']);
    }

    public function test_fails_when_retry_after_does_not_exceed_the_job_timeout(): void
    {
        config([
            'queue.connections.database.retry_after' => 90,
        ]);

        $result = app(HealthService::class)->run();

        $this->assertSame('fail', $result['status']);
        $this->assertSame(
            'fail',
            $this->findCheck($result, 'configuracion_de_cola')['status']
        );
    }

    public function test_fails_when_the_worker_heartbeat_is_stale(): void
    {
        Cache::forever(
            WorkerHeartbeat::CACHE_KEY,
            now()->subMinutes(30)->toIso8601String()
        );

        $result = app(HealthService::class)->run();

        $this->assertSame(
            'fail',
            $this->findCheck($result, 'latido_del_worker')['status']
        );
    }

    public function test_warns_when_there_is_no_worker_heartbeat_yet(): void
    {
        Cache::forget(WorkerHeartbeat::CACHE_KEY);

        $result = app(HealthService::class)->run();

        $this->assertSame('warn', $result['status']);
    }

    public function test_fails_when_the_listener_heartbeat_is_stale_in_polling_mode(): void
    {
        Cache::forever(
            HealthService::LISTENER_HEARTBEAT_KEY,
            now()->subMinutes(30)->toIso8601String()
        );

        $result = app(HealthService::class)->run();

        $this->assertSame(
            'fail',
            $this->findCheck($result, 'latido_del_listener')['status']
        );
    }

    public function test_the_listener_check_does_not_apply_in_webhook_mode(): void
    {
        config(['services.telegram.mode' => 'webhook']);
        Cache::forget(HealthService::LISTENER_HEARTBEAT_KEY);

        $result = app(HealthService::class)->run();

        $this->assertSame(
            'ok',
            $this->findCheck($result, 'latido_del_listener')['status']
        );
    }

    public function test_fails_when_a_telegram_job_has_been_waiting_too_long(): void
    {
        DB::table('jobs')->insert([
            'queue' => 'telegram',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->subHour()->getTimestamp(),
            'created_at' => now()->subHour()->getTimestamp(),
        ]);

        $result = app(HealthService::class)->run();

        $this->assertSame(
            'fail',
            $this->findCheck($result, 'cola_telegram')['status']
        );
    }

    public function test_a_recent_job_does_not_count_as_backlog(): void
    {
        DB::table('jobs')->insert([
            'queue' => 'telegram',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->getTimestamp(),
            'created_at' => now()->getTimestamp(),
        ]);

        $result = app(HealthService::class)->run();

        $this->assertSame(
            'ok',
            $this->findCheck($result, 'cola_telegram')['status']
        );
    }

    public function test_fails_when_an_update_has_been_pending_too_long(): void
    {
        $update = TelegramUpdate::create([
            'update_id' => 1,
            'telegram_user_id' => '111',
            'source' => 'polling',
            'payload' => $this->telegramUpdate(1),
            'status' => 'pending',
            'attempts' => 0,
        ]);

        $update->created_at = now()->subHour();
        $update->save();

        $result = app(HealthService::class)->run();

        $this->assertSame(
            'fail',
            $this->findCheck($result, 'mensajes_sin_procesar')['status']
        );
    }

    public function test_warns_when_there_are_failed_jobs(): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'telegram',
            'payload' => '{}',
            'exception' => 'prueba',
            'failed_at' => now(),
        ]);

        $result = app(HealthService::class)->run();

        $this->assertSame(
            'warn',
            $this->findCheck($result, 'jobs_fallidos')['status']
        );
    }

    public function test_the_command_exits_with_failure_when_a_check_fails(): void
    {
        Cache::forever(
            WorkerHeartbeat::CACHE_KEY,
            now()->subMinutes(30)->toIso8601String()
        );

        $this->artisan('assistant:health', ['--json' => true])
            ->assertExitCode(1);
    }

    public function test_the_command_succeeds_when_healthy(): void
    {
        $this->artisan('assistant:health', ['--json' => true])
            ->assertExitCode(0);
    }

    public function test_an_alert_is_sent_once_and_a_recovery_notice_follows(): void
    {
        Http::fake([
            'api.telegram.org/*' =>
                Http::response($this->telegramOk(), 200),
        ]);

        Cache::forever(
            WorkerHeartbeat::CACHE_KEY,
            now()->subMinutes(30)->toIso8601String()
        );

        $this->artisan('assistant:health', ['--alert' => true]);
        $this->artisan('assistant:health', ['--alert' => true]);

        // Segunda ejecución: dentro del enfriamiento, sin reenviar.
        Http::assertSentCount(1);
        Http::assertSent(fn($request) =>
            str_contains($request['text'], 'latido_del_worker'));

        $this->healthyHeartbeats();

        $this->artisan('assistant:health', ['--alert' => true]);
        $this->artisan('assistant:health', ['--alert' => true]);

        // Aviso de recuperación una sola vez.
        Http::assertSentCount(2);
        Http::assertSent(fn($request) =>
            str_contains($request['text'], 'se recuperó'));
    }

    public function test_alerts_are_paused_during_maintenance(): void
    {
        Http::fake();

        touch($this->maintenanceFlag);

        Cache::forever(
            WorkerHeartbeat::CACHE_KEY,
            now()->subMinutes(30)->toIso8601String()
        );

        $this->artisan('assistant:health', ['--alert' => true]);

        Http::assertNothingSent();
    }

    public function test_the_external_ping_is_sent_when_there_are_no_failures(): void
    {
        config([
            'assistant.health.ping_url' =>
                'https://monitor.example.test/ping/abc',
        ]);

        Http::fake([
            'monitor.example.test/*' => Http::response('OK', 200),
        ]);

        $this->artisan('assistant:health', ['--ping' => true]);

        Http::assertSent(fn($request) =>
            str_contains($request->url(), 'monitor.example.test'));
    }

    public function test_the_external_ping_is_not_sent_when_a_check_fails(): void
    {
        config([
            'assistant.health.ping_url' =>
                'https://monitor.example.test/ping/abc',
        ]);

        Http::fake();

        Cache::forever(
            WorkerHeartbeat::CACHE_KEY,
            now()->subMinutes(30)->toIso8601String()
        );

        $this->artisan('assistant:health', ['--ping' => true]);

        Http::assertNothingSent();
    }
}
