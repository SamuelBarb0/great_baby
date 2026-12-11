<?php

namespace App\Modules\Dropi\Services;

use App\Modules\Dropi\Actions\ResolverEstadoInicial;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\ConsignacionMovimiento;
use App\Modules\Dropi\Models\DropiCargaOperacion;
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
 *
 * Saldo en consignación (audio de Ara, 11-dic-2026): lo que sube a Dropi con
 * una carga marcada «de consignación» se anota en un libro por producto o
 * variante (`anotarCarga`). Al recibir la OC, lo que llega sale primero de ese
 * saldo y lo que sobra es compra propia (`tomarDeSaldo`). `fijarSaldo` registra
 * lo que Ara ya había puesto a mano en Dropi o corrige el saldo.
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
     * @return list<array{referencia: string, nombre: string, color: ?string, pedidos: int, piden: int, en_erp: int, faltan: int, en_consignacion: int}>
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
                'en_consignacion' => self::saldo($llave),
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

    // ───────────────────────── saldo en consignación ─────────────────────────

    /**
     * Saldo en consignación por llave del ERP (`v:ID` o `p:ID`). Solo las que
     * tienen algo; con `$llaves` se limita a esas.
     *
     * @param  list<string>|null  $llaves
     * @return array<string, int>
     */
    public static function saldos(?array $llaves = null): array
    {
        $filas = ConsignacionMovimiento::query()
            ->selectRaw('producto_id, variante_id, SUM(cantidad) as saldo')
            ->groupBy('producto_id', 'variante_id')
            ->get();

        $saldos = [];
        foreach ($filas as $f) {
            $llave = $f->variante_id ? 'v:'.$f->variante_id : 'p:'.$f->producto_id;
            if ((int) $f->saldo !== 0 && ($llaves === null || in_array($llave, $llaves, true))) {
                $saldos[$llave] = (int) $f->saldo;
            }
        }

        return $saldos;
    }

    public static function saldo(string $llave): int
    {
        [$productoId, $varianteId] = self::partes($llave);
        $q = ConsignacionMovimiento::query()->where('producto_id', $productoId);
        $varianteId ? $q->where('variante_id', $varianteId) : $q->whereNull('variante_id');

        return (int) $q->sum('cantidad');
    }

    /**
     * Lo que una carga «de consignación» movió en Dropi entra al libro: ENTRADA
     * suma y SALIDA resta, con las unidades que Dropi confirmó. Cada variación
     * de Dropi se lleva a su producto o variante del ERP por el vínculo (un
     * pack cuenta sus unidades). Una operación se anota una sola vez.
     *
     * @return list<string> las variaciones que no se anotaron por no estar vinculadas
     */
    public function anotarCarga(DropiCargaOperacion $op): array
    {
        $carga = $op->carga;
        if (! $carga?->consignacion || ConsignacionMovimiento::where('carga_operacion_id', $op->id)->exists()) {
            return [];
        }

        $sinVinculo = [];
        foreach ($op->detalle['lineas'] ?? [] as $l) {
            // Solo lo que de verdad se mandó (verificar() ya releyó: hay «despues»).
            if (! array_key_exists('despues', $l) || ! in_array($l['movimiento'] ?? null, ['ENTRADA', 'SALIDA'], true)) {
                continue;
            }
            $n = (int) $l['unidades'] * ($l['movimiento'] === 'ENTRADA' ? 1 : -1);
            $destinos = $this->destinosDeLinea($op, $l, $n);
            if (! $destinos) {
                $sinVinculo[] = (string) ($l['etiqueta'] ?? 'Producto');

                continue;
            }
            foreach ($destinos as $llave => $unidades) {
                [$productoId, $varianteId] = self::partes($llave);
                ConsignacionMovimiento::create([
                    'producto_id' => $productoId,
                    'variante_id' => $varianteId,
                    'cantidad' => $unidades,
                    'origen' => ConsignacionMovimiento::CARGA,
                    'carga_operacion_id' => $op->id,
                    'user_id' => $carga->user_id,
                    'nota' => mb_substr("Carga {$carga->numero} · {$carga->concepto}", 0, 255),
                ]);
                Producto::whereKey($productoId)->where('consignacion', false)->update(['consignacion' => true]);
            }
        }

        return $sinVinculo;
    }

    /**
     * Cuánto de lo recibido sale del saldo en consignación de una llave: lo que
     * haya, hasta lo que llegó. No escribe: el libro lo escribe quien guarda la
     * constancia de la recepción, en la misma transacción.
     */
    public static function cuantoTomar(string $llave, int $recibido, array $yaTomado = []): int
    {
        $disponible = max(0, self::saldo($llave) - ($yaTomado[$llave] ?? 0));

        return min($disponible, max(0, $recibido));
    }

    /**
     * Pone el saldo de una llave en `$nuevo` con un ajuste: para las unidades
     * que Ara ya había puesto a mano en Dropi antes de que existiera el libro,
     * o para corregirlo. No toca Dropi ni el inventario del ERP.
     *
     * @return int la diferencia anotada (0 si ya estaba así)
     */
    public static function fijarSaldo(string $llave, int $nuevo, string $nota, ?int $userId): int
    {
        if ($nuevo < 0) {
            throw new \InvalidArgumentException('El saldo en consignación no puede ser negativo.');
        }
        $diferencia = $nuevo - self::saldo($llave);
        if ($diferencia === 0) {
            return 0;
        }
        [$productoId, $varianteId] = self::partes($llave);
        ConsignacionMovimiento::create([
            'producto_id' => $productoId,
            'variante_id' => $varianteId,
            'cantidad' => $diferencia,
            'origen' => ConsignacionMovimiento::AJUSTE,
            'user_id' => $userId,
            'nota' => mb_substr($nota, 0, 255),
        ]);
        if ($nuevo > 0) {
            Producto::whereKey($productoId)->where('consignacion', false)->update(['consignacion' => true]);
        }

        return $diferencia;
    }

    /** [producto_id, variante_id] de una llave del ERP. */
    public static function partes(string $llave): array
    {
        [$tipo, $id] = explode(':', $llave);
        if ($tipo === 'v') {
            return [(int) ProductoVariante::whereKey((int) $id)->value('producto_id'), (int) $id];
        }

        return [(int) $id, null];
    }

    /**
     * A qué llaves del ERP va una línea de la carga, con sus unidades. Con
     * variación, por su vínculo; sin variación, por el SKU del producto, su id
     * de Dropi o la ficha del ERP que lo tiene como `dropi_sku`.
     *
     * @return array<string, int>|null
     */
    private function destinosDeLinea(DropiCargaOperacion $op, array $l, int $n): ?array
    {
        $dropiId = $op->dropi_producto_id;
        $llaves = ($l['variation_id'] ?? null)
            ? [\App\Modules\Dropi\Services\MapearPedidoDropiWeb::claveVinculo($l['variation_id'], null, $dropiId)]
            : array_filter([
                \App\Modules\Dropi\Services\MapearPedidoDropiWeb::claveVinculo(null, $op->ref_excel, $dropiId),
                $dropiId ? 'DP-'.$dropiId : null,
            ]);
        foreach (array_unique($llaves) as $llave) {
            $destinos = $this->resolver->unidadesPorDestino([['sku' => $llave, 'cantidad' => $n]]);
            if ($destinos) {
                return $destinos;
            }
        }
        if (! ($l['variation_id'] ?? null) && $dropiId) {
            $producto = Producto::where('dropi_sku', (string) $dropiId)->where('desglose_stock', false)->first();
            if ($producto) {
                return ['p:'.$producto->id => $n];
            }
        }

        return null;
    }
}
