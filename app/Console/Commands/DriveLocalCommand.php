<?php

namespace App\Console\Commands;

use App\Models\DriveFile;
use App\Models\GoogleConnection;
use App\Models\User;
use App\Services\DriveStorageService;
use App\Services\GoogleDriveService;
use App\Services\GoogleOAuthService;
use App\Support\DriveDestination;
use App\Support\SampleImage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Pruebas locales de Google Drive SIN usar el bot de Telegram.
 *
 *   php artisan drive:local link     enlace firmado para conectar (10 min)
 *   php artisan drive:local status   estado y comprobación de cifrado
 *   php artisan drive:local upload   sube un PNG de prueba dos veces
 *
 * Se niega a correr con APP_ENV=production (el VPS no se toca).
 */
class DriveLocalCommand extends Command
{
    protected $signature = 'drive:local
        {action : link|status|upload}
        {--file= : con upload, ruta de un JPEG/PNG real a subir}
        {--kind=test : con upload: test|expense|service|general}
        {--workspace= : con upload, área (por defecto la primera activa)}
        {--new : con upload, fuerza un archivo nuevo (otra clave)}';

    protected $description = 'Prueba local de Google Drive (sin Telegram).';

    public function handle(
        GoogleOAuthService $oauth,
        DriveStorageService $storage,
        GoogleDriveService $drive
    ): int
    {
        if (app()->environment('production')) {
            $this->error('Este comando no corre con APP_ENV=production.');

            return self::FAILURE;
        }

        $user = User::where(
            'telegram_user_id',
            (string) config('services.telegram.allowed_user_id')
        )->first();

        if (!$user) {
            $this->error('No encuentro al usuario administrador (TELEGRAM_ALLOWED_USER_ID).');

            return self::FAILURE;
        }

        return match ($this->argument('action')) {
            'link' => $this->link($oauth, $user),
            'status' => $this->status($oauth, $user),
            'upload' => $this->upload($oauth, $storage, $drive, $user),
            default => $this->invalidAction(),
        };
    }

    protected function invalidAction(): int
    {
        $this->error('Acción no válida. Usa link, status o upload.');

        return self::FAILURE;
    }

    protected function link(GoogleOAuthService $oauth, User $user): int
    {
        if (!$oauth->configured()) {
            $this->error('Faltan GOOGLE_CLIENT_ID, GOOGLE_CLIENT_SECRET o GOOGLE_REDIRECT_URI en .env.');

            return self::FAILURE;
        }

        $this->line('APP_URL: ' . config('app.url'));
        $this->line('Redirect URI: ' . config('services.google.redirect_uri'));
        $this->newLine();
        $this->info('Abre este enlace en el navegador (caduca en 10 minutos, un solo uso):');
        $this->newLine();
        $this->line(URL::temporarySignedRoute(
            'google.connect',
            now()->addMinutes(10),
            ['u' => $user->id]
        ));

        return self::SUCCESS;
    }

    protected function status(GoogleOAuthService $oauth, User $user): int
    {
        $check = $oauth->check($user);

        $this->line('Estado: ' . $check['status']);
        $this->line('Cuenta: ' . ($check['email'] ?? '-'));

        $connection = GoogleConnection::where('user_id', $user->id)->first();

        if ($connection) {
            $raw = DB::table('google_connections')
                ->where('user_id', $user->id)->first();

            // Solo se imprime SI/NO, nunca los valores.
            $encrypted = $this->looksEncrypted($raw->access_token)
                && $this->looksEncrypted($raw->refresh_token);

            $this->line('Tokens cifrados en la base: ' . ($encrypted ? 'SI' : 'NO'));
            $this->line('Permiso: ' . $connection->scope);
        }

        return $check['connected'] ? self::SUCCESS : self::FAILURE;
    }

    protected function looksEncrypted(?string $value): bool
    {
        if ($value === null || $value === '') {
            return true; // nada que filtrar
        }

        return !str_starts_with($value, 'ya29.')
            && !str_starts_with($value, '1//')
            && str_starts_with($value, 'eyJ'); // payload cifrado de Laravel
    }

