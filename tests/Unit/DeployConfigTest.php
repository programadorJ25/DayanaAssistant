<?php

namespace Tests\Unit;

use App\Jobs\ProcessTelegramUpdate;
use PHPUnit\Framework\TestCase;

/**
 * Evita que la plantilla de Supervisor y la configuración de la cola se
 * desalineen sin que nadie lo note (observaciones 1, 2 y 3).
 */
class DeployConfigTest extends TestCase
{
    protected string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = dirname(__DIR__, 2);
    }

    /** @return array<string,string> programa => texto de su sección */
    protected function supervisorSections(): array
    {
        $text = file_get_contents(
            $this->root . '/deploy/supervisor/dayana.conf'
        );

        $sections = [];

        foreach (preg_split('/^\[program:/m', $text) as $i => $chunk) {
            if ($i === 0) {
                continue;
            }

            $name = strstr($chunk, ']', true);
            $sections[$name] = $chunk;
        }

        return $sections;
    }

    public function test_listener_and_worker_both_wait_for_the_database(): void
    {
        $sections = $this->supervisorSections();

        $this->assertArrayHasKey('dayana-listener', $sections);
        $this->assertArrayHasKey('dayana-worker', $sections);

        foreach (['dayana-listener', 'dayana-worker'] as $program) {
            $this->assertMatchesRegularExpression(
                '/^command=.*assistant:wait-for-db.*&&\s*exec php artisan/m',
                $sections[$program],
                "{$program} debe esperar a MySQL antes de arrancar."
            );
        }
    }

    public function test_queue_timings_are_the_agreed_ones(): void
    {
        $worker = $this->supervisorSections()['dayana-worker'];

        $this->assertSame(600, ProcessTelegramUpdate::TIMEOUT);
        $this->assertStringContainsString('--timeout=600', $worker);
        $this->assertMatchesRegularExpression(
            '/^stopwaitsecs=700$/m',
            $worker
        );
    }

    public function test_retry_after_defaults_to_660(): void
    {
        $source = file_get_contents(
            $this->root . '/config/queue.php'
        );

        $this->assertStringContainsString(
            "env('DB_QUEUE_RETRY_AFTER', 660)",
            $source
        );
    }

    public function test_supervisor_restarts_and_does_not_give_up_early(): void
    {
        foreach ($this->supervisorSections() as $name => $section) {
            $this->assertMatchesRegularExpression(
                '/^autorestart=true$/m',
                $section,
                $name
            );
            $this->assertMatchesRegularExpression(
                '/^startretries=(\d+)$/m',
                $section,
                $name
            );

            preg_match('/^startretries=(\d+)$/m', $section, $m);
            $this->assertGreaterThanOrEqual(10, (int) $m[1], $name);
        }
    }
}
