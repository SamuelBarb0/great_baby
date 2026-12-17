<?php

namespace App\Modules\Dropi\Support;

use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiPedidoItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * «Lo que no salió del corte» (bodega, notas de voz del 1-dic-2026): los
 * pedidos de un corte que no se empacaron, con el porqué, para no buscarlos
 * uno por uno en Pedidos ni bajar por la estación. Lo ven en la estación y se
 * lo pasan a Aracely en PDF o Excel.
 *
 * El porqué sale solo, del primero que aplique:
 *   cancelado → guía anulada → producto sin vincular → sin guía de la transportadora →
 *   sin stock en el ERP → lo está empacando alguien → sin imprimir →
 *   impreso, sin empacar.
 */
class NoSalioDelCorte
{
    /** Lo que todavía no salió de la bodega (o no va a salir). */
    public const ESTADOS = [
        EstadoPedidoDropi::Pending, EstadoPedidoDropi::PendienteInventario, EstadoPedidoDropi::Alistando,
        EstadoPedidoDropi::CanceladoDropi, EstadoPedidoDropi::CanceladoGb,
    ];

    /**
     * «Todos los cortes» (bodega, 3-dic-2026): lo que sigue pendiente de cualquier
     * corte, para sacar de una vez las guías de un producto que se quedó en
     * varios (los limpiadores sin stock repartidos en tres cortes). Sin los
     * cancelados: esos no se van a empacar.
     */
    public const TODOS = 0;

    public const ESTADOS_PENDIENTES = [
        EstadoPedidoDropi::Pending, EstadoPedidoDropi::PendienteInventario, EstadoPedidoDropi::Alistando,
    ];

    /**
     * Los cortes recientes, del más nuevo al más viejo, con cuántos no salieron.
     *
     * @return Collection<int, array{id:int, etiqueta:string, faltan:int}>
     */
    public function cortes(int $cuantos = 20): Collection
    {
        $cortes = DropiCorte::query()->orderByDesc('fecha')->orderByDesc('numero')->limit($cuantos)->get();
        $faltan = DropiPedido::query()->whereIn('corte_id', $cortes->pluck('id'))
            ->whereIn('estado', array_map(fn ($e) => $e->value, self::ESTADOS))
            ->selectRaw('corte_id, COUNT(*) AS n')->groupBy('corte_id')->pluck('n', 'corte_id');

        return $cortes->map(fn (DropiCorte $c) => ['id' => $c->id, 'etiqueta' => $c->etiqueta(), 'faltan' => (int) ($faltan[$c->id] ?? 0)]);
    }

