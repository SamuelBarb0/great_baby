{{-- Panel «🖨 Guías» de la pestaña Empaque (4-dic-2026): las guías pendientes de un
     producto y color, de todos los cortes, juntas en un PDF. Mismo listado y mismo
     PDF que «Lo que no salió del corte»; aquí, sin salir de donde se empaca. Las
     casillas viven en Alpine y arrancan todas marcadas; al escoger un producto la
     pistola vuelve al escáner. --}}
@php
    $gp = $this->guiasPorProducto();
    $ids = $gp['filas']->pluck('id')->values()->all();
@endphp
<div wire:key="gp-{{ $gp['producto'] ?? 'nada' }}"
     x-data="{ sel: @js($ids), todos: @js($ids),
               get todasMarcadas() { return this.todos.length > 0 && this.sel.length === this.todos.length },
               alternarTodas() { this.sel = this.todasMarcadas ? [] : [...this.todos] } }"
     style="display:flex;flex-direction:column;gap:.75rem;">
    @if (! $gp['productos'])
        <p style="opacity:.8;margin:0;">No hay pedidos pendientes con guía por imprimir.</p>
    @else
        <div>
            <label for="producto-guias" style="display:block;font-size:.8rem;opacity:.75;margin-bottom:.25rem;">Producto y color</label>
            <select id="producto-guias"
                    wire:change="filtrarProductoGuias($event.target.value)"
                    x-on:change="$nextTick(() => document.getElementById('scan-input')?.focus())"
                    style="width:100%;min-height:44px;padding:.4rem .6rem;font-size:.95rem;border-radius:.5rem;border:1px solid rgba(148,163,184,.45);background:transparent;color:inherit;">
                <option value="" style="color:#111827;">Escoge un producto…</option>
                @foreach ($gp['productos'] as $llave => $etiqueta)
                    <option value="{{ $llave }}" @selected($llave === $gp['producto']) style="color:#111827;">{{ $etiqueta }}</option>
                @endforeach
            </select>
        </div>

        @if ($gp['producto'] !== null)
            @if ($ids)
                <a :href="sel.length ? @js(route('dropi.guias.varias')) + '?ids=' + sel.join(',') : null" target="_blank" rel="noopener"
                   :aria-disabled="sel.length === 0" @click="if (! sel.length) $event.preventDefault()"
                   onmousedown="event.preventDefault()"
                   :style="sel.length ? 'background:#d97706;color:#111827;cursor:pointer;' : 'background:rgba(148,163,184,.2);color:inherit;opacity:.7;cursor:not-allowed;'"
                   style="display:block;text-align:center;min-height:44px;line-height:44px;border-radius:.5rem;font-weight:800;text-decoration:none;">
                    🖨 <span x-text="sel.length ? `Imprimir ${sel.length} ${sel.length === 1 ? 'guía' : 'guías'} en un PDF` : 'Marca las guías para imprimirlas'"></span>
                </a>
                <label style="display:flex;align-items:center;gap:.5rem;font-size:.85rem;">
                    <input type="checkbox" :checked="todasMarcadas" @change="alternarTodas()" onmousedown="event.preventDefault()" style="width:1.1rem;height:1.1rem;">
                    Todas ({{ count($ids) }})
                </label>
                <div style="max-height:22rem;overflow-y:auto;display:flex;flex-direction:column;gap:.25rem;">
                    @foreach ($gp['filas'] as $f)
                        <label wire:key="gp-f-{{ $f['id'] }}" style="display:flex;align-items:flex-start;gap:.5rem;padding:.4rem .5rem;border-radius:.4rem;background:rgba(148,163,184,.08);font-size:.85rem;">
                            <input type="checkbox" value="{{ $f['id'] }}" x-model.number="sel" onmousedown="event.preventDefault()"
                                   aria-label="Marcar la guía {{ $f['guia'] }}" style="width:1.1rem;height:1.1rem;margin-top:.15rem;">
                            <span style="min-width:0;">
                                <span style="font-family:ui-monospace,monospace;font-weight:700;">{{ $f['guia'] }}</span>
                                <span style="display:block;opacity:.75;">{{ $f['transportadora'] ?: '—' }} · {{ $f['ciudad'] ?: '—' }}@if ($f['corte']) · {{ $f['corte'] }}@endif</span>
                            </span>
                        </label>
                    @endforeach
                </div>
            @else
                <p style="opacity:.8;margin:0;">Ninguno de sus pedidos tiene el sticker de la guía todavía.</p>
            @endif
            @if ($gp['sin_sticker'] > 0)
                <p style="font-size:.8rem;opacity:.75;margin:0;">{{ $gp['sin_sticker'] }} {{ $gp['sin_sticker'] === 1 ? 'pedido' : 'pedidos' }} de este producto sin sticker todavía: no salen en el PDF.</p>
            @endif
            <p style="font-size:.75rem;opacity:.6;margin:0;">Imprimir aquí no las saca de la cola ni las marca impresas.</p>
        @endif
    @endif
</div>
