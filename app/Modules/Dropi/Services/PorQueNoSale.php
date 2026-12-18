<?php

namespace App\Modules\Dropi\Services;

use App\Modules\Compras\Enums\EstadoOrdenCompra;
use App\Modules\Compras\Models\OrdenCompraItem;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Dropi\Actions\ResolverEstadoInicial;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Filament\Pages\CatalogoProductosDropi;
use App\Modules\Dropi\Models\DropiComboPieza;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiVinculoProducto;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Modules\Dropi\Support\EstadoEnDropi;
use App\Modules\Dropi\Support\GuiasPorNumero;
use App\Modules\Dropi\Support\NoSalioDelCorte;
use App\Modules\Dropi\Support\RecoleccionDelCorte;
use Illuminate\Support\Collection;

/**
 * «¿Por qué no sale?» (14-dic-2026, Samuel: «que ellos las puedan manejar sin
 * necesidad de que yo tenga que realizar algo»). GB-019 y BICI-001 no salían en
 * la orden de compra y sólo él podía averiguar que estaban en Dropi en cero y
 * sin ficha. Con la referencia, la guía o la orden, dice qué pasa y qué hacer.
 *
 * Sólo lee. Cada hallazgo trae un `boton` (clave) y la pantalla decide a dónde
 * lleva y si quien pregunta puede usarlo.
 *
 * Hallazgo: array{tono: 'rojo'|'ambar'|'verde'|'gris', que: string, hacer: ?string, boton: ?string, datos: array}
 * Caso: array{tipo: 'pedido'|'producto'|'dropi'|'nada', titulo: string, detalle: string,
 *             hallazgos: list<Hallazgo>, colores: list<array{color: string, hay: int, pedidas: int, dropi: ?int}>}
 */
class PorQueNoSale
{
    /** Cuántos productos se explican cuando el texto no es una referencia exacta. */
    public const MAXIMO = 6;

    /** @var array<string, int>|null */
    private ?array $comprometido = null;

    public function __construct(
        protected CatalogoDropi $catalogo,
        protected ResolverEstadoInicial $inventario,
        protected NoSalioDelCorte $cortes,
        protected RecoleccionDelCorte $recoleccion,
    ) {}

    /** @return list<array> casos */
    public function explicar(string $texto): array
    {
        $t = trim($texto);
        if (mb_strlen($t) < 2) {
            return [];
        }

        $pedidos = $this->pedidos($t);
        if ($pedidos->isNotEmpty()) {
            return $pedidos->map(fn (DropiPedido $p) => $this->pedido($p))->all();
        }

        $enDropi = $this->catalogo->buscar($t);
        $casos = $this->productos($t, $enDropi)->map(fn (Producto $p) => $this->producto($p, $t, $enDropi))->all();

        // Lo que está en Dropi y el ERP todavía no tiene: el caso de GB-019.
        foreach (array_slice($this->sinFicha($enDropi), 0, self::MAXIMO) as $d) {
            $casos[] = $this->soloEnDropi($d);
        }

        return $casos ?: [$this->nada($t)];
    }

    // ── Pedidos y guías ─────────────────────────────────────────────────────

    /** @return Collection<int, DropiPedido> */
    private function pedidos(string $t): Collection
    {
        // Se pega o se escanea UNA guía; con espacios ya es el nombre de un producto.
        $numeros = GuiasPorNumero::numeros($t);
        if (count($numeros) !== 1) {
            return collect();
        }

        return DropiPedido::query()->where(fn ($q) => $q->where('guia', $numeros[0])->orWhere('dropi_orden_id', $numeros[0]))
            ->with(['items.variante.producto', 'items.producto', 'huella', 'corte'])->orderByDesc('id')->limit(3)->get();
    }

