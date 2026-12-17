<x-filament-panels::page>
    @php
        // Lo que tiene stock o pedidos, y al lado cada rack o bodega donde está (9-dic-2026).
        $filas = $this->getFilasConStock();
        $categorias = $this->getCategorias();
        $totalGeneral = array_sum(array_column($filas, 'total'));
    @endphp

    <div style="display:flex;gap:1rem;flex-wrap:wrap;align-items:end;margin-bottom:1rem;">
        <div style="flex:2;min-width:220px;">
            <label style="font-size:.85rem;font-weight:600;">Buscar producto, referencia, color o rack</label>
            <input type="text" wire:model.live.debounce.400ms="busqueda" placeholder="Ej: vaca lola, RS-9021C, R3-S2" style="width:100%;padding:.55rem .75rem;background:rgba(255,255,255,.05);border:1px solid rgba(156,163,175,.3);border-radius:.5rem;color:inherit;margin-top:.25rem;">
        </div>
        <div style="flex:1;min-width:180px;">
            <label style="font-size:.85rem;font-weight:600;">Filtrar categoría de ubicación</label>
            <select wire:model.live="filtroCategoria" style="width:100%;padding:.55rem .75rem;background:rgba(255,255,255,.05);border:1px solid rgba(156,163,175,.3);border-radius:.5rem;color:inherit;margin-top:.25rem;">
                @foreach($categorias as $val => $label)
                    <option value="{{ $val }}">{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div style="padding:.75rem 1rem;background:rgba(156,163,175,.12);border-radius:.5rem;">
            <div style="font-size:.7rem;color:#9ca3af;text-transform:uppercase;">Productos</div>
            <div style="font-size:1.5rem;font-weight:700;">{{ number_format(count($filas)) }}</div>
        </div>
        <div style="padding:.75rem 1rem;background:rgba(245,158,11,.12);border-radius:.5rem;">
            <div style="font-size:.7rem;color:#9ca3af;text-transform:uppercase;">Unidades totales</div>
            <div style="font-size:1.5rem;font-weight:700;color:#f59e0b;">{{ number_format($totalGeneral) }}</div>
        </div>
    </div>

    <div style="font-size:.75rem;color:#9ca3af;margin-bottom:.5rem;">
        <span style="display:inline-block;padding:.1rem .4rem;background:rgba(16,185,129,.15);color:#10b981;border-radius:.25rem;font-weight:600;">verde</span> se puede vender ·
        <span style="display:inline-block;padding:.1rem .4rem;background:rgba(245,158,11,.15);color:#f59e0b;border-radius:.25rem;font-weight:600;">ámbar</span> no vendible (almacenaje, garantía, avería…) ·
        <span style="color:#ef4444;font-weight:600;">rojo</span> saldo negativo: revisar
        <br><b>Pedidas</b>: ya vendidas, siguen en la bodega hasta que se empacan (Dropi) o se facturan (venta directa) · <b>Libres</b>: lo que queda para vender; en rojo, se vendió más de lo que hay.
    </div>

    <div style="overflow-x:auto;border:1px solid rgba(156,163,175,.2);border-radius:.75rem;">
        <table style="width:100%;border-collapse:collapse;">
            <thead>
                <tr style="background:rgba(156,163,175,.08);">
                    <th style="text-align:left;padding:.75rem;font-size:.75rem;text-transform:uppercase;color:#9ca3af;">Producto · Variante</th>
                    <th style="text-align:left;padding:.75rem;font-size:.75rem;text-transform:uppercase;color:#9ca3af;">Dónde está</th>
                    <th style="text-align:right;padding:.75rem;font-size:.75rem;text-transform:uppercase;color:#f59e0b;">En bodega</th>
                    <th style="text-align:right;padding:.75rem;font-size:.75rem;text-transform:uppercase;color:#9ca3af;">Pedidas</th>
                    <th style="text-align:right;padding:.75rem;font-size:.75rem;text-transform:uppercase;color:#10b981;">Libres</th>
                </tr>
            </thead>
            <tbody>
                @forelse($filas as $f)
                    <tr wire:key="inv-{{ $f['key'] }}" style="border-top:1px solid rgba(156,163,175,.1);vertical-align:top;">
                        <td style="padding:.75rem;min-width:220px;">
                            <div style="font-weight:600;">{{ $f['nombre'] }}</div>
                            <div style="font-family:ui-monospace,monospace;font-size:.75rem;color:#9ca3af;">
                                {{ $f['ref'] }} · {{ $f['etiqueta'] }}
                            </div>
                        </td>
                        <td style="padding:.6rem .75rem;">
                            <div style="display:flex;flex-wrap:wrap;gap:.35rem;">
                                @foreach($f['ubicaciones'] as $u)
                                    @php
                                        [$fondo, $color] = $u['saldo'] < 0
                                            ? ['rgba(239,68,68,.12)', '#ef4444']
                                            : ($u['vendible'] ? ['rgba(16,185,129,.15)', '#10b981'] : ['rgba(245,158,11,.15)', '#f59e0b']);
                                    @endphp
                                    <span title="{{ $u['ruta'] }} · {{ $u['categoria'] }}" style="display:inline-flex;gap:.4rem;align-items:center;padding:.2rem .5rem;background:{{ $fondo }};border-radius:.3rem;font-size:.8rem;">
                                        <span style="font-family:ui-monospace,monospace;">{{ $u['codigo'] }}</span>
                                        <span style="color:{{ $color }};font-weight:700;">{{ $u['saldo'] }}</span>
                                    </span>
                                @endforeach
                            </div>
                        </td>
                        <td style="text-align:right;padding:.75rem;font-weight:700;color:#f59e0b;">{{ $f['total'] }}</td>
                        <td title="{{ $f['pedidasDropi'] }} de Dropi sin empacar · {{ $f['pedidasDirectas'] }} de ventas directas sin facturar" style="text-align:right;padding:.75rem;">{{ ($f['pedidasDropi'] + $f['pedidasDirectas']) ?: '—' }}</td>
                        <td style="text-align:right;padding:.75rem;font-weight:700;color:{{ $f['libres'] < 0 ? '#ef4444' : '#10b981' }};">{{ $f['libres'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" style="text-align:center;padding:2rem;color:#9ca3af;">No hay productos con stock ni pedidos que coincidan.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-filament-panels::page>
