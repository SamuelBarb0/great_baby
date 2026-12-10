<?php

namespace App\Modules\Dropi\Services;

use App\Modules\Dropi\Actions\ResolverEstadoInicial;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;

/**
 * Productos por consignación (reunión con Laida y Ara, 9-dic-2026, punto 5):
 * la distribuidora los despacha según lo que pidan, Ara les pone stock en
 * Dropi a mano para que se pauten y no se registra compra. El ERP no tiene esas
 * unidades hasta que se hace y se recibe la OC.
 *
 *  · Un pedido con un producto así y sin stock en el ERP no se empaca.
 *  · La recepción de la OC no le suma a Dropi (Ara ya puso ese stock).
 *  · `porPedir()` dice qué hay que pedirle a la distribuidora.
 */
class ConsignacionDropi
{
    public function __construct(protected ResolverEstadoInicial $resolver) {}

    /** El pedido lleva al menos un producto del ERP marcado por consignación. */
    public function pedidoEsDeConsignacion(DropiPedido $pedido): bool
    {
        $pedido->loadMissing('items.variante.producto', 'items.producto');

        return $pedido->items->contains(fn ($i) => (bool) ($i->variante?->producto?->consignacion ?? $i->producto?->consignacion ?? false));
    }

    /**
     * Lo que piden los pedidos que esperan inventario, de productos por
     * consignación: cuánto piden, cuánto hay en el ERP y cuánto falta pedir a
     * la distribuidora. Lo que más falta, primero.
     *
     * @return list<array{referencia: string, nombre: string, color: ?string, pedidos: int, piden: int, en_erp: int, faltan: int}>
     */
    public function porPedir(): array
    {
        $pedidos = DropiPedido::query()
            ->where('estado', EstadoPedidoDropi::PendienteInventario)
            ->with('items')
            ->get();

        $piden = [];
        $cuantosPedidos = [];
        foreach ($pedidos as $pedido) {
            $lineas = $pedido->items->map(fn ($i) => ['sku' => $i->sku_dropi, 'cantidad' => (int) $i->cantidad])->all();
            foreach ($this->unidadesPorLinea($lineas) as $llave => $n) {
                $piden[$llave] = ($piden[$llave] ?? 0) + $n;
                $cuantosPedidos[$llave] = ($cuantosPedidos[$llave] ?? 0) + 1;
            }
        }

        $filas = [];
        foreach ($piden as $llave => $n) {
            [$tipo, $id] = explode(':', $llave);
            $variante = $tipo === 'v' ? ProductoVariante::with('producto')->find((int) $id) : null;
            $producto = $variante?->producto ?? ($tipo === 'p' ? Producto::find((int) $id) : null);
            if (! $producto?->consignacion) {
                continue;
            }
            $stock = max(0, $this->resolver->stockDeLlave($llave));
            $filas[] = [
                'referencia' => (string) $producto->referencia,
                'nombre' => (string) $producto->nombre,
                'color' => $variante?->color_nombre,
                'pedidos' => $cuantosPedidos[$llave],
                'piden' => $n,
                'en_erp' => $stock,
                'faltan' => max(0, $n - $stock),
            ];
        }
        usort($filas, fn ($a, $b) => [$b['faltan'], $a['nombre']] <=> [$a['faltan'], $b['nombre']]);

        return $filas;
    }

    /**
     * Unidades del ERP por destino, saltando las líneas sin vincular (un pedido
     * con una línea sin vínculo sigue contando lo que sí tiene).
     *
     * @param  array<int, array{sku: string, cantidad: int}>  $lineas
     * @return array<string, int>
     */
    private function unidadesPorLinea(array $lineas): array
    {
        $total = [];
        foreach ($lineas as $l) {
            foreach ($this->resolver->unidadesPorDestino([$l]) ?? [] as $llave => $n) {
                $total[$llave] = ($total[$llave] ?? 0) + $n;
            }
        }

        return $total;
    }
}
