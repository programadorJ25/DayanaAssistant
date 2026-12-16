<?php

namespace Tests\Feature;

use App\Jobs\ProcessTelegramUpdate;
use App\Models\TelegramUpdate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreatesAssistantUser;
use Tests\TestCase;

/**
 * Autorización: solo el usuario permitido, en chat privado, con el
 * secreto correcto, puede generar trabajo.
 */
class TelegramWebhookTest extends TestCase
{
    use CreatesAssistantUser;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureAssistant();
        Queue::fake();
    }

    protected function sendWebhook(array $payload, ?string $secret = 'test-secret')
    {
        $headers = $secret === null
            ? []
            : ['X-Telegram-Bot-Api-Secret-Token' => $secret];

        return $this->postJson(
            '/api/telegram/webhook',
            $payload,
            $headers
        );
    }

    public function test_rejects_a_request_without_the_secret(): void
    {
        $this->sendWebhook($this->telegramUpdate(1), null)
            ->assertStatus(403);

        $this->assertSame(0, TelegramUpdate::count());
        Queue::assertNothingPushed();
    }

    public function test_rejects_a_request_with_the_wrong_secret(): void
    {
        $this->sendWebhook($this->telegramUpdate(1), 'otro-secreto')
            ->assertStatus(403);

        $this->assertSame(0, TelegramUpdate::count());
    }

    public function test_rejects_all_requests_when_no_secret_is_configured(): void
    {
        config(['services.telegram.webhook_secret' => '']);

        $this->sendWebhook($this->telegramUpdate(1), '')
            ->assertStatus(403);
    }

    public function test_webhook_is_disabled_in_polling_mode(): void
    {
        config(['services.telegram.mode' => 'polling']);

        $this->sendWebhook($this->telegramUpdate(1))
            ->assertStatus(503);

        Queue::assertNothingPushed();
    }

    public function test_rejects_an_update_without_a_valid_update_id(): void
    {
        $this->sendWebhook(['message' => ['text' => 'hola']])
            ->assertStatus(400);
    }

    public function test_ignores_messages_from_an_unauthorized_user(): void
    {
        $this->sendWebhook($this->telegramUpdate(10, '/ping', 999))
            ->assertOk();

        $this->assertSame(0, TelegramUpdate::count());
        Queue::assertNothingPushed();
    }

    public function test_ignores_group_chats_even_from_the_authorized_user(): void
    {
        $this->sendWebhook($this->telegramUpdate(11, '/ping', 111, 'group'))
            ->assertOk();

        $this->assertSame(0, TelegramUpdate::count());
        Queue::assertNothingPushed();
    }

    public function test_stores_and_queues_an_authorized_private_message(): void
    {
        $this->sendWebhook($this->telegramUpdate(12, '/ping'))
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertSame(1, TelegramUpdate::count());

        $update = TelegramUpdate::first();
        $this->assertSame(12, $update->update_id);
        $this->assertSame('111', $update->telegram_user_id);
        $this->assertSame('pending', $update->status);

        Queue::assertPushedOn('telegram', ProcessTelegramUpdate::class);
    }
}
