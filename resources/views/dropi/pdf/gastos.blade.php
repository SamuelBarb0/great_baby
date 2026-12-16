<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Gastos · Dropi</title>
<style>
    @page { margin: 28px 30px 38px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #1f2937; }
    h1 { font-size: 16px; margin: 0 0 6px; }
    .resumen span { display: inline-block; margin: 0 10px 6px 0; padding: 3px 7px; border: 1px solid #d1d5db; border-radius: 4px; }
    table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    th { background: #f3f4f6; text-align: left; padding: 5px; font-size: 9px; }
    td { padding: 5px; border-bottom: 1px solid #e5e7eb; vertical-align: top; word-wrap: break-word; }
    tr { page-break-inside: avoid; }
    .num { text-align: right; white-space: nowrap; }
    .gris { color: #6b7280; }
    .total td { border-top: 2px solid #1f2937; border-bottom: none; font-weight: bold; font-size: 11px; }
    .pie { position: fixed; bottom: -24px; left: 0; right: 0; font-size: 9px; color: #6b7280; }
    .pie .hoja:after { content: counter(page); }
</style>
</head>
<body>
@php
    $tipos = \App\Modules\Contabilidad\Support\CatalogoGastos::todos();
    $cop = fn ($v) => '$ '.number_format((float) $v, fmod((float) $v, 1) ? 2 : 0, ',', '.');
@endphp
<div class="pie">Gastos · Dropi · {{ now('America/Bogota')->format('d/m/Y g:i a') }} · Hoja <span class="hoja"></span></div>
<h1>Gastos · Dropi</h1>
<div class="resumen">
    <span><strong>{{ $gastos->count() }} {{ $gastos->count() === 1 ? 'gasto' : 'gastos' }}</strong></span>
    <span>Total: <strong>{{ $cop($gastos->sum('monto')) }}</strong></span>
    @foreach ($gastos->groupBy('estado') as $estado => $grupo)<span>{{ ucfirst($estado) }}: <strong>{{ $cop($grupo->sum('monto')) }}</strong></span>@endforeach
    @foreach ($filtros as $f)<span>{{ $f }}</span>@endforeach
</div>
<table>
    <thead><tr>
        <th style="width:10%;">Gasto</th><th style="width:8%;">Fecha</th><th style="width:11%;">Tipo</th><th style="width:21%;">Descripción</th>
        <th style="width:16%;">A quién se le compró</th><th style="width:13%;">Lo pagó</th><th style="width:9%;">Estado</th><th class="num" style="width:12%;">Valor</th>
    </tr></thead>
    <tbody>
        @foreach ($gastos as $g)
            <tr>
                <td>{{ $g->numero }}</td>
                <td>{{ $g->fecha?->format('d/m/Y') }}</td>
                <td>{{ $tipos[$g->categoria]['etiqueta'] ?? $g->categoria }}</td>
                <td>{{ $g->descripcion }}@if ($g->factura_ref)<br><span class="gris">Factura o recibo {{ $g->factura_ref }}</span>@endif</td>
                <td>{{ $g->proveedor ?: '—' }}@if ($g->terceroProveedor)<br><span class="gris">{{ $g->terceroProveedor->numero_documento }}</span>@endif</td>
                <td>{{ $g->acreedor ?: '—' }}</td>
                <td>{{ ucfirst((string) $g->estado) }}</td>
                <td class="num">{{ $cop($g->monto) }}</td>
            </tr>
        @endforeach
        <tr class="total"><td colspan="7" class="num">Total</td><td class="num">{{ $cop($gastos->sum('monto')) }}</td></tr>
    </tbody>
</table>
</body>
</html>