    private function pedido(DropiPedido $p): array
    {
        $estado = $p->estado;

        if (in_array($estado, [EstadoPedidoDropi::CanceladoDropi, EstadoPedidoDropi::CanceladoGb], true)) {
            $nuevo = RevisarPedidoEnDropi::reemplazoDe($p);
            $h = [$nuevo
                ? $this->h('rojo', "Este pedido se canceló, y el mismo cliente tiene otro de esos días: la orden {$nuevo->dropi_orden_id}.", 'Mira si es el que lo reemplazó y trabaja con ese.', 'explicar', ['buscar' => (string) $nuevo->dropi_orden_id, 'texto' => 'Ver la otra orden'])
                : $this->h('rojo', $estado === EstadoPedidoDropi::CanceladoDropi ? 'Está cancelado en Dropi.' : 'Great Baby canceló este pedido.', 'No se empaca. Si el paquete está armado, devuelve los productos a su puesto.')];
        } elseif ($estado === EstadoPedidoDropi::GestionadoEnDropi) {
            $h = [$this->h('gris', 'Es de antes del arranque del ERP: se manejó en Dropi y no entra a los cortes.', 'Mira en Dropi si ya salió. Su sticker se baja en Pedidos Dropi con «Bajar guías por número».', 'pedidos')];
        } elseif ($estado === EstadoPedidoDropi::Empacado) {
            $h = [$this->h('verde', 'Ya está empacado.', 'Falta que lo recoja la transportadora.', 'pedido', ['id' => $p->id])];
        } elseif ($estado === EstadoPedidoDropi::DevolucionEnCamino) {
            $h = [$this->h('ambar', 'Viene de vuelta: es una devolución que todavía no se ha recibido.', 'Cuando llegue la caja, regístrala para que el inventario vuelva.', 'devolucion', ['guia' => (string) $p->guia])];
        } elseif ($estado === EstadoPedidoDropi::Devuelto) {
            $h = [$this->h('gris', 'Ya volvió, y la devolución quedó registrada.', null, 'pedido', ['id' => $p->id])];
        } elseif (in_array($estado, [EstadoPedidoDropi::Despachado, EstadoPedidoDropi::Entregado, EstadoPedidoDropi::Pagado], true)) {
            $h = [$this->h('verde', 'Ya salió de la bodega ('.mb_strtolower($estado->label()).').', 'Si la caja volvió, regístrala como devolución.', 'devolucion', ['guia' => (string) $p->guia])];
        } else {
            $h = $this->pedidoPendiente($p);
        }

        $productos = $p->items->map(fn ($i) => trim(($i->variante?->producto?->nombre ?? $i->producto?->nombre ?? $i->producto_nombre ?? $i->sku_dropi)
            .($i->nombreVariante() !== '' ? ' · '.$i->nombreVariante() : '').' ×'.(int) $i->cantidad))->implode(', ');
        $enDropi = EstadoEnDropi::etiqueta($p->huella?->estatus_dropi);

        return $this->caso('pedido', $p->tieneGuiaReal() ? "Guía {$p->guia}" : "Orden {$p->dropi_orden_id} (sin guía)", implode(' · ', array_filter([
            $p->cliente_nombre, $p->transportadora, "Orden {$p->dropi_orden_id}", $p->corte?->etiqueta(),
            $enDropi ? "En Dropi: {$enDropi}" : null, $productos,
        ])), $h);
    }

    private function pedidoPendiente(DropiPedido $p): array
    {
        $r = $this->cortes->delPedido($p);
        $dropi = filled($r['dropi_dice']) ? " Dropi respondió: «{$r['dropi_dice']}»." : '';
        $sinStock = $p->estado === EstadoPedidoDropi::PendienteInventario && $p->tieneGuiaReal();

        $h = [match (true) {
            $r['accion'] === 'vincular' => $this->h('rojo', 'Trae un producto que el ERP no reconoce, y por eso no se puede empacar.', 'Vincúlalo una vez y todos los pedidos que lo traen quedan libres.', 'vincular',
                ['buscar' => (string) ($p->items->first(fn ($i) => ! $i->variante_id && ! $i->producto_id)?->producto_nombre ?? '')]),
            $sinStock => $this->h('ambar', 'Está marcado «Pendiente por inventario»: cuando llegó, el ERP no tenía unidades para todo lo que pide.'),
            $r['motivo'] === 'Impreso, sin empacar' => $this->h('verde', 'La guía ya se imprimió: sólo falta empacarlo.', 'Ábrelo en la Estación de Empaque.', 'empaque', ['id' => $p->id]),
            $r['motivo'] === 'Sin imprimir' => $this->h('ambar', 'Tiene guía, pero todavía no está impresa.', 'Bájala en Pedidos Dropi con «Bajar guías por número».', 'pedidos'),
            $r['motivo'] === 'Sin guía de la transportadora' && ! $p->corte_id => $this->h('ambar', 'Todavía no tiene guía.', 'La guía se pide sola al generar el corte.'),
            default => $this->h($r['tono'] === 'azul' ? 'gris' : $r['tono'], rtrim($r['motivo'], '.').'.'.$dropi, null, $r['tono'] === 'azul' ? null : 'pedido', ['id' => $p->id]),
        }];

        // Lo que le falta a cada producto, cuando el ERP no tiene con qué.
        if ($p->estado === EstadoPedidoDropi::PendienteInventario) {
            $faltantes = $this->faltantes($p);
            $h = [...$h, ...$faltantes];
            if ($faltantes === [] && $p->items->every(fn ($i) => $i->variante_id || $i->producto_id)) {
                $h[] = $this->h('verde', 'Ahora sí hay unidades para todo lo que pide.', $sinStock ? 'Se puede empacar: ábrelo en la Estación de Empaque.' : null, $sinStock ? 'empaque' : null, ['id' => $p->id]);
            }
        }

        return [...$h, ...$this->hallazgosCorte($p)];
    }

