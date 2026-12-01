<?php

namespace App\Modules\Contabilidad\Actions;

use App\Models\User;
use App\Modules\Cartera\Models\MovimientoContable;
use App\Modules\Contabilidad\Enums\DestinoFiscal;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Contabilidad\Models\AsientoManual;
use App\Modules\Contabilidad\Models\CierreContable;
use App\Modules\Contabilidad\Models\PlanCuenta;
use App\Modules\Dropi\Models\DropiPedido;
use App\Support\PasoNoPermitido;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * El cierre contable de un periodo de una empresa (Lahida, reunión del
 * 30-nov-2026): un clic que lleva a cero las cuentas de ingresos, gastos y
 * costos (clases 4, 5, 6 y 7) y deja la diferencia en utilidad (360505) o
 * pérdida (361005) del ejercicio. Por mes o acumulado (semestre, año).
 *
 * Antes de cerrar, `revisar()` dice:
 *   · BLOQUEOS — lo que no deja cerrar: asientos descuadrados, saldos en
 *     cuentas de grupo o fuera del plan, otro cierre vigente que se cruza,
 *     nada que cerrar;
 *   · AVISOS — lo que deja cerrar si alguien lo acepta: costo de ventas sin
 *     su venta (pedidos sin factura), asientos manuales sin aprobar, salidas
 *     de pedidos en $0, movimientos que entraron a un periodo ya cerrado.
 *
 * El asiento de cierre va con la fecha del último día del periodo, marcado
 * como interno (SIIGO hace su propio cierre). El estado de resultados lo deja
 * fuera (EstadosFinancieros::saldosPorCuenta con `$sinCierres`): si no, un mes
 * cerrado saldría en cero. Anular lo saca del balance con su motivo.
 *
 * El periodo NO se bloquea: la sincronización con Dropi escribe con la fecha
 * original (wallet, devoluciones). Lo que entre después lo avisa la revisión.
 */
