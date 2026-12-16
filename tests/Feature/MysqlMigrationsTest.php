<?php

namespace Tests\Feature;

use App\Models\Memory;
use App\Models\User;
use App\Services\MemoryService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Compatibilidad de las migraciones con MySQL real.
 *
 * Se OMITE por defecto. Solo corre si defines, en tu terminal (no en .env):
 *
 *   MYSQL_VERIFY_DATABASE=dayana_verify   (debe terminar en _verify y estar VACÍA)
 *   MYSQL_VERIFY_USERNAME / MYSQL_VERIFY_PASSWORD
 *   MYSQL_VERIFY_HOST (opcional, 127.0.0.1)  MYSQL_VERIFY_PORT (opcional, 3306)
 *
 * Nunca usa la conexión de tu .env. Aborta si la base no está vacía o si el
 * nombre no termina en _verify. Al final revierte todo y la deja vacía.
 */
class MysqlMigrationsTest extends TestCase
{
    protected ?string $previous = null;

    protected function setUp(): void
    {
        parent::setUp();

        $database = getenv('MYSQL_VERIFY_DATABASE') ?: '';

        if ($database === '') {
            $this->markTestSkipped('MYSQL_VERIFY_DATABASE no está definida.');
        }

        $this->assertStringEndsWith(
            '_verify',
            $database,
            'La base de verificación debe terminar en _verify.'
        );

        // Nunca la base de desarrollo ni cualquier otra ya configurada.
        foreach ((array) config('database.connections') as $name => $connection) {
            if (($connection['database'] ?? null) === $database) {
                $this->fail("La base {$database} coincide con la conexión {$name}.");
            }
        }

        config(['database.connections.mysql_verify' => [
            'driver' => 'mysql',
            'host' => getenv('MYSQL_VERIFY_HOST') ?: '127.0.0.1',
            'port' => getenv('MYSQL_VERIFY_PORT') ?: '3306',
            'database' => $database,
            'username' => getenv('MYSQL_VERIFY_USERNAME') ?: '',
            'password' => getenv('MYSQL_VERIFY_PASSWORD') ?: '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
            'engine' => null,
        ]]);

        $tables = DB::connection('mysql_verify')
            ->select('SHOW TABLES');

        $this->assertCount(
            0,
            $tables,
            'La base de verificación no está vacía; no se toca.'
        );

        $this->previous = config('database.default');
        config(['database.default' => 'mysql_verify']);
        DB::setDefaultConnection('mysql_verify');
    }

    protected function tearDown(): void
    {
        if ($this->previous !== null) {
            // Solo llegamos aquí tras verificar que la base estaba vacía.
            Artisan::call('migrate:reset', [
                '--database' => 'mysql_verify',
                '--force' => true,
            ]);

            DB::setDefaultConnection($this->previous);
            config(['database.default' => $this->previous]);
        }

        parent::tearDown();
    }

    public function test_all_migrations_run_and_memory_works_on_mysql(): void
    {
        Artisan::call('migrate', [
            '--database' => 'mysql_verify',
            '--force' => true,
        ]);

        foreach (['memories', 'memory_events', 'conversation_summaries'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Falta {$table}");
        }

        // El índice único de duplicados existe de verdad.
        $indexes = collect(DB::select('SHOW INDEX FROM memories'))
            ->pluck('Key_name')->unique()->all();

        $this->assertContains('memories_unique_content', $indexes);

        $user = User::create([
            'name' => 'Verificación',
            'email' => 'verify@example.test',
            'password' => 'x-verify-only',
            'telegram_user_id' => '999',
            'timezone' => 'America/Mexico_City',
        ]);

        $service = app(MemoryService::class);

        $first = $service->remember($user, [
            'content' => 'Prefiere reportes en español, cortos',
            'category' => 'preference',
        ]);

        $again = $service->remember($user, [
            'content' => 'prefiere reportes en español cortos',
            'category' => 'preference',
        ]);

        $this->assertTrue($first['created']);
        $this->assertSame(1, Memory::count());
        $this->assertSame(
            $first['memory']['id'],
            $again['memory']['id']
        );

        // La restricción única rechaza un duplicado directo.
        $row = Memory::firstOrFail();

        try {
            DB::table('memories')->insert([
                'user_id' => $row->user_id,
                'workspace_scope' => $row->workspace_scope,
                'category' => 'fact',
                'content' => 'x',
                'content_hash' => $row->content_hash,
                'status' => 'active',
                'source' => 'telegram',
                'version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('MySQL aceptó un duplicado.');
        } catch (UniqueConstraintViolationException $e) {
            $this->assertTrue(true);
        }

        $this->assertSame(
            1,
            $service->recall($user, ['query' => 'reportes'])['count']
        );

        $service->forget($user, $first['memory']['id'], 1);

        $this->assertSame(
            0,
            $service->recall($user, ['query' => 'reportes'])['count']
        );
    }
}