    /**
     * Los pedidos del corte que no salieron, con su motivo, y el resumen por motivo.
     *
     * @return array{corte: ?DropiCorte, filas: Collection<int, array>, resumen: array<string, int>}
     */
    public function delCorte(int $corteId): array
    {
        $todos = $corteId === self::TODOS;
        $corte = $todos ? null : DropiCorte::find($corteId);
        $pedidos = DropiPedido::query()
            ->when($todos, fn ($q) => $q->whereNotNull('corte_id'), fn ($q) => $q->where('corte_id', $corteId))
            ->whereIn('estado', array_map(fn ($e) => $e->value, $todos ? self::ESTADOS_PENDIENTES : self::ESTADOS))
            ->with(['items.variante.producto', 'items.producto', 'items.combo', 'huella', 'corte'])
            ->orderByRaw('orden_empaque IS NULL')->orderBy('orden_empaque')->orderBy('id')
            ->get();
        $empacando = RecoleccionDelCorte::empacandoAhora();
        $anulados = \App\Modules\Dropi\Actions\AnularGuiaEnErp::anulados($pedidos->pluck('id')->all());
        $rechazos = $this->rechazosDeDropi($pedidos->pluck('corte_id')->unique()->filter()->values()->all(), $pedidos->pluck('id')->all());

        $filas = $pedidos->map(function (DropiPedido $p) use ($empacando, $anulados, $rechazos) {
            $rechazo = $p->tieneGuiaReal() ? null : ($rechazos[$p->id] ?? null);
            [$motivo, $tono, $accion] = $this->motivo($p, $empacando, $anulados[$p->id] ?? null, $rechazo);

            return [
                'id' => $p->id,
                'corte' => $p->corte?->etiqueta(),
                // Se puede sacar su sticker para imprimirlo con otros (3-dic-2026).
                'imprimible' => $p->tieneGuiaReal() && $p->stickerUrl() !== null
                    && ! in_array($p->estado, [EstadoPedidoDropi::CanceladoDropi, EstadoPedidoDropi::CanceladoGb], true),
                'guia' => $p->tieneGuiaReal() ? (string) $p->guia : null,
                'orden' => (string) $p->dropi_orden_id,
                'cliente' => (string) $p->cliente_nombre,
                'ciudad' => (string) $p->cliente_ciudad,
                // Con quién sale (1-dic-2026): sirve para saber a cuál transportadora cambiarlo.
                'transportadora' => (string) $p->transportadora,
                'productos' => $p->items->map(fn (DropiPedidoItem $i) => trim(
                    ($i->variante?->producto?->nombre ?? $i->producto?->nombre ?? $i->producto_nombre ?? $i->sku_dropi)
                    .($i->nombreVariante() !== '' ? ' · '.$i->nombreVariante() : '')
                    .' ×'.(int) $i->cantidad
                    .(($enDropi = self::nombreEnDropi($i)) !== null ? " (en Dropi: {$enDropi})" : '')
                ))->implode(', '),
                // Uno por renglón en la pantalla (2-dic-2026: dos zapatos en un solo
                //   texto con comas se leían como uno).
                'items' => $p->items->map(fn (DropiPedidoItem $i) => [
                    'llave' => self::llaveProducto($i),
                    'nombre' => (string) ($i->variante?->producto?->nombre ?? $i->producto?->nombre ?? $i->producto_nombre ?? $i->sku_dropi),
                    'variacion' => $i->nombreVariante(),
                    'en_dropi' => self::nombreEnDropi($i),
                    'cantidad' => (int) $i->cantidad,
                ])->values()->all(),
                'unidades' => (int) $p->items->sum('cantidad'),
                'motivo' => $motivo,
                'tono' => $tono,
                'accion' => $accion,
                'estado_dropi' => $p->huella?->estatus_dropi,
                // Lo que respondió Dropi al pedir la guía, tal cual (1-dic-2026).
                'dropi_dice' => $rechazo,
            ];
        });

        $resumen = $filas->countBy('motivo')->sortDesc()->all();

        return ['corte' => $corte, 'filas' => $filas->values(), 'resumen' => $resumen];
    }

    /**
     * El mismo motivo, para un solo pedido y con o sin corte («¿Por qué no
     * sale?», 14-dic-2026): las dos pantallas dicen lo mismo del mismo pedido.
     *
     * @return array{motivo: string, tono: string, accion: ?string, dropi_dice: ?string}
     */
    public function delPedido(DropiPedido $p): array
    {
        $p->loadMissing(['items', 'huella']);
        $rechazo = $p->tieneGuiaReal() ? null : ($this->rechazosDeDropi(array_filter([$p->corte_id]), [$p->id])[$p->id] ?? null);
        [$motivo, $tono, $accion] = $this->motivo(
            $p,
            RecoleccionDelCorte::empacandoAhora(),
            \App\Modules\Dropi\Actions\AnularGuiaEnErp::anulados([$p->id])[$p->id] ?? null,
            $rechazo,
        );

        return ['motivo' => $motivo, 'tono' => $tono, 'accion' => $accion, 'dropi_dice' => $rechazo];
    }

    /**
     * El producto de una línea para filtrar: la variante del ERP (el color), el
     * producto agregado o, sin vínculo, el SKU de Dropi. Sin variante del ERP se
     * le suma la variación de Dropi (16-dic-2026: «rosada (8 pedidos)» eran 3
     * rosadas, 4 cafés y 1 verde, y al imprimir un color salían todos).
     */
    public static function llaveProducto(DropiPedidoItem $i): string
    {
        if ($i->variante_id) {
            return "v{$i->variante_id}";
        }
        $color = Str::lower(Str::ascii(Str::squish((string) $i->variacion)));

        return ($i->producto_id ? "p{$i->producto_id}" : 's' . $i->sku_dropi) . ($color !== '' ? "|{$color}" : '');
    }