final class CerrarPeriodo
{
    /**
     * @return array{desde:string, hasta:string, cuentas: list<array{codigo:string, nombre:string, debe:float, haber:float}>,
     *     ingresos: float, costos: float, gastos: float, resultado: float, bloqueos: list<string>, avisos: list<string>}
     */
    public static function revisar(LineaNegocio $linea, string $desde, string $hasta): array
    {
        $out = ['desde' => $desde, 'hasta' => $hasta, 'cuentas' => [], 'ingresos' => 0.0, 'costos' => 0.0,
            'gastos' => 0.0, 'resultado' => 0.0, 'bloqueos' => [], 'avisos' => []];
        $libro = fn () => MovimientoContable::query()
            ->where('linea_negocio', $linea->value)
            ->whereBetween('fecha', [$desde, $hasta]);
        $m = fn (float $v) => '$'.number_format(abs($v), 0, ',', '.');

        // ---- Lo que se cerraría ----
        $saldos = $libro()
            ->where('origen_type', '<>', CierreContable::class)
            ->whereRaw("LEFT(cuenta_puc, 1) IN ('4','5','6','7')")
            ->selectRaw('cuenta_puc, SUM(debe) - SUM(haber) AS neto')
            ->groupBy('cuenta_puc')
            ->havingRaw('ABS(SUM(debe) - SUM(haber)) >= 0.01')
            ->orderBy('cuenta_puc')
            ->pluck('neto', 'cuenta_puc');
        $nombres = PlanCuenta::whereIn('codigo', $saldos->keys())->pluck('nombre', 'codigo');
        foreach ($saldos as $cuenta => $neto) {
            // Las llaves numéricas («41350104») llegan como enteros.
            $cuenta = (string) $cuenta;
            $neto = round((float) $neto, 2);
            // Al cierre va al revés de su saldo: así queda en cero.
            $out['cuentas'][] = ['codigo' => $cuenta, 'nombre' => $nombres[$cuenta] ?? 'Cuenta fuera del plan',
                'debe' => $neto < 0 ? -$neto : 0.0, 'haber' => $neto > 0 ? $neto : 0.0];
            match ($cuenta[0]) {
                '4' => $out['ingresos'] += -$neto,
                '6', '7' => $out['costos'] += $neto,
                default => $out['gastos'] += $neto,
            };
        }
        foreach (['ingresos', 'costos', 'gastos'] as $k) {
            $out[$k] = round($out[$k], 2);
        }
        $out['resultado'] = round($out['ingresos'] - $out['costos'] - $out['gastos'], 2);

        // ---- Bloqueos ----
        if (! $out['cuentas']) {
            $out['bloqueos'][] = 'No hay ingresos, costos ni gastos en el periodo: no hay nada que cerrar.';
        }

        $descuadrados = $libro()
            ->selectRaw('origen_type, origen_id, fecha, SUM(debe) - SUM(haber) AS dif')
            ->groupBy('origen_type', 'origen_id', 'fecha')
            ->havingRaw('ABS(SUM(debe) - SUM(haber)) > 0.01')
            ->limit(20)->get();
        foreach ($descuadrados as $d) {
            $out['bloqueos'][] = 'Asiento descuadrado: '.class_basename((string) $d->origen_type)." #{$d->origen_id} del "
                .Carbon::parse($d->fecha)->format('d/m/Y').' por '.$m((float) $d->dif).'.';
        }

        $malas = $libro()
            ->leftJoin('plan_cuentas as pc', 'pc.codigo', '=', 'movimientos_contables.cuenta_puc')
            ->where(fn ($q) => $q->whereNull('pc.codigo')->orWhere('pc.permite_movimiento', false))
            ->selectRaw('movimientos_contables.cuenta_puc, pc.codigo AS existe, SUM(debe) - SUM(haber) AS neto')
            ->groupBy('movimientos_contables.cuenta_puc', 'pc.codigo')
            ->havingRaw('ABS(SUM(debe) - SUM(haber)) >= 0.01')
            ->get();
        foreach ($malas as $c) {
            $out['bloqueos'][] = "La cuenta {$c->cuenta_puc} ".($c->existe ? 'es de grupo (no admite movimiento)' : 'no está en el plan de cuentas')
                .' y tiene saldo de '.$m((float) $c->neto).' en el periodo: hay que pasarlo a su auxiliar.';
        }

        $cruce = CierreContable::vigentes()->where('linea_negocio', $linea->value)
            ->where('desde', '<=', $hasta)->where('hasta', '>=', $desde)->first();
        if ($cruce) {
            $out['bloqueos'][] = "Ya está cerrado {$cruce->periodo()} (cierre #{$cruce->id}), que se cruza con este periodo. Anúlelo primero si lo quiere rehacer.";
        }

        // ---- Avisos ----
        if ($linea === LineaNegocio::Dropi) {
            $sinFactura = MovimientoContable::query()
                ->join('dropi_pedidos as p', 'p.id', '=', 'movimientos_contables.origen_id')
                ->where('movimientos_contables.origen_type', DropiPedido::class)
                ->where('movimientos_contables.linea_negocio', $linea->value)
                ->whereBetween('movimientos_contables.fecha', [$desde, $hasta])
                ->where('movimientos_contables.cuenta_puc', 'like', '6%')
                ->whereNull('p.factura_venta_id')
                ->selectRaw('COUNT(DISTINCT p.id) AS pedidos, SUM(movimientos_contables.debe) - SUM(movimientos_contables.haber) AS costo')
                ->first();
            if ((int) ($sinFactura->pedidos ?? 0) > 0) {
                $out['avisos'][] = "Costo de ventas sin su venta: {$sinFactura->pedidos} pedidos tienen costo causado por "
                    .$m((float) $sinFactura->costo).' y no tienen factura. El periodo cerraría con ese costo y sin el ingreso.';
            }

            $enCero = DB::table('inventario_movimientos')
                ->where('referencia_tipo', \App\Modules\Dropi\Services\SalidaInventarioDropi::EGRESO)
                ->where('tipo', 'egreso')
                ->whereBetween('created_at', [Carbon::parse($desde)->startOfDay(), Carbon::parse($hasta)->endOfDay()])
                ->where(fn ($q) => $q->whereNull('costo_unit')->orWhere('costo_unit', '<=', 0))
                ->whereNotExists(fn ($q) => $q->from('inventario_movimientos as a')
                    ->whereColumn('a.referencia_id', 'inventario_movimientos.referencia_id')
                    ->where('a.referencia_tipo', \App\Modules\Dropi\Services\SalidaInventarioDropi::AJUSTE_COSTO))
                ->distinct()->count('referencia_id');
            if ($enCero > 0) {
                $out['avisos'][] = "{$enCero} pedidos salieron del inventario en \$0 y no tienen costo de ventas. Los de productos que ya tienen costo "
                    .'se arreglan con «dropi:valorizar-inventario»; los que salieron antes de la carga inicial no tienen con qué valorizarse.';
            }
        }

        $sinAprobar = AsientoManual::query()->where('linea_negocio', $linea->value)
            ->where('estado', 'cuadrado')->whereNull('anulado_at')
            ->whereBetween('fecha', [$desde, $hasta])->count();
        if ($sinAprobar > 0) {
            $out['avisos'][] = "{$sinAprobar} asientos manuales del periodo siguen sin aprobar (están en el libro pero no han ido a SIIGO).";
        }

        foreach (CierreContable::vigentes()->where('linea_negocio', $linea->value)->where('hasta', '<', $desde)->get() as $previo) {
            $tarde = MovimientoContable::query()
                ->where('linea_negocio', $linea->value)
                ->whereBetween('fecha', [$previo->desde->toDateString(), $previo->hasta->toDateString()])
                ->where('origen_type', '<>', CierreContable::class)
                ->whereRaw("LEFT(cuenta_puc, 1) IN ('4','5','6','7')")
                ->where('created_at', '>', $previo->created_at)
                ->selectRaw('COUNT(*) AS n, SUM(debe) - SUM(haber) AS neto')->first();
            if ((int) ($tarde->n ?? 0) > 0) {
                $out['avisos'][] = "Después del cierre de {$previo->periodo()} entraron {$tarde->n} movimientos de resultado con fecha de ese periodo"
                    .' (neto '.$m((float) $tarde->neto).'). Para que queden cerrados, anule ese cierre y ciérrelo otra vez.';
            }
        }

        return $out;
    }

