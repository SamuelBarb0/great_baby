<?php

namespace App\Modules\Siigo\Support;

use App\Modules\Contabilidad\Enums\LineaNegocio;

/**
 * Centro de costo de SIIGO de un documento, según su línea de negocio.
 *
 * Contabilidad saca los informes por línea, y en la cuenta real los recibos,
 * egresos, compras y comprobantes contables lo EXIGEN (17-dic-2026). En
 * facturas, compras, recibos y egresos va en la raíz del documento; en los
 * comprobantes contables, en cada línea.
 */
class CentroCosto
{
    private const REGLAS = [
        'great_baby' => 'siigo.centro_costo_great_baby',
        'dropi' => 'siigo.centro_costo_dropi',
    ];

    /**
     * Id del centro de costo, o null si no está configurado (no se manda).
     *
     * @param  string|null  $respaldo  regla general del documento, para cuando la línea no tiene el suyo
     */
    public static function de(LineaNegocio|string|null $linea, ?string $respaldo = null): ?int
    {
        $linea = $linea instanceof LineaNegocio ? $linea : LineaNegocio::tryFrom((string) $linea);
        $regla = self::REGLAS[($linea ?? LineaNegocio::GreatBaby)->value];

        return (int) setting($regla, 0) ?: ($respaldo ? ((int) setting($respaldo, 0) ?: null) : null);
    }

    /** El bloque listo para sumar a un documento o a una línea: vacío si no hay centro. */
    public static function bloque(LineaNegocio|string|null $linea, ?string $respaldo = null): array
    {
        $id = self::de($linea, $respaldo);

        return $id ? ['cost_center' => $id] : [];
    }
}
