<?php

namespace App\Console\Commands;

use App\Modules\Dropi\Actions\SincronizarPedidosDropi;
use App\Modules\Dropi\Clients\DropiWebClient;
use App\Modules\Dropi\DTOs\ItemDropiDTO;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiPedidoItem;
use App\Modules\Dropi\Services\MapearPedidoDropiWeb;
use App\Modules\Dropi\Services\SalidaInventarioDropi;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pedidos que el sync guardó con unidades de menos (14-dic-2026): Dropi manda a
 * veces el mismo producto y color en dos renglones, y el segundo pisaba al
 * primero. El sync ya los suma; esto pone al día los que entraron antes: relee
 * cada pedido en Dropi, corrige su línea y, si ya había salido del inventario,
 * descuenta sólo lo que faltó, al mismo costo.
 *
 * Sin guías, lista los sospechosos: el valor del pedido es más que la suma de
 * sus líneas.
 */
class DropiRenglonesRepetidosCommand extends Command
{
    protected $signature = 'dropi:renglones-repetidos
        {guias?* : Guías que se van a revisar en Dropi}
        {--aplicar : Corrige la línea y descuenta lo que faltó (sin esto sólo muestra)}';

    protected $description = 'Corrige los pedidos de Dropi con un renglón repetido que quedaron con unidades de menos.';

    public function handle(
        DropiWebClient $client,
        MapearPedidoDropiWeb $mapper,
        SincronizarPedidosDropi $sync,
        SalidaInventarioDropi $salida,
    ): int {
        $guias = (array) $this->argument('guias');
        if (! $guias) {
            return $this->listarSospechosos();
        }

        $aplicar = (bool) $this->option('aplicar');
        $fallos = 0;
        $filas = [];
        foreach (array_unique($guias) as $guia) {
            $pedido = DropiPedido::where('guia', $guia)->first();
            if (! $pedido) {
                $this->error("{$guia}: no está en el ERP.");
                $fallos++;

                continue;
            }

            try {
                $dto = $mapper->desdeDetalle($client->pedidoDetalle((int) $pedido->dropi_orden_id));
                $enDropi = array_sum(array_map(fn (ItemDropiDTO $i) => $i->cantidad, $dto->items));
                $antes = $this->unidadesDeDropi($pedido);
                $faltaron = 0;

                if ($aplicar) {
                    $faltaron = DB::transaction(function () use ($sync, $salida, $pedido, $dto) {
                        $r = $sync->importarPedidos([$dto]);
                        if ($r['errores'] || $r['rechazados']) {
                            throw new \RuntimeException('el pedido no se pudo guardar; el detalle está en el log');
                        }

                        return $salida->descontarFaltante($pedido->fresh(), null, 'renglón repetido en Dropi');
                    });
                }

                $filas[] = [
                    $pedido->guia, $pedido->estado->value, $enDropi, $antes,
                    $this->unidadesDeDropi($pedido), SalidaInventarioDropi::unidadesFuera($pedido->id), $faltaron,
                ];
            } catch (\Throwable $e) {
                $this->error("{$guia}: {$e->getMessage()}");
                $fallos++;
            }
        }

        $this->table(['Guía', 'Estado', 'En Dropi', 'ERP antes', 'ERP ahora', 'Fuera del inventario', 'Descontadas ahora'], $filas);
        if (! $aplicar) {
            $this->warn('Sólo se miró: nada quedó guardado. Con --aplicar se corrige.');
        }

        return $fallos ? self::FAILURE : self::SUCCESS;
    }

    /** Unidades como las cuenta Dropi: sin las piezas en que se parte un combo ni los detalles de bodega. */
    private function unidadesDeDropi(DropiPedido $pedido): int
    {
        return (int) DropiPedidoItem::withoutGlobalScope(DropiPedidoItem::SCOPE_SIN_LINEA_COMBO)
            ->where('pedido_id', $pedido->id)->whereNull('combo_de_id')->where('es_detalle', false)->sum('cantidad');
    }

    private function listarSospechosos(): int
    {
        $filas = DB::table('dropi_pedidos as p')
            ->join('dropi_pedido_items as i', 'i.pedido_id', '=', 'p.id')
            ->whereNull('p.deleted_at')->whereNull('i.combo_de_id')
            ->groupBy('p.id', 'p.guia', 'p.estado', 'p.monto_esperado_proveedor')
            ->havingRaw('p.monto_esperado_proveedor - SUM(i.cantidad * i.precio_proveedor_unit) > 1')
            ->orderBy('p.id')
            ->selectRaw('p.guia, p.estado, p.monto_esperado_proveedor AS monto, SUM(i.cantidad * i.precio_proveedor_unit) AS lineas')
            ->get();

        $this->table(['Guía', 'Estado', 'Valor del pedido', 'Suma de sus líneas'], $filas->map(fn ($f) => [
            $f->guia, $f->estado, number_format((float) $f->monto, 0, ',', '.'), number_format((float) $f->lineas, 0, ',', '.'),
        ])->all());
        $this->info($filas->count().' pedidos valen más que sus líneas.');

        return self::SUCCESS;
    }
}
