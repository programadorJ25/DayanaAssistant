<?php

namespace App\Services;

use App\Exceptions\DriveApiException;
use App\Exceptions\GoogleNotConnectedException;
use App\Models\GoogleConnection;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * OAuth 2.0 de Google con acceso offline y permiso mínimo drive.file.
 *
 * - Solo el administrador autorizado (TELEGRAM_ALLOWED_USER_ID) puede
 *   conectar, y solo con un enlace firmado y de un solo uso.
 * - El parámetro state es aleatorio, caduca y se consume una sola vez.
 * - Los tokens se guardan cifrados (cast "encrypted").
 */
class GoogleOAuthService
{
    public const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    public const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';
    public const ABOUT_URL = 'https://www.googleapis.com/drive/v3/about';

    public const STATE_TTL_SECONDS = 600;

    public function configured(): bool
    {
        return filled(config('services.google.client_id'))
            && filled(config('services.google.client_secret'))
            && filled(config('services.google.redirect_uri'));
    }

    /**
     * ¿Es el administrador autorizado de Telegram?
     */
    public function isAdmin(User $user): bool
    {
        $allowed = (string) config('services.telegram.allowed_user_id');

        return $allowed !== ''
            && (string) $user->telegram_user_id === $allowed;
    }

    protected function assertAdmin(User $user): void
    {
        if (!$this->isAdmin($user)) {
            throw new InvalidArgumentException(
                'Solo el administrador puede conectar Google Drive.'
            );
        }
    }

    protected function assertConfigured(): void
    {
        if (!$this->configured()) {
            throw new InvalidArgumentException(
                'Google no está configurado en el servidor '
                . '(faltan GOOGLE_CLIENT_ID, GOOGLE_CLIENT_SECRET '
                . 'o GOOGLE_REDIRECT_URI).'
            );
        }
    }

    protected function stateKey(string $state): string
    {
        return 'google_oauth_state:' . hash('sha256', $state);
    }

    /**
     * URL de Google a la que se redirige al administrador.
     */
    public function authorizationUrl(User $user): string
    {
        $this->assertAdmin($user);
        $this->assertConfigured();

        $state = Str::random(48);

        Cache::put(
            $this->stateKey($state),
            $user->id,
            now()->addSeconds(self::STATE_TTL_SECONDS)
        );

        return self::AUTH_URL . '?' . http_build_query([
            'client_id' => config('services.google.client_id'),
            'redirect_uri' => config('services.google.redirect_uri'),
            'response_type' => 'code',
            'scope' => config('services.google.scope'),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'false',
            'state' => $state,
        ]);
    }

