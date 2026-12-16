<?php

namespace App\Services;

use App\Exceptions\DriveApiException;
use App\Exceptions\GoogleNotConnectedException;
use App\Models\DriveFile;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Capa de almacenamiento transversal (gastos, bitácoras, evidencias,
 * reportes): valida, guarda un temporal privado, sube a Drive y solo
 * borra el temporal cuando la subida y el registro están confirmados.
 *
 * Estructura en Drive:
 *   Dayana Assistant / <Área> / <Proyecto|General> / <categoría>
 */
class DriveStorageService
{
    public function __construct(
        protected GoogleDriveService $drive,
        protected GoogleOAuthService $oauth,
        protected TaskService $tasks
    ) {}

    protected function disk()
    {
        return Storage::disk('drive_temp');
    }

    /**
     * @param array{
     *   contents?:string, path?:string, name:string,
     *   workspace:string, project?:?string, category:string,
     *   idempotency_key?:?string
     * } $input
     */
    public function store(User $user, array $input): DriveFile
    {
        if (!config('assistant.drive.enabled', true)) {
            throw new RuntimeException('El almacenamiento en Drive está desactivado.');
        }

        if (!$this->oauth->isConnected($user)) {
            throw new GoogleNotConnectedException(
                'Google Drive no está conectado. Usa /drive conectar.'
            );
        }

        $contents = $this->readContents($input);
        $category = $this->validateCategory((string) ($input['category'] ?? ''));
        $workspace = $this->tasks->getWorkspace($user, (string) ($input['workspace'] ?? ''));
        $project = $this->resolveProject($workspace, $input['project'] ?? null);

        [$name, $mime] = $this->validateFile(
            (string) ($input['name'] ?? ''),
            $contents
        );

        $sha = hash('sha256', $contents);

        $key = $this->idempotencyKey(
            $input['idempotency_key'] ?? null,
            $sha,
            $workspace,
            $project,
            $category
        );

        $record = DriveFile::where('user_id', $user->id)
            ->where('idempotency_key', $key)
            ->first();

        // Ya subido y confirmado: no se vuelve a tocar Drive.
        if ($record?->status === DriveFile::UPLOADED) {
            return $record;
        }

        if (!$record) {
            $record = $this->createRecord(
                $user, $key, $workspace, $project, $category,
                $name, $mime, strlen($contents), $sha, $contents
            );

            if ($record->status === DriveFile::UPLOADED) {
                return $record;
            }
        } elseif (!$record->temp_path || !$this->disk()->exists($record->temp_path)) {
            $record->update(['temp_path' => $this->stage($user, $contents)]);
        }

        return $this->upload($user, $record->fresh(), $workspace, $project);
    }

    /**
     * Reintenta las subidas que quedaron pendientes o fallidas
     * (con su temporal intacto). Devuelve cuántas se completaron.
     */
    public function retryPending(User $user, int $limit = 20): int
    {
        $done = 0;

        $records = DriveFile::where('user_id', $user->id)
            ->whereIn('status', [DriveFile::PENDING, DriveFile::FAILED, DriveFile::UPLOADING])
            ->whereNotNull('temp_path')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($records as $record) {
            if (!$this->disk()->exists($record->temp_path)) {
                $record->update([
                    'status' => DriveFile::FAILED,
                    'last_error' => 'Falta el archivo temporal.',
                ]);

                continue;
            }

            try {
                $this->upload(
                    $user,
                    $record,
                    $record->workspace ?? throw new RuntimeException('Sin área.'),
                    $record->project
                );
                $done++;
            } catch (GoogleNotConnectedException $e) {
                break; // sin conexión no tiene caso seguir
            } catch (\Throwable $e) {
                continue;
            }
        }

        return $done;
    }

    // ------------------------------------------------------------
    // Subida
    // ------------------------------------------------------------

