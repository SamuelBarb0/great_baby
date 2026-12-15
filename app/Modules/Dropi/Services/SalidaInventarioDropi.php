<?php

namespace App\Modules\Dropi\Services;

use App\Modules\Cartera\Models\MovimientoContable;
use App\Modules\Dropi\Enums\CategoriaUbicacion;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiPedidoItem;
use App\Modules\Dropi\Models\DropiSalidaPendiente;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Modules\Inventario\Support\BodegaDeSalida;
use App\Modules\Inventario\Support\CostoPromedio;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Salida de inventario de un pedido Dropi: kardex + costo de ventas.
 *
 * Es el mismo hueco que tenía el despacho B2B (`DescontarStockPorDespacho`):
 *   · el egreso salía siempre de «la primera bodega de venta», tuviera o no
 *     la mercancía, y sin mirar el saldo → kardex en negativo sin aviso;
 *   · se escribía sin `costo_unit`, así que la venta Dropi nunca causaba
 *     costo: el margen del canal daba 100 % y el 1435 no bajaba;
 *   · el reverso (rework) reingresaba en la primera bodega de venta, no en la
 *     que salió, y sin costo → bajaba el costo promedio de lo que quedaba;
 *   · si Dropi pasaba el pedido directo a despachado (sync) sin pasar por la
 *     estación de empaque, no se descontaba nada nunca.
 *
 * Ahora sale de donde está la mercancía (bodegas de venta, la de más saldo),
 * con su costo promedio, y el costo se causa en el mismo momento: debe 6135,
 * haber 1435, con la cascada de cuentas del producto.
 */
class SalidaInventarioDropi
{
    public const EGRESO = 'dropi_pedido_egreso';

    public const REVERSO = 'dropi_pedido_egreso_reverso';

    /**
     * Costo puesto después a un pedido que salió en $0 (29-nov-2026). Va en par
     * —entra sin costo y sale con costo— porque el kardex no se edita: las
     * unidades no cambian y el pedido queda con el costo con que debió salir.
     */
    public const AJUSTE_COSTO = 'dropi_pedido_costo';

    /** Unidades que el pedido tiene hoy fuera del kardex (egresos − reversos). */
    public static function unidadesFuera(int $pedidoId): int
    {
        return -(int) InventarioMovimiento::query()
            ->whereIn('referencia_tipo', [self::EGRESO, self::REVERSO])
            ->where('referencia_id', $pedidoId)
            ->sum('cantidad');
    }

    /**
     * Unidades del pedido que el kardex puede descontar (ítems vinculados a
     * una variante o a un producto agregado).
     */
    public static function unidadesDescontables(DropiPedido $pedido): int
    {
        return (int) $pedido->items
            ->filter(fn ($i) => ($i->variante_id || $i->producto_id) && (int) $i->cantidad > 0)
            ->sum(fn ($i) => $i->unidadesErp());
    }

    /**
     * Costo unitario con el que salió cada sujeto del pedido (neto de reversos).
     * Lo usan la devolución y su asiento para reversar al costo real, no al
     * precio de venta.
     *
     * @return array<string, float>  clave `v:{id}` / `p:{id}` => costo unitario
     */
    public static function costosDeSalida(int $pedidoId): array
    {
        $out = [];
        foreach (self::netoPorSujeto($pedidoId) as $r) {
            $out[CostoPromedio::clave($r->variante_id, $r->producto_id)] = $r->unidades > 0
                ? round($r->valor / $r->unidades, 2)
                : 0.0;
        }

        return $out;
    }

    /**
     * Bodega de la que salió cada sujeto del pedido (la de más unidades si
     * salió de varias). La devolución reingresa ahí.
     *
     * @return array<string, int>  clave `v:{id}` / `p:{id}` => ubicacion_id
     */
    public static function bodegasDeSalida(int $pedidoId): array
    {
        $out = [];
        foreach (self::netoPorSujeto($pedidoId)->sortByDesc('unidades') as $r) {
            $out[CostoPromedio::clave($r->variante_id, $r->producto_id)] ??= (int) $r->ubicacion_id;
        }

        return $out;
    }

