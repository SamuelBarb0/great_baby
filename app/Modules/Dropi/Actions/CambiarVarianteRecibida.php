<?php

namespace App\Modules\Dropi\Actions;

use App\Models\User;
use App\Modules\Compras\Models\RecepcionCompra;
use App\Modules\Compras\Models\RecepcionCompraItem;
use App\Modules\Compras\Services\ColoresDeImportacion;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Dropi\Jobs\CambiarVarianteEnDropiJob;
use App\Modules\Dropi\Models\DropiCargaProducto as Carga;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Support\PasoNoPermitido;
use Illuminate\Support\Facades\DB;

/**
 * «Cambiar variante» de algo ya recibido (bodega, 16-dic-2026): el proveedor lo
 * mandó sin color o lo facturó con el que no era.
 *
 * Las unidades pasan de un color al otro en el mismo rack y con el mismo costo:
 * ni el total del inventario ni lo que se le debe al proveedor cambian, por eso
 * no pide aprobación. La línea de la recepción queda con el color correcto
 * (partida en dos si sólo se cambió una parte) y Dropi se corrige después, en
 * CambiarVarianteEnDropiJob. Cambiar de PRODUCTO es otra cosa: mueve el costo.
 */
final class CambiarVarianteRecibida
{
    /** Minutos que se espera a que la recepción termine de subir a Dropi antes de dejar corregirla. */
    private const ESPERA_SUBIDA = 15;

    /** Las líneas que se pueden corregir: lo que entró apto de un producto con colores. @return array<int, string> */
    public static function lineas(RecepcionCompra $recepcion): array
    {
        return $recepcion->items()->with(['producto:id,nombre,referencia', 'variante'])->get()
            ->filter(fn (RecepcionCompraItem $i) => $i->variante && ($i->clasificacion ?? 'apto') === 'apto' && (int) $i->cantidad_recibida > 0)
            ->mapWithKeys(fn (RecepcionCompraItem $i) => [$i->id => $i->producto?->nombre.' · '.self::nombre($i->variante).' · '.(int) $i->cantidad_recibida.' recibidas'])
            ->all();
    }

    /** A qué variantes puede pasar una línea: las otras del mismo producto. @return array<int, string> */
    public static function destinos(?RecepcionCompraItem $fila): array
    {
        if (! $fila?->producto_id) {
            return [];
        }

        return ProductoVariante::where('producto_id', $fila->producto_id)->whereKeyNot($fila->variante_id)->get()
            ->reject(fn (ProductoVariante $v) => $v->color_nombre === ColoresDeImportacion::SIN_IDENTIFICAR)
            ->mapWithKeys(fn (ProductoVariante $v) => [$v->id => self::nombre($v)])->all();
    }

    /** Cuántas se pueden cambiar hoy: las de la línea que todavía están en bodega. */
    public static function disponibles(?RecepcionCompraItem $fila): int
    {
        return $fila?->variante_id
            ? max(0, min((int) $fila->cantidad_recibida, array_sum(self::saldos($fila))))
            : 0;
    }

    public static function nombre(?ProductoVariante $v): string
    {
        return $v ? (collect([$v->color_nombre, $v->diseno_nombre, $v->talla])->filter()->implode(' · ') ?: ($v->codigo_barras ?: "#{$v->id}")) : '—';
    }

