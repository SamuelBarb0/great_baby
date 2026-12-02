    {{-- Catálogo para clientes (2-dic-2026): estado y descargas. --}}
    @php
        $cc = $this->catalogoClientes;
        $ccEstado = $cc['estado']['estado'] ?? null;
        $ccArmando = in_array($ccEstado, ['en_cola', 'armando'], true);
        $ccRes = $cc['resumen'];
    @endphp
    @if($ccArmando || $ccEstado === 'error' || $ccRes)
        <div @if($ccArmando) wire:poll.5s @endif
             style="border:1px solid rgba(148,163,184,.3);border-radius:.75rem;padding:.75rem 1rem;display:flex;flex-wrap:wrap;gap:.75rem;align-items:center;justify-content:space-between;">
            <div style="font-size:.875rem;">
                <b>Catálogo para clientes</b>
                @if($ccArmando)
                    <span style="color:#f59e0b;"> · armando… bajando fotos de Dropi, tarda unos minutos.</span>
                @elseif($ccEstado === 'error')
                    <span style="color:#ef4444;"> · no se pudo armar: {{ $cc['estado']['mensaje'] ?? 'error' }}</span>
                @endif
                @if($ccRes)
                    <span style="color:#9ca3af;">
                        · {{ $ccRes['productos'] }} productos ({{ $ccRes['con_foto'] }} con foto)
                        · armado el {{ \Illuminate\Support\Carbon::parse($ccRes['armado_at'])->format('d/m/Y H:i') }}
                    </span>
                    @if(count($ccRes['fuera']))
                        <details style="margin-top:.35rem;">
                            <summary style="cursor:pointer;color:#9ca3af;font-size:.8rem;">{{ count($ccRes['fuera']) }} productos no entraron (sin stock o sin precio sugerido)</summary>
                            <ul style="margin:.35rem 0 0 1rem;font-size:.8rem;color:#9ca3af;list-style:disc;">
                                @foreach($ccRes['fuera'] as $f)
                                    <li>{{ $f['nombre'] }}@if($f['sku']) <span style="font-family:monospace;">({{ $f['sku'] }})</span>@endif — {{ $f['motivo'] }}</li>
                                @endforeach
                            </ul>
                        </details>
                    @endif
                @endif
            </div>
            @if($ccRes)
                <div style="display:flex;gap:.5rem;flex-wrap:wrap;">
                    <x-filament::button tag="a" size="sm" icon="heroicon-o-document-arrow-down" href="{{ route('dropi.catalogo-clientes.pdf') }}">Descargar PDF</x-filament::button>
                    <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-o-photo" href="{{ route('dropi.catalogo-clientes.fotos') }}">Descargar fotos (ZIP)</x-filament::button>
                </div>
            @endif
        </div>
    @endif
