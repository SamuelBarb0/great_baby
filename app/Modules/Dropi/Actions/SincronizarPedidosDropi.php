<?php

namespace App\Modules\Dropi\Actions;

use App\Modules\Dropi\Clients\DropiClientInterface;
use App\Modules\Dropi\DTOs\ItemDropiDTO;
use App\Modules\Dropi\DTOs\PedidoDropiDTO;
use App\Modules\Dropi\Enums\EstadoCorte;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiComboPieza;
use App\Modules\Dropi\Models\DropiEstadoBitacora;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiPedidoItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * §2, §5 Diseño Dropi — Sincroniza pedidos desde Dropi hacia el estado integral.
 * Idempotente por guía: si ya existe, no la duplica.
 * Cada creación o cambio de estado queda registrado en bitácora (fuente=api|manual|sistema).
 */
class SincronizarPedidosDropi
{
    use AsAction;

    public function __construct(
        protected DropiClientInterface $client,
        protected ResolverEstadoInicial $resolverEstado,
        protected PartirComboEnPiezas $partirCombo,
    ) {}

    /**
     * @return array{procesados:int, nuevos:int, actualizados:int, pendientes_inv:int, driver:string}
     */
    public function handle(?CarbonImmutable $desde = null): array
    {
        // M4 · sync incremental. Si el caller no fija $desde, leemos el
        // last_sync_at del recurso 'pedidos' con un solape de 30 min para
        // absorber reintentos y latencia; si nunca sincronizó, arrancamos
        // hace 24 h.
        if ($desde === null) {
            $last = \Illuminate\Support\Facades\DB::table('dropi_sync_estado')
                ->where('recurso', 'pedidos')
                ->value('last_sync_at');
            $desde = $last
                ? CarbonImmutable::parse($last)->subMinutes(30)
                : CarbonImmutable::now()->subDay();
        }

        $ejecutadoEn = CarbonImmutable::now();
        $pedidos = $this->client->pedidosDesde($desde);
        $totalProcesados = $pedidos->count();

        $nuevos = 0;
        $actualizados = 0;
        $sinCambios = 0;
        $pendientesInv = 0;
        $errores = 0;

        // Re-audit DR-α (FUNC-M4) · procesar por chunks de 200 y liberar
        //   memoria entre lotes. Antes el foreach lineal sobre Collection
        //   de 5000+ pedidos + cada iteración con transacción + Eloquent
        //   hidratando pedido completo → memoria crecía hasta OOM.
        //
        //   Cambio raíz definitivo (pendiente): que `pedidosDesde()` retorne
        //   `LazyCollection` con cursor de streaming HTTP. Esto requiere
        //   modificar `DropiClientInterface` + Api + Mock. Por ahora chunks.
        foreach ($pedidos->chunk(200) as $lote) {
            foreach ($lote as $dto) {
                // H7 func · try/catch por pedido — un DTO tóxico NO puede bloquear
                // el sync completo. Log y sigue.
                try {
                    $resultado = DB::transaction(fn () => $this->guardarPedido($dto));
                } catch (\Throwable $e) {
                    $errores++;
                    \Illuminate\Support\Facades\Log::error('dropi.sync.pedido_error', [
                        'guia' => $dto->guia ?? null, 'msg' => $e->getMessage(),
                    ]);
                    continue;
                }

                match ($resultado) {
                    'nuevo' => $nuevos++,
                    'actualizado' => $actualizados++,
                    'sin_cambios' => $sinCambios++,
                    default => null,
                };

                if ($resultado === 'nuevo' || $resultado === 'actualizado') {
                    // Consulta liviana (sólo estado) para no re-hidratar el pedido.
                    $estado = DropiPedido::where('guia', $dto->guia)->value('estado');
                    if ($estado === 'pendiente_inventario') {
                        $pendientesInv++;
                    }
                }
            }
            // Liberar memoria entre chunks.
            unset($lote);
            gc_collect_cycles();
        }
        unset($pedidos);

        // M4 · dejar high-water-mark.
        // Re-audit N7 seg · race-safe: usar INSERT/UPDATE con GREATEST() para que
        // dos syncs concurrentes elijan siempre el timestamp mayor y no se pisen.
        \Illuminate\Support\Facades\DB::statement(
            "INSERT INTO dropi_sync_estado (recurso, last_sync_at, created_at, updated_at)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                last_sync_at = GREATEST(last_sync_at, VALUES(last_sync_at)),
                updated_at = VALUES(updated_at)",
            ['pedidos', $ejecutadoEn->toDateTimeString(), now(), now()],
        );

        return [
            'procesados' => $totalProcesados,
            'nuevos' => $nuevos,
            'actualizados' => $actualizados,
            'sin_cambios' => $sinCambios,
            'pendientes_inv' => $pendientesInv,
            'errores' => $errores,
            'driver' => $this->client->driver(),
            'desde' => $desde->toIso8601String(),
        ];
    }

