<?php

namespace App\Modules\Dropi\Actions;

use App\Modules\Dropi\Enums\EstadoEmpaque;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiPedidoItem;
use App\Modules\Dropi\Models\EmpaqueRegistro;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Support\CodigoCortoEtiqueta;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Procesa un escaneo desde la pistola de la estación de empaque.
 * Retorna un resultado tipado con qué hacer en el UI: abrir pedido, marcar item, error.
 */
class ProcesarEscaneoEmpaque
{
    use AsAction;

    /**
     * La variante o el producto agregado de un código escaneado (ya en
     * mayúsculas): el código de barras de la variante; si no, la REFERENCIA del
     * agregado (C-F2 R2: no tienen barcode propio, el operador escanea/tipea la
     * ref); si no, el código corto de la etiqueta cuyo código real no cabía en
     * el adhesivo (CodigoCortoEtiqueta), con las mismas reglas.
     *
     * @return array{0: ?ProductoVariante, 1: ?Producto}
     */
    public static function productoDelCodigo(string $codigo, bool $soloActivos = true): array
    {
        $agregado = fn () => Producto::query()
            ->where('desglose_stock', false)
            ->when($soloActivos, fn ($q) => $q->where('activo', true));

        $variante = ProductoVariante::where('codigo_barras', $codigo)->first();
        $producto = $variante ? null : $agregado()->where('referencia', $codigo)->first();
        // O por una de sus otras referencias (5-dic-2026, ver ProductoReferencia).
        $producto ??= $variante ? null : $agregado()
            ->whereHas('referenciasAlternas', fn ($q) => $q->where('referencia', $codigo))->first();

        if (! $variante && ! $producto && ($corto = CodigoCortoEtiqueta::leer($codigo))) {
            if ($corto['tipo'] === 'variante') {
                $variante = ProductoVariante::find($corto['id']);
            } else {
                $producto = $agregado()->whereKey($corto['id'])->first();
            }
        }

        return [$variante, $producto];
    }

