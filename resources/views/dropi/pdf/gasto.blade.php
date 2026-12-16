<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Gasto {{ $g->numero }}</title>
<style>
    @page { margin: 36px 40px 40px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1f2937; }
    h1 { font-size: 18px; margin: 0; }
    .gris { color: #6b7280; }
    .valor { font-size: 20px; font-weight: bold; text-align: right; }
    table { width: 100%; border-collapse: collapse; }
    .datos { margin-top: 14px; }
    .datos td { padding: 6px 4px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
    .datos td:first-child { width: 32%; color: #6b7280; }
    .firmas { margin-top: 56px; page-break-inside: avoid; }
    .firmas td { width: 33%; padding: 0 12px; text-align: center; }
    .firmas div { border-top: 1px solid #1f2937; padding-top: 4px; }
    .foto { margin-top: 20px; text-align: center; page-break-inside: avoid; }
    .foto img { max-width: 100%; max-height: 620px; }
</style>
</head>
<body>
@php
    $tipos = \App\Modules\Contabilidad\Support\CatalogoGastos::todos();
    $cop = fn ($v) => '$ '.number_format((float) $v, fmod((float) $v, 1) ? 2 : 0, ',', '.');
    $cuenta = fn ($codigo) => filled($codigo) ? trim($codigo.' · '.\App\Modules\Contabilidad\Models\PlanCuenta::where('codigo', $codigo)->value('nombre'), ' ·') : null;
    $con = fn ($nombre, $ficha) => trim($nombre.($ficha?->numero_documento ? ' · '.$ficha->numero_documento : ''));
    $datos = array_filter([
        'Fecha' => $g->fecha?->format('d/m/Y'),
        'Tipo' => $tipos[$g->categoria]['etiqueta'] ?? $g->categoria,
        'Descripción' => $g->descripcion,
        'A quién se le compró' => $con($g->proveedor, $g->terceroProveedor),
        'Factura o recibo' => $g->factura_ref,
        'Lo pagó' => $con($g->acreedor, $g->terceroAcreedor),
        'Medio de pago' => $g->metodo_pago === 'por_pagar' ? null : ucfirst((string) $g->metodo_pago),
        'Pagado el' => $g->pagado_el?->format('d/m/Y'),
        'Salió de' => $cuenta($g->cuenta_banco),
        'Cuenta del gasto' => $cuenta($g->cuenta_puc),
        'Cuenta de la deuda' => $cuenta($g->cuenta_por_pagar),
        '¿Se declara?' => $g->destino_fiscal === \App\Modules\Contabilidad\Enums\DestinoFiscal::Siigo ? 'Sí' : trim('No. '.$g->motivo_destino),
        'Lo pidió' => $g->solicita?->name,
        'Lo aprobó' => $g->aprueba?->name,
        'Notas' => $g->notas,
    ], 'filled');
@endphp
<table><tr>
    <td><h1>Gasto {{ $g->numero }}</h1><span class="gris">Línea Dropi · {{ ucfirst((string) $g->estado) }}</span></td>
    <td class="valor">{{ $cop($g->monto) }}</td>
</tr></table>
<table class="datos">
    @foreach ($datos as $campo => $valor)<tr><td>{{ $campo }}</td><td>{{ $valor }}</td></tr>@endforeach
</table>
<table class="firmas"><tr><td><div>Elaboró</div></td><td><div>Aprobó</div></td><td><div>Recibió</div></td></tr></table>
@if ($aparte)<p class="gris" style="margin-top:18px;">Este gasto tiene {{ $aparte === 1 ? 'un soporte que se imprime' : "{$aparte} soportes que se imprimen" }} aparte, desde el botón «Voucher».</p>@endif
@foreach ($fotos as $n => $foto)<div class="foto"><p class="gris">Soporte {{ $n + 1 }}</p><img src="{{ $foto }}" alt=""></div>@endforeach
<p class="gris" style="font-size:9px;margin-top:18px;">Impreso el {{ now('America/Bogota')->format('d/m/Y g:i a') }}</p>
</body>
</html>