    protected function upload(
        User $user,
        DriveFile $record,
        Workspace $workspace,
        ?Project $project
    ): DriveFile {
        // Una sola subida a la vez por archivo.
        $lock = \Illuminate\Support\Facades\Cache::lock(
            'drive-upload:' . $user->id . ':' . $record->id,
            180
        );

        if (!$lock->get()) {
            throw new DriveApiException(
                'Ese archivo ya se está subiendo.',
                null,
                true
            );
        }

        try {
            return $this->doUpload($user, $record, $workspace, $project);
        } finally {
            $lock->release();
        }
    }

    protected function doUpload(
        User $user,
        DriveFile $record,
        Workspace $workspace,
        ?Project $project
    ): DriveFile {
        $record->refresh();

        if ($record->status === DriveFile::UPLOADED) {
            return $record;
        }

        $record->update([
            'status' => DriveFile::UPLOADING,
            'attempts' => $record->attempts + 1,
        ]);

        try {
            $contents = $this->disk()->get($record->temp_path);

            if ($contents === null || $contents === false
                || hash('sha256', $contents) !== $record->sha256) {
                throw new RuntimeException('El temporal no coincide con el original.');
            }

            $names = [
                config('assistant.drive.root_folder', 'Dayana Assistant'),
                $workspace->name,
                $project?->name ?? config('assistant.drive.general_project_folder', 'General'),
                $record->category,
            ];

            try {
                $folderId = $this->drive->ensureFolderPath($user, $names);

                $result = $this->drive->uploadFile(
                    $user, $folderId, $record->original_name,
                    $record->mime_type, $contents, $record->idempotency_key
                );
            } catch (DriveApiException $e) {
                // Carpeta borrada a mano en Drive: se reconstruye una vez.
                if ($e->status !== 404) {
                    throw $e;
                }

                $this->drive->forgetFolderCache($user);
                $folderId = $this->drive->ensureFolderPath($user, $names);

                $result = $this->drive->uploadFile(
                    $user, $folderId, $record->original_name,
                    $record->mime_type, $contents, $record->idempotency_key
                );
            }

            // Confirmar el registro ANTES de borrar el temporal.
            $record->update([
                'status' => DriveFile::UPLOADED,
                'drive_file_id' => $result['file_id'],
                'drive_folder_id' => $result['folder_id'],
                'web_view_link' => $result['web_view_link'],
                'uploaded_at' => now(),
                'last_error' => null,
            ]);

            $confirmed = $record->fresh();

            if ($confirmed->status === DriveFile::UPLOADED
                && $confirmed->drive_file_id === $result['file_id']) {
                $this->disk()->delete($record->temp_path);
                $confirmed->update(['temp_path' => null]);
            }

            return $confirmed->fresh();
        } catch (\Throwable $e) {
            $record->update([
                'status' => DriveFile::FAILED,
                'last_error' => mb_substr(
                    class_basename($e) . ': ' . $e->getMessage(), 0, 250
                ),
            ]);

            Log::warning('Dayana Drive upload failed', [
                'drive_file_id' => $record->id,
                'type' => get_class($e),
            ]);

            throw $e;
        }
    }

    // ------------------------------------------------------------
    // Validaciones
    // ------------------------------------------------------------

    protected function readContents(array $input): string
    {
        if (isset($input['contents'])) {
            $contents = (string) $input['contents'];
        } elseif (!empty($input['path'])) {
            $path = (string) $input['path'];

            if (!is_file($path) || !is_readable($path)) {
                throw new InvalidArgumentException('No pude leer el archivo.');
            }

            $max = $this->maxBytes();

            if (filesize($path) > $max) {
                throw new InvalidArgumentException($this->tooBig());
            }

            $contents = (string) file_get_contents($path);
        } else {
            throw new InvalidArgumentException('No recibí el archivo.');
        }

        if ($contents === '') {
            throw new InvalidArgumentException('El archivo está vacío.');
        }

        if (strlen($contents) > $this->maxBytes()) {
            throw new InvalidArgumentException($this->tooBig());
        }

        return $contents;
    }

    protected function maxBytes(): int
    {
        return max(1, (int) config('assistant.drive.max_mb', 20)) * 1024 * 1024;
    }

