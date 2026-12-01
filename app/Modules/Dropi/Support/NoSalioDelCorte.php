<?php

namespace App\Modules\Dropi\Support;

use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiPedidoItem;
use Illuminate\Support\Collection;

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
        $corte = DropiCorte::find($corteId);
        $pedidos = DropiPedido::query()->where('corte_id', $corteId)
            ->whereIn('estado', array_map(fn ($e) => $e->value, self::ESTADOS))
            ->with(['items.variante.producto', 'items.producto', 'huella'])
            ->orderByRaw('orden_empaque IS NULL')->orderBy('orden_empaque')->orderBy('id')
            ->get();
        $empacando = RecoleccionDelCorte::empacandoAhora();
        $anulados = \App\Modules\Dropi\Actions\AnularGuiaEnErp::anulados($pedidos->pluck('id')->all());

        $filas = $pedidos->map(function (DropiPedido $p) use ($empacando, $anulados) {
            [$motivo, $tono, $accion] = $this->motivo($p, $empacando, $anulados[$p->id] ?? null);

            return [
                'id' => $p->id,
                'guia' => $p->tieneGuiaReal() ? (string) $p->guia : null,
                'orden' => (string) $p->dropi_orden_id,
                'cliente' => (string) $p->cliente_nombre,
                'ciudad' => (string) $p->cliente_ciudad,
                'productos' => $p->items->map(fn (DropiPedidoItem $i) => trim(
                    ($i->variante?->producto?->nombre ?? $i->producto?->nombre ?? $i->producto_nombre ?? $i->sku_dropi)
                    .($i->nombreVariante() !== '' ? ' · '.$i->nombreVariante() : '')
                    .' ×'.(int) $i->cantidad
                ))->implode(', '),
                'motivo' => $motivo,
                'tono' => $tono,
                'accion' => $accion,
                'estado_dropi' => $p->huella?->estatus_dropi,
            ];
        });

        $resumen = $filas->countBy('motivo')->sortDesc()->all();

        return ['corte' => $corte, 'filas' => $filas->values(), 'resumen' => $resumen];
    }

    /**
     * @param  array{guia: string, empacado: bool}|null  $anulada  su guía se anuló (AnularGuiaEnErp)
     * @return array{0: string, 1: string, 2: ?string}  [motivo, tono, acción]
     */
    private function motivo(DropiPedido $p, array $empacando, ?array $anulada = null): array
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
            return ['Sin guía de la transportadora', 'rojo', null];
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
