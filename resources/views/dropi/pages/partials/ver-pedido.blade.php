{{-- La «lupa» de un pedido (2-dic-2026): lo que tiene el ERP y lo que dice Dropi ahora. --}}
@php
    $unidades = fn (?array $l) => collect($l ?? [])->sum('cantidad');
    $renglon = 'display:flex;gap:.6rem;align-items:baseline;padding:.45rem 0;border-top:1px solid rgba(148,163,184,.2);';
@endphp
<div style="display:grid;gap:1rem;font-size:.95rem;">
    <div style="display:flex;flex-wrap:wrap;gap:.4rem 1.25rem;">
        <div><span style="opacity:.7;">Cliente:</span> <b>{{ $pedido->cliente_nombre }}</b> · {{ $pedido->cliente_ciudad }}</div>
        <div><span style="opacity:.7;">Guía:</span> <span style="font-family:ui-monospace,monospace;font-weight:700;">{{ $pedido->tieneGuiaReal() ? $pedido->guia : '—' }}</span></div>
        <div><span style="opacity:.7;">Transportadora:</span> {{ $pedido->transportadora ?: '—' }}</div>
        @if ($estatus)<div><span style="opacity:.7;">En Dropi:</span> {{ $estatus }}</div>@endif
    </div>

    @if ($coincide === true)
        <div style="padding:.6rem .8rem;border-radius:.5rem;background:rgba(22,163,74,.12);color:#16a34a;font-weight:700;">✔ El ERP y Dropi coinciden: {{ $unidades($erp) }} {{ $unidades($erp) === 1 ? 'unidad' : 'unidades' }}.</div>
    @elseif ($coincide === false)
        <div style="padding:.6rem .8rem;border-radius:.5rem;background:rgba(239,68,68,.12);color:#dc2626;font-weight:700;">✖ El ERP y Dropi NO coinciden. Empaque lo que dice Dropi y avísele a Aracely.</div>
    @elseif ($error)
        <div style="padding:.6rem .8rem;border-radius:.5rem;background:rgba(245,158,11,.12);color:#d97706;font-weight:700;">No se pudo consultar Dropi: {{ $error }}</div>
    @endif

    @if ($notas)
        <div style="padding:.6rem .8rem;border-radius:.5rem;border:1px dashed rgba(148,163,184,.6);">
            <div style="font-size:.75rem;opacity:.7;text-transform:uppercase;">Notas del pedido en Dropi</div>
            <div style="font-weight:700;margin-top:.15rem;">{{ $notas }}</div>
        </div>
    @endif

    @foreach (array_filter(['En el ERP' => $erp, 'En Dropi ahora' => $dropi], fn ($l) => $l !== null) as $titulo => $lineas)
        <div>
            <div style="font-weight:700;margin-bottom:.2rem;">{{ $titulo }} · {{ count($lineas) }} {{ count($lineas) === 1 ? 'producto' : 'productos' }} · {{ $unidades($lineas) }} {{ $unidades($lineas) === 1 ? 'unidad' : 'unidades' }}</div>
            @foreach ($lineas as $l)
                <div style="{{ $renglon }}">
                    <span style="min-width:2.5rem;font-weight:800;font-size:1.05rem;">×{{ $l['cantidad'] }}</span>
                    <span>{{ $l['nombre'] }}@if ($l['variacion'] !== '') <b>· {{ $l['variacion'] }}</b>@endif</span>
                </div>
            @endforeach
        </div>
    @endforeach
</div>
