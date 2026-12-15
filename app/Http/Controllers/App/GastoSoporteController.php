<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Modules\Dropi\Filament\Pages\GastosDropi;
use App\Modules\Gerencia\Models\GastoOperativo;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * El soporte de un gasto de Dropi (voucher, recibo o factura), 15-dic-2026.
 *
 * Igual que el comprobante de un pago: el archivo vive en el disco «local»,
 * fuera de la carpeta pública, y sólo se abre por aquí, con sesión.
 */
class GastoSoporteController extends Controller
{
    public function ver(GastoOperativo $gasto, int $i): Response
    {
        abort_unless(GastosDropi::puedeVerSoporte($gasto), 403);

        $ruta = ($gasto->adjuntos ?? [])[$i] ?? null;
        abort_unless(is_string($ruta) && $ruta !== '' && Storage::disk('local')->exists($ruta), 404);

        return Storage::disk('local')->response($ruta, 'soporte-'.$gasto->numero.'-'.($i + 1).'.'.pathinfo($ruta, PATHINFO_EXTENSION), [
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