    private function faltantes(DropiPedido $p): array
    {
        $h = [];
        foreach ($p->items as $i) {
            $llave = $i->variante_id ? "v:{$i->variante_id}" : ($i->producto_id ? "p:{$i->producto_id}" : null);
            if ($llave === null || ($hay = $this->inventario->stockDeLlave($llave)) >= $i->unidadesErp()) {
                continue;
            }
            $prod = $i->variante?->producto ?? $i->producto;
            $nombre = trim(($prod?->nombre ?? $i->producto_nombre).($i->nombreVariante() !== '' ? ' · '.$i->nombreVariante() : ''));
            $h[] = $this->h('rojo', "{$nombre}: pide {$i->unidadesErp()} y en el ERP hay {$hay}.", null, $prod ? 'explicar' : null,
                ['buscar' => (string) $prod?->referencia, 'texto' => 'Ver por qué no hay']);
        }

        return $h;
    }

    private function hallazgosCorte(DropiPedido $p): array
    {
        if (! $p->corte_id) {
            $estatus = $p->huella?->estatus_dropi;

            // Los mismos estatus que toma «Generar corte» (DropiPedidoResource::candidatosCorteDeHoy).
            return [in_array($estatus, ['PENDIENTE', 'GUIA_GENERADA'], true)
                ? $this->h('rojo', 'No está en ningún corte: por eso no aparece en el alistador ni en la pila de empaque.', 'Entra con «Generar corte» en Pedidos Dropi.', 'pedidos')
                : $this->h('rojo', 'No está en ningún corte, y en Dropi ya no está pendiente'.($estatus ? ' ('.EstadoEnDropi::etiqueta($estatus).')' : '').': «Generar corte» no lo toma.', 'Confirma en Dropi si ya salió antes de empacarlo.', 'pedido', ['id' => $p->id])];
        }
        if (! $this->recoleccion->cortesEnTrabajo()->contains('id', $p->corte_id)) {
            return [$this->h('ambar', "Su corte ({$p->corte?->etiqueta()}) no es de los dos que se están trabajando: no sale en el alistador ni en la pila.", 'Ábrelo en la Estación de Empaque, o búscalo allí en «Lo que no salió del corte».', 'empaque', ['id' => $p->id])];
        }

        return [];
    }

    // ── Productos ───────────────────────────────────────────────────────────

    /**
     * Lo exacto manda: con «GB-019» no interesan los veinte que contienen «19».
     *
     * @param  list<array>  $enDropi
     * @return Collection<int, Producto>
     */
    private function productos(string $t, array $enDropi): Collection
    {
        $con = ['variantes', 'referenciasAlternas'];
        $exacto = Producto::buscarPorReferencia($t) ?? Producto::onlyTrashed()->where('referencia', $t)->first();
        $ids = collect([$exacto?->id])->merge(CatalogoProductosDropi::idsPorCodigo($t));

        // Dropi tiene justo esa referencia: también el producto del ERP al que está vinculada.
        $exactosDropi = array_filter($enDropi, fn ($d) => mb_strtolower(trim((string) $d['sku'])) === mb_strtolower($t) || (string) $d['id'] === $t);
        foreach ($exactosDropi as $d) {
            $ids = $ids->merge($this->fichasDe($d));
        }
        $ids = $ids->filter()->unique();
        if ($ids->isNotEmpty() || $exactosDropi) {
            return Producto::withTrashed()->whereIn('id', $ids)->with($con)->get();
        }
        if (mb_strlen($t) < 3) {
            return collect();
        }

        return Producto::query()->where(fn ($q) => $q->where('nombre', 'like', "%{$t}%")
            ->orWhere('referencia', 'like', "%{$t}%")
            ->orWhereIn('id', CatalogoProductosDropi::idsPorNombreEnDropi($t))
            ->orWhereIn('id', CatalogoProductosDropi::idsPorCatalogoDropi($t))
            ->orWhereIn('id', CatalogoProductosDropi::idsPorOtraReferencia($t)))
            ->with($con)->orderBy('nombre')->limit(self::MAXIMO)->get();
    }

