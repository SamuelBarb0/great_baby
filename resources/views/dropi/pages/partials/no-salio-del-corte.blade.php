{{-- «Lo que no salió del corte» (bodega, 1-dic-2026): los pedidos del corte que no
     se empacaron, con el porqué, para no buscarlos uno por uno. Se imprime o se
     baja en Excel para pasárselo a Aracely. --}}
@php
    $tonos = [
        'rojo' => ['#fca5a5', 'rgba(239,68,68,.12)'], 'ambar' => ['#fcd34d', 'rgba(245,158,11,.12)'],
        'azul' => ['#93c5fd', 'rgba(59,130,246,.12)'], 'gris' => ['#cbd5e1', 'rgba(148,163,184,.12)'],
    ];
    $tonoDe = fn (string $motivo) => $ns['filas']->firstWhere('motivo', $motivo)['tono'] ?? 'gris';
    $todos = $ns['corteId'] === \App\Modules\Dropi\Support\NoSalioDelCorte::TODOS;
    $productos = $ns['productos'] ?? [];
    $imprimibles = $ns['filas']->where('imprimible', true)->pluck('id')->values()->all();
    $campo = 'min-height:44px;padding:.4rem .7rem;font-size:1rem;border-radius:.5rem;border:1px solid rgba(148,163,184,.45);background:transparent;color:inherit;';
@endphp
{{-- Las casillas viven en el navegador (Alpine): marcar no recarga la página. Se
     reinician al cambiar de corte o de producto (wire:key). --}}
