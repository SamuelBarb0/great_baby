<?php

namespace App\Modules\Dropi\Support;

/**
 * Un color por transportadora, para reconocerla de un vistazo en la estación de
 * empaque (3-dic-2026, Samuel: «que la transportadora se viera más grande y al
 * lado de la guía, con colores»; los colores los escogió él). Las cuatro de los últimos 30 días en prod:
 * ENVIA, INTERRAPIDISIMO, COORDINADORA y TCC; cualquier otra sale en gris.
 */
class ColorTransportadora
{
    /** nombre en mayúsculas => [fondo, texto] */
    private const COLORES = [
        'ENVIA' => ['#dc2626', '#ffffff'],
        'INTERRAPIDISIMO' => ['#f97316', '#111827'],
        'COORDINADORA' => ['#2563eb', '#ffffff'],
        'TCC' => ['#facc15', '#111827'],
    ];

    private const OTRA = ['#4b5563', '#ffffff'];

    /** @return array{0: string, 1: string} [fondo, texto] */
    public static function de(?string $transportadora): array
    {
        $nombre = mb_strtoupper(trim((string) $transportadora));
        $nombre = str_replace(['Í', 'Á', 'É', 'Ó', 'Ú'], ['I', 'A', 'E', 'O', 'U'], $nombre);
        foreach (self::COLORES as $clave => $color) {
            if (str_contains($nombre, $clave)) {
                return $color;
            }
        }

        return self::OTRA;
    }
}
