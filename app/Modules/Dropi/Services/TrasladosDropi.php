<?php

namespace App\Modules\Dropi\Services;

use App\Auth\Permisos;
use App\Models\User;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Modules\Inventario\Actions\EjecutarTraslado;
use App\Modules\Inventario\Enums\EstadoTraslado;
use App\Modules\Inventario\Models\Traslado;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Traslados desde el panel de Dropi (reunión con Laida y Ara, 9-dic-2026).
 *
 * El motor es el de siempre (`EjecutarTraslado`): este servicio sólo decide
 * qué paso toca según el caso.
 *
 *  - De un rack a otro de la misma sede no hay viaje: sale y entra en un paso.
 *  - Entre sedes sale y queda «en tránsito» hasta que el destino lo recibe.
 *  - Si el origen tiene encargado y lo pide otra persona, queda en borrador
 *    hasta que el encargado lo apruebe; al aprobar, sigue solo.
 *
 * Cada paso va en una transacción: si el origen no tiene el saldo, no queda
 * ni el traslado creado ni la aprobación marcada.
 */
class TrasladosDropi
{
    public function __construct(private EjecutarTraslado $ejecutar) {}

    /**
     * @param  array<int, array{sujeto:string, cantidad:int|float|string}>  $items  sujeto «p-12» (producto sin colores) o «v-34» (un color)
     */
    public function crear(int $origenId, int $destinoId, array $items, ?string $observaciones, User $u): Traslado
    {
        if ($origenId === $destinoId) {
            throw new InvalidArgumentException('El origen y el destino no pueden ser el mismo.');
        }
        $origen = InventarioUbicacion::where('activa', true)->find($origenId);
        $destino = InventarioUbicacion::where('activa', true)->find($destinoId);
        if (! $origen || ! $destino) {
            throw new InvalidArgumentException('El origen o el destino no existe o está inactivo.');
        }

        $lineas = [];
        foreach ($items as $it) {
            [$tipo, $id] = array_pad(explode('-', (string) ($it['sujeto'] ?? ''), 2), 2, null);
            $cantidad = (float) ($it['cantidad'] ?? 0);
            if (! in_array($tipo, ['p', 'v'], true) || ! ctype_digit((string) $id) || $cantidad <= 0 || floor($cantidad) != $cantidad) {
                throw new InvalidArgumentException('Cada línea necesita un producto y una cantidad entera mayor que cero.');
            }
            $linea = $tipo === 'v'
                ? ['variante_id' => (int) $id, 'producto_id' => ProductoVariante::whereKey((int) $id)->value('producto_id')]
                : ['variante_id' => null, 'producto_id' => (int) $id];
            if (! $linea['producto_id']) {
                throw new InvalidArgumentException('Uno de los productos no existe.');
            }
            $clave = ($linea['variante_id'] ? 'v' : 'p').'-'.($linea['variante_id'] ?? $linea['producto_id']);
            if (isset($lineas[$clave])) {
                throw new InvalidArgumentException('Hay un producto repetido: póngalo en una sola línea con la cantidad total.');
            }
            $lineas[$clave] = $linea + ['cantidad_solicitada' => (int) $cantidad];
        }
        if (! $lineas) {
            throw new InvalidArgumentException('El traslado necesita al menos un producto.');
        }

        return DB::transaction(function () use ($origen, $destino, $lineas, $observaciones, $u) {
            $t = Traslado::create([
                'numero' => Traslado::siguienteNumero(),
                'origen_id' => $origen->id,
                'destino_id' => $destino->id,
                'solicitado_por' => $u->id,
                'fecha_solicitud' => now('America/Bogota')->toDateString(),
                'estado' => EstadoTraslado::Borrador,
                'motivo' => Traslado::MOTIVO_DROPI,
                'observaciones' => $observaciones ?: null,
            ]);
            foreach ($lineas as $l) {
                $t->items()->create($l);
            }

            return $this->avanzar($t->fresh(['origen.bodega', 'destino']));
        });
    }

    /** El encargado del origen (o root) aprueba, y el traslado sigue su camino. */
    public function aprobar(Traslado $t, User $u): Traslado
    {
        if (! self::puedeAprobar($t, $u)) {
            throw new InvalidArgumentException('Este traslado no está esperando su aprobación.');
        }

        return DB::transaction(function () use ($t, $u) {
            $t->forceFill(['aprobado_por' => $u->id, 'aprobado_at' => now()])->save();

            return $this->avanzar($t->fresh(['origen.bodega', 'destino']));
        });
    }

    /** El destino confirma que la mercancía llegó. */
    public function recibir(Traslado $t): Traslado
    {
        return $this->ejecutar->recibir($t);
    }

    /** Anular o rechazar: si ya había salido, el kardex vuelve con su reversa. */
    public function anular(Traslado $t, string $motivo): Traslado
    {
        if (trim($motivo) === '') {
            throw new InvalidArgumentException('Escriba por qué se anula.');
        }

        return $this->ejecutar->anular($t, trim($motivo));
    }

    public static function puedeAprobar(Traslado $t, User $u): bool
    {
        return $t->estado === EstadoTraslado::Borrador
            && $t->requiereAprobacionDelOrigen()
            && ! $t->aprobado_at
            && (Permisos::esRoot($u) || $t->responsableDelOrigen() === (int) $u->id);
    }

    private function avanzar(Traslado $t): Traslado
    {
        if ($t->requiereAprobacionDelOrigen() && ! $t->aprobado_at) {
            return $t;
        }

        return $t->esDentroDeLaMismaSede() ? $this->ejecutar->handle($t) : $this->ejecutar->enviar($t);
    }
}
