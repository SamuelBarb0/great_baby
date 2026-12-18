<?php

namespace App\Modules\Dropi\Actions;

use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiPedidoItem;
use App\Modules\Dropi\Models\EmpaqueRegistro;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * «↩ Deshacer cambio» en la estación de empaque (bodega, 18-dic-2026): la línea
 * vuelve a lo que pedía la clienta, sin nada escaneado. Lo demás del pedido sigue
 * como iba; si es la pieza de un combo, vuelve a cero el combo entero, porque un
 * solo escaneo lo marcó completo (ProcesarEscaneoEmpaque::marcarCombo).
 *
 * El inventario no se toca: se descuenta al cerrar el empaque.
 */
class DeshacerCambioAlEmpacar
{
    use AsAction;

    /** @return array{ok: bool, mensaje: string} */
    public function handle(int $pedidoId, int $itemId, int $operarioId): array
    {
        return DB::transaction(function () use ($pedidoId, $itemId, $operarioId) {
            $pedido = DropiPedido::lockForUpdate()->find($pedidoId);
            if (! $pedido || $pedido->estado !== EstadoPedidoDropi::Alistando) {
                return ['ok' => false, 'mensaje' => 'El pedido ya no se está empacando.'];
            }

            $registro = EmpaqueRegistro::where('pedido_id', $pedidoId)->where('estado', 'en_curso')
                ->where('operario_id', $operarioId)->lockForUpdate()->first();
            if (! $registro) {
                return ['ok' => false, 'mensaje' => 'Este pedido no lo tienes abierto tú.'];
            }

            $item = DropiPedidoItem::where('pedido_id', $pedidoId)->lockForUpdate()->find($itemId);
            if (! $item || ! $item->fueCambiada()) {
                return ['ok' => false, 'mensaje' => 'Esa línea no tiene ningún cambio por deshacer.'];
            }
            if (($item->pedia_variante_id && ! $item->pediaVariante) || (! $item->pedia_variante_id && ! $item->pediaProducto)) {
                return ['ok' => false, 'mensaje' => 'El producto que pedía esa línea ya no está en el ERP.'];
            }

            $pedia = $item->loQuePedia();
            $item->variante_id = $item->pedia_variante_id;
            $item->producto_id = $item->pedia_producto_id;
            $item->pedia_variante_id = null;
            $item->pedia_producto_id = null;
            $item->save();

            $lineas = $item->combo_de_id !== null
                ? DropiPedidoItem::where('combo_de_id', $item->combo_de_id)->lockForUpdate()->get()
                : collect([$item]);
            $escaneadas = (int) $lineas->sum(fn (DropiPedidoItem $i) => (int) $i->cantidad_pickeada);
            foreach ($lineas as $linea) {
                $linea->cantidad_pickeada = 0;
                $linea->pickeado_at = null;
                $linea->pickeado_por = null;
                $linea->save();
            }
            $registro->update(['items_escaneados' => max(0, (int) $registro->items_escaneados - $escaneadas)]);

            return ['ok' => true, 'mensaje' => "Cambio deshecho: vuelve a ser {$pedia}."
                . ($item->combo_de_id !== null && $escaneadas > 0 ? ' Escanea el combo otra vez.' : ' Escanéalo para seguir.')];
        });
    }
}
