<?php

namespace Tests\Feature;

use App\Models\Memory;
use App\Models\User;
use App\Services\MemoryService;
use App\Services\TelegramMessageHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesAssistantUser;
use Tests\TestCase;

/**
 * /memoria y /olvidar funcionan sin IA.
 */
class MemoryCommandsTest extends TestCase
{
    use CreatesAssistantUser;
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureAssistant();
        $this->user = $this->createAssistantUser();
        $this->joinWorkspace($this->user, 'jh');

        Http::fake([
            'api.telegram.org/*' =>
                Http::response($this->telegramOk(), 200),
        ]);
    }

    protected function send(string $text, int $updateId = 8001): void
    {
        app(TelegramMessageHandler::class)->handle(
            $this->telegramUpdate($updateId, $text)
        );
    }

    protected function remember(string $content, string $workspace = 'termsa'): int
    {
        return app(MemoryService::class)->remember($this->user, [
            'content' => $content,
            'category' => 'decision',
            'workspace' => $workspace,
        ])['memory']['id'];
    }

    protected function assertReplied(string $needle): void
    {
        Http::assertSent(fn($request) =>
            str_contains($request->url(), 'sendMessage')
            && str_contains($request['text'], $needle));
    }

    public function test_memoria_lists_what_is_remembered_without_calling_the_ai(): void
    {
        $id = $this->remember('Margen objetivo del treinta por ciento');

        $this->send('/memoria');

        $this->assertReplied("#{$id}");
        $this->assertReplied('Margen objetivo');
        Http::assertNotSent(fn($request) =>
            str_contains($request->url(), 'api.openai.com'));
    }

    public function test_memoria_filters_by_workspace_and_text(): void
    {
        $this->remember('Cotizacion de TERMSA aprobada', 'termsa');
        $this->remember('Cotizacion de JH pendiente', 'jh');

        $this->send('/memoria jh cotizacion');

        $this->assertReplied('Cotizacion de JH pendiente');
        Http::assertNotSent(fn($request) =>
            isset($request['text'])
            && str_contains($request['text'], 'de TERMSA'));
    }

    public function test_memoria_says_so_when_there_is_nothing(): void
    {
        $this->send('/memoria inexistente');

        $this->assertReplied('No tengo recuerdos');
    }

    public function test_olvidar_forgets_a_memory_and_is_idempotent(): void
    {
        $id = $this->remember('Dato que debe olvidarse');

        $this->send("/olvidar {$id}", 8002);
        $this->assertReplied("Memoria #{$id} olvidada");
        $this->assertSame('forgotten', Memory::findOrFail($id)->status);
        $this->assertSame('', Memory::findOrFail($id)->content);

        $this->send("/olvidar {$id}", 8003);
        $this->assertReplied('ya estaba olvidada');
    }

    public function test_olvidar_validates_the_id(): void
    {
        $this->send('/olvidar');
        $this->assertReplied('Indica el ID');

        $this->send('/olvidar 99999', 8004);
        $this->assertReplied('No encontré la memoria #99999');
    }

    public function test_olvidar_cannot_touch_another_users_memory(): void
    {
        $other = $this->createAssistantUser('888');

        $foreign = app(MemoryService::class)->remember($other, [
            'content' => 'Dato ajeno',
            'category' => 'fact',
        ])['memory']['id'];

        $this->send("/olvidar {$foreign}");

        $this->assertReplied("No encontré la memoria #{$foreign}");
        $this->assertSame('active', Memory::findOrFail($foreign)->status);
    }

    public function test_help_lists_the_memory_commands(): void
    {
        $this->send('/help');

        $this->assertReplied('/memoria');
        $this->assertReplied('/olvidar');
    }
}
