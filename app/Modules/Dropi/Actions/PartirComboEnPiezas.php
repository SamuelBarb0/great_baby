<?php

namespace App\Modules\Dropi\Actions;

use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiComboPieza;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiPedidoItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Parte la línea de un combo de Dropi en sus piezas del ERP (5-dic-2026).
 *
 * La línea queda como la manda Dropi (`es_combo`, sin destino; sólo la usa el
 * sync) y debajo va una línea por pieza con su llave `PZ-…`, la cantidad del
 * combo por cuántas lleva y el precio del combo repartido según el precio de
 * cada pieza. Recolección, empaque, inventario, devoluciones y factura ya
 * trabajan con esas líneas sin saber que vienen de un combo.
 *
 * Sólo se parte (o se rearma) lo que todavía no se alista: un pedido pendiente
 * sin nada escaneado. Lo empacado ya movió inventario y no se toca.
 */
class PartirComboEnPiezas
{
    public const ESTADOS_PARTIBLES = ['pending', 'pendiente_inventario'];

    public function __construct(protected ResolverEstadoInicial $resolverEstado) {}

    /** ¿Se puede partir o rearmar esta línea? Pedido sin alistar y nada escaneado. */
    public function puedePartir(DropiPedidoItem $linea): bool
    {
        $pedido = $linea->pedido;
        if (! $pedido || ! in_array($pedido->estado->value, self::ESTADOS_PARTIBLES, true)) {
            return false;
        }

        $escaneado = (int) $linea->cantidad_pickeada > 0
            || DropiPedidoItem::where('combo_de_id', $linea->id)->where('cantidad_pickeada', '>', 0)->exists();

        return ! $escaneado;
    }

    /**
     * Convierte la línea en combo y (re)crea sus piezas con la receta.
     *
     * @param  Collection<int, DropiComboPieza>  $receta
     */
    public function partir(DropiPedidoItem $linea, Collection $receta): void
    {
        DB::transaction(function () use ($linea, $receta) {
            $linea->forceFill(['es_combo' => true, 'variante_id' => null, 'producto_id' => null])->save();
            DropiPedidoItem::where('combo_de_id', $linea->id)->get()->each->delete();

            foreach (self::piezasDe($linea, $receta) as $pieza) {
                DropiPedidoItem::create($pieza + ['pedido_id' => $linea->pedido_id, 'combo_de_id' => $linea->id]);
            }
        });
    }

    /** Vuelve a ser una línea normal (se quitó la receta): sin piezas y con el destino de su vínculo. */
    public function deshacer(DropiPedidoItem $linea): void
    {
        DB::transaction(function () use ($linea) {
            DropiPedidoItem::where('combo_de_id', $linea->id)->get()->each->delete();
            $destino = $this->resolverEstado->destinoPara($linea->sku_dropi);
            $linea->forceFill([
                'es_combo' => false,
                'variante_id' => $destino['variante_id'] ?? null,
                'producto_id' => $destino['producto_id'] ?? null,
            ])->save();
        });
    }

    /**
     * Aplica la receta (o su ausencia) de una llave a los pedidos que aún no se
     * alistan, y saca de «pendiente por inventario» los que ya alcanzan.
     *
     * @return array{lineas: int, pedidos_liberados: int}
     */
    public function aplicarALlave(string $sku, ?int $userId): array
    {
        $receta = DropiComboPieza::recetaDe($sku);
        $lineas = DropiPedidoItem::withoutGlobalScope(DropiPedidoItem::SCOPE_SIN_LINEA_COMBO)
            ->where('sku_dropi', $sku)->whereNull('combo_de_id')
            ->whereHas('pedido', fn ($p) => $p->whereIn('estado', self::ESTADOS_PARTIBLES))
            ->with('pedido')->get();

        $tocadas = collect();
        foreach ($lineas as $linea) {
            if (! $this->puedePartir($linea)) {
                continue;
            }
            if ($receta->isNotEmpty()) {
                $this->partir($linea, $receta);
            } elseif ($linea->es_combo) {
                $this->deshacer($linea);
            } else {
                continue;
            }
            $tocadas->push($linea);
        }

        return ['lineas' => $tocadas->count(), 'pedidos_liberados' => $this->reevaluar($tocadas->pluck('pedido_id')->unique(), $userId, $sku)];
    }