    /**
     * Cómo se llama en Dropi, si allá tiene otro nombre (bodega, 16-dic-2026:
     * buscaban «triciclo infantil» y el ERP lo lista como «Bicicleta de equilibrio
     * infantil»). La pieza de un combo lleva el nombre del combo, que es el que se
     * ve en Dropi. Null si se llama igual o la línea no está vinculada.
     */
    public static function nombreEnDropi(DropiPedidoItem $i): ?string
    {
        $erp = $i->variante?->producto?->nombre ?? $i->producto?->nombre;
        $dropi = Str::squish((string) ($i->esPiezaDeCombo() ? $i->combo?->producto_nombre : $i->producto_nombre));
        $igual = fn (?string $n) => Str::lower(Str::ascii(Str::squish((string) $n)));

        return $erp === null || $dropi === '' || $igual($erp) === $igual($dropi) ? null : $dropi;
    }

    /**
     * Los productos que hay en las filas, para el filtro: llave => «nombre ·
     * color (N pedidos)», el de más pedidos primero, y su nombre en Dropi si es otro.
     *
     * @param  Collection<int, array>  $filas
     * @return array<string, string>
     */
    public static function productosDe(Collection $filas): array
    {
        $por = [];
        foreach ($filas as $f) {
            foreach (collect($f['items'])->unique('llave') as $i) {
                $por[$i['llave']] ??= ['etiqueta' => trim($i['nombre'] . ($i['variacion'] !== '' ? ' · ' . $i['variacion'] : '')), 'n' => 0, 'en_dropi' => []];
                $por[$i['llave']]['n']++;
                if (($i['en_dropi'] ?? null) !== null) {
                    $por[$i['llave']]['en_dropi'][$i['en_dropi']] = true;
                }
            }
        }
        uasort($por, fn ($a, $b) => [$b['n'], $a['etiqueta']] <=> [$a['n'], $b['etiqueta']]);

        return array_map(fn ($p) => "{$p['etiqueta']} ({$p['n']} " . ($p['n'] === 1 ? 'pedido' : 'pedidos') . ')'
            . ($p['en_dropi'] ? ' — en Dropi: ' . implode(' / ', array_keys($p['en_dropi'])) : ''), $por);
    }

    /**
     * El filtro por producto (3-dic-2026): las opciones salen de todo lo que hay;
     * las filas y el resumen, sólo de ese producto. Lo usan la pantalla, el PDF y
     * el Excel (17-dic-2026: el archivo traía todo aunque la lista estuviera filtrada).
     * Un producto que ya no está en la lista no filtra.
     *
     * @param  array{filas: Collection<int, array>, resumen: array<string, int>}  $ns
     * @return array{filas: Collection<int, array>, resumen: array<string, int>, productos: array<string, string>, producto: ?string}
     */
    public static function filtrar(array $ns, ?string $producto): array
    {
        $ns['productos'] = self::productosDe($ns['filas']);
        $ns['producto'] = $producto !== null && isset($ns['productos'][$producto]) ? $producto : null;
        if ($ns['producto'] !== null) {
            $ns['filas'] = $ns['filas']->filter(fn ($f) => collect($f['items'])->contains('llave', $producto))->values();
            $ns['resumen'] = $ns['filas']->countBy('motivo')->sortDesc()->all();
        }

        return $ns;
    }

    /**
     * Lo último que respondió Dropi al pedir la guía de cada pedido: el reporte del
     * corte y, si no, la bitácora de acciones (1-dic-2026: «Sin guía de la
     * transportadora» no decía por qué; Dropi sí lo dice).
     *
     * @param  list<int>  $corteIds
     * @param  list<int>  $pedidoIds
     * @return array<int, string>  pedido => mensaje de Dropi, limpio
     */
    private function rechazosDeDropi(array $corteIds, array $pedidoIds): array
    {
        if (! $pedidoIds) {
            return [];
        }
        $out = [];
        $acciones = \Illuminate\Support\Facades\DB::table('dropi_web_acciones')->whereIn('pedido_id', $pedidoIds)
            ->where('estatus_pedido', 'GUIA_GENERADA')->where('exito', false)->orderBy('id')->get(['pedido_id', 'respuesta']);
        foreach ($acciones as $a) {
            $out[$a->pedido_id] = self::limpiar((string) $a->respuesta);
        }
        // El reporte del corte manda: es el último intento y ya trae el motivo de Dropi.
        foreach (\App\Modules\Dropi\Models\DropiLoteImpresion::whereIn('corte_id', $corteIds)->orderBy('id')->get(['resultados']) as $lote) {
            foreach ($lote->resultados ?? [] as $r) {
                if (in_array($r['tipo'] ?? null, ['error', 'sin_cobertura'], true) && filled($r['detalle'] ?? null) && in_array($r['pedido_id'] ?? null, $pedidoIds, true)) {
                    $out[$r['pedido_id']] = self::limpiar((string) $r['detalle']);
                }
            }
        }

        return array_filter($out);
    }

