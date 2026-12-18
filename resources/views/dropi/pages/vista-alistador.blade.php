<x-filament-panels::page>
    @php
        $corte = $this->corte;
        $cortes = $this->cortes;
        $reportes = $corte ? $this->reportes : collect();
        $cifras = $this->cifras;
        $recoleccion = $this->recoleccion;
        $empaque = $this->empaque;
        $ubicacionesEmpaque = $modo === 'empaque' ? app(\App\Modules\Dropi\Support\RecoleccionDelCorte::class)->ubicacionPorItem($empaque) : [];
        $progreso = $cifras['total'] > 0 ? round(($cifras['empacados'] / $cifras['total']) * 100) : 0;
    @endphp

    {{-- El corte que generó Aracely: la misma hoja que la encargada tiene en la mano (25-nov-2026). --}}
    <x-filament::section>
        @if($corte)
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem;">
                <div>
                    <div style="font-size:.7rem;text-transform:uppercase;letter-spacing:.1em;color:#9ca3af;">Corte</div>
                    <div style="font-size:1.75rem;font-weight:700;margin-top:.25rem;">{{ $corte->etiqueta() }}</div>
                    @if($cortes->count() > 1)
                        <div style="display:flex;flex-wrap:wrap;gap:.4rem;margin-top:.5rem;">
                            @foreach($cortes as $c)
                                <button type="button" wire:click="escogerCorte({{ $c->id }})"
                                        style="padding:.3rem .7rem;border-radius:9999px;font-size:.8rem;font-weight:600;cursor:pointer;border:1px solid {{ $c->id === $corte->id ? '#f59e0b' : 'rgba(156,163,175,.4)' }};background:{{ $c->id === $corte->id ? 'rgba(245,158,11,.15)' : 'transparent' }};">
                                    {{ $c->etiqueta() }}
                                </button>
                            @endforeach
                        </div>
                    @endif
                </div>
                <div class="alistador-cifras" style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:1rem;text-align:center;">
                    <div style="padding:.75rem 1rem;border-radius:.75rem;background:rgba(245,158,11,.1);border:1px solid rgba(245,158,11,.3);">
                        <div style="font-size:1.5rem;font-weight:700;">{{ $cifras['total'] }}</div>
                        <div style="font-size:.7rem;color:#9ca3af;margin-top:.25rem;text-transform:uppercase;">Guías</div>
                    </div>
                    <div style="padding:.75rem 1rem;border-radius:.75rem;background:rgba(239,68,68,.1);border:1px solid rgba(239,68,68,.3);">
                        <div style="font-size:1.5rem;font-weight:700;color:#f87171;">{{ $cifras['por_empacar'] }}</div>
                        <div style="font-size:.7rem;color:#9ca3af;margin-top:.25rem;text-transform:uppercase;">Por empacar</div>
                    </div>
                    <div style="padding:.75rem 1rem;border-radius:.75rem;background:rgba(34,197,94,.1);border:1px solid rgba(34,197,94,.3);">
                        <div style="font-size:1.5rem;font-weight:700;color:#4ade80;">{{ $cifras['empacados'] }}</div>
                        <div style="font-size:.7rem;color:#9ca3af;margin-top:.25rem;text-transform:uppercase;">Empacados</div>
                    </div>
                </div>
            </div>
            <div style="margin-top:1rem;">
                <div style="display:flex;justify-content:space-between;font-size:.75rem;color:#9ca3af;margin-bottom:.25rem;">
                    <span>Progreso del corte</span>
                    <span style="font-weight:700;">{{ $progreso }}%</span>
                </div>
                <div style="height:.5rem;border-radius:9999px;background:rgba(156,163,175,.2);overflow:hidden;">
                    <div style="height:100%;background:linear-gradient(90deg,#f59e0b,#ea580c);width:{{ $progreso }}%;transition:width .5s ease;"></div>
                </div>
            </div>
        @else
            {{-- Aquí se trabaja DESPUÉS de Aracely: sin guías impresas no hay nada que recoger. --}}
            {{-- Se mira sola cada 15 s (27-nov-2026): apenas la oficina genera el corte, aparece. --}}
            <div wire:poll.15s style="text-align:center;padding:2.5rem 1rem;">
                <div style="font-size:2.5rem;">🖨</div>
                <div style="font-size:1.25rem;font-weight:700;margin-top:.5rem;">Todavía no hay guías impresas</div>
                <div style="opacity:.85;margin-top:.5rem;font-size:1rem;">Esperando a que la oficina genere el corte. Esta pantalla se actualiza sola.</div>
                @if(auth()->user()?->esAracely())
                    <div style="opacity:.75;margin-top:.5rem;font-size:.9rem;">En Pedidos Dropi, «Generar corte de hoy». Cuando salga el reporte, el corte aparece aquí.</div>
                @endif
            </div>
        @endif
    </x-filament::section>

    {{-- Celular: las cifras del corte en una columna y las acciones del pedido a lo ancho. --}}
    <style>
        @media (max-width: 480px) {
            /* Las tres cifras siguen en fila, más compactas: apiladas empujaban la lista fuera de la pantalla. */
            .alistador-cifras { gap: .5rem !important; width: 100%; }
            .alistador-cifras > div { padding: .5rem .25rem !important; }
            .alistador-acciones { width: 100%; flex-direction: row !important; justify-content: space-between; align-items: center !important; }
            .alistador-acciones > div:first-child { text-align: left !important; }
            .alistador-sufijo { display: none; }
            /* El botón del PDF baja debajo del texto en vez de apretarlo contra una columna. */
            .alistador-seccion .fi-section-header { flex-wrap: wrap; }
            .alistador-seccion .fi-section-header-after-ctn { width: 100%; }
        }
        /* Lo ya recogido se apaga, pero el chulito queda vivo para que se lea de lejos. */
        .alistador-hecha td:not(.alistador-chulito), .alistador-hecha > div > div:not(.alistador-chulito), .alistador-hecha > div > span { opacity: .55; }
        .alistador-hecha > div:last-child { opacity: .55; }
    </style>

    @if($corte)
    {{-- Selector de modo con tabs --}}
    <x-filament::tabs style="margin-top:1.5rem;">
        <x-filament::tabs.item :active="$modo === 'recoleccion'" wire:click="cambiarModo('recoleccion')" icon="heroicon-o-clipboard-document-list">
            1 · Recoger productos · {{ count($recoleccion) }}
        </x-filament::tabs.item>
        <x-filament::tabs.item :active="$modo === 'empaque'" wire:click="cambiarModo('empaque')" icon="heroicon-o-cube">
            2 · Empacar pedidos · {{ $empaque->count() }}
        </x-filament::tabs.item>
    </x-filament::tabs>

    {{-- MODO RECOLECCIÓN --}}
    @if($modo === 'recoleccion')
        <x-filament::section class="alistador-seccion" style="margin-top:1rem;">
            <x-slot name="heading">Recoger productos</x-slot>
            <x-slot name="description">Toca cada producto cuando ya lo tengas en la canasta: queda marcado para todas las tablets.</x-slot>
            {{-- Sólo la hoja, sin stickers: en el puesto del alistador la impresora es
                 de etiquetas y el reporte trae los stickers detrás (25-nov-2026). Y los
                 reportes del corte: la hoja de alistamiento abre cada PDF. --}}
            <x-slot name="afterHeader">
                <div style="display:flex;flex-wrap:wrap;gap:.4rem;">
                    <x-filament::button tag="a" :href="route('dropi.recoleccion.pdf', [$corte, 'orden' => $this->ordenRecoleccion])" target="_blank" icon="heroicon-o-clipboard-document-list">
                        Imprimir hoja de recogida
                    </x-filament::button>
                    @foreach($reportes->filter(fn ($r) => ! empty($r->partes)) as $r)
                        <x-filament::button tag="a" :href="route('dropi.guias.parte', [$r, 1])" target="_blank" icon="heroicon-o-printer" color="gray">
                            Guías y stickers ({{ $r->created_at->timezone('America/Bogota')->format('g:i a') }})
                        </x-filament::button>
                    @endforeach
                </div>
            </x-slot>

            @if(count($recoleccion) === 0)
                <div style="text-align:center;padding:2rem;color:#9ca3af;">Todo lo de este corte ya se empacó.</div>
            @else
                @php
                    $recogidas = collect($recoleccion)->where('marcada', true)->count();
                    $pctRecogido = round($recogidas / count($recoleccion) * 100);
                @endphp
                {{-- Progreso del «chulito», lo primero que se ve (27-nov-2026): cuánto falta por recoger. --}}
                <div style="margin-bottom:1rem;">
                    <div style="display:flex;justify-content:space-between;align-items:baseline;margin-bottom:.35rem;">
                        <span style="font-size:1.25rem;"><strong>{{ $recogidas }}</strong> de {{ count($recoleccion) }} referencias recogidas</span>
                        <span style="font-weight:800;font-size:1.25rem;">{{ $pctRecogido }}%</span>
                    </div>
                    <div style="height:.75rem;border-radius:9999px;background:rgba(156,163,175,.2);overflow:hidden;">
                        <div style="height:100%;background:#22c55e;width:{{ $pctRecogido }}%;transition:width .3s ease;"></div>
                    </div>
                </div>
                @if($recogidas === count($recoleccion))
                    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:.75rem;padding:1rem 1.25rem;margin-bottom:1rem;border-radius:.75rem;background:rgba(34,197,94,.12);border:1px solid rgba(34,197,94,.45);">
                        <span style="font-size:1.1rem;font-weight:700;color:#16a34a;">✔ Todo recogido</span>
                        <x-filament::button size="lg" color="success" icon="heroicon-o-arrow-right" icon-position="after" wire:click="cambiarModo('empaque')">
                            Pasar a Empacar pedidos
                        </x-filament::button>
                    </div>
                @endif
                {{-- El orden de la lista: por cantidad (de serie) o por el recorrido (26-nov-2026). --}}
                <div style="display:flex;gap:.5rem;align-items:center;margin-bottom:.75rem;font-size:.85rem;">
                    <span style="color:#9ca3af;">Ordenar:</span>
                    @foreach([\App\Modules\Dropi\Support\RecoleccionDelCorte::POR_CANTIDAD => 'Más unidades primero', \App\Modules\Dropi\Support\RecoleccionDelCorte::POR_RUTA => 'Camino de la bodega'] as $valor => $texto)
                        <x-filament::button size="sm" :color="$ordenRecoleccion === $valor ? 'primary' : 'gray'" wire:click="ordenarRecoleccion('{{ $valor }}')">{{ $texto }}</x-filament::button>
                    @endforeach
                </div>
                {{-- Desktop / tablet horizontal --}}
                <div class="alistador-tabla-desktop" style="overflow-x:auto;">
                    <table style="width:100%;border-collapse:collapse;">
                        <thead>
                            <tr style="border-bottom:1px solid rgba(156,163,175,.2);">
                                <th style="width:9.5rem;text-align:center;padding:.75rem;font-size:.7rem;text-transform:uppercase;color:#9ca3af;">Recogido</th>
                                <th style="text-align:left;padding:.75rem;font-size:.7rem;text-transform:uppercase;color:#9ca3af;">Referencia</th>
                                <th style="text-align:left;padding:.75rem;font-size:.7rem;text-transform:uppercase;color:#9ca3af;">Producto</th>
                                <th style="text-align:left;padding:.75rem;font-size:.7rem;text-transform:uppercase;color:#9ca3af;">Variante</th>
                                <th style="text-align:left;padding:.75rem;font-size:.7rem;text-transform:uppercase;color:#9ca3af;">Ubicación</th>
                                <th style="text-align:left;padding:.75rem;font-size:.7rem;text-transform:uppercase;color:#9ca3af;">Zona</th>
                                <th style="text-align:right;padding:.75rem;font-size:.7rem;text-transform:uppercase;color:#9ca3af;">Unidades</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($recoleccion as $g)
                                <tr wire:key="rec-{{ $g['sku'] }}" wire:click="marcarRecogido(@js($g['sku']))"
                                    class="{{ $g['marcada'] ? 'alistador-hecha' : '' }}" style="border-bottom:1px solid rgba(156,163,175,.1);cursor:pointer;{{ $g['marcada'] ? 'background:rgba(34,197,94,.08);' : '' }}">
                                    <td class="alistador-chulito" style="padding:.75rem;text-align:center;">@include('dropi.pages.partials.chulito-recoleccion', ['g' => $g])</td>
                                    <td style="padding:.75rem;font-family:ui-monospace,monospace;font-size:.8rem;">@include('dropi.pages.partials.referencia-erp', ['g' => $g])</td>
                                    <td style="padding:.75rem;font-weight:600;">{{ $g['producto'] }}</td>
                                    <td style="padding:.75rem;font-size:1rem;opacity:.85;">@if($g['variante'] || empty($g['del_combo'])){{ $g['variante'] ?: '—' }}@endif @if(! empty($g['del_combo']))<div><span style="font-size:.75rem;">Del combo:</span> <strong>{{ $g['del_combo'] }}</strong></div>@endif</td>
                                    <td style="padding:.75rem;">
                                        <span style="font-family:ui-monospace,monospace;font-size:1.1rem;font-weight:700;padding:.3rem .6rem;background:rgba(156,163,175,.18);border-radius:.35rem;white-space:nowrap;">📍 {{ $g['ubicacion_sugerida'] }}</span>
                                    </td>
                                    <td style="padding:.75rem;font-size:.85rem;color:#9ca3af;">{{ $g['zona'] ?? '—' }}</td>
                                    <td style="padding:.75rem;text-align:right;">
                                        <span style="display:inline-flex;align-items:center;justify-content:center;min-width:2.75rem;height:2.75rem;padding:0 .5rem;border-radius:9999px;background:#f59e0b;color:white;font-weight:700;font-size:1rem;">{{ $g['total_unidades'] }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                {{-- Móvil y tablet vertical (<1024px): cards apiladas; la tabla de 7 columnas no cabe --}}
                <div class="alistador-tabla-movil" style="display:none;">
                    @foreach($recoleccion as $g)
                        <div wire:key="rec-movil-{{ $g['sku'] }}" wire:click="marcarRecogido(@js($g['sku']))"
                             style="padding:1rem;border:1px solid {{ $g['marcada'] ? 'rgba(34,197,94,.5)' : 'rgba(156,163,175,.2)' }};border-radius:.75rem;margin-bottom:.5rem;cursor:pointer;{{ $g['marcada'] ? 'background:rgba(34,197,94,.08);' : '' }}" class="{{ $g['marcada'] ? 'alistador-hecha' : '' }}">
                            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:1rem;">
                                <div class="alistador-chulito" style="flex-shrink:0;">@include('dropi.pages.partials.chulito-recoleccion', ['g' => $g, 'compacto' => true])</div>
                                <div style="flex:1;min-width:0;">
                                    <div style="font-weight:700;font-size:1rem;">{{ $g['producto'] }}</div>
                                    <div style="font-size:.95rem;opacity:.85;margin-top:.25rem;">@if($g['variante'] || empty($g['del_combo'])){{ $g['variante'] ?: '—' }}@endif @if(! empty($g['del_combo']))<div><span style="font-size:.75rem;">Del combo:</span> <strong>{{ $g['del_combo'] }}</strong></div>@endif</div>
                                    <div style="font-family:ui-monospace,monospace;font-size:.7rem;color:#6b7280;margin-top:.25rem;word-break:break-all;">@include('dropi.pages.partials.referencia-erp', ['g' => $g])</div>
                                    @if($g['marcada'])
                                        <div style="font-size:.75rem;color:#16a34a;font-weight:600;margin-top:.35rem;">✓ {{ $g['marcada_por'] ?? '—' }} · {{ $g['marcada_at'] }}</div>
                                    @elseif($g['faltan'] > 0)
                                        <div style="font-size:.75rem;color:#f59e0b;font-weight:600;margin-top:.35rem;">Faltan {{ $g['faltan'] }} por recoger</div>
                                    @endif
                                </div>
                                <span style="display:inline-flex;align-items:center;justify-content:center;min-width:3rem;height:3rem;border-radius:9999px;background:#f59e0b;color:white;font-weight:700;font-size:1.25rem;flex-shrink:0;">{{ $g['total_unidades'] }}</span>
                            </div>
                            <div style="margin-top:.5rem;">
                                <span style="font-family:ui-monospace,monospace;font-size:1.1rem;font-weight:700;padding:.4rem .8rem;background:rgba(156,163,175,.18);border-radius:.375rem;">📍 {{ $g['ubicacion_sugerida'] }}@if($g['zona']) · Zona {{ $g['zona'] }}@endif</span>
                            </div>
                        </div>
                    @endforeach
                </div>

                <style>
                    @media (max-width: 1023px) {
                        .alistador-tabla-desktop { display: none !important; }
                        .alistador-tabla-movil { display: block !important; }
                    }
                </style>
            @endif
        </x-filament::section>
    @endif

    {{-- MODO EMPAQUE --}}
    @if($modo === 'empaque')
        @php
            $empacando = $this->empacando;
            $empacados = $this->empacados;
        @endphp
        {{-- En vivo (27-nov-2026): lo que se pistolea en la estación baja de «Por empacar» a «Empacados» solo. --}}
        <div wire:poll.5s>
        <x-filament::section style="margin-top:1rem;">
            <x-slot name="heading">Por empacar · {{ $empaque->count() }}</x-slot>
            <x-slot name="description">En el orden de la pila de stickers. Lo normal es empacar en la Estación de Empaque, escaneando cada producto.</x-slot>
            {{-- El camino de siempre, a un toque (27-nov-2026); «Tomar / Empacar» se quedan. --}}
            <x-slot name="afterHeader">
                <x-filament::button tag="a" :href="\App\Modules\Dropi\Filament\Pages\EstacionEmpaque::getUrl()" icon="heroicon-o-qr-code" icon-position="before">
                    Abrir Estación de Empaque
                </x-filament::button>
            </x-slot>

            @if($empaque->isEmpty())
                <div style="text-align:center;padding:2rem;color:#9ca3af;">Cola vacía. Revisa Recolección o vuelve luego.</div>
            @else
                <div style="display:grid;gap:.75rem;">
                    @foreach($empaque as $pedido)
                        <div style="padding:1rem;border-radius:.75rem;border:1px solid rgba(156,163,175,.2);background:rgba(255,255,255,.02);">
                            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:1rem;flex-wrap:wrap;">
                                <div style="flex:1 1 15rem;min-width:0;">
                                    <div style="display:flex;align-items:center;gap:.75rem;flex-wrap:wrap;">
                                        <span style="font-family:ui-monospace,monospace;font-weight:700;font-size:1.05rem;word-break:break-all;">{{ $pedido->guia }}</span>
                                        <x-filament::badge :color="$pedido->estado->value === 'pending' ? 'warning' : 'info'">
                                            {{ $pedido->estado->label() }}
                                        </x-filament::badge>
                                        @if($quien = $empacando[$pedido->id] ?? null)
                                            <x-filament::badge color="success">📦 empacando: {{ $quien }}</x-filament::badge>
                                        @endif
                                    </div>
                                    <div style="margin-top:.5rem;font-size:.9rem;">
                                        <strong>{{ $pedido->cliente_nombre }}</strong>
                                        <span style="color:#9ca3af;"> · {{ $pedido->cliente_ciudad }} · {{ $pedido->transportadora }}</span>
                                    </div>
                                    <div style="margin-top:.5rem;">
                                        @foreach($pedido->items as $it)
                                            @php
                                                // El nombre y nuestra referencia son lo que reconoce quien empaca; el SKU de Dropi queda de apoyo.
                                                $prodItem = $it->variante?->producto ?? $it->producto;
                                                $varItem = $it->variacionConUnidades();
                                            @endphp
                                            <span title="{{ $it->sku_dropi }}" style="display:inline-block;font-size:.75rem;padding:.25rem .5rem;background:rgba(156,163,175,.15);border-radius:.25rem;margin-right:.25rem;margin-bottom:.25rem;">
                                                <strong>{{ $it->unidadesErp() }}×</strong> {{ $prodItem?->nombre ?? $it->sku_dropi }}@if($varItem !== '') <span style="color:#9ca3af;">· {{ $varItem }}</span>@endif@if(($colorCombo = $it->variacionDelCombo()) !== '') <span style="color:#d97706;font-weight:700;">· Combo: {{ $colorCombo }}</span>@endif@if($refItem = $it->referenciaErp()) <span style="color:#9ca3af;font-family:ui-monospace,monospace;">· {{ $refItem }}</span>@endif
                                                @if($ubic = $ubicacionesEmpaque[$it->id] ?? null)<span style="color:#9ca3af;white-space:nowrap;"> · 📍 <span style="font-family:ui-monospace,monospace;">{{ $ubic }}</span></span>@endif
                                            </span>
                                        @endforeach
                                    </div>
                                </div>
                                <div class="alistador-acciones" style="display:flex;flex-direction:column;align-items:flex-end;gap:.5rem;">
                                    <div style="text-align:right;">
                                        <div style="font-size:.7rem;color:#9ca3af;">Esperado</div>
                                        <div style="font-weight:700;font-size:1.05rem;">${{ number_format((float) $pedido->monto_esperado_proveedor, 0, ',', '.') }}</div>
                                    </div>
                                    <div style="display:flex;gap:.5rem;">
                                        @if($pedido->estado->value !== 'alistando')
                                            <x-filament::button size="lg" color="info" wire:click="tomarPedido({{ $pedido->id }})">Tomar</x-filament::button>
                                        @else
                                            <x-filament::button size="lg" color="success" wire:click="empacarPedido({{ $pedido->id }})">Empacar</x-filament::button>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-filament::section>

        <x-filament::section style="margin-top:1rem;">
            <x-slot name="heading">✅ Empacados · {{ $empacados->count() }}</x-slot>
            <x-slot name="description">Lo último que se empacó, arriba.</x-slot>

            @if($empacados->isEmpty())
                <div style="text-align:center;padding:1.25rem;color:#9ca3af;">Todavía no se ha empacado nada de este corte.</div>
            @else
                <div style="display:grid;gap:.35rem;">
                    @foreach($empacados as $e)
                        <div style="display:flex;flex-wrap:wrap;gap:.25rem .75rem;align-items:baseline;padding:.5rem .75rem;border-radius:.5rem;background:rgba(34,197,94,.06);border:1px solid rgba(34,197,94,.18);font-size:.85rem;">
                            <span style="color:#22c55e;">✔</span>
                            <span style="font-family:ui-monospace,monospace;font-weight:600;">{{ $e['guia'] }}</span>
                            <span style="opacity:.8;">{{ $e['cliente'] }}@if($e['ciudad']) · {{ $e['ciudad'] }}@endif</span>
                            <span style="color:#9ca3af;flex:1 1 12rem;">{{ $e['productos'] }}</span>
                            <span style="color:#9ca3af;white-space:nowrap;">{{ $e['hora'] }}@if($e['operario']) · {{ $e['operario'] }}@endif</span>
                            @if($e['a_mano'] > 0)
                                <span title="Confirmado con el botón sin escanear todo" style="color:#f59e0b;white-space:nowrap;">✋ {{ $e['a_mano'] }} sin escanear</span>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </x-filament::section>
        </div>
    @endif
    @endif
</x-filament-panels::page>
