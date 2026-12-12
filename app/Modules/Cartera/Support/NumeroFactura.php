<?php

namespace App\Modules\Cartera\Support;

use App\Models\EmpresaConfig;
use App\Modules\Cartera\Actions\SiguienteConsecutivoFactura;
use RuntimeException;

/**
 * Número de la próxima factura de venta (prefijo DIAN + fecha + consecutivo
 * dentro del rango autorizado). Antes vivía privado en PedidosB2BController;
 * la factura Dropi al despachar necesita el mismo consecutivo, no otro.
 *
 * Multiempresa · cada razón social numera con SU prefijo y SU rango, y como
 * el consecutivo se lleva por prefijo, cada una tiene su propia secuencia. La
 * principal sigue leyendo los ajustes `empresa.*` de siempre.
 */
class NumeroFactura
{
    public static function siguiente(?EmpresaConfig $empresa = null): string
    {
        if ($empresa && ! $empresa->es_principal) {
            if (blank($empresa->prefijo_dian)) {
                throw new RuntimeException(
                    "La empresa {$empresa->nombreCorto()} no tiene prefijo de facturación. Configuralo en Configuración → Empresas."
                );
            }
            $prefijo = $empresa->prefijo_dian.'-'.now()->format('ymd').'-';

            return SiguienteConsecutivoFactura::run($prefijo, 4, $empresa->rango_hasta ?: null);
        }

        $prefijo = (setting('empresa.prefijo_dian') ?: 'FV') . '-' . now()->format('ymd') . '-';
        $rangoHasta = (int) setting('empresa.rango_hasta', 0) ?: null;

        return SiguienteConsecutivoFactura::run($prefijo, 4, $rangoHasta);
    }

    /**
     * Factura de Dropi cuando la hace Great Baby (7-nov: misma empresa, otra
     * resolución). Su consecutivo es aparte para no gastar el rango de Great
     * Baby ni confundirse con sus facturas; el número DIAN lo pone SIIGO con la
     * resolución de Dropi (queda en `numero_siigo`).
     *
     * Consecutivo continuo (11-dic-2026, «es muy importante la numeración
     * interna de nosotros»): DRP-000009, DRP-000010… sin fecha. Antes era
     * DRP-261211-0001 y volvía a 0001 cada día, así que no servía para ver que
     * no faltara ninguna. Siguió desde las 8 que ya había (migración
     * 2026_12_11_200000); esas conservan su número.
     */
    public const PREFIJO_DROPI = 'DRP-';

    public static function dropi(): string
    {
        return SiguienteConsecutivoFactura::run(self::PREFIJO_DROPI, 6, null);
    }
}
