<?php

namespace App\Modules\Inventario\Services;

use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Modules\Inventario\Enums\MotivoCargaInventario;
use App\Modules\Inventario\Models\CargaInventario;

/**
 * Valorización de inventario por categoría (reunión con Laida, 9-dic-2026,
 * punto 8): referencia, descripción, cantidad, costo y total, con subtotal por
 * categoría y total general. «Con qué inventario inicial empecé», para
 * entregarle los saldos iniciales a Ana.
 *
 *  · `deCarga()`: lo que entró con una carga, al costo con que entró. Suma
 *    igual que RegistrarCargaInventario::cerrar(), así que su total es el
 *    `total_valor` de la carga y el de su asiento.
 *  · `deHoy()`: el saldo de cada referencia a costo promedio ponderado de sus
 *    entradas con costo, como el «Reporte de stock por bodega».
 *
 * @phpstan-type Fila array{referencia: string, descripcion: string, cantidad: float, costo: float, total: float}
 * @phpstan-type Grupo array{categoria: string, filas: list<Fila>, cantidad: float, total: float}
 * @phpstan-type Informe array{titulo: string, grupos: list<Grupo>, cantidad: float, total: float, sin_costo: int, negativos: int}
 */
class ValorizacionInventario
{
    public const SIN_CATEGORIA = 'Sin categoría';

    /** @return Informe */
    public function deCarga(CargaInventario $carga): array
    {
        $movs = InventarioMovimiento::query()
            ->where('referencia_tipo', CargaInventario::class)
            ->where('referencia_id', $carga->id)
            ->get(['producto_id', 'variante_id', 'cantidad', 'costo_unit']);
        if ($carga->motivo === MotivoCargaInventario::TrasladoGreatBaby) {
            // El traslado escribe también la salida de Great Baby: cuenta lo que entra.
            $movs = $movs->filter(fn ($m) => (float) $m->cantidad > 0);
        }

        $porSujeto = [];
        foreach ($movs as $m) {
            $llave = self::llave($m->variante_id, $m->producto_id);
            $porSujeto[$llave] ??= ['cantidad' => 0.0, 'total' => 0.0];
            $porSujeto[$llave]['cantidad'] += (float) $m->cantidad;
            $porSujeto[$llave]['total'] += round(abs((float) $m->cantidad) * (float) ($m->costo_unit ?? 0), 2);
        }

        return $this->armar("Inventario inicial · carga {$carga->numero} · ".$carga->created_at?->timezone('America/Bogota')->format('Y-m-d'), $porSujeto, 0);
    }

    /** @return Informe */
    public function deHoy(): array
    {
        $costos = $this->costosPromedio();
        $porSujeto = [];
        foreach ($this->saldos() as $llave => $cantidad) {
            $porSujeto[$llave]['cantidad'] = $cantidad;
        }
        $negativos = 0;
        foreach ($porSujeto as $llave => $s) {
            if ($s['cantidad'] <= 0) {
                // Saldo negativo (se empacó sin stock en el ERP) o en cero: no se valoriza.
                $negativos += $s['cantidad'] < 0 ? 1 : 0;
                unset($porSujeto[$llave]);

                continue;
            }
            $porSujeto[$llave]['total'] = round($s['cantidad'] * ($costos[$llave] ?? 0), 2);
        }

        return $this->armar('Inventario de hoy · '.now('America/Bogota')->format('Y-m-d H:i').' · costo promedio', $porSujeto, $negativos);
    }

    /**
     * Costo promedio ponderado de las entradas con costo, por `v:{id}` / `p:{id}`.
     * También lo usa el informe de precios (punto 14).
     *
     * @return array<string, float>
     */
    public function costosPromedio(): array
    {
        $costos = [];
        $entradas = InventarioMovimiento::query()
            ->selectRaw('variante_id, producto_id, SUM(cantidad * costo_unit) AS valor, SUM(cantidad) AS cant')
            ->where('cantidad', '>', 0)->where('costo_unit', '>', 0)
            ->groupBy('variante_id', 'producto_id')
            ->get();
        // Una variante promedia sus entradas aunque alguna no traiga producto_id.
        $acum = [];
        foreach ($entradas as $e) {
            $llave = self::llave($e->variante_id, $e->producto_id);
            $acum[$llave]['valor'] = ($acum[$llave]['valor'] ?? 0) + (float) $e->valor;
            $acum[$llave]['cant'] = ($acum[$llave]['cant'] ?? 0) + (float) $e->cant;
        }
        foreach ($acum as $llave => $a) {
            $costos[$llave] = $a['cant'] > 0 ? round($a['valor'] / $a['cant'], 4) : 0.0;
        }

        return $costos;
    }

