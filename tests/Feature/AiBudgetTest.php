<?php

namespace Tests\Feature;

use App\Exceptions\AiBudgetExceededException;
use App\Models\AiUsageLog;
use App\Services\AiUsageService;
use App\Services\TelegramMessageHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesAssistantUser;
use Tests\TestCase;

/**
 * Control de presupuesto de IA, sin llamadas reales a OpenAI.
 */
class AiBudgetTest extends TestCase
{
    use CreatesAssistantUser;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureAssistant();
    }

    protected function spend(float $usd): void
    {
        AiUsageLog::create([
            'request_uuid' => (string) Str::uuid(),
            'model' => 'gpt-5-mini',
            'operation' => 'text',
            'status' => 'completed',
            'estimated_cost_usd' => $usd,
        ]);
    }

    public function test_reserve_creates_a_reservation_with_a_positive_cost(): void
    {
        $log = app(AiUsageService::class)
            ->reserve('gpt-5-mini', 1000, 500);

        $this->assertSame('reserved', $log->status);
        $this->assertGreaterThan(0, (float) $log->reserved_cost_usd);
    }

    public function test_assert_available_fails_when_the_daily_budget_is_spent(): void
    {
        $this->spend(0.50);

        $this->expectException(AiBudgetExceededException::class);

        app(AiUsageService::class)->assertAvailable();
    }

    public function test_reserve_rejects_a_request_larger_than_the_remaining_budget(): void
    {
        $this->spend(0.499);

        $this->expectException(AiBudgetExceededException::class);

        app(AiUsageService::class)
            ->reserve('gpt-5-mini', 1000, 2000);
    }

    public function test_disabled_ai_is_rejected(): void
    {
        config(['assistant.ai.enabled' => false]);

        $this->expectException(AiBudgetExceededException::class);

        app(AiUsageService::class)->assertAvailable();
    }

    public function test_complete_replaces_the_reservation_with_the_real_cost(): void
    {
        $usage = app(AiUsageService::class);
        $log = $usage->reserve('gpt-5-mini', 1000, 500);

        $usage->complete($log, [
            'id' => 'resp_test',
            'model' => 'gpt-5-mini',
            'usage' => [
                'input_tokens' => 1000,
                'output_tokens' => 200,
                'total_tokens' => 1200,
            ],
        ]);

        $log->refresh();

        $this->assertSame('completed', $log->status);
        $this->assertSame(0.0, (float) $log->reserved_cost_usd);
        // (1000 * 0.25 + 200 * 2.00) / 1 000 000
        $this->assertEqualsWithDelta(
            0.00065,
            (float) $log->estimated_cost_usd,
            0.000001
        );
    }

    public function test_an_uncertain_call_keeps_its_reservation_counted(): void
    {
        $usage = app(AiUsageService::class);
        $log = $usage->reserve('gpt-5-mini', 1000, 500);

        $usage->markUncertain($log);

        $totals = $usage->totals();

        $this->assertGreaterThan(0, $totals['daily_reserved']);
        $this->assertSame('uncertain', $log->fresh()->status);
    }

    public function test_basic_commands_work_without_calling_the_ai(): void
    {
        $this->spend(0.50);
        $this->createAssistantUser();

        Http::fake([
            'api.telegram.org/*' =>
                Http::response($this->telegramOk(), 200),
            'api.openai.com/*' => Http::response([], 500),
        ]);

        app(TelegramMessageHandler::class)
            ->handle($this->telegramUpdate(2001, '/ping'));

        Http::assertSent(fn($request) =>
            str_contains($request->url(), 'sendMessage')
            && str_contains($request['text'], 'en línea'));

        Http::assertNotSent(fn($request) =>
            str_contains($request->url(), 'api.openai.com'));
    }

    public function test_natural_language_with_no_budget_does_not_call_openai(): void
    {
        $this->spend(0.50);
        $this->createAssistantUser();

        Http::fake([
            'api.telegram.org/*' =>
                Http::response($this->telegramOk(), 200),
            'api.openai.com/*' => Http::response([], 500),
        ]);

        app(TelegramMessageHandler::class)
            ->handle($this->telegramUpdate(2002, 'Hola Dayana'));

        Http::assertSent(fn($request) =>
            str_contains($request->url(), 'sendMessage')
            && str_contains($request['text'], 'PROTECCIÓN DE PRESUPUESTO'));

        Http::assertNotSent(fn($request) =>
            str_contains($request->url(), 'api.openai.com'));
    }
}