    /**
     * Saca el pedido del kardex y causa su costo. Idempotente: si ya tiene
     * unidades fuera o pendientes, no hace nada.
     *
     * Nunca frena ni deja el saldo en negativo (15-dic-2026): descuenta lo que
     * haya y lo que falte queda en `dropi_salidas_pendientes`. Antes, con saldo 0
     * el paquete salía sin descontar y sin rastro (675 celulares), y con 1 de 2
     * se frenaba: el pedido volvía a la fila ya armado y se armaba otra vez.
     *
     * Debe llamarse DENTRO de la transacción del cambio de estado.
     *
     * @return int unidades descontadas
     */
    public function descontar(DropiPedido $pedido, ?int $userId): int
    {
        if (self::unidadesFuera($pedido->id) > 0 || self::unidadesPendientes($pedido->id) > 0) {
            return 0;
        }

        $pedido->loadMissing(['items.variante.producto', 'items.producto']);

        // Un mismo SKU puede venir en dos líneas: cada una sola cabría aunque
        // juntas no. Se agrupan por sujeto para medir el saldo.
        $porSujeto = [];
        foreach ($pedido->items as $item) {
            if (! $item->variante_id && ! $item->producto_id) continue;
            // Packs (27-nov-2026): «X 2 CAJAS» saca 2 del ERP por cada una de Dropi.
            $cantidad = (int) ($item->cantidad ?? 0) > 0 ? $item->unidadesErp() : 0;
            if ($cantidad <= 0) continue;

            $clave = CostoPromedio::clave($item->variante_id, $item->producto_id);
            $porSujeto[$clave] ??= ['item' => $item, 'cantidad' => 0];
            $porSujeto[$clave]['cantidad'] += $cantidad;
        }

        if (! $porSujeto) {
            return 0;
        }

        $sujetos = array_map(fn ($s) => [
            'variante_id' => $s['item']->variante_id,
            'producto_id' => $s['item']->variante_id ? null : $s['item']->producto_id,
        ], array_values($porSujeto));

        $bodegas = BodegaDeSalida::resolver($sujetos, null, [CategoriaUbicacion::Venta->value]);

        // Lo que se puede sacar de cada sujeto. Sin existencias en ninguna bodega de
        // venta no se inventa un egreso de algo que el kardex nunca registró como
        // entrada (mismo criterio del B2B).
        $disponible = [];
        foreach ($porSujeto as $clave => $s) {
            $saldo = isset($bodegas[$clave]) ? max($this->saldoBloqueado($s['item'], $bodegas[$clave]), 0) : 0;
            $disponible[$clave] = min($saldo, $s['cantidad']);
            if ($disponible[$clave] < $s['cantidad']) {
                DropiSalidaPendiente::create([
                    'pedido_id' => $pedido->id,
                    'variante_id' => $s['item']->variante_id,
                    'producto_id' => $s['item']->producto_id,
                    'cantidad' => $s['cantidad'] - $disponible[$clave],
                    'salio_at' => now(),
                ]);
            }
        }

        $costos = [];
        foreach (array_unique(array_values($bodegas)) as $ubi) {
            // El costo se pregunta por la bodega Y sus estantes. Si la
            // mercancia entro directo a un rack, la fila de la sede no tiene
            // entradas propias y el costo daba CERO: el egreso del kardex y
            // el asiento de costo de ventas se escribian en cero.
            $costos[$ubi] = CostoPromedio::porUbicaciones(
                $sujetos,
                InventarioUbicacion::laSedeYSusPosiciones($ubi),
            );
        }

        $unidades = 0;
        $asiento = [];
        foreach ($pedido->items as $item) {
            if (! $item->variante_id && ! $item->producto_id) continue;
            // Packs (27-nov-2026): «X 2 CAJAS» saca 2 del ERP por cada una de Dropi.
            $cantidad = (int) ($item->cantidad ?? 0) > 0 ? $item->unidadesErp() : 0;
            if ($cantidad <= 0) continue;

            $clave = CostoPromedio::clave($item->variante_id, $item->producto_id);
            // Dos líneas del mismo sujeto se reparten lo que haya.
            $cantidad = min($cantidad, $disponible[$clave]);
            if ($cantidad <= 0) continue;
            $disponible[$clave] -= $cantidad;
            $ubicacionId = $bodegas[$clave];

            $costoUnit = $costos[$ubicacionId][$clave] ?? 0.0;
            $esAgregado = $item->variante_id === null;

            /*
             * El egreso baja DEL ESTANTE del que se tomó, no de la sede.
             *
             * Escribirlo todo contra la fila de la sede dejaba la sede en
             * negativo y el estante intacto: el sistema seguiría diciendo que
             * hay quince unidades en `R12-S1-N1` después de haberlas empacado,
             * y nadie se entera hasta el conteo físico. Es el mismo arreglo
             * que lleva el despacho B2B.
             */
            foreach ($this->repartirEgreso($item, $ubicacionId, $cantidad) as $ubi => $cuanto) {
                InventarioMovimiento::create([
                    'variante_id' => $item->variante_id,
                    'producto_id' => $item->producto_id,
                    'ubicacion_id' => $ubi,
                    'tipo' => 'egreso',
                    // Negativo: SUM(cantidad) es el saldo físico.
                    'cantidad' => -$cuanto,
                    'costo_unit' => $costoUnit,
                    'referencia_tipo' => self::EGRESO,
                    'referencia_id' => $pedido->id,
                    'user_id' => $userId,
                    'notas' => "Empaque guía {$pedido->guia}".($esAgregado ? ' · AGREGADO' : ''),
                ]);
            }
            $unidades += $cantidad;

            if ($costoUnit > 0) {
                $asiento[] = [
                    'producto' => $item->variante?->producto ?? $item->producto,
                    'sku' => $item->sku_dropi,
                    'valor' => round($costoUnit * $cantidad, 2),
                ];
            }
        }

        if ($unidades > 0) {
            $this->asentar($pedido, $asiento, $userId, reverso: false);
        }

        return $unidades;
    }

