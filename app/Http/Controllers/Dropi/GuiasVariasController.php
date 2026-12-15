<?php

namespace App\Http\Controllers\Dropi;

use App\Auth\Permisos;
use App\Http\Controllers\Controller;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Services\ImprimirGuiasDropi;
use App\Modules\Dropi\Support\ImpresionesDeGuia;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * «Imprimir guías» de «Lo que no salió del corte» (bodega, 3-dic-2026): las
 * guías escogidas en un solo PDF, para imprimirlas con un solo «aceptar».
 */
class GuiasVariasController extends Controller
{
    public function __invoke(Request $request, ImprimirGuiasDropi $guias): Response
    {
        $u = auth()->user();
        abort_unless(Permisos::puede($u, 'estacion_empaque') || Permisos::puede($u, 'dropi_cambiar_en_dropi'), 403);

        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) $request->query('ids', ''))))));
        abort_if($ids === [], 404, 'No escogiste ninguna guía.');
        abort_if(count($ids) > ImprimirGuiasDropi::MAX_VARIAS, 422, 'Son más de ' . ImprimirGuiasDropi::MAX_VARIAS . ' guías: imprímelas en dos tandas.');

        $r = $guias->unirStickers($ids);
        // Las que no tenían sticker salen sólo en la hoja de avisos: no se imprimieron.
        ImpresionesDeGuia::registrar(
            DropiPedido::whereIn('id', $ids)->whereNotIn('guia', $r['sin_sticker'])->pluck('id')->all(),
            ImpresionesDeGuia::LISTA, (int) $u->id,
        );

        return response($r['pdf'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="guias-' . now()->format('Y-m-d-His') . '.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
