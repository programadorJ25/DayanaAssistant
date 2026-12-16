<?php

namespace Tests\Feature;

use App\Models\DriveFile;
use App\Models\GoogleConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesAssistantUser;
use Tests\TestCase;

/**
 * drive:local, con Google simulado.
 */
class DriveLocalCommandTest extends TestCase
{
    use CreatesAssistantUser;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureAssistant();

        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-client-secret',
            'assistant.drive.retry_ms' => 0,
        ]);

        Storage::fake('drive_temp');
    }

    protected function connectedUser()
    {
        $user = $this->createAssistantUser();

        GoogleConnection::create([
            'user_id' => $user->id,
            'google_email' => 'juan@example.test',
            'access_token' => 'ya29.test',
            'refresh_token' => '1//test',
            'expires_at' => now()->addHour(),
            'scope' => 'https://www.googleapis.com/auth/drive.file',
            'status' => 'connected',
            'connected_at' => now(),
        ]);

        return $user;
    }

    public function test_link_prints_a_signed_url_and_no_secrets(): void
    {
        $this->createAssistantUser();

        $this->artisan('drive:local', ['action' => 'link'])
            ->expectsOutputToContain('/integrations/google/connect')
            ->doesntExpectOutputToContain('test-client-secret')
            ->assertExitCode(0);
    }

    public function test_it_refuses_to_run_in_production(): void
    {
        $this->createAssistantUser();
        $this->app['env'] = 'production';

        $this->artisan('drive:local', ['action' => 'link'])
            ->expectsOutputToContain('production')
            ->assertExitCode(1);
    }

    public function test_status_reports_encrypted_tokens_without_printing_them(): void
    {
        $this->connectedUser();

        Http::fake([
            'www.googleapis.com/*' => Http::response(
                ['user' => ['emailAddress' => 'juan@example.test']], 200
            ),
        ]);

        $this->artisan('drive:local', ['action' => 'status'])
            ->expectsOutputToContain('Tokens cifrados en la base: SI')
            ->doesntExpectOutputToContain('ya29')
            ->assertExitCode(0);
    }

    /** @var array<int,array{id:string,key:string,name:string,contents:string}> */
    protected array $remote = [];

    protected bool $corruptDownload = false;

    protected function fakeDrive(): void
    {
        $this->remote = [];

        Http::fake(function (Request $request) {
            $url = $request->url();

            // Subida
            if (str_contains($url, '/upload/drive/v3/files')) {
                $body = $request->body();

                preg_match('/"dayana_key":"([^"]+)"/', $body, $k);
                preg_match('/"name":"([^"]+)"/', $body, $n);
                preg_match(
                    '/Content-Type: image\/png\r\n\r\n(.*)\r\n--dayana_[0-9a-f]+--$/s',
                    $body,
                    $c
                );

                $file = [
                    'id' => 'file-' . (count($this->remote) + 1),
                    'key' => $k[1],
                    'name' => $n[1],
                    'contents' => $c[1] ?? '',
                ];
                $this->remote[] = $file;

                return Http::response($this->fileJson($file), 200);
            }

            // Un archivo: descarga o metadatos
            if (preg_match('#/drive/v3/files/([^/?]+)#', $url, $m)) {
                $file = collect($this->remote)->firstWhere('id', $m[1]);

                if (!$file) {
                    return Http::response([], 404);
                }

                if (str_contains($url, 'alt=media')) {
                    $bytes = $this->corruptDownload
                        ? substr($file['contents'], 0, -5) . 'XXXXX'
                        : $file['contents'];

                    return Http::response($bytes, 200);
                }

                return Http::response($this->fileJson($file), 200);
            }

            // Búsquedas y creación de carpetas
            if ($request->method() === 'GET') {
                parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $q);

                if (str_contains($q['q'] ?? '', 'dayana_key')) {
                    preg_match("/value='([^']+)'/", $q['q'], $k);
                    $found = collect($this->remote)->firstWhere('key', $k[1]);

                    return Http::response(
                        ['files' => $found ? [$this->fileJson($found)] : []],
                        200
                    );
                }

                return Http::response(['files' => []], 200);
            }

            return Http::response(['id' => 'folder-' . md5($request->body())], 200);
        });
    }

    protected function fileJson(array $file): array
    {
        return [
            'id' => $file['id'],
            'name' => $file['name'],
            'parents' => ['folder-1'],
            'webViewLink' => 'https://drive.google.com/file/d/' . $file['id'] . '/view',
            'size' => (string) strlen($file['contents']),
            'mimeType' => 'image/png',
            'md5Checksum' => md5($file['contents']),
        ];
    }

    public function test_upload_sends_a_real_image_and_verifies_integrity(): void
    {
        $this->connectedUser();
        $this->fakeDrive();

        $this->artisan('drive:local', ['action' => 'upload'])
            ->expectsOutputToContain('[OK]    SHA-256 descargado = SHA-256 local')
            ->expectsOutputToContain('[OK]    Tamaño descargado = tamaño local')
            ->expectsOutputToContain('[OK]    MD5 en Drive = MD5 local')
            ->expectsOutputToContain('[OK]    Segunda llamada NO duplicó (mismo file_id)')
            ->expectsOutputToContain('[OK]    Temporales eliminados')
            ->assertExitCode(0);

        $this->assertCount(1, $this->remote);
        $this->assertSame(1, DriveFile::count());
        $this->assertSame([], Storage::disk('drive_temp')->allFiles());

        // Lo que llegó a Drive es una imagen decodificable, no un punto.
        $bytes = $this->remote[0]['contents'];
        $dims = getimagesizefromstring($bytes);

        $this->assertSame('image/png', $dims['mime']);
        $this->assertGreaterThanOrEqual(400, $dims[0]);
        $this->assertGreaterThanOrEqual(200, $dims[1]);
        $this->assertSame(DriveFile::first()->sha256, hash('sha256', $bytes));

        // Ruta de pruebas y nombre identificable.
        $record = DriveFile::first();
        $this->assertSame(['Dayana Assistant', 'Pruebas'], $record->drive_path);
        $this->assertSame('dayana-prueba-local.png', $record->original_name);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}_pruebas_dayana-prueba-local_[0-9a-f]{6}\.png$/',
            $record->drive_name
        );

        // Repetir no duplica y conserva el mismo file_id.
        $fileId = $record->drive_file_id;

        $this->artisan('drive:local', ['action' => 'upload'])->assertExitCode(0);

        $this->assertCount(1, $this->remote);
        $this->assertSame(1, DriveFile::count());
        $this->assertSame($fileId, DriveFile::first()->drive_file_id);
    }

    public function test_a_corrupted_download_is_reported_as_a_failure(): void
    {
        $this->connectedUser();
        $this->fakeDrive();
        $this->corruptDownload = true;

        $this->artisan('drive:local', ['action' => 'upload'])
            ->expectsOutputToContain('[FALLA] SHA-256 descargado = SHA-256 local')
            ->assertExitCode(1);
    }

    public function test_upload_accepts_a_real_file_from_disk(): void
    {
        $this->connectedUser();
        $this->fakeDrive();

        $path = sys_get_temp_dir() . '/dayana-real-' . uniqid() . '.png';
        $bytes = \App\Support\SampleImage::png(200, 100);
        file_put_contents($path, $bytes);

        try {
            $this->artisan('drive:local', ['action' => 'upload', '--file' => $path])
                ->expectsOutputToContain('[OK]    SHA-256 descargado = SHA-256 local')
                ->assertExitCode(0);
        } finally {
            @unlink($path);
        }

        $this->assertSame(hash('sha256', $bytes), DriveFile::firstOrFail()->sha256);
        $this->assertSame(basename($path), DriveFile::first()->original_name);
    }
}