    /** Unidades del pedido que salieron sin descontar y siguen por resolver. */
    public static function unidadesPendientes(int $pedidoId): int
    {
        return (int) DropiSalidaPendiente::abiertas()->where('pedido_id', $pedidoId)->sum('cantidad');
    }

    /**
     * Baja del inventario, con su costo, lo que quedó pendiente de este sujeto:
     * de lo más viejo a lo más nuevo y hasta donde alcance el saldo. Lo que no
     * alcance sigue pendiente. La decisión es de una persona (pantalla «Salió sin
     * descontar»): si ya hubo un conteo físico después, descontar quitaría doble.
     *
     * Debe llamarse dentro de una transacción.
     *
     * @return int unidades descontadas
     */
    public function descontarPendientes(?int $varianteId, ?int $productoId, ?int $userId): int
    {
        $pendientes = DropiSalidaPendiente::abiertas()->delSujeto($varianteId, $productoId)
            ->orderBy('salio_at')->orderBy('id')->lockForUpdate()->get();
        if ($pendientes->isEmpty()) {
            return 0;
        }

        $sujeto = ['variante_id' => $varianteId, 'producto_id' => $varianteId ? null : $productoId];
        $clave = CostoPromedio::clave($sujeto['variante_id'], $sujeto['producto_id']);
        $sede = BodegaDeSalida::resolver([$sujeto], null, [CategoriaUbicacion::Venta->value])[$clave] ?? null;
        if (! $sede) {
            return 0;
        }

        $item = (new DropiPedidoItem)->forceFill([
            'variante_id' => $varianteId, 'producto_id' => $pendientes->first()->producto_id,
        ]);
        $queda = max($this->saldoBloqueado($item, $sede), 0);
        $costo = (float) (CostoPromedio::porUbicaciones([$sujeto], InventarioUbicacion::laSedeYSusPosiciones($sede))[$clave] ?? 0);
        $producto = $item->variante?->producto ?? $item->producto;

        $unidades = 0;
        foreach ($pendientes as $p) {
            $n = min($queda, $p->cantidad);
            if ($n <= 0) break;

            foreach ($this->repartirEgreso($item, $sede, $n) as $ubi => $cuanto) {
                InventarioMovimiento::create([
                    'variante_id' => $varianteId,
                    'producto_id' => $p->producto_id,
                    'ubicacion_id' => $ubi,
                    'tipo' => 'egreso',
                    'cantidad' => -$cuanto,
                    'costo_unit' => $costo,
                    'referencia_tipo' => self::EGRESO,
                    'referencia_id' => $p->pedido_id,
                    'user_id' => $userId,
                    'notas' => "Salió sin descontar en la guía {$p->pedido?->guia}".($varianteId ? '' : ' · AGREGADO'),
                ]);
            }
            $this->asentar($p->pedido, $costo > 0 ? [[
                'producto' => $producto, 'sku' => null, 'valor' => round($costo * $n, 2),
            ]] : [], $userId, reverso: false, nota: ' · salió sin descontar');

            // Si el saldo alcanzó para una parte, el resto sigue abierto.
            if ($n < $p->cantidad) {
                $p->replicate()->fill(['cantidad' => $p->cantidad - $n])->save();
                $p->cantidad = $n;
            }
            $p->resolver(DropiSalidaPendiente::DESCONTADA, $userId);
            $queda -= $n;
            $unidades += $n;
        }

        return $unidades;
    }

