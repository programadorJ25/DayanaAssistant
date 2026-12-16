<?php

namespace App\Services;

/**
 * Utilidades de texto para la memoria: normalización sin acentos,
 * palabras clave, similitud y estimación de tokens.
 */
class TextTools
{
    protected const STOPWORDS = [
        'para', 'como', 'pero', 'porque', 'cuando', 'donde', 'quien',
        'este', 'esta', 'esto', 'estos', 'estas', 'ese', 'esa', 'eso',
        'esos', 'esas', 'aquel', 'aquella', 'sobre', 'entre', 'hasta',
        'desde', 'hacia', 'tiene', 'tienen', 'tengo', 'hacer', 'hace',
        'hizo', 'fue', 'fueron', 'son', 'sera', 'seran', 'habia',
        'puede', 'pueden', 'quiero', 'necesito', 'favor', 'dayana',
        'hola', 'gracias', 'ahora', 'luego', 'tambien', 'ademas',
        'cual', 'cuales', 'cuanto', 'cuantos', 'algo', 'alguien',
        'todo', 'todos', 'toda', 'todas', 'otro', 'otra', 'otros',
        'mismo', 'misma', 'muy', 'mas', 'menos', 'con', 'sin', 'por',
        'que', 'una', 'uno', 'unos', 'unas', 'los', 'las', 'del',
        'nos', 'les', 'sus', 'mis', 'tus', 'ver', 'dime', 'dame',
        'recuerda', 'recuerdas', 'sabes', 'acuerdas', 'decidimos',
        'acordamos', 'informacion', 'dato', 'datos',
    ];

    /**
     * Minúsculas, sin acentos y solo letras, números y espacios.
     */
    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');

        $text = strtr($text, [
            'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a',
            'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
            'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
            'ñ' => 'n',
        ]);

        $text = preg_replace('/[^a-z0-9]+/u', ' ', $text) ?? '';

        return trim($text);
    }

    /**
     * Palabras distintas de longitud mínima, sin palabras vacías.
     *
     * @return array<int,string>
     */
    public static function tokens(string $text, int $minLength = 3): array
    {
        $words = explode(' ', self::normalize($text));

        $words = array_filter(
            $words,
            fn($word) => $word !== ''
                && strlen($word) >= $minLength
                && !in_array($word, self::STOPWORDS, true)
        );

        return array_values(array_unique($words));
    }

    /**
     * Palabras clave para búsqueda (las más largas primero).
     *
     * @return array<int,string>
     */
    public static function keywords(
        string $text,
        int $max = 8,
        int $minLength = 4
    ): array {
        $words = self::tokens($text, $minLength);

        usort($words, fn($a, $b) => strlen($b) <=> strlen($a));

        return array_slice($words, 0, max(1, $max));
    }

    /**
     * Similitud de Jaccard (0 a 1) entre dos conjuntos de palabras.
     *
     * @param array<int,string> $a
     * @param array<int,string> $b
     */
    public static function jaccard(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }

        $intersection = count(array_intersect($a, $b));
        $union = count(array_unique(array_merge($a, $b)));

        return $union === 0 ? 0.0 : $intersection / $union;
    }

    /**
     * Estimación conservadora de tokens (1 token ≈ 3 caracteres en
     * español). Sirve para respetar el tope de contexto sin llamar a
     * ningún servicio externo.
     */
    public static function estimateTokens(string $text): int
    {
        return (int) ceil(mb_strlen($text, 'UTF-8') / 3);
    }

    public static function truncate(string $text, int $maxChars): string
    {
        $text = trim($text);

        if (mb_strlen($text, 'UTF-8') <= $maxChars) {
            return $text;
        }

        return rtrim(
            mb_substr($text, 0, max(1, $maxChars - 1), 'UTF-8')
        ) . '…';
    }

    public static function collapseWhitespace(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }
}
