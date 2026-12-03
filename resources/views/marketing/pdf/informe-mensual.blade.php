{{--
    Informe mensual de Marketing (3-dic-2026, «Requerimientos Marketing V5», 6.7).
    16 páginas en el orden del documento, A4 horizontal. Diseño provisional de
    GREAT BABY: cuando llegue el informe de referencia se ajusta sólo esta vista.
    dompdf no tiene flexbox: la maquetación va con tablas.
--}}
@php
    $periodo = $informe->periodoLabel();
    $texto = fn (string $k) => nl2br(e($textos[$k]['texto'] ?? ''));
    $pesos = fn ($v) => $v === null ? 'No suministrado' : $fmt->pesos((float) $v);
    $num = fn ($v) => $v === null ? 'No suministrado' : $fmt->n($v);
    $pl = $c['redes']['plataformas'];
    // Barras proporcionales al mayor valor de la gráfica.
    $barra = function (array $valores) {
        $max = max(array_map(fn ($v) => (float) ($v ?? 0), $valores) ?: [0]);
        return fn ($v) => $max > 0 && $v !== null ? max(1, round($v / $max * 100)) : 0;
    };
    $pubs = $informe->publicaciones;
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Informe de Marketing · {{ $periodo }}</title>
<style>
    @page { margin: 0; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: DejaVu Sans, sans-serif; color: #292524; font-size: 11.5px; line-height: 1.45; }
    .pagina { position: relative; width: 261mm; height: 170mm; padding: 22mm 18mm 16mm; page-break-after: always; overflow: hidden; }
    .pagina:last-child { page-break-after: auto; }
    .encabezado { position: absolute; top: 8mm; left: 18mm; right: 18mm; font-size: 9px; color: #78716c; letter-spacing: .08em; text-transform: uppercase; border-bottom: 1px solid #e7e5e4; padding-bottom: 2mm; }
    .encabezado b { color: #b45309; }
    .numero { position: absolute; bottom: 7mm; right: 18mm; font-size: 9px; color: #a8a29e; }
    .portada { background: #78350f; color: #fff; }
    .portada .marca { font-size: 13px; letter-spacing: .3em; color: #fcd34d; }
    .portada h1 { font-size: 46px; margin: 52mm 0 4mm; line-height: 1.05; }
    .portada .sub { font-size: 18px; color: #fde68a; }
    .seccion { background: #fef3c7; }
    .seccion .n { font-size: 14px; color: #b45309; letter-spacing: .2em; margin-top: 62mm; }
    .seccion h1 { font-size: 48px; color: #78350f; margin: 2mm 0 0; }
    h2 { font-size: 22px; color: #78350f; margin: 0 0 5mm; }
    .texto { font-size: 12.5px; line-height: 1.6; }
    .nota { font-size: 9.5px; color: #78716c; }
    table.datos { width: 100%; border-collapse: collapse; font-size: 10.5px; }
    table.datos th { text-align: left; color: #78716c; font-weight: bold; border-bottom: 1.5px solid #d6d3d1; padding: 4px 6px; }
    table.datos td { border-bottom: 1px solid #f5f5f4; padding: 4px 6px; vertical-align: top; }
    table.datos .der { text-align: right; }
    table.datos tr.total td { font-weight: bold; border-top: 1.5px solid #d6d3d1; }
    table.cols { width: 100%; border-collapse: collapse; }
    table.cols td { vertical-align: top; }
    .cifra { border: 1px solid #fde68a; background: #fffbeb; border-radius: 6px; padding: 4mm; }
    .cifra .v { font-size: 22px; font-weight: bold; color: #78350f; }
    .cifra .l { font-size: 9.5px; color: #78716c; text-transform: uppercase; letter-spacing: .06em; }
    .barra-fondo { background: #f5f5f4; height: 12px; border-radius: 3px; }
    .barra { height: 12px; border-radius: 3px; }
    .org { background: #f59e0b; } .pag { background: #78350f; } .tot { background: #d97706; }
    .foto { width: 100%; height: 52mm; object-fit: cover; border-radius: 5px; border: 1px solid #e7e5e4; }
    .sin-foto { height: 52mm; border: 1px dashed #d6d3d1; border-radius: 5px; color: #a8a29e; text-align: center; padding-top: 22mm; font-size: 10px; }
    .creativo { max-width: 100%; max-height: 140mm; border-radius: 6px; border: 1px solid #e7e5e4; }
    .cierre { background: #78350f; color: #fff; text-align: center; }
    .cierre h1 { font-size: 56px; margin: 64mm 0 4mm; }
</style>
</head>
<body>

{{-- 1 · Informe de Gestión --}}
<div class="pagina portada">
    <div class="marca">GREAT BABY</div>
    <h1>Informe de Gestión<br>Marketing</h1>
    <div class="sub">{{ $periodo }}</div>
</div>

{{-- 2 · Redes Sociales --}}
<div class="pagina seccion"><div class="n">01</div><h1>Redes Sociales</h1></div>

{{-- 3 · Publicaciones --}}
<div class="pagina">
    <div class="encabezado"><b>Great Baby</b> · Informe de Marketing · {{ $periodo }}</div>
    <h2>Publicaciones</h2>
    <table class="cols"><tr>
        <td style="width: 38%; padding-right: 8mm;">
            <div class="texto">{!! $texto('publicaciones') !!}</div>
            <table class="datos" style="margin-top: 6mm;">
                @foreach (\App\Modules\Marketing\Models\InformePublicacion::TIPOS as $k => $l)
                    <tr><td>{{ $l }}</td><td class="der">{{ $c['publicaciones']['por_tipo'][$k] }}</td></tr>
                @endforeach
                <tr class="total"><td>Total</td><td class="der">{{ $c['publicaciones']['total'] }}</td></tr>
            </table>
        </td>
        <td>
            <table class="datos">
                <tr><th>Fecha</th><th>Tipo</th><th>Descripción</th></tr>
                @forelse ($pubs->take(18) as $p)
                    <tr><td>{{ $p->fecha->format('Y-m-d') }}</td><td>{{ \App\Modules\Marketing\Models\InformePublicacion::TIPOS[$p->tipo] ?? $p->tipo }}</td><td>{{ \Illuminate\Support\Str::limit($p->descripcion, 90) }}</td></tr>
                @empty
                    <tr><td colspan="3">No se registraron publicaciones.</td></tr>
                @endforelse
            </table>
            @if ($pubs->count() > 18)<div class="nota" style="margin-top: 2mm;">Y {{ $pubs->count() - 18 }} publicaciones más.</div>@endif
        </td>
    </tr></table>
    <div class="numero">3</div>
</div>

{{-- 4 y 5 · Carrusel y Reels --}}
@foreach (['carrusel' => ['Carrusel', 'carruseles', 4], 'reels' => ['Reels', 'reels', 5]] as $k => [$titulo, $lista, $pag])
<div class="pagina">
    <div class="encabezado"><b>Great Baby</b> · Informe de Marketing · {{ $periodo }}</div>
    <h2>{{ $titulo }}</h2>
    <div class="texto" style="margin-bottom: 6mm;">{!! $texto($k) !!}</div>
    <table class="cols"><tr>
        @forelse (array_slice($c['publicaciones'][$lista], 0, 3) as $x)
            <td style="width: 33%; padding-right: 5mm;">
                @if ($src = $img($x['imagen']))<img class="foto" src="{{ $src }}" alt="">@else<div class="sin-foto">Sin imagen</div>@endif
                <div class="nota" style="margin-top: 2mm;"><b>{{ $x['fecha'] }}</b>@if ($x['descripcion']) · {{ \Illuminate\Support\Str::limit($x['descripcion'], 120) }}@endif</div>
            </td>
        @empty
            <td></td>
        @endforelse
    </tr></table>
    <div class="numero">{{ $pag }}</div>
</div>
@endforeach

{{-- 6 · Métricas --}}
<div class="pagina seccion"><div class="n">02</div><h1>Métricas</h1></div>

{{-- 7 · Visualizaciones --}}
@php $b = $barra(array_merge(...array_map(fn ($p) => [$p['visualizaciones_total'], $p['visualizaciones_organicas'], $p['visualizaciones_pagadas']], array_values($pl)))); @endphp
<div class="pagina">
    <div class="encabezado"><b>Great Baby</b> · Informe de Marketing · {{ $periodo }}</div>
    <h2>Visualizaciones</h2>
    <table class="cols"><tr>
        <td style="width: 55%; padding-right: 10mm;">
            @foreach (\App\Modules\Marketing\Models\InformeMarketing::PLATAFORMAS as $p => $label)
                <div style="font-weight: bold; margin: 3mm 0 1.5mm;">{{ $label }}</div>
                <table style="width: 100%; border-collapse: collapse;">
                    @foreach (['visualizaciones_total' => ['Total', 'tot'], 'visualizaciones_organicas' => ['Orgánicas', 'org'], 'visualizaciones_pagadas' => ['Pagadas', 'pag']] as $m => [$l, $clase])
                        <tr>
                            <td style="width: 22%; font-size: 10px;">{{ $l }}</td>
                            <td style="width: 53%;"><div class="barra-fondo"><div class="barra {{ $clase }}" style="width: {{ $b($pl[$p][$m]) }}%;"></div></div></td>
                            <td style="width: 25%; text-align: right; font-size: 10px;">{{ $num($pl[$p][$m]) }}</td>
                        </tr>
                    @endforeach
                </table>
            @endforeach
        </td>
        <td><div class="texto">{!! $texto('visualizaciones') !!}</div></td>
    </tr></table>
    <div class="numero">7</div>
</div>

{{-- 8 · Interacciones --}}
@php $b = $barra(array_column($pl, 'interacciones')); @endphp
<div class="pagina">
    <div class="encabezado"><b>Great Baby</b> · Informe de Marketing · {{ $periodo }}</div>
    <h2>Interacciones</h2>
    <table class="cols"><tr>
        <td style="width: 40%; padding-right: 10mm;">
            <div class="cifra"><div class="l">Interacciones totales</div><div class="v">{{ $num($c['redes']['interacciones_total']) }}</div></div>
            <table style="width: 100%; border-collapse: collapse; margin-top: 5mm;">
                @foreach (\App\Modules\Marketing\Models\InformeMarketing::PLATAFORMAS as $p => $label)
                    <tr>
                        <td style="width: 28%; font-size: 10px; padding: 1.5mm 0;">{{ $label }}</td>
                        <td style="width: 47%;"><div class="barra-fondo"><div class="barra tot" style="width: {{ $b($pl[$p]['interacciones']) }}%;"></div></div></td>
                        <td style="width: 25%; text-align: right; font-size: 10px;">{{ $num($pl[$p]['interacciones']) }}</td>
                    </tr>
                @endforeach
            </table>
        </td>
        <td><div class="texto">{!! $texto('interacciones') !!}</div></td>
    </tr></table>
    <div class="numero">8</div>
</div>

{{-- 9 · Seguidores --}}
<div class="pagina">
    <div class="encabezado"><b>Great Baby</b> · Informe de Marketing · {{ $periodo }}</div>
    <h2>Seguidores</h2>
    <table class="cols"><tr>
        <td style="width: 45%; padding-right: 10mm;">
            <table class="datos">
                <tr><th>Plataforma</th><th class="der">Nuevos</th><th class="der">Variación neta</th><th class="der">Alcance</th></tr>
                @foreach (\App\Modules\Marketing\Models\InformeMarketing::PLATAFORMAS as $p => $label)
                    <tr>
                        <td>{{ $label }}</td>
                        <td class="der">{{ $num($pl[$p]['seguidores_nuevos']) }}</td>
                        <td class="der">{{ $pl[$p]['seguidores_variacion'] === null ? 'No suministrado' : (($pl[$p]['seguidores_variacion'] > 0 ? '+' : '').$fmt->n($pl[$p]['seguidores_variacion'])) }}</td>
                        <td class="der">{{ $num($pl[$p]['alcance']) }}</td>
                    </tr>
                @endforeach
            </table>
        </td>
        <td><div class="texto">{!! $texto('seguidores') !!}</div></td>
    </tr></table>
    <div class="numero">9</div>
</div>

{{-- 10 · Pautas --}}
<div class="pagina seccion"><div class="n">03</div><h1>Pautas</h1></div>

{{-- 11 · Inversión Meta Ads --}}
<div class="pagina">
    <div class="encabezado"><b>Great Baby</b> · Informe de Marketing · {{ $periodo }}</div>
    <h2>Inversión Meta Ads</h2>
    <table class="datos">
        <tr><th>Campaña</th><th>Unidad</th><th class="der">Resultados</th><th class="der">Costo por resultado</th><th class="der">Inversión</th><th class="der">Impresiones</th><th class="der">Alcance</th><th class="der">CTR</th></tr>
        @forelse ($c['pautas']['campanas'] as $x)
            <tr>
                <td>{{ $x['nombre'] }}</td>
                <td>{{ $x['unidad_label'] }}</td>
                <td class="der">{{ $x['resultados'] === null ? '—' : $fmt->n($x['resultados']) }} {{ mb_strtolower($x['resultado_label']) }}</td>
                <td class="der">{{ $x['costo_resultado'] === null ? '—' : $fmt->pesos($x['costo_resultado']) }}{{ $x['costo_calculado'] ? ' *' : '' }}</td>
                <td class="der">{{ $x['inversion'] === null ? '—' : $fmt->pesos($x['inversion']) }}</td>
                <td class="der">{{ $x['impresiones'] === null ? '—' : $fmt->n($x['impresiones']) }}</td>
                <td class="der">{{ $x['alcance'] === null ? '—' : $fmt->n($x['alcance']) }}</td>
                <td class="der">{{ $x['ctr'] === null ? '—' : number_format($x['ctr'], 2, ',', '.').' % '.($x['ctr_label'] === 'CTR único' ? '(único)' : '') }}</td>
            </tr>
        @empty
            <tr><td colspan="8">No se registraron campañas.</td></tr>
        @endforelse
        @foreach ($c['pautas']['por_unidad'] as $u)
            @if ($u['campanas'])
                <tr class="total"><td colspan="4">Total {{ $u['label'] }}</td><td class="der">{{ $pesos($u['inversion']) }}</td><td colspan="3"></td></tr>
            @endif
        @endforeach
        <tr class="total"><td colspan="4">Inversión total</td><td class="der">{{ $pesos($c['pautas']['inversion_total']) }}</td><td colspan="3"></td></tr>
    </table>
    <div class="texto" style="margin-top: 6mm;">{!! $texto('inversion') !!}</div>
    @if (collect($c['pautas']['campanas'])->contains('costo_calculado', true))
        <div class="nota" style="margin-top: 2mm;">* Costo por resultado calculado con la inversión y los resultados.</div>
    @endif
    <div class="numero">11</div>
</div>

{{-- 12 y 13 · Campaña de cada unidad --}}
@foreach (['mayoristas' => ['Campaña Mayoristas', 'campana_mayoristas', 12], 'ecommerce' => ['Campaña Dropi', 'campana_dropi', 13]] as $u => [$titulo, $k, $pag])
@php $x = $c['pautas']['por_unidad'][$u]['principal']; @endphp
<div class="pagina">
    <div class="encabezado"><b>Great Baby</b> · Informe de Marketing · {{ $periodo }}</div>
    <h2>{{ $titulo }}</h2>
    <table class="cols"><tr>
        <td style="width: 45%; padding-right: 10mm;">
            @if ($x && ($src = $img($x['creativo'])))
                <img class="creativo" src="{{ $src }}" alt="">
            @elseif ($x && $x['creativo_enlace'])
                <div class="sin-foto" style="height: auto; padding: 10mm;">Creativo en video:<br>{{ $x['creativo_enlace'] }}</div>
            @else
                <div class="sin-foto">Sin creativo</div>
            @endif
        </td>
        <td><div class="texto">{!! $texto($k) !!}</div></td>
    </tr></table>
    <div class="numero">{{ $pag }}</div>
</div>
@endforeach

{{-- 14 · Resultados Mayoristas --}}
@php $m = $c['resultados']['mayoristas']; @endphp
<div class="pagina">
    <div class="encabezado"><b>Great Baby</b> · Informe de Marketing · {{ $periodo }}</div>
    <h2>Resultados Mayoristas</h2>
    <table class="cols" style="margin-bottom: 7mm;"><tr>
        <td style="width: 33%; padding-right: 4mm;"><div class="cifra"><div class="l">Inversión en campañas</div><div class="v">{{ $pesos($m['inversion']) }}</div></div></td>
        <td style="width: 33%; padding-right: 4mm;"><div class="cifra"><div class="l">Ventas registradas</div><div class="v">{{ $pesos($m['ventas']['valor']) }}</div></div></td>
        <td style="width: 33%;"><div class="cifra"><div class="l">Ventas con descuentos</div><div class="v">{{ $m['ventas_descuentos']['valor'] === null ? 'No aplica' : $fmt->pesos($m['ventas_descuentos']['valor']) }}</div></div></td>
    </tr></table>
    <div class="texto">{!! $texto('resultados_mayoristas') !!}</div>
    <div class="numero">14</div>
</div>

{{-- 15 · Resultados E-commerce / Dropi --}}
@php $d = $c['resultados']['dropi']; @endphp
<div class="pagina">
    <div class="encabezado"><b>Great Baby</b> · Informe de Marketing · {{ $periodo }}</div>
    <h2>Resultados E-commerce / Dropi</h2>
    <table class="cols" style="margin-bottom: 7mm;"><tr>
        <td style="width: 25%; padding-right: 4mm;"><div class="cifra"><div class="l">Inversión en campañas</div><div class="v">{{ $pesos($d['inversion']) }}</div></div></td>
        <td style="width: 25%; padding-right: 4mm;"><div class="cifra"><div class="l">Ventas registradas</div><div class="v">{{ $pesos($d['ventas']['valor']) }}</div></div></td>
        <td style="width: 25%; padding-right: 4mm;"><div class="cifra"><div class="l">Devoluciones</div><div class="v">{{ $pesos($d['devoluciones']['valor']) }}</div></div></td>
        <td style="width: 25%;"><div class="cifra"><div class="l">Pedidos</div><div class="v">{{ $num($d['pedidos']['valor']) }}</div></div></td>
    </tr></table>
    <div class="texto">{!! $texto('resultados_dropi') !!}</div>
    <div class="numero">15</div>
</div>

{{-- 16 · Cierre --}}
<div class="pagina cierre">
    <h1>{{ $textos['cierre']['texto'] ?? '¡Gracias!' }}</h1>
    <div style="letter-spacing: .3em; color: #fcd34d;">GREAT BABY</div>
</div>

</body>
</html>