    /**
     * Saldo de cada referencia en todo el inventario, por `v:{id}` / `p:{id}`
     * (ceros y negativos incluidos).
     *
     * @return array<string, float>
     */
    public function saldos(): array
    {
        $out = [];
        $filas = InventarioMovimiento::query()
            ->selectRaw('variante_id, producto_id, SUM(cantidad) AS saldo')
            ->groupBy('variante_id', 'producto_id')
            ->get();
        foreach ($filas as $s) {
            $llave = self::llave($s->variante_id, $s->producto_id);
            $out[$llave] = ($out[$llave] ?? 0) + (float) $s->saldo;
        }

        return $out;
    }

    /**
     * @param  array<string, array{cantidad: float, total: float}>  $porSujeto
     * @return Informe
     */
    private function armar(string $titulo, array $porSujeto, int $negativos): array
    {
        $vIds = $pIds = [];
        foreach (array_keys($porSujeto) as $llave) {
            [$t, $id] = explode(':', $llave);
            $t === 'v' ? $vIds[] = (int) $id : $pIds[] = (int) $id;
        }
        $variantes = ProductoVariante::with('producto.categoriaMaestra')->whereIn('id', $vIds)->get()->keyBy('id');
        $productos = Producto::with('categoriaMaestra')->whereIn('id', $pIds)->get()->keyBy('id');

        $grupos = [];
        $sinCosto = 0;
        foreach ($porSujeto as $llave => $s) {
            [$t, $id] = explode(':', $llave);
            $v = $t === 'v' ? $variantes->get((int) $id) : null;
            $p = $v?->producto ?? ($t === 'p' ? $productos->get((int) $id) : null);
            $categoria = trim((string) ($p?->categoriaMaestra?->nombre ?: $p?->categoria)) ?: self::SIN_CATEGORIA;
            $color = trim(implode(' ', array_filter([$v?->color_nombre, $v?->talla])));
            $cantidad = (float) $s['cantidad'];
            $total = round((float) $s['total'], 2);
            if ($total <= 0) {
                $sinCosto++;
            }
            $grupos[$categoria][] = [
                'referencia' => (string) ($v?->codigo_barras ?: $p?->referencia ?: "#{$id}"),
                'descripcion' => trim(($p?->nombre ?? '(producto borrado)').($color !== '' ? " · {$color}" : '')),
                'cantidad' => $cantidad,
                'costo' => $cantidad != 0.0 ? round($total / $cantidad, 2) : 0.0,
                'total' => $total,
            ];
        }

        // Por nombre de categoría, con «Sin categoría» al final; adentro, por descripción.
        uksort($grupos, fn ($a, $b) => [$a === self::SIN_CATEGORIA, $a] <=> [$b === self::SIN_CATEGORIA, $b]);
        $salida = [];
        foreach ($grupos as $categoria => $filas) {
            usort($filas, fn ($a, $b) => strcasecmp($a['descripcion'], $b['descripcion']));
            $salida[] = [
                'categoria' => $categoria,
                'filas' => $filas,
                'cantidad' => array_sum(array_column($filas, 'cantidad')),
                'total' => round(array_sum(array_column($filas, 'total')), 2),
            ];
        }

        return [
            'titulo' => $titulo,
            'grupos' => $salida,
            'cantidad' => array_sum(array_column($salida, 'cantidad')),
            'total' => round(array_sum(array_column($salida, 'total')), 2),
            'sin_costo' => $sinCosto,
            'negativos' => $negativos,
        ];
    }

    private static function llave(?int $varianteId, ?int $productoId): string
    {
        return $varianteId ? "v:{$varianteId}" : "p:{$productoId}";
    }
}
