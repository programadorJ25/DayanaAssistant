<?php

namespace Tests\Feature;

use App\Models\TelegramUpdate;
use App\Services\TelegramUpdateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesAssistantUser;
use Tests\TestCase;
use Throwable;

/**
 * Observación 6: una actualización no puede quedar "a medias".
 * Guardar el mensaje y encolar su job ocurren en una sola transacción:
 * si falla el encolado, no queda ningún registro y el error llega a
 * quien llamó (el webhook responde 503 y Telegram reintenta; el
 * listener no avanza su offset).
 */
class NoLostUpdatesTest extends TestCase
{
    use CreatesAssistantUser;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureAssistant();

        // La cola debe usar la misma conexión de las pruebas (SQLite en
        // memoria), nunca la de MySQL que pueda traer el .env local.
        config([
            'queue.connections.database.connection' =>
                config('database.default'),
        ]);
    }

    protected function breakQueue(): void
    {
        Schema::rename('jobs', 'jobs_apartada');
    }

    protected function repairQueue(): void
    {
        Schema::rename('jobs_apartada', 'jobs');
    }

    public function test_message_and_job_are_stored_together(): void
    {
        app(TelegramUpdateService::class)->receive(
            $this->telegramUpdate(5001),
            'polling'
        );

        $this->assertSame(1, TelegramUpdate::count());
        $this->assertSame(
            1,
            DB::table('jobs')->where('queue', 'telegram')->count()
        );
    }

    public function test_a_queue_failure_leaves_no_orphan_message(): void
    {
        $this->breakQueue();

        $failed = false;

        try {
            app(TelegramUpdateService::class)->receive(
                $this->telegramUpdate(5002),
                'polling'
            );
        } catch (Throwable $e) {
            $failed = true;
        }

        $this->assertTrue($failed, 'El error debe llegar a quien llama.');
        $this->assertSame(0, TelegramUpdate::count());
    }

    public function test_the_webhook_answers_503_and_a_retry_succeeds(): void
    {
        $this->breakQueue();

        $payload = $this->telegramUpdate(5003);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'test-secret'];

        $this->postJson('/api/telegram/webhook', $payload, $headers)
            ->assertStatus(503);

        $this->assertSame(0, TelegramUpdate::count());

        // Telegram reintenta la misma actualización cuando se recupera.
        $this->repairQueue();

        $this->postJson('/api/telegram/webhook', $payload, $headers)
            ->assertOk();

        $this->assertSame(1, TelegramUpdate::count());
        $this->assertSame(
            1,
            DB::table('jobs')->where('queue', 'telegram')->count()
        );
    }

    public function test_a_redelivered_update_does_not_duplicate_work(): void
    {
        $service = app(TelegramUpdateService::class);

        $service->receive($this->telegramUpdate(5004), 'polling');
        $service->receive($this->telegramUpdate(5004), 'polling');

        $this->assertSame(1, TelegramUpdate::count());
        $this->assertSame(
            1,
            DB::table('jobs')->where('queue', 'telegram')->count()
        );
    }

    // ---- assistant:requeue-pending (herramienta manual) ----

    protected function makeUpdate(
        int $updateId,
        string $status,
        int $minutesAgo
    ): TelegramUpdate {
        $update = TelegramUpdate::create([
            'update_id' => $updateId,
            'telegram_user_id' => '111',
            'source' => 'polling',
            'payload' => $this->telegramUpdate($updateId),
            'status' => $status,
            'attempts' => 0,
        ]);

        DB::table('telegram_updates')
            ->where('id', $update->id)
            ->update([
                'created_at' => now()->subMinutes($minutesAgo),
            ]);

        return $update;
    }

    public function test_requeue_only_lists_without_confirm(): void
    {
        $this->makeUpdate(6001, TelegramUpdate::STATUS_PENDING, 120);

        $this->artisan('assistant:requeue-pending')
            ->assertSuccessful();

        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_requeue_with_confirm_touches_only_old_pending(): void
    {
        $old = $this->makeUpdate(6002, TelegramUpdate::STATUS_PENDING, 120);
        $this->makeUpdate(6003, TelegramUpdate::STATUS_PENDING, 2);
        $failed = $this->makeUpdate(6004, TelegramUpdate::STATUS_FAILED, 120);
        $done = $this->makeUpdate(6005, TelegramUpdate::STATUS_PROCESSED, 120);

        $this->artisan('assistant:requeue-pending', ['--confirm' => true])
            ->assertSuccessful();

        // Un solo job: el del mensaje pendiente y antiguo.
        $this->assertSame(1, DB::table('jobs')->count());

        // Los fallidos y procesados no se tocan ni se re-encolan.
        $this->assertSame(
            TelegramUpdate::STATUS_FAILED,
            $failed->fresh()->status
        );
        $this->assertSame(
            TelegramUpdate::STATUS_PROCESSED,
            $done->fresh()->status
        );
        $this->assertSame(
            TelegramUpdate::STATUS_PENDING,
            $old->fresh()->status
        );
    }
}
