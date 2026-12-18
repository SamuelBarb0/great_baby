<?php

namespace App\Modules\Dropi\Support;

use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiPedidoItem;
use App\Modules\Dropi\Services\MapearPedidoDropiWeb;
use App\Modules\Dropi\Services\RevisarPedidoEnDropi;

/**
 * La «lupa» de un pedido en la estación (2-dic-2026, bodega: «para mirar el
 * pedido copiamos la guía, vamos a Dropi, lo buscamos…»). Lo que tiene el ERP
 * y lo que dice Dropi en este momento —con las notas de la clienta—, y si los
 * dos coinciden. Sólo lee: no cambia nada ni en el ERP ni en Dropi.
 */
class DetallePedidoParaBodega
{
    public function __construct(
        protected RevisarPedidoEnDropi $revisar,
        protected MapearPedidoDropiWeb $mapper,
    ) {}

    /**
     * @return array{pedido: DropiPedido, erp: list<array{nombre: string, variacion: string, cantidad: int}>,
     *     dropi: ?list<array{nombre: string, variacion: string, cantidad: int}>, notas: ?string,
     *     estatus: ?string, error: ?string, coincide: ?bool}
     */
    public function armar(DropiPedido $pedido): array
    {
        $pedido->loadMissing(['items.variante.producto', 'items.producto']);
        $erp = $pedido->items->map(fn (DropiPedidoItem $i) => [
            'nombre' => (string) ($i->variante?->producto?->nombre ?? $i->producto?->nombre ?? $i->producto_nombre ?? $i->sku_dropi),
            'variacion' => implode(' · ', array_filter([$i->nombreVariante(), $i->es_detalle ? '🎁 detalle' : ''])),
            'cantidad' => (int) $i->cantidad,
            'detalle' => (bool) $i->es_detalle,
            // Lo que mandó Dropi, para comparar con lo que dice hoy.
            'crudo' => $i->sku_dropi . '|' . $i->variacion,
        ])->values()->all();

        $r = $this->revisar->diagnosticar($pedido);
        if (! $r['detalle']) {
            return ['pedido' => $pedido, 'erp' => $erp, 'dropi' => null, 'notas' => null, 'estatus' => null,
                'error' => $r['motivo'] ?? 'Dropi no respondió.', 'coincide' => null];
        }

        $dropi = array_map(fn ($i) => [
            'nombre' => (string) $i->productoNombre,
            'variacion' => (string) $i->variacion,
            'cantidad' => (int) $i->cantidad,
            'crudo' => $i->skuDropi . '|' . $i->variacion,
        ], $this->mapper->desdeDetalle($r['detalle'])->items);
        $notas = trim((string) ($r['detalle']['notes'] ?? ''));

        return [
            'pedido' => $pedido,
            'erp' => $erp,
            'dropi' => $dropi,
            'notas' => $notas !== '' ? $notas : null,
            'estatus' => $r['estatus'],
            'error' => null,
            'coincide' => self::firma(array_filter($erp, fn ($l) => ! $l['detalle'])) === self::firma($dropi),
        ];
    }

    /** Cuántas unidades de cada producto y variación de Dropi, sin importar el orden de los renglones. */
    public static function firma(array $lineas): array
    {
        $f = [];
        foreach ($lineas as $l) {
            $k = mb_strtoupper(preg_replace('/\s+/u', ' ', trim($l['crudo'])));
            $f[$k] = ($f[$k] ?? 0) + (int) $l['cantidad'];
        }
        ksort($f);

        return $f;
    }
}
