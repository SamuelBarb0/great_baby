<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Catálogo Great Baby · {{ $generado->format('d/m/Y') }}</title>
    <style>
        @page { margin: 16mm 10mm 14mm 10mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #1f2937; }
        .cabeza { position: fixed; top: -11mm; left: 0; right: 0; height: 8mm; border-bottom: 1px solid #e5e7eb; }
        .cabeza .marca { font-size: 11px; font-weight: bold; color: #111; }
        .cabeza .fecha { float: right; font-size: 8px; color: #6b7280; margin-top: 2px; }
        .pie { position: fixed; bottom: -9mm; left: 0; right: 0; font-size: 7.5px; color: #9ca3af; text-align: center; }
        h1 { font-size: 20px; margin: 0 0 2px 0; color: #111; }
        .intro { color: #4b5563; font-size: 9.5px; margin-bottom: 8px; }
        table.grilla { width: 100%; border-collapse: separate; border-spacing: 2mm; table-layout: fixed; }
        table.grilla tr { page-break-inside: avoid; }
        td.tarjeta { width: 33.33%; vertical-align: top; border: 1px solid #e5e7eb; border-radius: 6px; padding: 2mm; }
        td.vacia { border: none; }
        .foto { height: 36mm; text-align: center; background: #fafafa; border-radius: 4px; }
        .sinfoto { height: 36mm; background: #f3f4f6; color: #9ca3af; text-align: center; line-height: 36mm; font-size: 9px; border-radius: 4px; }
        .cat { font-size: 6.5px; text-transform: uppercase; color: #9ca3af; margin-top: 1.2mm; letter-spacing: .3px; line-height: 1.1; }
        .nombre { font-size: 9.5px; font-weight: bold; color: #111; line-height: 1.2; height: 8mm; overflow: hidden; }
        .ref { font-family: DejaVu Sans Mono, monospace; font-size: 7px; color: #6b7280; line-height: 1.1; }
        .var { font-size: 7px; color: #4b5563; margin-top: .6mm; line-height: 1.15; height: 5.6mm; overflow: hidden; }
        .precio { margin-top: .8mm; line-height: 1.1; }
        .precio .lbl { font-size: 7px; color: #6b7280; text-transform: uppercase; }
        .precio .val { font-size: 13px; font-weight: bold; color: #b45309; }
    </style>
</head>
<body>
    @php
        $money = fn ($v) => '$' . number_format((float) $v, 0, ',', '.');
        // La foto cabe en un cuadro de 36 × 36 mm sin deformarse (DomPDF no
        //   respeta max-width/max-height); tres filas de tres por hoja.
        $cuadro = 36;
        $medida = function (?string $ruta) use ($cuadro) {
            $s = $ruta ? @getimagesize($ruta) : false;
            if (! $s) {
                return null;
            }
            $k = min($cuadro / $s[0], $cuadro / $s[1]);
            // Incrustada: DomPDF sólo lee archivos dentro de la carpeta del proyecto.
            return [round($s[0] * $k, 1), round($s[1] * $k, 1), 'data:image/jpeg;base64,' . base64_encode((string) file_get_contents($ruta))];
        };
    @endphp

    <div class="cabeza">
        <span class="marca">Great Baby · Catálogo</span>
        <span class="fecha">Precios sugeridos de venta · {{ $generado->format('d/m/Y') }}</span>
    </div>
    <div class="pie">Precios sugeridos de venta al público, sujetos a disponibilidad. Toque una foto para verla en tamaño completo.</div>

    <h1>Catálogo Great Baby</h1>
    <div class="intro">{{ count($productos) }} productos disponibles · precios sugeridos de venta al público · actualizado el {{ $generado->format('d/m/Y') }}</div>

    @if(count($productos) === 0)
        <p>No hay productos con stock y precio sugerido en este momento.</p>
    @else
        <table class="grilla">
            @foreach(array_chunk($productos, 3) as $fila)
                <tr>
                    @foreach($fila as $p)
                        @php $m = $medida($p['foto_pdf']); @endphp
                        <td class="tarjeta">
                            @if($m)
                                <div class="foto">
                                    <a href="{{ $p['foto_url'] }}"><img src="{{ $m[2] }}" style="width: {{ $m[0] }}mm; height: {{ $m[1] }}mm; margin-top: {{ round(($cuadro - $m[1]) / 2, 1) }}mm;"></a>
                                </div>
                            @else
                                <div class="sinfoto">Sin foto</div>
                            @endif
                            <div class="cat">{{ $p['categoria'] ?? '' }}&nbsp;</div>
                            <div class="nombre">{{ $p['nombre'] }}</div>
                            <div class="ref">{{ $p['sku'] ? 'Ref. ' . $p['sku'] : ' ' }}</div>
                            <div class="var">
                                @if($p['variaciones'])
                                    {{ implode(' · ', $p['variaciones']) }}@if($p['variaciones_mas']) · +{{ $p['variaciones_mas'] }} más @endif
                                @endif
                            </div>
                            <div class="precio">
                                <div class="lbl">Precio sugerido</div>
                                <div class="val">
                                    {{ $p['sugerido_min'] == $p['sugerido_max'] ? $money($p['sugerido_min']) : $money($p['sugerido_min']) . ' – ' . $money($p['sugerido_max']) }}
                                </div>
                            </div>
                        </td>
                    @endforeach
                    @for($i = count($fila); $i < 3; $i++)
                        <td class="tarjeta vacia"></td>
                    @endfor
                </tr>
            @endforeach
        </table>
    @endif
</body>
</html>
