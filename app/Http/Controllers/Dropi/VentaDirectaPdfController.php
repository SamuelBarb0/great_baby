<?php

namespace App\Http\Controllers\Dropi;

use App\Http\Controllers\Controller;
use App\Modules\Dropi\Models\VentaDirecta;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\Response;

/** La cotización (o el pedido) de una venta directa del e-commerce, en PDF para el cliente. */
class VentaDirectaPdfController extends Controller
{
    public function pdf(VentaDirecta $venta): Response
    {
        abort_unless(auth()->check(), 401);
        abort_unless(\App\Auth\Permisos::puede(auth()->user(), 'facturas'), 403);

        $venta->load(['items.producto.impuesto', 'cliente', 'autor:id,name']);
        $empresa = \App\Models\EmpresaConfig::porCodigo((string) setting('dropi.empresa', 'great_baby'));

        return Pdf::loadView('dropi.pdf.venta-directa', ['venta' => $venta, 'empresa' => $empresa])
            ->setPaper('letter')
            ->stream("{$venta->numero}.pdf");
    }
}
