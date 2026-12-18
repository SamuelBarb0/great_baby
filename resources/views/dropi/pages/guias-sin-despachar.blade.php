{{-- «Guías sin despachar» (15-dic-2026): lo que quedó de días anteriores, por causa y con responsable. --}}
<x-filament-panels::page>
    @php
        $borde = 'border:1px solid rgba(148,163,184,.3);';
        $causas = \App\Modules\Dropi\Services\GuiasSinDespachar::CAUSAS;
        $max = $this::MAX_EN_PANTALLA;
        // «Empacar» abre la estación con esa guía (bodega, 18-dic-2026).
        $empacables = \App\Modules\Dropi\Filament\Pages\EstacionEmpaque::canAccess()
            ? [\App\Modules\Dropi\Services\GuiasSinDespachar::SIN_EMPACAR, \App\Modules\Dropi\Services\GuiasSinDespachar::SIN_SALDO] : [];
        $nombres = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    @endphp

    <div style="display:grid;gap:1rem;">
        {{-- Cada causa es un filtro: se toca para ver sólo las suyas. --}}
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(13rem,1fr));gap:.75rem;">
            @foreach($causas as $clave => [$que, $quien, $hacer])
                @php
                    $c = $porCausa[$clave] ?? ['n' => 0, 'dias' => 0];
                    $activa = $causa === $clave;
                    $espera = $clave === \App\Modules\Dropi\Services\GuiasSinDespachar::ESPERA_CORTE;
                @endphp
                <button type="button" wire:click="verCausa('{{ $clave }}')" aria-pressed="{{ $activa ? 'true' : 'false' }}"
                    style="text-align:left;padding:.9rem 1rem;border-radius:.75rem;cursor:pointer;display:grid;gap:.2rem;align-content:start;{{ $activa ? 'border:2px solid #d97706;' : $borde }}">
                    <span style="font-size:1.6rem;font-weight:800;line-height:1.1;">{{ $c['n'] }}</span>
                    <span style="font-size:.95rem;font-weight:600;">{{ $que }}</span>
                    <span style="font-size:.85rem;opacity:.8;">Le toca a: {{ $quien }}</span>
                    @if($espera)
                        <span style="font-size:.85rem;opacity:.8;">No cuentan como atrasadas</span>
                    @elseif($c['n'] > 0)
                        <span style="font-size:.85rem;opacity:.8;">La más vieja: {{ $c['dias'] }} {{ $c['dias'] === 1 ? 'día' : 'días' }}</span>
                    @endif
                </button>
            @endforeach
        </div>

        <div style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:center;">
            <div style="flex:1 1 16rem;">
                <x-filament::input.wrapper prefix-icon="heroicon-o-magnifying-glass">
                    <x-filament::input type="search" wire:model.live.debounce.500ms="buscar" aria-label="Guía, orden, producto o transportadora" placeholder="Guía, orden, producto o transportadora" />
                </x-filament::input.wrapper>
            </div>
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="mes" aria-label="Mes">
                    <option value="">Todos los meses</option>
                    @foreach($meses as $m)
                        <option value="{{ $m }}">{{ ucfirst($nombres[(int) substr($m, 5) - 1]) }} {{ substr($m, 0, 4) }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <label style="display:flex;gap:.5rem;align-items:center;font-size:.95rem;">
                Hasta el corte
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="hasta">
                        <option value="">Sin los de hoy</option>
                        @foreach($cortes as $id => $etiqueta)
                            <option value="{{ $id }}">{{ $etiqueta }}</option>
                        @endforeach
                        <option value="{{ \App\Modules\Dropi\Services\GuiasSinDespachar::TODOS }}">Todos, también los de hoy</option>
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
            @php $filtros = array_filter(['causa' => $causa, 'mes' => $mes, 'buscar' => $buscar, 'hasta' => $hasta]); @endphp
            <x-filament::button tag="a" icon="heroicon-o-printer" target="_blank"
                :href="route('dropi.sin-despachar.pdf', $filtros)">Imprimir / PDF</x-filament::button>
            <x-filament::button tag="a" color="gray" icon="heroicon-o-arrow-down-tray"
                :href="route('dropi.sin-despachar.excel', $filtros)">Excel</x-filament::button>
        </div>

        <div style="font-size:.9rem;opacity:.8;">
            {{ $causa === \App\Modules\Dropi\Services\GuiasSinDespachar::ESPERA_CORTE ? $filas->count() : $filas->count().' de '.$total }}{{ $causa !== '' ? ' · '.$causas[$causa][0].': '.$causas[$causa][2] : '' }}
            @if($leido) · Leído de Dropi {{ $leido->isToday() ? 'hoy a las '.$leido->format('g:i a') : 'el '.$leido->format('d/m g:i a') }} @endif
        </div>

        @if($filas->isEmpty())
            <div style="padding:2rem 1rem;text-align:center;border-radius:.75rem;{{ $borde }}">
                {{ $total === 0 && $buscar === '' && $mes === '' ? 'No quedó nada atrasado de días anteriores.' : 'Ninguna guía con estos filtros.' }}
            </div>
        @else
            <div style="overflow-x:auto;border-radius:.75rem;{{ $borde }}">
                <table style="width:100%;border-collapse:collapse;font-size:.92rem;">
                    <thead>
                        <tr style="text-align:left;">
                            @foreach(['Días', 'Guía', 'Productos', 'Qué pasó', 'Le toca a', 'Corte', ...($empacables ? [''] : [])] as $t)
                                <th scope="col" style="padding:.6rem .75rem;white-space:nowrap;font-weight:700;">{{ $t }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($filas->take($max) as $f)
                            <tr wire:key="g-{{ $f['id'] }}" style="border-top:1px solid rgba(148,163,184,.2);vertical-align:top;">
                                <td style="padding:.6rem .75rem;white-space:nowrap;">
                                    <b style="font-size:1.05rem;{{ $f['dias'] >= 3 ? 'color:#dc2626;' : '' }}">{{ $f['dias'] }}</b>
                                    <div style="font-size:.82rem;opacity:.75;">{{ $f['desde']->format('d/m') }}</div>
                                </td>
                                <td style="padding:.6rem .75rem;white-space:nowrap;">
                                    <a href="{{ \App\Modules\Dropi\Filament\Pages\PorQueNoSaleDropi::getUrl(['buscar' => $f['guia'] ?: $f['orden']]) }}" style="font-weight:700;text-decoration:underline;">{{ $f['guia'] ?: 'Sin guía' }}</a>
                                    <div style="font-size:.82rem;opacity:.75;">Orden {{ $f['orden'] }} · {{ $f['transportadora'] }}</div>
                                </td>
                                <td style="padding:.6rem .75rem;min-width:14rem;">{{ $f['productos'] }}</td>
                                <td style="padding:.6rem .75rem;min-width:14rem;">
                                    <b>{{ $causas[$f['causa']][0] }}</b>
                                    @if($f['detalle'] !== '')<div style="font-size:.86rem;opacity:.85;">{{ $f['detalle'] }}</div>@endif
                                </td>
                                <td style="padding:.6rem .75rem;">{{ $causas[$f['causa']][1] }}</td>
                                <td style="padding:.6rem .75rem;white-space:nowrap;">{{ $f['corte'] ?: '—' }}</td>
                                @if($empacables)
                                    <td style="padding:.6rem .75rem;white-space:nowrap;">
                                        @if(in_array($f['causa'], $empacables, true))
                                            <x-filament::button tag="a" size="sm" :href="\App\Modules\Dropi\Filament\Pages\EstacionEmpaque::urlDelPedido($f['id'])" :aria-label="'Empacar la guía '.$f['guia']">Empacar</x-filament::button>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if($filas->count() > $max)
                <div style="font-size:.9rem;opacity:.8;">Se ven las {{ $max }} más viejas. El PDF y el Excel las traen todas.</div>
            @endif
        @endif
    </div>
</x-filament-panels::page>
