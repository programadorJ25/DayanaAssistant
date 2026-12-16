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

    public function test_upload_is_idempotent_and_cleans_temp_files(): void
    {
        $this->connectedUser();

        $folders = [];
        $files = [];

        Http::fake(function (Request $request) use (&$folders, &$files) {
            $url = $request->url();

            if (str_contains($url, '/upload/drive/v3/files')) {
                preg_match('/"dayana_key":"([^"]+)"/', $request->body(), $k);
                $files[] = ['id' => 'file-' . (count($files) + 1), 'key' => $k[1]];

                return Http::response([
                    'id' => end($files)['id'],
                    'name' => 'dayana-prueba-local.png',
                    'parents' => ['folder-1'],
                    'webViewLink' => 'https://drive.google.com/file/d/x/view',
                ], 200);
            }

            if ($request->method() === 'GET') {
                parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $q);

                if (str_contains($q['q'] ?? '', 'dayana_key')) {
                    preg_match("/value='([^']+)'/", $q['q'], $k);

                    foreach ($files as $f) {
                        if ($f['key'] === $k[1]) {
                            return Http::response(['files' => [[
                                'id' => $f['id'],
                                'name' => 'dayana-prueba-local.png',
                                'parents' => ['folder-1'],
                                'webViewLink' => 'https://drive.google.com/file/d/x/view',
                            ]]], 200);
                        }
                    }
                }

                return Http::response(['files' => []], 200);
            }

            $folders[] = 1;

            return Http::response(['id' => 'folder-1'], 200);
        });

        $this->artisan('drive:local', ['action' => 'upload'])
            ->expectsOutputToContain('[OK]    Segunda llamada NO duplicó (mismo file_id)')
            ->expectsOutputToContain('[OK]    Temporales eliminados')
            ->assertExitCode(0);

        $this->assertCount(1, $files);
        $this->assertSame(1, DriveFile::count());
        $this->assertSame([], Storage::disk('drive_temp')->allFiles());

        // Correrlo otra vez tampoco duplica.
        $this->artisan('drive:local', ['action' => 'upload'])->assertExitCode(0);

        $this->assertCount(1, $files);
        $this->assertSame(1, DriveFile::count());
    }
}
