<?php

namespace App\Http\Controllers\Dropi;

use App\Http\Controllers\Controller;
use App\Modules\Dropi\Models\EmpaqueRegistro;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * El aviso que manda la Estación de empaque al cerrar la pestaña (1-dic-2026,
 * Samuel: «cuando cierro la pestaña sigue ahí abierto»). Suelta el pedido que
 * ese usuario tenía abierto, como «soltar» de la estación. Nunca el de otro.
 *
 * Lo manda el navegador con `sendBeacon`, que no espera respuesta: por eso
 * contesta 204 vacío también cuando no había nada que soltar.
 *
 * Lo escaneado se conserva (7-dic-2026): cerrar o recargar no es desistir del
 * pedido, y lo que ya va en la bolsa no se vuelve a escanear.
 */
class SoltarEmpaqueController extends Controller
{
    public function __invoke(Request $r): Response
    {
        $data = $r->validate(['pedido_id' => ['required', 'integer']]);
        EmpaqueRegistro::soltar((int) $data['pedido_id'], (int) $r->user()->id, conservarEscaneado: true);

        return response()->noContent();
    }
}