<div style="display:grid;gap:1rem;" wire:key="ns-{{ $ns['corteId'] }}-{{ $ns['producto'] ?? 'todo' }}"
     x-data="{ sel: [], todos: @js($imprimibles),
               get todasMarcadas() { return this.todos.length > 0 && this.sel.length === this.todos.length },
               alternarTodas() { this.sel = this.todasMarcadas ? [] : [...this.todos] } }">
    <div style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:end;justify-content:space-between;">
        <div style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:end;">
            <div>
                <label for="corte-no-salio" style="display:block;font-size:.8rem;opacity:.75;margin-bottom:.25rem;">Corte</label>
                <select id="corte-no-salio" wire:change="escogerCorteNoSalio($event.target.value)" style="{{ $campo }}min-width:18rem;">
                    <option value="{{ \App\Modules\Dropi\Support\NoSalioDelCorte::TODOS }}" @selected($todos) style="color:#111827;">Todos los cortes — lo pendiente</option>
                    @foreach ($ns['cortes'] as $c)
                        <option value="{{ $c['id'] }}" @selected($c['id'] === $ns['corteId']) style="color:#111827;">
                            {{ $c['etiqueta'] }} — {{ $c['faltan'] === 0 ? 'salió todo' : "no salieron {$c['faltan']}" }}
                        </option>
                    @endforeach
                </select>
            </div>
            @if ($productos)
                <div>
                    <label for="producto-no-salio" style="display:block;font-size:.8rem;opacity:.75;margin-bottom:.25rem;">Producto</label>
                    <select id="producto-no-salio" wire:change="filtrarProductoNoSalio($event.target.value)" style="{{ $campo }}min-width:18rem;max-width:32rem;">
                        <option value="" style="color:#111827;">Todos los productos</option>
                        @foreach ($productos as $llave => $etiqueta)
                            <option value="{{ $llave }}" @selected($llave === ($ns['producto'] ?? null)) style="color:#111827;">{{ $etiqueta }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
        </div>
        @if ($imprimibles)
            {{-- 3-dic-2026: las guías escogidas en un solo PDF, un solo «aceptar». --}}
            <a :href="sel.length ? @js(route('dropi.guias.varias')) + '?ids=' + sel.join(',') : null" target="_blank"
               :aria-disabled="sel.length === 0" @click="if (! sel.length) $event.preventDefault()"
               :style="sel.length ? 'opacity:1;cursor:pointer' : 'opacity:.45;cursor:not-allowed'"
               style="display:inline-flex;align-items:center;gap:.4rem;min-height:44px;padding:0 1rem;border-radius:.5rem;background:#d97706;color:#111827;font-weight:800;text-decoration:none;">
                🖨 <span x-text="sel.length ? `Imprimir ${sel.length} ${sel.length === 1 ? 'guía' : 'guías'} en un PDF` : 'Marca las guías para imprimirlas juntas'"></span>
            </a>
        @endif
        {{-- También con todos los cortes, y con el filtro de producto puesto (17-dic-2026). --}}
        @if ($ns['corteId'] !== null && $ns['filas']->isNotEmpty())
            @php $archivo = array_filter(['corte' => $ns['corteId'], 'producto' => $ns['producto'] ?? null], fn ($v) => $v !== null); @endphp
            <div style="display:flex;gap:.5rem;">
                <x-filament::button tag="a" color="gray" icon="heroicon-o-printer" target="_blank"
                    :href="route('dropi.no-salio.pdf', $archivo)">Imprimir / PDF</x-filament::button>
                <x-filament::button tag="a" color="gray" icon="heroicon-o-table-cells"
                    :href="route('dropi.no-salio.excel', $archivo)">Excel</x-filament::button>
            </div>
        @endif
    </div>

    @if ($ns['corteId'] === null)
        <p style="opacity:.8;">Todavía no hay cortes.</p>
    @elseif ($todos && $ns['filas']->isEmpty())
        <div style="padding:1rem;border-radius:.75rem;background:rgba(22,163,74,.1);border:1px solid rgba(22,163,74,.4);color:#86efac;font-weight:700;font-size:1.05rem;">
            ✔ No queda nada pendiente de ningún corte.
        </div>
    @elseif ($ns['filas']->isEmpty())
        <div style="padding:1rem;border-radius:.75rem;background:rgba(22,163,74,.1);border:1px solid rgba(22,163,74,.4);color:#86efac;font-weight:700;font-size:1.05rem;">
            ✔ De {{ $ns['corte']?->etiqueta() }} salió todo.
        </div>
    @else
        <div style="display:flex;flex-wrap:wrap;gap:.6rem;">
            <div style="padding:.6rem .9rem;border-radius:.6rem;border:1px solid rgba(148,163,184,.35);">
                <div style="font-size:.75rem;opacity:.75;">No salieron</div>
                <div style="font-size:1.4rem;font-weight:800;">{{ $ns['filas']->count() }}</div>
            </div>
            @foreach ($ns['resumen'] as $motivo => $n)
                @php [$fg, $bg] = $tonos[$tonoDe($motivo)]; @endphp
                <div style="padding:.6rem .9rem;border-radius:.6rem;background:{{ $bg }};">
                    <div style="font-size:.75rem;color:{{ $fg }};">{{ $motivo }}</div>
                    <div style="font-size:1.4rem;font-weight:800;color:{{ $fg }};">{{ $n }}</div>
                </div>
            @endforeach
        </div>

        <div style="overflow-x:auto;border:1px solid rgba(148,163,184,.3);border-radius:.75rem;">
            <table style="width:100%;border-collapse:collapse;font-size:.95rem;">
                <thead style="background:rgba(148,163,184,.12);">
                    <tr>
                        @if ($imprimibles)
                            <th style="padding:.6rem;width:2.5rem;">
                                <input type="checkbox" aria-label="Marcar todas las guías" :checked="todasMarcadas" @change="alternarTodas()"
                                       style="width:22px;height:22px;cursor:pointer;">
                            </th>
                        @endif
                        <th style="text-align:left;padding:.6rem;">Guía</th>
                        @if ($todos)<th style="text-align:left;padding:.6rem;">Corte</th>@endif
                        <th style="text-align:left;padding:.6rem;">Orden</th>
                        <th style="text-align:left;padding:.6rem;">Transportadora</th>
                        <th style="text-align:left;padding:.6rem;">Cliente</th>
                        <th style="text-align:left;padding:.6rem;">Productos</th>
                        <th style="text-align:left;padding:.6rem;">Por qué no salió</th>
                        <th style="padding:.6rem;"></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($ns['filas'] as $f)
                        @php [$fg, $bg] = $tonos[$f['tono']]; @endphp
                        <tr wire:key="ns-{{ $f['id'] }}" style="border-top:1px solid rgba(148,163,184,.2);">
                            @if ($imprimibles)
                                <td style="padding:.55rem .6rem;text-align:center;">
                                    @if ($f['imprimible'] ?? false)
                                        <input type="checkbox" value="{{ $f['id'] }}" x-model.number="sel" aria-label="Marcar la guía {{ $f['guia'] }}"
                                               style="width:22px;height:22px;cursor:pointer;">
                                    @endif
                                </td>
                            @endif
                            <td style="padding:.55rem .6rem;font-family:ui-monospace,monospace;font-weight:700;">{{ $f['guia'] ?? '—' }}</td>
                            @if ($todos)<td style="padding:.55rem .6rem;font-size:.85rem;">{{ $f['corte'] ?? '—' }}</td>@endif
                            <td style="padding:.55rem .6rem;font-family:ui-monospace,monospace;">{{ $f['orden'] }}</td>
                            <td style="padding:.55rem .6rem;">{{ ($f['transportadora'] ?? '') !== '' ? $f['transportadora'] : '—' }}</td>
                            <td style="padding:.55rem .6rem;">{{ $f['cliente'] }}<div style="font-size:.8rem;opacity:.7;">{{ $f['ciudad'] }}</div></td>
                            {{-- Un producto por renglón y el total (2-dic-2026: dos zapatos en un solo texto se leían como uno). --}}
                            <td style="padding:.55rem .6rem;">
                                @if (count($f['items']) > 1)
                                    <div style="font-size:.78rem;font-weight:700;opacity:.75;margin-bottom:.15rem;">{{ count($f['items']) }} productos · {{ $f['unidades'] }} unidades</div>
                                @endif
                                @foreach ($f['items'] as $i)
                                    <div style="display:flex;gap:.45rem;align-items:baseline;{{ $loop->first ? '' : 'margin-top:.2rem;padding-top:.2rem;border-top:1px dashed rgba(148,163,184,.3);' }}">
                                        <span style="font-weight:800;white-space:nowrap;">×{{ $i['cantidad'] }}</span>
                                        <span>{{ $i['nombre'] }}@if ($i['variacion'] !== '') <b>· {{ $i['variacion'] }}</b>@endif
                                            @if ($i['en_dropi'] ?? null)<span style="display:block;font-size:.8rem;opacity:.75;">En Dropi: {{ $i['en_dropi'] }}</span>@endif</span>
                                    </div>
                                @endforeach
                            </td>
                            <td style="padding:.55rem .6rem;">
                                <span style="display:inline-block;padding:.2rem .55rem;border-radius:.4rem;background:{{ $bg }};color:{{ $fg }};font-weight:700;">{{ $f['motivo'] }}</span>
                                @if ($f['dropi_dice'] ?? null)<div style="font-size:.8rem;margin-top:.25rem;">Dropi dice: «{{ $f['dropi_dice'] }}»</div>@endif
                                @if ($f['estado_dropi'])<div style="font-size:.8rem;opacity:.7;margin-top:.2rem;">En Dropi: {{ $f['estado_dropi'] }}</div>@endif
                            </td>
                            <td style="padding:.55rem .6rem;text-align:right;white-space:nowrap;">
                                <div style="display:inline-flex;gap:.4rem;align-items:center;">
                                @if (isset($this) && method_exists($this, 'verPedidoAction')){{ ($this->verPedidoAction)(['pedido' => $f['id']]) }}@endif
                                @if ($f['accion'] === 'empacar')
                                    <button type="button" wire:click="empacarDesdeInforme({{ $f['id'] }})"
                                            style="min-height:40px;padding:.35rem .8rem;border-radius:.5rem;border:none;background:#d97706;color:#111827;font-weight:800;cursor:pointer;">Empacar →</button>
                                @elseif ($f['accion'] === 'vincular')
                                    <a href="{{ \App\Modules\Dropi\Filament\Pages\ProductosDeDropi::getUrl() }}" target="_blank"
                                       style="display:inline-block;min-height:40px;line-height:40px;padding:0 .8rem;border-radius:.5rem;background:#dc2626;color:#fff;font-weight:800;text-decoration:none;">Vincular →</a>
                                @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
