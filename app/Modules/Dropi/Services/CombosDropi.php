<?php

namespace App\Modules\Dropi\Services;

use App\Modules\Dropi\Actions\EjecutarOperacionDropi;
use App\Modules\Dropi\Actions\PartirComboEnPiezas;
use App\Modules\Dropi\Actions\ResolverEstadoInicial;
use App\Modules\Dropi\Clients\DropiWebClient;
use App\Modules\Dropi\Models\DropiComboPieza;
use App\Modules\Dropi\Models\DropiPedidoItem;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Combos de Dropi armados con piezas del ERP (5-dic-2026, Lahida): la receta
 * de cada llave, y el stock que le toca al combo en Dropi, que es el de la
 * pieza más escasa (500, 300 y 200 dan 200 combos; como el sistema anterior).
 */
class CombosDropi
{
    public const CONCEPTO = 'Stock de combos según las piezas del ERP';

    public function __construct(
        protected ResolverEstadoInicial $resolverEstado,
        protected PartirComboEnPiezas $partir,
    ) {}

    /**
     * Guarda la receta de una llave (vacía = deja de ser combo) y la aplica a
     * los pedidos que todavía no se alistan.
     *
     * @param  list<array{destino: string, cantidad: int|string}>  $piezas  destino 'v:<variante>' / 'p:<producto>'
     * @return array{lineas: int, pedidos_liberados: int}
     */
    public function guardarReceta(string $llave, array $piezas, ?int $userId): array
    {
        $filas = [];
        foreach ($piezas as $p) {
            [$tipo, $id] = array_pad(explode(':', (string) ($p['destino'] ?? ''), 2), 2, null);
            $cantidad = (int) ($p['cantidad'] ?? 1);
            if ($cantidad < 1 || $cantidad > 99) {
                throw new \DomainException('La cantidad de cada pieza va de 1 a 99.');
            }
            if ($tipo === 'v' && ($v = ProductoVariante::find((int) $id))) {
                $filas[] = ['variante_id' => $v->id, 'producto_id' => $v->producto_id, 'cantidad' => $cantidad];
            } elseif ($tipo === 'p' && Producto::whereKey((int) $id)->exists()) {
                $filas[] = ['variante_id' => null, 'producto_id' => (int) $id, 'cantidad' => $cantidad];
            } else {
                throw new \DomainException('Una de las piezas ya no está en el ERP: búsquela de nuevo.');
            }
        }

        DB::transaction(function () use ($llave, $filas, $userId) {
            DropiComboPieza::where('sku_dropi', $llave)->delete();
            foreach ($filas as $f) {
                DropiComboPieza::create($f + ['sku_dropi' => $llave, 'creado_por' => $userId]);
            }
        });

        return $this->partir->aplicarALlave($llave, $userId);
    }

    /**
     * La receta de varias llaves, para mostrarla: llave => [['destino','nombre','cantidad']].
     *
     * @param  list<string>  $llaves
     * @return array<string, list<array{destino: string, nombre: string, cantidad: int}>>
     */
    public static function recetas(array $llaves): array
    {
        if ($llaves === []) {
            return [];
        }

        return DropiComboPieza::query()->whereIn('sku_dropi', $llaves)
            ->with(['producto', 'variante.producto'])->orderBy('id')->get()
            ->groupBy('sku_dropi')
            ->map(fn ($g) => $g->map(fn (DropiComboPieza $p) => [
                'destino' => $p->variante_id ? 'v:' . $p->variante_id : 'p:' . $p->producto_id,
                'nombre' => $p->nombre(),
                'cantidad' => (int) $p->cantidad,
            ])->values()->all())
            ->all();
    }

    /** Estados en que un pedido ya pidió sus unidades pero el inventario aún no sale (sale al empacar). */
    public const ESTADOS_COMPROMETEN = ['pending', 'pendiente_inventario', 'alistando'];

    /** @var array<string, int>|null */
    private ?array $comprometido = null;

    /**
     * Combos que alcanzan con las piezas del ERP: stock vendible menos lo que
     * ya pidieron los pedidos sin empacar (Dropi ya se los descontó al combo;
     * el ERP los descuenta al empacar). Null si no es combo.
     */
    public function stockCalculado(string $llave): ?int
    {
        $destinos = DropiComboPieza::recetaDe($llave)->isEmpty() ? [] : $this->resolverEstado->destinosPara($llave);
        if ($destinos === []) {
            return null;
        }
        $this->comprometido ??= self::comprometido();

        $alcanza = PHP_INT_MAX;
        foreach ($destinos as $d) {
            $clave = $d['variante_id'] ? 'v:' . $d['variante_id'] : 'p:' . $d['producto_id'];
            $libre = $this->resolverEstado->stockDeLlave($clave) - ($this->comprometido[$clave] ?? 0);
            $alcanza = min($alcanza, intdiv(max(0, $libre), max(1, (int) $d['unidades'])));
        }

        return $alcanza;
    }

