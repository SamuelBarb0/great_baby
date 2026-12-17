@php
    // Sin corte es «Todos los cortes — lo pendiente»: cada fila dice el suyo (17-dic-2026).
    $titulo = 'Lo que no salió · ' . ($ns['corte']?->etiqueta() ?? 'Todos los cortes — lo pendiente');
    $producto = ($ns['producto'] ?? null) !== null ? $ns['productos'][$ns['producto']] : null;
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>{{ $titulo }}</title>
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1f2937; }
    h1 { font-size: 16px; margin: 0 0 6px; }
    .resumen span { display: inline-block; margin: 0 10px 6px 0; padding: 3px 7px; border: 1px solid #d1d5db; border-radius: 4px; }
    table { width: 100%; border-collapse: collapse; margin-top: 8px; }
    th { background: #f3f4f6; text-align: left; padding: 5px; font-size: 9.5px; }
    td { padding: 5px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
    .mono { font-family: DejaVu Sans Mono, monospace; }
</style>
</head>
<body>
<h1>{{ $titulo }}</h1>
@if ($producto)<p style="margin:0 0 6px;">Sólo: <strong>{{ $producto }}</strong></p>@endif
<div class="resumen">
    <span><strong>No salieron: {{ $ns['filas']->count() }}</strong></span>
    @foreach ($ns['resumen'] as $motivo => $n)<span>{{ $motivo }}: <strong>{{ $n }}</strong></span>@endforeach
</div>
<table>
    <thead><tr><th>Guía</th>@if (! $ns['corte'])<th>Corte</th>@endif<th>Orden</th><th>Transportadora</th><th>Cliente</th><th>Productos</th><th>Por qué no salió</th></tr></thead>
    <tbody>
        @foreach ($ns['filas'] as $f)
            <tr>
                <td class="mono">{{ $f['guia'] ?? '—' }}</td>
                @if (! $ns['corte'])<td>{{ $f['corte'] ?? '—' }}</td>@endif
                <td class="mono">{{ $f['orden'] }}</td>
                <td>{{ ($f['transportadora'] ?? '') !== '' ? $f['transportadora'] : '—' }}</td>
                <td>{{ $f['cliente'] }}<br><span style="color:#6b7280;">{{ $f['ciudad'] }}</span></td>
                {{-- Uno por renglón, como en la pantalla (2-dic-2026). --}}
                <td>@foreach ($f['items'] as $i)<div><b>×{{ $i['cantidad'] }}</b> {{ $i['nombre'] }}@if ($i['variacion'] !== '') · {{ $i['variacion'] }}@endif @if ($i['en_dropi'] ?? null)<span style="color:#6b7280;">(en Dropi: {{ $i['en_dropi'] }})</span>@endif</div>@endforeach</td>
                <td><strong>{{ $f['motivo'] }}</strong>@if ($f['dropi_dice'] ?? null)<br><span>Dropi dice: «{{ $f['dropi_dice'] }}»</span>@endif @if ($f['estado_dropi'])<br><span style="color:#6b7280;">En Dropi: {{ $f['estado_dropi'] }}</span>@endif</td>
            </tr>
        @endforeach
    </tbody>
</table>
<p style="color:#6b7280;margin-top:10px;">Generado {{ now('America/Bogota')->format('d/m/Y g:i a') }}.</p>
</body>
</html>
