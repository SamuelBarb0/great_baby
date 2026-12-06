<?php

namespace App\Modules\Dropi\Actions;

use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiComboPieza;
use App\Modules\Dropi\Models\DropiVinculoProducto;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\ProductoVariante;

/**
 * §5 Diseño Dropi — El pedido nace en pending, PERO:
 * Si al alistar no hay inventario en zonas de venta, cae a "pendiente_inventario".
 * Este método revisa el stock disponible de la variante (o del producto agregado).
 */
class ResolverEstadoInicial
{
    /**
     * @param  array<int, array{sku:string, cantidad:int}>  $items
     */
    public function porSku(array $items): EstadoPedidoDropi
    {
        $pide = $this->unidadesPorDestino($items);
        if ($pide === null) {
            // SKU desconocido → tratar como pendiente para que el alistador lo revise.
            return EstadoPedidoDropi::PendienteInventario;
        }

        foreach ($pide as $llave => $cantidad) {
            if ($this->stockDeLlave($llave) < $cantidad) {
                return EstadoPedidoDropi::PendienteInventario;
            }
        }

        return EstadoPedidoDropi::Pending;
    }

    /**
     * Como porSku(), pero descontando lo que ya se apartó para otros pedidos en
     * la misma revisión (LiberarPedidosPorStock): dos pedidos no se quedan con la
     * misma unidad. Si alcanza, aparta lo suyo en $apartado.
     *
     * @param  array<int, array{sku:string, cantidad:int}>  $items
     * @param  array<string, int>  $apartado  'v:{id}' / 'p:{id}' => unidades ya apartadas
     */
    public function alcanzaConApartado(array $items, array &$apartado): bool
    {
        $pide = $this->unidadesPorDestino($items);
        if ($pide === null) {
            return false;
        }

        foreach ($pide as $llave => $cantidad) {
            if ($this->stockDeLlave($llave) - ($apartado[$llave] ?? 0) < $cantidad) {
                return false;
            }
        }

        foreach ($pide as $llave => $cantidad) {
            $apartado[$llave] = ($apartado[$llave] ?? 0) + $cantidad;
        }

        return true;
    }

    /**
     * Unidades del ERP que pide cada destino ('v:{id}' / 'p:{id}'), sumando
     * las líneas: packs («X 2 CAJAS» son 2) y combos (cada pieza de la receta
     * por cuántas lleva). Null si alguna llave no tiene a dónde apuntar.
     *
     * @param  array<int, array{sku:string, cantidad:int}>  $items
     * @return array<string, int>|null
     */
    public function unidadesPorDestino(array $items): ?array
    {
        $pide = [];
        foreach ($items as $it) {
            $destinos = $this->destinosPara($it['sku']);
            if ($destinos === []) {
                return null;
            }
            foreach ($destinos as $d) {
                $llave = $d['variante_id'] ? 'v:'.$d['variante_id'] : 'p:'.$d['producto_id'];
                $pide[$llave] = ($pide[$llave] ?? 0) + (int) $it['cantidad'] * ($d['unidades'] ?? 1);
            }
        }

        return $pide;
    }

    /**
     * Todo lo que saca del inventario una llave de Dropi: sus piezas si es un
     * combo (5-dic-2026), si no su único destino. Vacío = sin vincular.
     *
     * @return list<array{variante_id: ?int, producto_id: ?int, unidades: int}>
     */
    public function destinosPara(?string $sku): array
    {
        $receta = DropiComboPieza::recetaDe($sku);
        if ($receta->isNotEmpty()) {
            return $receta->map(fn (DropiComboPieza $p) => ['unidades' => max(1, (int) $p->cantidad)] + DropiComboPieza::destinoDeLlave($p->llave()))
                ->values()->all();
        }

        $destino = $this->destinoPara($sku);

        return $destino ? [$destino] : [];
    }

    /** Stock vendible de un destino ('v:{id}' / 'p:{id}'). */
    public function stockDeLlave(string $llave): int
    {
        [$tipo, $id] = explode(':', $llave);

        return $tipo === 'v' ? $this->stockDisponible((int) $id) : $this->stockDisponibleAgregado((int) $id);
    }

    /**
     * Variante del catálogo GB para una llave de Dropi: primero el vínculo que
     * alguien hizo a mano (Productos sin vincular), después el código de barras.
     */
    public function varianteIdPara(?string $sku): ?int
    {
        return $this->destinoPara($sku)['variante_id'] ?? null;
    }

    /**
     * A qué apunta una llave de Dropi: una variante, o un producto AGREGADO
     * (sin variantes; su stock es un solo total por producto). NULL = sin vincular.
     *
     * @return array{variante_id: ?int, producto_id: ?int, unidades: int}|null
     */
    public function destinoPara(?string $sku): ?array
    {
        if ($sku === null || $sku === '') {
            return null;
        }
        // Pieza de un combo: la llave ya dice a qué apunta.
        if ($pieza = DropiComboPieza::destinoDeLlave($sku)) {
            return $pieza;
        }

        $vinculo = DropiVinculoProducto::where('sku_dropi', $sku)->first(['variante_id', 'producto_id', 'unidades']);
        if ($vinculo && ($vinculo->variante_id || $vinculo->producto_id)) {
            return [
                'variante_id' => $vinculo->variante_id ? (int) $vinculo->variante_id : null,
                'producto_id' => $vinculo->variante_id ? null : (int) $vinculo->producto_id,
                'unidades' => max(1, (int) ($vinculo->unidades ?? 1)),
            ];
        }

        $varianteId = ProductoVariante::where('codigo_barras', $sku)->value('id');

        return $varianteId ? ['variante_id' => (int) $varianteId, 'producto_id' => null, 'unidades' => 1] : null;
    }

    /**
     * §7 y §11 — SOLO cuenta stock en ubicaciones disponibles para venta.
     * Nunca sugiere stock de averia/garantia para suplir un pedido normal.
     */
    protected function stockDisponible(int $varianteId): int
    {
        $ubicacionesVenta = InventarioUbicacion::query()
            ->where('disponible_para_venta', true)
            ->where('activa', true)
            ->pluck('id');

        if ($ubicacionesVenta->isEmpty()) {
            return 0;
        }

        return (int) InventarioMovimiento::query()
            ->where('variante_id', $varianteId)
            ->whereIn('ubicacion_id', $ubicacionesVenta)
            ->sum('cantidad');
    }

    /**
     * Lo mismo para un producto agregado: su kardex va por `producto_id` sin
     * variante (así lo escribe SalidaInventarioDropi y así lo lee StockService).
     */
    protected function stockDisponibleAgregado(int $productoId): int
    {
        $ubicacionesVenta = InventarioUbicacion::query()
            ->where('disponible_para_venta', true)
            ->where('activa', true)
            ->pluck('id');

        if ($ubicacionesVenta->isEmpty()) {
            return 0;
        }

        return (int) InventarioMovimiento::query()
            ->where('producto_id', $productoId)
            ->whereNull('variante_id')
            ->whereIn('ubicacion_id', $ubicacionesVenta)
            ->sum('cantidad');
    }
}