    /**
     * Pending ↔ pendiente por inventario según lo que pidan ahora sus líneas.
     *
     * @param  Collection<int, int>  $pedidoIds
     */
    public function reevaluar(Collection $pedidoIds, ?int $userId, string $sku): int
    {
        $liberados = 0;
        $pedidos = DropiPedido::query()->whereIn('id', $pedidoIds)
            ->whereIn('estado', self::ESTADOS_PARTIBLES)->with('items')->get();

        foreach ($pedidos as $pedido) {
            $lineas = $pedido->items->map(fn ($i) => ['sku' => $i->sku_dropi, 'cantidad' => (int) $i->cantidad])->all();
            $debe = $this->resolverEstado->porSku($lineas);
            if ($debe === $pedido->estado) {
                continue;
            }
            try {
                $pedido->transicionar($debe, 'sistema', $userId, ['motivo' => 'combo_dropi_armado', 'sku_dropi' => $sku]);
                if ($debe === EstadoPedidoDropi::Pending) {
                    $liberados++;
                }
            } catch (\Throwable $e) {
                // Corte cerrado u otro guard: las piezas ya quedaron; el estado se mueve a mano.
                Log::warning('dropi.combo.no_reevaluo_pedido', ['guia' => $pedido->guia, 'msg' => $e->getMessage()]);
            }
        }

        return $liberados;
    }

    /**
     * Las líneas de pieza de una línea de combo: cantidad y precio unitario
     * repartido (lo que suman las piezas es lo que vale el combo).
     *
     * @param  Collection<int, DropiComboPieza>  $receta
     * @return list<array<string, mixed>>
     */
    public static function piezasDe(DropiPedidoItem $linea, Collection $receta): array
    {
        // La misma pieza dos veces en la receta cuenta como una con la suma.
        $piezas = $receta->loadMissing(['producto', 'variante.producto'])
            ->groupBy(fn (DropiComboPieza $p) => $p->llave())
            ->map(fn (Collection $g) => ['pieza' => $g->first(), 'por_combo' => max(1, (int) $g->sum('cantidad'))])
            ->values();

        $precios = self::repartirPrecio((float) $linea->precio_proveedor_unit, $piezas->map(fn ($p) => [
            'por_combo' => $p['por_combo'],
            'peso' => (float) ($p['pieza']->producto?->precio_proveedor ?? 0),
        ])->all());

        return $piezas->map(function ($p, $i) use ($linea, $precios) {
            /** @var DropiComboPieza $pieza */
            $pieza = $p['pieza'];
            $v = $pieza->variante;

            return [
                'sku_dropi' => $pieza->llave(),
                'variante_id' => $pieza->variante_id,
                'producto_id' => $v?->producto_id ?? $pieza->producto_id,
                'cantidad' => (int) $linea->cantidad * $p['por_combo'],
                'precio_proveedor_unit' => $precios[$i],
                'producto_nombre' => (string) ($v?->producto?->nombre ?? $pieza->producto?->nombre ?? 'Pieza'),
                'variacion' => $v ? (collect([$v->color_nombre, $v->diseno_nombre, $v->talla])->filter()->implode(' ') ?: null) : null,
            ];
        })->all();
    }

    /**
     * Precio unitario de cada pieza para que Σ(precio × por_combo) = precio del
     * combo. Se reparte según el precio de cada pieza (por cuántas lleva); sin
     * precios, por partes iguales por unidad. El redondeo a centavos lo absorbe
     * la primera pieza que va de a una (o la primera).
     *
     * @param  list<array{por_combo: int, peso: float}>  $piezas
     * @return list<float>
     */
    public static function repartirPrecio(float $precioCombo, array $piezas): array
    {
        if ($piezas === []) {
            return [];
        }
        $pesos = array_map(fn ($p) => $p['peso'] > 0 ? $p['peso'] * $p['por_combo'] : 0.0, $piezas);
        if (array_sum($pesos) <= 0) {
            $pesos = array_map(fn ($p) => (float) $p['por_combo'], $piezas);
        }
        $total = array_sum($pesos);

        $unit = [];
        foreach ($piezas as $i => $p) {
            $unit[$i] = round($precioCombo * $pesos[$i] / $total / $p['por_combo'], 2);
        }

        $suma = 0.0;
        foreach ($piezas as $i => $p) {
            $suma += $unit[$i] * $p['por_combo'];
        }
        $diferencia = round($precioCombo - $suma, 2);
        if ($diferencia != 0.0) {
            $ajusta = array_key_first(array_filter($piezas, fn ($p) => $p['por_combo'] === 1)) ?? 0;
            $unit[$ajusta] = max(0, round($unit[$ajusta] + $diferencia / $piezas[$ajusta]['por_combo'], 2));
        }

        return array_values($unit);
    }
}
