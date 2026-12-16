<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Error de la API de Google. Nunca incluye cuerpos de respuesta ni
 * tokens en el mensaje.
 */
class DriveApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $status = null,
        public readonly bool $retryable = false
    ) {
        parent::__construct($message);
    }
}
