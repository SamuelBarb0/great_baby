<?php

namespace App\Console\Commands;

use App\Modules\Dropi\Services\CatalogoDropi;
use Illuminate\Console\Command;

/**
 * Llena el índice de búsqueda con TODO el catálogo propio de Dropi, también lo
 * que está en cero (ver CatalogoDropi::INDICE). La lectura de cada hora lo
 * mantiene; esto se corre la primera vez, o si se crean productos en Dropi que
 * nunca han tenido stock y hay que encontrarlos por su SKU.
 */
class DropiIndiceCatalogoCommand extends Command
{
    protected $signature = 'dropi:indice-catalogo';

    protected $description = 'Lee todo el catálogo propio de Dropi (también lo que está sin stock) para que «Buscar producto» lo encuentre por su SKU de Dropi.';

    public function handle(CatalogoDropi $catalogo): int
    {
        $this->info('Leyendo todo el catálogo de Dropi, sin filtro de bodega (páginas de 40; Dropi pide esperar entre llamadas)…');
        $r = $catalogo->actualizarIndiceCompleto();
        $this->info("{$r['leidos']} productos leídos · {$r['indice']} productos en el índice de búsqueda.");

        return self::SUCCESS;
    }
}
