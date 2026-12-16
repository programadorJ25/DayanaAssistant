<?php

namespace App\Services;

use App\Exceptions\DriveApiException;
use App\Exceptions\GoogleNotConnectedException;
use App\Models\DriveFile;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Support\DriveDestination;
use Carbon\CarbonImmutable;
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
 * Estructura en Drive (ver App\Support\DriveDestination):
 *   Dayana Assistant / <Área> / Gastos / <Año> / <NN - Mes> / <Viaje> / Comprobantes
 *   Dayana Assistant / <Área> / Servicios / <Cliente> / <Visita> / Fotografías
 *   Dayana Assistant / <Área> / Documentos generales
 *   Dayana Assistant / Pruebas
 * Sin 'destination' se usa la ruta anterior:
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
     *   destination?:DriveDestination,
     *   workspace?:string, project?:?string, category?:string,
     *   occurred_at?:mixed, idempotency_key?:?string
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

        $destination = $input['destination'] ?? null;

        if ($destination !== null && !$destination instanceof DriveDestination) {
            throw new InvalidArgumentException('Destino no válido.');
        }

        if ($destination) {
            $category = $destination->category;
            $workspace = $destination->workspace
                ? $this->tasks->getWorkspace($user, $destination->workspace)
                : null;
            $project = null;
            $segments = $this->destinationSegments($destination, $workspace);
            $leaf = $destination->leafName();
        } else {
            $category = $this->validateCategory((string) ($input['category'] ?? ''));
            $workspace = $this->tasks->getWorkspace($user, (string) ($input['workspace'] ?? ''));
            $project = $this->resolveProject($workspace, $input['project'] ?? null);
            $segments = $this->legacySegments($workspace, $project, $category);
            $leaf = $category;
        }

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
            $category,
            $destination ? $segments : null
        );

        $driveName = $this->driveName(
            $name,
            $leaf,
            $sha,
            $this->resolveDate($user, $input, $destination)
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
                $name, $driveName, $segments, $mime,
                strlen($contents), $sha, $contents
            );

            if ($record->status === DriveFile::UPLOADED) {
                return $record;
            }
        } elseif (!$record->temp_path || !$this->disk()->exists($record->temp_path)) {
            $record->update(['temp_path' => $this->stage($user, $contents)]);
        }

        return $this->upload($user, $record->fresh());
    }

    /**
     * Registro de una subida por la clave de idempotencia que se dio a store().
     */
    public function recordFor(User $user, string $givenKey): ?DriveFile
    {
        return DriveFile::where('user_id', $user->id)
            ->where('idempotency_key', $this->idempotencyKey($givenKey, '', null, null, ''))
            ->first();
    }

    /**
     * Cambia el destino de un archivo ya recibido (p. ej. cuando la fecha o
     * el viaje del gasto se corrigen). Si aún no se subió, solo cambia el
     * destino previsto; si ya está en Drive, lo mueve y renombra conservando
     * el mismo file_id.
     */
    public function relocate(User $user, DriveFile $record, DriveDestination $destination): DriveFile
    {
        $workspace = $destination->workspace
            ? $this->tasks->getWorkspace($user, $destination->workspace)
            : null;

        $segments = $this->destinationSegments($destination, $workspace);

        $newName = $this->driveName(
            $record->original_name,
            $destination->leafName(),
            $record->sha256,
            $this->resolveDate($user, [], $destination)
        );

        if (($record->drive_path ?? []) === $segments && $record->drive_name === $newName) {
            return $record;
        }

        if ($record->status !== DriveFile::UPLOADED) {
            $record->update([
                'drive_path' => $segments,
                'drive_name' => $newName,
                'workspace_id' => $workspace?->id,
                'category' => $destination->category,
            ]);

            return $record->fresh();
        }

        $folderId = $this->drive->ensureFolderPath($user, $segments);

        $this->drive->moveFile(
            $user,
            $record->drive_file_id,
            (string) $record->drive_folder_id,
            $folderId,
            $newName
        );

        $record->update([
            'drive_folder_id' => $folderId,
            'drive_path' => $segments,
            'drive_name' => $newName,
            'workspace_id' => $workspace?->id,
            'category' => $destination->category,
        ]);

        return $record->fresh();
    }

    /**
     * Contenido del comprobante: el temporal si aún existe; si no, Drive.
     */
    public function contents(User $user, DriveFile $record): string
    {
        if ($record->temp_path && $this->disk()->exists($record->temp_path)) {
            return (string) $this->disk()->get($record->temp_path);
        }

        if ($record->drive_file_id) {
            return $this->drive->downloadFile($user, $record->drive_file_id);
        }

        throw new RuntimeException('El comprobante no está disponible.');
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
                $this->upload($user, $record);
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

    protected function upload(User $user, DriveFile $record): DriveFile
    {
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
            return $this->doUpload($user, $record);
        } finally {
            $lock->release();
        }
    }

    protected function doUpload(User $user, DriveFile $record): DriveFile
    {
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

            // La ruta se fijó al crear el registro; los anteriores a la
            // jerarquía se calculan como antes.
            $names = $record->drive_path
                ?: $this->legacySegments(
                    $record->workspace,
                    $record->project,
                    $record->category
                );

            $remoteName = $record->drive_name ?: $record->original_name;

            try {
                $folderId = $this->drive->ensureFolderPath($user, $names);

                $result = $this->drive->uploadFile(
                    $user, $folderId, $remoteName,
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
                    $user, $folderId, $remoteName,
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
            try {
                // Descarta cambios a medio guardar (ids, uploaded_at): si la
                // confirmación falló, el registro queda "failed" y limpio; el
                // reintento encuentra el archivo en Drive por su marca.
                $record->refresh();
                $record->update([
                    'status' => DriveFile::FAILED,
                    'last_error' => mb_substr(
                        class_basename($e) . ': ' . $e->getMessage(), 0, 250
                    ),
                ]);
            } catch (\Throwable $inner) {
                // Base de datos caída: no se oculta el error original.
            }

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
        ?Workspace $workspace,
        ?Project $project,
        string $category,
        ?array $segments = null
    ): string {
        if ($given !== null && trim($given) !== '') {
            return mb_substr('k:' . hash('sha256', trim($given)), 0, 120);
        }

        // Mismo contenido en el mismo destino = mismo archivo.
        if ($segments !== null) {
            return 'd:' . hash('sha256', $sha . '|' . implode('/', $segments));
        }

        return 'h:' . hash('sha256', implode('|', [
            $sha, $workspace?->id ?? 0, $project?->id ?? 0, $category,
        ]));
    }

    // ------------------------------------------------------------
    // Rutas y nombres
    // ------------------------------------------------------------

    /**
     * @return string[]
     */
    protected function destinationSegments(
        DriveDestination $destination,
        ?Workspace $workspace
    ): array {
        $segments = [config('assistant.drive.root_folder', 'Dayana Assistant')];

        if ($workspace) {
            $segments[] = $workspace->name;
        }

        $segments = array_merge($segments, $destination->relative);

        if (count($segments) > 10) {
            throw new InvalidArgumentException('La ruta de carpetas es demasiado profunda.');
        }

        return $segments;
    }

    /**
     * Ruta anterior a la jerarquía (se conserva por compatibilidad).
     *
     * @return string[]
     */
    protected function legacySegments(
        ?Workspace $workspace,
        ?Project $project,
        string $category
    ): array {
        return [
            config('assistant.drive.root_folder', 'Dayana Assistant'),
            $workspace?->name ?? 'General',
            $project?->name ?? config('assistant.drive.general_project_folder', 'General'),
            $category,
        ];
    }

    /**
     * Fecha para el nombre del archivo. Una fecha de gasto se usa tal cual
     * (la misma que decide Año/Mes de las carpetas); no se desplaza por zona
     * horaria. Sin fecha, se usa "ahora" en la zona del usuario.
     */
    protected function resolveDate(User $user, array $input, ?DriveDestination $destination): CarbonImmutable
    {
        $tz = $user->timezone ?: config('app.timezone');
        $given = $input['occurred_at'] ?? null;

        if ($given instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($given)->setTimezone($tz);
        }

        if (is_string($given) && trim($given) !== '') {
            return CarbonImmutable::parse($given, $tz);
        }

        return $destination?->date ?? CarbonImmutable::now($tz);
    }

    /**
     * Nombre identificable en Drive; el original queda en MySQL.
     *   2026-12-16_comprobantes_ticket-gasolina_a1b2c3.jpg
     */
    protected function driveName(
        string $originalName,
        string $leaf,
        string $sha,
        CarbonImmutable $when
    ): string {
        $ext = mb_strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $base = Str::slug(pathinfo($originalName, PATHINFO_FILENAME));
        $base = $base !== '' ? mb_substr($base, 0, 60) : 'archivo';

        $leafSlug = Str::slug($leaf) ?: 'archivo';

        return $when->format('Y-m-d')
            . '_' . $leafSlug
            . '_' . $base
            . '_' . substr($sha, 0, 6)
            . '.' . $ext;
    }

    // ------------------------------------------------------------
    // Registro y temporal
    // ------------------------------------------------------------

    protected function createRecord(
        User $user, string $key, ?Workspace $workspace, ?Project $project,
        string $category, string $name, string $driveName, array $segments,
        string $mime, int $size, string $sha, string $contents
    ): DriveFile {
        $path = $this->stage($user, $contents);

        try {
            return DriveFile::create([
                'user_id' => $user->id,
                'idempotency_key' => $key,
                'workspace_id' => $workspace?->id,
                'project_id' => $project?->id,
                'category' => $category,
                'original_name' => $name,
                'drive_name' => $driveName,
                'drive_path' => $segments,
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
