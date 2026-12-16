<?php

namespace Tests\Feature;

use App\Jobs\ProcessTelegramUpdate;
use App\Models\TelegramUpdate;
use App\Services\AssistantService;
use App\Services\ConversationService;
use App\Services\OpenAIService;
use App\Services\TelegramMessageHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use RuntimeException;
use Tests\Concerns\CreatesAssistantUser;
use Tests\TestCase;

/**
 * Reintentos: una falla de entrega no repite la acción de negocio
 * ni vuelve a llamar a la IA.
 */
class TelegramRetryTest extends TestCase
{
    use CreatesAssistantUser;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureAssistant();
    }

    protected function storedUpdate(
        int $updateId,
        string $status = 'pending',
        string $text = '/ping'
    ): TelegramUpdate {
        return TelegramUpdate::create([
            'update_id' => $updateId,
            'telegram_user_id' => '111',
            'source' => 'webhook',
            'payload' => $this->telegramUpdate($updateId, $text),
            'status' => $status,
            'attempts' => 0,
        ]);
    }

    public function test_the_job_timeout_is_below_retry_after(): void
    {
        $this->assertLessThan(
            (int) config('queue.connections.database.retry_after'),
            ProcessTelegramUpdate::TIMEOUT
        );
    }

    public function test_an_already_processed_update_is_skipped(): void
    {
        $update = $this->storedUpdate(3001, 'processed');

        $handler = Mockery::mock(TelegramMessageHandler::class);
        $handler->shouldNotReceive('handle');

        (new ProcessTelegramUpdate($update->id))->handle($handler);

        $this->assertSame(0, $update->fresh()->attempts);
    }

    public function test_a_successful_run_marks_the_update_as_processed(): void
    {
        $update = $this->storedUpdate(3002);

        $handler = Mockery::mock(TelegramMessageHandler::class);
        $handler->shouldReceive('handle')->once();

        (new ProcessTelegramUpdate($update->id))->handle($handler);

        $update->refresh();

        $this->assertSame('processed', $update->status);
        $this->assertSame(1, $update->attempts);
        $this->assertNotNull($update->processed_at);
    }

    public function test_a_failure_returns_the_update_to_pending_and_releases_the_lock(): void
    {
        $update = $this->storedUpdate(3003);

        $handler = Mockery::mock(TelegramMessageHandler::class);
        $handler->shouldReceive('handle')
            ->once()
            ->andThrow(new RuntimeException('falla simulada'));

        try {
            (new ProcessTelegramUpdate($update->id))->handle($handler);
            $this->fail('El job debió relanzar la excepción.');
        } catch (RuntimeException $e) {
            // Esperado: Laravel gestionará el reintento.
        }

        $update->refresh();

        $this->assertSame('pending', $update->status);
        $this->assertSame('RuntimeException', $update->last_error);
        $this->assertTrue(
            Cache::lock('telegram:processing:' . $update->id, 5)->get()
        );
    }

    public function test_exhausted_attempts_mark_the_update_as_failed(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response($this->telegramOk(), 200)]);

        $update = $this->storedUpdate(3004);

        (new ProcessTelegramUpdate($update->id))
            ->failed(new RuntimeException('sin intentos'));

        $this->assertSame('failed', $update->fresh()->status);
    }

    public function test_failed_does_not_overwrite_a_processed_update(): void
    {
        $update = $this->storedUpdate(3005, 'processed');

        (new ProcessTelegramUpdate($update->id))
            ->failed(new RuntimeException('tardío'));

        $this->assertSame('processed', $update->fresh()->status);
    }

    public function test_a_telegram_delivery_failure_is_retried_without_calling_the_ai(): void
    {
        $this->createAssistantUser();
        $update = $this->storedUpdate(3006);

        Http::fake([
            'api.telegram.org/*' => Http::sequence()
                ->push(['ok' => false], 500)
                ->push($this->telegramOk(), 200),
            'api.openai.com/*' => Http::response([], 500),
        ]);

        $handler = app(TelegramMessageHandler::class);

        try {
            (new ProcessTelegramUpdate($update->id))->handle($handler);
            $this->fail('La falla de entrega debió relanzarse.');
        } catch (RuntimeException $e) {
            // Esperado.
        }

        $this->assertSame('pending', $update->fresh()->status);
        $this->assertSame(1, $update->fresh()->attempts);

        (new ProcessTelegramUpdate($update->id))->handle($handler);

        $update->refresh();

        $this->assertSame('processed', $update->status);
        $this->assertSame(2, $update->attempts);

        Http::assertSentCount(2);
        Http::assertNotSent(fn($request) =>
            str_contains($request->url(), 'api.openai.com'));
    }

    public function test_a_saved_ai_response_is_reused_instead_of_calling_the_ai_again(): void
    {
        $user = $this->createAssistantUser();

        app(ConversationService::class)
            ->save($user, 'assistant', 'Respuesta guardada', 555);

        $openai = Mockery::mock(OpenAIService::class);
        $openai->shouldNotReceive('respond');
        $this->app->instance(OpenAIService::class, $openai);

        $text = app(AssistantService::class)
            ->respond($user, 'hola', 555);

        $this->assertSame('Respuesta guardada', $text);
    }
}
