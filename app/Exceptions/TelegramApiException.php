<?php

namespace App\Exceptions;

use RuntimeException;

/** Falla de comunicación o rechazo de Telegram. */
class TelegramApiException extends RuntimeException {}
