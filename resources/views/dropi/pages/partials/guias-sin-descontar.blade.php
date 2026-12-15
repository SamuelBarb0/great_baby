{{-- Las guías de un producto que salieron sin bajar del inventario (15-dic-2026). --}}
<div style="overflow-x:auto;max-height:60vh;">
    <table style="width:100%;border-collapse:collapse;font-size:.92rem;font-variant-numeric:tabular-nums;">
        <thead>
            <tr style="text-align:left;">
                <th style="padding:.4rem .5rem;">Guía</th>
                <th style="padding:.4rem .5rem;">Cliente</th>
                <th style="padding:.4rem .5rem;">Salió</th>
                <th style="padding:.4rem .5rem;text-align:right;">Unidades</th>
            </tr>
        </thead>
        <tbody>
            @foreach($filas as $f)
                <tr style="border-top:1px solid rgba(148,163,184,.25);">
                    <td style="padding:.4rem .5rem;font-family:ui-monospace,monospace;">{{ $f->pedido?->guia ?: $f->pedido?->dropi_orden_id }}</td>
                    <td style="padding:.4rem .5rem;">{{ $f->pedido?->cliente_nombre }}</td>
                    <td style="padding:.4rem .5rem;white-space:nowrap;">{{ $f->salio_at?->timezone('America/Bogota')->format('d/m g:i a') }}</td>
                    <td style="padding:.4rem .5rem;text-align:right;">{{ $f->cantidad }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
@if($total > $filas->count())
    <p style="margin-top:.5rem;font-size:.9rem;opacity:.8;">Se muestran las {{ $filas->count() }} más recientes de {{ $total }}.</p>
@endif
