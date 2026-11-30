<?php

namespace App\Console\Commands;

use App\Modules\Dropi\Actions\SincronizarPreciosDropi;
use App\Modules\Dropi\Actions\ValorizarInventarioDropi;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DropiValorizarInventarioCommand extends Command
{
    protected $signature = 'dropi:valorizar-inventario
        {--aplicar : Escribe los ajustes y los asientos (sin esto sólo simula)}
        {--sin-precios : No pasa antes los precios de la última foto del catálogo a la ficha}';

    protected $description = 'Le pone costo al inventario de Dropi que entró en $0 y a los pedidos que salieron sin costo (ver ValorizarInventarioDropi).';

    public function handle(SincronizarPreciosDropi $precios, ValorizarInventarioDropi $valorizar): int
    {
        $conPrecios = ! $this->option('sin-precios');

        if (! $this->option('aplicar')) {
            // La estimación necesita los precios de Dropi en la ficha: se pasan
            // dentro de una transacción que después se deshace entera.
            $this->warn('SIMULACIÓN: nada de esto queda guardado.');
            DB::beginTransaction();
            try {
                $p = $conPrecios ? $precios->handle() : null;
                $this->mostrar($valorizar->handle(false), $p);
            } finally {
                DB::rollBack();
            }

            return self::SUCCESS;
        }

        if ($this->laravel->isProduction() && ! $this->confirm('Esto escribe en el kardex y en la contabilidad de PRODUCCIÓN. ¿Sigo?')) {
            return self::FAILURE;
        }

        $p = $conPrecios ? $precios->handle() : null;
        $this->mostrar($valorizar->handle(true), $p);

        return self::SUCCESS;
    }

    private function mostrar(array $r, ?array $p): void
    {
        if ($p !== null) {
            if ($p['sin_foto']) {
                $this->error('No hay foto del catálogo de Dropi: corra «php artisan dropi:catalogo» primero.');
            } else {
                $this->info("Precios de Dropi: {$p['productos']} productos y {$p['variantes']} variantes · {$p['costos_llenados']} costos en cero llenados · {$p['llaves_sin_erp']} llaves sin producto en el ERP.");
            }
        }

        $this->table(
            ['Carga', 'Referencias', 'Unidades', 'Valor', 'Asiento'],
            array_map(fn ($c) => [$c['numero'], $c['referencias'], $c['unidades'], '$'.number_format($c['valor'], 0, ',', '.'), $c['asiento']], $r['cargas'])
        );
        $this->info(($r['desde'] ? "Pedidos que salieron en \$0 desde {$r['desde']}: " : 'Pedidos: ')
            ."{$r['pedidos']} pedidos · {$r['unidades_pedidos']} unidades · costo de ventas \$"
            .number_format($r['valor_pedidos'], 0, ',', '.').($r['aplicado'] ? '' : ' (estimado)'));
        if ($r['sin_costo']) {
            $this->warn(count($r['sin_costo']).' referencias siguen sin costo (sin compra, sin costo en la ficha y sin precio en Dropi): '
                .implode(', ', array_slice($r['sin_costo'], 0, 40)).(count($r['sin_costo']) > 40 ? '…' : ''));
        }
    }
}