    public static function run(int $filaId, int $varianteId, int $cantidad, string $motivo, User $quien): RecepcionCompraItem
    {
        $motivo = trim($motivo);
        if ($cantidad < 1) {
            throw new PasoNoPermitido('Escriba cuántas unidades se cambian.');
        }
        if ($motivo === '') {
            throw new PasoNoPermitido('Escriba por qué se cambia.');
        }

        return DB::transaction(function () use ($filaId, $varianteId, $cantidad, $motivo, $quien) {
            $fila = RecepcionCompraItem::lockForUpdate()->findOrFail($filaId);
            $recepcion = RecepcionCompra::findOrFail($fila->recepcion_id);
            $linea = $recepcion->linea_negocio instanceof LineaNegocio ? $recepcion->linea_negocio : LineaNegocio::tryFrom((string) $recepcion->linea_negocio);
            if ($linea !== LineaNegocio::Dropi || $recepcion->estado !== 'confirmada') {
                throw new PasoNoPermitido('Sólo se cambia la variante de una recepción de Dropi ya confirmada.');
            }
            if (($fila->clasificacion ?? 'apto') !== 'apto' || ! $fila->variante_id) {
                throw new PasoNoPermitido('Esa línea no tiene una variante que cambiar.');
            }
            // Si la recepción todavía no ha subido a Dropi, subiría ya con el color
            //   nuevo y la corrección se sumaría otra vez.
            if ((bool) setting('dropi.stock_al_recibir', true) && $recepcion->created_at?->gt(now()->subMinutes(self::ESPERA_SUBIDA))
                && ! Carga::where('recepcion_id', $recepcion->id)->where('origen', 'recepcion')->exists()) {
                throw new PasoNoPermitido('Esta recepción todavía se está subiendo a Dropi. Espere unos minutos y vuelva a intentar.');
            }

            // En orden de id: dos cambios cruzados a la vez no se bloquean entre sí.
            $variantes = ProductoVariante::whereIn('id', [$fila->variante_id, $varianteId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $origen = $variantes[$fila->variante_id] ?? null;
            $destino = $variantes[$varianteId] ?? null;
            if (! $origen || ! $destino || $origen->id === $destino->id || $origen->producto_id !== $destino->producto_id
                || $destino->color_nombre === ColoresDeImportacion::SIN_IDENTIFICAR) {
                throw new PasoNoPermitido('Escoja otra variante del mismo producto.');
            }

            $saldos = self::saldos($fila);
            $hay = array_sum($saldos);
            if ($cantidad > (int) $fila->cantidad_recibida) {
                throw new PasoNoPermitido('Esa línea sólo tiene '.(int) $fila->cantidad_recibida.' unidades.');
            }
            if ($cantidad > $hay) {
                throw new PasoNoPermitido("En bodega quedan {$hay} de ".self::nombre($origen).': las demás ya salieron y no se pueden cambiar.');
            }

            $costo = (float) (InventarioMovimiento::where('variante_id', $origen->id)->where('cantidad', '>', 0)
                ->where('referencia_tipo', RecepcionCompra::class)->where('referencia_id', $recepcion->id)->latest('id')->value('costo_unit')
                ?? InventarioMovimiento::where('variante_id', $origen->id)->where('cantidad', '>', 0)->where('costo_unit', '>', 0)->latest('id')->value('costo_unit')
                ?? $fila->costo_unit);
            $nota = mb_substr("Rec {$recepcion->numero} · ".self::nombre($origen).' → '.self::nombre($destino)." · {$motivo}", 0, 250);

            $falta = $cantidad;
            $movimiento = null;
            foreach ($saldos as $ubicacion => $saldo) {
                if ($falta <= 0) {
                    break;
                }
                $n = min($falta, $saldo);
                $falta -= $n;
                foreach ([[$origen, -$n, 'reclasificacion_salida'], [$destino, $n, 'reclasificacion_entrada']] as [$variante, $movida, $tipo]) {
                    $movimiento = InventarioMovimiento::create([
                        'variante_id' => $variante->id, 'producto_id' => $variante->producto_id, 'ubicacion_id' => $ubicacion,
                        'tipo' => $tipo, 'cantidad' => $movida, 'costo_unit' => $costo,
                        'referencia_tipo' => RecepcionCompra::class, 'referencia_id' => $recepcion->id,
                        'user_id' => $quien->id, 'notas' => $nota, 'created_at' => now(),
                    ]);
                }
            }

            // El renglón de la recepción queda como de verdad llegó.
            $corregida = $cantidad === (int) $fila->cantidad_recibida ? $fila : $fila->replicate();
            if ($corregida !== $fila) {
                $fila->update(['cantidad_recibida' => (float) $fila->cantidad_recibida - $cantidad]);
            }
            $corregida->fill([
                'variante_id' => $destino->id, 'cantidad_recibida' => $cantidad,
                'color_nombre' => $fila->color_nombre !== null ? $destino->color_nombre : null,
            ])->save();

            $job = new CambiarVarianteEnDropiJob($movimiento->id, $recepcion->id, $origen->id, $destino->id, $cantidad, $quien->id);
            DB::afterCommit(fn () => dispatch($job));

            return $corregida;
        });
    }

    /**
     * Dónde hay de la variante de la línea: primero donde se recibió y después
     * los demás racks (lo pudieron trasladar). Averías no cuenta.
     *
     * @return array<int, int> ubicación => unidades
     */
    private static function saldos(RecepcionCompraItem $fila): array
    {
        $saldos = InventarioMovimiento::where('variante_id', $fila->variante_id)
            ->whereIn('ubicacion_id', InventarioUbicacion::where('disponible_para_venta', true)->where('activa', true)->select('id'))
            ->groupBy('ubicacion_id')->havingRaw('SUM(cantidad) > 0')->orderBy('ubicacion_id')
            ->selectRaw('ubicacion_id, SUM(cantidad) as saldo')->pluck('saldo', 'ubicacion_id')->map(fn ($n) => (int) $n)->all();
        $recibida = $fila->bodegaDondeQuedo();

        return isset($saldos[$recibida]) ? [$recibida => $saldos[$recibida]] + $saldos : $saldos;
    }
}
