<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Destino jerárquico de un archivo en Drive. Solo describe la ruta
 * (no toca Drive); DriveStorageService la resuelve y crea las carpetas
 * bajo demanda.
 *
 *   Dayana Assistant /
 *     <Área> /
 *       Gastos / <Año> / <NN - Mes> / <Viaje> / Comprobantes | Reportes
 *       Servicios / <Cliente> / <Visita u OT> / Fotografías | Reportes
 *       Documentos generales
 *     Pruebas
 */
final class DriveDestination
{
    public const MONTHS = [
        1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril',
        5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto',
        9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre',
        12 => 'Diciembre',
    ];

    public const EXPENSE_LEAVES = ['Comprobantes', 'Reportes'];
    public const SERVICE_LEAVES = ['Fotografías', 'Reportes'];

    /**
     * @param string[] $relative carpetas bajo la raíz (y el área, si hay)
     */
    private function __construct(
        public readonly string $kind,
        public readonly string $category,
        public readonly ?string $workspace,
        public readonly array $relative,
        public readonly ?CarbonImmutable $date = null
    ) {}

    /**
     * $date: la fecha del gasto TAL COMO es para el usuario (una cadena
     * "2026-03-14" no se desplaza por zona horaria; si pasas un objeto de
     * fecha, que ya venga en la zona del usuario).
     */
    public static function expense(
        string $workspace,
        DateTimeInterface|string $date,
        string $trip,
        string $leaf = 'Comprobantes'
    ): self {
        $when = CarbonImmutable::parse($date);

        return new self('expense', 'gastos', self::slug($workspace), [
            'Gastos',
            (string) $when->year,
            sprintf('%02d - %s', $when->month, self::MONTHS[$when->month]),
            self::name($trip, 'viaje'),
            self::leaf($leaf, self::EXPENSE_LEAVES),
        ], $when);
    }

    public static function service(
        string $workspace,
        string $client,
        string $visit,
        string $leaf = 'Fotografías'
    ): self {
        return new self('service', 'servicios', self::slug($workspace), [
            'Servicios',
            self::name($client, 'cliente'),
            self::name($visit, 'visita u orden de trabajo'),
            self::leaf($leaf, self::SERVICE_LEAVES),
        ]);
    }

    public static function general(string $workspace): self
    {
        return new self('general', 'documentos', self::slug($workspace), [
            'Documentos generales',
        ]);
    }

    /** Archivos de prueba: fuera de cualquier área. */
    public static function test(): self
    {
        return new self('test', 'pruebas', null, ['Pruebas']);
    }

    /** Última carpeta (donde cae el archivo). */
    public function leafName(): string
    {
        return $this->relative[array_key_last($this->relative)];
    }

    // ------------------------------------------------------------

    private static function slug(string $workspace): string
    {
        $workspace = mb_strtolower(trim($workspace));

        if ($workspace === '') {
            throw new InvalidArgumentException('Indica el área.');
        }

        return $workspace;
    }

    /**
     * Nombre de carpeta seguro: sin separadores ni caracteres de control.
     */
    private static function name(string $value, string $label): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', ' ', $value) ?? '';
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        if ($value === '' || $value === '.' || $value === '..') {
            throw new InvalidArgumentException("Indica el nombre de {$label}.");
        }

        return mb_substr($value, 0, 100);
    }

    /**
     * @param string[] $allowed
     */
    private static function leaf(string $value, array $allowed): string
    {
        $wanted = self::fold($value);

        foreach ($allowed as $name) {
            if (self::fold($name) === $wanted) {
                return $name;
            }
        }

        throw new InvalidArgumentException(
            'Subcarpeta no válida. Usa: ' . implode(', ', $allowed) . '.'
        );
    }

    private static function fold(string $value): string
    {
        return mb_strtolower(strtr(trim($value), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u',
        ]));
    }
}