    /**
     * Unidades del ERP pedidas por pedidos que todavía no se empacan, por
     * destino ('v:{id}' / 'p:{id}').
     *
     * @return array<string, int>
     */
    public static function comprometido(): array
    {
        $out = [];
        DropiPedidoItem::query()
            ->whereHas('pedido', fn ($q) => $q->whereIn('estado', self::ESTADOS_COMPROMETEN))
            ->where(fn ($q) => $q->whereNotNull('variante_id')->orWhereNotNull('producto_id'))
            ->with('vinculo')
            ->get(['id', 'pedido_id', 'sku_dropi', 'variante_id', 'producto_id', 'cantidad'])
            ->each(function (DropiPedidoItem $i) use (&$out) {
                $clave = $i->variante_id ? 'v:' . $i->variante_id : 'p:' . $i->producto_id;
                $out[$clave] = ($out[$clave] ?? 0) + $i->unidadesErp();
            });

        return $out;
    }

    /**
     * Lo que se movería en Dropi: cada combo con receta, su stock allá (según
     * la última lectura del catálogo) y el que dan las piezas del ERP.
     *
     * @return list<array{producto_id: int, nombre: string, variacion: ?string, variacion_id: ?int, llave: string, en_dropi: int, calculado: int}>
     */
    public function plan(array $catalogo): array
    {
        $conReceta = DropiComboPieza::query()->distinct()->pluck('sku_dropi')->flip();
        $filas = [];
        foreach ($catalogo['productos'] ?? [] as $p) {
            foreach ($p['variaciones'] as $v) {
                if (! isset($conReceta[$v['llave']])) {
                    continue;
                }
                $filas[] = [
                    'producto_id' => (int) $p['id'],
                    'nombre' => (string) $p['nombre'],
                    'variacion' => $v['variacion'] ?? null,
                    'variacion_id' => $v['variacion_id'] ?? null,
                    'llave' => $v['llave'],
                    'en_dropi' => (int) $v['stock'],
                    'calculado' => (int) $this->stockCalculado($v['llave']),
                ];
            }
        }

        return $filas;
    }

    /**
     * Deja en Dropi el stock calculado de cada combo: relee el stock vivo y
     * manda la diferencia como ENTRADA o SALIDA (Dropi no fija stock). Un
     * producto que falla no frena a los demás.
     *
     * @return array{productos: int, movidos: int, errores: list<string>}
     */
    public function aplicarEnDropi(array $catalogo, DropiWebClient $dropi): array
    {
        $bodega = (int) config('dropi.web.bodega_id');
        if (! $bodega) {
            throw new \RuntimeException('Falta la bodega de Great Baby en Dropi (dropi.web.bodega_id).');
        }

        $productos = 0;
        $movidos = 0;
        $errores = [];
        foreach (collect($this->plan($catalogo))->groupBy('producto_id') as $productoId => $filas) {
            try {
                $vivo = $dropi->producto((int) $productoId);
                $movimientos = [];
                foreach ($filas as $f) {
                    $antes = EjecutarOperacionDropi::stockDe($vivo, $f['variacion_id'], $bodega);
                    $diferencia = $f['calculado'] - $antes;
                    if ($diferencia !== 0) {
                        $movimientos[] = [
                            'variation_id' => $f['variacion_id'],
                            'warehouse_id' => $bodega,
                            'quantity' => abs($diferencia),
                            'type_movement' => $diferencia > 0 ? 'ENTRADA' : 'SALIDA',
                            'concept' => self::CONCEPTO,
                        ];
                    }
                }
                if ($movimientos) {
                    $dropi->moverStock((int) $productoId, $movimientos);
                    $productos++;
                    $movidos += count($movimientos);
                }
            } catch (\Throwable $e) {
                Log::warning('dropi.combos.stock_fallido', ['producto' => $productoId, 'error' => $e->getMessage()]);
                $errores[] = $filas->first()['nombre'] . ': ' . mb_substr($e->getMessage(), 0, 200);
            }
        }

        return ['productos' => $productos, 'movidos' => $movidos, 'errores' => $errores];
    }
}
