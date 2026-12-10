<?php

namespace App\Modules\Dropi\Actions;

use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiPedidoItem;
use App\Modules\Dropi\Models\EmpaqueRegistro;
use App\Modules\Dropi\Models\ProductoVariante;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * «Enviar otro color» en la estación de empaque (WhatsApp de la señora Lahida,
 * 3-dic-2026: la clienta negoció otro color o el diseño que pidió se agotó).
 *
 * La línea del pedido pasa a la variante que se va a enviar: así el inventario
 * descuenta lo que de verdad sale al confirmar. Desde el 10-dic-2026 también
 * puede ser otro producto (no hay ojitos azules y se manda el patito azul). El cambio queda
 * en la auditoría del ítem (quién y cuándo, la variante de antes y la de ahora);
 * la variación que pidió la clienta en Dropi (`variacion`) no se toca.
 */
class CambiarVarianteAlEmpacar
{
    use AsAction;

    /** @return array{ok: bool, mensaje: string} */
    public function handle(int $pedidoId, int $itemId, int $varianteId, int $operarioId): array
    {
        return DB::transaction(function () use ($pedidoId, $itemId, $varianteId, $operarioId) {
            $pedido = DropiPedido::lockForUpdate()->find($pedidoId);
            if (! $pedido || $pedido->estado !== EstadoPedidoDropi::Alistando) {
                return ['ok' => false, 'mensaje' => 'El pedido ya no se está empacando.'];
            }

            $suyo = EmpaqueRegistro::where('pedido_id', $pedidoId)->where('estado', 'en_curso')
                ->where('operario_id', $operarioId)->exists();
            if (! $suyo) {
                return ['ok' => false, 'mensaje' => 'Este pedido no lo tienes abierto tú.'];
            }

            $item = DropiPedidoItem::with('variante')->where('pedido_id', $pedidoId)->lockForUpdate()->find($itemId);
            $nueva = ProductoVariante::find($varianteId);
            if (! $item || ! $item->variante || ! $nueva) {
                return ['ok' => false, 'mensaje' => 'No encontré la línea o el color escaneado.'];
            }
            if ((int) ($item->cantidad_pickeada ?? 0) > 0) {
                return ['ok' => false, 'mensaje' => 'Esa línea ya tiene unidades escaneadas: no se puede cambiar de color a medias.'];
            }
            if ($item->variante_id === $nueva->id) {
                return ['ok' => true, 'mensaje' => 'Ya estaba con ese color.'];
            }

            $mismoProducto = (int) $nueva->producto_id === (int) $item->variante->producto_id;
            $antes = $mismoProducto
                ? $item->variante->color_nombre
                : trim(($item->variante->producto?->nombre ?? '') . ' ' . $item->variante->color_nombre);
            $ahora = $mismoProducto
                ? $nueva->color_nombre
                : trim(($nueva->producto?->nombre ?? '') . ' ' . $nueva->color_nombre);
            $item->variante_id = $nueva->id;
            $item->producto_id = $nueva->producto_id;
            $item->save();

            return ['ok' => true, 'mensaje' => "Cambiado: va {$ahora} en lugar de {$antes}."];
        });
    }
}
