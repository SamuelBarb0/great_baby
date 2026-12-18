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
 * «🎁 Agregar detalle» en la estación de empaque (nota de voz de bodega,
 * 18-dic-2026): el regalo que va en la caja queda como una línea más del pedido,
 * en $0 y ya escaneada. Sale del inventario con lo demás al cerrar el empaque; no
 * cambia lo que se cobra ni va en la factura, y el sync con Dropi no lo toca.
 */
class AgregarDetalleAlEmpacar
{
    use AsAction;

    /**
     * Una unidad de lo escaneado: una variante o, sin colores, un producto agregado.
     *
     * @return array{ok: bool, mensaje: string}
     */
    public function handle(int $pedidoId, ?int $varianteId, ?int $productoId, int $operarioId): array
    {
        return $this->conPedidoAbierto($pedidoId, $operarioId, function (DropiPedido $pedido, EmpaqueRegistro $registro) use ($varianteId, $productoId, $operarioId) {
            $variante = $varianteId ? ProductoVariante::with('producto')->find($varianteId) : null;
            $producto = $variante ? $variante->producto : ($productoId ? Producto::find($productoId) : null);
            if (! $producto) {
                return ['ok' => false, 'mensaje' => 'No encontré el producto escaneado.'];
            }

            $llave = DropiPedidoItem::llaveDetalle($variante?->id, $producto->id);
            $linea = DropiPedidoItem::where('pedido_id', $pedido->id)->where('es_detalle', true)->where('sku_dropi', $llave)->lockForUpdate()->first()
                ?? new DropiPedidoItem([
                    'pedido_id' => $pedido->id, 'sku_dropi' => $llave, 'es_detalle' => true,
                    'variante_id' => $variante?->id, 'producto_id' => $producto->id,
                    'producto_nombre' => $producto->nombre, 'precio_proveedor_unit' => 0,
                    'cantidad' => 0, 'cantidad_pickeada' => 0,
                ]);

            // De un empaque que se soltó quedó sin escanear: es ése, no otro más.
            $porEscanear = (int) $linea->cantidad_pickeada < (int) $linea->cantidad;
            if (! $porEscanear) {
                $linea->cantidad = (int) $linea->cantidad + 1;
            }
            $linea->cantidad_pickeada = (int) $linea->cantidad_pickeada + 1;
            if ($linea->cantidad_pickeada >= $linea->cantidad) {
                $linea->pickeado_at = now();
                $linea->pickeado_por = $operarioId;
            }
            $linea->save();
            $registro->update([
                'items_totales' => (int) $registro->items_totales + ($porEscanear ? 0 : 1),
                'items_escaneados' => (int) $registro->items_escaneados + 1,
            ]);

            $nombre = trim($producto->nombre . ' ' . ($variante?->color_nombre ?? ''));

            return ['ok' => true, 'mensaje' => "🎁 {$nombre} va como detalle" . ($linea->cantidad > 1 ? " ({$linea->cantidad_pickeada} de {$linea->cantidad})" : '')
                . ': no se cobra y sale del inventario al cerrar el empaque.'];
        });
    }

    /** «✕ Quitar detalle»: se puso por error o al final no se manda. */
    public function quitar(int $pedidoId, int $itemId, int $operarioId): array
    {
        return $this->conPedidoAbierto($pedidoId, $operarioId, function (DropiPedido $pedido, EmpaqueRegistro $registro) use ($itemId) {
            $linea = DropiPedidoItem::with(['variante.producto', 'producto'])->where('pedido_id', $pedido->id)
                ->where('es_detalle', true)->lockForUpdate()->find($itemId);
            if (! $linea) {
                return ['ok' => false, 'mensaje' => 'Ese detalle ya no está en el pedido.'];
            }
            $registro->update([
                'items_totales' => max(0, (int) $registro->items_totales - (int) $linea->cantidad),
                'items_escaneados' => max(0, (int) $registro->items_escaneados - (int) $linea->cantidad_pickeada),
            ]);
            $nombre = trim(($linea->producto_nombre ?? 'el producto') . ' ' . ($linea->variante?->color_nombre ?? ''));
            $linea->delete();

            return ['ok' => true, 'mensaje' => "Detalle quitado: {$nombre}. Sácalo de la caja."];
        });
    }

    /**
     * Sólo con el pedido en «Alistando» y abierto por quien lo está empacando.
     *
     * @param  callable(DropiPedido, EmpaqueRegistro): array{ok: bool, mensaje: string}  $hacer
     */
    private function conPedidoAbierto(int $pedidoId, int $operarioId, callable $hacer): array
    {
        return DB::transaction(function () use ($pedidoId, $operarioId, $hacer) {
            $pedido = DropiPedido::lockForUpdate()->find($pedidoId);
            if (! $pedido || $pedido->estado !== EstadoPedidoDropi::Alistando) {
                return ['ok' => false, 'mensaje' => 'El pedido ya no se está empacando.'];
            }
            $registro = EmpaqueRegistro::where('pedido_id', $pedidoId)->where('estado', 'en_curso')
                ->where('operario_id', $operarioId)->lockForUpdate()->first();

            return $registro ? $hacer($pedido, $registro) : ['ok' => false, 'mensaje' => 'Este pedido no lo tienes abierto tú.'];
        });
    }
}
