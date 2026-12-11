<?php

namespace App\Http\Controllers\Cartera;

use App\Http\Controllers\Controller;
use App\Modules\Cartera\Models\PagoVenta;
use App\Modules\Dropi\Filament\Pages\VerFacturaDropi;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * El comprobante de un pago (foto o PDF de la transferencia), 11-dic-2026.
 *
 * Los archivos viven en el disco «local» (storage/app/private), fuera de la
 * carpeta pública: sólo se abren por aquí, con sesión, y sólo para quien puede
 * ver la factura de Dropi del pago.
 */
class PagoComprobanteController extends Controller
{
    public function ver(PagoVenta $pago, int $i): Response
    {
        abort_unless(VerFacturaDropi::puedeVerComprobante($pago), 403);

        $ruta = ($pago->adjuntos ?? [])[$i] ?? null;
        abort_unless(is_string($ruta) && $ruta !== '' && Storage::disk('local')->exists($ruta), 404);

        return Storage::disk('local')->response($ruta, 'comprobante-pago-'.$pago->id.'-'.($i + 1).'.'.pathinfo($ruta, PATHINFO_EXTENSION), [
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
