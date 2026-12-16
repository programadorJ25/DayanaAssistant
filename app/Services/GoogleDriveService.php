<?php

namespace App\Services;

use App\Exceptions\DriveApiException;
use App\Models\DriveFolder;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Capa de acceso a Google Drive (permiso drive.file).
 *
 * Reutilizable por gastos, bitácoras, evidencias y reportes.
 * - Las carpetas se crean una sola vez (búsqueda previa + caché local).
 * - Las subidas llevan una marca propia (appProperties) para que un
 *   reintento tras un timeout encuentre el archivo en lugar de duplicarlo.
 * - Nunca se comparte con "cualquiera con el enlace".
 */
class GoogleDriveService
{
    public const FILES_URL = 'https://www.googleapis.com/drive/v3/files';
    public const UPLOAD_URL = 'https://www.googleapis.com/upload/drive/v3/files';
    public const FOLDER_MIME = 'application/vnd.google-apps.folder';
    public const FILE_FIELDS = 'id,name,parents,webViewLink,size,mimeType,md5Checksum';

    public function __construct(
        protected GoogleOAuthService $oauth
    ) {}

    // ------------------------------------------------------------
    // Carpetas
    // ------------------------------------------------------------

    /**
     * Asegura la ruta de carpetas y devuelve el id de la última.
     * Idempotente: no crea duplicados aunque se llame varias veces.
     *
     * @param string[] $names p. ej. ['Dayana Assistant','TERMSA','General','gastos']
     */
    public function ensureFolderPath(User $user, array $names): string
    {
        $parentId = 'root';
        $path = '';

        foreach ($names as $name) {
            $name = $this->cleanName($name);
            $path .= ($path === '' ? '' : '/') . $name;
            $hash = hash('sha256', mb_strtolower($path));

            $cached = DriveFolder::where('user_id', $user->id)
                ->where('path_hash', $hash)
                ->first();

            if ($cached) {
                $parentId = $cached->folder_id;

                continue;
            }

            $lock = Cache::lock("drive-folder:{$user->id}:{$hash}", 30);

            try {
                $lock->block(15);
            } catch (\Throwable $e) {
                throw new DriveApiException(
                    'Hay otra operación creando esa carpeta; intenta de nuevo.',
                    null,
                    true
                );
            }

            try {
                // Otro proceso pudo crearla mientras esperábamos.
                $cached = DriveFolder::where('user_id', $user->id)
                    ->where('path_hash', $hash)
                    ->first();

                if ($cached) {
                    $parentId = $cached->folder_id;

                    continue;
                }

                $folderId = $this->findFolder($user, $name, $parentId)
                    ?? $this->createFolder($user, $name, $parentId);

                DriveFolder::create([
                    'user_id' => $user->id,
                    'path_hash' => $hash,
                    'path' => $path,
                    'folder_id' => $folderId,
                    'parent_folder_id' => $parentId === 'root'
                        ? null
                        : $parentId,
                ]);

                $parentId = $folderId;
            } finally {
                $lock->release();
            }
        }

        return $parentId;
    }

    /**
     * Olvida las carpetas guardadas (p. ej. si se borraron en Drive).
     */
    public function forgetFolderCache(User $user): void
    {
        DriveFolder::where('user_id', $user->id)->delete();
    }

    protected function findFolder(User $user, string $name, string $parentId): ?string
    {
        $q = "name = '" . $this->escape($name) . "'"
            . " and mimeType = '" . self::FOLDER_MIME . "'"
            . " and '" . $this->escape($parentId) . "' in parents"
            . ' and trashed = false';

        $response = $this->send($user, 'GET', self::FILES_URL, [
            'query' => [
                'q' => $q,
                'fields' => 'files(id,name)',
                'pageSize' => 1,
                'spaces' => 'drive',
            ],
        ]);

        return $response->json('files.0.id');
    }

    protected function createFolder(User $user, string $name, string $parentId): string
    {
        $response = $this->send($user, 'POST', self::FILES_URL, [
            'query' => ['fields' => 'id'],
            'json' => [
                'name' => $name,
                'mimeType' => self::FOLDER_MIME,
                'parents' => [$parentId],
            ],
        ]);

        $id = $response->json('id');

        if (!$id) {
            throw new DriveApiException('Google no devolvió la carpeta.');
        }

        return $id;
    }

    // ------------------------------------------------------------
    // Archivos
    // ------------------------------------------------------------