    private function producto(Producto $p, string $t, array $enDropi): array
    {
        $titulo = "{$p->referencia} · {$p->nombre}";
        if ($p->trashed()) {
            return $this->caso('producto', $titulo, 'Ficha eliminada', [
                $this->h('rojo', 'La ficha está eliminada en el ERP: no sale en ninguna búsqueda.', 'Si se sigue vendiendo, hay que recuperar esta ficha; no crees otra con la misma referencia.'),
            ]);
        }

        $h = [];
        if (! $p->activo) {
            $h[] = $this->h('rojo', 'El producto está inactivo: no sale al hacer una orden de compra.', 'Actívalo en su ficha.', 'ficha', ['buscar' => (string) $p->referencia]);
        }
        // «Nueva orden de compra» sólo busca por el nombre y la referencia del ERP.
        $b = mb_strtolower($t);
        if (! str_contains(mb_strtolower((string) $p->nombre), $b) && ! str_contains(mb_strtolower((string) $p->referencia), $b)) {
            $h[] = $this->h('ambar', "«{$t}» en el ERP está como {$p->referencia}, y en la orden de compra no sale con «{$t}».", "Allá búscalo como {$p->referencia}.", 'oc');
        }
        // GB-014: en el ERP es la patineta y en Dropi, el monopatín.
        $conSuReferencia = collect($enDropi)->filter(fn ($d) => mb_strtolower(trim((string) $d['sku'])) === mb_strtolower((string) $p->referencia));
        [$suyos, $ajenos] = $conSuReferencia->partition(fn ($d) => in_array($p->id, $this->fichasDe($d), true));
        foreach ($ajenos as $d) {
            // Con la suya y además la de otro, Dropi la tiene repetida (la vaca lola, CH1327).
            $h[] = $suyos->isNotEmpty()
                ? $this->h('ambar', "En Dropi la referencia {$p->referencia} está repetida: también la tiene «{$d['nombre']}».", 'Fíjate en el nombre, no sólo en la referencia. Para que no confunda, cámbiasela en Dropi a uno de los dos.')
                : $this->h('rojo', "En Dropi la referencia {$p->referencia} es de otro producto: «{$d['nombre']}».", 'Revisa cuál es el correcto antes de comprar o empacar con esa referencia.', 'vincular', ['buscar' => $d['nombre']]);
        }

        $inv = $this->inventarioDe($p);
        $vinculos = DropiVinculoProducto::query()
            ->where(fn ($q) => $q->where('producto_id', $p->id)->orWhereIn('variante_id', $p->variantes->pluck('id')))->get();
        $enDropiStock = $this->stockEnDropi($vinculos);
        if ($combo = $this->hallazgosCombo($p, $vinculos, $inv)) {
            return $this->caso('producto', $titulo, 'Combo'.($enDropiStock !== null ? " · En Dropi: {$enDropiStock['total']}" : ''), [...$h, ...$combo]);
        }
        $h = [...$h, ...$this->hallazgosVinculo($p, $vinculos), ...$this->hallazgosInventario($p, $inv), ...$this->hallazgosEnDropi($p, $inv, $enDropiStock)];

        if ($h === []) {
            $h[] = $this->h('verde', "Está bien: hay {$inv['libre']} para vender".($inv['donde'] ? ', en '.implode(', ', $inv['donde']) : '').'.', 'Si igual no te sale, revisa que la referencia esté escrita completa.', 'kardex', ['id' => $p->id]);
        }

        $colores = [];
        foreach ($inv['colores'] as $varianteId => $c) {
            $colores[] = $c + ['dropi' => $enDropiStock['por_variante'][$varianteId] ?? null];
        }

        return $this->caso('producto', $titulo, implode(' · ', array_filter([
            "En bodega para vender: {$inv['vendible']}",
            $inv['pedidas'] > 0 ? "Ya pedidas: {$inv['pedidas']}" : null,
            $enDropiStock !== null ? "En Dropi: {$enDropiStock['total']}" : null,
            $p->consignacion ? 'Por consignación' : null,
        ])), $h, $colores);
    }

