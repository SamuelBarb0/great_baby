<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Fila de empaque</title>
    <style>
        @page { margin: 12mm 11mm; }
        * { box-sizing: border-box; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; color: #111; margin: 0; }
        h1 { font-size: 15pt; margin: 0 0 2px; color: #b45309; }
        .sub { color: #555; font-size: 9pt; }
        .totales { background: #f3f4f6; padding: 6px 10px; margin: 8px 0 4px; font-size: 9pt; }
        h2 { font-size: 10.5pt; margin: 12px 0 4px; padding: 4px 6px; background: #fef3c7; color: #78350f; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; padding: 4px 6px; font-size: 7.5pt; color: #6b7280; border-bottom: 1px solid #d1d5db; }
        td { padding: 4px 6px; border-bottom: 1px solid #e5e7eb; font-size: 8.5pt; vertical-align: top; }
        tr { page-break-inside: avoid; }
        .puesto { font-size: 12pt; font-weight: 700; text-align: center; }
        .guia { font-family: DejaVu Sans Mono, monospace; font-weight: 700; }
        .chico { font-size: 7.5pt; color: #6b7280; }
        .prod { margin: 0; padding: 0; list-style: none; }
        .prod li { margin-bottom: 2px; }
        .cant { font-weight: 700; }
        .rack { font-family: DejaVu Sans Mono, monospace; font-weight: 700; }
        .sin-rack { color: #991b1b; }
        .listo { width: 14px; height: 14px; border: 1.5px solid #374151; display: inline-block; }
        .footer { margin-top: 12px; padding-top: 6px; border-top: 1px solid #d1d5db; font-size: 7.5pt; color: #6b7280; }
    </style>
</head>
<body>
    <h1>GREAT BABY S.A.S.</h1>
    <div style="font-weight: 700; font-size: 11pt;">Fila de empaque · en el orden en que van a salir</div>
    <div class="sub">
        Generada {{ $generado->timezone('America/Bogota')->format('d/m/Y g:i a') }}@if($filtro) · {{ $filtro }}@endif
        · sin los que se están empacando en este momento
    </div>

    <div class="totales">
        <strong>{{ $total }}</strong> {{ $total === 1 ? 'pedido' : 'pedidos' }} · <strong>{{ $unidades }}</strong> unidades
        @if($tope) · son los primeros {{ $total }} de la fila @endif
    </div>

    @if($total === 0)
        <p style="margin-top: 16px;">No hay pedidos en la fila de empaque: llegan cuando se imprimen las guías.</p>
    @endif

    @foreach($bloques as $bloque)
        <h2>Pedidos {{ $bloque[0]['puesto'] }} al {{ $bloque[count($bloque) - 1]['puesto'] }}</h2>
        <table>
            <thead>
                <tr>
                    <th style="width: 6%;">#</th>
                    <th style="width: 22%;">Guía</th>
                    <th>Productos</th>
                    <th style="width: 15%;">Rack</th>
                    <th style="width: 6%;">Listo</th>
                </tr>
            </thead>
            <tbody>
                @foreach($bloque as $f)
                    @php($p = $f['pedido'])
                    <tr>
                        <td class="puesto">{{ $f['puesto'] }}</td>
                        <td>
                            <div class="guia">{{ $p->guia }}</div>
                            <div class="chico">{{ $p->transportadora }}@if($p->cliente_ciudad) · {{ $p->cliente_ciudad }}@endif</div>
                        </td>
                        <td>
                            <ul class="prod">
                                @foreach($f['productos'] as $it)
                                    <li><span class="cant">{{ $it['cantidad'] }} ×</span> {{ $it['nombre'] }}</li>
                                @endforeach
                            </ul>
                        </td>
                        <td>
                            <ul class="prod">
                                @foreach($f['productos'] as $it)
                                    <li class="{{ $it['rack'] ? 'rack' : 'sin-rack' }}">{{ $it['rack'] ?? 'sin ubicar' }}</li>
                                @endforeach
                            </ul>
                        </td>
                        <td><span class="listo"></span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endforeach

    <div class="footer">
        Lista de trabajo: la fila cambia cuando se imprimen guías nuevas. Con dos empacadores los pedidos salen en este orden, repartidos entre los dos.
        · Documento generado por el ERP GREAT BABY · MYTech Solutions S.A.S.
    </div>
</body>
</html>
