<?php

namespace App\Modules\Cartera\Support;

/**
 * Parte una línea cuyo precio ya trae el IVA.
 *
 * Se parte del total que paga el cliente y de ahí sale la base; al revés (la
 * base unitaria redondeada por la cantidad) el total se corría unos centavos:
 * 22 de las primeras 48 ventas directas no habrían cuadrado con su pago.
 */
class IvaIncluido
{
    /** @return array{precio_unit:float,bruto:float,descuento:float,neto:float,iva:float,total:float} */
    public static function partir(float $precioConIva, float $cantidad, float $ivaPct, float $descuentoPct = 0): array
    {
        $factor = 1 + $ivaPct / 100;
        $brutoConIva = round($cantidad * $precioConIva, 2);
        // El mismo redondeo de VentaDirectaItem::total(), que es lo que se le cobra.
        $total = round($cantidad * $precioConIva * (1 - $descuentoPct / 100), 2);
        $bruto = round($brutoConIva / $factor, 2);
        $neto = round($total / $factor, 2);

        return [
            'precio_unit' => round($precioConIva / $factor, 2),
            'bruto' => $bruto,
            'descuento' => round($bruto - $neto, 2),
            'neto' => $neto,
            'iva' => round($total - $neto, 2),
            'total' => $total,
        ];
    }
}
