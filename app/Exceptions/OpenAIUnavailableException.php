<?php

namespace App\Exceptions;

use RuntimeException;

/** OpenAI no respondió o rechazó la petición (timeout, 5xx, red). */
class OpenAIUnavailableException extends RuntimeException {}