    /**
     * Un combo no se compra ni tiene inventario propio: lo suyo son las piezas.
     * Vacío si no es un combo, o si tiene unidades a su nombre (se maneja como
     * cualquier producto).
     *
     * @param  Collection<int, DropiVinculoProducto>  $vinculos
     */
    private function hallazgosCombo(Producto $p, Collection $vinculos, array $inv): array
    {
        $piezas = DropiComboPieza::query()->whereIn('sku_dropi', $vinculos->pluck('sku_dropi'))->with(['producto', 'variante.producto'])->get();
        if ($piezas->isNotEmpty()) {
            return [
                $this->h('verde', 'Es un combo armado: no se compra, y cada venta descuenta sus piezas.', 'Si en Dropi sale en cero, es porque se acabó una de ellas.'),
                ...$piezas->map(fn (DropiComboPieza $c) => $c->producto ?? $c->variante?->producto)->filter()->unique('id')
                    ->map(fn (Producto $x) => $this->h('gris', "Lleva {$x->nombre} ({$x->referencia}).", null, 'explicar', ['buscar' => (string) $x->referencia, 'texto' => 'Ver la pieza']))->all(),
            ];
        }

        return $inv['vendible'] === 0 && ! $inv['por_llegar'] && $vinculos->isNotEmpty() && str_contains("{$p->referencia} {$p->nombre}", '+')
            ? [$this->h('rojo', 'Parece un combo, pero el ERP no sabe qué piezas lleva: vende sin descontar nada.', 'Dile las piezas con «Armar combo con piezas».', 'mis_productos', ['buscar' => (string) ($vinculos->first()->producto_nombre ?: $p->nombre), 'texto' => 'Armar el combo'])]
            : [];
    }

    /** @param  Collection<int, DropiVinculoProducto>  $vinculos */
    private function hallazgosVinculo(Producto $p, Collection $vinculos): array
    {
        if ($vinculos->isEmpty()) {
            // Una pieza suelta de un combo no necesita su propio producto en Dropi.
            return DropiComboPieza::query()->where('producto_id', $p->id)->exists() ? []
                : [$this->h('ambar', 'No está vinculado a ningún producto de Dropi: si allá lo venden, el pedido no lo reconoce.', 'Vincúlalo, o créalo en Dropi si todavía no existe.', 'vincular', ['buscar' => (string) $p->nombre])];
        }
        if (! $p->desglose_stock || $vinculos->contains(fn ($v) => ! $v->variante_id)) {
            return [];
        }
        $sueltas = $p->variantes->whereNotIn('id', $vinculos->pluck('variante_id'))->map(fn (ProductoVariante $v) => self::color($v))->values();

        return $sueltas->isEmpty() ? [] : [
            $this->h('ambar', ($sueltas->count() === 1 ? 'Este color no está vinculado a Dropi: ' : 'Estos colores no están vinculados a Dropi: ').$sueltas->implode(', ').'.', 'Si en Dropi se venden, vincúlalos.', 'vincular', ['buscar' => (string) ($vinculos->first()->producto_nombre ?: $p->nombre)]),
        ];
    }

    private function hallazgosInventario(Producto $p, array $inv): array
    {
        $h = [];
        $compra = $inv['por_llegar'] ? null : 'oc';
        if ($inv['vendible'] < 0) {
            $h[] = $this->h('rojo', "El ERP está en negativo ({$inv['vendible']}): salieron más unidades de las que entraron.", 'Falta recibir una compra, o salió con otro color. El kardex dice cuándo pasó.', 'kardex', ['id' => $p->id]);
        } elseif ($inv['vendible'] === 0) {
            $h[] = $this->h('rojo', 'En el ERP no hay ni una unidad para vender.', $compra ? 'Si la mercancía ya está en la bodega, falta la orden de compra que la mete.' : null, $compra);
        } elseif ($inv['libre'] <= 0) {
            $h[] = $this->h('rojo', "Hay {$inv['vendible']}, pero ya las pidieron los pedidos sin empacar ({$inv['pedidas']}).", 'No alcanza para uno nuevo hasta que entre más.', $compra);
        }

        $agotados = collect($inv['colores'])->filter(fn ($c) => $c['hay'] - $c['pedidas'] <= 0)->pluck('color');
        if ($inv['libre'] > 0 && $agotados->isNotEmpty()) {
            $h[] = $this->h('ambar', ($agotados->count() === 1 ? 'No queda de este color: ' : 'No queda de estos colores: ').$agotados->implode(', ').'.', 'De los demás sí hay.', 'kardex', ['id' => $p->id]);
        }
        foreach ($inv['por_llegar'] as $oc) {
            $h[] = $oc['borrador']
                ? $this->h('ambar', "La orden {$oc['numero']} trae {$oc['unidades']}, pero sigue en borrador.", 'Hay que aprobarla y después recibirla para que entre al inventario.', 'ver_oc', ['orden' => $oc['id']])
                : $this->h('ambar', "La orden {$oc['numero']} trae {$oc['unidades']} y no se ha recibido en el ERP.", 'Si ya llegó, recíbela y entra al inventario.', 'recibir', ['orden' => $oc['id']]);
        }
        foreach ($inv['apartado'] as $a) {
            $h[] = $this->h('ambar', "Hay {$a['unidades']} en {$a['ubicacion']} ({$a['por']}): desde ahí no se venden.", 'Si están buenas, pásalas a un rack de venta con un traslado.', 'traslado');
        }
        if ($inv['sin_color'] !== 0) {
            $h[] = $this->h('rojo', "Hay {$inv['sin_color']} que entraron sin decir el color: están en el ERP, pero no cuentan para vender.", 'Cuéntalas por color y pásale los números a quien lleva el inventario.', 'kardex', ['id' => $p->id]);
        }

        return $h;
    }