    /**
     * @return array{
     *   tipo: 'pedido_abierto'|'variante_marcada'|'pedido_no_encontrado'|'variante_sin_pedido'|'variante_ya_marcada'|'otra_variante'|'escoger_reemplazo'|'error',
     *   mensaje: string,
     *   pedido_id?: int,
     *   variante_id?: int,
     *   sonido: 'ok'|'warn'|'error',
     * }
     */
    public function handle(string $codigo, ?int $pedidoActivoId, int $operarioId): array
    {
        // Re-audit DR-ε (FUNC-M5) · normalizar (upper+trim) — sync guarda UPPER.
        //   Pistolas mixed-case no matcheaban con `where('guia', ...)`.
        $codigo = strtoupper(trim($codigo));
        if ($codigo === '') {
            return ['tipo' => 'error', 'mensaje' => 'Código vacío', 'sonido' => 'error'];
        }

        return DB::transaction(function () use ($codigo, $pedidoActivoId, $operarioId) {
            // 1. ¿Es una guía de pedido?
            $pedido = DropiPedido::query()
                ->with(['items.variante.producto'])
                ->where(function ($q) use ($codigo) {
                    $q->where('guia', $codigo)->orWhere('dropi_orden_id', $codigo);
                })
                ->lockForUpdate()
                ->first();

            if ($pedido) {
                // Bloquear pedidos ya empacados/despachados/entregados/pagados (evita reapertura y duplicación de métricas).
                if (in_array($pedido->estado, [
                    EstadoPedidoDropi::Empacado,
                    EstadoPedidoDropi::Despachado,
                    EstadoPedidoDropi::Entregado,
                    EstadoPedidoDropi::Pagado,
                ], true)) {
                    // Escanear una guía ya empacada sirve de consulta (27-nov-2026): cuándo,
                    //   quién, y su guía a la mano para reimprimir.
                    $hecho = EmpaqueRegistro::where('pedido_id', $pedido->id)->where('estado', 'completado')
                        ->with('operario:id,name')->latest('fin_at')->first();
                    $cuando = $hecho?->fin_at ? ' ' . $hecho->fin_at->timezone('America/Bogota')->format('d/m g:i a') : '';
                    $quien = $hecho?->operario ? ' por ' . $hecho->operario->name : '';

                    return [
                        'tipo' => 'ya_empacado',
                        'mensaje' => "Ya está {$pedido->estado->label()}{$cuando}{$quien} · guía {$pedido->guia}.",
                        'pedido_id' => $pedido->id,
                        'reimprimir' => $pedido->stickerUrl() ? route('dropi.pedido.sticker', $pedido) : null,
                        'sonido' => 'warn',
                    ];
                }

                // Un pedido que no puede pasar a «Alistando» no se abre (9-dic-2026,
                //   video de bodega: la guía 36397408313, «Gestionado en Dropi» desde
                //   el arranque, reventaba la pantalla con «Error al cargar la página»).
                //   Cancelados, devoluciones y lo del flujo anterior: se dice por qué.
                if ($pedido->estado !== EstadoPedidoDropi::Alistando
                    && ! $pedido->estado->puedeIrA(EstadoPedidoDropi::Alistando, 'manual')) {
                    return [
                        'tipo' => 'error',
                        'mensaje' => "Pedido {$codigo} está «{$pedido->estado->label()}»: no se empaca aquí. Si sí va a salir, avísale a Samuel.",
                        'sonido' => 'error',
                    ];
                }

                // Rechazar guía sin ítems (empaque fantasma).
                $totalUnidades = (int) $pedido->items->sum(fn ($it) => $it->unidadesErp());
                if ($totalUnidades === 0) {
                    return [
                        'tipo' => 'error',
                        'mensaje' => "Pedido {$codigo} no tiene ítems — reportá a Aracely",
                        'sonido' => 'error',
                    ];
                }

                // Bloqueo de carrera: si ya hay un registro en curso por otro operario, aviso
                $enCurso = EmpaqueRegistro::where('pedido_id', $pedido->id)
                    ->where('estado', 'en_curso')
                    ->lockForUpdate()
                    ->first();

                if ($enCurso && $enCurso->operario_id !== $operarioId) {
                    return [
                        'tipo' => 'error',
                        'mensaje' => "Pedido {$codigo} lo está empacando otro operario.",
                        'sonido' => 'error',
                    ];
                }

                // Por consignación (reunión 9-dic, punto 5): el stock de Dropi lo
                //   puso Ara a mano; sin la OC recibida no hay qué empacar. Antes de
                //   abrir el empaque, para no dejar un registro en curso.
                if ($pedido->estado === EstadoPedidoDropi::PendienteInventario
                    && app(\App\Modules\Dropi\Services\ConsignacionDropi::class)->pedidoEsDeConsignacion($pedido)) {
                    return [
                        'tipo' => 'error',
                        'mensaje' => "Pedido {$codigo} es de consignación y no hay stock en el ERP: pide a la distribuidora y recibe la OC antes de empacarlo.",
                        'sonido' => 'error',
                    ];
                }

                // Un empaque anterior que quedó a medias (7-dic-2026, pedido 10808: se
                //   recargó con 1 de 2 en la bolsa y volvió a salir en 0 de 2). Si se
                //   soltó al cerrar o recargar, lo escaneado sigue contando.
                $anterior = $enCurso ? null : EmpaqueRegistro::where('pedido_id', $pedido->id)->latest('id')->first();
                $anterior = $anterior?->estado === EstadoEmpaque::Anulado ? $anterior : null;
                $conserva = $anterior?->notas === EmpaqueRegistro::NOTA_CONSERVA;
                $yaEscaneado = $conserva ? (int) $pedido->items->sum(fn ($it) => (int) ($it->cantidad_pickeada ?? 0)) : 0;

                // firstOrCreate para blindaje: aunque el lockForUpdate sobre dropi_pedidos
                // ya serializa, esto garantiza idempotencia si alguien bypassa el lock.
                EmpaqueRegistro::firstOrCreate(
                    ['pedido_id' => $pedido->id, 'estado' => 'en_curso'],
                    [
                        'operario_id' => $operarioId,
                        'inicio_at' => now(),
                        'items_totales' => $totalUnidades,
                        'items_escaneados' => $yaEscaneado,
                    ]
                );

                $sinStock = $pedido->estado === EstadoPedidoDropi::PendienteInventario;
                if ($sinStock && setting('dropi.exigir_stock_erp', false)) {
                    return [
                        'tipo' => 'error',
                        'mensaje' => "Pedido {$codigo} no tiene stock en el ERP: se empaca cuando llegue la mercancía.",
                        'sonido' => 'error',
                    ];
                }

                // Nadie lo estaba empacando (sin empaque en curso): un escaneo que
                //   quedó de antes no cuenta, o sale en «1/1 ✔» y se confirma sin
                //   escanear (24-nov-2026). Quien retoma su propio empaque lo conserva,
                //   y también lo soltado al cerrar o recargar la pestaña (7-dic-2026).
                if (! $enCurso && ! $conserva) {
                    $pedido->items()->update(['cantidad_pickeada' => 0, 'pickeado_at' => null, 'pickeado_por' => null]);
                    $pedido->load('items.variante.producto');
                }

                if ($pedido->estado !== EstadoPedidoDropi::Alistando) {
                    $pedido->transicionar(
                        EstadoPedidoDropi::Alistando,
                        'manual',
                        $operarioId,
                        ['origen' => 'estacion_pistola'],
                    );
                }

                // Que se note que ya se había empezado: puede haber una bolsa con su
                //   guía y parte de los productos (7-dic-2026).
                $yaEmpezado = '';
                if ($anterior && ($yaEscaneado > 0 || $anterior->items_escaneados > 0)) {
                    $hora = $anterior->inicio_at?->timezone('America/Bogota')->format('g:i a') ?? '';
                    $yaEmpezado = $yaEscaneado > 0
                        ? " · ⚠ Ya se había empezado a las {$hora}: van {$yaEscaneado} de {$totalUnidades}. Busca la bolsa con su guía y escanea sólo lo que falta."
                        : " · ⚠ Ya se había empezado a las {$hora} ({$anterior->items_escaneados} de {$anterior->items_totales}) y se soltó: revisa que no haya una bolsa con su guía antes de empacarlo.";
                }

                return [
                    'tipo' => 'pedido_abierto',
                    'mensaje' => "Pedido {$codigo} abierto — {$pedido->items->count()} " . ($pedido->items->count() === 1 ? 'ítem' : 'ítems') . ' para empacar'
                        . ($sinStock ? ' · ⚠ sin stock en el ERP: empácalo con la mercancía de la bodega' : '')
                        . $yaEmpezado,
                    'pedido_id' => $pedido->id,
                    'ya_empezado' => ltrim($yaEmpezado, ' ·'),
                    'sonido' => $yaEmpezado !== '' ? 'warn' : 'ok',
                ];
            }

            // 2. ¿Es un código de variante o de producto agregado? (necesita pedido activo)
            [$variante, $productoAgregado] = self::productoDelCodigo($codigo);

            if (! $variante && ! $productoAgregado) {
                return [
                    'tipo' => 'error',
                    'mensaje' => "Código {$codigo} no reconocido (ni variante ni producto agregado). ¿Está bien impresa la etiqueta?",
                    'sonido' => 'error',
                ];
            }

            if (! $pedidoActivoId) {
                $tipoSujeto = $variante ? 'variante' : 'producto agregado';
                return [
                    'tipo' => 'variante_sin_pedido',
                    'mensaje' => "Escaneaste un {$tipoSujeto} pero no hay pedido activo. Escanea primero la guía.",
                    'sonido' => 'warn',
                ];
            }

            $pedido = DropiPedido::with('items.variante')->lockForUpdate()->find($pedidoActivoId);

            // Ownership: si hay un registro en_curso de OTRO operario, bloquear
            $registroActivo = EmpaqueRegistro::where('pedido_id', $pedidoActivoId)
                ->where('estado', 'en_curso')
                ->first();
            if ($registroActivo && $registroActivo->operario_id !== $operarioId) {
                return [
                    'tipo' => 'error',
                    'mensaje' => "Otro operario está empacando este pedido.",
                    'sonido' => 'error',
                ];
            }

            // C-F2 R2 · Match polimórfico: buscar item por variante_id O producto_id.
            //   Con varias líneas del mismo producto (27-nov-2026: dos tallas de un
            //   zapato agrupado comparten código), la primera que falte; si todas
            //   están completas, la primera, para decir «ya está completo».
            $lineas = $variante
                ? ($pedido?->items->where('variante_id', $variante->id) ?? collect())
                : ($pedido?->items->filter(fn ($i) => $i->variante_id === null && $i->producto_id === $productoAgregado->id) ?? collect());
            $item = $lineas->first(fn ($i) => (int) ($i->cantidad_pickeada ?? 0) < $i->unidadesErp()) ?? $lineas->first();
            $etiquetaSujeto = $variante ? "La variante {$codigo}" : "El producto agregado {$productoAgregado->referencia}";

            if (! $item && $pedido && ($reemplazo = $this->proponerReemplazo($pedido, $codigo, $variante, $productoAgregado))) {
                return $reemplazo;
            }

            if (! $item) {
                return [
                    'tipo' => 'error',
                    'mensaje' => "{$etiquetaSujeto} no está en el pedido actual.",
                    // Para «🎁 Agregar como detalle».
                    'variante_id' => $variante?->id,
                    'producto_id' => $productoAgregado?->id,
                    'sonido' => 'error',
                ];
            }

            // Combo por piezas (7-dic-2026, bodega con el Combo de Sensorial): una
            //   pieza escaneada cuenta por el combo entero. Las piezas se recogen y
            //   van juntas en la bolsa; el inventario igual descuenta cada una.
            if ($item->combo_de_id !== null) {
                return $this->marcarCombo($item, $pedido, $operarioId, $variante, $productoAgregado);
            }

            // Recargar el item con lock para evitar race en el increment.
            $itemLocked = \App\Modules\Dropi\Models\DropiPedidoItem::where('id', $item->id)
                ->lockForUpdate()->first();
            // Packs (27-nov-2026): «X 2 CAJAS» se escanea 2 veces.
            $cantidadRequerida = $itemLocked->unidadesErp();
            $cantidadYa = (int) ($itemLocked->cantidad_pickeada ?? 0);

            // C-F2 R2 · Etiqueta polimórfica según el sujeto detectado.
            $nombreItem = $variante
                ? ($variante->producto?->nombre ?? 'producto')
                : ($productoAgregado?->nombre ?? 'producto agregado');

            if ($cantidadYa >= $cantidadRequerida) {
                $completo = "{$nombreItem} ya está completo ({$cantidadYa}/{$cantidadRequerida}).";
                // ¿Es otro igual, en lugar de algo que falta? (18-dic-2026, guía
                //   064109596428: dos patitos por un ojitos rosado y uno azul; el
                //   segundo patito se tomaba por repetido y no había cómo seguir).
                if ($reemplazo = $this->proponerReemplazo($pedido, $codigo, $variante, $productoAgregado, $completo)) {
                    return $reemplazo;
                }

                return [
                    'tipo' => 'variante_ya_marcada',
                    'mensaje' => $completo,
                    'variante_id' => $variante?->id,
                    'producto_id' => $productoAgregado?->id,
                    'sonido' => 'warn',
                ];
            }

            $itemLocked->cantidad_pickeada = $cantidadYa + 1;
            if ($itemLocked->cantidad_pickeada >= $cantidadRequerida) {
                $itemLocked->pickeado_at = now();
                $itemLocked->pickeado_por = $operarioId;
            }
            $itemLocked->save();
            $item = $itemLocked;

            EmpaqueRegistro::where('pedido_id', $pedido->id)
                ->where('estado', 'en_curso')
                ->where('operario_id', $operarioId)
                ->increment('items_escaneados');

            $restanteItem = $cantidadRequerida - $item->cantidad_pickeada;
            $sufijo = $restanteItem > 0 ? " (faltan {$restanteItem})" : '';

            // C-F2 R2 · Mensaje polimórfico para el operario en pantalla + audio.
            // En un agregado, el color que pidió el cliente en Dropi (la variación).
            $descColor = match (true) {
                (bool) $variante => " — {$variante->color_nombre}",
                filled(trim((string) $item->variacion)) => ' — ' . trim((string) $item->variacion),
                default => ' — AGREGADO (colores surtidos)',
            };
            return [
                'tipo' => 'variante_marcada',
                'mensaje' => "✓ {$nombreItem}{$descColor}{$sufijo}",
                'variante_id' => $variante?->id,
                'producto_id' => $productoAgregado?->id,
                'es_agregado' => (bool) $productoAgregado,
                'sonido' => 'ok',
            ];
        });
    }

