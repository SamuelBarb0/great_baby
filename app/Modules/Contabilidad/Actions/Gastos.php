<?php

namespace App\Modules\Contabilidad\Actions;

use App\Models\Contacto;
use App\Models\User;
use App\Modules\Contabilidad\Enums\DestinoFiscal;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Contabilidad\Models\MovimientoCaja;
use App\Modules\Contabilidad\Support\CatalogoGastos;
use App\Modules\Gerencia\Models\GastoOperativo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * El ciclo de un gasto operativo: pedirlo, aprobarlo (se causa), rechazarlo,
 * pagarlo (sale de caja o banco) y reclasificarlo.
 *
 * Vivía en GastosController; se sacó (7-nov) para que el panel de Dropi lo
 * haga con las mismas reglas. Los datos llegan ya validados por quien llama.
 */
final class Gastos
{
    public static function puedeAprobar(?User $u): bool
    {
        // Aprobar un gasto lo vuelve costo. La casilla propia permite dárselo
        //   al operador sin abrirle la firma a todo el que ve contabilidad.
        return \App\Auth\Permisos::puede($u, 'contabilidad_aprobar_gastos');
    }

    /**
     * @param array{fecha:string, categoria:string, descripcion:string, monto:float, proveedor?:?string,
     *     factura_ref?:?string, metodo_pago:string, tipo:string, notas?:?string,
     *     proveedor_id?:?int, acreedor_id?:?int, cuenta_por_pagar?:?string, acreedor?:?string, adjuntos?:?array, declara?:?bool, motivo_destino?:?string} $data
     *     `acreedor`: quién lo pagó por nosotros, o sea a quién se le debe.
     *     `proveedor_id`, `acreedor_id`: sus fichas de Terceros; si vienen, el
     *     nombre sale de la ficha.
     *     `declara`: lo que respondió quien lo registra; sin respuesta se
     *     deduce de si trae factura.
     */
    public static function crear(array $data, User $quien, LineaNegocio $linea = LineaNegocio::GreatBaby): GastoOperativo
    {
        $numero = 'GO-' . now()->format('ym') . '-' . str_pad((string) (GastoOperativo::whereYear('created_at', now()->year)->count() + 1), 4, '0', STR_PAD_LEFT);

        /*
         * Un gasto sin factura del proveedor no se puede declarar: no hay con
         * que soportar el IVA ni el costo ante la DIAN. Se marca interno por
         * defecto, que es lo conservador, y queda VISIBLE para que el contador
         * lo cambie si la factura aparece despues.
         */
        $sinFactura = trim((string) ($data['factura_ref'] ?? '')) === '';
        $declara = $data['declara'] ?? ! $sinFactura;
        $motivo = trim((string) ($data['motivo_destino'] ?? ''));
        unset($data['declara']);

        if ($declara && $sinFactura) {
            throw ValidationException::withMessages([
                'factura_ref' => 'Para declararlo hace falta el número de la factura del proveedor.',
            ]);
        }

        $data['acreedor'] = self::nombreDeAcreedor($data['acreedor'] ?? null);
        $data = [...$data, ...self::nombresDeTerceros($data['proveedor_id'] ?? null, $data['acreedor_id'] ?? null)];

        return GastoOperativo::create([
            ...$data,
            'numero' => $numero,
            'solicita_id' => $quien->id,
            'estado' => 'pendiente',
            'cuenta_puc' => CatalogoGastos::cuentaDe($data['categoria']),
            'destino_fiscal' => $declara ? DestinoFiscal::Siigo : DestinoFiscal::Interno,
            'motivo_destino' => $declara ? null : ($motivo ?: ($sinFactura ? 'Sin factura del proveedor' : 'No se declara')),
            'linea_negocio' => $linea,
        ]);
    }

    /**
     * El mismo acreedor siempre escrito igual: «great baby » y «Great Baby»
     * son una sola deuda, no dos.
     */
    public static function nombreDeAcreedor(?string $nombre): ?string
    {
        $nombre = Str::squish((string) $nombre);
        if ($nombre === '') {
            return null;
        }

        return self::acreedores()->first(fn (string $a) => Str::lower($a) === Str::lower($nombre)) ?? $nombre;
    }

    /**
     * Las fichas escogidas, con su nombre en los textos que leen /app y el libro.
     *
     * @return array<string,int|string>
     */
    private static function nombresDeTerceros(?int $proveedorId, ?int $acreedorId): array
    {
        $datos = [];
        foreach (['proveedor' => $proveedorId, 'acreedor' => $acreedorId] as $campo => $id) {
            if ($id) {
                $datos["{$campo}_id"] = $id;
                $datos[$campo] = Str::limit(Contacto::withTrashed()->findOrFail($id)->nombreDisplay(), 190);
            }
        }

        return $datos;
    }

    /** Los que ya se han usado, con Great Baby siempre de primero. */
    public static function acreedores(): Collection
    {
        return collect(['Great Baby'])
            ->merge(GastoOperativo::whereNotNull('acreedor')->distinct()->orderBy('acreedor')->pluck('acreedor'))
            ->unique(fn (string $a) => Str::lower($a))->values();
    }