    /**
     * Descuenta lo que le faltó a un pedido que salió con unidades de menos
     * (14-dic-2026: un renglón repetido de Dropi quedaba en uno). Sale de la misma
     * bodega y al mismo costo que lo que ya salió. Un pedido que no ha salido no
     * se toca —lo descuenta su empaque— y correrlo dos veces no descuenta doble.
     *
     * Debe llamarse dentro de una transacción.
     *
     * @return int unidades descontadas
     */
    public function descontarFaltante(DropiPedido $pedido, ?int $userId, string $motivo): int
    {
        DropiPedido::whereKey($pedido->id)->lockForUpdate()->first(['id']);
        if (self::unidadesFuera($pedido->id) <= 0) {
            return 0;
        }

        $fuera = [];
        foreach (self::netoPorSujeto($pedido->id) as $r) {
            $clave = CostoPromedio::clave($r->variante_id, $r->producto_id);
            $fuera[$clave] = ($fuera[$clave] ?? 0) + $r->unidades;
        }
        $costos = self::costosDeSalida($pedido->id);
        $bodegas = self::bodegasDeSalida($pedido->id);

        $pedido->load(['items.variante.producto', 'items.producto']);
        // Lo que está en «Salió sin descontar» se descuenta allá, no aquí.
        foreach (DropiSalidaPendiente::abiertas()->where('pedido_id', $pedido->id)->get() as $p) {
            $clave = CostoPromedio::clave($p->variante_id, $p->producto_id);
            $fuera[$clave] = ($fuera[$clave] ?? 0) + $p->cantidad;
        }

        $porSujeto = [];
        foreach ($pedido->items as $item) {
            if ((! $item->variante_id && ! $item->producto_id) || (int) $item->cantidad <= 0) continue;
            $clave = CostoPromedio::clave($item->variante_id, $item->producto_id);
            $porSujeto[$clave] ??= ['item' => $item, 'cantidad' => 0];
            $porSujeto[$clave]['cantidad'] += $item->unidadesErp();
        }

        $unidades = 0;
        $asiento = [];
        foreach ($porSujeto as $clave => $s) {
            $falta = $s['cantidad'] - ($fuera[$clave] ?? 0);
            // Lo que nunca salió (sin existencias en su momento) no es un renglón repetido.
            if ($falta <= 0 || ! isset($bodegas[$clave])) continue;

            $item = $s['item'];
            $sede = (int) (InventarioUbicacion::whereKey($bodegas[$clave])->value('bodega_id') ?: $bodegas[$clave]);
            $saldo = $this->saldoBloqueado($item, $sede);
            if ($saldo < $falta) {
                throw new InvalidArgumentException(
                    "No hay saldo para descontar lo que faltó: {$this->referencia($item)} necesita {$falta}, hay ".max($saldo, 0).'.'
                );
            }

            foreach ($this->repartirEgreso($item, $sede, $falta) as $ubi => $cuanto) {
                InventarioMovimiento::create([
                    'variante_id' => $item->variante_id,
                    'producto_id' => $item->producto_id,
                    'ubicacion_id' => $ubi,
                    'tipo' => 'egreso',
                    'cantidad' => -$cuanto,
                    'costo_unit' => $costos[$clave] ?? 0.0,
                    'referencia_tipo' => self::EGRESO,
                    'referencia_id' => $pedido->id,
                    'user_id' => $userId,
                    'notas' => "Lo que faltó descontar de la guía {$pedido->guia} ({$motivo})"
                        .($item->variante_id === null ? ' · AGREGADO' : ''),
                ]);
            }
            $unidades += $falta;

            if (($costos[$clave] ?? 0) > 0) {
                $asiento[] = [
                    'producto' => $item->variante?->producto ?? $item->producto,
                    'sku' => $item->sku_dropi,
                    'valor' => round($costos[$clave] * $falta, 2),
                ];
            }
        }

        if ($unidades > 0) {
            $this->asentar($pedido, $asiento, $userId, reverso: false, nota: ' · lo que faltó');
        }

        return $unidades;
    }