    /**
     * Sube un archivo sin duplicar: si ya existe uno con la misma marca
     * en esa carpeta (reintento tras timeout), lo devuelve.
     *
     * @return array{file_id:string,folder_id:string,web_view_link:?string,name:string,existing:bool}
     */
    public function uploadFile(
        User $user,
        string $folderId,
        string $name,
        string $mimeType,
        string $contents,
        string $idempotencyKey
    ): array {
        $attempts = max(1, (int) config('assistant.drive.retries', 3));
        $last = null;

        for ($i = 0; $i < $attempts; $i++) {
            if ($i > 0) {
                $this->backoff($i);
            }

            try {
                // Antes de enviar: ¿una subida anterior ya llegó a Drive?
                $found = $this->findByKey($user, $folderId, $idempotencyKey);

                if ($found) {
                    return $this->summarize($found, $folderId, true);
                }

                $created = $this->postMultipart(
                    $user,
                    $folderId,
                    $name,
                    $mimeType,
                    $contents,
                    $idempotencyKey
                );

                return $this->summarize($created, $folderId, false);
            } catch (DriveApiException $e) {
                $last = $e;

                if (!$e->retryable) {
                    throw $e;
                }
            }
        }

        throw $last ?? new DriveApiException('No se pudo subir el archivo.');
    }

    protected function findByKey(User $user, string $folderId, string $key): ?array
    {
        $q = "appProperties has { key='dayana_key' and value='"
            . $this->escape($key) . "' }"
            . " and '" . $this->escape($folderId) . "' in parents"
            . ' and trashed = false';

        $response = $this->send($user, 'GET', self::FILES_URL, [
            'query' => [
                'q' => $q,
                'fields' => 'files(' . self::FILE_FIELDS . ')',
                'pageSize' => 1,
            ],
        ]);

        return $response->json('files.0');
    }

