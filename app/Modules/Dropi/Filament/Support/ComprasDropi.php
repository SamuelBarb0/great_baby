<?php

namespace App\Modules\Dropi\Filament\Support;

use App\Auth\Permisos;
use App\Models\User;
use App\Modules\Compras\Models\Importacion;
use App\Modules\Compras\Models\OrdenCompra;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Dropi\Models\InventarioUbicacion;

/**
 * Reglas compartidas de las pantallas de compras del panel de Dropi.
 *
 * Los permisos son los de /app (ComprasGestionController), para que una
 * persona pueda lo mismo en los dos lados.
 */
final class ComprasDropi
{
    /** Armar, duplicar y anular una OC. */
    public static function puedeArmar(?User $u): bool
    {
        return (bool) $u?->puedeArmarOrdenes();
    }

    /** Aprobar compromete plata con el proveedor: `compras_oc` o Aracely. */
    public static function puedeAprobar(?User $u): bool
    {
        return $u !== null && (Permisos::puede($u, 'compras_oc') || $u->esAracely());
    }

    /** Recibir mercancía tiene su propia casilla. */
    public static function puedeRecibir(?User $u): bool
    {
        return $u !== null && Permisos::puede($u, 'compras_recepcion');
    }

    /** Contenedores: la casilla «Importaciones», la misma de /app. */
    public static function puedeImportar(?User $u): bool
    {
        return $u !== null && Permisos::puede($u, 'compras_importacion');
    }

    /** El contenedor pedido, sólo si es de Dropi (como `orden()`). */
    public static function importacion(int $id): Importacion
    {
        return Importacion::query()
            ->whereKey($id)
            ->where('linea_negocio', LineaNegocio::Dropi->value)
            ->firstOrFail();
    }

    /**
     * La OC pedida, sólo si es de Dropi: desde este panel no se abre una orden
     * de Great Baby cambiando el número en la dirección.
     */
    public static function orden(int $id): OrdenCompra
    {
        return OrdenCompra::query()
            ->whereKey($id)
            ->where('linea_negocio', LineaNegocio::Dropi->value)
            ->firstOrFail();
    }

    /**
     * Las bodegas a donde puede llegar la compra, con la de por defecto primero.
     *
     * Son BODEGAS, no posiciones ni espejos de SIIGO. Esto listaba las 491
     * ubicaciones activas, así que se podía crear una orden cuyo destino fuera
     * «Rack 1 · Sección 1 · Nivel 1 · Derecha» o una bodega de otra empresa
     * del sandbox de SIIGO. Ese id viaja a la recepción y de ahí al kardex: el
     * contenedor quedaba asentado en un estante, y las posiciones no tienen
     * oficina ni almacén, así que el par línea de negocio × destino fiscal
     * tampoco resolvía.
     *
     * Es el mismo filtro que ya quedó escrito en el formulario de OC del ERP.
     */
    public static function bodegas(): array
    {
        $ecommerce = self::bodegaPorDefecto();

        return InventarioUbicacion::query()
            ->where('activa', true)
            ->whereNull('bodega_id')
            ->where('codigo', 'not like', 'SIIGO-%')
            ->orderByRaw('id = ? desc', [$ecommerce ?? 0])->orderBy('nombre')
            ->pluck('nombre', 'id')->all();
    }

    /**
     * Los racks (posiciones) de una bodega, para «Rack» en la recepción
     * (11-dic-2026: «la ubicación de los racks cuando reciben»).
     *
     * @return array<int, string> id => código
     */
    public static function racksDe(int $bodegaId): array
    {
        return InventarioUbicacion::query()
            ->where('bodega_id', $bodegaId)->where('activa', true)
            ->orderBy('codigo')->pluck('codigo', 'id')->all();
    }

    /**
     * Dónde está hoy una referencia dentro de la bodega: el rack con más
     * unidades y, si ya no tiene ninguna, el último donde estuvo (lo que se
     * agotó vuelve a su sitio). Null si nunca ha estado en un rack de ahí.
     * Una variante se mira por su variante; un producto agregado, por sus
     * movimientos sin variante (como la recolección del corte).
     *
     * @return array{id: int, codigo: string, saldo: int}|null
     */
    public static function rackActual(?int $varianteId, ?int $productoId, int $bodegaId): ?array
    {
        if (! $varianteId && ! $productoId) {
            return null;
        }
        $racks = self::racksDe($bodegaId);
        if ($racks === []) {
            return null;
        }
        $movs = \App\Modules\Dropi\Models\InventarioMovimiento::query()
            ->whereIn('ubicacion_id', array_keys($racks))
            ->when($varianteId,
                fn ($q) => $q->where('variante_id', $varianteId),
                fn ($q) => $q->where('producto_id', $productoId)->whereNull('variante_id'));

        $conSaldo = (clone $movs)->selectRaw('ubicacion_id, SUM(cantidad) as saldo')
            ->groupBy('ubicacion_id')->havingRaw('SUM(cantidad) > 0')
            ->orderByDesc('saldo')->orderBy('ubicacion_id')->first();
        if ($conSaldo) {
            $id = (int) $conSaldo->ubicacion_id;

            return ['id' => $id, 'codigo' => $racks[$id], 'saldo' => (int) $conSaldo->saldo];
        }
        $ultimo = (clone $movs)->orderByDesc('id')->value('ubicacion_id');

        return $ultimo ? ['id' => (int) $ultimo, 'codigo' => $racks[(int) $ultimo], 'saldo' => 0] : null;
    }

    /**
     * La bodega que sale escogida en una OC de Dropi: la de la regla
     * «dropi.bodega_compras» (11-dic-2026: «una opción que diga Bodega Dropi»)
     * y, si no está configurada, la de e-commerce de compras.
     */
    public static function bodegaPorDefecto(): ?int
    {
        foreach (['dropi.bodega_compras', 'compras.ubicacion_ecommerce'] as $regla) {
            $id = (int) setting($regla, 0);
            if ($id > 0 && InventarioUbicacion::whereKey($id)->where('activa', true)->exists()) {
                return $id;
            }
        }

        return null;
    }
}