    /** Suma soportes (voucher, recibo, factura) a los que ya tenga; no reemplaza ninguno. */
    public static function adjuntar(GastoOperativo $g, array $rutas): GastoOperativo
    {
        $rutas = array_values(array_filter($rutas, 'filled'));
        if ($rutas === []) {
            return $g;
        }

        return DB::transaction(function () use ($g, $rutas) {
            $fresco = GastoOperativo::whereKey($g->id)->lockForUpdate()->firstOrFail();
            $fresco->update(['adjuntos' => [...($fresco->adjuntos ?? []), ...$rutas]]);

            return $fresco;
        });
    }

    public static function aprobar(GastoOperativo $g, User $quien): GastoOperativo
    {
        abort_unless(self::puedeAprobar($quien), 403);

        /*
         * Solo se aprueba lo PENDIENTE. Sin esto, un POST directo o una pestana
         * vieja devolvia a «aprobado» un gasto ya pagado: la caja ya habia
         * salido en el libro y la pantalla lo mostraba como pendiente de pagar.
         */
        abort_unless($g->estado === 'pendiente', 422, 'Sólo se puede aprobar un gasto pendiente.');

        $g->update(['estado' => 'aprobado', 'aprueba_id' => $quien->id]);

        // La obligacion ya existe aunque no se haya pagado: se causa ahora.
        app(RegistrarAsientoGasto::class)->causar($g->fresh());

        return $g;
    }

    public static function rechazar(GastoOperativo $g, User $quien, string $motivo): GastoOperativo
    {
        abort_unless(self::puedeAprobar($quien), 403);

        $g->update([
            'estado' => 'rechazado', 'aprueba_id' => $quien->id,
            'notas' => trim(($g->notas ?: '') . "\n[RECHAZO] " . $motivo),
        ]);

        return $g;
    }

    /**
     * Si sale en efectivo, de qué caja: el movimiento se crea acá para que
     * aterrice en el arqueo de ese día y la plata que falta tenga explicación.
     *
     * Lo que pagó un tercero se le devuelve a él: ahí hay que decir de qué
     * banco (o caja) sale, porque el banco por defecto es el de Great Baby y
     * la deuda quedaría «pagada» con la plata de quien la cobra.
     */
    public static function pagar(GastoOperativo $g, User $quien, ?int $cajaId, ?string $metodo = null, ?string $cuentaBanco = null, ?string $fecha = null): GastoOperativo
    {
        abort_unless($quien->esContable(), 403);
        abort_unless($g->estado === 'aprobado', 422, 'Sólo aprobados pueden marcarse pagados.');

        abort_if(filled($g->acreedor) && ! $cajaId && blank($cuentaBanco), 422,
            "Este gasto lo pagó {$g->acreedor}: págalo desde Gastos · Dropi, diciendo de qué banco o caja sale.");

        DB::transaction(function () use ($g, $quien, $cajaId, $metodo, $cuentaBanco, $fecha) {
            $g->update([
                'estado' => 'pagado',
                'caja_id' => $cajaId,
                'metodo_pago' => $metodo ?? $g->metodo_pago,
                'cuenta_banco' => $cuentaBanco,
                'pagado_el' => $fecha,
            ]);

            if ($cajaId) {
                MovimientoCaja::create([
                    'caja_id' => $cajaId,
                    'fecha' => now('America/Bogota')->toDateString(),
                    'tipo' => 'gasto',
                    'descripcion' => "Gasto {$g->numero} · {$g->descripcion}",
                    // El proveedor es a quien se le entregó la plata (o el
                    // tercero que ya le había pagado); si no hay, queda quien
                    // lo solicitó, que es quien la recibió.
                    'entregado_a' => $g->acreedor ?: $g->proveedor ?: ($g->solicita?->name ?? 'Sin registrar'),
                    'valor' => $g->monto,
                    'user_id' => $quien->id,
                ]);
            }

            // Cancela el pasivo contra caja o banco segun el medio de pago.
            app(RegistrarAsientoGasto::class)->pagar($g->fresh());
        });

        return $g;
    }

    /**
     * Lo que el contador decide: contra qué cuenta va y si se declara. Rehace
     * el asiento en vez de parchearlo, para que el libro no siga mostrando la
     * cuenta vieja hasta el cierre.
     */
    public static function reclasificar(GastoOperativo $g, ?string $cuenta, DestinoFiscal $destino, ?string $motivo, ?LineaNegocio $linea = null, ?string $cuentaPorPagar = null,
        ?int $proveedorId = null, ?int $acreedorId = null): GastoOperativo
    {
        $motivo = trim((string) $motivo);

        if ($destino !== DestinoFiscal::Siigo && $motivo === '') {
            throw ValidationException::withMessages([
                'motivo' => 'Para que el gasto no se declare hay que escribir por qué.',
            ]);
        }

        $g->update([
            'cuenta_puc' => $cuenta ?: null,
            'cuenta_por_pagar' => $cuentaPorPagar ?: $g->cuenta_por_pagar,
            'destino_fiscal' => $destino,
            'motivo_destino' => $destino === DestinoFiscal::Siigo ? null : $motivo,
            'linea_negocio' => $linea ?? $g->linea_negocio,
            ...self::nombresDeTerceros($proveedorId, $acreedorId),
        ]);

        app(RegistrarAsientoGasto::class)->rehacer($g->fresh());

        return $g;
    }
}