    /**
     * Cierra el periodo. Con avisos, sólo si quien cierra dice que los revisó.
     */
    public static function cerrar(LineaNegocio $linea, string $tipo, string $desde, string $hasta, User $quien, bool $avisosRevisados = false): CierreContable
    {
        return DB::transaction(function () use ($linea, $tipo, $desde, $hasta, $quien, $avisosRevisados) {
            // Otro cierre de la misma empresa al tiempo no debe colarse.
            CierreContable::where('linea_negocio', $linea->value)->lockForUpdate()->get(['id']);

            $r = self::revisar($linea, $desde, $hasta);
            if ($r['bloqueos']) {
                throw new PasoNoPermitido('No se puede cerrar: '.$r['bloqueos'][0]);
            }
            if ($r['avisos'] && ! $avisosRevisados) {
                throw new PasoNoPermitido('Hay avisos sin revisar: márquelos como revisados para cerrar.');
            }

            $cierre = CierreContable::create([
                'linea_negocio' => $linea, 'tipo' => $tipo, 'desde' => $desde, 'hasta' => $hasta,
                'ingresos' => $r['ingresos'], 'costos' => $r['costos'], 'gastos' => $r['gastos'],
                'resultado' => $r['resultado'], 'avisos' => $r['avisos'] ?: null, 'user_id' => $quien->id,
            ]);

            $base = [
                'fecha' => $hasta,
                'origen_type' => CierreContable::class,
                'origen_id' => $cierre->id,
                'linea_negocio' => $linea,
                // SIIGO hace su propio cierre: éste es de la contabilidad interna.
                'destino_fiscal' => DestinoFiscal::Interno,
                'user_id' => $quien->id,
            ];
            $periodo = $cierre->periodo();
            $lineas = [];
            foreach ($r['cuentas'] as $c) {
                $lineas[] = $base + ['cuenta_puc' => $c['codigo'], 'debe' => $c['debe'], 'haber' => $c['haber'],
                    'descripcion' => mb_substr("Cierre {$periodo} · {$c['nombre']}", 0, 255)];
            }
            if (abs($r['resultado']) >= 0.01) {
                $utilidad = $r['resultado'] > 0;
                $lineas[] = $base + [
                    'cuenta_puc' => (string) setting($utilidad ? 'contable.cta_utilidad_ejercicio' : 'contable.cta_perdida_ejercicio'),
                    'debe' => $utilidad ? 0 : -$r['resultado'],
                    'haber' => $utilidad ? $r['resultado'] : 0,
                    'descripcion' => "Cierre {$periodo} · ".($utilidad ? 'utilidad' : 'pérdida').' del ejercicio',
                ];
            }
            MovimientoContable::registrarAsientoAtomico($lineas);

            return $cierre;
        });
    }

    /** Anula el cierre: sus líneas salen del balance y el periodo vuelve a abrirse. */
    public static function anular(CierreContable $cierre, User $quien, string $motivo): CierreContable
    {
        if ($cierre->anulado_at) {
            throw new PasoNoPermitido("El cierre #{$cierre->id} ya estaba anulado.");
        }

        DB::transaction(function () use ($cierre, $quien, $motivo) {
            MovimientoContable::query()
                ->where('origen_type', CierreContable::class)
                ->where('origen_id', $cierre->id)
                ->delete();
            $cierre->update(['anulado_at' => now(), 'anulado_por' => $quien->id, 'motivo_anulacion' => $motivo]);
        });

        return $cierre;
    }

    /**
     * Desde y hasta de un periodo: «2026-11» (mes), «2026-S2» (semestre),
     * «2026» (año, acumulado de enero a diciembre).
     *
     * @return array{0: string, 1: string, 2: string}  [tipo, desde, hasta]
     */
    public static function periodo(string $tipo, string $valor): array
    {
        $tz = 'America/Bogota';

        return match ($tipo) {
            'mes' => [
                'mes',
                Carbon::createFromFormat('Y-m-d', $valor.'-01', $tz)->startOfMonth()->toDateString(),
                Carbon::createFromFormat('Y-m-d', $valor.'-01', $tz)->endOfMonth()->toDateString(),
            ],
            'semestre' => (function () use ($valor, $tz) {
                [$anio, $s] = explode('-S', $valor);
                $inicio = Carbon::create((int) $anio, $s === '1' ? 1 : 7, 1, 0, 0, 0, $tz);

                return ['semestre', $inicio->toDateString(), $inicio->copy()->addMonths(5)->endOfMonth()->toDateString()];
            })(),
            'anio' => ['anio', "{$valor}-01-01", "{$valor}-12-31"],
            default => throw new \InvalidArgumentException("Tipo de periodo desconocido: {$tipo}"),
        };
    }
}