    protected function tooBig(): string
    {
        return 'El archivo supera el máximo de '
            . (int) config('assistant.drive.max_mb', 20) . ' MB.';
    }

    protected function validateCategory(string $category): string
    {
        $category = mb_strtolower(trim($category));

        if (!in_array($category, config('assistant.drive.categories', []), true)) {
            throw new InvalidArgumentException(
                'Categoría no válida. Usa: '
                . implode(', ', config('assistant.drive.categories', [])) . '.'
            );
        }

        return $category;
    }

    /**
     * @return array{0:string,1:string} nombre limpio y tipo MIME real
     */
    protected function validateFile(string $name, string $contents): array
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F<>:"|?*]+/u', '_', $name) ?? '';
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '', " .");

        $ext = mb_strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $allowed = config('assistant.drive.allowed_types', []);

        if ($ext === '' || !isset($allowed[$ext])) {
            throw new InvalidArgumentException(
                'Tipo de archivo no permitido. Acepto: '
                . implode(', ', array_keys($allowed)) . '.'
            );
        }

        // El tipo se decide por el CONTENIDO, no por el nombre.
        $detected = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: '';

        if (!in_array($detected, $allowed[$ext], true)) {
            throw new InvalidArgumentException(
                'El contenido no corresponde a un archivo .' . $ext . '.'
            );
        }

        $base = pathinfo($name, PATHINFO_FILENAME);
        $base = mb_substr($base === '' ? 'archivo' : $base, 0, 120);

        return [$base . '.' . $ext, $detected === 'application/zip'
            ? $this->officeMime($ext)
            : $detected];
    }

    protected function officeMime(string $ext): string
    {
        return match ($ext) {
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            default => 'application/zip',
        };
    }

    protected function resolveProject(Workspace $workspace, ?string $name): ?Project
    {
        if ($name === null || trim($name) === '') {
            return null;
        }

        $wanted = mb_strtolower(trim($name));

        $project = $workspace->projects()->get()
            ->first(fn($p) => mb_strtolower($p->name) === $wanted);

        if (!$project) {
            throw new InvalidArgumentException(
                "No encontré el proyecto «{$name}» en {$workspace->slug}."
            );
        }

        return $project;
    }

    protected function idempotencyKey(
        ?string $given,
        string $sha,
        Workspace $workspace,
        ?Project $project,
        string $category
    ): string {
        if ($given !== null && trim($given) !== '') {
            return mb_substr('k:' . hash('sha256', trim($given)), 0, 120);
        }

        // Mismo contenido en el mismo destino = mismo archivo.
        return 'h:' . hash('sha256', implode('|', [
            $sha, $workspace->id, $project?->id ?? 0, $category,
        ]));
    }

    // ------------------------------------------------------------
    // Registro y temporal
    // ------------------------------------------------------------

    protected function createRecord(
        User $user, string $key, Workspace $workspace, ?Project $project,
        string $category, string $name, string $mime, int $size,
        string $sha, string $contents
    ): DriveFile {
        $path = $this->stage($user, $contents);

        try {
            return DriveFile::create([
                'user_id' => $user->id,
                'idempotency_key' => $key,
                'workspace_id' => $workspace->id,
                'project_id' => $project?->id,
                'category' => $category,
                'original_name' => $name,
                'mime_type' => $mime,
                'size_bytes' => $size,
                'sha256' => $sha,
                'temp_path' => $path,
                'status' => DriveFile::PENDING,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // Otra petición creó el mismo registro: se usa ese.
            $this->disk()->delete($path);

            return DriveFile::where('user_id', $user->id)
                ->where('idempotency_key', $key)
                ->firstOrFail();
        }
    }

    protected function stage(User $user, string $contents): string
    {
        // Nombre aleatorio: nada del usuario forma parte de la ruta.
        $path = $user->id . '/' . Str::uuid() . '.bin';

        $this->disk()->put($path, $contents);

        return $path;
    }
}
