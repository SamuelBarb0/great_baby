<?php

namespace App\Modules\Dropi\Filament\Support;

use App\Auth\Permisos;
use App\Models\User;
use App\Modules\Compras\Models\Importacion;
use App\Modules\Compras\Models\OrdenCompra;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;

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

    /** El inventario de este producto va por color: comprarlo sin variante lo deja sin poderse vender. */
    public static function exigeVariante(mixed $productoId): bool
    {
        return $productoId && Producto::query()->whereKey($productoId)->where('desglose_stock', true)->whereHas('variantes')->exists();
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
     * Van en orden de número (R1, R2 … R10), no de texto: ordenados como texto
     * el R10 quedaba entre el R1 y el R2, y en la bodega buscaban el rack 2 y
     * la lista «saltaba al rack 10» (video de bodega, 11-dic-2026).
     *
     * @return array<int, string> id => código
     */
    public static function racksDe(int $bodegaId): array
    {
        $racks = InventarioUbicacion::query()
            ->where('bodega_id', $bodegaId)->where('activa', true)
            ->pluck('codigo', 'id')->all();
        uasort($racks, 'strnatcasecmp');

        return $racks;
    }

    /**
     * El código de un rack nuevo como se guarda: sin espacios y en mayúsculas,
     * como los del levantamiento (R2-S4-N1-D).
     */
    public static function codigoRack(string $codigo): string
    {
        return mb_strtoupper(preg_replace('/\s+/', '', $codigo));
    }

    /**
     * Crea un rack dentro de una bodega desde la recepción (11-dic-2026: «que
     * el rack que escriban ahí se guarde en la base de datos por si otros
     * productos lo necesitan»). Si ese código ya es un rack de esa bodega, lo
     * devuelve en vez de duplicarlo. Toma la categoría de la bodega, así que
     * queda vendible como los demás racks.
     *
     * @throws \DomainException si el código está vacío, si la bodega no es una
     *                          bodega activa o si el código ya es de otra ubicación
     */
    public static function crearRack(int $bodegaId, string $codigo, User $quien, ?string $origen = null): InventarioUbicacion
    {
        $codigo = self::codigoRack($codigo);
        if ($codigo === '') {
            throw new \DomainException('Escriba el código del rack.');
        }
        if (mb_strlen($codigo) > 40) {
            throw new \DomainException('El código del rack tiene máximo 40 caracteres.');
        }
        $bodega = InventarioUbicacion::query()->whereKey($bodegaId)
            ->whereNull('bodega_id')->where('activa', true)->first();
        if (! $bodega) {
            throw new \DomainException('La orden no tiene una bodega activa donde crear el rack.');
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($bodega, $codigo, $quien, $origen) {
            $existente = InventarioUbicacion::query()->where('codigo', $codigo)->lockForUpdate()->first();
            if ($existente) {
                if ((int) $existente->bodega_id !== (int) $bodega->id) {
                    throw new \DomainException("El código {$codigo} ya es de otra ubicación ({$existente->nombre}).");
                }
                if (! $existente->activa) {
                    $existente->forceFill(['activa' => true])->save();
                }

                return $existente;
            }

            $partes = self::partesRack($codigo);

            return InventarioUbicacion::create([
                'bodega_id' => $bodega->id,
                'codigo' => $codigo,
                'nombre' => $partes['nombre'] ?? $codigo,
                'pasillo' => $partes['pasillo'] ?? null,
                'estante' => $partes['estante'] ?? null,
                'nivel' => $partes['nivel'] ?? null,
                'categoria' => $bodega->categoria,
                'activa' => true,
                'notas' => trim('Creado en la recepción'.($origen ? " de {$origen}" : '')
                    ." por {$quien->name}, ".now()->format('d-m-Y H:i').'.'),
            ]);
        });
    }

    /**
     * Pasillo, estante, nivel y nombre de un código con la forma del
     * levantamiento: R2-S4-N1-D → «Rack 2 · Sección 4 · Nivel 1 · Derecha».
     * Vacío si el código tiene otra forma (Z-PARQUEADERO).
     *
     * @return array{pasillo?: string, estante?: string, nivel?: string, nombre?: string}
     */
    private static function partesRack(string $codigo): array
    {
        if (! preg_match('/^R(\d+(?:\.\d+)?)-S(\d+)-N(\d+)(?:-([DI]))?$/', $codigo, $m)) {
            return [];
        }
        $lado = ['D' => 'Derecha', 'I' => 'Izquierda'][$m[4] ?? ''] ?? null;

        return [
            'pasillo' => $m[1],
            'estante' => $m[2],
            'nivel' => $m[3].(isset($m[4]) && $m[4] !== '' ? '-'.$m[4] : ''),
            'nombre' => "Rack {$m[1]} · Sección {$m[2]} · Nivel {$m[3]}".($lado ? " · {$lado}" : ''),
        ];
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