    private function hallazgosEnDropi(Producto $p, array $inv, ?array $enDropi): array
    {
        if ($enDropi === null) {
            return [];
        }
        $h = [];
        if ($enDropi['total'] <= 0 && $inv['libre'] > 0) {
            $h[] = $this->h('rojo', "En Dropi está en cero, pero en el ERP hay {$inv['libre']} para vender: allá nadie lo puede pedir.",
                $p->consignacion ? 'Es por consignación: su stock en Dropi se pone a mano.' : 'Súbele el stock con «Cargar productos y stock».', 'carga');
        } elseif ($enDropi['total'] > 0 && $inv['libre'] <= 0 && ! $p->consignacion) {
            $h[] = $this->h('rojo', "Dropi dice que hay {$enDropi['total']}, pero en el ERP no queda ninguna libre: se puede vender lo que no hay.", 'Cuenta el estante. Si de verdad no hay, deja el stock de Dropi en cero con «Cargar productos y stock».', 'carga');
        }
        if ($enDropi['oculto']) {
            $h[] = $this->h('ambar', 'En Dropi está oculto: los vendedores no lo ven.', 'Se vuelve a mostrar en «Mis productos en Dropi».', 'mis_productos', ['buscar' => $enDropi['nombre']]);
        }

        return $h;
    }

    /**
     * Lo que hay de un producto, en palabras de bodega.
     *
     * @return array{vendible: int, pedidas: int, libre: int, sin_color: int, donde: list<string>, colores: array<int, array{color: string, hay: int, pedidas: int}>, apartado: list<array{ubicacion: string, por: string, unidades: int}>, por_llegar: list<array{id: int, numero: string, unidades: int, borrador: bool}>}
     */
    private function inventarioDe(Producto $p): array
    {
        $this->comprometido ??= CombosDropi::comprometido();
        $porColor = (bool) $p->desglose_stock;

        $saldos = InventarioMovimiento::query()->where('producto_id', $p->id)->with('ubicacion')
            ->groupBy('variante_id', 'ubicacion_id')->selectRaw('variante_id, ubicacion_id, SUM(cantidad) as saldo')->get()
            ->filter(fn ($s) => (int) $s->saldo !== 0);
        // Lo que no tiene color en un producto por color existe, pero nadie lo puede vender.
        $sinColor = $porColor ? (int) $saldos->whereNull('variante_id')->sum('saldo') : 0;
        $cuenta = $saldos->filter(fn ($s) => $porColor ? $s->variante_id !== null : $s->variante_id === null);
        $seVende = fn ($s) => (bool) ($s->ubicacion?->disponible_para_venta && $s->ubicacion?->activa);

        $colores = [];
        foreach ($porColor ? $p->variantes : [] as $v) {
            $colores[$v->id] = [
                'color' => self::color($v),
                'hay' => (int) $cuenta->where('variante_id', $v->id)->filter($seVende)->sum('saldo'),
                'pedidas' => (int) ($this->comprometido["v:{$v->id}"] ?? 0),
            ];
        }
        $vendible = (int) $cuenta->filter($seVende)->sum('saldo');
        $pedidas = $porColor ? array_sum(array_column($colores, 'pedidas')) : (int) ($this->comprometido["p:{$p->id}"] ?? 0);
        // Por color, lo que sobra de uno no cubre lo que falta de otro.
        $libre = $porColor ? array_sum(array_map(fn ($c) => max(0, $c['hay'] - $c['pedidas']), $colores)) : $vendible - $pedidas;

        return [
            'vendible' => $vendible, 'pedidas' => $pedidas, 'libre' => $libre, 'sin_color' => $sinColor, 'colores' => $colores,
            'donde' => $cuenta->filter($seVende)->groupBy('ubicacion_id')->filter(fn ($g) => $g->sum('saldo') > 0)
                ->sortByDesc(fn ($g) => $g->sum('saldo'))->take(4)->map(fn ($g) => (string) $g->first()->ubicacion->codigo)->values()->all(),
            'apartado' => $cuenta->reject($seVende)->groupBy('ubicacion_id')->map(fn ($g) => [
                'ubicacion' => (string) ($g->first()->ubicacion?->codigo ?? 'un puesto sin nombre'),
                'por' => $g->first()->ubicacion?->activa === false ? 'puesto inactivo'
                    : mb_strtolower((string) ($g->first()->ubicacion?->categoria?->label() ?? 'sin categoría')),
                'unidades' => (int) $g->sum('saldo'),
            ])->filter(fn ($a) => $a['unidades'] > 0)->values()->all(),
            'por_llegar' => $this->porLlegar($p),
        ];
    }