    /**
     * Devuelve al kardex lo que el pedido tiene fuera —a la misma bodega y con
     * el mismo costo con que salió— y reversa el costo causado. Para rework
     * (Empacado → Alistando) y para cancelaciones de un pedido ya empacado: la
     * mercancía sigue en la bodega.
     *
     * @return int unidades reingresadas
     */
    public function revertir(DropiPedido $pedido, ?int $userId, string $motivo): int
    {
        // La mercancía sigue en la bodega: lo pendiente de descontar ya no salió.
        DropiSalidaPendiente::abiertas()->where('pedido_id', $pedido->id)->get()
            ->each(fn (DropiSalidaPendiente $p) => $p->resolver(DropiSalidaPendiente::ANULADA, $userId));

        $netos = self::netoPorSujeto($pedido->id);
        if ($netos->isEmpty()) {
            return 0;
        }

        $unidades = 0;
        $asiento = [];
        foreach ($netos as $r) {
            // Mismo lock que el egreso, contra conteos o traslados simultáneos.
            $q = InventarioMovimiento::query()->where('ubicacion_id', $r->ubicacion_id);
            $r->variante_id
                ? $q->where('variante_id', $r->variante_id)
                : $q->where('producto_id', $r->producto_id)->whereNull('variante_id');
            $q->lockForUpdate()->get(['id']);

            $costoUnit = $r->unidades > 0 ? round($r->valor / $r->unidades, 2) : 0.0;

            InventarioMovimiento::create([
                'variante_id' => $r->variante_id,
                'producto_id' => $r->producto_id,
                'ubicacion_id' => $r->ubicacion_id,
                'tipo' => 'ingreso',
                'cantidad' => (int) $r->unidades,
                'costo_unit' => $costoUnit,
                'referencia_tipo' => self::REVERSO,
                'referencia_id' => $pedido->id,
                'user_id' => $userId,
                'notas' => "Reverso de empaque guía {$pedido->guia} ({$motivo})"
                    .($r->variante_id ? '' : ' · AGREGADO'),
            ]);
            $unidades += (int) $r->unidades;

            if ($r->valor > 0) {
                $asiento[] = [
                    'producto' => $r->variante_id
                        ? ProductoVariante::with('producto')->find($r->variante_id)?->producto
                        : Producto::find($r->producto_id),
                    'sku' => null,
                    'valor' => round((float) $r->valor, 2),
                ];
            }
        }

        $this->asentar($pedido, $asiento, $userId, reverso: true);

        return $unidades;
    }