    /**
     * Importa una colección de DTOs (p. ej. desde un Excel de Dropi) reutilizando
     * toda la lógica de guardarPedido (upsert por guía, máquina de estados,
     * bitácora, corte, items). NO mueve el high-water-mark del sync incremental
     * de la API (dropi_sync_estado): es una carga puntual, no un delta.
     *
     * @param  iterable<PedidoDropiDTO>  $dtos
     * @return array{total:int, nuevos:int, actualizados:int, rechazados:int, errores:int}
     */
    public function importarPedidos(iterable $dtos): array
    {
        $total = 0; $nuevos = 0; $actualizados = 0; $sin_cambios = 0; $rechazados = 0; $errores = 0;

        foreach ($dtos as $dto) {
            $total++;
            try {
                $r = DB::transaction(fn () => $this->guardarPedido($dto));
            } catch (\Throwable $e) {
                $errores++;
                \Illuminate\Support\Facades\Log::error('dropi.import.pedido_error', [
                    'guia' => $dto->guia ?? null, 'orden' => $dto->dropiOrdenId ?? null, 'msg' => $e->getMessage(),
                ]);
                continue;
            }
            match ($r) {
                'nuevo' => $nuevos++,
                'actualizado' => $actualizados++,
                'sin_cambios' => $sin_cambios++,
                'rechazado' => $rechazados++,
                default => null,
            };
        }

        // Los contadores del corte se actualizan normalmente vía listener al
        // transicionar; en la carga masiva muchos pedidos se crean sin transición,
        // así que recalculamos en bloque al final (una sola query).
        $this->recalcularContadoresCortes();

        return compact('total', 'nuevos', 'actualizados', 'sin_cambios', 'rechazados', 'errores');
    }

