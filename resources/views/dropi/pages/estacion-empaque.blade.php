<x-filament-panels::page>
    @php
        $p = $this->pedidoActivo();
        $m = $this->metricas();
        $r = $this->ranking();
    @endphp

    <style>
        /* Dos columnas: el trabajo y, a la derecha, el panel del corte (27-nov-2026). */
        .estacion-layout { display: grid; grid-template-columns: minmax(0, 1fr) 400px; gap: 1rem; align-items: start; }
        .estacion-lateral { position: sticky; top: 1rem; max-height: calc(100vh - 2rem); overflow-y: auto; }
        @media (max-width: 1535px) { .estacion-layout { grid-template-columns: minmax(0, 1fr) 360px; } }
        /* Con el menú de Filament al lado, por debajo de 1280 px la columna del
           pedido quedaba apretada: una columna y el panel debajo. */
        @media (max-width: 1279px) {
            .estacion-layout { grid-template-columns: 1fr; }
            .estacion-lateral { position: static; max-height: none; }
        }
        /* Celular: el campo del escáner se lee completo (a 1.5rem se cortaba el texto guía). */
        @media (max-width: 480px) {
            #scan-input { font-size: 1rem !important; letter-spacing: 0 !important; padding: .85rem 1rem !important; min-width: 0; }
            .estacion-camara-texto { display: none; }
        }
    </style>
    @if ($pedidoEnlace !== '')
        <div wire:init="abrirDesdeEnlace" role="status" style="margin-bottom:.75rem;font-weight:700;">Abriendo el pedido…</div>
    @endif
    @if ($enlaceSobre && $enlaceSobre === $pedidoActivoId && $cambioPendiente)
        {{-- Llegó por un enlace con otro pedido a medias: se escoge. --}}
        @php $guiaEnlace = \App\Modules\Dropi\Models\DropiPedido::find($cambioPendiente)?->guia; @endphp
        <div role="alert" style="margin-bottom:.75rem;padding:.9rem 1rem;border:2px solid #f59e0b;border-radius:.75rem;display:flex;flex-wrap:wrap;gap:.75rem;align-items:center;">
            <span style="flex:1 1 16rem;">La guía <b>{{ $p?->guia }}</b> tiene productos escaneados. Si abres la <b>{{ $guiaEnlace }}</b>, hay que volver a escanearlos.</span>
            <x-filament::button wire:click="abrirPedido({{ $cambioPendiente }})">Empacar → {{ $guiaEnlace }}</x-filament::button>
            <x-filament::button color="gray" wire:click="descartarEnlace">Seguir con esta</x-filament::button>
        </div>
    @endif
    {{-- Pestañas de arriba (1-dic-2026, bodega): «Empaque» y «Lo que no salió del
         corte», aparte, para que el informe no se meta en lo que se está empacando.
         El empaque sólo se oculta: el escáner y el pedido abierto siguen ahí. --}}
    <div role="tablist" style="display:flex;gap:.4rem;margin-bottom:.75rem;flex-wrap:wrap;">
        @foreach (['empaque' => '📦 Empaque', 'no_salio' => '🧾 Lo que no salió del corte'] as $clave => $titulo)
            <button type="button" role="tab" aria-selected="{{ $pestana === $clave ? 'true' : 'false' }}" wire:click="verPestana('{{ $clave }}')"
                    style="min-height:44px;padding:.5rem 1.1rem;border-radius:.6rem;font-weight:700;font-size:1rem;cursor:pointer;border:1px solid {{ $pestana === $clave ? '#f59e0b' : 'rgba(148,163,184,.35)' }};background:{{ $pestana === $clave ? 'rgba(245,158,11,.15)' : 'transparent' }};color:inherit;">
                {{ $titulo }}
            </button>
        @endforeach
    </div>

    @if ($pestana === 'no_salio')
        @include('dropi.pages.partials.no-salio-del-corte', ['ns' => $this->noSalio()])
    @endif

    {{-- Dos columnas (27-nov-2026: «organizar mejor este UI»): a la izquierda el
         trabajo —escáner y pedido abierto—, a la derecha el panel con pestañas. --}}
    <div class="estacion-layout" @if ($pestana !== 'empaque') style="display:none;" @endif>
    <div class="estacion-trabajo" style="min-width:0;">
    {{-- «📌 Empacar solo este corte» (1-dic-2026): se escoge en cada corte del panel «Corte». --}}
    @if($soloCorte)
        <div style="display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;margin-bottom:.75rem;padding:.6rem .8rem;border-radius:.75rem;background:#0c1f2e;border:1px solid #38bdf8;">
            <span style="font-weight:800;color:#7dd3fc;flex:1;min-width:14rem;">📌 Empacando solo {{ $this->corteEscogido() }}</span>
            <button type="button" wire:click="filtrarCorte(null)"
                    style="min-height:44px;padding:.4rem .9rem;border-radius:.5rem;border:1px solid rgba(156,163,175,.5);background:transparent;color:#e5e7eb;font-weight:700;cursor:pointer;">
                ✕ Quitar
            </button>
        </div>
    @endif
    {{-- Empacar un solo producto seguido (30-nov-2026, la señora Lahida: con 105
         celulares en un corte, que «Siguiente» y el turno sólo traigan esos). --}}
    @php $productosCola = $this->productosEnCola(); @endphp
    @if($productosCola->isNotEmpty() || $soloProducto)
        <div data-gb-propio-foco style="display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;margin-bottom:.75rem;padding:.6rem .8rem;border-radius:.75rem;
                    background:{{ $soloProducto ? '#2a1d06' : '#111827' }};border:1px solid {{ $soloProducto ? '#f59e0b' : 'rgba(156,163,175,.35)' }};">
            {{-- Fondo oscuro propio (30-nov-2026): la barra va fuera del panel de la estación y, con el tema claro, la letra clara no se veía. --}}
            <label for="solo-producto" style="font-weight:800;color:#fbbf24;">🎯 Empacar solo:</label>
            <select id="solo-producto" wire:change="filtrarProducto($event.target.value)"
                    style="flex:1;min-width:14rem;min-height:44px;padding:.4rem .6rem;font-size:1rem;background:#0f172a;color:#f1f5f9;border:1px solid rgba(148,163,184,.45);border-radius:.5rem;">
                <option value="" @selected(! $soloProducto)>Todos los productos (la pila completa)</option>
                @foreach($productosCola as $op)
                    <option value="{{ $op['id'] }}" @selected($soloProducto === $op['id'])>{{ $op['nombre'] }} · {{ $op['pedidos'] }} {{ $op['pedidos'] === 1 ? 'pedido' : 'pedidos' }}</option>
                @endforeach
            </select>
            @if($soloProducto)
                <button type="button" wire:click="filtrarProducto(null)"
                        style="min-height:44px;padding:.4rem .9rem;border-radius:.5rem;border:1px solid rgba(156,163,175,.5);background:transparent;color:#e5e7eb;font-weight:700;cursor:pointer;">
                    ✕ Quitar
                </button>
            @endif
        </div>
    @endif
    {{-- La fila impresa (9-dic-2026, la señora Lahida): para que vayan alistando la
         mercancía en el orden en que va a salir. Con el corte y el producto escogidos. --}}
    @php $filaUrl = fn ($n) => route('dropi.empaque.fila.pdf', array_filter(['cantidad' => $n, 'corte' => $soloCorte, 'producto' => $soloProducto])); @endphp
    <div data-gb-propio-foco style="display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;margin-bottom:.75rem;padding:.6rem .8rem;border-radius:.75rem;background:#111827;border:1px solid rgba(156,163,175,.35);">
        <span style="font-weight:800;color:#fbbf24;flex:1;min-width:14rem;">🧾 Lista de la fila, para alistar la mercancía:</span>
        @foreach ([50 => 'Próximos 50', 100 => 'Próximos 100', 'todos' => 'Toda la fila'] as $n => $txt)
            <a href="{{ $filaUrl($n) }}" target="_blank" rel="noopener"
               style="min-height:44px;display:inline-flex;align-items:center;padding:.4rem .9rem;border-radius:.5rem;border:1px solid rgba(245,158,11,.5);color:#fde68a;font-weight:700;text-decoration:none;">
                {{ $txt }}
            </a>
        @endforeach
    </div>
    {{-- Panel superior: escáner --}}
    <div class="estacion-panel-top">

        {{-- Escáner --}}
        <div data-scanner-panel style="padding:1.5rem;background:linear-gradient(135deg,#111827,#1f2937);border:2px solid rgba(180,83,9,.4);border-radius:1rem;box-shadow:0 8px 32px rgba(180,83,9,.15);">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.75rem;">
                <div style="font-size:.75rem;color:#f59e0b;text-transform:uppercase;letter-spacing:2px;font-weight:700;">🔫 Estación de Empaque</div>
                <div style="display:flex;align-items:center;gap:.5rem;"
                     x-data="{ mute: (localStorage.getItem('gb.mute')==='1'), volumen: parseInt(localStorage.getItem('gb.vol')||'60')/100 }">
                    {{-- Re-audit DR-α UX (UX-M9) · reloj arranca desde hora
                         servidor Bogotá (evita tablet con hora errónea) y
                         luego avanza local. `serverStart` es Date.now() del
                         momento en que renderizó Blade con TZ Bogotá. --}}
                    <div style="font-size:.8rem;color:#9ca3af;"
                         x-data="{ h: '', delta: (Date.now() - {{ (int) (now()->timezone('America/Bogota')->timestamp * 1000) }}) }"
                         x-init="setInterval(() => { const t = new Date(Date.now() - delta); h = t.toLocaleTimeString('es-CO'); }, 1000)"
                         x-text="h" title="Hora servidor · Bogotá"></div>
                    <button type="button"
                            @click="mute = !mute; localStorage.setItem('gb.mute', mute?'1':'0'); window.gbEmpaqueMute = mute;"
                            :title="mute ? 'Sonidos silenciados — click para activar' : 'Sonidos activos — click para silenciar'"
                            style="padding:.35rem .55rem;background:transparent;border:1px solid rgba(245,158,11,.3);border-radius:.4rem;cursor:pointer;font-size:.85rem;"
                            :style="mute ? 'color:#6b7280' : 'color:#f59e0b'">
                        <span x-text="mute ? '🔇' : '🔊'"></span>
                    </button>
                    <button type="button"
                            onclick="const el=document.documentElement;if(document.fullscreenElement){document.exitFullscreen()}else{el.requestFullscreen()}"
                            title="Pantalla completa (F11)"
                            style="padding:.35rem .6rem;background:transparent;color:#f59e0b;border:1px solid rgba(245,158,11,.3);border-radius:.4rem;cursor:pointer;font-size:.85rem;">
                        ⛶
                    </button>
                    {{-- inicializa la bandera global antes de cualquier scan --}}
                    <span x-init="window.gbEmpaqueMute = mute" style="display:none"></span>
                </div>
            </div>

            {{-- Un solo camino: wire:submit del form. Adiós Enter duplicado. --}}
            <form wire:submit.prevent="escanear" class="estacion-escaner" style="display:flex;gap:.5rem;align-items:stretch;">
                <label for="scan-input" class="sr-only" style="position:absolute;left:-9999px;">Código de guía o variante</label>
                <input id="scan-input"
                       type="text"
                       wire:model="codigo"
                       autofocus
                       autocomplete="off"
                       inputmode="text"
                       placeholder="Escanea guía o producto…"
                       style="flex:1;min-width:0;width:100%;padding:1rem 1.25rem;font-size:1.5rem;font-family:ui-monospace,'Courier New',monospace;background:#0f172a;color:#f59e0b;border:2px solid #b45309;border-radius:.75rem;outline:none;letter-spacing:2px;font-weight:600;"
                       onfocus="this.style.borderColor='#f59e0b';this.style.boxShadow='0 0 0 3px rgba(245,158,11,.2)';"
                       onblur="this.style.borderColor='#b45309';this.style.boxShadow='';">
                {{-- Lo que lee la cámara entra por el mismo camino que la pistola (public/js/gb-camara-codigos.js). --}}
                <button type="button"
                        x-data
                        x-on:click="window.gbCamaraCodigos.abrir({ alLeer: (c) => { $wire.codigo = c; $wire.escanear(); } })"
                        title="Escanear con cámara"
                        aria-label="Escanear con cámara"
                        style="flex-shrink:0;padding:0 1rem;background:#1f2937;color:#f59e0b;border:2px solid #b45309;border-radius:.75rem;font-weight:700;font-size:.9rem;cursor:pointer;white-space:nowrap;">
                    📷 <span class="estacion-camara-texto">Cámara</span>
                </button>
            </form>
            <script src="{{ asset('js/gb-camara-codigos.js') }}" defer></script>

            @if($ultimoResultado)
                <div style="margin-top:.75rem;padding:.75rem 1rem;border-radius:.5rem;font-weight:600;
                    background:{{ $ultimoResultado['sonido']==='ok' ? 'rgba(16,185,129,.15)' : ($ultimoResultado['sonido']==='warn' ? 'rgba(245,158,11,.15)' : 'rgba(239,68,68,.15)') }};
                    color:{{ $ultimoResultado['sonido']==='ok' ? '#10b981' : ($ultimoResultado['sonido']==='warn' ? '#f59e0b' : '#ef4444') }};
                    border-left:3px solid currentColor;display:flex;flex-wrap:wrap;align-items:center;gap:.5rem 1rem;">
                    {{-- La foto de lo que se acaba de escanear (3-dic-2026, FotosDropi), como la
                         pantalla de las empacadoras automáticas: chica, pero se ve qué producto es.
                         Una variante muestra la foto de su producto (ni Dropi ni el ERP tienen
                         foto por color); el color va escrito en el mensaje. --}}
                    @php
                        $prodEscaneado = ! empty($ultimoResultado['variante_id'])
                            ? \App\Modules\Dropi\Models\ProductoVariante::whereKey($ultimoResultado['variante_id'])->value('producto_id')
                            : ($ultimoResultado['producto_id'] ?? null);
                        $fotosDropi = app(\App\Modules\Dropi\Services\FotosDropi::class);
                        // La línea del pedido abierto que se escaneó (su llave trae la foto exacta, también de un pack).
                        $lineaEscaneada = $pedidoActivoId && ! empty($ultimoResultado['variante_id'])
                            ? \App\Modules\Dropi\Models\DropiPedidoItem::where('pedido_id', $pedidoActivoId)->where('variante_id', $ultimoResultado['variante_id'])->first()
                            : null;
                        $fotoEscaneo = ($lineaEscaneada ? $fotosDropi->urlDeItem($lineaEscaneada) : null)
                            ?? ($prodEscaneado ? $fotosDropi->urlDeProducto((int) $prodEscaneado) : null);
                    @endphp
                    @if($fotoEscaneo)
                        <img src="{{ $fotoEscaneo }}" alt="" onerror="this.remove()"
                             style="width:160px;height:160px;object-fit:contain;border-radius:.6rem;background:#fff;flex-shrink:0;border:2px solid currentColor;">
                    @endif
                    <span style="flex:1;min-width:12rem;{{ $fotoEscaneo ? 'font-size:1.35rem;font-weight:800;line-height:1.3;' : '' }}">{{ $ultimoResultado['mensaje'] }}</span>
                    {{-- Guía ya empacada (27-nov-2026): su guía a la mano para reimprimirla. --}}
                    @if(! empty($ultimoResultado['reimprimir']))
                        <button type="button" tabindex="-1" onmousedown="event.preventDefault()"
                                wire:click="reimprimir({{ (int) $ultimoResultado['pedido_id'] }})"
                                style="min-height:44px;padding:.45rem 1rem;background:#15803d;color:#fff;border:0;border-radius:.5rem;font-weight:700;font-size:.95rem;cursor:pointer;">
                            🖨 Reimprimir guía
                        </button>
                    @endif
                    {{-- Otro color del mismo producto (3-dic-2026) u otro producto (10-dic-2026,
                         en rojo): se confirma con un clic; si no, se escanea lo que pide el pedido. --}}
                    @if(($ultimoResultado['tipo'] ?? null) === 'otra_variante')
                        <button type="button" onmousedown="event.preventDefault()" wire:click="enviarOtraVariante" wire:loading.attr="disabled"
                                style="min-height:44px;padding:.45rem 1rem;background:{{ ! empty($ultimoResultado['otro_producto']) ? '#dc2626;color:#fff' : '#d97706;color:#111827' }};border:0;border-radius:.5rem;font-weight:800;font-size:.95rem;cursor:pointer;">
                            Sí, enviar {{ $ultimoResultado['va'] }}
                        </button>
                        <span style="font-size:.85rem;opacity:.85;">o escanea {{ $ultimoResultado['pedia'] }}</span>
                    @endif
                    {{-- Varias líneas sin escanear (16-dic-2026): se escoge cuál reemplaza, también la pieza de un combo. --}}
                    @if(($ultimoResultado['tipo'] ?? null) === 'escoger_reemplazo')
                        <div style="flex-basis:100%;display:flex;flex-wrap:wrap;gap:.5rem;">
                            @foreach($ultimoResultado['opciones'] as $opcion)
                                <button type="button" onmousedown="event.preventDefault()" wire:key="reemplazo-{{ $opcion['item_id'] }}"
                                        wire:click="enviarOtraVariante({{ (int) $opcion['item_id'] }})" wire:loading.attr="disabled"
                                        style="min-height:44px;max-width:100%;padding:.45rem 1rem;background:#dc2626;color:#fff;border:0;border-radius:.5rem;font-weight:800;font-size:.95rem;text-align:left;cursor:pointer;">
                                    En lugar de {{ $opcion['pedia'] }}{{ $opcion['cantidad'] > 1 ? ' × ' . $opcion['cantidad'] : '' }}
                                    <span style="display:block;font-size:.75rem;font-weight:600;">{{ $opcion['referencia'] }}{{ $opcion['combo'] ? ' · pieza del combo' : '' }}</span>
                                </button>
                            @endforeach
                        </div>
                        <span style="font-size:.85rem;">Si te equivocaste, escanea el producto que sí pide.</span>
                    @endif
                    {{-- No lo pide el pedido, pero va de regalo (18-dic-2026): sale en $0 y descuenta. --}}
                    @if($p && \App\Modules\Dropi\Filament\Pages\EstacionEmpaque::puedeSerDetalle($ultimoResultado))
                        <button type="button" onmousedown="event.preventDefault()" wire:click="enviarComoDetalle" wire:loading.attr="disabled"
                                style="min-height:44px;padding:.45rem 1rem;background:#7c3aed;color:#fff;border:0;border-radius:.5rem;font-weight:800;font-size:.95rem;cursor:pointer;">
                            🎁 Va como detalle, sin cobrar
                        </button>
                    @endif
                </div>
            @endif
        </div>

    </div>

    {{-- Pedido activo --}}
    @if($p)
        <div style="margin-top:1rem;padding:1.25rem 1.5rem;background:linear-gradient(135deg,#1f2937,#111827);border:2px solid #b45309;border-radius:1rem;">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:1rem;">
                <div>
                    <div style="font-size:.75rem;color:#f59e0b;text-transform:uppercase;letter-spacing:2px;font-weight:700;">📦 Pedido activo</div>
                    {{-- La transportadora grande y con su color, al lado de la guía (3-dic-2026). --}}
                    <div style="display:flex;flex-wrap:wrap;align-items:center;gap:.4rem .9rem;">
                        <div style="font-family:ui-monospace,monospace;font-size:2.25rem;font-weight:800;color:#f59e0b;line-height:1.1;">{{ $p->guia }}</div>
                        @if(filled($p->transportadora))
                            @php [$fondoT, $textoT] = \App\Modules\Dropi\Support\ColorTransportadora::de($p->transportadora); @endphp
                            <span style="display:inline-flex;align-items:center;gap:.35rem;padding:.3rem .85rem;border-radius:.55rem;background:{{ $fondoT }};color:{{ $textoT }};font-size:1.35rem;font-weight:900;letter-spacing:.04em;line-height:1.2;">
                                🚚 {{ mb_strtoupper($p->transportadora) }}
                            </span>
                        @endif
                    </div>
                    @if($p->tieneGuiaReal())
                        <div style="font-size:.85rem;color:#fbbf24;">🏷 Pega el sticker de esta guía</div>
                    @endif
                    {{-- Mientras se carga el inventario del ERP también se empaca lo que
                         no tiene stock allá (regla «Exigir stock del ERP», 24-nov-2026). --}}
                    @if($p->abiertoSinStockErp())
                        <div style="display:inline-block;margin-top:.35rem;padding:.2rem .6rem;background:rgba(244,63,94,.15);border:1px solid rgba(244,63,94,.5);color:#fda4af;border-radius:.4rem;font-size:.8rem;font-weight:700;">
                            ⚠ Sin stock en el ERP: empácalo con la mercancía de la bodega
                        </div>
                    @endif
                    <div style="color:#e5e7eb;margin-top:.25rem;">{{ $p->cliente_nombre }} · {{ $p->cliente_ciudad }}</div>
                    <div style="font-size:.85rem;color:#9ca3af;">Corte {{ $p->corte?->numero }}</div>
                </div>
                <div style="display:flex;gap:.5rem;flex-wrap:wrap;">
                    {{-- Sin «Cancelar» (1-dic-2026, Samuel): se usaba como «ya terminé» con pedidos
                         ya empacados, que volvían a la fila sin confirmar. Para soltar un pedido
                         queda «Dejar para después»; si ya se empacó, «Confirmar empaque». --}}
                    {{-- Producto que todavía no está listo (27-nov-2026): al final de la fila. --}}
                    <button wire:click="dejarParaDespues" wire:loading.attr="disabled" wire:target="dejarParaDespues"
                            title="Lo manda al final de la fila y abre el siguiente"
                            style="padding:.6rem 1rem;background:transparent;color:#fbbf24;border:1px solid rgba(251,191,36,.45);border-radius:.5rem;cursor:pointer;">
                        ⏭ Dejar para después
                    </button>
                    {{-- Lo próximo que se escanee va de regalo (18-dic-2026). Antes de lo último del
                         pedido: con todo escaneado, el empaque se cierra solo. --}}
                    <button type="button" tabindex="-1" onmousedown="event.preventDefault()" wire:click="alternarDetalle" wire:loading.attr="disabled" wire:target="alternarDetalle"
                            title="Un regalo que va en la caja: no se cobra y sale del inventario. Ponlo antes de escanear lo último del pedido."
                            style="padding:.6rem 1rem;background:{{ $this->esperandoDetalle() ? '#7c3aed' : 'transparent' }};color:{{ $this->esperandoDetalle() ? '#fff' : '#c4b5fd' }};border:1px solid #7c3aed;border-radius:.5rem;font-weight:700;cursor:pointer;">
                        {{ $this->esperandoDetalle() ? '✕ Cancelar detalle' : '🎁 Agregar detalle' }}
                    </button>
                    @php $registroActivo = $this->registroActivo(); @endphp
                    @if($registroActivo?->foto_path)
                        <span style="padding:.6rem 1rem;background:rgba(16,185,129,.15);color:#10b981;border:1px solid #10b981;border-radius:.5rem;font-weight:600;font-size:.85rem;display:inline-flex;align-items:center;gap:.35rem;">
                            📸 Foto capturada
                        </span>
                    @endif
                    <button type="button" onclick="window.abrirCamara()"
                            style="padding:.75rem 1.25rem;background:{{ $registroActivo?->foto_path ? '#374151' : 'linear-gradient(90deg,#f59e0b,#b45309)' }};color:white;border:0;border-radius:.5rem;font-weight:700;font-size:.95rem;cursor:pointer;box-shadow:0 4px 12px rgba(245,158,11,.35);">
                        📸 {{ $registroActivo?->foto_path ? 'Cambiar foto' : (setting('empaque.foto_obligatoria', true) ? 'Foto paquete' : 'Foto (opcional)') }}
                    </button>
                    {{-- Capa de seguridad: manda la ubicación del equipo con la confirmación (ver Trazabilidad). --}}
                    <button type="button"
                            x-data="{ ocupado: false }"
                            data-pedido="{{ $p->id }}"
                            x-on:click="if (ocupado) return; ocupado = true; const pedido = Number($el.dataset.pedido); window.gbUbicacion().then(g => $wire.confirmarYSiguiente(g, pedido)).finally(() => ocupado = false)"
                            x-bind:disabled="ocupado"
                            wire:loading.attr="disabled" wire:target="confirmarYSiguiente"
                            aria-label="Confirmar empaque y pasar al siguiente pedido"
                            style="padding:.75rem 1.5rem;background:linear-gradient(90deg,#10b981,#059669);color:white;border:0;border-radius:.5rem;font-weight:700;font-size:1rem;cursor:pointer;box-shadow:0 4px 12px rgba(16,185,129,.4);disabled:opacity:.6;disabled:cursor:wait;">
                        <span wire:loading.remove wire:target="confirmarYSiguiente">✅ CONFIRMAR EMPAQUE</span>
                        <span wire:loading wire:target="confirmarYSiguiente">⏳ Confirmando…</span>
                    </button>
                </div>
            </div>

            @if($this->esperandoDetalle())
                <div style="margin-top:1rem;padding:.8rem 1rem;background:#7c3aed;color:#fff;border-radius:.6rem;font-size:1.1rem;font-weight:800;">
                    🎁 Escanea el producto que va como detalle. No se cobra y sale del inventario.
                </div>
            @endif
            {{-- La guía a la vista desde que se abre el pedido, y se imprime sola al cerrar
                 el empaque (señora Lahida, 25-nov-2026: «aparezca la guía y ya»).
                 Viene del ERP (StickerPedidoController) para poder mandarla a imprimir. --}}
            @if($p->stickerUrl())
                @php $stickerErp = route('dropi.pedido.sticker', $p); @endphp
                <div wire:key="sticker-{{ $p->id }}" style="margin-top:1rem;display:flex;flex-wrap:wrap;gap:1rem;align-items:flex-start;">
                    <iframe src="{{ $stickerErp }}#toolbar=0&navpanes=0&view=FitH" title="Sticker de la guía {{ $p->guia }}"
                            style="width:min(420px,100%);height:340px;border:2px solid #fbbf24;border-radius:.5rem;background:#fff;"></iframe>
                    <div style="flex:1;min-width:200px;">
                        <div style="font-size:1rem;font-weight:700;color:#fbbf24;">🏷 Guía {{ $p->guia }}</div>
                        <div style="font-size:.85rem;color:#9ca3af;margin-top:.25rem;">
                            {{ setting('empaque.foto_obligatoria', true) ? 'Se imprime sola al confirmar el empaque.' : 'Al escanear lo último, el empaque se cierra y la guía se imprime sola.' }}
                        </div>
                        <button type="button" wire:click="reimprimir({{ $p->id }})"
                                style="margin-top:.6rem;padding:.6rem 1.1rem;background:#059669;color:white;border:0;border-radius:.5rem;font-weight:700;font-size:.9rem;cursor:pointer;">
                            🖨 Imprimir guía
                        </button>
                    </div>
                </div>
            @endif

            <div style="margin-top:1rem;">
                @php $total = $p->items->count(); $pickados = $p->items->whereNotNull('pickeado_at')->count(); $puedeDeshacer = $this->puedeDeshacerCambio($p); @endphp
                <div style="display:flex;justify-content:space-between;font-size:.85rem;color:#9ca3af;margin-bottom:.35rem;">
                    <span>Progreso de escaneo</span>
                    <span><strong style="color:#10b981;">{{ $pickados }}/{{ $total }}</strong></span>
                </div>
                <div style="height:8px;background:rgba(156,163,175,.2);border-radius:9999px;overflow:hidden;">
                    <div style="height:100%;width:{{ $total>0 ? round($pickados/$total*100) : 0 }}%;background:linear-gradient(90deg,#10b981,#f59e0b);transition:width .35s;"></div>
                </div>
            </div>

            <div style="margin-top:1rem;display:grid;grid-template-columns:repeat(auto-fill,minmax(min(280px,100%),1fr));gap:.75rem;">
                @foreach($p->items as $it)
                    @php $isPicked = ! is_null($it->pickeado_at ?? null); @endphp
                    <div style="padding:.75rem 1rem;background:{{ $isPicked ? 'rgba(16,185,129,.18)' : '#0f172a' }};border-left:3px solid {{ $isPicked ? '#10b981' : '#6b7280' }};border-radius:.5rem;">
                        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:.5rem;">
                            {{-- La foto del producto, para reconocerlo en la mesa sin leer (24-nov-2026):
                                 la que se subió al ERP y, si no hay, la de Dropi (3-dic-2026, FotosDropi). --}}
                            @php $fotoItem = ($it->variante?->producto ?? $it->producto)?->imagenes->first()?->url()
                                ?? app(\App\Modules\Dropi\Services\FotosDropi::class)->urlDeItem($it); @endphp
                            @if($fotoItem)
                                <img src="{{ $fotoItem }}" alt="" loading="lazy" onerror="this.remove()"
                                     style="width:48px;height:48px;object-fit:contain;border-radius:.4rem;flex-shrink:0;background:#fff;">
                            @endif
                            <div style="flex:1;min-width:0;">
                                {{-- Un ítem es de una variante o de un producto agregado (sin variantes):
                                     el agregado se escanea por su referencia (ProcesarEscaneoEmpaque). --}}
                                <div style="font-weight:600;color:#e5e7eb;">{{ ($it->variante?->producto ?? $it->producto)?->nombre ?? $it->sku_dropi }}</div>
                                @if($it->es_detalle)
                                    <span style="display:inline-block;margin:.15rem 0;padding:.1rem .5rem;background:#7c3aed;color:#fff;border-radius:.35rem;font-size:.78rem;font-weight:800;">🎁 Detalle, sin cobrar</span>
                                @endif
                                @if(($varItem = $it->variacionConUnidades()) !== '')
                                    <div style="font-size:1rem;font-weight:700;color:#fbbf24;">{{ $varItem }}</div>
                                @endif
                                {{-- El color que pidieron en el combo: la pieza nace sin él (18-dic-2026). --}}
                                @if(($colorCombo = $it->variacionDelCombo()) !== '')
                                    <div style="font-size:1rem;font-weight:700;color:#fbbf24;"><span style="font-size:.75rem;font-weight:600;">Combo:</span> {{ $colorCombo }}</div>
                                @endif
                                <div style="font-family:monospace;font-size:.72rem;color:#cbd5e1;margin-top:.25rem;">{{ $it->variante?->codigo_barras ?? $it->producto?->referencia ?? '—' }}</div>
                            </div>
                            <div style="text-align:right;">
                                <div style="font-size:1.25rem;font-weight:700;color:#f59e0b;">×{{ $it->unidadesErp() }}</div>
                                {{-- Lo escaneado de esta línea, para que una de varias unidades no parezca sin tocar. --}}
                                @if(! $isPicked && (int) $it->cantidad_pickeada > 0)
                                    <div style="font-size:.75rem;color:#10b981;font-weight:700;">{{ (int) $it->cantidad_pickeada }} de {{ $it->unidadesErp() }}</div>
                                @endif
                                <div style="font-size:1.5rem;">{{ $isPicked ? '✅' : '⏳' }}</div>
                            </div>
                        </div>
                        @if($it->es_detalle && $puedeDeshacer)
                            <div style="margin-top:.6rem;text-align:right;">
                                <button type="button" tabindex="-1" onmousedown="event.preventDefault()" wire:key="quitar-detalle-{{ $it->id }}"
                                        wire:click="quitarDetalle({{ $it->id }})" wire:loading.attr="disabled"
                                        style="min-height:44px;padding:.45rem .9rem;background:transparent;color:#c4b5fd;border:1px solid #7c3aed;border-radius:.5rem;font-weight:700;font-size:.9rem;cursor:pointer;">
                                    ✕ Quitar detalle
                                </button>
                            </div>
                        @endif
                        {{-- Se cambió al empacar: qué pedía y cómo volver si fue por error (18-dic-2026). --}}
                        @if($pedia = $it->loQuePedia())
                            <div style="margin-top:.6rem;padding-top:.6rem;border-top:1px dashed rgba(251,191,36,.5);display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.5rem;">
                                <span style="flex:1;min-width:9rem;font-size:.85rem;color:#fde68a;">🔁 Pedía: <strong>{{ $pedia }}</strong></span>
                                @if($puedeDeshacer)
                                    <button type="button" tabindex="-1" onmousedown="event.preventDefault()" wire:key="deshacer-{{ $it->id }}"
                                            wire:click="deshacerCambio({{ $it->id }})" wire:loading.attr="disabled"
                                            style="min-height:44px;padding:.45rem .9rem;background:#f59e0b;color:#111827;border:0;border-radius:.5rem;font-weight:800;font-size:.9rem;cursor:pointer;">
                                        ↩ Deshacer cambio
                                    </button>
                                @endif
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @else
        {{-- Lo que Aracely imprimió, en fila con la pila de stickers (ColaDeEmpaque,
             24-nov-2026). En turno, la pantalla mira cada 3 s y abre el siguiente sola. --}}
        @php $info = $this->colaInfo; @endphp
        <div @if($enTurno) wire:poll.3s="esperarPedido" @endif
             style="margin-top:1rem;padding:2.5rem;text-align:center;background:rgba(255,255,255,.03);border:2px dashed rgba(156,163,175,.3);border-radius:1rem;">
            <div style="font-size:3rem;">📦</div>
            @if($enTurno)
                <div style="font-size:1.25rem;font-weight:800;color:#f59e0b;">Esperando guías impresas…</div>
                <div style="font-size:.9rem;color:#9ca3af;margin-top:.5rem;">Apenas Aracely imprima, el pedido se abre solo aquí.</div>
                <button type="button" wire:click="pausarTurno"
                        style="margin-top:.75rem;padding:.5rem 1.25rem;background:transparent;color:#9ca3af;border:1px solid rgba(156,163,175,.4);border-radius:.5rem;font-weight:600;cursor:pointer;">
                    ⏸ Pausar
                </button>
            @else
                <button type="button" wire:click="siguientePedido" wire:loading.attr="disabled" wire:target="siguientePedido"
                        style="margin-top:.75rem;padding:1rem 2rem;background:linear-gradient(90deg,#f59e0b,#b45309);color:white;border:0;border-radius:.75rem;font-weight:800;font-size:1.25rem;cursor:pointer;box-shadow:0 4px 14px rgba(245,158,11,.4);">
                    ▶ Empezar a empacar
                </button>
                <div style="font-size:.9rem;color:#9ca3af;margin-top:.75rem;">Desde ahí los pedidos van llegando solos, en el orden de los stickers.</div>
                <div style="font-size:.8rem;color:#6b7280;margin-top:.25rem;">También puedes escanear un producto o una guía.</div>
            @endif
            <div style="font-size:.85rem;color:#d1d5db;margin-top:1rem;">
                {{ $info['en_cola'] }} impreso(s) por empacar
                @if($info['sin_imprimir'] > 0)
                    · <span style="color:#f59e0b;">{{ $info['sin_imprimir'] }} pendiente(s) sin imprimir: no llegan hasta que Aracely los imprima</span>
                @endif
            </div>
        </div>
    @endif
    </div>{{-- /estacion-trabajo --}}

    {{-- Panel lateral: el corte (con su búsqueda), mis stickers y el equipo. Las
         pestañas no se quedan con el foco: la pistola sigue escribiendo en el escáner. --}}
    @php $stickers = $this->misStickers(); @endphp
    <aside class="estacion-lateral"
           x-data="{ tab: (() => { try { return localStorage.getItem('gb.estacion.tab') || 'corte' } catch (e) { return 'corte' } })() }"
           x-effect="(() => { try { localStorage.setItem('gb.estacion.tab', tab) } catch (e) {} })()"
           {{-- «🖨 Guías» sólo se calcula con el panel abierto (ver EstacionEmpaque::$verGuias). --}}
           x-init="$watch('tab', t => $wire.set('verGuias', t === 'guias')); if (tab === 'guias') $wire.set('verGuias', true)">
        <div role="tablist" aria-label="Panel de la estación" style="display:grid;grid-template-columns:repeat(3,1fr);gap:.35rem;margin-bottom:.75rem;padding:.35rem;background:#0f172a;border-radius:.8rem;">
            @foreach(['corte' => '📦 Corte', 'guias' => '🖨 Guías', 'stickers' => '🏷 Stickers · ' . count($stickers), 'equipo' => '🏆 Equipo'] as $clave => $texto)
                <button type="button" role="tab" tabindex="-1"
                        onmousedown="event.preventDefault()"
                        x-on:click="tab = '{{ $clave }}'"
                        :aria-selected="tab === '{{ $clave }}'"
                        :style="tab === '{{ $clave }}'
                            ? 'background:#1f2937;color:#f1f5f9;border-color:#f59e0b;'
                            : 'background:transparent;color:#cbd5e1;border-color:rgba(156,163,175,.3);'"
                        style="min-height:48px;padding:.5rem .4rem;border:1px solid;border-radius:.6rem;font-weight:700;font-size:.85rem;white-space:nowrap;cursor:pointer;">
                    {{ $texto }}
                </button>
            @endforeach
        </div>

        <div x-show="tab === 'corte'" role="tabpanel">
    {{-- El avance del corte en vivo (27-nov-2026): su propio componente, para que
         refrescarlo no toque el campo de la pistola. --}}
    @livewire(\App\Livewire\AvanceCorteEmpaque::class)
        </div>

        <div x-show="tab === 'guias'" x-cloak role="tabpanel">
            @if ($verGuias)
                @include('dropi.pages.partials.guias-por-producto')
            @else
                <p style="opacity:.7;">Cargando…</p>
            @endif
        </div>
        <div x-show="tab === 'stickers'" x-cloak role="tabpanel">
    {{-- Lo empacado hoy por este operario, con su guía de Dropi: el sticker se
         imprime desde aquí aunque la página se haya recargado (24-nov-2026). --}}
    @if(!empty($stickers))
        <div style="padding:1rem 1.25rem;background:#111827;border:1px solid rgba(16,185,129,.35);border-radius:1rem;">
            <div style="font-size:.75rem;color:#10b981;text-transform:uppercase;letter-spacing:2px;font-weight:700;margin-bottom:.6rem;">
                🏷 Mis stickers de hoy ({{ count($stickers) }})
            </div>
            @foreach($stickers as $s)
                <div style="display:flex;flex-wrap:wrap;align-items:center;gap:.5rem 1rem;padding:.55rem 0;{{ $loop->last ? '' : 'border-bottom:1px solid rgba(255,255,255,.08);' }}">
                    <div style="flex:1;min-width:0;">
                        <div style="font-family:ui-monospace,monospace;font-weight:700;color:#e5e7eb;font-size:.9rem;">
                            {{ $s['guia'] ?: 'Sin guía' }} <span style="color:#9ca3af;font-weight:400;">· orden {{ $s['orden'] }}</span>
                        </div>
                        <div style="font-size:.75rem;color:#9ca3af;">{{ $s['transportadora'] }} · {{ $s['ciudad'] }} · {{ $s['hora'] }}</div>
                    </div>
                    @if($s['sticker_url'])
                        <button type="button" wire:click="reimprimir({{ $s['pedido_id'] }})"
                                style="padding:.45rem .9rem;background:#059669;color:white;border:0;border-radius:.5rem;font-weight:700;font-size:.85rem;cursor:pointer;">
                            🖨 Imprimir sticker
                        </button>
                    @else
                        <button type="button" wire:click="pedirGuia({{ $s['pedido_id'] }})" wire:loading.attr="disabled" wire:target="pedirGuia"
                                style="padding:.45rem .9rem;background:#d97706;color:white;border:0;border-radius:.5rem;font-weight:700;font-size:.85rem;cursor:pointer;">
                            <span wire:loading.remove wire:target="pedirGuia">{{ $s['guia'] ? '↻ Traer sticker' : '↻ Pedir guía' }}</span>
                            <span wire:loading wire:target="pedirGuia">Pidiendo a Dropi…</span>
                        </button>
                    @endif
                </div>
            @endforeach
        </div>
    @else
        <div style="padding:1.25rem;border-radius:1rem;background:#111827;color:#cbd5e1;font-size:.95rem;">
            Mis stickers de hoy (0) · lo que empaques hoy aparece aquí para volver a imprimir su guía.
        </div>
    @endif
        </div>

        <div x-show="tab === 'equipo'" x-cloak role="tabpanel">
        {{-- Métricas del día --}}
        <div class="estacion-metricas" style="display:grid;grid-template-columns:1fr 1fr;gap:.75rem;">
            <div style="padding:1rem 1.25rem;background:rgba(16,185,129,.1);border-left:4px solid #10b981;border-radius:.75rem;">
                <div style="font-size:.7rem;color:#9ca3af;text-transform:uppercase;">Empacados hoy</div>
                <div style="font-size:2.5rem;font-weight:800;color:#10b981;line-height:1;">{{ $m['mis_empaques_hoy'] }}</div>
                <div style="font-size:.75rem;color:#9ca3af;">Promedio: {{ $m['promedio_display'] }}</div>
            </div>
            <div style="padding:1rem 1.25rem;background:rgba(59,130,246,.1);border-left:4px solid #3b82f6;border-radius:.75rem;">
                <div style="font-size:.7rem;color:#9ca3af;text-transform:uppercase;">Mejor tiempo hoy</div>
                <div style="font-size:2rem;font-weight:800;color:#3b82f6;line-height:1.1;">
                    @if($m['mejor_tiempo_seg']>0){{ gmdate('i:s', $m['mejor_tiempo_seg']) }}@else—@endif
                </div>
                <div style="font-size:.75rem;color:#9ca3af;">min:seg</div>
            </div>
        </div>
    {{-- Ranking del día --}}
    @if(!empty($r))
        <div style="margin-top:.75rem;padding:1rem 1.25rem;background:rgba(255,255,255,.03);border-radius:1rem;">
            <div style="font-size:.75rem;color:#f59e0b;text-transform:uppercase;letter-spacing:2px;font-weight:700;margin-bottom:.75rem;">🏆 Ranking del día</div>
            <table style="width:100%;font-size:.9rem;">
                <thead>
                    <tr style="text-align:left;color:#9ca3af;font-size:.7rem;text-transform:uppercase;border-bottom:1px solid rgba(156,163,175,.2);">
                        <th style="padding:.5rem 0;width:30px;">#</th>
                        <th>Operario</th>
                        <th style="text-align:right;">Empacados</th>
                        <th style="text-align:right;">Promedio</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($r as $i => $row)
                    <tr style="border-bottom:1px solid rgba(156,163,175,.1);">
                        <td style="padding:.5rem 0;font-weight:700;color:{{ $i===0 ? '#f59e0b' : '#9ca3af' }};">
                            @if($i===0)🥇@elseif($i===1)🥈@elseif($i===2)🥉@else{{ $i+1 }}@endif
                        </td>
                        <td style="font-weight:{{ $row['nombre']===auth()->user()->name ? '700' : '400' }};color:{{ $row['nombre']===auth()->user()->name ? '#f59e0b' : '#e5e7eb' }};">
                            {{ $row['nombre'] }}@if($row['nombre']===auth()->user()->name) <span style="font-size:.7rem;color:#9ca3af;">(tú)</span>@endif
                        </td>
                        <td style="text-align:right;font-weight:600;">{{ $row['total'] }}</td>
                        <td style="text-align:right;color:#9ca3af;">{{ $row['prom']>0 ? gmdate('i:s', $row['prom']) : '—' }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
        </div>
    </aside>
    </div>{{-- /estacion-layout --}}

    {{-- Modal cámara (nativo, sin dependencias) + fallback file --}}
    <div id="modal-camara" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.85);z-index:9998;align-items:center;justify-content:center;padding:1rem;">
        <div style="background:#0f172a;border:1px solid rgba(245,158,11,.4);border-radius:1rem;padding:1.25rem;max-width:560px;width:100%;">
            <div style="font-size:.75rem;color:#f59e0b;text-transform:uppercase;letter-spacing:2px;font-weight:700;margin-bottom:.75rem;">
                📸 Foto del paquete cerrado
            </div>
            <video id="cam-video" autoplay playsinline muted
                   style="width:100%;border-radius:.5rem;background:#000;aspect-ratio:4/3;object-fit:cover;"></video>
            <canvas id="cam-canvas" style="display:none;"></canvas>

            {{-- Aviso de error si webcam no está disponible + fallback --}}
            <div id="cam-error" style="display:none;padding:.75rem 1rem;background:rgba(239,68,68,.1);border-left:3px solid #ef4444;border-radius:.4rem;color:#fca5a5;font-size:.85rem;margin-top:.75rem;">
                <div style="font-weight:600;margin-bottom:.4rem;">No pudimos acceder a la cámara.</div>
                <div id="cam-error-msg" style="opacity:.85;margin-bottom:.6rem;font-size:.8rem;"></div>
                <label style="display:inline-block;padding:.6rem 1rem;background:#f59e0b;color:white;border-radius:.4rem;cursor:pointer;font-weight:600;font-size:.85rem;">
                    📁 Subir foto desde archivo
                    <input type="file" accept="image/*" capture="environment" style="display:none;" onchange="window.subirFotoArchivo(event)">
                </label>
            </div>

            <div style="display:flex;gap:.5rem;margin-top:.75rem;">
                <button type="button" onclick="window.cerrarCamara()"
                        style="flex:1;padding:.75rem;background:transparent;color:#9ca3af;border:1px solid rgba(156,163,175,.35);border-radius:.5rem;cursor:pointer;">
                    Cancelar
                </button>
                <button type="button" id="btn-capturar" onclick="window.capturarFoto()"
                        style="flex:2;padding:.9rem;background:linear-gradient(90deg,#f59e0b,#b45309);color:white;border:0;border-radius:.5rem;font-weight:700;font-size:1rem;cursor:pointer;">
                    📷 CAPTURAR
                </button>
            </div>
        </div>
    </div>


    {{-- Desde aquí se imprime el sticker: fuera de lo que Livewire repinta, para que
         abrir el siguiente pedido no corte la impresión. Cada sticker trae su propio
         marco (ver gbImprimirSticker). --}}
    <div wire:ignore id="gb-print-frames"></div>

    {{-- Sonidos + voz + flash + auto-focus --}}
    <script>
        // Imprime el sticker de una guía sin abrir pestañas. Con Chrome abierto con
        //   --kiosk-printing va directo a la impresora; si no, sale el cuadro de
        //   imprimir y basta un Enter. Si el navegador no lo deja, se abre el PDF.
        //
        // A veces no imprimía (cliente, 4-dic-2026). Por eso:
        //   - Un marco nuevo por sticker: Chrome ignora en silencio los print() seguidos
        //     del mismo marco («Ignoring too frequent calls to print()»), y con cientos
        //     de paquetes seguidos se perdían guías sin ningún error.
        //   - Primero se baja y se revisa que sea un PDF: si Dropi aún no publica el
        //     sticker, el ERP responde 404 y antes se «imprimía» esa página de error.
        //   - El PDF va desde memoria y se espera un segundo a que el visor lo dibuje:
        //     el onload llega antes de que el PDF esté pintado y salía en blanco.
        //   - El marco se quita un minuto después, no antes: si llega otro sticker
        //     mientras este se imprime, no se lo lleva por delante.
        // `alSalir` corre cuando la guía ya se mandó a la impresora: si el PDF no llegó,
        //   no queda como impresa (15-dic-2026).
        window.gbImprimirSticker = async function (url, alSalir) {
            let pdf;
            try {
                const r = await fetch(url, { credentials: 'same-origin' });
                if (!r.ok || !(r.headers.get('Content-Type') || '').includes('application/pdf')) {
                    throw new Error('HTTP ' + r.status);
                }
                pdf = await r.blob();
            } catch (e) {
                console.warn('gbImprimirSticker: el sticker no llegó', url, e);
                window.dispatchEvent(new CustomEvent('empaque-scan', {
                    detail: { sonido: 'error', mensaje: 'La guía no está lista: reimprímela en un momento' },
                }));
                hablar('La guía no está lista. Reimprímela en un momento.');
                return;
            }

            const src = URL.createObjectURL(pdf);
            const f = document.createElement('iframe');
            f.title = 'Impresión del sticker';
            f.tabIndex = -1;
            f.setAttribute('aria-hidden', 'true');
            // No va con display:none porque así Chrome no carga el PDF.
            f.style.cssText = 'position:fixed;right:0;bottom:0;width:2px;height:2px;border:0;opacity:0;pointer-events:none;';
            f.onload = () => setTimeout(() => {
                try { f.contentWindow.focus(); f.contentWindow.print(); }
                catch (e) { window.open(src, '_blank'); }
                if (alSalir) alSalir();
                setTimeout(() => { f.remove(); URL.revokeObjectURL(src); }, 60000);
            }, 1000);
            f.src = src;
            (document.getElementById('gb-print-frames') || document.body).appendChild(f);
        };

        const gbEstacion = () => window.Livewire.all().find(x => (x.name || '').includes('EstacionEmpaque'));

        // Lo último escaneado: se confirma ESE pedido. La guía sale cuando el ERP
        //   responde que cerró (empaque-imprimir), nunca antes (15-dic-2026). Como la
        //   guía espera a la ubicación, si la regla no la exige se espera poco.
        window.addEventListener('empaque-completo', (e) => {
            const d = (e.detail && e.detail.pedido !== undefined) ? e.detail : (e.detail?.[0] || {});
            const c = gbEstacion();
            if (c && d.pedido) window.gbUbicacion({{ setting('empaque.gps_obligatorio', false) ? 8000 : 3000 }}).then(g => c.$wire.confirmarYSiguiente(g, d.pedido));
        });

        // El empaque cerró, o alguien pidió la guía con un botón.
        window.addEventListener('empaque-imprimir', (e) => {
            const d = (e.detail && e.detail.sticker !== undefined) ? e.detail : (e.detail?.[0] || {});
            if (d.sticker) window.gbImprimirSticker(d.sticker, () => gbEstacion()?.$wire.guiaImpresa(d.pedido, d.origen));
        });

        // Ubicación del equipo para la trazabilidad. Nunca rechaza: si se niega
        // el permiso o no hay GPS, manda el motivo y el servidor decide.
        window.gbUbicacion = window.gbUbicacion || function (timeoutMs = 8000) {
            return new Promise((resolve) => {
                if (!navigator.geolocation) return resolve({ estado: 'no_disponible' });
                navigator.geolocation.getCurrentPosition(
                    (p) => resolve({ estado: 'ok', lat: p.coords.latitude, lng: p.coords.longitude, precision: Math.round(p.coords.accuracy) }),
                    (e) => resolve({ estado: e && e.code === 1 ? 'denegado' : 'no_disponible' }),
                    { enableHighAccuracy: true, timeout: timeoutMs, maximumAge: 60000 },
                );
            });
        };

        // === Voz TTS en español para operador (manos-libres) ===
        // Elige explícitamente una voz es-* para evitar que Windows lea en inglés
        let vozEs = null;
        const cargarVozEs = () => {
            if (!('speechSynthesis' in window)) return;
            const voces = window.speechSynthesis.getVoices();
            vozEs = voces.find(v => v.lang === 'es-CO')
                 || voces.find(v => v.lang === 'es-MX')
                 || voces.find(v => v.lang === 'es-US')
                 || voces.find(v => v.lang && v.lang.startsWith('es'))
                 || null;
        };
        if ('speechSynthesis' in window) {
            cargarVozEs();
            window.speechSynthesis.onvoiceschanged = cargarVozEs;
        }

        const hablar = (texto, {tasa = 1.1, tono = 1} = {}) => {
            if (window.gbEmpaqueMute) return;
            if (!('speechSynthesis' in window)) return;
            try {
                const u = new SpeechSynthesisUtterance(texto);
                if (vozEs) u.voice = vozEs;
                u.lang = 'es-CO';
                u.rate = tasa;
                u.pitch = tono;
                u.volume = 1;
                window.speechSynthesis.cancel();
                window.speechSynthesis.speak(u);
            } catch (e) {}
        };

        // === Flash borde del panel del escáner (verde/amarillo/rojo) ===
        const flashPanel = (color) => {
            const panel = document.querySelector('[data-scanner-panel]');
            if (!panel) return;
            panel.style.transition = 'border-color .18s, box-shadow .18s';
            panel.style.borderColor = color;
            panel.style.boxShadow = `0 0 32px ${color}66`;
            setTimeout(() => {
                panel.style.borderColor = '';
                panel.style.boxShadow = '';
            }, 500);
        };

        // === Confeti minimalista con throttle diario (cada 5° empaque del DÍA, reset a medianoche) ===
        const hoyKey = 'gb.confeti.' + new Date().toISOString().slice(0, 10);
        // Limpiar contadores de días previos
        Object.keys(localStorage).filter(k => k.startsWith('gb.confeti.') && k !== hoyKey).forEach(k => localStorage.removeItem(k));
        let confetiContador = parseInt(localStorage.getItem(hoyKey) || '0');
        const dispararConfeti = () => {
            if (window.gbEmpaqueMute) return;
            confetiContador++;
            localStorage.setItem(hoyKey, confetiContador);
            // Solo en milestones del día: cada 5 empaques (5, 10, 15…).
            if (confetiContador % 5 !== 0) return;

            const emojis = ['🎉','🎊','✨','🎁','⭐','💛'];
            const box = document.createElement('div');
            box.style.cssText = 'position:fixed;top:0;left:0;right:0;bottom:0;pointer-events:none;z-index:9999;overflow:hidden;';
            for (let i = 0; i < 40; i++) {
                const s = document.createElement('span');
                s.textContent = emojis[Math.floor(Math.random() * emojis.length)];
                s.style.cssText = `position:absolute;top:-40px;left:${Math.random()*100}%;font-size:${18+Math.random()*22}px;transition:transform 2s ease-out,opacity 2s;opacity:1;`;
                box.appendChild(s);
                requestAnimationFrame(() => {
                    s.style.transform = `translateY(${window.innerHeight+80}px) rotate(${Math.random()*720-360}deg)`;
                    s.style.opacity = '0';
                });
            }
            document.body.appendChild(box);
            setTimeout(() => box.remove(), 2200);
        };

        window.addEventListener('empaque-scan', (e) => {
            const s = e.detail.sonido || e.detail[0]?.sonido;
            const mensaje = e.detail.mensaje || e.detail[0]?.mensaje || '';

            // Re-audit DR-α UX (UX-C1) · SINGLETON AudioContext.
            //   Antes: `new AudioContext()` en CADA scan. Chrome/Edge tapan
            //   a los 6 contextos abiertos y el beep desaparece silenciosamente
            //   sin error. Ahora reutilizamos un ctx global (`window.__gbAudioCtx`)
            //   creado una sola vez y reactivado si está suspendido (autoplay policy).
            if (! window.gbEmpaqueMute) {
                try {
                    if (! window.__gbAudioCtx) {
                        window.__gbAudioCtx = new (window.AudioContext || window.webkitAudioContext)();
                    }
                    const ctx = window.__gbAudioCtx;
                    if (ctx.state === 'suspended') ctx.resume();
                    const osc = ctx.createOscillator();
                    const gain = ctx.createGain();
                    osc.connect(gain); gain.connect(ctx.destination);
                    osc.type = 'sine';
                    if (s === 'ok') { osc.frequency.value = 880; gain.gain.setValueAtTime(0.2, ctx.currentTime); }
                    else if (s === 'warn') { osc.frequency.value = 440; gain.gain.setValueAtTime(0.2, ctx.currentTime); }
                    else { osc.frequency.value = 220; gain.gain.setValueAtTime(0.3, ctx.currentTime); }
                    osc.start();
                    gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.25);
                    osc.stop(ctx.currentTime + 0.25);
                } catch (e) {}
            }

            // 2. Flash visual del panel
            flashPanel(s === 'ok' ? '#10b981' : (s === 'warn' ? '#f59e0b' : '#ef4444'));

            // 3. Voz: solo para OK+empaque completado (evita ruido excesivo)
            if (mensaje.startsWith('✅')) {
                hablar(mensaje.replace(/[✅✓]/g, '').trim());
                dispararConfeti();
            } else if (s === 'ok' && mensaje.includes('abierto')) {
                hablar('Pedido abierto');
            } else if (s === 'error') {
                hablar('Error');
            }

            // 4. Foco de vuelta al input
            setTimeout(() => {
                const inp = document.querySelector('input[wire\\:model="codigo"]');
                if (inp) inp.focus({ preventScroll: true });
            }, 100);
        });

        // Autofocus permanente
        setInterval(() => {
            const inp = document.querySelector('input[wire\\:model="codigo"]');
            if (inp && document.activeElement !== inp
                // La búsqueda del panel del corte se queda con el foco mientras se escribe.
                && !document.activeElement?.closest('[data-gb-propio-foco]')
                && !document.querySelector('.fi-modal-window')
                && document.getElementById('modal-camara')?.style.display !== 'flex'
                && !(window.gbCamaraCodigos && window.gbCamaraCodigos.abierta())) {
                inp.focus({ preventScroll: true });
            }
        }, 2000);

        // === Cámara webcam para foto del paquete (con fallback file) ===
        let camStream = null;

        const mostrarModoFallback = (mensaje) => {
            document.getElementById('cam-video').style.display = 'none';
            document.getElementById('btn-capturar').style.display = 'none';
            const errBox = document.getElementById('cam-error');
            const errMsg = document.getElementById('cam-error-msg');
            errMsg.textContent = mensaje;
            errBox.style.display = 'block';
        };
        const resetModalCam = () => {
            document.getElementById('cam-video').style.display = '';
            document.getElementById('btn-capturar').style.display = '';
            document.getElementById('cam-error').style.display = 'none';
        };

        window.abrirCamara = async () => {
            const modal = document.getElementById('modal-camara');
            const video = document.getElementById('cam-video');
            resetModalCam();
            modal.style.display = 'flex';
            try {
                if (! (navigator.mediaDevices && navigator.mediaDevices.getUserMedia)) {
                    mostrarModoFallback('Tu navegador no expone la API de cámara. Usá el botón "Subir foto desde archivo".');
                    return;
                }
                camStream = await navigator.mediaDevices.getUserMedia({
                    video: { facingMode: 'environment', width: {ideal: 1280}, height: {ideal: 960} },
                    audio: false,
                });
                video.srcObject = camStream;
            } catch (err) {
                mostrarModoFallback('Motivo: ' + (err.message || err.name) + '. Podés subir la foto desde archivo (o desde la cámara de tu celu).');
            }
        };
        window.cerrarCamara = () => {
            document.getElementById('modal-camara').style.display = 'none';
            if (camStream) { camStream.getTracks().forEach(t => t.stop()); camStream = null; }
        };
        window.capturarFoto = () => {
            const video = document.getElementById('cam-video');
            const canvas = document.getElementById('cam-canvas');
            if (! video.videoWidth) return;
            canvas.width = video.videoWidth;
            canvas.height = video.videoHeight;
            canvas.getContext('2d').drawImage(video, 0, 0);
            const dataUri = canvas.toDataURL('image/jpeg', 0.82);
            const c = window.Livewire.all().find(x => (x.name || '').includes('EstacionEmpaque'));
            if (c) c.$wire.call('guardarFoto', dataUri).then(() => window.cerrarCamara());
        };
        // Fallback: input type=file (funciona en cualquier dispositivo, en móvil abre la cámara nativa)
        window.subirFotoArchivo = (evt) => {
            const file = evt.target.files && evt.target.files[0];
            if (!file) return;
            if (file.size > 3_000_000) {
                alert('La foto pesa más de 3MB — comprimila o tomá otra.');
                return;
            }
            const reader = new FileReader();
            reader.onload = () => {
                const c = window.Livewire.all().find(x => (x.name || '').includes('EstacionEmpaque'));
                if (c) c.$wire.call('guardarFoto', reader.result).then(() => window.cerrarCamara());
            };
            reader.readAsDataURL(file);
        };
    </script>

    {{-- Al cerrar la pestaña, el pedido abierto queda libre (1-dic-2026, Samuel: los
         pedidos quedaban tomados a nombre de quien cerró y nadie más los veía).
         `pagehide` también salta al recargar: ahí también se suelta, y lo
         escaneado de ese pedido hay que volverlo a escanear (decidido así).
         `sendBeacon` sale aunque la pestaña ya se esté cerrando. --}}
    <script>
        (function () {
            if (window.__gbSoltarAlCerrar) return;
            window.__gbSoltarAlCerrar = true;
            window.addEventListener('pagehide', function () {
                const c = window.Livewire && window.Livewire.all().find(x => (x.name || '').includes('EstacionEmpaque'));
                const pedidoId = c ? c.$wire.pedidoActivoId : null;
                if (!pedidoId || !navigator.sendBeacon) return;
                const datos = new FormData();
                datos.append('_token', @js(csrf_token()));
                datos.append('pedido_id', pedidoId);
                navigator.sendBeacon(@js(route('dropi.empaque.soltar')), datos);
            });
        })();
    </script>
</x-filament-panels::page>
