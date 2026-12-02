<?php

namespace App\Http\Controllers\Dropi;

use App\Http\Controllers\Controller;
use App\Modules\Dropi\Filament\Pages\VistaAlistador;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Support\RecoleccionDelCorte;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\Response;

/**
 * La recolección del corte en papel (reunión del 19-nov-2026: «PDF del
 * alistador sobre la recolección»). Misma lista y mismo orden de recorrido que
 * la tablet, con una casilla por referencia para marcar a mano, y lo que ya
 * se marcó en el sistema impreso como recogido.
 *
 * Sin datos del comprador: sólo referencias y unidades, así que lo descarga
 * quien entra a la Vista del Alistador, no sólo el equipo administrativo.
 */
class RecoleccionPdfController extends Controller
{
    public function descargar(DropiCorte $corte): Response
    {
        abort_unless(VistaAlistador::canAccess(), 403);

        // Por cantidad, o por el recorrido si el alistador lo escogió (26-nov-2026).
        $orden = RecoleccionDelCorte::ordenValido(request()->query('orden'));
        // Lo mismo que la pantalla del alistador (2-dic-2026: el papel decía 91 celulares
        //   y la pantalla 87): sólo lo impreso, que es lo que tiene guía y se puede empacar.
        $filas = app(RecoleccionDelCorte::class)->conMarcasImpresos($corte->id, $orden);

        return Pdf::loadView('dropi.pdf.recoleccion', [
            'corte' => $corte,
            'filas' => $filas,
            'orden' => $orden,
            'unidades' => array_sum(array_column($filas, 'total_unidades')),
            'generado' => now(),
        ])
            ->setPaper('letter')
            ->stream('recoleccion-corte-' . $corte->id . '.pdf');
    }
}