    /** Recalcula pedidos_totales/despachados/pagados/pendientes_inv de los cortes abiertos. */
    protected function recalcularContadoresCortes(): void
    {
        DB::statement("
            UPDATE dropi_cortes c
            LEFT JOIN (
                SELECT corte_id,
                    COUNT(*) AS totales,
                    SUM(estado IN ('despachado','entregado','pagado')) AS despachados,
                    SUM(estado = 'pagado') AS pagados,
                    SUM(estado = 'pendiente_inventario') AS pendientes
                FROM dropi_pedidos
                WHERE deleted_at IS NULL
                GROUP BY corte_id
            ) x ON x.corte_id = c.id
            SET c.pedidos_totales = COALESCE(x.totales, 0),
                c.pedidos_despachados = COALESCE(x.despachados, 0),
                c.pedidos_pagados = COALESCE(x.pagados, 0),
                c.pedidos_pendientes_inv = COALESCE(x.pendientes, 0)
            WHERE c.estado <> 'cerrado'
        ");
    }

    protected function guardarPedido(PedidoDropiDTO $dto): string
    {
        // P7 · Normalizar guía (trim + upper) para blindar dedup.
        $guia = strtoupper(trim((string) $dto->guia));
        if ($guia === '') {
            return 'rechazado'; // guía vacía nunca entra
        }

        // S8 · sanitizar payload malformado desde la API externa.
        // Montos negativos, cantidades <= 0 en items → rechazamos el pedido entero.
        if ((float) $dto->montoEsperadoProveedor < 0) return 'rechazado';
        foreach ($dto->items as $it) {
            if ((int) $it->cantidad <= 0 || (float) $it->precioProveedorUnit < 0) {
                return 'rechazado';
            }
        }
        $items = self::sumarRepetidos($dto->items);

        // M1 · cliente_nombre es NOT NULL en BD; si el payload trae null, usar
        // sentinel para no reventar el sync completo del lote.
        $clienteNombre = trim((string) ($dto->clienteNombre ?? ''));
        if ($clienteNombre === '') $clienteNombre = 'SIN NOMBRE';

        // Driver web · los pedidos sin despachar entran con guía provisional
        //   (su número de orden; antes SIN-GUIA-<orden>), así que se buscan también por orden de Dropi y la
        //   guía real reemplaza a la provisional cuando Dropi la asigna.
        $existente = ($dto->dropiOrdenId !== ''
                ? DropiPedido::where('dropi_orden_id', $dto->dropiOrdenId)->first()
                : null)
            ?? DropiPedido::where('guia', $guia)->first();
        // Guía anulada en Dropi (1-dic-2026): su estatus lo dice, o el pedido ya no
        //   trae la guía real que tenía (vuelve la provisional). Una guía anulada
        //   no se vuelve a poner aunque Dropi la siga mostrando en el detalle.
        //   Lo segundo sólo cuenta con la guía impresa hace más de 10 minutos: recién
        //   generada, el detalle de Dropi a veces todavía no la trae.
        $estatusDropi = mb_strtoupper(trim((string) ($dto->raw['estatus_dropi'] ?? '')));
        $guiaAnulada = $existente && $existente->tieneGuiaReal() && (
            $estatusDropi === 'GUIA_ANULADA'
            || (($dto->raw['origen'] ?? null) === 'web' && DropiPedido::esGuiaProvisional($guia, $dto->dropiOrdenId)
                && in_array($estatusDropi, ['PENDIENTE', 'ERROR_GENERANDO_GUIA'], true)
                && $existente->guia_impresa_at && $existente->guia_impresa_at->lt(now()->subMinutes(10)))
        );
        $guiaNueva = $existente
            && $existente->guia !== $guia
            && $estatusDropi !== 'GUIA_ANULADA'
            && ! DropiPedido::esGuiaProvisional($guia, $dto->dropiOrdenId)
            && ! DropiPedido::withTrashed()->where('guia', $guia)->exists();

        // Re-audit DR-α (FUNC-C1) · antes: `$estadoInicial = $existente
        //   ? $existente->estado : porSku(...)` — para existente = estado
        //   actual → la comparación `$estadoInicial !== $existente->estado`
        //   (línea ~177) SIEMPRE era falsa → el estado Dropi NUNCA se
        //   sincronizaba. Si Dropi marcaba Entregado/Devuelto/Pagado, el
        //   pedido quedaba pegado en Alistando/Despachado y Aracely facturaba mal.
        //
        //   Fix: mapear `$dto->estadoDropi` (raw string) a EstadoPedidoDropi
        //   como fuente de verdad para existentes. Sólo cae a `porSku()` en
        //   creación cuando el DTO no trae estado interpretable.
        $itemsPlano = array_map(fn ($it) => ['sku' => $it->skuDropi, 'cantidad' => $it->cantidad], $items);
        $estadoDesdeDropi = self::mapearEstadoDropi($dto->estadoDropi);
        // Un «pendiente» de Dropi no hace retroceder lo que la bodega ya movió
        //   (alistando, empacado, pendiente_inventario…).
        if ($existente && $estadoDesdeDropi === EstadoPedidoDropi::Pending) {
            $estadoDesdeDropi = null;
        }
        // Pagado lo pone la wallet (el pago de Dropi es la prueba de cobro) y Dropi
        //   no tiene ese estado: su pedido sigue diciendo ENTREGADO. Sin esto, si la
        //   wallet se adelantaba al sync, el pedido volvía de Pagado a Entregado.
        if ($existente && $existente->estado === EstadoPedidoDropi::Pagado
            && in_array($estadoDesdeDropi, [EstadoPedidoDropi::Entregado, EstadoPedidoDropi::Despachado], true)) {
            $estadoDesdeDropi = null;
        }
        $estadoInicial = $existente
            ? ($estadoDesdeDropi ?? $existente->estado)
            : ($estadoDesdeDropi ?? $this->resolverEstado->porSku($itemsPlano));

        // El corte sólo nace cuando Aracely genera (25-nov-2026) y el sync nunca
        //   lo asigna ni lo crea (27-nov-2026): todo entra «sin corte», también lo
        //   que el ERP ve por primera vez ya despachado, entregado o cancelado
        //   (se manejó del todo en Dropi) — se queda en Pedidos. Antes eso iba al
        //   corte de su hora y, si estaba cerrado, abría uno nuevo: así nació un
        //   corte 26-3 con un pedido que Dropi ya había cancelado.
        $data = [
            'corte_id' => null,
            'dropi_orden_id' => $dto->dropiOrdenId,
            // 8.2 · el plazo de 72 h de Dropi corre desde que nació el pedido
            // allá, no desde que el ERP lo trajo.
            'dropi_creado_at' => $dto->creadoAt,
            'transportadora' => $dto->transportadora,
            'tienda' => $dto->tienda,
            'vendedor_nombre' => $dto->vendedorNombre,
            'vendedor_identificacion' => $dto->vendedorIdentificacion,
            'cliente_nombre' => $clienteNombre,
            'cliente_doc' => $dto->clienteDoc,
            'cliente_telefono' => $dto->clienteTelefono,
            'cliente_direccion' => $dto->clienteDireccion,
            'cliente_ciudad' => $dto->clienteCiudad,
            'cliente_depto' => $dto->clienteDepto,
            'estado' => $estadoInicial,
            'monto_esperado_proveedor' => $dto->montoEsperadoProveedor,
            'monto_cliente_final' => $dto->montoClienteFinal,
            'ganancia_vendedor' => $dto->gananciaVendedor,
            'flete_transportadora' => $dto->fleteTransportadora,
            'despachado_at' => $dto->despachadoAt,
            'entregado_at' => $dto->entregadoAt,
            'devuelto_at' => $dto->devueltoAt,
            'pagado_at' => $dto->pagadoAt,
        ];

        if ($existente) {
            // Campos NO sensibles al estado: cliente/monto/fechas.
            //   - corte_id: se asigna al crear; reasignarlo en cada sync movía pedidos
            //     entre cortes (el modelo lo documenta como protegido).
            //   - null no borra: Dropi no manda el documento del cliente ni la
            //     identificación del vendedor, y eso borraba lo escrito en el ERP.
            $sinEstado = array_filter(
                array_diff_key($data, ['estado' => true, 'corte_id' => true]),
                fn ($v) => $v !== null,
            );
            if ($guiaNueva) {
                $sinEstado['guia'] = $guia;
            }

            // A7 · fechas del payload sólo pisan si son MÁS recientes.
            foreach (['despachado_at', 'entregado_at', 'devuelto_at', 'pagado_at'] as $f) {
                $incoming = $sinEstado[$f] ?? null;
                if ($incoming && $existente->{$f} && $existente->{$f}->gt($incoming)) {
                    unset($sinEstado[$f]);
                }
            }

            // Detección de cambios: header (isDirty tras fill), estado e items.
            $existente->fill($sinEstado);
            $cambioHeader = $existente->isDirty();
            $existente->save();

            // C6 · si el estado del payload cambia, transicionar vía state-machine
            // (fuente=api). Escribe bitácora automática y dispara side-effects.
            // El cambio de estado sólo cuenta si transicionar tuvo ÉXITO real: si la
            // máquina lo bloquea (transición inválida hacia atrás, o corte cerrado)
            // NO cambia nada en BD → NO es "con cambios" (idempotencia: re-subir el
            // mismo archivo no debe volver a marcar los bloqueados como actualizados).
            $cambioEstado = false;
            if ($estadoInicial !== $existente->estado) {
                try {
                    $existente->transicionar(
                        $estadoInicial,
                        'api',
                        null,
                        ['origen' => 'sync', 'raw_estado_dropi' => $dto->estadoDropi ?? null],
                    );
                    $cambioEstado = true;
                } catch (\Throwable $e) {
                    // H5 datos · si la máquina rechaza, logueamos para trazabilidad.
                    \Illuminate\Support\Facades\Log::warning('dropi.sync.transicion_bloqueada', [
                        'guia' => $existente->guia,
                        'de' => $existente->estado instanceof \App\Modules\Dropi\Enums\EstadoPedidoDropi
                            ? $existente->estado->value : (string) $existente->estado,
                        'a' => $estadoInicial->value,
                        'msg' => $e->getMessage(),
                    ]);
                }
            }

            $cambioItems = $this->sincronizarItems($existente, $items);

            // La guía se anuló en Dropi: el pedido sale de la estación (ver AnularGuiaEnErp).
            $cambioGuia = $guiaAnulada && AnularGuiaEnErp::aplicar($existente, 'sync');

            return ($cambioHeader || $cambioEstado || $cambioItems || $cambioGuia) ? 'actualizado' : 'sin_cambios';
        }

        // Re-audit DR-β · con $guarded, `estado` no pasa por fill. Se crea
        //   sin estado y se asigna por propiedad.
        $sinEstado = array_diff_key(array_merge($data, ['guia' => $guia]), ['estado' => true]);
        $pedido = DropiPedido::create($sinEstado);
        $pedido->estado = $estadoInicial;
        $pedido->save();

        $this->sincronizarItems($pedido, $items);

        DropiEstadoBitacora::create([
            'pedido_id' => $pedido->id,
            'estado_desde' => null,
            'estado_hasta' => $estadoInicial->value,
            'fuente' => 'api',
            'payload' => $dto->raw,
            'user_id' => auth()->id(),
        ]);

        // ¿Reemplaza a otro del mismo cliente? (un pedido editado en Dropi es una orden nueva).
        \App\Modules\Dropi\Jobs\RevisarReemplazadosJob::alLlegar($pedido);

        return 'nuevo';
    }

    /**
     * Re-audit DR-α (FUNC-C1) · mapper string Dropi → EstadoPedidoDropi.
     *
     *   Los estados que devuelve la API de Dropi son strings arbitrarios que
     *   dependen de la versión de su backend. Este mapper cubre los sinónimos
     *   comunes; los que no matcheen retornan null y el llamador decide
     *   (fallback a porSku o mantener actual).
     */
    public static function mapearEstadoDropi(?string $raw): ?EstadoPedidoDropi
    {
        if (! $raw) return null;
        $norm = strtolower(trim($raw));
        return match ($norm) {
            'pending', 'nuevo', 'pendiente'                => EstadoPedidoDropi::Pending,
            'preparando', 'alistando', 'in_preparation'    => EstadoPedidoDropi::Alistando,
            'empacado', 'packed'                           => EstadoPedidoDropi::Empacado,
            'despachado', 'shipped', 'in_transit', 'en_transito' => EstadoPedidoDropi::Despachado,
            'entregado', 'delivered', 'completed'          => EstadoPedidoDropi::Entregado,
            'devolucion', 'devolucion_en_camino', 'return_in_transit' => EstadoPedidoDropi::DevolucionEnCamino,
            'devuelto', 'returned'                          => EstadoPedidoDropi::Devuelto,
            'pagado', 'paid', 'settled'                     => EstadoPedidoDropi::Pagado,
            'cancelado', 'canceled', 'cancelled', 'cancelado_dropi' => EstadoPedidoDropi::CanceladoDropi,
            'cancelado_gb', 'canceled_by_seller'            => EstadoPedidoDropi::CanceladoGb,
            default => null,
        };
    }

    /**
     * Dropi manda a veces el mismo producto y color en dos renglones (14-dic-2026,
     * guía 240068394739: dos volantes, 1 + 1). La línea del pedido se busca por su
     * SKU, así que el segundo renglón pisaba al primero y salía una unidad de
     * menos. Se suman; con precios distintos, queda el promedio.
     *
     * @param  ItemDropiDTO[]  $items
     * @return list<ItemDropiDTO>
     */
    public static function sumarRepetidos(array $items): array
    {
        $porSku = [];
        foreach ($items as $it) {
            $previo = $porSku[$it->skuDropi] ?? null;
            if (! $previo) {
                $porSku[$it->skuDropi] = $it;

                continue;
            }
            $cantidad = $previo->cantidad + $it->cantidad;
            $porSku[$it->skuDropi] = new ItemDropiDTO(
                skuDropi: $it->skuDropi,
                cantidad: $cantidad,
                precioProveedorUnit: round(
                    ($previo->precioProveedorUnit * $previo->cantidad + $it->precioProveedorUnit * $it->cantidad) / $cantidad,
                    2,
                ),
                productoNombre: $previo->productoNombre ?? $it->productoNombre,
                variacion: $previo->variacion ?? $it->variacion,
            );
        }

        return array_values($porSku);
    }

    /** @param  list<ItemDropiDTO>  $items  ya sin renglones repetidos */
    protected function sincronizarItems(DropiPedido $pedido, array $items): bool
    {
        $cambio = false;

        foreach ($items as $item) {
            // Combos (5-dic-2026): la línea se guarda como la manda Dropi y se
            //   parte en sus piezas mientras el pedido no se aliste.
            $receta = DropiComboPieza::recetaDe($item->skuDropi);
            $existente = DropiPedidoItem::withoutGlobalScope(DropiPedidoItem::SCOPE_SIN_LINEA_COMBO)
                ->where('pedido_id', $pedido->id)->where('sku_dropi', $item->skuDropi)->whereNull('combo_de_id')->first();
            $esCombo = $receta->isNotEmpty() || ($existente?->es_combo ?? false);

            // Variante, o producto agregado (sin variantes) si así se vinculó. La
            //   línea de un combo no apunta a nada: lo hacen sus piezas.
            $destino = $esCombo ? null : $this->resolverEstado->destinoPara($item->skuDropi);

            $registro = $existente ?? new DropiPedidoItem(['pedido_id' => $pedido->id, 'sku_dropi' => $item->skuDropi]);
            $registro->fill(array_filter([
                'variante_id' => $destino['variante_id'] ?? null,
                'producto_id' => $destino['producto_id'] ?? null,
                'cantidad' => $item->cantidad,
                'precio_proveedor_unit' => $item->precioProveedorUnit,
                'producto_nombre' => $item->productoNombre,
                'variacion' => $item->variacion,
            ], fn ($v) => $v !== null));
            $nuevo = ! $registro->exists;
            $registro->save();
            $cambioLinea = $nuevo || $registro->wasChanged();

            if ($receta->isNotEmpty()) {
                $registro->setRelation('pedido', $pedido);
                $sinPiezas = ! $registro->es_combo
                    || ! DropiPedidoItem::where('combo_de_id', $registro->id)->exists();
                // Una línea nueva, una vieja que todavía no se partía, o la cantidad
                //   o el precio cambiaron en Dropi: (re)armar sus piezas.
                if (($sinPiezas || $cambioLinea) && ($nuevo || $this->partirCombo->puedePartir($registro))) {
                    $this->partirCombo->partir($registro, $receta);
                    $cambioLinea = true;
                }
            }

            if ($cambioLinea) {
                $cambio = true;
            }
        }

        return $cambio;

        // Raíz A (H1 datos) · los contadores del corte son responsabilidad EXCLUSIVA
        // del listener RecalcularContadoresCorte (evento PedidoDropiTransicionado).
        // Antes este método sobrescribía pedidos_despachados con criterio distinto
        // (solo estado='despachado') pisando el cálculo correcto del listener
        // (IN despachado,entregado,pagado). Eliminado — el listener corre en cada
        // transición api/sistema/manual y mantiene la coherencia.
    }
}
