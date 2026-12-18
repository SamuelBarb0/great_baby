<?php

namespace App\Modules\Dropi\Actions;

use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiPedidoItem;
use App\Modules\Dropi\Models\EmpaqueRegistro;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * «Enviar otro color» en la estación de empaque (WhatsApp de la señora Lahida,
 * 3-dic-2026: la clienta negoció otro color o el diseño que pidió se agotó).
 *
 * La línea del pedido pasa a la variante que se va a enviar: así el inventario
 * descuenta lo que de verdad sale al confirmar. Desde el 10-dic-2026 también
 * puede ser otro producto (no hay ojitos azules y se manda el patito azul), y desde
 * el 16-dic-2026 también una pieza de un combo. El cambio queda
 * en la auditoría del ítem (quién y cuándo, la variante de antes y la de ahora);
 * la variación que pidió la clienta en Dropi (`variacion`) no se toca.
 */
class CambiarVarianteAlEmpacar
{
    use AsAction;

    /**
     * Lo que se envía es una variante (`$varianteId`) o, si no tiene colores, un
     * producto agregado (`$productoId`).
     *
     * @return array{ok: bool, mensaje: string}
     */
    public function handle(int $pedidoId, int $itemId, ?int $varianteId, int $operarioId, ?int $productoId = null): array
    {
        return DB::transaction(function () use ($pedidoId, $itemId, $varianteId, $operarioId, $productoId) {
            $pedido = DropiPedido::lockForUpdate()->find($pedidoId);
            if (! $pedido || $pedido->estado !== EstadoPedidoDropi::Alistando) {
                return ['ok' => false, 'mensaje' => 'El pedido ya no se está empacando.'];
            }

            $suyo = EmpaqueRegistro::where('pedido_id', $pedidoId)->where('estado', 'en_curso')
                ->where('operario_id', $operarioId)->exists();
            if (! $suyo) {
                return ['ok' => false, 'mensaje' => 'Este pedido no lo tienes abierto tú.'];
            }

            $item = DropiPedidoItem::with(['variante.producto', 'producto'])->where('pedido_id', $pedidoId)->lockForUpdate()->find($itemId);
            $nueva = $varianteId ? ProductoVariante::with('producto')->find($varianteId) : null;
            $productoNuevo = $nueva ? $nueva->producto : ($productoId ? Producto::find($productoId) : null);
            // La línea puede estar vinculada a una variante o sólo al producto.
            $productoAntes = $item?->variante?->producto ?? $item?->producto;
            if (! $item || ! $productoAntes || ! $productoNuevo) {
                return ['ok' => false, 'mensaje' => 'No encontré la línea o lo escaneado.'];
            }
            if ((int) ($item->cantidad_pickeada ?? 0) > 0) {
                return ['ok' => false, 'mensaje' => 'Esa línea ya tiene unidades escaneadas: no se puede cambiar a medias.'];
            }
            if ($item->variante_id === $nueva?->id && (int) $item->producto_id === (int) $productoNuevo->id) {
                return ['ok' => true, 'mensaje' => 'Ya estaba con eso.'];
            }

            $colorAntes = $item->variante?->color_nombre ?: trim((string) $item->variacion);
            $mismoProducto = (int) $productoNuevo->id === (int) $productoAntes->id;
            $antes = $mismoProducto ? $colorAntes : trim($productoAntes->nombre . ' ' . $colorAntes);
            $ahora = $mismoProducto
                ? ($nueva?->color_nombre ?: $productoNuevo->nombre)
                : trim($productoNuevo->nombre . ' ' . ($nueva?->color_nombre ?? ''));
            // Lo que pedía antes del primer cambio, para «Deshacer cambio» (18-dic-2026).
            if (! $item->fueCambiada()) {
                $item->pedia_variante_id = $item->variante_id;
                $item->pedia_producto_id = $item->producto_id;
            }
            $item->variante_id = $nueva?->id;
            $item->producto_id = $productoNuevo->id;
            // Se volvió a poner lo que pedía: ya no hay cambio por deshacer.
            $volvio = $item->pedia_variante_id !== null
                ? $item->variante_id === $item->pedia_variante_id
                : $item->variante_id === null && $item->producto_id === $item->pedia_producto_id;
            if ($volvio) {
                $item->pedia_variante_id = null;
                $item->pedia_producto_id = null;
            }
            $item->save();

            return ['ok' => true, 'mensaje' => "Cambiado: va {$ahora} en lugar de {$antes}."];
        });
    }
}