    protected function upload(
        GoogleOAuthService $oauth,
        DriveStorageService $storage,
        GoogleDriveService $drive,
        User $user
    ): int {
        if (!$oauth->isConnected($user)) {
            $this->error('Google Drive no está conectado. Corre: php artisan drive:local link');

            return self::FAILURE;
        }

        // Contenido: una imagen real del usuario o una PNG generada y visible.
        if ($path = $this->option('file')) {
            if (!is_file($path) || !is_readable($path)) {
                $this->error("No pude leer {$path}");

                return self::FAILURE;
            }

            $contents = (string) file_get_contents($path);
            $name = basename($path);
        } else {
            $contents = SampleImage::png();
            $name = 'dayana-prueba-local.png';
        }

        try {
            $destination = $this->destination($user);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // Datos locales ANTES de subir.
        $localSha = hash('sha256', $contents);
        $localMd5 = md5($contents);
        $localSize = strlen($contents);
        $localMime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: '?';
        $dims = @getimagesizefromstring($contents);

        $this->line("Local: {$name} · {$localSize} bytes · {$localMime}"
            . ($dims ? " · {$dims[0]}x{$dims[1]} px" : ''));
        $this->line("SHA-256 local: {$localSha}");

        $input = [
            'contents' => $contents,
            'name' => $name,
            'destination' => $destination,
        ];

        if ($this->option('new')) {
            $input['idempotency_key'] = 'prueba-local-' . now()->format('YmdHis');
        }

        $before = DriveFile::where('user_id', $user->id)->count();

        $first = $storage->store($user, $input);
        $second = $storage->store($user, $input);

        $rows = DriveFile::where('user_id', $user->id)->count() - $before;
        $tempFiles = Storage::disk('drive_temp')->allFiles();

        // Lo que Drive tiene y lo que se descarga DESPUÉS de subir.
        $meta = $drive->fileMetadata($user, $first->drive_file_id);
        $downloaded = $drive->downloadFile($user, $first->drive_file_id);
        $remoteSha = hash('sha256', $downloaded);

        $this->newLine();
        $this->line('Ruta:      ' . implode(' / ', (array) $first->drive_path));
        $this->line("Nombre:    {$first->drive_name}  (original: {$first->original_name})");
        $this->line("file_id:   {$first->drive_file_id}");
        $this->line("folder_id: {$first->drive_folder_id}");
        $this->line("Enlace:    {$first->web_view_link}");
        $this->line("SHA-256 descargado: {$remoteSha}");
        $this->newLine();

        $checks = [
            'Subida confirmada (status uploaded)' => $first->status === DriveFile::UPLOADED,
            'Segunda llamada NO duplicó (mismo registro)' => $first->id === $second->id,
            'Segunda llamada NO duplicó (mismo file_id)' => $first->drive_file_id === $second->drive_file_id,
            'Registros nuevos en la base: 0 o 1' => $rows <= 1,
            'Temporales eliminados' => $tempFiles === [] && $first->fresh()->temp_path === null,
            'Tamaño en Drive = tamaño local' => (int) ($meta['size'] ?? -1) === $localSize,
            'Tamaño descargado = tamaño local' => strlen($downloaded) === $localSize,
            'MIME en Drive = MIME local' => ($meta['mimeType'] ?? null) === $localMime,
            'MD5 en Drive = MD5 local' => ($meta['md5Checksum'] ?? null) === $localMd5,
            'SHA-256 descargado = SHA-256 local' => $remoteSha === $localSha,
            'SHA-256 guardado en MySQL = local' => $first->sha256 === $localSha,
        ];

        $ok = true;

        foreach ($checks as $label => $pass) {
            $this->line(($pass ? '[OK]   ' : '[FALLA]') . ' ' . $label);
            $ok = $ok && $pass;
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    protected function destination(User $user): DriveDestination
    {
        $kind = (string) $this->option('kind');

        if ($kind === 'test') {
            return DriveDestination::test();
        }

        $slug = (string) ($this->option('workspace') ?: $user->workspaces()
            ->where('is_active', true)->orderBy('id')->value('slug'));

        if ($slug === '') {
            throw new \InvalidArgumentException('El usuario no tiene áreas activas.');
        }

        return match ($kind) {
            'expense' => DriveDestination::expense($slug, now($user->timezone ?: config('app.timezone')), 'Viaje de prueba'),
            'service' => DriveDestination::service($slug, 'Cliente de prueba', 'Visita de prueba'),
            'general' => DriveDestination::general($slug),
            default => throw new \InvalidArgumentException('--kind debe ser test, expense, service o general.'),
        };
    }
}
