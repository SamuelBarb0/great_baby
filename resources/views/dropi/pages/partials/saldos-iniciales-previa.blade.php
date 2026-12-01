{{-- Revisión del Excel de saldos iniciales (1-dic-2026). Lo rojo impide crear el
     asiento; lo amarillo se crea igual pero conviene mirarlo. --}}
@php
    $m = fn ($v) => '$' . number_format((float) $v, 0, ',', '.');
@endphp
@if (! $p)
    <p style="color:#b91c1c;">La revisión ya no está disponible (pasaron más de 30 minutos o la abrió otra persona). Suba el Excel otra vez.</p>
@else
<div style="display:grid;gap:1rem;font-size:.875rem;">
    <div style="display:flex;flex-wrap:wrap;gap:.75rem;">
        @foreach ([
            ['Fecha de corte', \Illuminate\Support\Carbon::parse($p['fecha'])->format('d/m/Y')],
            ['Saldos', count($p['lineas'])],
            ['Débitos', $m($p['total_debe'])],
            ['Créditos', $m($p['total_haber'])],
            ['Diferencia', $m(abs($p['diferencia']))],
        ] as [$t, $v])
            <div style="flex:1;min-width:8rem;padding:.6rem .8rem;border:1px solid rgba(148,163,184,.35);border-radius:.5rem;">
                <div style="opacity:.7;font-size:.75rem;">{{ $t }}</div>
                <div style="font-weight:700;font-size:1.05rem;{{ $t === 'Diferencia' && abs($p['diferencia']) >= 0.01 ? 'color:#b91c1c;' : '' }}">{{ $v }}</div>
            </div>
        @endforeach
    </div>

    @if ($p['errores'])
        <div style="padding:.75rem 1rem;border-radius:.5rem;background:rgba(220,38,38,.08);border:1px solid rgba(220,38,38,.35);">
            <strong style="color:#b91c1c;">Hay que corregir esto antes de crear el asiento ({{ count($p['errores']) }}):</strong>
            <ul style="margin:.4rem 0 0 1.1rem;list-style:disc;">
                @foreach (array_slice($p['errores'], 0, 60) as $e)<li>{{ $e }}</li>@endforeach
                @if (count($p['errores']) > 60)<li>… y {{ count($p['errores']) - 60 }} más.</li>@endif
            </ul>
        </div>
    @endif

    @if ($p['avisos'])
        <div style="padding:.75rem 1rem;border-radius:.5rem;background:rgba(217,119,6,.08);border:1px solid rgba(217,119,6,.35);">
            <strong style="color:#b45309;">Para revisar ({{ count($p['avisos']) }}); se crea igual:</strong>
            <ul style="margin:.4rem 0 0 1.1rem;list-style:disc;">
                @foreach (array_slice($p['avisos'], 0, 40) as $a)<li>{{ $a }}</li>@endforeach
                @if (count($p['avisos']) > 40)<li>… y {{ count($p['avisos']) - 40 }} más.</li>@endif
            </ul>
        </div>
    @endif

    @if ($p['lineas'])
        <div style="max-height:45vh;overflow:auto;border:1px solid rgba(148,163,184,.35);border-radius:.5rem;">
            <table style="width:100%;border-collapse:collapse;">
                <thead style="position:sticky;top:0;background:rgba(148,163,184,.15);">
                    <tr>
                        <th style="text-align:left;padding:.4rem .6rem;">Fila</th>
                        <th style="text-align:left;padding:.4rem .6rem;">Cuenta</th>
                        <th style="text-align:left;padding:.4rem .6rem;">Tercero</th>
                        <th style="text-align:right;padding:.4rem .6rem;">Débito</th>
                        <th style="text-align:right;padding:.4rem .6rem;">Crédito</th>
                        <th style="text-align:left;padding:.4rem .6rem;">Detalle</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($p['lineas'] as $l)
                        <tr style="border-top:1px solid rgba(148,163,184,.2);">
                            <td style="padding:.35rem .6rem;opacity:.7;">{{ $l['fila'] }}</td>
                            <td style="padding:.35rem .6rem;"><strong>{{ $l['cuenta_puc'] }}</strong> {{ $l['cuenta_nombre'] }}</td>
                            <td style="padding:.35rem .6rem;">{{ $l['tercero_documento'] }}@if ($l['tercero_nombre'])<div style="opacity:.7;font-size:.75rem;">{{ $l['tercero_nombre'] }}</div>@endif</td>
                            <td style="padding:.35rem .6rem;text-align:right;">{{ $l['debe'] > 0 ? $m($l['debe']) : '' }}</td>
                            <td style="padding:.35rem .6rem;text-align:right;">{{ $l['haber'] > 0 ? $m($l['haber']) : '' }}</td>
                            <td style="padding:.35rem .6rem;">{{ $l['descripcion'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @unless ($p['errores'])
        <p style="opacity:.8;">Al crearlo queda un asiento manual de Dropi y entra al libro de una vez. Si algo quedó mal, «Anular» lo saca del balance. Aprobarlo lo envía a SIIGO.</p>
    @endunless
</div>
@endif