    /** @return list<array{id: int, numero: string, unidades: int, borrador: bool}> */
    private function porLlegar(Producto $p): array
    {
        $abiertas = [EstadoOrdenCompra::Borrador, EstadoOrdenCompra::Enviada, EstadoOrdenCompra::Aprobada, EstadoOrdenCompra::Parcial];

        return OrdenCompraItem::query()->where('producto_id', $p->id)
            ->whereHas('orden', fn ($q) => $q->where('linea_negocio', LineaNegocio::Dropi->value)
                ->whereIn('estado', array_map(fn ($e) => $e->value, $abiertas)))
            ->with('orden')->get()
            ->groupBy('orden_id')
            ->map(fn ($g) => [
                'id' => (int) $g->first()->orden_id, 'numero' => (string) $g->first()->orden->numero,
                'unidades' => (int) $g->sum(fn (OrdenCompraItem $i) => $i->pendiente()),
                'borrador' => $g->first()->orden->estado === EstadoOrdenCompra::Borrador,
            ])->filter(fn ($o) => $o['unidades'] > 0)->values()->all();
    }

    /**
     * Lo que Dropi dice que hay de este producto, en unidades del ERP. Null si la
     * última lectura no trae ninguna de sus llaves: no se puede comparar.
     *
     * @param  Collection<int, DropiVinculoProducto>  $vinculos
     * @return array{total: int, por_variante: array<int, int>, oculto: bool, nombre: string}|null
     */
    private function stockEnDropi(Collection $vinculos): ?array
    {
        if ($vinculos->isEmpty()) {
            return null;
        }
        $porLlave = $vinculos->keyBy('sku_dropi');
        $total = 0;
        $porVariante = [];
        $nombre = null;
        $ocultos = true;
        foreach ($this->enDropi ??= $this->catalogo->misProductos()['productos'] as $d) {
            foreach ($d['variaciones'] as $ll) {
                if (! $v = $porLlave->get($ll['llave'])) {
                    continue;
                }
                $nombre ??= (string) $d['nombre'];
                $ocultos = $ocultos && (bool) $d['privado'];
                $n = (int) $ll['stock'] * max(1, (int) $v->unidades);
                $total += $n;
                if ($v->variante_id) {
                    $porVariante[$v->variante_id] = ($porVariante[$v->variante_id] ?? 0) + $n;
                }
            }
        }

        return $nombre === null ? null : ['total' => $total, 'por_variante' => $porVariante, 'oculto' => $ocultos, 'nombre' => $nombre];
    }

    /** @var list<array>|null «Mis productos en Dropi», leído una sola vez por búsqueda */
    private ?array $enDropi = null;

    // ── Lo que sólo está en Dropi, o en ninguna parte ───────────────────────

    /** Los productos del ERP a los que apunta un producto de Dropi. */
    private function fichasDe(array $d): array
    {
        return DropiVinculoProducto::query()->whereIn('sku_dropi', $d['llaves'])->with('variante')->get()
            ->map(fn ($v) => $v->producto_id ?? $v->variante?->producto_id)
            ->merge(Producto::query()->where('dropi_sku', (string) $d['id'])->pluck('id'))
            ->filter()->unique()->map(fn ($id) => (int) $id)->values()->all();
    }

