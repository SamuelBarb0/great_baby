{{-- Los soportes que ya tiene un gasto (voucher, recibo, factura). 15-dic-2026. --}}
@if ($gasto->adjuntos)
    <ul style="display:flex;flex-direction:column;gap:.35rem;">
        @foreach ($gasto->adjuntos as $i => $ruta)
            <li>
                <a href="{{ route('gastos.soporte', ['gasto' => $gasto->id, 'i' => $i], false) }}" target="_blank"
                   style="color:#2563eb;text-decoration:underline;">Ver soporte {{ $i + 1 }} ({{ strtoupper(pathinfo($ruta, PATHINFO_EXTENSION)) }})</a>
            </li>
        @endforeach
    </ul>
@else
    <p style="font-size:.875rem;color:#6b7280;">Este gasto todavía no tiene voucher.</p>
@endif
