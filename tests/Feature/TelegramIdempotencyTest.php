<?php

namespace Tests\Feature;

use App\Jobs\ProcessTelegramUpdate;
use App\Models\ConversationMessage;
use App\Models\NotificationLog;
use App\Models\Task;
use App\Models\TelegramUpdate;
use App\Services\AssistantService;
use App\Services\ConversationService;
use App\Services\NotificationService;
use App\Services\TelegramUpdateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use Tests\Concerns\CreatesAssistantUser;
use Tests\TestCase;

/**
 * Entregas repetidas de Telegram no deben duplicar trabajo,
 * tareas, mensajes ni notificaciones.
 */
class TelegramIdempotencyTest extends TestCase
{
    use CreatesAssistantUser;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureAssistant();
    }

    public function test_the_same_update_is_stored_and_queued_only_once(): void
    {
        Queue::fake();

        $service = app(TelegramUpdateService::class);
        $payload = $this->telegramUpdate(500);

        $first = $service->receive($payload, 'webhook');
        $second = $service->receive($payload, 'webhook');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, TelegramUpdate::count());
        Queue::assertPushed(ProcessTelegramUpdate::class, 1);
    }

    public function test_creating_tasks_twice_for_one_update_does_not_duplicate(): void
    {
        $user = $this->createAssistantUser();
        $assistant = app(AssistantService::class);

        $method = new ReflectionMethod($assistant, 'createTasks');
        $method->setAccessible(true);

        $arguments = ['tasks' => [[
            'workspace' => 'termsa',
            'title' => 'Cotizar bomba',
            'description' => null,
            'priority' => 'high',
            'due_at' => null,
            'remind_at' => null,
            'follow_up_at' => null,
        ]]];

        $first = $method->invoke($assistant, $user, $arguments, 777);
        $second = $method->invoke($assistant, $user, $arguments, 777);

        $this->assertTrue($first['success']);
        $this->assertTrue($second['already_processed']);
        $this->assertSame(1, Task::count());
    }

    public function test_saving_the_same_conversation_message_twice_keeps_one_row(): void
    {
        $user = $this->createAssistantUser();
        $conversation = app(ConversationService::class);

        $conversation->save($user, 'assistant', 'Hola', 900);
        $conversation->save($user, 'assistant', 'Hola', 900);

        $this->assertSame(1, ConversationMessage::count());
        $this->assertSame(
            'Hola',
            $conversation->savedResponse($user, 900)
        );
    }

    public function test_a_notification_with_the_same_key_is_sent_only_once(): void
    {
        Http::fake([
            'api.telegram.org/*' =>
                Http::response($this->telegramOk(), 200),
        ]);

        $user = $this->createAssistantUser();
        $notifications = app(NotificationService::class);

        $deliver = new ReflectionMethod($notifications, 'deliver');
        $deliver->setAccessible(true);

        $key = "morning:{$user->id}:2026-12-16";

        $deliver->invoke(
            $notifications,
            $user,
            $key,
            'morning_summary',
            fn() => 'Resumen de prueba'
        );

        $deliver->invoke(
            $notifications,
            $user,
            $key,
            'morning_summary',
            fn() => 'Resumen de prueba'
        );

        Http::assertSentCount(1);
        $this->assertSame(1, NotificationLog::count());
        $this->assertSame('sent', NotificationLog::first()->status);
    }
}
