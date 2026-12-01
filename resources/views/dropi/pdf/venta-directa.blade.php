<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>{{ $venta->numero }}</title>
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #1f2937; }
    h1 { font-size: 18px; margin: 0 0 4px; }
    .muted { color: #6b7280; }
    table { width: 100%; border-collapse: collapse; }
    .items th { background: #f3f4f6; text-align: left; padding: 6px; font-size: 10px; }
    .items td { padding: 6px; border-bottom: 1px solid #e5e7eb; }
    .der { text-align: right; }
    .total td { font-weight: bold; font-size: 12px; border-top: 2px solid #1f2937; }
</style>
</head>
<body>
@php
    $m = fn ($v) => '$' . number_format((float) $v, 0, ',', '.');
    $titulo = $venta->estado === \App\Modules\Dropi\Models\VentaDirecta::COTIZACION ? 'Cotización' : 'Pedido';
@endphp
<table>
    <tr>
        <td>
            <h1>{{ $empresa?->nombreCorto() ?? 'Great Baby' }}</h1>
            @if ($empresa)<div class="muted">{{ $empresa->razon_social }} · NIT {{ $empresa->nit }}</div>@endif
        </td>
        <td class="der">
            <h1>{{ $titulo }} {{ $venta->numero }}</h1>
            <div class="muted">Fecha: {{ $venta->fecha->format('d/m/Y') }}</div>
            @if ($venta->valida_hasta)<div class="muted">Válida hasta: {{ $venta->valida_hasta->format('d/m/Y') }}</div>@endif
        </td>
    </tr>
</table>

<p style="margin:14px 0;">
    <strong>Cliente:</strong> {{ $venta->cliente?->razon_social ?: $venta->cliente?->nombre_completo }}
    @if ($venta->cliente?->numero_documento) · {{ $venta->cliente->numero_documento }}@endif
    @if ($venta->cliente?->ciudad) · {{ $venta->cliente->ciudad }}@endif
</p>

<table class="items">
    <thead>
        <tr><th>Producto</th><th class="der">Cantidad</th><th class="der">Precio</th><th class="der">Desc.</th><th class="der">Total</th></tr>
    </thead>
    <tbody>
        @foreach ($venta->items as $it)
            <tr>
                <td>{{ $it->descripcion }}<div class="muted">{{ $it->producto?->referencia }}</div></td>
                <td class="der">{{ rtrim(rtrim(number_format((float) $it->cantidad, 3, ',', '.'), '0'), ',') }}</td>
                <td class="der">{{ $m($it->precio_unit) }}</td>
                <td class="der">{{ (float) $it->descuento_pct > 0 ? rtrim(rtrim(number_format((float) $it->descuento_pct, 2, ',', '.'), '0'), ',') . ' %' : '' }}</td>
                <td class="der">{{ $m($it->total()) }}</td>
            </tr>
        @endforeach
        <tr class="total"><td colspan="4" class="der">Total (IVA incluido)</td><td class="der">{{ $m($venta->total) }}</td></tr>
    </tbody>
</table>

@if ($venta->observaciones)
    <p style="margin-top:14px;"><strong>Observaciones:</strong> {{ $venta->observaciones }}</p>
@endif
<p class="muted" style="margin-top:24px;">Precios con IVA incluido. Atendido por {{ $venta->autor?->name ?? '—' }}.</p>
</body>
</html>
