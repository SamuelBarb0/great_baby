{{-- «¿Por qué no sale?» (14-dic-2026): qué pasa con una referencia, una guía o una orden, y cómo arreglarlo. --}}
<x-filament-panels::page>
    @php
        $borde = 'border:1px solid rgba(148,163,184,.3);';
        $tonos = [
            'rojo' => ['#dc2626', 'heroicon-o-x-circle', 'No sale por esto'],
            'ambar' => ['#d97706', 'heroicon-o-exclamation-triangle', 'Ojo con esto'],
            'verde' => ['#059669', 'heroicon-o-check-circle', 'Bien'],
            'gris' => ['#6b7280', 'heroicon-o-information-circle', 'Para saber'],
        ];
        $hayTexto = mb_strlen(trim($buscar)) >= 2;
    @endphp

    <div style="display:grid;gap:1rem;max-width:60rem;">
        <x-filament::input.wrapper prefix-icon="heroicon-o-magnifying-glass">
            <x-filament::input type="search" wire:model.live.debounce.500ms="buscar" aria-label="Referencia, guía u orden"
                placeholder="Escribe o escanea: referencia, nombre, guía o número de orden" autofocus />
        </x-filament::input.wrapper>

        {{-- Lo que se fue en paquetes sin bajar del inventario (15-dic-2026). --}}
        @if(! $hayTexto && \App\Modules\Dropi\Filament\Pages\SalioSinDescontarDropi::canAccess() && ($sinDescontar = \App\Modules\Dropi\Filament\Pages\SalioSinDescontarDropi::unidades()) > 0)
            <div style="display:flex;flex-wrap:wrap;gap:.6rem 1rem;align-items:center;justify-content:space-between;padding:1rem;border-radius:.75rem;{{ $borde }}">
                <div style="font-size:.98rem;font-weight:600;flex:1 1 20rem;">{{ number_format($sinDescontar, 0, ',', '.') }} {{ $sinDescontar === 1 ? 'unidad salió' : 'unidades salieron' }} en paquetes sin bajar del inventario.</div>
                <x-filament::button tag="a" size="sm" :href="\App\Modules\Dropi\Filament\Pages\SalioSinDescontarDropi::getUrl()">Revisar lo que salió sin descontar</x-filament::button>
            </div>
        @endif

        @if(! $hayTexto)
            <div style="font-size:.95rem;opacity:.85;">
                Te dice qué está pasando y te lleva a donde se arregla. Sirve para:
                <ul style="margin:.5rem 0 0 1.2rem;list-style:disc;display:grid;gap:.25rem;">
                    <li>una <b>referencia</b> que no aparece en la orden de compra, al empacar o en Dropi;</li>
                    <li>una <b>guía</b> o un <b>pedido</b> que no sale en el alistador ni en la pila de empaque.</li>
                </ul>
            </div>
        @endif

        <div wire:loading.delay wire:target="buscar, explicar" style="font-size:.9rem;opacity:.7;">Buscando…</div>

        @foreach($hayTexto ? $this->casos : [] as $n => $caso)
            <section wire:key="caso-{{ $n }}-{{ md5($caso['titulo']) }}" style="padding:1rem;border-radius:.75rem;{{ $borde }}display:grid;gap:.75rem;">
                <div>
                    <h2 style="font-size:1.1rem;font-weight:800;overflow-wrap:anywhere;">{{ $caso['titulo'] }}</h2>
                    @if($caso['detalle'] !== '')
                        <div style="font-size:.9rem;opacity:.8;overflow-wrap:anywhere;">{{ $caso['detalle'] }}</div>
                    @endif
                </div>

                @foreach($caso['hallazgos'] as $i => $h)
                    @php [$color, $icono, $lectura] = $tonos[$h['tono']]; @endphp
                    <div style="display:flex;flex-wrap:wrap;gap:.6rem 1rem;align-items:center;justify-content:space-between;padding-top:.75rem;border-top:1px solid rgba(148,163,184,.2);">
                        <div style="display:flex;gap:.6rem;flex:1 1 20rem;min-width:0;">
                            <span role="img" aria-label="{{ $lectura }}" style="flex:none;color:{{ $color }};">
                                <x-filament::icon :icon="$icono" style="width:1.4rem;height:1.4rem;" />
                            </span>
                            <div style="min-width:0;">
                                <div style="font-size:.98rem;font-weight:600;overflow-wrap:anywhere;">{{ $h['que'] }}</div>
                                @if($h['hacer'])
                                    <div style="font-size:.92rem;opacity:.85;">{{ $h['hacer'] }}</div>
                                @endif
                                @if($h['boton'] && ! $h['boton']['puede'])
                                    <div style="font-size:.85rem;opacity:.7;">«{{ $h['boton']['texto'] }}» no está en tus permisos: pásale este aviso a la oficina.</div>
                                @endif
                            </div>
                        </div>
                        @if($h['boton'] && $h['boton']['puede'])
                            @if(isset($h['boton']['url']))
                                <x-filament::button tag="a" size="sm" :color="$i === 0 ? 'primary' : 'gray'" :href="$h['boton']['url']">{{ $h['boton']['texto'] }}</x-filament::button>
                            @elseif(isset($h['boton']['explicar']))
                                <x-filament::button size="sm" color="gray" wire:click="explicar({{ \Illuminate\Support\Js::from($h['boton']['explicar']) }})">{{ $h['boton']['texto'] }}</x-filament::button>
                            @else
                                {{ ($this->{$h['boton']['accion'] . 'Action'})($h['boton']['datos']) }}
                            @endif
                        @endif
                    </div>
                @endforeach

                @if($caso['colores'])
                    <details style="padding-top:.75rem;border-top:1px solid rgba(148,163,184,.2);">
                        <summary style="cursor:pointer;font-size:.92rem;font-weight:600;min-height:1.75rem;">Ver por color ({{ count($caso['colores']) }})</summary>
                        <div style="overflow-x:auto;">
                            <table style="width:100%;border-collapse:collapse;font-size:.9rem;font-variant-numeric:tabular-nums;">
                                <thead>
                                    <tr style="text-align:right;">
                                        <th style="padding:.4rem .5rem;text-align:left;">Color</th>
                                        <th style="padding:.4rem .5rem;">En bodega</th>
                                        <th style="padding:.4rem .5rem;">Ya pedidas</th>
                                        <th style="padding:.4rem .5rem;">En Dropi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($caso['colores'] as $c)
                                        <tr style="text-align:right;border-top:1px solid rgba(148,163,184,.15);">
                                            <td style="padding:.4rem .5rem;text-align:left;">{{ $c['color'] }}</td>
                                            <td style="padding:.4rem .5rem;">{{ $c['hay'] }}</td>
                                            <td style="padding:.4rem .5rem;">{{ $c['pedidas'] }}</td>
                                            <td style="padding:.4rem .5rem;">{{ $c['dropi'] ?? '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </details>
                @endif
            </section>
        @endforeach
    </div>
</x-filament-panels::page>