    /**
     * Procesa el regreso de Google. El state se consume una sola vez.
     */
    public function handleCallback(string $state, string $code): GoogleConnection
    {
        $userId = $state !== ''
            ? Cache::pull($this->stateKey($state))
            : null;

        if (!$userId) {
            throw new InvalidArgumentException(
                'La autorización expiró o no es válida. '
                . 'Genera un enlace nuevo con /drive conectar.'
            );
        }

        $user = User::findOrFail($userId);

        $this->assertAdmin($user);
        $this->assertConfigured();

        $token = $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => config('services.google.redirect_uri'),
        ]);

        $scope = (string) ($token['scope'] ?? '');

        // Solo se acepta el permiso mínimo.
        $granted = array_filter(explode(' ', $scope));

        if (!in_array(config('services.google.scope'), $granted, true)) {
            throw new InvalidArgumentException(
                'Google no concedió el permiso de archivos de Dayana.'
            );
        }

        $existing = GoogleConnection::where('user_id', $user->id)->first();

        $refresh = $token['refresh_token']
            ?? $existing?->refresh_token;

        if (!$refresh) {
            throw new InvalidArgumentException(
                'Google no entregó acceso permanente. Revoca el acceso '
                . 'de Dayana en tu cuenta de Google y conecta de nuevo.'
            );
        }

        $connection = GoogleConnection::updateOrCreate(
            ['user_id' => $user->id],
            [
                'access_token' => $token['access_token'] ?? null,
                'refresh_token' => $refresh,
                'expires_at' => now()->addSeconds(
                    (int) ($token['expires_in'] ?? 3600)
                ),
                'scope' => $scope,
                'status' => 'connected',
                'connected_at' => now(),
            ]
        );

        $connection->update([
            'google_email' => $this->fetchEmail($connection),
        ]);

        return $connection;
    }

    public function connection(User $user): ?GoogleConnection
    {
        return GoogleConnection::where('user_id', $user->id)->first();
    }

    public function isConnected(User $user): bool
    {
        return $this->connection($user)?->status === 'connected';
    }

    /**
     * Token de acceso vigente; se renueva si está por vencer.
     */
    public function accessToken(User $user, bool $forceRefresh = false): string
    {
        $connection = $this->connection($user);

        if (!$connection || $connection->status !== 'connected') {
            throw new GoogleNotConnectedException(
                'Google Drive no está conectado. Usa /drive conectar.'
            );
        }

        $valid = $connection->access_token
            && $connection->expires_at
            && $connection->expires_at->gt(now()->addSeconds(60));

        if ($valid && !$forceRefresh) {
            return $connection->access_token;
        }

        return $this->refresh($connection);
    }

    protected function refresh(GoogleConnection $connection): string
    {
        try {
            $token = $this->tokenRequest([
                'grant_type' => 'refresh_token',
                'refresh_token' => $connection->refresh_token,
            ]);
        } catch (DriveApiException $e) {
            // Acceso revocado o refresh token inválido: pedir reconectar.
            if ($e->status === 400 || $e->status === 401) {
                $connection->update([
                    'status' => 'needs_reauth',
                    'access_token' => null,
                ]);

                throw new GoogleNotConnectedException(
                    'El acceso a Google Drive ya no es válido. '
                    . 'Usa /drive conectar.'
                );
            }

            throw $e;
        }

        $connection->update([
            'access_token' => $token['access_token'] ?? null,
            'expires_at' => now()->addSeconds(
                (int) ($token['expires_in'] ?? 3600)
            ),
            // Google puede rotar el refresh token.
            'refresh_token' => $token['refresh_token']
                ?? $connection->refresh_token,
        ]);

        return (string) $connection->access_token;
    }

    /**
     * Comprueba que la conexión funciona de verdad.
     *
     * @return array{connected:bool,email:?string,status:string}
     */
    public function check(User $user): array
    {
        $connection = $this->connection($user);

        if (!$connection) {
            return ['connected' => false, 'email' => null, 'status' => 'none'];
        }

        if ($connection->status !== 'connected') {
            return [
                'connected' => false,
                'email' => $connection->google_email,
                'status' => $connection->status,
            ];
        }

        try {
            $email = $this->fetchEmail($connection);
        } catch (GoogleNotConnectedException $e) {
            return [
                'connected' => false,
                'email' => $connection->google_email,
                'status' => 'needs_reauth',
            ];
        } catch (\Throwable $e) {
            return [
                'connected' => false,
                'email' => $connection->google_email,
                'status' => 'unreachable',
            ];
        }

        return ['connected' => true, 'email' => $email, 'status' => 'connected'];
    }

    /**
     * Revoca el acceso en Google y borra los tokens locales.
     */
    public function revoke(User $user): bool
    {
        $connection = $this->connection($user);

        if (!$connection) {
            return false;
        }

        $token = $connection->refresh_token ?: $connection->access_token;

        if ($token) {
            try {
                Http::asForm()
                    ->connectTimeout(10)
                    ->timeout(20)
                    ->post(self::REVOKE_URL, ['token' => $token]);
            } catch (\Throwable $e) {
                // Aunque Google no responda, los tokens locales se borran.
            }
        }

        $connection->update([
            'access_token' => null,
            'refresh_token' => null,
            'expires_at' => null,
            'status' => 'revoked',
        ]);

        return true;
    }

    protected function fetchEmail(GoogleConnection $connection): ?string
    {
        $token = $connection->access_token
            ?: $this->refresh($connection);

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout(20)
                ->get(self::ABOUT_URL, ['fields' => 'user(emailAddress)']);
        } catch (ConnectionException $e) {
            throw new DriveApiException(
                'Sin conexión con Google.',
                null,
                true
            );
        }

        if ($response->status() === 401) {
            // Token vencido: se renueva una vez.
            $token = $this->refresh($connection->fresh());

            $response = Http::withToken($token)
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout(20)
                ->get(self::ABOUT_URL, ['fields' => 'user(emailAddress)']);
        }

        if (!$response->successful()) {
            throw new DriveApiException(
                'Google respondió HTTP ' . $response->status() . '.',
                $response->status(),
                $response->status() >= 500
            );
        }

        return $response->json('user.emailAddress');
    }

    /**
     * @return array<string,mixed>
     */
    protected function tokenRequest(array $params): array
    {
        try {
            $response = Http::asForm()
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout(30)
                ->post(self::TOKEN_URL, $params + [
                    'client_id' => config('services.google.client_id'),
                    'client_secret' => config('services.google.client_secret'),
                ]);
        } catch (ConnectionException $e) {
            throw new DriveApiException(
                'Sin conexión con Google.',
                null,
                true
            );
        }

        if (!$response->successful()) {
            throw new DriveApiException(
                'Google rechazó la autorización (HTTP '
                    . $response->status() . ').',
                $response->status(),
                $response->status() >= 500
            );
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }
}