    /**
     * Pone el costo que le faltó a un pedido que salió en $0 (29-nov-2026).
     *
     * Pasaba con el inventario inicial de Dropi: entró sin costo, así que cada
     * empaque escribió el egreso y el costo de ventas en cero. Cuando esa
     * mercancía ya tiene costo (ValorizarInventarioDropi), esto le pone al
     * pedido el costo promedio de su bodega, con:
     *
     *   · un par en el kardex (entra sin costo, sale con costo): las unidades
     *     no cambian y `costosDeSalida()` ya devuelve el costo real, así que
     *     una devolución futura reversa lo que de verdad se causó;
     *   · el asiento de costo de ventas con la fecha en que salió.
     *
     * Idempotente: lo que ya se ajustó no se vuelve a ajustar. Lo que sigue sin
     * costo conocido se queda como está. Debe llamarse dentro de una transacción.
     *
     * @return array{unidades: int, valor: float, sin_costo: list<string>}
     */
    public function causarCostoPendiente(DropiPedido $pedido, ?int $userId = null): array
    {
        $out = ['unidades' => 0, 'valor' => 0.0, 'sin_costo' => []];

        $sinCosto = InventarioMovimiento::query()
            ->whereIn('referencia_tipo', [self::EGRESO, self::REVERSO])
            ->where('referencia_id', $pedido->id)
            ->where(fn ($q) => $q->whereNull('costo_unit')->orWhere('costo_unit', '<=', 0))
            ->selectRaw('variante_id, producto_id, ubicacion_id, -SUM(cantidad) AS unidades, MIN(created_at) AS desde')
            ->groupBy('variante_id', 'producto_id', 'ubicacion_id')
            ->toBase()->get();
        if ($sinCosto->isEmpty()) {
            return $out;
        }

        $yaAjustado = InventarioMovimiento::query()
            ->where('referencia_tipo', self::AJUSTE_COSTO)
            ->where('referencia_id', $pedido->id)
            ->where('cantidad', '>', 0)
            ->selectRaw('variante_id, producto_id, ubicacion_id, SUM(cantidad) AS unidades')
            ->groupBy('variante_id', 'producto_id', 'ubicacion_id')
            ->toBase()->get()
            ->keyBy(fn ($r) => "{$r->variante_id}|{$r->producto_id}|{$r->ubicacion_id}");

        $asiento = [];
        $fecha = null;
        foreach ($sinCosto as $r) {
            $varianteId = $r->variante_id ? (int) $r->variante_id : null;
            $productoId = $r->producto_id ? (int) $r->producto_id : null;
            $ubicacionId = (int) $r->ubicacion_id;
            $n = (int) $r->unidades - (int) ($yaAjustado->get("{$r->variante_id}|{$r->producto_id}|{$r->ubicacion_id}")?->unidades ?? 0);
            if ($n <= 0) {
                continue;
            }

            // Mismo costo con que sale hoy un empaque: la bodega y sus estantes.
            $sede = (int) (InventarioUbicacion::whereKey($ubicacionId)->value('bodega_id') ?: $ubicacionId);
            $sujeto = ['variante_id' => $varianteId, 'producto_id' => $varianteId ? null : $productoId];
            $clave = CostoPromedio::clave($varianteId, $varianteId ? null : $productoId);
            $costo = (float) (CostoPromedio::porUbicaciones([$sujeto], InventarioUbicacion::laSedeYSusPosiciones($sede))[$clave] ?? 0);

            $producto = $varianteId ? ProductoVariante::with('producto')->find($varianteId)?->producto : Producto::find($productoId);
            if ($costo <= 0) {
                $out['sin_costo'][] = $producto?->referencia ?? "#{$productoId}";

                continue;
            }

            foreach ([[$n, null], [-$n, $costo]] as [$cantidad, $costoUnit]) {
                InventarioMovimiento::create([
                    'variante_id' => $varianteId,
                    'producto_id' => $productoId,
                    'ubicacion_id' => $ubicacionId,
                    'tipo' => 'ajuste_costo',
                    'cantidad' => $cantidad,
                    'costo_unit' => $costoUnit,
                    'referencia_tipo' => self::AJUSTE_COSTO,
                    'referencia_id' => $pedido->id,
                    'user_id' => $userId,
                    'notas' => "Costo que le faltó al empaque de la guía {$pedido->guia} (salió en \$0)",
                ]);
            }

            $valor = round($costo * $n, 2);
            $asiento[] = ['producto' => $producto, 'sku' => null, 'valor' => $valor];
            $out['unidades'] += $n;
            $out['valor'] += $valor;
            $desde = \Illuminate\Support\Carbon::parse($r->desde)->timezone('America/Bogota')->toDateString();
            $fecha = $fecha === null || $desde < $fecha ? $desde : $fecha;
        }

        $this->asentar($pedido, $asiento, $userId, reverso: false, fecha: $fecha ?? now('America/Bogota')->toDateString(), nota: ' · costo que faltó');
        $out['valor'] = round($out['valor'], 2);

        return $out;
    }

