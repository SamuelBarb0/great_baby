<?php

namespace App\Modules\Dropi\Actions;

use App\Modules\Cartera\Models\MovimientoContable;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Modules\Dropi\Services\SalidaInventarioDropi;
use App\Modules\Dropi\Support\CostoArranqueDropi;
use App\Modules\Dropi\Support\CuentasDropi;
use App\Modules\Inventario\Actions\RegistrarCargaInventario;
use App\Modules\Inventario\Enums\MotivoCargaInventario;
use App\Modules\Inventario\Models\CargaInventario;
use App\Modules\Inventario\Support\CostoPromedio;
use Illuminate\Support\Facades\DB;

/**
 * Le pone costo al inventario de Dropi que entró en $0, y a lo que ya se vendió
 * de él (29-nov-2026).
 *
 * El inventario inicial de Dropi (CI-2026-000001, 19-nov) entró con 32.588
 * unidades y ninguna con costo: no hubo asiento y cada empaque desde entonces
 * causó costo de ventas en cero. Samuel decidió valorizarlo con el precio de
 * Dropi cuando no hay costo de compra (CostoArranqueDropi).
 *
 * El kardex no se edita, así que todo va con movimientos nuevos `ajuste_costo`:
 *
 *   1. Por cada referencia de la carga que no tiene costo, un par en la misma
 *      bodega: sale sin costo y vuelve a entrar con costo. El saldo no cambia
 *      y el costo promedio queda con el costo nuevo. Luego el asiento de la
 *      carga (inventario contra la cuenta del motivo, con la fecha de la carga).
 *   2. Por cada pedido que salió en $0 desde esa carga, el costo que le faltó
 *      (SalidaInventarioDropi::causarCostoPendiente), con su asiento de costo
 *      de ventas en la fecha en que salió.
 *
 * Sólo cargas de inventario inicial o sobrante: una compra a precio de Dropi
 * crearía una deuda con el proveedor por un valor que nadie facturó, y el
 * traslado ya trae el costo de Great Baby.
 *
 * Sin `$aplicar` no escribe nada y dice cuánto haría. Se puede correr de nuevo:
 * lo que ya tiene costo no se toca, y lo que entonces no tenía precio y ahora
 * sí, se valoriza en la siguiente corrida.
 */
class ValorizarInventarioDropi
{
    private const MOTIVOS = [MotivoCargaInventario::SaldoInicial, MotivoCargaInventario::Sobrante];

    /**
     * @return array{aplicado: bool, cargas: list<array>, pedidos: int, unidades_pedidos: int, valor_pedidos: float, sin_costo: list<string>, desde: ?string}
     */
    public function handle(bool $aplicar = false, ?int $userId = null): array
    {
        $out = ['aplicado' => $aplicar, 'cargas' => [], 'pedidos' => 0, 'unidades_pedidos' => 0, 'valor_pedidos' => 0.0, 'sin_costo' => [], 'desde' => null];

        $cargas = CargaInventario::query()
            ->where('canal', 'dropi')
            ->whereIn('motivo', array_map(fn ($m) => $m->value, self::MOTIVOS))
            ->orderBy('id')
            ->get();
        if ($cargas->isEmpty()) {
            return $out;
        }

        // Costo planeado por sujeto, para estimar los pedidos en la simulación
        // (antes de aplicar, el costo promedio de la bodega todavía da cero).
        $planeado = [];
        foreach ($cargas as $carga) {
            $out['cargas'][] = $this->valorizarCarga($carga, $aplicar, $userId, $planeado, $out['sin_costo']);
        }

        $desde = $cargas->sortBy('created_at')->first()->created_at;
        $out['desde'] = $desde->copy()->timezone('America/Bogota')->toDateTimeString();

        $pedidos = InventarioMovimiento::query()
            ->where('referencia_tipo', SalidaInventarioDropi::EGRESO)
            ->where('tipo', 'egreso')
            ->where('created_at', '>=', $desde)
            ->where(fn ($q) => $q->whereNull('costo_unit')->orWhere('costo_unit', '<=', 0))
            ->distinct()->orderBy('referencia_id')->pluck('referencia_id');

        $salida = app(SalidaInventarioDropi::class);
        foreach ($pedidos as $pedidoId) {
            $pedido = DropiPedido::find($pedidoId);
            if (! $pedido) {
                continue;
            }
            $r = $aplicar
                ? DB::transaction(fn () => $salida->causarCostoPendiente($pedido, $userId))
                : $this->estimarPedido($pedidoId, $planeado);
            if ($r['unidades'] > 0) {
                $out['pedidos']++;
                $out['unidades_pedidos'] += $r['unidades'];
                $out['valor_pedidos'] += $r['valor'];
            }
            foreach ($r['sin_costo'] as $ref) {
                $out['sin_costo'][] = $ref;
            }
        }

        $out['valor_pedidos'] = round($out['valor_pedidos'], 2);
        $out['sin_costo'] = array_values(array_unique($out['sin_costo']));
        sort($out['sin_costo']);

        return $out;
    }