    /**
     * Lo escaneado no está en el pedido: ¿va en lugar de algo que sí pide?
     *
     * Otro color del mismo producto (WhatsApp de la señora Lahida, 3-dic-2026) u
     * otro producto (nota de voz de bodega, 10-dic-2026: no hay ojitos azules y se
     * manda el patito azul). Sólo se reemplaza una línea sin nada escaneado; puede
     * estar vinculada a una variante o sólo al producto (pedido 10859), y ser la
     * pieza de un combo. Con una candidata se pregunta por ella; con varias se
     * muestran para escoger (16-dic-2026: mandaban un gimnasio por otro con dos
     * líneas sin escanear y salía «no está en el pedido actual»).
     *
     * Con `$completo`, lo escaneado sí está en el pedido pero ya se completó: se
     * dice primero, porque también puede ser la pistola que leyó dos veces.
     *
     * @return array<string, mixed>|null
     */
    private function proponerReemplazo(DropiPedido $pedido, string $codigo, ?ProductoVariante $variante, ?Producto $productoAgregado, ?string $completo = null): ?array
    {
        $productoVa = $variante ? $variante->producto : $productoAgregado;
        $productoDe = fn (DropiPedidoItem $i) => $i->variante?->producto ?? $i->producto;
        $esElMismo = fn (DropiPedidoItem $i) => (int) ($productoDe($i)?->id ?? 0) === (int) ($productoVa?->id ?? 0);
        $pideDe = fn (DropiPedidoItem $i) => trim(($productoDe($i)?->nombre ?? $i->producto_nombre ?? 'el producto')
            . ' ' . ($i->variante?->color_nombre ?: trim((string) $i->variacion)));

        $sinEscanear = $pedido->items->filter(fn (DropiPedidoItem $i) => $productoDe($i) !== null && ! $i->es_detalle
            && (int) ($i->cantidad_pickeada ?? 0) === 0);
        // Si el pedido lleva ese producto en otro color, es ése el que se cambia.
        $candidatas = $sinEscanear->filter($esElMismo)->values();
        $candidatas = $candidatas->isNotEmpty() ? $candidatas : $sinEscanear->values();
        if ($candidatas->isEmpty()) {
            return null;
        }

        $linea = $candidatas->first();
        $otroProducto = ! $esElMismo($linea);
        $base = [
            'otro_producto' => $otroProducto,
            'variante_id' => $variante?->id,
            'producto_id' => $variante ? null : $productoAgregado?->id,
            'codigo' => $codigo,
            'ya_completo' => $completo,
        ];
        $nombreVa = trim(($productoVa?->nombre ?? 'otro producto') . ' ' . ($variante?->color_nombre ?? ''));

        if ($candidatas->count() > 1) {
            return $base + [
                'tipo' => 'escoger_reemplazo',
                'mensaje' => $completo !== null
                    ? "{$completo} Si vas a enviar otro, ¿en lugar de cuál?"
                    : "{$nombreVa} no está en este pedido. Si lo vas a enviar, ¿en lugar de cuál?",
                'va' => $nombreVa,
                'opciones' => $candidatas->map(fn (DropiPedidoItem $i) => [
                    'item_id' => $i->id,
                    'pedia' => $pideDe($i),
                    'referencia' => $i->referenciaErp(),
                    'cantidad' => $i->unidadesErp(),
                    'combo' => $i->esPiezaDeCombo(),
                ])->all(),
                // Suena a error: casi siempre es que se tomó el producto que no era.
                'sonido' => 'error',
            ];
        }

        if ($completo !== null) {
            return $base + [
                'tipo' => 'otra_variante',
                'mensaje' => "{$completo} ¿Vas a enviar otro en lugar de {$pideDe($linea)}?",
                'item_id' => $linea->id,
                'pedia' => $pideDe($linea),
                'va' => "otro {$nombreVa}",
                'sonido' => 'warn',
            ];
        }

        // El mismo producto en otro color: basta con nombrar los colores.
        if (! $otroProducto && $variante && $linea->variante_id !== null) {
            $pedia = $linea->variante?->color_nombre ?: (trim((string) $linea->variacion) ?: 'otro color');

            return $base + [
                'tipo' => 'otra_variante',
                'mensaje' => "El pedido es {$productoVa->nombre} — {$pedia}. Escaneaste {$variante->color_nombre}. ¿Lo envías en su lugar?",
                'item_id' => $linea->id,
                'pedia' => $pedia,
                'va' => $variante->color_nombre,
                'sonido' => 'warn',
            ];
        }

        $pedia = $pideDe($linea);

        return $base + [
            'tipo' => 'otra_variante',
            'mensaje' => $otroProducto
                ? "El pedido es {$pedia}. Escaneaste {$nombreVa}, que es OTRO producto. ¿Lo envías en su lugar?"
                : "El pedido es {$pedia}. Escaneaste {$nombreVa}. ¿Lo envías en su lugar?",
            'item_id' => $linea->id,
            'pedia' => $pedia,
            'va' => $nombreVa,
            'sonido' => 'warn',
        ];
    }

