<?php

namespace App\Http\Controllers\Dropi;

use App\Auth\Permisos;
use App\Http\Controllers\Controller;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiPedidoItem;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Support\ColaDeEmpaque;
use App\Modules\Dropi\Support\RecoleccionDelCorte;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * La fila de empaque impresa, en el orden en que van a salir los pedidos
 * (la señora Lahida, 9-dic-2026: «sacar una lista de cómo viene la fila para
 * que los chicos vayan organizando la mercancía»; se demoraban buscando las
 * cajas cuando le tocaba a cada pedido).
 *
 * Es la misma cola de la estación (ColaDeEmpaque), con el corte y el producto
 * que la estación tenga escogidos, sin lo que alguien está empacando en ese
 * momento. Al lado de cada producto, el rack de donde se saca (el mismo de la
 * hoja de recolección). Sólo lee: no cambia el orden ni reserva nada.
 */
class FilaEmpaquePdfController extends Controller
{
    /** Cuántos pedidos por bloque: uno por carrito. */
    public const POR_BLOQUE = 20;

    /** Tope de «toda la fila»: DomPDF con 800 pedidos tarda demasiado. */
    public const MAXIMO = 400;

    public function __invoke(Request $request): Response
    {
        abort_unless(Permisos::puede($request->user(), 'estacion_empaque'), 403);

        $cantidad = $request->query('cantidad') === 'todos'
            ? self::MAXIMO
            : max(1, min(self::MAXIMO, $request->integer('cantidad', 50)));
        $corteId = $request->integer('corte') ?: null;
        $productoId = $request->integer('producto') ?: null;
        $filas = self::filas($corteId, $productoId, $cantidad);

        $corte = $corteId ? DropiCorte::find($corteId)?->etiqueta() : null;
        $producto = $productoId ? Producto::whereKey($productoId)->value('nombre') : null;

        return Pdf::loadView('dropi.pdf.fila-empaque', [
            'bloques' => array_chunk($filas, self::POR_BLOQUE),
            'total' => count($filas),
            'unidades' => (int) collect($filas)->sum(fn ($f) => array_sum(array_column($f['productos'], 'cantidad'))),
            'filtro' => implode(' · ', array_filter([$corte ? "Solo {$corte}" : null, $producto ? "Solo {$producto}" : null])),
            'tope' => count($filas) >= $cantidad,
            'generado' => now(),
        ])
            ->setPaper('letter')
            ->stream('fila-de-empaque-'.now()->format('Y-m-d-Hi').'.pdf');
    }

    /**
     * Los renglones de la lista, en el orden de la fila.
     *
     * @return list<array{puesto:int, pedido:DropiPedido, productos:list<array{cantidad:int, nombre:string, rack:?string}>}>
     */
    public static function filas(?int $corteId, ?int $productoId, int $cantidad): array
    {
        // Sin operario: lo que cualquiera tiene abierto queda fuera, ya lo están empacando.
        $pedidos = app(ColaDeEmpaque::class)->soloCorte($corteId)->soloProducto($productoId)->pedidos(null, $cantidad);
        $racks = app(RecoleccionDelCorte::class)->ubicacionPorItem($pedidos);

        return $pedidos->values()->map(fn (DropiPedido $p, int $i) => [
            'puesto' => $i + 1,
            'pedido' => $p,
            'productos' => $p->items->map(fn (DropiPedidoItem $it) => [
                'cantidad' => $it->unidadesErp(),
                'nombre' => self::nombreProducto($it),
                'rack' => $racks[$it->id] ?? null,
            ])->values()->all(),
        ])->all();
    }

    /** «Coche · Azul · M»; el agregado con su variación de Dropi («X 2 CAJAS»). */
    private static function nombreProducto(DropiPedidoItem $it): string
    {
        if ($it->variante) {
            return implode(' · ', array_filter([
                $it->variante->producto?->nombre, $it->variante->color_nombre, $it->variante->diseno_nombre, $it->variante->talla,
            ])) ?: (string) $it->sku_dropi;
        }
        if ($it->producto) {
            return implode(' · ', array_filter([$it->producto->nombre, $it->variacionConUnidades()]));
        }

        return $it->sku_dropi ?: 'Sin producto vinculado';
    }
}
