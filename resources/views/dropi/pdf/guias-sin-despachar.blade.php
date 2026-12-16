<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Guías sin despachar</title>
<style>
    @page { margin: 28px 30px 38px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1f2937; }
    h1 { font-size: 16px; margin: 0 0 6px; }
    h2 { font-size: 12.5px; margin: 16px 0 2px; page-break-after: avoid; }
    .resumen span { display: inline-block; margin: 0 10px 6px 0; padding: 3px 7px; border: 1px solid #d1d5db; border-radius: 4px; }
    .hacer { margin: 0 0 4px; }
    table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    th { background: #f3f4f6; text-align: left; padding: 5px; font-size: 9.5px; }
    td { padding: 5px; border-bottom: 1px solid #e5e7eb; vertical-align: top; word-wrap: break-word; }
    tr { page-break-inside: avoid; }
    .mono { font-family: DejaVu Sans Mono, monospace; }
    .gris { color: #6b7280; }
    .pie { position: fixed; bottom: -24px; left: 0; right: 0; font-size: 9px; color: #6b7280; }
    .pie .hoja:after { content: counter(page); }
</style>
</head>
<body>
@php $causas = \App\Modules\Dropi\Services\GuiasSinDespachar::CAUSAS; @endphp
<div class="pie">Guías sin despachar · {{ now('America/Bogota')->format('d/m/Y g:i a') }} · Hoja <span class="hoja"></span></div>
<h1>Guías sin despachar · {{ now('America/Bogota')->format('d/m/Y') }}</h1>
<div class="resumen">
    <span><strong>Total: {{ $total }}</strong></span>
    @foreach ($partes as $causa => $filas)<span>{{ $causas[$causa][0] }}: <strong>{{ $filas->count() }}</strong></span>@endforeach
    <span>{{ $hasta }}</span>
    @if ($mes !== '')<span>Mes: {{ $mes }}</span>@endif
    @if ($buscar !== '')<span>Búsqueda: «{{ $buscar }}»</span>@endif
</div>
@if ($leido)<div class="gris">Leído de Dropi el {{ $leido->format('d/m/Y g:i a') }}. Primero lo más viejo.</div>@endif
@forelse ($partes as $causa => $filas)
    <h2>{{ $causas[$causa][0] }} ({{ $filas->count() }})</h2>
    <p class="hacer">Le toca a: <strong>{{ $causas[$causa][1] }}</strong>. {{ $causas[$causa][2] }}</p>
    <table>
        <thead><tr>
            <th style="width:7%;">Días</th><th style="width:15%;">Guía</th><th style="width:10%;">Orden</th><th style="width:13%;">Transportadora</th>
            <th style="width:28%;">Productos</th><th style="width:17%;">Detalle</th><th style="width:10%;">Corte</th>
        </tr></thead>
        <tbody>
            @foreach ($filas as $f)
                <tr>
                    <td><strong>{{ $f['dias'] }}</strong> <span class="gris">{{ $f['desde']->format('d/m') }}</span></td>
                    <td class="mono">{{ $f['guia'] ?: '—' }}</td>
                    <td class="mono">{{ $f['orden'] }}</td>
                    <td>{{ $f['transportadora'] ?: '—' }}</td>
                    <td>{{ $f['productos'] }}</td>
                    <td>{{ $f['detalle'] ?: '—' }}</td>
                    <td>{{ $f['corte'] ?: '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@empty
    <p>Ninguna guía con estos filtros.</p>
@endforelse
</body>
</html>
