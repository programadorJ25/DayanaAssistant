<?php

namespace Tests\Feature;

use Tests\TestCase;

class WaitForDatabaseTest extends TestCase
{
    public function test_succeeds_when_the_database_is_available(): void
    {
        $this->artisan('assistant:wait-for-db', [
            '--timeout' => 5,
            '--interval' => 1,
        ])
            ->expectsOutputToContain('Base de datos disponible')
            ->assertExitCode(0);
    }

    public function test_fails_after_the_timeout_when_the_database_never_responds(): void
    {
        if (!extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('Requiere la extensión pdo_mysql.');
        }

        // Puerto 1: la conexión se rechaza de inmediato.
        config(['database.connections.unreachable' => [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => '1',
            'database' => 'inexistente',
            'username' => 'inexistente',
            'password' => '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
        ]]);

        $this->artisan('assistant:wait-for-db', [
            '--connection' => 'unreachable',
            '--timeout' => 1,
            '--interval' => 1,
        ])->assertExitCode(1);
    }
}
