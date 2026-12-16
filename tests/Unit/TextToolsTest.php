<?php

namespace Tests\Unit;

use App\Services\SensitiveDataGuard;
use App\Services\TextTools;
use PHPUnit\Framework\TestCase;

class TextToolsTest extends TestCase
{
    public function test_normalize_removes_accents_case_and_punctuation(): void
    {
        $this->assertSame(
            'cliente penoles bomba 3 carcamo',
            TextTools::normalize('Cliente Peñoles: Bomba #3 — CÁRCAMO')
        );
    }

    public function test_keywords_skip_stopwords_and_short_words(): void
    {
        $keywords = TextTools::keywords(
            '¿Qué decidimos sobre el proyecto de la bomba de Peñoles?'
        );

        $this->assertContains('proyecto', $keywords);
        $this->assertContains('penoles', $keywords);
        $this->assertNotContains('decidimos', $keywords);
        $this->assertNotContains('sobre', $keywords);
    }

    public function test_token_estimate_and_truncate(): void
    {
        $this->assertSame(4, TextTools::estimateTokens(str_repeat('a', 12)));
        $this->assertSame(
            'abcd…',
            TextTools::truncate('abcdefghij', 5)
        );
        $this->assertSame('abc', TextTools::truncate('abc', 5));
    }

    public function test_jaccard(): void
    {
        $this->assertSame(1.0, TextTools::jaccard(['a', 'b'], ['b', 'a']));
        $this->assertSame(0.0, TextTools::jaccard(['a'], ['b']));
        $this->assertSame(0.0, TextTools::jaccard([], ['b']));
    }

    public function test_sensitive_data_guard(): void
    {
        $this->assertNotNull(SensitiveDataGuard::check('la contraseña del PLC es 1234'));
        $this->assertNotNull(SensitiveDataGuard::check('API key: sk-abcdefghijklmnopqrstu'));
        $this->assertNotNull(SensitiveDataGuard::check('tarjeta 4111 1111 1111 1111'));

        $this->assertNull(SensitiveDataGuard::check('Bomba 3 con 480 V y 45 A'));
        $this->assertNull(SensitiveDataGuard::check('Serie 123456789012 del motor'));
        $this->assertNull(SensitiveDataGuard::check('Revisar el pin 3 del conector'));
    }
}