    /** «Dropi: «… Error al actualizar la orden: X».» → «X». */
    private static function limpiar(string $m): string
    {
        $m = preg_replace('/^Dropi:\s*«(.*)»\.?$/su', '$1', trim($m));
        $m = preg_replace('/^Dropi no cambió el pedido \d+:\s*/u', '', $m);
        $m = preg_replace('/^Error al actualizar la orden:\s*/u', '', $m);

        return mb_substr(trim($m), 0, 220);
    }

    /**
     * Qué hacer, según lo que dijo Dropi al rechazar la guía.
     *
     * @return array{0: string, 1: string, 2: ?string}
     */
    private static function porRechazo(string $dropi): array
    {
        $m = mb_strtolower($dropi);

        return match (true) {
            str_contains($m, 'cobertura') => ['Sin cobertura en esa dirección: cambiar la transportadora o el tipo de envío en Dropi', 'rojo', null],
            str_contains($m, 'apellido') => ['Falta el apellido del cliente: corregirlo en Dropi', 'rojo', null],
            str_contains($m, 'ciudad') => ['La transportadora no llega a esa ciudad: cambiarla en Dropi', 'rojo', null],
            str_contains($m, 'direcci') => ['Problema con la dirección: corregirla en Dropi', 'rojo', null],
            \App\Modules\Dropi\Jobs\GenerarGuiasEnBloqueJob::esPasajero($dropi) => ['Dropi no respondió al pedir la guía: volver a generarla', 'ambar', null],
            default => ['Dropi rechazó la guía: corregir el pedido en Dropi', 'rojo', null],
        };
    }

    /**
     * @param  array{guia: string, empacado: bool}|null  $anulada  su guía se anuló (AnularGuiaEnErp)
     * @param  ?string  $rechazo  lo que dijo Dropi al pedir su guía, si la rechazó
     * @return array{0: string, 1: string, 2: ?string}  [motivo, tono, acción]
     */
    private function motivo(DropiPedido $p, array $empacando, ?array $anulada = null, ?string $rechazo = null): array
    {
        if (in_array($p->estado, [EstadoPedidoDropi::CanceladoDropi, EstadoPedidoDropi::CanceladoGb], true)) {
            return [$p->estado === EstadoPedidoDropi::CanceladoDropi ? 'Cancelado en Dropi' : 'Cancelado por Great Baby', 'gris', null];
        }
        // La guía se anuló y todavía no tiene otra (1-dic-2026). Se anula porque falló
        //   (la transportadora no lo recibe: va otra guía) o porque el pedido se cae
        //   (se rechaza en Dropi y pasa arriba, a «Cancelado»).
        if ($anulada && ! $p->tieneGuiaReal()) {
            return [
                'Guía anulada: generar una nueva o, si el cliente canceló, rechazar el pedido'
                    . ($anulada['empacado'] ? ' (y cambiar el sticker del paquete)' : ''),
                'rojo',
                null,
            ];
        }
        if ($p->items->contains(fn (DropiPedidoItem $i) => ! $i->variante_id && ! $i->producto_id)) {
            return ['Producto sin vincular al ERP', 'rojo', 'vincular'];
        }
        if (! $p->tieneGuiaReal()) {
            return $rechazo ? self::porRechazo($rechazo) : ['Sin guía de la transportadora', 'rojo', null];
        }
        if ($p->estado === EstadoPedidoDropi::PendienteInventario) {
            return ['Sin stock en el ERP', 'ambar', 'empacar'];
        }
        if (isset($empacando[$p->id])) {
            return ['Lo está empacando '.$empacando[$p->id], 'azul', null];
        }
        if (! $p->tieneGuiaImpresa()) {
            return ['Sin imprimir', 'ambar', null];
        }

        return ['Impreso, sin empacar', 'ambar', 'empacar'];
    }
}
