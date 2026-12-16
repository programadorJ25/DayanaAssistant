<?php

namespace Tests\Feature;

use App\Exceptions\DriveApiException;
use App\Exceptions\GoogleNotConnectedException;
use App\Models\DriveFile;
use App\Models\DriveFolder;
use App\Models\GoogleConnection;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Services\DriveStorageService;
use App\Services\GoogleDriveService;
use App\Services\GoogleOAuthService;
use App\Services\TelegramMessageHandler;
use App\Support\DriveDestination;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use Tests\Concerns\CreatesAssistantUser;
use Tests\TestCase;

/**
 * Google Drive con las APIs de Google simuladas: sin red ni credenciales.
 */
class GoogleDriveTest extends TestCase
{
    use CreatesAssistantUser;
    use RefreshDatabase;

    protected User $user;

    /** @var array<int,array{id:string,name:string,parent:string}> */
    protected array $folders = [];

    /** @var array<int,array{id:string,name:string,parent:string,key:string}> */
    protected array $remoteFiles = [];

    /** @var string[] */
    protected array $log = [];

    /** Fallos programados para el POST de subida (en orden). */
    protected array $uploadScript = [];

    protected int $folderSeq = 0;
    protected int $fileSeq = 0;

    protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureAssistant();

        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-client-secret',
            'services.google.redirect_uri' => 'http://localhost:8000/integrations/google/callback',
            'assistant.drive.retry_ms' => 0,
            'assistant.drive.retries' => 3,
            'assistant.drive.max_mb' => 1,
        ]);

        Storage::fake('drive_temp');

        $this->user = $this->createAssistantUser();
    }

    // ---------------- utilidades ----------------

    protected function png(): string
    {
        return base64_decode(self::PNG);
    }

    protected function pdf(string $extra = ''): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n{$extra}\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    }

    protected function connect(int $expiresInMinutes = 60): GoogleConnection
    {
        return GoogleConnection::updateOrCreate(['user_id' => $this->user->id], [
            'google_email' => 'juan@example.test',
            'access_token' => 'ya29.test-access',
            'refresh_token' => '1//test-refresh',
            'expires_at' => now()->addMinutes($expiresInMinutes),
            'scope' => 'https://www.googleapis.com/auth/drive.file',
            'status' => 'connected',
            'connected_at' => now(),
        ]);
    }

    /**
     * Drive simulado y con estado: carpetas, archivos con su marca y permisos.
     */
    protected function fakeGoogle(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();
            $method = $request->method();

            if (str_starts_with($url, 'https://oauth2.googleapis.com/token')) {
                $this->log[] = 'token';

                return Http::response([
                    'access_token' => 'ya29.renewed',
                    'expires_in' => 3600,
                ], 200);
            }

            if (str_starts_with($url, 'https://oauth2.googleapis.com/revoke')) {
                $this->log[] = 'revoke';

                return Http::response([], 200);
            }

            if (str_starts_with($url, 'https://www.googleapis.com/drive/v3/about')) {
                return Http::response(['user' => ['emailAddress' => 'juan@example.test']], 200);
            }

            if (str_contains($url, '/upload/drive/v3/files')) {
                return $this->handleUpload($request);
            }

            if (str_contains($url, '/permissions')) {
                $this->log[] = 'share:' . json_encode($request->data());

                return Http::response(['id' => 'perm-1'], 200);
            }

            if (str_starts_with($url, 'https://www.googleapis.com/drive/v3/files')) {
                parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);

                if ($method === 'GET') {
                    return $this->handleSearch($query['q'] ?? '');
                }

                $data = $request->data();
                $id = 'folder-' . (++$this->folderSeq);
                $this->folders[] = [
                    'id' => $id,
                    'name' => $data['name'],
                    'parent' => $data['parents'][0],
                ];
                $this->log[] = 'create-folder:' . $data['name'];

                return Http::response(['id' => $id], 200);
            }

            return Http::response([], 404);
        });
    }

    protected function handleSearch(string $q)
    {
        if (str_contains($q, "mimeType = 'application/vnd.google-apps.folder'")) {
            preg_match("/name = '((?:[^'\\\\]|\\\\.)*)'/u", $q, $n);
            preg_match("/and '([^']+)' in parents/", $q, $p);
            $name = stripcslashes($n[1] ?? '');

            foreach ($this->folders as $folder) {
                if ($folder['name'] === $name && $folder['parent'] === ($p[1] ?? '')) {
                    return Http::response(['files' => [['id' => $folder['id'], 'name' => $name]]], 200);
                }
            }

            return Http::response(['files' => []], 200);
        }

        preg_match("/value='([^']+)'/", $q, $k);

        foreach ($this->remoteFiles as $file) {
            if ($file['key'] === ($k[1] ?? '')) {
                return Http::response(['files' => [$this->fileJson($file)]], 200);
            }
        }

        return Http::response(['files' => []], 200);
    }

    protected function fileJson(array $file): array
    {
        return [
            'id' => $file['id'],
            'name' => $file['name'],
            'parents' => [$file['parent']],
            'webViewLink' => 'https://drive.google.com/file/d/' . $file['id'] . '/view',
        ];
    }

    protected function handleUpload(Request $request)
    {
        $this->log[] = 'upload';

        $step = array_shift($this->uploadScript);

        // El primer bloque multipart es el JSON de metadatos.
        $body = $request->body();
        preg_match('/\r\n\r\n(\{.*?\})\r\n--dayana_/s', $body, $m);
        $meta = json_decode($m[1] ?? '{}', true) ?: [];

        $n = [1 => $meta['name'] ?? ''];
        $p = [1 => $meta['parents'][0] ?? ''];
        $k = [1 => $meta['appProperties']['dayana_key'] ?? ''];

        $create = function () use ($n, $p, $k) {
            $file = [
                'id' => 'file-' . (++$this->fileSeq),
                'name' => $n[1],
                'parent' => $p[1] ?? '',
                'key' => $k[1] ?? '',
            ];
            $this->remoteFiles[] = $file;

            return $file;
        };

        if ($step === 'timeout-after-create') {
            $create();

            throw new ConnectionException('timeout');
        }

        if ($step === 'timeout') {
            throw new ConnectionException('timeout');
        }

        if (is_int($step)) {
            return Http::response(['error' => ['errors' => [['reason' => 'x']]]], $step);
        }

        return Http::response($this->fileJson($create()), 200);
    }

    protected function store(array $overrides = []): DriveFile
    {
        return app(DriveStorageService::class)->store($this->user, $overrides + [
            'contents' => $this->png(),
            'name' => 'ticket.png',
            'workspace' => 'termsa',
            'category' => 'gastos',
        ]);
    }

    protected function uploads(): int
    {
        return count(array_filter($this->log, fn($l) => $l === 'upload'));
    }

    // ---------------- configuración ----------------

    public function test_only_the_minimum_scope_is_requested(): void
    {
        $this->assertSame(
            'https://www.googleapis.com/auth/drive.file',
            config('services.google.scope')
        );

        $url = app(GoogleOAuthService::class)->authorizationUrl($this->user);
        parse_str(parse_url($url, PHP_URL_QUERY), $q);

        $this->assertSame('https://www.googleapis.com/auth/drive.file', $q['scope']);
        $this->assertSame('offline', $q['access_type']);
        $this->assertSame('consent', $q['prompt']);
        $this->assertSame('code', $q['response_type']);
        $this->assertGreaterThanOrEqual(40, strlen($q['state']));
    }

    public function test_the_temp_disk_is_private(): void
    {
        $disk = config('filesystems.disks.drive_temp');

        $this->assertFalse($disk['serve']);
        $this->assertArrayNotHasKey('url', $disk);
        $this->assertArrayNotHasKey('visibility', $disk);
    }

    // ---------------- OAuth ----------------

    public function test_only_the_admin_can_start_the_authorization(): void
    {
        $other = $this->createAssistantUser('222');

        $this->expectException(InvalidArgumentException::class);

        app(GoogleOAuthService::class)->authorizationUrl($other);
    }

    public function test_the_connect_link_requires_a_valid_signature(): void
    {
        $this->get('/integrations/google/connect?u=' . $this->user->id)
            ->assertForbidden();

        $signed = URL::temporarySignedRoute(
            'google.connect',
            now()->addMinutes(10),
            ['u' => $this->user->id]
        );

        $response = $this->get($signed);

        $response->assertRedirect();
        $this->assertStringStartsWith(
            'https://accounts.google.com/o/oauth2/v2/auth',
            $response->headers->get('Location')
        );
    }

    public function test_an_expired_connect_link_is_rejected(): void
    {
        $signed = URL::temporarySignedRoute(
            'google.connect',
            now()->subMinute(),
            ['u' => $this->user->id]
        );

        $this->get($signed)->assertForbidden();
    }

    protected function startAuthorization(): string
    {
        $url = app(GoogleOAuthService::class)->authorizationUrl($this->user);
        parse_str(parse_url($url, PHP_URL_QUERY), $q);

        return $q['state'];
    }

    public function test_the_callback_stores_encrypted_tokens(): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'ya29.secret-access',
                'refresh_token' => '1//secret-refresh',
                'expires_in' => 3600,
                'scope' => 'https://www.googleapis.com/auth/drive.file',
            ], 200),
            'www.googleapis.com/drive/v3/about*' => Http::response(
                ['user' => ['emailAddress' => 'juan@example.test']], 200
            ),
        ]);

        $state = $this->startAuthorization();

        $this->get('/integrations/google/callback?code=abc&state=' . $state)
            ->assertOk();

        $connection = GoogleConnection::firstOrFail();

        $this->assertSame('connected', $connection->status);
        $this->assertSame('juan@example.test', $connection->google_email);
        $this->assertSame('1//secret-refresh', $connection->refresh_token);

        // En la base NO están en claro.
        $raw = DB::table('google_connections')->first();
        $this->assertStringNotContainsString('secret-access', (string) $raw->access_token);
        $this->assertStringNotContainsString('secret-refresh', (string) $raw->refresh_token);

        // Y no salen al serializar.
        $this->assertStringNotContainsString('secret', $connection->toJson());
    }

    public function test_the_state_is_single_use_and_must_be_valid(): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'a',
                'refresh_token' => 'r',
                'expires_in' => 3600,
                'scope' => 'https://www.googleapis.com/auth/drive.file',
            ], 200),
            'www.googleapis.com/*' => Http::response(
                ['user' => ['emailAddress' => 'juan@example.test']], 200
            ),
        ]);

        $this->get('/integrations/google/callback?code=abc&state=inventado')
            ->assertStatus(400);

        $state = $this->startAuthorization();

        $this->get('/integrations/google/callback?code=abc&state=' . $state)->assertOk();
        $this->get('/integrations/google/callback?code=abc&state=' . $state)->assertStatus(400);

        $this->assertSame(1, GoogleConnection::count());
    }

    public function test_the_callback_rejects_a_missing_permission(): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'a',
                'refresh_token' => 'r',
                'expires_in' => 3600,
                'scope' => 'openid email',
            ], 200),
        ]);

        $state = $this->startAuthorization();

        $this->get('/integrations/google/callback?code=abc&state=' . $state)
            ->assertStatus(400);

        $this->assertSame(0, GoogleConnection::count());
    }

    public function test_a_google_error_on_the_callback_is_handled(): void
    {
        $this->get('/integrations/google/callback?error=access_denied')
            ->assertStatus(400);
    }

    public function test_an_expired_token_is_renewed_and_stored(): void
    {
        $this->fakeGoogle();
        $this->connect(expiresInMinutes: -5);

        $token = app(GoogleOAuthService::class)->accessToken($this->user);

        $this->assertSame('ya29.renewed', $token);
        $this->assertSame('ya29.renewed', GoogleConnection::first()->access_token);
        $this->assertSame('1//test-refresh', GoogleConnection::first()->refresh_token);
    }

    public function test_a_revoked_refresh_token_requires_reauthorization(): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400),
        ]);

        $this->connect(expiresInMinutes: -5);

        try {
            app(GoogleOAuthService::class)->accessToken($this->user);
            $this->fail('Debió pedir reconectar.');
        } catch (GoogleNotConnectedException $e) {
            $this->assertSame('needs_reauth', GoogleConnection::first()->status);
        }
    }

    public function test_connection_check_and_revocation(): void
    {
        $this->fakeGoogle();
        $oauth = app(GoogleOAuthService::class);

        $this->assertSame('none', $oauth->check($this->user)['status']);

        $this->connect();

        $check = $oauth->check($this->user);
        $this->assertTrue($check['connected']);
        $this->assertSame('juan@example.test', $check['email']);

        $this->assertTrue($oauth->revoke($this->user));
        $this->assertContains('revoke', $this->log);

        $connection = GoogleConnection::first();
        $this->assertSame('revoked', $connection->status);
        $this->assertNull($connection->access_token);
        $this->assertNull($connection->refresh_token);
        $this->assertFalse($oauth->check($this->user)['connected']);
    }

    // ---------------- carpetas ----------------

    public function test_folders_are_created_once_and_reused(): void
    {
        $this->fakeGoogle();
        $this->connect();
        $drive = app(GoogleDriveService::class);

        $names = ['Dayana Assistant', 'TERMSA', 'General', 'gastos'];

        $first = $drive->ensureFolderPath($this->user, $names);
        $second = $drive->ensureFolderPath($this->user, $names);

        $this->assertSame($first, $second);
        $this->assertCount(4, $this->folders);
        $this->assertSame(4, DriveFolder::count());

        // Otra categoría reutiliza las carpetas padre.
        $drive->ensureFolderPath($this->user, ['Dayana Assistant', 'TERMSA', 'General', 'reportes']);
        $this->assertCount(5, $this->folders);
    }

    public function test_an_existing_remote_folder_is_adopted_not_duplicated(): void
    {
        $this->fakeGoogle();
        $this->connect();

        $this->folders[] = ['id' => 'ya-existe', 'name' => 'Dayana Assistant', 'parent' => 'root'];

        app(GoogleDriveService::class)
            ->ensureFolderPath($this->user, ['Dayana Assistant']);

        $this->assertCount(1, $this->folders);
        $this->assertSame('ya-existe', DriveFolder::first()->folder_id);
    }

    public function test_quotes_in_folder_names_are_escaped(): void
    {
        $this->fakeGoogle();
        $this->connect();

        app(GoogleDriveService::class)
            ->ensureFolderPath($this->user, ["Cliente O'Brien"]);

        Http::assertSent(fn(Request $r) =>
            str_contains(urldecode($r->url()), "name = 'Cliente O\\'Brien'"));
    }

    // ---------------- subida ----------------

    public function test_a_photo_is_uploaded_with_ids_and_link_and_temp_is_removed(): void
    {
        $this->fakeGoogle();
        $this->connect();

        $record = $this->store();

        $this->assertSame('uploaded', $record->status);
        $this->assertSame('file-1', $record->drive_file_id);
        $this->assertNotEmpty($record->drive_folder_id);
        $this->assertStringContainsString('drive.google.com', $record->web_view_link);
        $this->assertSame('image/png', $record->mime_type);
        $this->assertNull($record->temp_path);
        $this->assertSame([], Storage::disk('drive_temp')->allFiles());

        $this->assertSame(
            ['Dayana Assistant', 'TERMSA', 'General', 'gastos'],
            array_column($this->folders, 'name')
        );
    }

    public function test_projects_get_their_own_folder(): void
    {
        $this->fakeGoogle();
        $this->connect();

        $termsa = Workspace::where('slug', 'termsa')->firstOrFail();
        Project::create(['workspace_id' => $termsa->id, 'name' => 'Cárcamo Norte']);

        $this->store(['project' => 'cárcamo norte', 'category' => 'evidencias']);

        $this->assertSame(
            ['Dayana Assistant', 'TERMSA', 'Cárcamo Norte', 'evidencias'],
            array_column($this->folders, 'name')
        );
    }

    public function test_documents_are_accepted(): void
    {
        $this->fakeGoogle();
        $this->connect();

        $record = $this->store([
            'contents' => $this->pdf(),
            'name' => 'Reporte final.pdf',
            'category' => 'reportes',
        ]);

        $this->assertSame('application/pdf', $record->mime_type);
        $this->assertSame('Reporte final.pdf', $record->original_name);
    }

    public function test_uploading_the_same_file_twice_does_not_duplicate_it(): void
    {
        $this->fakeGoogle();
        $this->connect();

        $a = $this->store();
        $b = $this->store();

        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, $this->uploads());
        $this->assertCount(1, $this->remoteFiles);
        $this->assertSame(1, DriveFile::count());
    }

    public function test_an_explicit_idempotency_key_is_respected(): void
    {
        $this->fakeGoogle();
        $this->connect();

        $a = $this->store(['idempotency_key' => 'gasto-1']);
        $b = $this->store([
            'idempotency_key' => 'gasto-1',
            'contents' => $this->pdf('x'),
            'name' => 'otro.pdf',
        ]);

        $this->assertSame($a->id, $b->id);
        $this->assertCount(1, $this->remoteFiles);
    }

    public function test_a_timeout_after_creating_the_file_does_not_create_a_duplicate(): void
    {
        $this->fakeGoogle();
        $this->connect();

        // El archivo llegó a Drive, pero la respuesta se perdió.
        $this->uploadScript = ['timeout-after-create'];

        $record = $this->store();

        $this->assertSame('uploaded', $record->status);
        $this->assertCount(1, $this->remoteFiles);
        $this->assertSame('file-1', $record->drive_file_id);
        $this->assertSame(1, DriveFile::count());
    }

    public function test_server_errors_are_retried(): void
    {
        $this->fakeGoogle();
        $this->connect();

        $this->uploadScript = [503, 'timeout'];

        $record = $this->store();

        $this->assertSame('uploaded', $record->status);
        $this->assertSame(3, $this->uploads());
        $this->assertCount(1, $this->remoteFiles);
    }

    public function test_a_failed_upload_keeps_the_temp_and_can_be_retried(): void
    {
        $this->fakeGoogle();
        $this->connect();

        $this->uploadScript = [503, 503, 503];

        try {
            $this->store();
            $this->fail('Debió fallar.');
        } catch (DriveApiException $e) {
            $this->assertTrue($e->retryable);
        }

        $record = DriveFile::firstOrFail();

        $this->assertSame('failed', $record->status);
        $this->assertNotNull($record->temp_path);
        $this->assertTrue(Storage::disk('drive_temp')->exists($record->temp_path));
        $this->assertCount(0, $this->remoteFiles);

        // Más tarde Drive responde: se completa y recién ahí se borra.
        $done = app(DriveStorageService::class)->retryPending($this->user);

        $this->assertSame(1, $done);

        $record->refresh();
        $this->assertSame('uploaded', $record->status);
        $this->assertNull($record->temp_path);
        $this->assertSame([], Storage::disk('drive_temp')->allFiles());
        $this->assertCount(1, $this->remoteFiles);
    }

    public function test_a_permanent_error_is_not_retried_in_a_loop(): void
    {
        $this->fakeGoogle();
        $this->connect();

        $this->uploadScript = [400];

        try {
            $this->store();
            $this->fail('Debió fallar.');
        } catch (DriveApiException $e) {
            $this->assertFalse($e->retryable);
        }

        $this->assertSame(1, $this->uploads());
        $this->assertSame('failed', DriveFile::first()->status);
    }

    public function test_the_temp_is_kept_if_the_record_cannot_be_confirmed(): void
    {
        $this->fakeGoogle();
        $this->connect();

        // Si el registro no queda en "uploaded", el temporal se conserva.
        DriveFile::updating(function (DriveFile $file) {
            if ($file->status === DriveFile::UPLOADED) {
                throw new \RuntimeException('falla de base de datos');
            }
        });

        try {
            $this->store();
            $this->fail('Debió fallar.');
        } catch (\RuntimeException $e) {
            // esperado
        }

        $record = DriveFile::firstOrFail();

        $this->assertNotSame('uploaded', $record->status);
        $this->assertNotNull($record->temp_path);
        $this->assertTrue(Storage::disk('drive_temp')->exists($record->temp_path));

        DriveFile::flushEventListeners();
    }

    public function test_an_expired_token_during_upload_is_renewed_once(): void
    {
        $this->connect();

        $calls = 0;

        Http::fake(function (Request $request) use (&$calls) {
            $url = $request->url();

            if (str_contains($url, 'oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'ya29.fresh', 'expires_in' => 3600], 200);
            }

            if (str_contains($url, '/upload/drive/v3/files')) {
                return Http::response([
                    'id' => 'f-1',
                    'name' => 'ticket.png',
                    'parents' => ['folder-1'],
                    'webViewLink' => 'https://drive.google.com/file/d/f-1/view',
                ], 200);
            }

            $calls++;

            // La primera consulta llega con token vencido.
            if ($calls === 1) {
                return Http::response([], 401);
            }

            if ($request->method() === 'GET') {
                return Http::response(['files' => []], 200);
            }

            return Http::response(['id' => 'folder-1'], 200);
        });

        $record = $this->store();

        $this->assertSame('uploaded', $record->status);
        $this->assertSame('ya29.fresh', GoogleConnection::first()->access_token);
    }

    public function test_a_deleted_remote_folder_is_rebuilt(): void
    {
        $this->fakeGoogle();
        $this->connect();

        $this->store();

        // El usuario borró "Dayana Assistant" en Drive: el id guardado ya no existe.
        $this->folders = [];
        $this->remoteFiles = [];
        $this->uploadScript = [404];

        $record = $this->store([
            'contents' => $this->pdf('nuevo'),
            'name' => 'segundo.pdf',
        ]);

        $this->assertSame('uploaded', $record->status);
        $this->assertSame(
            ['Dayana Assistant', 'TERMSA', 'General', 'gastos'],
            array_column($this->folders, 'name')
        );
    }

    // ---------------- validación ----------------

    protected function assertRejected(array $input, string $needle): void
    {
        $this->fakeGoogle();
        $this->connect();

        try {
            $this->store($input);
            $this->fail('Debió rechazarlo.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }

        $this->assertSame([], $this->log);
        $this->assertSame(0, DriveFile::count());
        $this->assertSame([], Storage::disk('drive_temp')->allFiles());
    }

    public function test_a_file_that_is_too_big_is_rejected(): void
    {
        $this->assertRejected([
            'contents' => "%PDF-1.4\n" . str_repeat('a', 1024 * 1024 + 10),
            'name' => 'enorme.pdf',
        ], 'supera el máximo');
    }

    public function test_dangerous_types_are_rejected(): void
    {
        $this->assertRejected(['contents' => 'MZ....', 'name' => 'virus.exe'], 'no permitido');
        $this->assertRejected(['contents' => '<?php echo 1;', 'name' => 'a.php'], 'no permitido');
        $this->assertRejected(['contents' => 'sin extension', 'name' => 'archivo'], 'no permitido');
    }

    public function test_the_content_must_match_the_extension(): void
    {
        $this->assertRejected([
            'contents' => 'esto es solo texto',
            'name' => 'falsa.png',
        ], 'no corresponde');
    }

    public function test_empty_files_and_bad_categories_are_rejected(): void
    {
        $this->assertRejected(['contents' => '', 'name' => 'vacia.png'], 'vacío');
        $this->assertRejected(['category' => 'secretos'], 'Categoría no válida');
    }

    public function test_an_unauthorized_workspace_or_project_is_rejected(): void
    {
        $this->assertRejected(['workspace' => 'jh'], 'Área no válida');
        $this->assertRejected(['project' => 'No existe'], 'No encontré el proyecto');
    }

    public function test_path_tricks_in_the_name_are_neutralised(): void
    {
        $this->fakeGoogle();
        $this->connect();

        $record = $this->store(['name' => '../../etc/pasaporte.png']);

        $this->assertSame('pasaporte.png', $record->original_name);
        $this->assertStringNotContainsString('..', $record->temp_path ?? '');
    }

    public function test_it_requires_a_connection_before_touching_anything(): void
    {
        $this->fakeGoogle();

        $this->expectException(GoogleNotConnectedException::class);

        try {
            $this->store();
        } finally {
            $this->assertSame([], $this->log);
            $this->assertSame(0, DriveFile::count());
            $this->assertSame([], Storage::disk('drive_temp')->allFiles());
        }
    }

    // ---------------- compartir ----------------

    public function test_sharing_is_read_only_for_a_specific_person(): void
    {
        $this->fakeGoogle();
        $this->connect();

        $id = app(GoogleDriveService::class)
            ->shareReadOnly($this->user, 'file-1', 'cliente@example.com');

        $this->assertSame('perm-1', $id);

        $payload = json_decode(
            substr(collect($this->log)->first(fn($l) => str_starts_with($l, 'share:')), 6),
            true
        );

        $this->assertSame('user', $payload['type']);
        $this->assertSame('reader', $payload['role']);
        $this->assertSame('cliente@example.com', $payload['emailAddress']);

        Http::assertSent(fn(Request $r) =>
            str_contains($r->url(), 'sendNotificationEmail=false'));
    }

    public function test_sharing_rejects_invalid_emails_and_never_goes_public(): void
    {
        $this->fakeGoogle();
        $this->connect();

        foreach (['', 'no-es-correo', 'anyone', 'a@'] as $bad) {
            try {
                app(GoogleDriveService::class)->shareReadOnly($this->user, 'file-1', $bad);
                $this->fail("Aceptó {$bad}");
            } catch (InvalidArgumentException $e) {
                $this->assertTrue(true);
            }
        }

        $this->assertSame([], $this->log);
    }

    // ---------------- Telegram ----------------

    protected function telegram(string $text, int $updateId = 9100): void
    {
        Http::fake(['api.telegram.org/*' => Http::response($this->telegramOk(), 200)]);

        app(TelegramMessageHandler::class)->handle(
            $this->telegramUpdate($updateId, $text)
        );
    }

    public function test_drive_command_gives_a_signed_one_time_link(): void
    {
        $this->telegram('/drive conectar');

        Http::assertSent(fn(Request $r) =>
            str_contains($r->url(), 'sendMessage')
            && str_contains($r['text'], '/integrations/google/connect')
            && str_contains($r['text'], 'signature='));
    }

    public function test_drive_command_reports_the_status(): void
    {
        $this->telegram('/drive');

        Http::assertSent(fn(Request $r) =>
            str_contains($r->url(), 'sendMessage')
            && str_contains($r['text'], 'No conectado'));
    }

    public function test_drive_command_never_prints_tokens(): void
    {
        $this->connect();

        Http::fake([
            'api.telegram.org/*' => Http::response($this->telegramOk(), 200),
            'www.googleapis.com/*' => Http::response(
                ['user' => ['emailAddress' => 'juan@example.test']], 200
            ),
        ]);

        app(TelegramMessageHandler::class)->handle(
            $this->telegramUpdate(9101, '/drive')
        );

        Http::assertSent(fn(Request $r) =>
            str_contains($r->url(), 'sendMessage')
            && str_contains($r['text'], 'Conectado')
            && !str_contains($r['text'], 'ya29')
            && !str_contains($r['text'], '1//'));
    }

    // ---------------- jerarquía de carpetas ----------------

    protected function folderNames(): array
    {
        return array_column($this->folders, 'name');
    }

    public function test_an_expense_receipt_goes_into_year_month_trip_folders(): void
    {
        $this->fakeGoogle();
        $this->connect();

        $record = $this->store([
            'destination' => DriveDestination::expense(
                'termsa', '2026-03-14', 'Viaje a Hermosillo', 'Comprobantes'
            ),
            'name' => 'ticket gasolina.png',
        ]);

        $this->assertSame(
            ['Dayana Assistant', 'TERMSA', 'Gastos', '2026', '03 - Marzo',
                'Viaje a Hermosillo', 'Comprobantes'],
            $this->folderNames()
        );

        $this->assertSame('gastos', $record->category);
        $this->assertSame($this->folderNames(), $record->drive_path);

        // Nombre identificable en Drive; el original queda en MySQL.
        $this->assertSame('ticket gasolina.png', $record->original_name);
        $this->assertMatchesRegularExpression(
            '/^2026-03-14_comprobantes_ticket-gasolina_[0-9a-f]{6}\.png$/',
            $record->drive_name
        );
        $this->assertSame($record->drive_name, $this->remoteFiles[0]['name']);
    }

    public function test_folders_are_reused_across_files_of_the_same_trip(): void
    {
        $this->fakeGoogle();
        $this->connect();

        $trip = fn(string $leaf) => DriveDestination::expense(
            'termsa', '2026-03-14', 'Viaje a Hermosillo', $leaf
        );

        $this->store(['destination' => $trip('Comprobantes')]);
        $this->assertCount(7, $this->folders);

        // Otro archivo, mismo viaje y subcarpeta: no crea carpetas.
        $this->store([
            'destination' => $trip('Comprobantes'),
            'contents' => $this->pdf('segundo'),
            'name' => 'hotel.pdf',
        ]);
        $this->assertCount(7, $this->folders);

        // La otra subcarpeta solo agrega "Reportes".
        $this->store([
            'destination' => $trip('Reportes'),
            'contents' => $this->pdf('tercero'),
            'name' => 'resumen.pdf',
        ]);
        $this->assertCount(8, $this->folders);
        $this->assertSame('Reportes', $this->folderNames()[7]);

        // Un viaje distinto reutiliza Gastos / 2026 / 03 - Marzo.
        $this->store([
            'destination' => DriveDestination::expense('termsa', '2026-03-20', 'Viaje a Cananea'),
            'contents' => $this->pdf('cuarto'),
            'name' => 'peaje.pdf',
        ]);
        $this->assertCount(10, $this->folders);

        $this->assertSame(10, DriveFolder::count());
        $this->assertSame(4, DriveFile::count());
    }

    public function test_a_service_photo_goes_into_client_and_visit_folders(): void
    {
        $this->fakeGoogle();
        $this->connect();

        $record = $this->store([
            'destination' => DriveDestination::service(
                'termsa', 'Cliente Norte', 'OT-0042', 'fotografias'
            ),
            'name' => 'bomba 1.png',
        ]);

        $this->assertSame(
            ['Dayana Assistant', 'TERMSA', 'Servicios', 'Cliente Norte',
                'OT-0042', 'Fotografías'],
            $this->folderNames()
        );
        $this->assertSame('servicios', $record->category);
    }

    public function test_general_documents_and_tests_have_their_own_folders(): void
    {
        $this->fakeGoogle();
        $this->connect();

        $general = $this->store(['destination' => DriveDestination::general('termsa')]);

        $this->assertSame(
            ['Dayana Assistant', 'TERMSA', 'Documentos generales'],
            $this->folderNames()
        );
        $this->assertSame($termsaId = $general->workspace_id, Workspace::where('slug', 'termsa')->value('id'));

        $this->folders = [];
        $test = $this->store([
            'destination' => DriveDestination::test(),
            'contents' => $this->pdf('prueba'),
            'name' => 'prueba.pdf',
        ]);

        $this->assertNull($test->workspace_id);
        $this->assertSame(['Dayana Assistant', 'Pruebas'], $test->drive_path);
        $this->assertNotSame($termsaId, $test->workspace_id);
    }

    public function test_the_same_file_in_two_destinations_is_two_files(): void
    {
        $this->fakeGoogle();
        $this->connect();

        $a = $this->store(['destination' => DriveDestination::general('termsa')]);
        $b = $this->store(['destination' => DriveDestination::test()]);
        $again = $this->store(['destination' => DriveDestination::test()]);

        $this->assertNotSame($a->id, $b->id);
        $this->assertSame($b->id, $again->id);
        $this->assertSame(2, $this->uploads());
    }

    public function test_a_destination_in_an_unauthorized_workspace_is_rejected(): void
    {
        $this->assertRejected([
            'destination' => DriveDestination::general('jh'),
        ], 'Área no válida');
    }

    public function test_a_retry_after_a_failed_confirmation_reuses_the_same_file_id(): void
    {
        $this->fakeGoogle();
        $this->connect();

        // Drive recibe el archivo, pero el registro no se puede confirmar.
        DriveFile::updating(function (DriveFile $file) {
            if ($file->status === DriveFile::UPLOADED) {
                throw new \RuntimeException('falla de base de datos');
            }
        });

        try {
            $this->store(['destination' => DriveDestination::test()]);
            $this->fail('Debió fallar.');
        } catch (\RuntimeException $e) {
            // esperado
        }

        DriveFile::flushEventListeners();

        $this->assertCount(1, $this->remoteFiles);
        $remoteId = $this->remoteFiles[0]['id'];

        $record = DriveFile::firstOrFail();
        $this->assertSame('failed', $record->status);
        $this->assertNull($record->drive_file_id);

        // El reintento encuentra el archivo existente: mismo file_id, sin duplicar.
        $this->assertSame(1, app(DriveStorageService::class)->retryPending($this->user));

        $record->refresh();
        $this->assertSame('uploaded', $record->status);
        $this->assertSame($remoteId, $record->drive_file_id);
        $this->assertCount(1, $this->remoteFiles);
        $this->assertNull($record->temp_path);
        $this->assertSame([], Storage::disk('drive_temp')->allFiles());

        // Y una llamada posterior a store() devuelve el mismo file_id.
        $again = $this->store(['destination' => DriveDestination::test()]);
        $this->assertSame($remoteId, $again->drive_file_id);
        $this->assertSame(1, $this->uploads());
    }

    public function test_an_expense_date_is_never_shifted_by_the_time_zone(): void
    {
        $this->fakeGoogle();
        $this->connect();

        // Último día del mes: el usuario está en America/Mexico_City (UTC-6).
        $record = $this->store([
            'destination' => DriveDestination::expense('termsa', '2026-03-31', 'Viaje fin de mes'),
        ]);

        $this->assertContains('03 - Marzo', $this->folderNames());
        $this->assertStringStartsWith('2026-03-31_', $record->drive_name);
    }

    public function test_occurred_at_is_expressed_in_the_users_time_zone(): void
    {
        $this->fakeGoogle();
        $this->connect();

        // 02:00 UTC del 1 de abril = 20:00 del 31 de marzo en Ciudad de México.
        $record = $this->store([
            'destination' => DriveDestination::general('termsa'),
            'occurred_at' => new \DateTimeImmutable('2026-04-01 02:00:00', new \DateTimeZone('UTC')),
        ]);

        $this->assertStringStartsWith('2026-03-31_', $record->drive_name);
    }
}