    protected function postMultipart(
        User $user,
        string $folderId,
        string $name,
        string $mimeType,
        string $contents,
        string $key
    ): array {
        $boundary = 'dayana_' . bin2hex(random_bytes(12));

        $metadata = json_encode([
            'name' => $name,
            'parents' => [$folderId],
            'appProperties' => ['dayana_key' => $key],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $body = "--{$boundary}\r\n"
            . "Content-Type: application/json; charset=UTF-8\r\n\r\n"
            . $metadata . "\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: {$mimeType}\r\n\r\n"
            . $contents . "\r\n"
            . "--{$boundary}--";

        $response = $this->send($user, 'POST', self::UPLOAD_URL, [
            'query' => [
                'uploadType' => 'multipart',
                'fields' => self::FILE_FIELDS,
            ],
            'body' => $body,
            'content_type' => "multipart/related; boundary={$boundary}",
            'retries' => 1,
        ]);

        $json = $response->json();

        if (!is_array($json) || empty($json['id'])) {
            throw new DriveApiException('Google no devolvió el archivo.');
        }

        return $json;
    }

    protected function summarize(array $file, string $folderId, bool $existing): array
    {
        return [
            'file_id' => $file['id'],
            'folder_id' => $file['parents'][0] ?? $folderId,
            'web_view_link' => $file['webViewLink'] ?? null,
            'name' => $file['name'] ?? '',
            'mime_type' => $file['mimeType'] ?? null,
            'size' => isset($file['size']) ? (int) $file['size'] : null,
            'md5' => $file['md5Checksum'] ?? null,
            'existing' => $existing,
        ];
    }

    /**
     * Mueve (y opcionalmente renombra) un archivo de la aplicación.
     * El id del archivo no cambia. Es idempotente: repetirlo no duplica.
     *
     * @return array<string,mixed>
     */
    public function moveFile(
        User $user,
        string $fileId,
        string $fromFolderId,
        string $toFolderId,
        ?string $newName = null
    ): array {
        $response = $this->send($user, 'PATCH',
            self::FILES_URL . '/' . rawurlencode($fileId),
            [
                'query' => [
                    'addParents' => $toFolderId,
                    'removeParents' => $fromFolderId,
                    'fields' => self::FILE_FIELDS,
                ],
                'json' => $newName !== null ? ['name' => $newName] : (object) [],
            ]
        );

        return (array) $response->json();
    }

    /**
     * Metadatos que Drive tiene del archivo (tamaño, MIME, MD5).
     *
     * @return array<string,mixed>
     */
    public function fileMetadata(User $user, string $fileId): array
    {
        $response = $this->send($user, 'GET',
            self::FILES_URL . '/' . rawurlencode($fileId),
            ['query' => ['fields' => self::FILE_FIELDS]]
        );

        return (array) $response->json();
    }

    /**
     * Descarga el contenido (para verificar integridad).
     */
    public function downloadFile(User $user, string $fileId): string
    {
        return $this->send($user, 'GET',
            self::FILES_URL . '/' . rawurlencode($fileId),
            ['query' => ['alt' => 'media']]
        )->body();
    }

    // ------------------------------------------------------------
    // Compartir (solo lectura, por correo)
    // ------------------------------------------------------------

    /**
     * Da permiso de LECTURA a una persona concreta. Nunca publica el
     * archivo: no existe ruta para "anyone" ni "domain".
     *
     * @return string id del permiso
     */
    public function shareReadOnly(User $user, string $fileId, string $email): string
    {
        $email = trim($email);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException(
                'Indica un correo válido para compartir.'
            );
        }

        $response = $this->send($user, 'POST',
            self::FILES_URL . '/' . rawurlencode($fileId) . '/permissions',
            [
                'query' => [
                    'sendNotificationEmail' => config('assistant.drive.notify_on_share')
                        ? 'true' : 'false',
                    'fields' => 'id',
                ],
                'json' => [
                    'type' => 'user',
                    'role' => 'reader',
                    'emailAddress' => $email,
                ],
            ]
        );

        return (string) $response->json('id');
    }

    // ------------------------------------------------------------
    // HTTP con reintentos y renovación de token
    // ------------------------------------------------------------

    /**
     * @param array{query?:array,json?:array,body?:string,content_type?:string,retries?:int} $options
     */
    protected function send(
        User $user,
        string $method,
        string $url,
        array $options = []
    ): Response {
        // La subida usa retries=1: reintenta el bucle de uploadFile(), que
        // antes de cada envío busca si el archivo ya llegó a Drive.
        $attempts = max(1, (int) (
            $options['retries'] ?? config('assistant.drive.retries', 3)
        ));
        $refreshed = false;
        $forceRefresh = false;

        for ($i = 0; $i < $attempts; $i++) {
            if ($i > 0) {
                $this->backoff($i);
            }

            $token = $this->oauth->accessToken($user, $forceRefresh);
            $forceRefresh = false;

            try {
                $response = $this->request($token, $method, $url, $options);
            } catch (ConnectionException $e) {
                if ($i === $attempts - 1) {
                    throw new DriveApiException(
                        'Sin conexión con Google Drive.',
                        null,
                        true
                    );
                }

                continue;
            }

            $status = $response->status();

            if ($response->successful()) {
                return $response;
            }

            // Token vencido o revocado: renovar una sola vez.
            if ($status === 401 && !$refreshed) {
                $refreshed = true;
                $forceRefresh = true;
                $i--; // no gasta un reintento

                continue;
            }

            if ($this->isRetryable($response)) {
                if ($i === $attempts - 1) {
                    throw new DriveApiException(
                        "Google Drive no respondió bien (HTTP {$status}).",
                        $status,
                        true
                    );
                }

                continue;
            }

            throw new DriveApiException(
                "Google Drive rechazó la operación (HTTP {$status}).",
                $status,
                false
            );
        }

        throw new DriveApiException('Google Drive no respondió.', null, true);
    }

    protected function request(
        string $token,
        string $method,
        string $url,
        array $options
    ): Response {
        $client = Http::withToken($token)
            ->acceptJson()
            ->connectTimeout((int) config('assistant.drive.connect_timeout', 10))
            ->timeout((int) config('assistant.drive.timeout', 60));

        $query = $options['query'] ?? [];

        if (isset($options['body'])) {
            $client = $client->withBody(
                $options['body'],
                $options['content_type'] ?? 'application/octet-stream'
            );
        }

        return match (strtoupper($method)) {
            'GET' => $client->get($url, $query),
            'POST' => isset($options['body'])
                ? $client->post($url . '?' . http_build_query($query))
                : $client->post(
                    $url . ($query ? '?' . http_build_query($query) : ''),
                    $options['json'] ?? []
                ),
            'PATCH' => $client->patch(
                $url . ($query ? '?' . http_build_query($query) : ''),
                $options['json'] ?? []
            ),
            default => throw new InvalidArgumentException('Método no soportado.'),
        };
    }

    protected function isRetryable(Response $response): bool
    {
        $status = $response->status();

        if ($status === 429 || $status >= 500) {
            return true;
        }

        if ($status === 403) {
            $reason = $response->json('error.errors.0.reason');

            return in_array($reason, [
                'rateLimitExceeded',
                'userRateLimitExceeded',
            ], true);
        }

        return false;
    }

    protected function backoff(int $attempt): void
    {
        $ms = (int) config('assistant.drive.retry_ms', 500);

        if ($ms > 0) {
            usleep($ms * 1000 * (2 ** ($attempt - 1)));
        }
    }

    protected function escape(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
    }

    protected function cleanName(string $name): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', ' ', $name) ?? '';
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        if ($name === '') {
            throw new InvalidArgumentException('Nombre de carpeta vacío.');
        }

        return mb_substr($name, 0, 120);
    }
}