    /**
     * @param  array<string, float>  $planeado  clave CostoPromedio::clave => costo
     * @param  list<string>  $sinCosto
     * @return array{numero: string, referencias: int, unidades: int, valor: float, asiento: string}
     */
    private function valorizarCarga(CargaInventario $carga, bool $aplicar, ?int $userId, array &$planeado, array &$sinCosto): array
    {
        $r = ['numero' => $carga->numero, 'referencias' => 0, 'unidades' => 0, 'valor' => 0.0, 'asiento' => 'nada que asentar'];

        $pendientes = InventarioMovimiento::query()
            ->where('referencia_tipo', CargaInventario::class)
            ->where('referencia_id', $carga->id)
            ->where('tipo', '<>', 'ajuste_costo')
            ->where('cantidad', '>', 0)
            ->where(fn ($q) => $q->whereNull('costo_unit')->orWhere('costo_unit', '<=', 0))
            ->selectRaw('variante_id, producto_id, ubicacion_id, SUM(cantidad) AS unidades')
            ->groupBy('variante_id', 'producto_id', 'ubicacion_id')
            ->toBase()->get();

        // Lo que una corrida anterior ya compensó (la salida sin costo del par).
        $hechos = InventarioMovimiento::query()
            ->where('referencia_tipo', CargaInventario::class)
            ->where('referencia_id', $carga->id)
            ->where('tipo', 'ajuste_costo')
            ->where('cantidad', '<', 0)
            ->selectRaw('variante_id, producto_id, ubicacion_id, -SUM(cantidad) AS unidades')
            ->groupBy('variante_id', 'producto_id', 'ubicacion_id')
            ->toBase()->get()
            ->keyBy(fn ($x) => "{$x->variante_id}|{$x->producto_id}|{$x->ubicacion_id}");

        $plan = [];
        foreach ($pendientes as $p) {
            $n = (int) $p->unidades - (int) ($hechos->get("{$p->variante_id}|{$p->producto_id}|{$p->ubicacion_id}")?->unidades ?? 0);
            if ($n <= 0) {
                continue;
            }
            $varianteId = $p->variante_id ? (int) $p->variante_id : null;
            $productoId = $p->producto_id ? (int) $p->producto_id : null;
            $costo = CostoArranqueDropi::de($varianteId, $productoId);
            $producto = $varianteId ? ProductoVariante::with('producto')->find($varianteId)?->producto : Producto::find($productoId);
            if ($costo === null) {
                $sinCosto[] = $producto?->referencia ?? "#{$productoId}";

                continue;
            }
            $planeado[CostoPromedio::clave($varianteId, $varianteId ? null : $productoId)] = $costo;
            $plan[] = compact('varianteId', 'productoId', 'producto', 'n', 'costo') + ['ubicacionId' => (int) $p->ubicacion_id];
            $r['referencias']++;
            $r['unidades'] += $n;
            $r['valor'] += round($n * $costo, 2);
        }
        $r['valor'] = round($r['valor'], 2);

        if (! $plan) {
            return $r;
        }
        if (! $aplicar) {
            $r['asiento'] = 'se asentaría';

            return $r;
        }

        DB::transaction(function () use ($carga, $plan, $userId, &$r) {
            foreach ($plan as $x) {
                foreach ([[-$x['n'], null], [$x['n'], $x['costo']]] as [$cantidad, $costoUnit]) {
                    InventarioMovimiento::create([
                        'variante_id' => $x['varianteId'],
                        'producto_id' => $x['productoId'],
                        'ubicacion_id' => $x['ubicacionId'],
                        'tipo' => 'ajuste_costo',
                        'cantidad' => $cantidad,
                        'costo_unit' => $costoUnit,
                        'referencia_tipo' => CargaInventario::class,
                        'referencia_id' => $carga->id,
                        'user_id' => $userId,
                        'notas' => "{$carga->numero} · Costo que le faltó a la carga (costo de compra o, si no hay, precio Dropi)",
                    ]);
                }
            }

            $yaAsentada = MovimientoContable::query()
                ->where('origen_type', CargaInventario::class)
                ->where('origen_id', $carga->id)
                ->exists();
            if ($yaAsentada) {
                $this->asentarIncremento($carga, $plan, $userId);
                $r['asiento'] = 'asiento adicional';
            } else {
                // La carga guardó su contrapartida al abrirse. La del 19-nov se
                // abrió antes de que existieran las cuentas de Dropi y quedó con
                // la del ERP (3705, un grupo): como todavía no tiene asiento,
                // se le pone la de Dropi antes de escribirlo.
                $carga->forceFill(['cuenta_contrapartida' => CuentasDropi::contrapartidaCarga($carga->motivo)])->save();
                $r['asiento'] = 'asiento de la carga';
            }
            // Totales de la carga y, si no tenía, su asiento completo.
            RegistrarCargaInventario::cerrar($carga->refresh());
        });

        return $r;
    }

