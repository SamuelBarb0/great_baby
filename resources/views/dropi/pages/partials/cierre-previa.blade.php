{{-- Revisión del cierre contable (1-dic-2026): lo rojo no deja cerrar; lo
     amarillo deja cerrar si alguien marca que lo revisó. --}}
@php
    $m = fn ($v) => '$' . number_format(abs((float) $v), 0, ',', '.');
@endphp
@if (! $r)
    <p style="color:#b91c1c;">La revisión ya no está disponible (pasaron más de 30 minutos o la abrió otra persona). Vuelva a escoger el periodo.</p>
@else
<div style="display:grid;gap:1rem;font-size:.875rem;">
    <div style="display:flex;flex-wrap:wrap;gap:.75rem;">
        @foreach ([
            ['Periodo', \Illuminate\Support\Carbon::parse($r['desde'])->format('d/m/Y') . ' a ' . \Illuminate\Support\Carbon::parse($r['hasta'])->format('d/m/Y'), null],
            ['Ingresos', $m($r['ingresos']), null],
            ['Costos', $m($r['costos']), null],
            ['Gastos', $m($r['gastos']), null],
            [$r['resultado'] >= 0 ? 'Utilidad' : 'Pérdida', $m($r['resultado']), $r['resultado'] >= 0 ? '#15803d' : '#b91c1c'],
        ] as [$t, $v, $color])
            <div style="flex:1;min-width:8rem;padding:.6rem .8rem;border:1px solid rgba(148,163,184,.35);border-radius:.5rem;">
                <div style="opacity:.7;font-size:.75rem;">{{ $t }}</div>
                <div style="font-weight:700;font-size:1.05rem;{{ $color ? "color:{$color};" : '' }}">{{ $v }}</div>
            </div>
        @endforeach
    </div>

    @if ($r['bloqueos'])
        <div style="padding:.75rem 1rem;border-radius:.5rem;background:rgba(220,38,38,.08);border:1px solid rgba(220,38,38,.35);">
            <strong style="color:#b91c1c;">No se puede cerrar todavía ({{ count($r['bloqueos']) }}):</strong>
            <ul style="margin:.4rem 0 0 1.1rem;list-style:disc;">
                @foreach ($r['bloqueos'] as $b)<li>{{ $b }}</li>@endforeach
            </ul>
        </div>
    @endif

    @if ($r['avisos'])
        <div style="padding:.75rem 1rem;border-radius:.5rem;background:rgba(217,119,6,.08);border:1px solid rgba(217,119,6,.35);">
            <strong style="color:#b45309;">Para revisar antes de cerrar ({{ count($r['avisos']) }}):</strong>
            <ul style="margin:.4rem 0 0 1.1rem;list-style:disc;">
                @foreach ($r['avisos'] as $a)<li>{{ $a }}</li>@endforeach
            </ul>
        </div>
    @endif

    @if (! $r['bloqueos'] && ! $r['avisos'])
        <div style="padding:.6rem 1rem;border-radius:.5rem;background:rgba(22,163,74,.08);border:1px solid rgba(22,163,74,.35);color:#15803d;">
            Todo cuadra: no hay nada que revisar antes de cerrar.
        </div>
    @endif

    @if ($r['cuentas'])
        <div>
            <strong>El asiento de cierre</strong> <span style="opacity:.7;">(con fecha {{ \Illuminate\Support\Carbon::parse($r['hasta'])->format('d/m/Y') }}, sólo en la contabilidad interna)</span>
            <div style="max-height:40vh;overflow:auto;border:1px solid rgba(148,163,184,.35);border-radius:.5rem;margin-top:.4rem;">
                <table style="width:100%;border-collapse:collapse;">
                    <thead style="position:sticky;top:0;background:rgba(148,163,184,.15);">
                        <tr>
                            <th style="text-align:left;padding:.4rem .6rem;">Cuenta</th>
                            <th style="text-align:right;padding:.4rem .6rem;">Débito</th>
                            <th style="text-align:right;padding:.4rem .6rem;">Crédito</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($r['cuentas'] as $c)
                            <tr style="border-top:1px solid rgba(148,163,184,.2);">
                                <td style="padding:.35rem .6rem;"><strong>{{ $c['codigo'] }}</strong> {{ $c['nombre'] }}</td>
                                <td style="padding:.35rem .6rem;text-align:right;">{{ $c['debe'] > 0 ? $m($c['debe']) : '' }}</td>
                                <td style="padding:.35rem .6rem;text-align:right;">{{ $c['haber'] > 0 ? $m($c['haber']) : '' }}</td>
                            </tr>
                        @endforeach
                        @if (abs($r['resultado']) >= 0.01)
                            <tr style="border-top:2px solid rgba(148,163,184,.4);font-weight:700;">
                                <td style="padding:.35rem .6rem;">{{ $r['resultado'] >= 0 ? setting('contable.cta_utilidad_ejercicio') . ' Utilidad del ejercicio' : setting('contable.cta_perdida_ejercicio') . ' Pérdida del ejercicio' }}</td>
                                <td style="padding:.35rem .6rem;text-align:right;">{{ $r['resultado'] < 0 ? $m($r['resultado']) : '' }}</td>
                                <td style="padding:.35rem .6rem;text-align:right;">{{ $r['resultado'] > 0 ? $m($r['resultado']) : '' }}</td>
                            </tr>
                        @endif
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
@endif
