<?php

namespace App\Console\Commands;

use App\Models\DriveFile;
use App\Models\GoogleConnection;
use App\Models\User;
use App\Services\DriveStorageService;
use App\Services\GoogleOAuthService;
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
        {--new : con upload, usa una clave nueva (otro archivo)}';

    protected $description = 'Prueba local de Google Drive (sin Telegram).';

    // PNG de 1x1 píxel.
    protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    public function handle(GoogleOAuthService $oauth, DriveStorageService $storage): int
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
            'upload' => $this->upload($oauth, $storage, $user),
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
        User $user
    ): int {
        if (!$oauth->isConnected($user)) {
            $this->error('Google Drive no está conectado. Corre: php artisan drive:local link');

            return self::FAILURE;
        }

        $workspace = $user->workspaces()->where('is_active', true)->orderBy('id')->first();

        if (!$workspace) {
            $this->error('El usuario no tiene áreas activas.');

            return self::FAILURE;
        }

        $key = $this->option('new')
            ? 'prueba-local-' . now()->format('YmdHis')
            : 'prueba-local-v1';

        $input = [
            'contents' => base64_decode(self::PNG),
            'name' => 'dayana-prueba-local.png',
            'workspace' => $workspace->slug,
            'category' => 'documentos',
            'idempotency_key' => $key,
        ];

        $before = DriveFile::where('user_id', $user->id)->count();

        $first = $storage->store($user, $input);
        $second = $storage->store($user, $input);

        $rows = DriveFile::where('user_id', $user->id)->count() - $before;
        $tempFiles = Storage::disk('drive_temp')->allFiles();

        $this->line("Archivo: {$first->original_name} (área {$workspace->slug}, documentos)");
        $this->line("file_id:   {$first->drive_file_id}");
        $this->line("folder_id: {$first->drive_folder_id}");
        $this->line("Enlace:    {$first->web_view_link}");
        $this->newLine();

        $checks = [
            'Subida confirmada (status uploaded)' => $first->status === DriveFile::UPLOADED,
            'Segunda llamada NO duplicó (mismo registro)' => $first->id === $second->id,
            'Segunda llamada NO duplicó (mismo file_id)' => $first->drive_file_id === $second->drive_file_id,
            'Registros nuevos en la base: 0 o 1' => $rows <= 1,
            'Temporales eliminados' => $tempFiles === [] && $first->fresh()->temp_path === null,
        ];

        $ok = true;

        foreach ($checks as $label => $pass) {
            $this->line(($pass ? '[OK]   ' : '[FALLA]') . ' ' . $label);
            $ok = $ok && $pass;
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
