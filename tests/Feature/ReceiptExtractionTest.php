<?php

namespace Tests\Feature;

use App\Exceptions\ExtractionFailedException;
use App\Services\ReceiptExtractionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesAssistantUser;
use Tests\TestCase;

/**
 * Normalización de lo que "lee" la IA: nunca se confía en la respuesta tal cual.
 */
class ReceiptExtractionTest extends TestCase
{
    use CreatesAssistantUser;
    use RefreshDatabase;

    protected ReceiptExtractionService $svc;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureAssistant();
        $this->svc = app(ReceiptExtractionService::class);
    }

    public function test_amounts_are_normalized_to_two_decimal_strings(): void
    {
        // Pares [entrada, esperado]: una llave float se truncaría a entero.
        $cases = [
            ['1,234.50', '1234.50'],
            ['1.234,50', '1234.50'],
            ['$ 1 234.5', '1234.50'],
            ['1234', '1234.00'],
            ['12,5', '12.50'],
            ['1,234', '1234.00'],
            ['1.234', '1234.00'],
            ['0.10', '0.10'],
            ['007.00', '7.00'],
            [1234.5, '1234.50'],
            [9999999.99, '9999999.99'],
        ];

        foreach ($cases as [$input, $expected]) {
            $this->assertSame($expected, $this->svc->amount($input), (string) $input);
        }
    }

    public function test_invalid_amounts_are_rejected(): void
    {
        foreach ([null, '', 'abc', '0', '0.00', '-5', '(5.00)', '1,234.567', '10000000', true, [], '99999999999'] as $bad) {
            $this->assertNull($this->svc->amount($bad), json_encode($bad));
        }
    }

    public function test_cents_are_exact_integers(): void
    {
        $this->assertSame(123450, $this->svc->cents('1234.50'));
        $this->assertSame(10, $this->svc->cents('0.10'));
    }

    public function test_text_is_cleaned_without_touching_harmless_numbers(): void
    {
        $this->assertSame('Tel 5512345678', $this->svc->cleanText('Tel 5512345678', 100));
        $this->assertSame('Folio 000123456789', $this->svc->cleanText("Folio\t000123456789", 100));
        $this->assertSame('a b', $this->svc->cleanText("a\x00\x1F  b", 100));
        $this->assertSame('abcde', $this->svc->cleanText('abcdefgh', 5));
        $this->assertNull($this->svc->cleanText('   ', 10));
        $this->assertNull($this->svc->cleanText(null, 10));
        $this->assertNull($this->svc->cleanText(['x'], 10));
    }

    public function test_card_numbers_and_secrets_are_masked(): void
    {
        $this->assertSame('pago [omitido]', $this->svc->cleanText('pago 4111 1111 1111 1111', 100));
        $this->assertSame('pago [omitido]', $this->svc->cleanText('pago 4111-1111-1111-1111', 100));
        $this->assertSame('tarjeta [omitido]', $this->svc->cleanText('tarjeta CVV: 123', 100));
        $this->assertStringNotContainsString('9876', (string) $this->svc->cleanText('NIP 9876', 100));
    }

    public function test_normalize_validates_every_field(): void
    {
        $out = $this->svc->normalize([
            'is_receipt' => true,
            'legibility' => 'excelente',
            'merchant' => '  Tienda   X ',
            'purchase_date' => '2026-02-30',
            'purchase_time' => '25:61',
            'total' => '100.00',
            'subtotal' => '80.00',
            'tax' => '12.80',
            'currency' => 'xyz',
            'folio' => null,
            'concept' => 'Comida',
            'category' => 'inventada',
            'payment_method' => 'cripto',
            'card_last4' => '12',
        ]);

        $this->assertSame('Tienda X', $out['merchant']);
        $this->assertNull($out['purchase_date']);
        $this->assertNull($out['purchase_time']);
        $this->assertNull($out['currency']);
        $this->assertNull($out['category']);
        $this->assertNull($out['payment_method']);
        $this->assertNull($out['card_last4']);
        $this->assertSame('partial', $out['legibility']);
        // 80.00 + 12.80 ≠ 100.00
        $this->assertNotEmpty($out['warnings']);
    }

    public function test_consistent_totals_have_no_warning_and_a_one_cent_rounding_is_tolerated(): void
    {
        $ok = $this->svc->normalize([
            'is_receipt' => true, 'legibility' => 'good',
            'total' => '116.00', 'subtotal' => '100.00', 'tax' => '16.00',
        ]);
        $this->assertSame([], $ok['warnings']);

        $rounding = $this->svc->normalize([
            'is_receipt' => true, 'legibility' => 'good',
            'total' => '116.01', 'subtotal' => '100.00', 'tax' => '16.00',
        ]);
        $this->assertSame([], $rounding['warnings']);
    }

    public function test_oversized_and_unsupported_files_fail_without_calling_openai(): void
    {
        Http::fake(['*' => Http::response([], 500)]);

        config(['assistant.expenses.ocr_max_mb' => 1]);

        try {
            $this->svc->extract(str_repeat('x', 1024 * 1024 + 1), 'image/jpeg');
            $this->fail('Debió fallar por tamaño.');
        } catch (ExtractionFailedException $e) {
            $this->assertSame('too_large', $e->reason);
        }

        try {
            $this->svc->extract('abc', 'image/heic');
            $this->fail('Debió fallar por formato.');
        } catch (ExtractionFailedException $e) {
            $this->assertSame('unsupported', $e->reason);
        }

        Http::assertNothingSent();
    }

    public function test_a_malformed_model_answer_is_reported_without_leaking_content(): void
    {
        Http::fake([
            'api.openai.com/v1/responses/input_tokens' => Http::response(['input_tokens' => 100], 200),
            'api.openai.com/v1/responses' => Http::response([
                'id' => 'r', 'model' => 'gpt-5-mini',
                'usage' => ['input_tokens' => 100, 'output_tokens' => 10, 'total_tokens' => 110],
                'output' => [['type' => 'function_call', 'name' => 'record_receipt', 'call_id' => 'c', 'arguments' => 'no es json']],
            ], 200),
        ]);

        try {
            $this->svc->extract('abc', 'image/png');
            $this->fail('Debió fallar.');
        } catch (ExtractionFailedException $e) {
            $this->assertSame('invalid_result', $e->reason);
        }
    }
}
