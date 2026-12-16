<?php

namespace App\Support;

/**
 * PNG real y visible (barras de color y degradado), generado en PHP puro
 * (zlib + crc32), sin extensiones de imagen. Sirve para pruebas de subida.
 */
final class SampleImage
{
    public static function png(int $width = 480, int $height = 270): string
    {
        $bars = [
            [255, 255, 255], [255, 221, 0], [0, 200, 220], [0, 190, 70],
            [220, 0, 200], [230, 30, 30], [20, 60, 220],
        ];

        $raw = '';

        for ($y = 0; $y < $height; $y++) {
            $raw .= "\x00"; // filtro: ninguno

            for ($x = 0; $x < $width; $x++) {
                if ($x < 4 || $y < 4 || $x >= $width - 4 || $y >= $height - 4) {
                    $pixel = [30, 30, 30]; // borde
                } elseif ($y < (int) ($height * 0.66)) {
                    $pixel = $bars[intdiv($x * count($bars), $width)];
                } else {
                    $gray = (int) (255 * $x / ($width - 1));
                    $pixel = [$gray, $gray, $gray];
                }

                $raw .= chr($pixel[0]) . chr($pixel[1]) . chr($pixel[2]);
            }
        }

        return "\x89PNG\r\n\x1a\n"
            . self::chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            . self::chunk('IDAT', gzcompress($raw, 6))
            . self::chunk('IEND', '');
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data))
            . $type
            . $data
            . pack('N', crc32($type . $data));
    }
}
