<x-filament-panels::page>
    {{-- Recepción de devoluciones (3-dic-2026), pensada para ser simple:
         guía → marcar lo que llegó (pistola o «Recibido») → Registrar → siguiente guía.
         El cursor lo mueve el servidor con «devolucion-enfocar»; el sonido, con «devolucion-sonido». --}}
    @php
        $campo = 'width:100%;padding:.75rem;border:1px solid rgba(156,163,175,.4);border-radius:.5rem;background:transparent;';
        $gris = 'color:#9ca3af;';
    @endphp
    <div
        style="max-width:46rem;"
        x-data="{
            enfocar(campo) { $nextTick(() => { const el = document.getElementById('dev-' + campo); if (el) { el.focus(); if (el.select) el.select(); } }) },
            beep(tipo) {
                const [freq, dur, onda] = { ok: [880, 100, 'sine'], warn: [440, 140, 'square'], error: [220, 260, 'square'] }[tipo] ?? [880, 100, 'sine'];
                try {
                    const ctx = new (window.AudioContext || window.webkitAudioContext)();
                    const o = ctx.createOscillator(), g = ctx.createGain();
                    o.type = onda; o.frequency.value = freq; g.gain.value = 0.15;
                    o.connect(g); g.connect(ctx.destination); o.start();
                    setTimeout(() => { o.stop(); ctx.close(); }, dur);
                } catch (e) {}
            },
        }"
        x-init="enfocar(@js($pedido ? ($recibidos ? 'producto' : 'registrar') : 'guia'))"
        x-on:devolucion-enfocar.window="enfocar($event.detail.campo)"
        x-on:devolucion-sonido.window="beep($event.detail.tipo)"
    >
        <p style="margin:0 0 1rem;font-size:.875rem;{{ $gris }}">
            Hoy: <strong style="color:inherit;">{{ $this->registradasHoy() }}</strong> recibidas ·
            Por recibir: <strong style="color:inherit;">{{ number_format($this->vienenDeVuelta(), 0, ',', '.') }}</strong>
        </p>

        @if($ultimaRegistrada)
            @php($u = $ultimaRegistrada)
            @php($ojo = $u['faltan'] || $u['sin_salida'])
            <div role="status" style="margin-bottom:1rem;padding:.75rem 1rem;border-radius:.5rem;border-left:4px solid {{ $ojo ? '#d97706' : '#059669' }};background:{{ $ojo ? 'rgba(217,119,6,.1)' : 'rgba(5,150,105,.1)' }};">
                <strong>✓ Guía {{ $u['guia'] }} registrada</strong> · {{ $u['recibidas'] }} de {{ $u['esperadas'] }} unidades
                @if($u['faltan'])<div style="font-size:.875rem;margin-top:.25rem;">Faltaron {{ $u['faltan'] }}: quedó anotado.</div>@endif
                @if($u['sin_salida'])<div style="font-size:.875rem;margin-top:.25rem;">Su salida ya se había reversado: no se sumó al inventario.</div>@endif
            </div>
        @endif

        <form wire:submit="registrar">
            <x-filament::section>
                <label for="dev-guia" style="display:block;font-weight:600;margin-bottom:.5rem;">Escanea la guía de la caja</label>
                <input id="dev-guia" type="text" wire:model="guia" wire:keydown.enter.prevent="buscarGuia" autocomplete="off"
                       placeholder="Guía o número de orden de Dropi"
                       style="{{ $campo }}font-family:ui-monospace,monospace;font-size:1.15rem;">
                @if($aviso)
                    <div role="alert" style="margin-top:.5rem;font-weight:600;color:#dc2626;">✖ {{ $aviso }}</div>
                @endif
            </x-filament::section>

            @if($pedido)
                @php($renglones = $this->porEscanear())
                @php($esp = array_sum(array_column($renglones, 'esperadas')))
                @php($rec = array_sum($recibidos))

                <x-filament::section style="margin-top:1rem;">
                    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;gap:.5rem;align-items:baseline;">
                        <div>
                            <strong>{{ $pedido->cliente_nombre }}</strong>
                            <span style="{{ $gris }}"> · {{ $pedido->cliente_ciudad }} · {{ $pedido->transportadora }}</span>
                        </div>
                        @if($renglones)
                            <span style="display:flex;gap:.75rem;align-items:baseline;">
                                <strong style="font-size:1.1rem;color:{{ $rec === $esp ? '#059669' : '#d97706' }};">{{ $rec }} de {{ $esp }} llegaron</strong>
                                @if($rec < $esp)
                                    <button type="button" wire:click="marcarRecibido" style="font-size:.875rem;font-weight:600;color:#d97706;text-decoration:underline;">Llegó todo</button>
                                @endif
                            </span>
                        @endif
                    </div>

                    @if($this->sinSalidaEnKardex())
                        <p style="margin:.75rem 0 0;padding:.6rem .75rem;background:rgba(217,119,6,.12);border-radius:.5rem;font-size:.875rem;">
                            Su salida ya se había reversado en el inventario: se registra, pero no se suma otra vez.
                        </p>
                    @elseif($this->antesDelArranque())
                        <p style="margin:.75rem 0 0;padding:.6rem .75rem;background:rgba(5,150,105,.1);border-radius:.5rem;font-size:.875rem;">
                            Pedido de antes del arranque: lo que llegue se suma al inventario.
                        </p>
                    @endif

                    @if($renglones)
                        <label for="dev-producto" style="display:block;font-weight:600;margin:1rem 0 .5rem;">Escanea cada producto o toca «Recibido»</label>
                        <input id="dev-producto" type="text" wire:model="lectura" wire:keydown.enter.prevent="escanear" autocomplete="off"
                               placeholder="Código del producto" style="{{ $campo }}font-family:ui-monospace,monospace;">
                        @if($ultimaLectura)
                            <div style="margin-top:.5rem;font-weight:600;color:{{ str_starts_with($ultimaLectura, '✓') ? '#059669' : (str_starts_with($ultimaLectura, '⚠') ? '#d97706' : '#dc2626') }};">{{ $ultimaLectura }}</div>
                        @endif

                        <ul style="margin:.75rem 0 0;list-style:none;padding:0;">
                            @foreach($renglones as $clave => $r)
                                @php($listo = ($recibidos[$clave] ?? 0) === $r['esperadas'])
                                <li style="display:flex;align-items:center;gap:.75rem;padding:.6rem 0;border-bottom:1px solid rgba(156,163,175,.15);">
                                    <span style="flex:1;min-width:0;">
                                        <strong>{{ $r['nombre'] ?: $r['referencia'] }}</strong>
                                        <span style="display:block;font-size:.8rem;font-family:ui-monospace,monospace;{{ $gris }}">{{ $r['referencia'] }}</span>
                                    </span>
                                    <span style="min-width:3rem;text-align:center;font-weight:700;color:{{ $listo ? '#059669' : '#d97706' }};">{{ $recibidos[$clave] ?? 0 }}/{{ $r['esperadas'] }}</span>
                                    <button type="button" wire:click="marcarRecibido('{{ $clave }}')" aria-pressed="{{ $listo ? 'true' : 'false' }}"
                                            aria-label="{{ $listo ? 'Quitar recibido de' : 'Marcar recibido' }} {{ $r['referencia'] }}"
                                            style="min-width:8rem;min-height:2.5rem;padding:.4rem .9rem;border-radius:.5rem;font-weight:600;border:1px solid {{ $listo ? '#059669' : 'rgba(156,163,175,.5)' }};background:{{ $listo ? 'rgba(5,150,105,.12)' : 'transparent' }};color:{{ $listo ? '#059669' : 'inherit' }};">
                                        {{ $listo ? '✓ Recibido' : 'Recibido' }}
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    {{-- Lo normal es que vuelva bien: lo demás queda a un clic, no a la vista. --}}
                    <div style="margin-top:1rem;">
                        @if($cambiarDestino || $destino !== \App\Modules\Dropi\Enums\DestinoDevolucion::Reingreso->value)
                            <label for="dev-destino" style="display:block;font-weight:600;margin-bottom:.5rem;">¿Cómo llegó?</label>
                            <select id="dev-destino" wire:model.live="destino" style="{{ $campo }}">
                                @foreach(\App\Modules\Dropi\Enums\DestinoDevolucion::cases() as $d)
                                    <option value="{{ $d->value }}">{{ $d->label() }}</option>
                                @endforeach
                            </select>
                            <label for="dev-notas" style="display:block;font-weight:600;margin:.75rem 0 .5rem;">
                                Nota {{ $destino === 'no_llego_fisicamente' ? '(obligatoria: cómo se detectó)' : '(opcional)' }}
                            </label>
                            <textarea id="dev-notas" wire:model="notas" rows="2" maxlength="500" placeholder="Ej.: caja abierta, producto con manchas" style="{{ $campo }}"></textarea>
                        @else
                            <span style="font-size:.875rem;{{ $gris }}">Vuelve a la venta.</span>
                            <button type="button" wire:click="$set('cambiarDestino', true)" style="font-size:.875rem;font-weight:600;color:#d97706;text-decoration:underline;margin-left:.25rem;">
                                ¿Llegó dañado o no llegó?
                            </button>
                        @endif
                    </div>
                </x-filament::section>

                <div style="margin-top:1rem;">
                    <x-filament::button type="submit" id="dev-registrar" size="xl" wire:loading.attr="disabled" wire:target="registrar">
                        Registrar devolución
                    </x-filament::button>
                </div>
            @endif
        </form>
    </div>
</x-filament-panels::page>
