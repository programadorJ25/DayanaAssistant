<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use App\Exceptions\TelegramApiException;
use RuntimeException;

class TelegramService
{
    protected string $token;

    public function __construct()
    {
        $this->token = (string) config('services.telegram.bot_token');

        if (empty($this->token)) {
            throw new TelegramApiException(
                'El token de Telegram no está configurado.'
            );
        }
    }

    /**
     * Ejecutar una petición a Telegram Bot API.
     */
    protected function request(
        string $method,
        array $data = []
    ): array {
        try {
            $response = Http::asJson()
                ->withOptions(['force_ip_resolve' => 'v4'])
                ->connectTimeout(10)
                ->timeout(45)
                ->post(
                    "https://api.telegram.org/bot{$this->token}/{$method}",
                    $data
                );
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            throw new TelegramApiException(
                'No fue posible establecer comunicación con Telegram.'
            );
        }

        $result = $response->json();

        if (
            !$response->successful() ||
            !is_array($result) ||
            !($result['ok'] ?? false)
        ) {
            throw new TelegramApiException(
                "Error de Telegram en {$method}. Código HTTP: "
                    . $response->status()
            );
        }

        return $result;
    }

    /**
     * Obtener información del bot.
     */
    public function getMe(): array
    {
        return $this->request('getMe');
    }

    /**
     * Obtener mensajes y actualizaciones pendientes.
     */
    public function getUpdates(
        ?int $offset = null,
        int $timeout = 0
    ): array {
        $data = [
            'timeout' => $timeout,
            'allowed_updates' => [
                'message',
                'callback_query',
            ],
        ];

        if ($offset !== null) {
            $data['offset'] = $offset;
        }

        return $this->request('getUpdates', $data);
    }

    /**
     * Enviar un mensaje a nuestro usuario autorizado.
     */
    public function sendMessage(
        int|string $chatId,
        string $text,
        array $options = []
    ): array {
        if (!$this->isAuthorized($chatId)) {
            throw new RuntimeException(
                'El destinatario no está autorizado.'
            );
        }

        return $this->request('sendMessage', array_merge(
            $options,
            [
                'chat_id' => $chatId,
                'text' => $text,
            ]
        ));
    }

    /**
     * Datos de un archivo enviado al bot (límite de Telegram: 20 MB).
     *
     * @return array{file_path:string,file_size:?int}
     */
    public function getFile(string $fileId): array
    {
        $result = $this->request('getFile', ['file_id' => $fileId]);

        $path = $result['result']['file_path'] ?? null;

        if (!$path || !is_string($path)) {
            throw new TelegramApiException('Telegram no entregó la ruta del archivo.');
        }

        return [
            'file_path' => $path,
            'file_size' => isset($result['result']['file_size'])
                ? (int) $result['result']['file_size']
                : null,
        ];
    }

    /**
     * Descargar el contenido de un archivo ya localizado con getFile().
     * El token solo viaja en la URL hacia Telegram; nunca se registra.
     */
    public function downloadFile(string $filePath): string
    {
        try {
            $response = Http::withOptions(['force_ip_resolve' => 'v4'])
                ->connectTimeout(10)
                ->timeout(60)
                ->get("https://api.telegram.org/file/bot{$this->token}/{$filePath}");
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            throw new TelegramApiException(
                'No fue posible descargar el archivo de Telegram.'
            );
        }

        if (!$response->successful()) {
            throw new TelegramApiException(
                'Telegram rechazó la descarga. Código HTTP: '
                    . $response->status()
            );
        }

        return $response->body();
    }

    /**
     * Responder a un botón (quita el indicador de carga).
     */
    public function answerCallbackQuery(string $callbackId, string $text = ''): array
    {
        return $this->request('answerCallbackQuery', array_filter([
            'callback_query_id' => $callbackId,
            'text' => $text !== '' ? mb_substr($text, 0, 190) : null,
        ], fn($v) => $v !== null));
    }

    /**
     * Quitar los botones de un mensaje (tras confirmar o descartar).
     */
    public function removeInlineKeyboard(int|string $chatId, int $messageId): array
    {
        return $this->request('editMessageReplyMarkup', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'reply_markup' => ['inline_keyboard' => []],
        ]);
    }

    /**
     * Validar si el usuario está autorizado.
     */
    public function isAuthorized(int|string $userId): bool
    {
        $allowedUserId = (string) config(
            'services.telegram.allowed_user_id'
        );

        return $allowedUserId !== ''
            && $allowedUserId === (string) $userId;
    }

    /**
     * Obtener información del webhook.
     */
    public function getWebhookInfo(): array
    {
        return $this->request('getWebhookInfo');
    }

    /**
     * Registrar el webhook.
     */

    public function setWebhook(string $url): array
    {
        $secret = (string) config(
            'services.telegram.webhook_secret'
        );

        if (!preg_match(
            '/\A[A-Za-z0-9_-]{1,256}\z/',
            $secret
        )) {
            throw new TelegramApiException(
                'El secreto del webhook no es válido.'
            );
        }

        if (
            !filter_var($url, FILTER_VALIDATE_URL) ||
            parse_url($url, PHP_URL_SCHEME) !== 'https'
        ) {
            throw new TelegramApiException(
                'El webhook requiere una URL HTTPS válida.'
            );
        }

        return $this->request('setWebhook', [
            'url' => $url,
            'secret_token' => $secret,

            // Una conexión simultánea para nuestra V0.1.
            'max_connections' => 1,

            // Conservar las actualizaciones pendientes.
            'drop_pending_updates' => false,

            'allowed_updates' => [
                'message',
                'callback_query',
            ],
        ]);
    }


    /**
     * Eliminar el webhook.
     */
    public function deleteWebhook(): array
    {
        return $this->request('deleteWebhook', [
            'drop_pending_updates' => false,
        ]);
    }
}
