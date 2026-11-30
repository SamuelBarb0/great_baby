<?php

namespace App\Modules\Dropi\Support;

use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;

/**
 * Con qué costo se valoriza la mercancía de Dropi que entró sin costo.
 *
 * Decisión de Samuel (29-nov-2026): a falta del costo de compra se usa el
 * precio de Dropi. El orden es del dato más real al menos real:
 *
 *   1. El costo de compra que ya tiene en el ERP (entradas `entrada_compra`
 *      con costo, ponderadas por cantidad). Es lo que de verdad costó.
 *   2. El costo que alguien puso en la ficha (`precio_proveedor` > 0).
 *      En una variante, antes va su propio precio de Dropi: la ficha es una
 *      sola para todas las variantes.
 *   3. El precio de Dropi por unidad del ERP (SincronizarPreciosDropi).
 *
 * Sin ninguno de los tres devuelve null: no se inventa un costo.
 */
class CostoArranqueDropi
{
    public static function de(?int $varianteId, ?int $productoId): ?float
    {
        $producto = $productoId ? Producto::find($productoId) : null;
        $variante = $varianteId ? ProductoVariante::find($varianteId) : null;
        $producto ??= $variante?->producto;
        if (! $producto) {
            return null;
        }

        $candidatos = $variante
            ? [self::compraReal($variante->id, null), $variante->precio_dropi, $producto->precio_proveedor, $producto->precio_dropi]
            : [self::compraReal(null, $producto->id), $producto->precio_proveedor, $producto->precio_dropi];

        foreach ($candidatos as $c) {
            if ($c !== null && (float) $c > 0) {
                return round((float) $c, 2);
            }
        }

        return null;
    }

    /**
     * Costo de compra ponderado. Con variante, el de esa variante; sin ella, el
     * del producto agregado o, si se pide para la ficha, de cualquier variante.
     */
    public static function compraReal(?int $varianteId, ?int $productoId, bool $todoElProducto = false): ?float
    {
        $q = InventarioMovimiento::query()
            ->where('tipo', 'entrada_compra')
            ->where('cantidad', '>', 0)
            ->where('costo_unit', '>', 0);

        if ($varianteId) {
            $q->where('variante_id', $varianteId);
        } elseif ($todoElProducto) {
            $q->where('producto_id', $productoId);
        } else {
            $q->where('producto_id', $productoId)->whereNull('variante_id');
        }

        $r = $q->selectRaw('SUM(cantidad) AS u, SUM(cantidad * costo_unit) AS v')->toBase()->first();

        return $r && (float) $r->u > 0 ? round((float) $r->v / (float) $r->u, 2) : null;
    }
}
