<?php

namespace App\Modules\Dropi\Filament\Pages;

use App\Auth\Permisos;
use App\Modules\Dropi\Enums\CategoriaUbicacion;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Modules\Dropi\Models\VentaDirecta;
use App\Modules\Dropi\Services\CombosDropi;
use BackedEnum;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class InventarioEnVivo extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-squares-2x2';

    protected static ?string $navigationLabel = 'Inventario en vivo';

    protected static ?string $title = 'Inventario en vivo: lo que hay y dónde está';

    protected static string|\UnitEnum|null $navigationGroup = 'Productos';

    protected static ?int $navigationSort = 4;

    protected string $view = 'dropi.pages.inventario-en-vivo';

    public string $busqueda = '';

    public string $filtroCategoria = '';

    public static function canAccess(): bool
    {
        // Antes preguntaba por la casilla de la Vista del alistador
        //   (`esAlistador()`): «Inventario en vivo» tiene la suya.
        return Permisos::puede(auth()->user(), 'inventario_vivo');
    }

    /**
     * Lo que hay y dónde está (Samuel, 9-dic-2026: «que sólo aparezcan los
     * productos que ya tienen stock y dónde están ubicados»).
     *
     * Antes la tabla era producto × bodega: listaba todo el catálogo aunque
     * estuviera en cero y, como las columnas eran sólo las sedes y la
     * mercancía vive en los racks (R3-S2-N1…), lo que estaba en un rack salía
     * como «·» en su sede. Ahora cada fila es una variante o un producto sin
     * desglose con saldo, y al lado cada rack o bodega donde está y cuánto.
     *
     * «Pedidas» es lo vendido que sigue en la bodega y «Libres» lo que queda para
     * vender (14-dic-2026: «¿dónde veo qué unidades están comprometidas?»). Lo que
     * tiene pedidos y ya no tiene unidades también sale: es lo que hay que comprar.
     *
     * @return array<int, array{key:string, ref:string, nombre:string, etiqueta:string, esAgregado:bool, total:int, pedidasDropi:int, pedidasDirectas:int, libres:int, ubicaciones:array<int, array{codigo:string, ruta:string, categoria:string, vendible:bool, saldo:int}>}>
     */
    public function getFilasConStock(): array
    {
        $b = trim($this->busqueda) !== '' ? '%'.trim($this->busqueda).'%' : null;

        $saldos = DB::table('inventario_movimientos as m')
            ->join('inventario_ubicaciones as u', 'u.id', '=', 'm.ubicacion_id')
            ->join('productos as p', 'p.id', '=', 'm.producto_id')
            ->leftJoin('producto_variantes as v', 'v.id', '=', 'm.variante_id')
            ->whereNull('m.deleted_at')
            ->where('u.activa', true)
            ->when($this->filtroCategoria !== '', fn ($q) => $q->where('u.categoria', $this->filtroCategoria))
            ->when($b, fn ($q) => $q->where(fn ($w) => $w->where('p.nombre', 'like', $b)->orWhere('p.referencia', 'like', $b)
                ->orWhere('v.codigo_barras', 'like', $b)->orWhere('v.color_nombre', 'like', $b)->orWhere('u.codigo', 'like', $b)))
            ->groupBy('m.producto_id', 'm.variante_id', 'm.ubicacion_id')
            ->havingRaw('SUM(m.cantidad) <> 0')
            ->get([
                DB::raw('m.producto_id'), DB::raw('m.variante_id'), DB::raw('m.ubicacion_id'), DB::raw('SUM(m.cantidad) as saldo'),
            ]);

        $dropi = CombosDropi::comprometido();
        $directas = $this->pedidasEnVentasDirectas();
        $sinSaldo = $this->pedidasSinSaldo(array_keys($dropi + $directas), $saldos, $b);

        $productos = Producto::whereIn('id', $saldos->pluck('producto_id')->merge($sinSaldo->pluck('producto_id'))->unique())->get(['id', 'referencia', 'nombre', 'descripcion'])->keyBy('id');
        $variantes = ProductoVariante::whereIn('id', $saldos->pluck('variante_id')->merge($sinSaldo->pluck('variante_id'))->filter()->unique())->get(['id', 'color_nombre', 'talla', 'codigo_barras'])->keyBy('id');
        $ubicaciones = InventarioUbicacion::with('bodega:id,nombre')->whereIn('id', $saldos->pluck('ubicacion_id')->unique())->get()->keyBy('id');

        $filas = [];
        foreach ($saldos->concat($sinSaldo) as $s) {
            $key = $s->variante_id ? "v-{$s->variante_id}" : "p-{$s->producto_id}";
            $p = $productos[$s->producto_id] ?? null;
            $v = $s->variante_id ? ($variantes[$s->variante_id] ?? null) : null;
            $filas[$key] ??= [
                'key' => $key,
                'ref' => (string) ($p?->referencia ?? '—'),
                'nombre' => (string) ($p?->nombre ?? '—'),
                'etiqueta' => $v
                    ? trim(($v->color_nombre ?? '').' '.($v->talla ?? '').' · '.$v->codigo_barras)
                    : 'AGREGADO'.($p?->descripcion ? ' · '.mb_strimwidth((string) $p->descripcion, 0, 60, '…') : ''),
                'esAgregado' => $v === null,
                'total' => 0,
                'ubicaciones' => [],
            ];
            if ($s->ubicacion_id === null) {
                continue;
            }
            $u = $ubicaciones[$s->ubicacion_id];
            $filas[$key]['total'] += (int) $s->saldo;
            $filas[$key]['ubicaciones'][] = [
                'codigo' => (string) $u->codigo,
                'ruta' => $u->rutaCompleta(),
                'categoria' => $u->categoria?->label() ?? (string) $u->categoria,
                'vendible' => (bool) $u->disponible_para_venta,
                'saldo' => (int) $s->saldo,
            ];
        }

        $vendible = $this->vendible();
        foreach ($filas as $key => &$f) {
            $llave = str_replace('-', ':', $key);
            $f['pedidasDropi'] = $dropi[$llave] ?? 0;
            $f['pedidasDirectas'] = $directas[$llave] ?? 0;
            $f['libres'] = ($vendible[$llave] ?? 0) - $f['pedidasDropi'] - $f['pedidasDirectas'];
        }
        unset($f);

        // Sólo lo que tiene stock o pedidos: un producto que quedó en cero (o en
        // negativo sumando todo) no es inventario que se pueda buscar en la bodega.
        $filas = array_filter($filas, fn ($f) => $f['total'] > 0
            || ($this->filtroCategoria === '' && $f['pedidasDropi'] + $f['pedidasDirectas'] > 0));
        foreach ($filas as &$f) {
            usort($f['ubicaciones'], fn ($a, $c) => $c['saldo'] <=> $a['saldo']);
        }
        unset($f);
        uasort($filas, fn ($a, $c) => [$a['ref'], $a['etiqueta']] <=> [$c['ref'], $c['etiqueta']]);

        return array_values($filas);
    }

    /**
     * Lo de ventas directas en pedido: sale del inventario al facturarlas.
     *
     * @return array<string, int>
     */
    private function pedidasEnVentasDirectas(): array
    {
        return DB::table('dropi_venta_directa_items as i')
            ->join('dropi_ventas_directas as d', 'd.id', '=', 'i.venta_id')
            ->where('d.estado', VentaDirecta::PEDIDO)
            ->whereNotNull('i.producto_id')
            ->groupBy('i.producto_id', 'i.variante_id')
            ->get(['i.producto_id', 'i.variante_id', DB::raw('SUM(i.cantidad) as u')])
            ->mapWithKeys(fn ($r) => [$r->variante_id ? "v:{$r->variante_id}" : "p:{$r->producto_id}" => (int) ceil((float) $r->u)])
            ->all();
    }

    /**
     * Lo que se puede vender de cada producto, sin importar el buscador ni el
     * filtro: con un rack escrito, la fila sólo suma ese rack y «Libres» mentiría.
     *
     * @return array<string, int>
     */
    private function vendible(): array
    {
        return DB::table('inventario_movimientos as m')
            ->join('inventario_ubicaciones as u', 'u.id', '=', 'm.ubicacion_id')
            ->whereNull('m.deleted_at')->where('u.activa', true)->where('u.disponible_para_venta', true)
            ->groupBy('m.producto_id', 'm.variante_id')
            ->get(['m.producto_id', 'm.variante_id', DB::raw('SUM(m.cantidad) as u')])
            ->mapWithKeys(fn ($r) => [$r->variante_id ? "v:{$r->variante_id}" : "p:{$r->producto_id}" => (int) $r->u])
            ->all();
    }

    /**
     * Las filas de lo pedido que no tiene saldo en ninguna parte.
     *
     * @param  list<string>  $llaves
     */
    private function pedidasSinSaldo(array $llaves, Collection $saldos, ?string $b): Collection
    {
        $con = $saldos->map(fn ($s) => $s->variante_id ? "v:{$s->variante_id}" : "p:{$s->producto_id}")->flip();
        $ids = collect($llaves)->reject(fn ($l) => isset($con[$l]))->groupBy(fn ($l) => $l[0])
            ->map(fn ($ls) => $ls->map(fn ($l) => (int) substr($l, 2)));
        $texto = fn ($q) => $q->where('nombre', 'like', $b)->orWhere('referencia', 'like', $b);

        $variantes = ProductoVariante::whereIn('id', $ids->get('v', collect()))
            ->when($b, fn ($q) => $q->where(fn ($w) => $w->where('color_nombre', 'like', $b)->orWhere('codigo_barras', 'like', $b)->orWhereHas('producto', $texto)))
            ->get(['id', 'producto_id'])
            ->map(fn ($v) => (object) ['producto_id' => $v->producto_id, 'variante_id' => $v->id, 'ubicacion_id' => null, 'saldo' => 0]);

        return Producto::whereIn('id', $ids->get('p', collect()))->when($b, fn ($q) => $q->where($texto))->pluck('id')->toBase()
            ->map(fn ($id) => (object) ['producto_id' => $id, 'variante_id' => null, 'ubicacion_id' => null, 'saldo' => 0])
            ->concat($variantes);
    }

    public function getCategorias(): array
    {
        return collect(CategoriaUbicacion::cases())
            ->mapWithKeys(fn ($c) => [$c->value => $c->label()])
            ->prepend('Todas', '')
            ->toArray();
    }
}
