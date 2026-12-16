<?php

namespace App\Services;

use App\Exceptions\AiBudgetExceededException;
use App\Exceptions\DriveApiException;
use App\Exceptions\ExtractionFailedException;
use App\Exceptions\GoogleNotConnectedException;
use App\Exceptions\OpenAIUnavailableException;
use App\Exceptions\TelegramApiException;
use App\Support\ErrorCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDOException;
use Throwable;

/**
 * Gestión centralizada de errores.
 *
 * - classify(): excepción -> código estable del catálogo.
 * - report():   registra el detalle técnico SANITIZADO en el log y devuelve
 *               código + referencia + texto breve para el usuario.
 * - format():   arma el mensaje de Telegram (sin stacktraces, SQL, tokens ni
 *               variables de entorno).
 */
class ErrorReporter
{
    public function classify(Throwable $e): string
    {
        return match (true) {
            $e instanceof AiBudgetExceededException => ErrorCatalog::AI_BUDGET,
            $e instanceof OpenAIUnavailableException => ErrorCatalog::AI_UNAVAILABLE,
            $e instanceof GoogleNotConnectedException => ErrorCatalog::DRIVE_DISCONNECTED,
            $e instanceof DriveApiException => in_array($e->getCode(), [401, 403], true)
                || in_array($e->status ?? null, [401, 403], true)
                ? ErrorCatalog::DRIVE_DISCONNECTED
                : ErrorCatalog::DRIVE_SAVE,
            $e instanceof ExtractionFailedException => ErrorCatalog::OCR,
            $e instanceof TelegramApiException => ErrorCatalog::TELEGRAM,
            $e instanceof QueryException, $e instanceof PDOException => ErrorCatalog::DB,
            $e instanceof ConnectionException => ErrorCatalog::AI_UNAVAILABLE,
            $e instanceof InvalidArgumentException => ErrorCatalog::VALIDATION,
            default => ErrorCatalog::INTERNAL,
        };
    }

    /**
     * Registra el error y devuelve lo necesario para responder.
     *
     * @param array<string,mixed> $context update_id, user_id, operation…
     * @return array{code:string,ref:string,category:string,retryable:bool,message:string}
     */
    public function report(Throwable $e, array $context = [], ?string $code = null): array
    {
        $code ??= $this->classify($e);
        $entry = ErrorCatalog::get($code);
        $ref = strtoupper(Str::random(6));

        // Los errores de validación son mensajes pensados para el usuario;
        // los demás solo dejan clase y código (nunca SQL ni el mensaje crudo).
        $detail = $e instanceof QueryException || $e instanceof PDOException
            ? 'sqlstate=' . (string) $e->getCode()
            : $this->sanitize($e->getMessage());

        Log::warning('Dayana error', [
            'code' => $code,
            'category' => $entry['category'],
            'ref' => $ref,
            'exception' => get_class($e),
            'detail' => $detail,
            'context' => $this->safeContext($context),
            'at' => now()->toIso8601String(),
        ]);

        return [
            'code' => $code,
            'ref' => $ref,
            'category' => $entry['category'],
            'retryable' => $entry['retryable'],
            'message' => $this->format($code, $ref, [
                'detail' => $e instanceof InvalidArgumentException ? $e->getMessage() : null,
            ]),
        ];
    }

    /**
     * Mensaje para Telegram. $parts admite: state, completed[], failed[],
     * pending[], detail.
     *
     * @param array<string,mixed> $parts
     */
    public function format(string $code, string $ref, array $parts = []): string
    {
        $entry = ErrorCatalog::get($code);

        $lines = ['⚠️ ' . $entry['message']];

        if (!empty($parts['detail'])) {
            $lines[] = (string) $parts['detail'];
        }

        if (!empty($parts['state'])) {
            $lines[] = (string) $parts['state'];
        }

        foreach ([
            'completed' => '✅ Completado',
            'failed' => '❌ No se pudo',
            'pending' => '⏳ Pendiente',
        ] as $key => $title) {
            $items = array_values(array_filter((array) ($parts[$key] ?? []), 'strlen'));

            if ($items) {
                $lines[] = "\n{$title}:";

                foreach (array_slice($items, 0, 15) as $item) {
                    $lines[] = "• {$item}";
                }

                if (count($items) > 15) {
                    $lines[] = '• … y ' . (count($items) - 15) . ' más';
                }
            }
        }

        $lines[] = "\n" . $entry['action'];
        $lines[] = "Código: {$code} · Ref: {$ref}";

        return implode("\n", $lines);
    }

    /**
     * Quita tokens, claves y credenciales de un texto antes de registrarlo.
     */
    public function sanitize(string $text): string
    {
        $patterns = [
            '/\b\d{6,}:[A-Za-z0-9_-]{20,}\b/' => '[telegram-token]',
            '/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i' => 'Bearer [oculto]',
            '/\bsk-[A-Za-z0-9_-]{8,}/' => '[api-key]',
            '/\bya29\.[A-Za-z0-9._-]+/' => '[google-token]',
            '/\b(password|passwd|secret|token|api[_-]?key|authorization)\s*[=:]\s*\S+/i' => '$1=[oculto]',
            '/\b(select|insert|update|delete)\b[^\n]{0,400}/i' => '[sql omitido]',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        return mb_substr($text, 0, 300);
    }

    /**
     * @param array<string,mixed> $context
     * @return array<string,scalar|null>
     */
    protected function safeContext(array $context): array
    {
        $safe = [];

        foreach ($context as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $safe[(string) $key] = is_string($value) ? $this->sanitize($value) : $value;
            }
        }

        return $safe;
    }
}
