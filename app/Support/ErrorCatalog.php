<?php

namespace App\Support;

/**
 * Catálogo de errores de Dayana: código estable, categoría, descripción
 * comprensible, si puede reintentarse y qué hacer. Los textos son para el
 * usuario (breves, sin detalles técnicos).
 */
final class ErrorCatalog
{
    public const AI_UNAVAILABLE = 'DAY-AI-001';
    public const AI_BUDGET = 'DAY-AI-002';
    public const AI_ROUNDS = 'DAY-AI-003';
    public const DB = 'DAY-DB-001';
    public const TELEGRAM = 'DAY-TG-001';
    public const DRIVE_DISCONNECTED = 'DAY-GD-001';
    public const DRIVE_SAVE = 'DAY-GD-002';
    public const OCR = 'DAY-OCR-001';
    public const MEMORY = 'DAY-MEM-001';
    public const QUEUE = 'DAY-QUEUE-001';
    public const VALIDATION = 'DAY-VAL-001';
    public const INTERNAL = 'DAY-INT-001';

    /** @var array<string,array{category:string,message:string,retryable:bool,action:string}> */
    public const ENTRIES = [
        self::AI_UNAVAILABLE => [
            'category' => 'ai',
            'message' => 'No pude comunicarme con la inteligencia artificial.',
            'retryable' => true,
            'action' => 'Reenvía tu mensaje en unos minutos. Los comandos (/pendientes, /hoy, /gastos…) siguen disponibles.',
        ],
        self::AI_BUDGET => [
            'category' => 'ai',
            'message' => 'Se alcanzó el presupuesto de inteligencia artificial.',
            'retryable' => false,
            'action' => 'Los comandos y recordatorios siguen funcionando. Revisa /consumo.',
        ],
        self::AI_ROUNDS => [
            'category' => 'ai',
            'message' => 'La solicitud necesitó más pasos de los permitidos por mensaje.',
            'retryable' => true,
            'action' => 'Pídeme solo lo que quedó pendiente (por ejemplo: «continúa con lo pendiente»).',
        ],
        self::DB => [
            'category' => 'database',
            'message' => 'No pude consultar o guardar en la base de datos.',
            'retryable' => true,
            'action' => 'Intenta de nuevo en unos minutos; el administrador ya fue avisado si persiste.',
        ],
        self::TELEGRAM => [
            'category' => 'telegram',
            'message' => 'Hubo un problema de comunicación con Telegram.',
            'retryable' => true,
            'action' => 'Se reintentará la entrega; no repitas la solicitud.',
        ],
        self::DRIVE_DISCONNECTED => [
            'category' => 'drive',
            'message' => 'Google Drive está desconectado o la autorización fue revocada.',
            'retryable' => true,
            'action' => 'Usa /drive conectar y luego reintenta; tu archivo no se pierde.',
        ],
        self::DRIVE_SAVE => [
            'category' => 'drive',
            'message' => 'No pude guardar el archivo en Google Drive.',
            'retryable' => true,
            'action' => 'Se reintentará solo, o usa /drive reintentar. No lo envíes otra vez.',
        ],
        self::OCR => [
            'category' => 'ocr',
            'message' => 'No pude leer el comprobante por completo.',
            'retryable' => true,
            'action' => 'El original está guardado. Corrige con /corregir o envía una foto más nítida.',
        ],
        self::MEMORY => [
            'category' => 'memory',
            'message' => 'No pude consultar o guardar la memoria.',
            'retryable' => true,
            'action' => 'Continúo sin ese contexto; puedes repetir lo que quieras que recuerde.',
        ],
        self::QUEUE => [
            'category' => 'queue',
            'message' => 'El procesamiento de mensajes está detenido o retrasado.',
            'retryable' => true,
            'action' => 'El administrador fue avisado; tu mensaje se conserva y se atenderá al recuperarse.',
        ],
        self::VALIDATION => [
            'category' => 'validation',
            'message' => 'Faltan datos o no son válidos.',
            'retryable' => false,
            'action' => 'Revisa lo que te indico y vuelve a intentarlo.',
        ],
        self::INTERNAL => [
            'category' => 'internal',
            'message' => 'Ocurrió un error interno inesperado.',
            'retryable' => true,
            'action' => 'Intenta de nuevo; si persiste, comparte la referencia con el administrador.',
        ],
    ];

    public static function get(string $code): array
    {
        return self::ENTRIES[$code] ?? self::ENTRIES[self::INTERNAL];
    }
}
