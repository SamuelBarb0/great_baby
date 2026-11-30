<?php

namespace App\Modules\Dropi\Actions;

use App\Modules\Dropi\Models\DropiVinculoProducto;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Modules\Dropi\Services\CatalogoDropi;
use App\Modules\Dropi\Support\CostoArranqueDropi;
use Illuminate\Support\Facades\DB;

/**
 * Pasa los precios de Dropi a la ficha del ERP (Samuel, 29-nov-2026): el precio
 * al dropshipper y el sugerido, en el producto y en la variante.
 *
 * Lee la FOTO del catálogo (CatalogoDropi::actualizar), no llama a Dropi. Cada
 * llave de la foto llega a su variante o producto por el vínculo; la que no
 * tiene vínculo, por el id de Dropi del producto (`dropi_sku`).
 *
 * Los precios quedan POR UNIDAD DEL ERP: la llave de un pack («X 2 CAJAS»,
 * vínculo con `unidades` = 2) de $30.000 deja $15.000. Si una variante o un
 * producto tiene varias llaves, manda la de una unidad; entre varias, la más
 * barata —para valorizar inventario no se escoge el número que lo infla—.
 *
 * Además llena el costo de la ficha que está en cero (`precio_proveedor`),
 * con el costo de compra si lo hay y si no con el precio de Dropi. Un costo
 * que alguien ya puso no se toca.
 */
class SincronizarPreciosDropi
{
    /**
     * @return array{sin_foto: bool, productos: int, variantes: int, costos_llenados: int, llaves_sin_erp: int}
     */
    public function handle(?array $foto = null): array
    {
        $foto ??= app(CatalogoDropi::class)->foto();
        $r = ['sin_foto' => $foto === null, 'productos' => 0, 'variantes' => 0, 'costos_llenados' => 0, 'llaves_sin_erp' => 0];
        if ($foto === null) {
            return $r;
        }

        $vinculos = DropiVinculoProducto::query()->get()->keyBy('sku_dropi');
        $porDropiId = Producto::query()->whereNotNull('dropi_sku')->where('dropi_sku', '<>', '')
            ->pluck('id', 'dropi_sku')->all();

        /** @var array<int, list<array{0: float, 1: ?float, 2: int}>> $deVariante */
        $deVariante = [];
        /** @var array<int, list<array{0: float, 1: ?float, 2: int}>> $deProducto */
        $deProducto = [];

        foreach ($foto['productos'] ?? [] as $p) {
            foreach ($p['llaves'] ?? [] as $ll) {
                $precio = (float) ($ll['precio'] ?? 0);
                if ($precio <= 0) {
                    continue;
                }
                $v = $vinculos->get($ll['llave']);
                $unidades = max(1, (int) ($v?->unidades ?? 1));
                $precioUnidad = [
                    round($precio / $unidades, 2),
                    (float) ($ll['precio_sugerido'] ?? 0) > 0 ? round((float) $ll['precio_sugerido'] / $unidades, 2) : null,
                    $unidades,
                ];

                if ($v?->variante_id) {
                    $deVariante[(int) $v->variante_id][] = $precioUnidad;
                } elseif ($v?->producto_id) {
                    $deProducto[(int) $v->producto_id][] = $precioUnidad;
                } elseif (isset($porDropiId[(string) $p['id']])) {
                    $deProducto[(int) $porDropiId[(string) $p['id']]][] = $precioUnidad;
                } else {
                    $r['llaves_sin_erp']++;
                }
            }
        }

        DB::transaction(function () use ($deVariante, &$deProducto, &$r) {
            foreach (ProductoVariante::query()->whereIn('id', array_keys($deVariante))->get() as $variante) {
                [$precio, $sugerido] = self::elegir($deVariante[$variante->id]);
                // El producto de una variante muestra el más barato de sus variantes.
                $deProducto[(int) $variante->producto_id] = array_merge($deProducto[(int) $variante->producto_id] ?? [], $deVariante[$variante->id]);

                $variante->forceFill(['precio_dropi' => $precio, 'precio_sugerido_dropi' => $sugerido]);
                if ($variante->isDirty()) {
                    $variante->save();
                    $r['variantes']++;
                }
            }

            foreach (Producto::query()->whereIn('id', array_keys($deProducto))->get() as $producto) {
                [$precio, $sugerido] = self::elegir($deProducto[$producto->id]);
                $producto->forceFill(['precio_dropi' => $precio, 'precio_sugerido_dropi' => $sugerido]);
                $cambiaronPrecios = $producto->isDirty();
                if ($cambiaronPrecios) {
                    $producto->precios_dropi_at = now();
                }
                if ((float) $producto->precio_proveedor <= 0) {
                    $costo = CostoArranqueDropi::compraReal(null, $producto->id, todoElProducto: true) ?? $precio;
                    if ($costo > 0) {
                        $producto->precio_proveedor = $costo;
                        $r['costos_llenados']++;
                    }
                }
                if ($producto->isDirty()) {
                    $producto->save();
                    $r['productos'] += $cambiaronPrecios ? 1 : 0;
                }
            }
        });

        return $r;
    }

    /**
     * La de una unidad si existe; entre las que quedan, la más barata.
     *
     * @param  list<array{0: float, 1: ?float, 2: int}>  $opciones
     * @return array{0: float, 1: ?float}
     */
    private static function elegir(array $opciones): array
    {
        $sueltas = array_values(array_filter($opciones, fn ($o) => $o[2] === 1));
        $lista = $sueltas ?: $opciones;
        usort($lista, fn ($a, $b) => $a[0] <=> $b[0]);

        return [$lista[0][0], $lista[0][1]];
    }
}
