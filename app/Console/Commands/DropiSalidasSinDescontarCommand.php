<?php

namespace App\Console\Commands;

use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiSalidaPendiente;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Services\SalidaInventarioDropi;
use App\Modules\Inventario\Support\CostoPromedio;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Pasa a «Salió sin descontar» lo que ya había salido sin bajar del inventario
 * antes de que existiera esa lista (15-dic-2026). Sólo llena la lista: no mueve
 * una sola unidad. Correrlo dos veces no repite nada.
 */
class DropiSalidasSinDescontarCommand extends Command
{
    protected $signature = 'dropi:salidas-sin-descontar
        {--desde=2026-12-07 08:30 : Desde cuándo (el arranque en cero)}
        {--aplicar : Guarda la lista (sin esto sólo muestra)}';

    protected $description = 'Llena «Salió sin descontar» con los paquetes que ya habían salido sin bajar del inventario.';

    private const SALIERON = [
        EstadoPedidoDropi::Empacado, EstadoPedidoDropi::Despachado, EstadoPedidoDropi::Entregado,
        EstadoPedidoDropi::Pagado, EstadoPedidoDropi::DevolucionEnCamino,
    ];

    public function handle(): int
    {
        $desde = Carbon::parse((string) $this->option('desde'), 'America/Bogota')->timezone(config('app.timezone'));
        // Cuándo salió de la bodega: la primera vez que pasó a empacado o despachado.
        $salidas = DB::table('dropi_estados_bitacora')
            ->whereIn('estado_hasta', [EstadoPedidoDropi::Empacado->value, EstadoPedidoDropi::Despachado->value])
            ->groupBy('pedido_id')->selectRaw('pedido_id, MIN(created_at) AS salio')
            ->havingRaw('MIN(created_at) >= ?', [$desde])->pluck('salio', 'pedido_id');

        $porProducto = [];
        foreach ($salidas->keys()->chunk(300) as $ids) {
            $pedidos = DropiPedido::with(['items.producto', 'items.variante.producto'])->whereIn('id', $ids)
                ->where(fn ($q) => $q->whereIn('estado', self::SALIERON)
                    // La devolución ya sumó esas unidades: sin anotar la salida, sobran.
                    ->orWhere(fn ($d) => $d->where('estado', EstadoPedidoDropi::Devuelto)->whereExists(fn ($m) => $m
                        ->from('inventario_movimientos')->whereColumn('referencia_id', 'dropi_pedidos.id')->where('referencia_tipo', 'devolucion'))))
                ->get();
            foreach ($pedidos as $pedido) {
                foreach ($this->faltantes($pedido) as [$item, $n]) {
                    $ref = trim((($item->variante?->producto ?? $item->producto)?->referencia ?? '?').' '.($item->variante?->color_nombre ?? ''));
                    $porProducto[$ref]['unidades'] = ($porProducto[$ref]['unidades'] ?? 0) + $n;
                    $porProducto[$ref]['pedidos'] = ($porProducto[$ref]['pedidos'] ?? 0) + 1;
                    if ($this->option('aplicar')) {
                        DropiSalidaPendiente::create([
                            'pedido_id' => $pedido->id, 'variante_id' => $item->variante_id, 'producto_id' => $item->producto_id,
                            'cantidad' => $n, 'salio_at' => $salidas[$pedido->id],
                        ]);
                    }
                }
            }
        }

        uasort($porProducto, fn ($a, $b) => $b['unidades'] <=> $a['unidades']);
        $this->table(['Producto', 'Unidades', 'Pedidos'], collect($porProducto)->map(fn ($f, $ref) => [$ref, $f['unidades'], $f['pedidos']])->values()->all());
        $total = array_sum(array_column($porProducto, 'unidades'));
        $this->option('aplicar')
            ? $this->info("{$total} unidades quedaron en «Salió sin descontar». El inventario no cambió.")
            : $this->warn("{$total} unidades. Sólo se miró: con --aplicar quedan en la lista.");

        return self::SUCCESS;
    }

    /** @return list<array{0: \App\Modules\Dropi\Models\DropiPedidoItem, 1: int}> */
    private function faltantes(DropiPedido $pedido): array
    {
        // Lo ya anotado (abierto o resuelto) no se vuelve a anotar.
        if (DropiSalidaPendiente::where('pedido_id', $pedido->id)->exists()) {
            return [];
        }
        $fuera = InventarioMovimiento::query()
            ->whereIn('referencia_tipo', [SalidaInventarioDropi::EGRESO, SalidaInventarioDropi::REVERSO])
            ->where('referencia_id', $pedido->id)
            ->selectRaw('variante_id, producto_id, -SUM(cantidad) AS n')->groupBy('variante_id', 'producto_id')->toBase()->get()
            ->groupBy(fn ($m) => CostoPromedio::clave($m->variante_id, $m->producto_id))->map(fn ($g) => (int) $g->sum('n'));

        $porSujeto = [];
        foreach ($pedido->items as $item) {
            if ((! $item->variante_id && ! $item->producto_id) || (int) $item->cantidad <= 0) continue;
            $clave = CostoPromedio::clave($item->variante_id, $item->producto_id);
            $porSujeto[$clave] ??= [$item, 0];
            $porSujeto[$clave][1] += $item->unidadesErp();
        }

        $out = [];
        foreach ($porSujeto as $clave => [$item, $n]) {
            if (($falta = $n - ($fuera[$clave] ?? 0)) > 0) {
                $out[] = [$item, $falta];
            }
        }

        return $out;
    }
}
