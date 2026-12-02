<?php

namespace App\Http\Controllers\Dropi;

use App\Http\Controllers\Controller;
use App\Modules\Dropi\Services\CatalogoParaClientes;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Descarga del catálogo para clientes (2-dic-2026): el PDF y el ZIP de fotos
 * que deja ArmarCatalogoClientesJob. Sólo precios sugeridos y fotos, así que lo
 * baja quien ve «Mis productos en Dropi» o «Buscar producto».
 */
class CatalogoClientesController extends Controller
{
    public function pdf(): Response
    {
        return $this->bajar(CatalogoParaClientes::PDF, 'catalogo-great-baby-', '.pdf');
    }

    public function fotos(): Response
    {
        return $this->bajar(CatalogoParaClientes::ZIP, 'fotos-catalogo-great-baby-', '.zip');
    }

    private function bajar(string $ruta, string $prefijo, string $ext): Response
    {
        abort_unless(\App\Modules\Dropi\Filament\Pages\MisProductosDropi::puedeCatalogoClientes(), 403);
        $disco = Storage::disk('local');
        abort_unless($disco->exists($ruta), 404, 'Todavía no se ha armado el catálogo.');

        $fecha = date('Y-m-d', $disco->lastModified($ruta));

        return response()->download($disco->path($ruta), $prefijo . $fecha . $ext);
    }
}
