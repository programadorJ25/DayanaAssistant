<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * No se pudo leer el comprobante. $reason es un código corto y seguro
 * (sin contenido del comprobante): too_large, unsupported, api_error,
 * no_result, invalid_result.
 */
class ExtractionFailedException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }
}