    /**
     * Marca un combo completo con el escaneo de cualquiera de sus piezas: cada
     * pieza suma lo que lleva un combo. Con 2 combos se escanea 2 veces.
     */
    private function marcarCombo(DropiPedidoItem $pieza, DropiPedido $pedido, int $operarioId, ?ProductoVariante $variante, ?Producto $productoAgregado): array
    {
        $combo = DropiPedidoItem::withoutGlobalScope(DropiPedidoItem::SCOPE_SIN_LINEA_COMBO)->find($pieza->combo_de_id);
        $combos = max(1, (int) ($combo?->cantidad ?? 1));
        $piezas = DropiPedidoItem::where('combo_de_id', $pieza->combo_de_id)->orderBy('id')->lockForUpdate()->get();
        $porCombo = fn (DropiPedidoItem $p) => max(1, intdiv($p->unidadesErp(), $combos));

        $nombre = trim((string) ($combo?->producto_nombre ?: 'Combo'))
            . (filled(trim((string) $combo?->variacion)) ? ' — ' . trim((string) $combo->variacion) : '');

        // Los combos que ya van: los de la pieza que menos lleva.
        $hechos = (int) $piezas->min(fn ($p) => intdiv((int) ($p->cantidad_pickeada ?? 0), $porCombo($p)));
        if ($hechos >= $combos) {
            return [
                'tipo' => 'variante_ya_marcada',
                'mensaje' => "{$nombre} ya está completo ({$combos}/{$combos}).",
                'variante_id' => $variante?->id,
                'producto_id' => $productoAgregado?->id,
                'sonido' => 'warn',
            ];
        }

        $sumadas = 0;
        foreach ($piezas as $p) {
            $antes = (int) ($p->cantidad_pickeada ?? 0);
            $p->cantidad_pickeada = min($p->unidadesErp(), max($antes, ($hechos + 1) * $porCombo($p)));
            if ($p->cantidad_pickeada >= $p->unidadesErp()) {
                $p->pickeado_at = now();
                $p->pickeado_por = $operarioId;
            }
            $p->save();
            $sumadas += $p->cantidad_pickeada - $antes;
        }

        EmpaqueRegistro::where('pedido_id', $pedido->id)
            ->where('estado', 'en_curso')
            ->where('operario_id', $operarioId)
            ->increment('items_escaneados', $sumadas);

        $lista = $piezas->map(fn ($p) => ($porCombo($p) > 1 ? $porCombo($p) . ' ' : '') . trim((string) (($p->variante?->producto ?? $p->producto)?->nombre ?: $p->producto_nombre)))->implode(', ');
        $faltan = $combos - $hechos - 1;

        return [
            'tipo' => 'variante_marcada',
            'mensaje' => "✓ {$nombre}" . ($combos > 1 ? ' (' . ($hechos + 1) . "/{$combos})" : '') . " — mete: {$lista}"
                . ($faltan > 0 ? " (faltan {$faltan} " . ($faltan === 1 ? 'combo' : 'combos') . ')' : ''),
            'variante_id' => $variante?->id,
            'producto_id' => $productoAgregado?->id,
            'es_agregado' => (bool) $productoAgregado,
            'combo' => true,
            'sonido' => 'ok',
        ];
    }
}