    /**
     * Lo que el pedido tiene fuera, por sujeto y bodega, con su valor a costo.
     *
     * @return \Illuminate\Support\Collection<int, object{variante_id:?int, producto_id:?int, ubicacion_id:int, unidades:int, valor:float}>
     */
    private static function netoPorSujeto(int $pedidoId)
    {
        // El ajuste de costo suma cero unidades y el valor que le faltaba.
        return InventarioMovimiento::query()
            ->whereIn('referencia_tipo', [self::EGRESO, self::REVERSO, self::AJUSTE_COSTO])
            ->where('referencia_id', $pedidoId)
            ->selectRaw('variante_id, producto_id, ubicacion_id,
                -SUM(cantidad) AS unidades,
                -SUM(cantidad * COALESCE(costo_unit, 0)) AS valor')
            ->groupBy('variante_id', 'producto_id', 'ubicacion_id')
            ->havingRaw('SUM(cantidad) < 0')
            ->toBase()
            ->get()
            ->map(function ($r) {
                $r->variante_id = $r->variante_id ? (int) $r->variante_id : null;
                $r->producto_id = $r->producto_id ? (int) $r->producto_id : null;
                $r->unidades = (int) $r->unidades;
                $r->valor = (float) $r->valor;

                return $r;
            });
    }

    private function saldoBloqueado(DropiPedidoItem $item, int $ubicacionId): int
    {
        // Medir solo la fila de la sede dejaba el empaque frenado con «no hay
        // saldo» teniendo las cajas en el rack, a tres metros.
        $q = InventarioMovimiento::query()
            ->whereIn('ubicacion_id', InventarioUbicacion::laSedeYSusPosiciones($ubicacionId));

        return $this->conSujeto($q, $item)->lockForUpdate()->get(['cantidad'])->sum('cantidad');
    }

    /**
     * Cuánto baja de cada ubicación de esa bodega.
     *
     * Se toma primero de las posiciones con más saldo y la sede queda de
     * última, que es la que absorbe lo que nunca estuvo ubicado en ningún
     * estante. Misma regla que el despacho B2B, para que las dos salidas
     * dejen el kardex igual.
     *
     * @return array<int, int>  [ubicacion_id => cuánto]
     */
    private function repartirEgreso(DropiPedidoItem $item, int $sedeId, int $cantidad): array
    {
        $ubicaciones = InventarioUbicacion::laSedeYSusPosiciones($sedeId);

        $saldos = $this->conSujeto(
            InventarioMovimiento::query()->whereIn('ubicacion_id', $ubicaciones),
            $item,
        )
            ->groupBy('ubicacion_id')
            ->selectRaw('ubicacion_id, SUM(cantidad) as saldo')
            ->pluck('saldo', 'ubicacion_id');

        $orden = collect($ubicaciones)
            ->filter(fn ($u) => $u !== $sedeId && (int) ($saldos[$u] ?? 0) > 0)
            ->sortByDesc(fn ($u) => (int) $saldos[$u])
            ->push($sedeId)
            ->values();

        $reparto = [];
        $falta = $cantidad;

        foreach ($orden as $u) {
            if ($falta <= 0) {
                break;
            }

            $disponible = $u === $sedeId ? $falta : min($falta, (int) ($saldos[$u] ?? 0));

            if ($disponible > 0) {
                $reparto[$u] = $disponible;
                $falta -= $disponible;
            }
        }

        // Si nada tenía saldo, el egreso entero va contra la sede: es el
        // comportamiento de antes, y `$faltantes` ya lo reportó arriba.
        return $reparto ?: [$sedeId => $cantidad];
    }

    /**
     * El filtro por variante o por producto agregado.
     *
     * Un producto sólo cuenta como agregado si el movimiento NO trae
     * variante; si no, el saldo de las variantes se sumaría dos veces. Se
     * repetía en tres consultas, así que vive acá una sola vez.
     */
    private function conSujeto($q, DropiPedidoItem $item)
    {
        return $item->variante_id
            ? $q->where('variante_id', $item->variante_id)
            : $q->where('producto_id', $item->producto_id)->whereNull('variante_id');
    }

    private function referencia(DropiPedidoItem $item): string
    {
        return $item->variante?->producto?->referencia
            ?? $item->producto?->referencia
            ?? $item->sku_dropi
            ?? "ítem #{$item->id}";
    }

    /**
     * Costo de ventas: debe 6135 / haber 1435 (al revés en el reverso), con
     * la cuenta propia del producto si la tiene.
     *
     * @param  list<array{producto:mixed, sku:?string, valor:float}>  $asiento
     */
    private function asentar(DropiPedido $pedido, array $asiento, ?int $userId, bool $reverso, ?string $fecha = null, string $nota = ''): void
    {
        if (! $asiento) {
            if (! $reverso && $fecha === null) {
                Log::warning('[dropi] sin costo conocido: no se causó el costo de ventas', [
                    'pedido_id' => $pedido->id, 'guia' => $pedido->guia,
                ]);
            }

            return;
        }

        $fecha ??= now('America/Bogota')->toDateString();
        $lineas = [];
        foreach ($asiento as $a) {
            $producto = $a['producto'];
            $ctaCosto = \App\Modules\Dropi\Support\CuentasDropi::costo($producto);
            $ctaInv = \App\Modules\Dropi\Support\CuentasDropi::inventario($producto);
            $ref = $producto?->referencia ?? $a['sku'] ?? 'sin referencia';
            $valor = $a['valor'];

            $lineas[] = [
                'fecha' => $fecha, 'cuenta_puc' => $ctaCosto,
                'debe' => $reverso ? 0 : $valor, 'haber' => $reverso ? $valor : 0,
                'origen_type' => DropiPedido::class, 'origen_id' => $pedido->id,
                'descripcion' => mb_substr(($reverso ? 'Reverso costo de venta ' : 'Costo de venta ')
                    ."{$ref} · Dropi guía {$pedido->guia}{$nota}", 0, 255),
                'user_id' => $userId,
            ];
            $lineas[] = [
                'fecha' => $fecha, 'cuenta_puc' => $ctaInv,
                'debe' => $reverso ? $valor : 0, 'haber' => $reverso ? 0 : $valor,
                'origen_type' => DropiPedido::class, 'origen_id' => $pedido->id,
                'descripcion' => mb_substr(($reverso ? 'Reingreso inventario ' : 'Salida inventario ')
                    ."{$ref} · Dropi guía {$pedido->guia}{$nota}", 0, 255),
                'user_id' => $userId,
            ];
        }

        MovimientoContable::registrarAsientoAtomico($lineas);
    }
}
