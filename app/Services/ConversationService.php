<?php

namespace App\Services;

use App\Models\User;
use App\Models\ConversationMessage;
use App\Models\ConversationSummary;

class ConversationService
{
    /**
     * Tamaño de la ventana de mensajes recientes (configurable).
     */
    public function windowLimit(): int
    {
        return max(2, min(40, (int) config(
            'assistant.memory.window_messages',
            12
        )));
    }

    public function windowHours(): int
    {
        return max(1, min(168, (int) config(
            'assistant.memory.window_hours',
            24
        )));
    }

    protected function windowQuery(
        User $user,
        ?int $limit = null
    ) {
        return ConversationMessage::where(
            'user_id',
            $user->id
        )
            ->where(
                'created_at',
                '>=',
                now()->subHours($this->windowHours())
            )
            ->latest('id')
            ->limit($limit ?? $this->windowLimit());
    }

    public function history(
        User $user,
        ?int $limit = null
    ): array {
        return $this->windowQuery($user, $limit)
            ->get()
            ->reverse()
            ->map(fn ($message) => [
                'role' => $message->role,
                'content' => $message->content,
            ])
            ->values()
            ->all();
    }

    /**
     * IDs de los mensajes que hoy viajan en la ventana. Todo lo demás
     * es candidato a entrar en el resumen persistente.
     *
     * @return array<int,int>
     */
    public function windowIds(User $user): array
    {
        return $this->windowQuery($user)->pluck('id')->all();
    }

    public function save(
        User $user,
        string $role,
        string $content,
        int $updateId
    ): void {
        ConversationMessage::firstOrCreate([
            'user_id' => $user->id,
            'telegram_update_id' => $updateId,
            'role' => $role,
        ], [
            'content' => $content,
        ]);
    }

    public function savedResponse(
        User $user,
        int $updateId
    ): ?string {
        return ConversationMessage::where(
            'user_id',
            $user->id
        )
            ->where('telegram_update_id', $updateId)
            ->where('role', 'assistant')
            ->value('content');
    }

    public function clear(User $user): void
    {
        ConversationMessage::where(
            'user_id',
            $user->id
        )->delete();

        // El resumen persistente también es parte de la conversación.
        ConversationSummary::where(
            'user_id',
            $user->id
        )->delete();
    }
}
