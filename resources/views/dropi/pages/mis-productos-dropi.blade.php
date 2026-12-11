<x-filament-panels::page>
    @php
        $cat = $this->catalogo;
        $lista = $this->productos;
        $money = fn ($v) => $v === null ? '—' : '$' . number_format((float) $v, 0, ',', '.');
        $rango = fn ($p) => $p['precio_min'] === null ? '—'
            : ($p['precio_min'] == $p['precio_max'] ? $money($p['precio_min']) : $money($p['precio_min']) . ' – ' . $money($p['precio_max']));
        // Un solo vocabulario en Productos (27-nov-2026): las mismas palabras en
        //   «Buscar producto» y «Vincular productos».
        $chipVinculo = [
            'si' => ['Vinculado', '#059669', 'rgba(5,150,105,.1)'],
            'parcial' => ['Falta en parte', '#d97706', 'rgba(217,119,6,.1)'],
            'no' => ['Sin vincular', '#6b7280', 'rgba(107,114,128,.12)'],
        ];
        $puedeVincular = \App\Modules\Dropi\Filament\Pages\ProductosDeDropi::canAccess();
        $puedeArmarCombo = \App\Auth\Permisos::puede(auth()->user(), 'dropi_productos');
        $fotos = app(\App\Modules\Dropi\Services\FotosDropi::class);
        $urlVincular = fn ($p) => \App\Modules\Dropi\Filament\Pages\ProductosDeDropi::getUrl(['filtro' => 'todos', 'buscar' => $p['nombre']]);
    @endphp

    @include('dropi.partials.catalogo-clientes')

    {{-- Ocultar / mostrar en bloque (10-dic-2026): avance y resultado. --}}
    @php
        $vis = $this->visibilidad;
        $visTrabajando = \App\Modules\Dropi\Jobs\CambiarVisibilidadDropiJob::enCurso();
    @endphp
    @if($vis)
        <div @if($visTrabajando) wire:poll.5s @endif
             style="border:1px solid rgba(148,163,184,.3);border-radius:.75rem;padding:.75rem 1rem;font-size:.875rem;">
            <b>{{ ($vis['accion'] ?? '') === 'ocultar' ? 'Ocultar los sin stock' : 'Mostrar los que ocultó el ERP' }}</b>
            @if($visTrabajando)
                <span style="color:#f59e0b;"> · {{ $vis['hechos'] ?? 0 }} de {{ $vis['total'] ?? 0 }}… va de a pocos para que Dropi no lo frene.</span>
            @elseif(($vis['estado'] ?? null) === 'listo')
                <span style="color:#059669;"> · listo: {{ $vis['cambiados'] ?? 0 }} de {{ $vis['total'] ?? 0 }} {{ ($vis['accion'] ?? '') === 'ocultar' ? 'ocultados' : 'visibles otra vez' }}</span>
                <span style="color:#9ca3af;">· {{ \Illuminate\Support\Carbon::parse($vis['terminado_at'])->timezone('America/Bogota')->format('d/m/Y h:i a') }}</span>
            @else
                <span style="color:#ef4444;"> · se detuvo en {{ $vis['hechos'] ?? 0 }} de {{ $vis['total'] ?? 0 }}. Vuelve a usar el botón: sigue con los que faltan.</span>
            @endif
            @if(! empty($vis['con_stock']))
                <details style="margin-top:.35rem;">
                    <summary style="cursor:pointer;color:#9ca3af;font-size:.8rem;">{{ count($vis['con_stock']) }} no se ocultaron porque ya tenían stock en Dropi</summary>
                    <ul style="margin:.35rem 0 0 1rem;font-size:.8rem;color:#9ca3af;list-style:disc;">
                        @foreach($vis['con_stock'] as $n)<li>{{ $n }}</li>@endforeach
                    </ul>
                </details>
            @endif
            @if(! empty($vis['errores']))
                <details style="margin-top:.35rem;" open>
                    <summary style="cursor:pointer;color:#ef4444;font-size:.8rem;">{{ count($vis['errores']) }} con error</summary>
                    <ul style="margin:.35rem 0 0 1rem;font-size:.8rem;color:#ef4444;list-style:disc;">
                        @foreach($vis['errores'] as $err)<li>{{ $err }}</li>@endforeach
                    </ul>
                </details>
            @endif
        </div>
    @endif

    @if(! $cat['leido_at'])
        <x-filament::section>
            <p style="color:#9ca3af;">
                Todavía no se ha leído el catálogo de Dropi. Ve a
                <a href="{{ \App\Modules\Dropi\Filament\Pages\ProductosDeDropi::getUrl() }}" style="color:#f59e0b;font-weight:600;">Vincular productos</a>
                y usa <b>Actualizar desde Dropi</b>.
            </p>
        </x-filament::section>
    @else
        <div style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:center;justify-content:space-between;">
            <div style="flex:1;min-width:16rem;max-width:30rem;">
                <x-filament::input.wrapper prefix-icon="heroicon-o-magnifying-glass">
                    <x-filament::input type="search" wire:model.live.debounce.400ms="buscar" placeholder="Buscar por nombre, SKU, categoría o variación" />
                </x-filament::input.wrapper>
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:.4rem;">
                @foreach(\App\Modules\Dropi\Filament\Pages\MisProductosDropi::FILTROS as $clave => $titulo)
                    <button type="button" wire:click="$set('filtro', '{{ $clave }}')"
                            style="font-size:.8rem;padding:.35rem .75rem;border-radius:999px;cursor:pointer;
                                   {{ $this->filtro === $clave ? 'background:#f59e0b;color:#fff;border:1px solid #f59e0b;' : 'background:transparent;border:1px solid rgba(148,163,184,.4);' }}">
                        {{ $titulo }}
                    </button>
                @endforeach
            </div>
        </div>
        <div style="font-size:.8rem;color:#9ca3af;">
            {{ count($lista) }} de {{ count($cat['productos']) }} productos · leído de Dropi el
            {{ \Illuminate\Support\Carbon::parse($cat['leido_at'])->timezone('America/Bogota')->locale('es')->isoFormat('D MMM YYYY, h:mm a') }}
        </div>

        @if(empty($lista))
            <x-filament::section><p style="color:#9ca3af;">Nada con ese filtro.</p></x-filament::section>
        @else
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(15rem,1fr));gap:1rem;">
                @foreach(array_slice($lista, 0, $this->mostrar) as $p)
                    <div wire:key="mp-{{ $p['id'] }}" x-data="{ abierto: false }"
                         style="border:1px solid rgba(148,163,184,.25);border-radius:.85rem;overflow:hidden;display:flex;flex-direction:column;">
                        {{-- La foto principal de Dropi (3-dic-2026, FotosDropi). --}}
                        @if($fotoUrl = $fotos->urlDeDropi((int) $p['id']))
                            <img src="{{ $fotoUrl }}" alt="" loading="lazy" onerror="this.remove()"
                                 style="display:block;width:100%;aspect-ratio:1/1;object-fit:contain;background:#fff;border-bottom:1px solid rgba(148,163,184,.25);">
                        @endif
                        <div style="padding:.75rem;display:flex;flex-direction:column;gap:.35rem;flex:1;">
                            <div style="font-weight:600;line-height:1.25;">{{ $p['nombre'] }}</div>
                            @if($p['privado'])
                                <span title="Privado en Dropi: los dropshippers no lo ven en el catálogo"
                                      style="align-self:flex-start;font-size:.75rem;font-weight:700;padding:.1rem .5rem;border-radius:999px;color:#6b7280;background:rgba(107,114,128,.15);">🙈 Oculto en Dropi</span>
                            @endif
                            @if($p['consignacion'] ?? false)
                                <span title="Su stock en Dropi lo pone Ara a mano: no se empaca sin la OC recibida"
                                      style="align-self:flex-start;font-size:.75rem;font-weight:700;padding:.1rem .5rem;border-radius:999px;color:#0e7490;background:rgba(14,116,144,.12);">🚚 Por consignación</span>
                            @endif
                            <div style="font-size:.72rem;color:#9ca3af;">
                                ID {{ $p['id'] }}@if($p['sku']) · SKU {{ $p['sku'] }}@endif · {{ $p['tipo'] }}
                                @if($p['categorias']) · {{ implode(', ', $p['categorias']) }}@endif
                            </div>
                            <div style="display:flex;justify-content:space-between;align-items:baseline;margin-top:.15rem;">
                                <span style="font-weight:700;">{{ $rango($p) }}</span>
                                <span style="font-size:.8rem;{{ $p['stock'] > 0 ? '' : 'color:#dc2626;font-weight:600;' }}">Stock {{ $p['stock'] }}</span>
                            </div>
                            {{-- Saldo en consignación (audio de Ara, 11-dic-2026): lo de la bodega y lo de la distribuidora, por separado. --}}
                            @php $cons = \App\Modules\Dropi\Filament\Pages\MisProductosDropi::consignacionDe($p, $this->saldosConsignacion); @endphp
                            @if($cons)
                                <div style="font-size:.78rem;color:#0e7490;" title="En Dropi está la suma: lo de la bodega y lo que tiene la distribuidora">
                                    🏠 En bodega {{ $cons['bodega'] }} · 🚚 en consignación {{ $cons['consignacion'] }}
                                </div>
                            @endif
                            <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:.4rem;">
                                @php
                                    [$tx, $co, $bg] = $chipVinculo[$p['vinculo']];
                                    $faltan = collect($p['variaciones'])->where('vinculado', false)->count();
                                @endphp
                                <span style="font-size:.8rem;font-weight:700;padding:.15rem .55rem;border-radius:999px;white-space:nowrap;color:{{ $co }};background:{{ $bg }};">{{ $p['vinculo'] === 'parcial' ? $tx.' ('.$faltan.' de '.count($p['variaciones']).')' : $tx }}</span>
                                {{-- Se abre en la ventana al lado (script de AdminPanelProvider); sin JS, en otra pestaña. --}}
                                <a href="{{ \App\Modules\Dropi\Filament\Pages\MisProductosDropi::urlEditarEnDropi($p['id']) }}"
                                   target="_blank" rel="noopener"
                                   title="Abre este producto en Dropi para editarlo"
                                   style="font-size:.78rem;font-weight:600;color:#ea580c;border:1px solid #f97316;border-radius:.5rem;padding:.2rem .6rem;white-space:nowrap;text-decoration:none;">
                                    Editar en Dropi ↗
                                </a>
                            </div>
                            {{-- Ocultar o mostrar en el catálogo de Dropi (10-dic-2026, reunión del 9-dic punto 4). --}}
                            @if($puedeArmarCombo)
                                <button type="button" wire:click="mountAction('cambiarVisibilidad', { producto: {{ (int) $p['id'] }} })"
                                        title="{{ $p['privado'] ? 'Que los dropshippers lo vuelvan a ver en el catálogo' : 'Que los dropshippers no lo vean en el catálogo; no se borra' }}"
                                        style="min-height:36px;font-size:.85rem;font-weight:700;color:#4b5563;border:1px solid rgba(107,114,128,.5);border-radius:.5rem;padding:.3rem .7rem;text-align:center;background:none;cursor:pointer;">
                                    {{ $p['privado'] ? '👁 Mostrar en Dropi' : '🙈 Ocultar en Dropi' }}
                                </button>
                                {{-- Por consignación (reunión 9-dic, punto 5): solo si está vinculado al ERP. --}}
                                @if($p['vinculo'] !== 'no')
                                    <button type="button" wire:click="mountAction('marcarConsignacion', { producto: {{ (int) $p['id'] }} })"
                                            title="{{ ($p['consignacion'] ?? false) ? 'Volver a producto normal' : 'La distribuidora lo despacha según lo que pidan; su stock en Dropi lo pones a mano' }}"
                                            style="min-height:36px;font-size:.85rem;font-weight:700;color:#0e7490;border:1px solid rgba(14,116,144,.5);border-radius:.5rem;padding:.3rem .7rem;text-align:center;background:none;cursor:pointer;">
                                        {{ ($p['consignacion'] ?? false) ? '🚚 Quitar «por consignación»' : '🚚 Marcar por consignación' }}
                                    </button>
                                    {{-- Subir stock en consignación desde el ERP (11-dic-2026): así queda anotado cuánto es de la distribuidora. --}}
                                    <a href="{{ route('app.dropi.carga-productos.consignacion', (int) $p['id']) }}"
                                       title="Sube a Dropi unidades que tiene la distribuidora: quedan anotadas como saldo en consignación"
                                       style="min-height:36px;font-size:.85rem;font-weight:700;color:#0e7490;border:1px solid rgba(14,116,144,.5);border-radius:.5rem;padding:.3rem .7rem;text-align:center;text-decoration:none;">
                                        ⬆ Subir stock en consignación
                                    </a>
                                    @if($p['consignacion'] ?? false)
                                        <button type="button" wire:click="mountAction('saldoConsignacion', { producto: {{ (int) $p['id'] }} })"
                                                title="Cuántas unidades tiene la distribuidora hoy (lo que ya estaba en Dropi o para corregirlo)"
                                                style="min-height:36px;font-size:.85rem;font-weight:700;color:#0e7490;border:1px solid rgba(14,116,144,.5);border-radius:.5rem;padding:.3rem .7rem;text-align:center;background:none;cursor:pointer;">
                                            ✏ Saldo en consignación
                                        </button>
                                    @endif
                                @endif
                            @endif
                            {{-- La etiqueta lleva el código del ERP vinculado: es lo que reconoce la pistola de empaque. --}}
                            @php $erpId = $p['vinculo'] !== 'no' ? \App\Modules\Dropi\Filament\Pages\MisProductosDropi::productoErp($p) : null; @endphp
                            {{-- Las etiquetas, con el mismo botón en todas las tarjetas (27-nov-2026). --}}
                            @if($erpId)
                                {{-- Escoger cuáles y cuántas, como en la ficha de /app (25-nov-2026). --}}
                                <button type="button" wire:click="mountAction('imprimirEtiquetas', { producto: {{ $erpId }} })"
                                        title="Escoge cuáles etiquetas y cuántas de cada una"
                                        style="min-height:40px;font-size:.9rem;font-weight:700;color:#2563eb;border:1px solid #3b82f6;border-radius:.5rem;padding:.35rem .7rem;text-align:center;background:none;cursor:pointer;">
                                    🏷️ Imprimir etiquetas
                                </button>
                            @elseif($p['vinculo'] !== 'no')
                                {{-- Vinculado a varios productos del ERP: las de cada variación vinculada. --}}
                                <a href="{{ route('catalogo.etiquetas.dropi', $p['id']) }}" target="_blank" rel="noopener"
                                   title="Las etiquetas de cada variación vinculada al ERP"
                                   style="min-height:40px;font-size:.9rem;font-weight:700;color:#2563eb;border:1px solid #3b82f6;border-radius:.5rem;padding:.35rem .7rem;text-align:center;text-decoration:none;">
                                    🏷️ Imprimir etiquetas
                                </a>
                            @endif
                            @if($p['vinculo'] === 'parcial')
                                <span style="font-size:.85rem;color:#b45309;">Solo salen las variaciones vinculadas al ERP.@if($puedeVincular) <a href="{{ $urlVincular($p) }}" style="font-weight:700;text-decoration:underline;">Vincular las que faltan →</a>@endif</span>
                            @elseif($p['vinculo'] === 'no')
                                <span style="font-size:.85rem;opacity:.85;">
                                    Para imprimir su etiqueta hay que vincularlo con el ERP.
                                    @if($puedeVincular)
                                        <a href="{{ $urlVincular($p) }}" style="color:#d97706;font-weight:700;">Vincular →</a>
                                    @else
                                        Pídele a la oficina que lo vincule.
                                    @endif
                                </span>
                            @endif
                            {{-- Combos armados con piezas del ERP (5-dic-2026): lo que lleva y el botón para armarlo. --}}
                            @php
                                $piezasCombo = collect($p['variaciones'])->pluck('combo')->filter()->first();
                                $pareceCombo = $piezasCombo || preg_match('/\bcombo\b|\bkit\b|\bset\b|\+/iu', $p['nombre']);
                            @endphp
                            @if($piezasCombo)
                                <span style="font-size:.8rem;color:#7c3aed;">🧩 Combo: {{ collect($piezasCombo)->map(fn ($r) => $r['cantidad'] . '× ' . $r['nombre'])->implode(' + ') }}</span>
                            @endif
                            @if($pareceCombo && $puedeArmarCombo)
                                <button type="button" wire:click="mountAction('armarCombo', { producto: {{ (int) $p['id'] }} })"
                                        title="Qué piezas del ERP lleva este combo"
                                        style="min-height:36px;font-size:.85rem;font-weight:700;color:#7c3aed;border:1px solid #8b5cf6;border-radius:.5rem;padding:.3rem .7rem;text-align:center;background:none;cursor:pointer;">
                                    🧩 {{ $piezasCombo ? 'Cambiar piezas del combo' : 'Armar combo con piezas' }}
                                </button>
                            @endif
                            @if(count($p['variaciones']) > 1 || $p['variaciones'][0]['variacion'])
                                <button type="button" x-on:click="abierto = ! abierto"
                                        style="margin-top:auto;font-size:.78rem;color:#f59e0b;text-align:left;background:none;border:none;cursor:pointer;padding:0;">
                                    <span x-text="abierto ? 'Ocultar variaciones' : 'Ver {{ count($p['variaciones']) }} variación(es)'"></span>
                                </button>
                                <div x-show="abierto" x-cloak style="font-size:.78rem;border-top:1px solid rgba(148,163,184,.2);padding-top:.4rem;">
                                    @foreach($p['variaciones'] as $v)
                                        <div style="display:flex;justify-content:space-between;gap:.5rem;padding:.15rem 0;">
                                            <span>
                                                {{ $v['variacion'] ?? '—' }}
                                                @if($v['combo'] ?? [])
                                                    <span style="color:#7c3aed;" title="{{ collect($v['combo'])->map(fn ($r) => $r['cantidad'] . '× ' . $r['nombre'])->implode(' + ') }}">🧩 combo</span>
                                                @else
                                                    <span style="color:{{ $v['vinculado'] ? '#059669' : '#9ca3af' }};" title="{{ $v['erp'] ?? 'Sin vincular al ERP' }}">{{ $v['vinculado'] ? '● ERP' : '○' }}</span>
                                                @endif
                                            </span>
                                            <span style="white-space:nowrap;">{{ $money($v['precio']) }} · {{ $v['stock'] }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
            @if(count($lista) > $this->mostrar)
                <div style="text-align:center;">
                    <x-filament::button color="gray" wire:click="verMas">Ver más ({{ count($lista) - $this->mostrar }} restantes)</x-filament::button>
                </div>
            @endif
        @endif
    @endif
</x-filament-panels::page>
