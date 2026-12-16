<?php

namespace App\Services;

/**
 * Evita que contraseñas, llaves, tokens o números de tarjeta o cuenta
 * entren a la memoria o a los resúmenes. Es deliberadamente
 * conservador: ante la duda, no se guarda.
 */
class SensitiveDataGuard
{
    protected const PATTERNS = [
        // Palabras que indican una credencial o dato financiero.
        '/(contrase[ñn]a|password|passwd|\bpwd\b|api[\s_-]?key|apikey'
        . '|\btoken\b|\bsecret[oa]?\b|\bcvv\b|\bnip\b|\bclabe\b'
        . '|n[uú]mero de (tarjeta|cuenta)|clave (de acceso|secreta|privada))/iu',

        // Llaves con formato conocido y cadenas largas tipo token.
        '/\bsk-[A-Za-z0-9_-]{16,}/',
        '/\b[A-Za-z0-9+\/_-]{40,}={0,2}/',

        // Números de 13 a 19 dígitos (tarjeta, CLABE).
        '/\b(?:\d[ -]?){13,19}\b/',
    ];

    /**
     * Devuelve una descripción del problema o null si el texto es seguro.
     */
    public static function check(string $text): ?string
    {
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return 'El texto parece contener una contraseña, '
                    . 'llave, token o número de tarjeta/cuenta. '
                    . 'No guardo ese tipo de datos.';
            }
        }

        return null;
    }
}