    /** Los que no tienen ni ficha, ni vínculo, ni piezas de combo. */
    private function sinFicha(array $enDropi): array
    {
        if ($enDropi === []) {
            return [];
        }
        $llaves = array_merge(...array_column($enDropi, 'llaves'));
        $conocidas = DropiVinculoProducto::query()->whereIn('sku_dropi', $llaves)->pluck('sku_dropi')
            ->merge(DropiComboPieza::query()->whereIn('sku_dropi', $llaves)->pluck('sku_dropi'))->flip();
        $ids = Producto::query()->whereIn('dropi_sku', array_map(fn ($d) => (string) $d['id'], $enDropi))->pluck('dropi_sku')->flip();

        return array_values(array_filter($enDropi, fn ($d) => ! $ids->has((string) $d['id'])
            && collect($d['llaves'])->every(fn ($ll) => ! $conocidas->has($ll))));
    }

    private function soloEnDropi(array $d): array
    {
        $titulo = trim(($d['sku'] ? "{$d['sku']} · " : '').$d['nombre']);
        $combo = (bool) preg_match('/\bcombo\b|\bkit\b|\bset\b|\+/iu', "{$d['nombre']} {$d['sku']}");

        if (! $d['publicado']) {
            $h = [$this->h('gris', 'Dropi ya no lo muestra: puede estar archivado.', 'Míralo en Dropi. Si se vuelve a vender, publícalo allá y búscalo aquí otra vez.')];
        } elseif ($combo) {
            $h = [$this->h('rojo', 'Está en Dropi y parece un combo, pero el ERP no sabe qué piezas lleva.', 'Dile las piezas con «Armar combo con piezas»: así cada venta las descuenta.', 'mis_productos', ['buscar' => $d['nombre'], 'texto' => 'Armar el combo'])];
        } else {
            $h = [
                $this->h('rojo', 'Está en Dropi, pero no tiene ficha en el ERP: por eso no sale en la orden de compra ni al empacar.', 'Crea la ficha con sus colores.', 'crear_ficha', ['dropi_id' => $d['id'], 'nombre' => $d['nombre']]),
                $this->h('gris', '¿Ya existe en el ERP con otro nombre?', 'Entonces no crees otra ficha: vincúlalo.', 'vincular', ['buscar' => $d['nombre']]),
            ];
            if ($d['en_cero']) {
                $h[] = $this->h('ambar', 'En Dropi está en cero.', 'El inventario entra con la orden de compra, cuando ya tenga ficha.');
            }
        }

        return $this->caso('dropi', $titulo, "En Dropi (producto {$d['id']}), sin ficha en el ERP", $h);
    }

    private function nada(string $t): array
    {
        $numero = GuiasPorNumero::numeros($t)[0] ?? '';
        $h = match (true) {
            (bool) preg_match('/^3000\d{9}$/', $numero) => $this->h('ambar', 'Ese es el número de la guía de devolución de Interrapidísimo, no el de la guía original.', 'Busca con el número de la guía original.'),
            (bool) preg_match('/^\d{7,}$/', $numero) => $this->h('rojo', 'No hay ningún pedido con ese número en el ERP.', 'Revisa que esté completo. Un pedido recién hecho tarda un par de minutos en llegar de Dropi.', 'pedidos'),
            default => $this->h('rojo', 'No está en el ERP ni en lo último que se leyó de Dropi.', 'Prueba con parte del nombre. Si lo acaban de crear en Dropi, léelo de nuevo.', 'leer_dropi'),
        };

        return $this->caso('nada', "No encontramos «{$t}»", '', [$h]);
    }

    // ── Piezas ──────────────────────────────────────────────────────────────

    private static function color(ProductoVariante $v): string
    {
        return implode(' / ', array_filter([$v->color_nombre, $v->diseno_nombre, $v->talla])) ?: (string) $v->codigo_barras;
    }

    private function h(string $tono, string $que, ?string $hacer = null, ?string $boton = null, array $datos = []): array
    {
        return compact('tono', 'que', 'hacer', 'boton', 'datos');
    }

    private function caso(string $tipo, string $titulo, string $detalle, array $hallazgos, array $colores = []): array
    {
        return compact('tipo', 'titulo', 'detalle', 'hallazgos', 'colores');
    }
}
