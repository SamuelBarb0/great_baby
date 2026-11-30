<?php

namespace App\Console\Commands;

use App\Modules\Dropi\Services\CatalogoDropi;
use Illuminate\Console\Command;

class DropiCatalogoCommand extends Command
{
    protected $signature = 'dropi:catalogo
        {--sin-leer : Usa la última foto en vez de volver a leer Dropi}
        {--vincular : Hace los vínculos seguros (si no, sólo muestra la vista previa)}';

    protected $description = 'Trae el catálogo propio de Dropi por la API y lo enlaza con el del ERP (ver CatalogoDropi).';

    public function handle(CatalogoDropi $catalogo): int
    {
        if (! $this->option('sin-leer')) {
            $this->info('Leyendo Dropi (páginas de 40; Dropi pide esperar entre llamadas)…');
            $r = $catalogo->actualizar();
            $this->info("{$r['productos']} productos leídos.");
            $this->precios($r['precios']);
        }

        $previa = $catalogo->previsualizar();
        if (! $previa['leido_at']) {
            $this->error('No hay foto del catálogo: corra el comando sin --sin-leer.');

            return self::FAILURE;
        }
        $this->table(array_keys($previa['resumen']), [array_values($previa['resumen'])]);

        if ($this->option('vincular')) {
            $r = $catalogo->vincular(null);
            $this->info("{$r['vinculos']} vínculos · {$r['items']} líneas de pedido reasignadas · {$r['pedidos_liberados']} pedidos liberados.");
            foreach ($r['errores'] as $e) {
                $this->warn($e);
            }
            // Los vínculos nuevos ya pueden recibir su precio de Dropi.
            $this->precios(app(\App\Modules\Dropi\Actions\SincronizarPreciosDropi::class)->handle());
        }

        return self::SUCCESS;
    }

    private function precios(array $p): void
    {
        $this->info("Precios de Dropi: {$p['productos']} productos y {$p['variantes']} variantes cambiaron · {$p['costos_llenados']} costos en cero llenados · {$p['llaves_sin_erp']} llaves sin producto en el ERP.");
    }
}
