<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Models\Workspace;

/**
 * Datos y configuración de prueba. Nada de credenciales reales:
 * todas las llamadas externas se simulan con Http::fake().
 */
trait CreatesAssistantUser
{
    protected function configureAssistant(): void
    {
        config([
            'services.telegram.bot_token' => '123456:TEST-TOKEN',
            'services.telegram.allowed_user_id' => '111',
            'services.telegram.webhook_secret' => 'test-secret',
            'services.telegram.mode' => 'webhook',
            'services.openai.api_key' => 'test-openai-key',
            'assistant.ai.enabled' => true,
            'assistant.ai.daily_budget_usd' => 0.50,
            'assistant.ai.monthly_budget_usd' => 5.00,
            // Valor efectivo del VPS.
            'queue.connections.database.retry_after' => 660,
        ]);
    }

    protected function createAssistantUser(
        string $telegramId = '111'
    ): User {
        $user = User::create([
            'name' => 'Usuario de prueba',
            'email' => "telegram-{$telegramId}@example.test",
            'password' => 'password-de-prueba',
            'telegram_user_id' => $telegramId,
            'timezone' => 'America/Mexico_City',
        ]);

        $workspace = Workspace::firstOrCreate(
            ['slug' => 'termsa'],
            ['name' => 'TERMSA', 'is_active' => true]
        );

        $user->workspaces()->attach(
            $workspace->id,
            ['role' => 'owner']
        );

        return $user;
    }

    /**
     * Asegurar que el usuario pertenezca a un área (jh, termsa, personal).
     */
    protected function joinWorkspace(
        User $user,
        string $slug
    ): Workspace {
        $workspace = Workspace::firstOrCreate(
            ['slug' => $slug],
            ['name' => strtoupper($slug), 'is_active' => true]
        );

        $user->workspaces()->syncWithoutDetaching([
            $workspace->id => ['role' => 'owner'],
        ]);

        return $workspace;
    }

    protected function telegramUpdate(
        int $updateId,
        string $text = '/ping',
        int $userId = 111,
        string $chatType = 'private'
    ): array {
        return [
            'update_id' => $updateId,
            'message' => [
                'message_id' => $updateId,
                'from' => ['id' => $userId],
                'chat' => ['id' => $userId, 'type' => $chatType],
                'text' => $text,
            ],
        ];
    }

    protected function telegramOk(): array
    {
        return ['ok' => true, 'result' => []];
    }
}
