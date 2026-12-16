<?php

namespace App\Http\Controllers\Dropi;

use App\Http\Controllers\Controller;
use App\Modules\Dropi\Actions\SincronizarDropiWeb;
use App\Modules\Dropi\Filament\Pages\GuiasSinDespacharDropi;
use App\Modules\Dropi\Services\GuiasSinDespachar;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** «Guías sin despachar» en PDF, con los filtros de la pantalla y una parte por causa, para repartirla. */
class GuiasSinDespacharPdfController extends Controller
{
    public function __invoke(Request $request, GuiasSinDespachar $servicio): Response
    {
        abort_unless(GuiasSinDespacharDropi::canAccess(), 403);
        $causa = (string) $request->query('causa', '');
        $causa = isset(GuiasSinDespachar::CAUSAS[$causa]) ? $causa : '';
        $mes = (string) $request->query('mes', '');
        $buscar = (string) $request->query('buscar', '');
        $filas = GuiasSinDespacharDropi::filtrar($servicio->filas($hasta = (string) $request->query('hasta', '')), $causa, $mes, $buscar);

        return Pdf::loadView('dropi.pdf.guias-sin-despachar', [
            'total' => $filas->count(),
            // En el mismo orden de las tarjetas de la pantalla.
            'partes' => collect(GuiasSinDespachar::CAUSAS)->keys()
                ->mapWithKeys(fn ($c) => [$c => $filas->where('causa', $c)])->filter->isNotEmpty(),
            'hasta' => GuiasSinDespachar::nombreHasta($hasta),
            'mes' => $mes,
            'buscar' => $buscar,
            'leido' => SincronizarDropiWeb::estado()['ultima'],
        ])->setPaper('letter', 'landscape')->stream('guias-sin-despachar-'.now('America/Bogota')->format('Y-m-d').'.pdf');
    }
}