    /**
     * La carga ya tenía asiento (una parte sí traía costo): se asienta sólo lo
     * que se valorizó ahora, con las mismas cuentas que usa `cerrar()`.
     *
     * @param  list<array{producto: ?Producto, n: int, costo: float}>  $plan
     */
    private function asentarIncremento(CargaInventario $carga, array $plan, ?int $userId): void
    {
        $base = [
            'fecha' => $carga->created_at->copy()->timezone('America/Bogota')->toDateString(),
            'origen_type' => CargaInventario::class,
            'origen_id' => $carga->id,
            'linea_negocio' => LineaNegocio::Dropi,
            'user_id' => $userId,
        ];
        $cc = setting('contable.centro_costo_default');
        $base['centro_costo'] = ($cc !== null && $cc !== '') ? (string) $cc : null;

        $porCuenta = [];
        foreach ($plan as $x) {
            $cuenta = (string) (CuentasDropi::inventario($x['producto']) ?: setting('contable.cta_inventario_default'));
            $porCuenta[$cuenta] = ($porCuenta[$cuenta] ?? 0) + round($x['n'] * $x['costo'], 2);
        }

        $lineas = [];
        foreach ($porCuenta as $cuenta => $valor) {
            $lineas[] = $base + [
                'cuenta_puc' => $cuenta, 'debe' => round($valor, 2), 'haber' => 0,
                'descripcion' => mb_substr("{$carga->numero} · Costo que le faltó al inventario · {$carga->motivo->label()}", 0, 255),
            ];
        }
        $lineas[] = $base + [
            'cuenta_puc' => $carga->cuenta_contrapartida,
            'tercero_type' => $carga->tercero_id ? \App\Models\Contacto::class : null,
            'tercero_id' => $carga->tercero_id,
            'debe' => 0, 'haber' => round(array_sum(array_column($lineas, 'debe')), 2),
            'descripcion' => mb_substr("{$carga->numero} · {$carga->motivo->label()} · costo que le faltó", 0, 255),
        ];

        MovimientoContable::registrarAsientoAtomico($lineas);
    }

    /**
     * Lo que causaría un pedido, sin escribir: el costo promedio de hoy y, si
     * da cero, el que le pondría la valorización de la carga.
     *
     * @param  array<string, float>  $planeado
     * @return array{unidades: int, valor: float, sin_costo: list<string>}
     */
    private function estimarPedido(int $pedidoId, array $planeado): array
    {
        $out = ['unidades' => 0, 'valor' => 0.0, 'sin_costo' => []];
        $filas = InventarioMovimiento::query()
            ->whereIn('referencia_tipo', [SalidaInventarioDropi::EGRESO, SalidaInventarioDropi::REVERSO])
            ->where('referencia_id', $pedidoId)
            ->where(fn ($q) => $q->whereNull('costo_unit')->orWhere('costo_unit', '<=', 0))
            ->selectRaw('variante_id, producto_id, ubicacion_id, -SUM(cantidad) AS unidades')
            ->groupBy('variante_id', 'producto_id', 'ubicacion_id')
            ->toBase()->get();

        foreach ($filas as $f) {
            $n = (int) $f->unidades;
            if ($n <= 0) {
                continue;
            }
            $varianteId = $f->variante_id ? (int) $f->variante_id : null;
            $productoId = $varianteId ? null : (int) $f->producto_id;
            $clave = CostoPromedio::clave($varianteId, $productoId);
            $sede = (int) (InventarioUbicacion::whereKey((int) $f->ubicacion_id)->value('bodega_id') ?: $f->ubicacion_id);
            $costo = (float) (CostoPromedio::porUbicaciones([['variante_id' => $varianteId, 'producto_id' => $productoId]], InventarioUbicacion::laSedeYSusPosiciones($sede))[$clave] ?? 0);
            $costo = $costo > 0 ? $costo : ($planeado[$clave] ?? CostoArranqueDropi::de($varianteId, (int) $f->producto_id) ?? 0);
            if ($costo <= 0) {
                $out['sin_costo'][] = Producto::whereKey((int) $f->producto_id)->value('referencia') ?? "#{$f->producto_id}";

                continue;
            }
            $out['unidades'] += $n;
            $out['valor'] += round($n * $costo, 2);
        }

        return $out;
    }
}
