<?php

namespace App\Modules\Dropi\Support;

use App\Modules\Dropi\Enums\EstadoCorte;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\EmpaqueRegistro;
use App\Modules\Dropi\Services\ImprimirGuiasDropi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Qué se empaca y en qué orden (reunión con la señora Lahida, 24-nov-2026): lo
 * que Aracely imprimió y nada más. Imprimir es mandar a empaque: ella filtra lo
 * que ve, lo selecciona e imprime, y esos pedidos les van llegando solos a los
 * empacadores.
 *
 * Va en el orden de la pila de stickers: lo impreso desde el ERP por su
 * posición en la pila (un lote detrás del otro); lo impreso en Dropi después,
 * con el mismo orden de ImprimirGuiasDropi (el producto con más pedidos
 * primero y, dentro, el más viejo).
 *
 * Varios empacadores se reparten solos: cada uno toma el siguiente libre, y lo
 * que otro ya tiene abierto se salta.
 *
 * Son 300 a 800 paquetes y cada escaneo, confirmación y vuelta de la estación
 * pregunta por la cola: el orden sale de la base (`orden_empaque`) y los
 * productos se cargan sólo de los pocos pedidos que se muestran o se abren.
 */
class ColaDeEmpaque
{
    private const CON_ITEMS = ['items.variante.producto', 'items.producto'];

    /**
     * Sólo los pedidos que llevan este producto del ERP, con todos sus colores
     * (30-nov-2026, la señora Lahida: con 105 celulares en un corte, empacarlos
     * seguidos sin buscarlos). Null = toda la cola.
     */
    private ?int $productoId = null;

    /** La misma cola, limitada a los pedidos que llevan este producto (null = todos). */
    public function soloProducto(?int $productoId): static
    {
        $cola = clone $this;
        $cola->productoId = $productoId ?: null;

        return $cola;
    }

    /**
     * Sólo un corte (1-dic-2026, la señora Lahida: «si selecciono el corte 1, que me
     * salgan todas las guías del corte 1 hasta que yo seleccione el que quiero
     * seguir»; con el corte más nuevo primero, cada «Siguiente» se le iba al 2).
     * Null = los cortes en trabajo; un corte que ya no está en trabajo no filtra.
     */
    private ?int $corteId = null;

    /** La misma cola, limitada a este corte (null = los cortes en trabajo). */
    public function soloCorte(?int $corteId): static
    {
        $cola = clone $this;
        $cola->corteId = $corteId ?: null;

        return $cola;
    }

    /**
     * Los productos que hay en la cola de la estación, de más a menos pedidos,
     * para escoger cuál empacar seguido. No mira el filtro de producto.
     *
     * @return Collection<int, array{id:int, nombre:string, pedidos:int}>
     */
    public function productosEnCola(?int $operarioId = null): Collection
    {
        $pedidos = (clone $this)->soloProducto(null)->deLaEstacion($operarioId)->select('id');
        $conteo = \App\Modules\Dropi\Models\DropiPedidoItem::query()
            ->whereIn('pedido_id', $pedidos)->whereNotNull('producto_id')
            ->selectRaw('producto_id, count(distinct pedido_id) as pedidos')
            ->groupBy('producto_id')->orderByDesc('pedidos')->pluck('pedidos', 'producto_id');
        $nombres = \App\Modules\Dropi\Models\Producto::whereIn('id', $conteo->keys())->pluck('nombre', 'id');

        return $conteo->map(fn ($n, $id) => ['id' => (int) $id, 'nombre' => (string) ($nombres[$id] ?? "Producto {$id}"), 'pedidos' => (int) $n])->values();
    }

    /**
     * La cola, o sus primeros `$limite`.
     *
     * @return Collection<int, DropiPedido>  con items
     */
    public function pedidos(?int $operarioId = null, ?int $limite = null): Collection
    {
        // 1-dic-2026 (Samuel): al abrir un corte nuevo, la estación empieza de una
        //   vez con ése. Corte por corte, del más nuevo al más viejo; dentro de
        //   cada uno, el orden de la pila.
        // Colección de Eloquent, no `collect()`: quien la usa hace `->load()` (la estación).
        $todo = new \Illuminate\Database\Eloquent\Collection;
        foreach ($this->cortesDeLaEstacion() as $corteId) {
            $falta = $limite ? $limite - $todo->count() : null;
            if ($falta !== null && $falta <= 0) {
                break;
            }
            $delErp = $this->delCorteEnCola($corteId, $operarioId)->whereNotNull('orden_empaque')
                ->orderBy('orden_empaque')->orderBy('id')
                ->when($falta, fn ($q) => $q->limit($falta))
                ->with(self::CON_ITEMS)->get();
            $todo = $todo->concat($delErp);
            if ($falta !== null && $delErp->count() >= $falta) {
                break;
            }
            // Lo impreso en Dropi no tiene posición en la pila: suele ser poco.
            $todo = $todo->concat(ImprimirGuiasDropi::ordenar(
                $this->delCorteEnCola($corteId, $operarioId)->whereNull('orden_empaque')->with(self::CON_ITEMS)->get()));
        }

        return $limite ? $todo->take($limite)->values() : $todo->values();
    }

    /**
     * Los de un corte, en el orden de la pila (Vista del Alistador): todos,
     * salvo que se pida un tope (26-nov-2026: se veían siempre 20).
     *
     * @return Collection<int, DropiPedido>  con items
     */
    public function delCorte(int $corteId, ?int $operarioId = null, ?int $limite = null): Collection
    {
        return $this->base($operarioId)->where('corte_id', $corteId)
            ->orderBy('orden_empaque')->orderBy('id')->when($limite, fn ($q) => $q->limit($limite))
            ->with(self::CON_ITEMS)->get();
    }

    /** Cuántos hay por empacar, sin cargar ninguno. */
    public function contar(?int $operarioId = null): int
    {
        return $this->deLaEstacion($operarioId)->count();
    }

    /** Pendientes que nadie ha impreso: no le llegan a nadie hasta que Aracely los imprima. */
    public function sinImprimir(): int
    {
        $esperan = array_filter(DropiPedido::estadosDespachables(), fn ($e) => $e !== EstadoPedidoDropi::Alistando);

        return DropiPedido::query()->whereIn('estado', $esperan)->guiaImpresa(false)->count();
    }

    /** El siguiente libre para este empacador. */
    public function siguiente(int $operarioId, ?int $saltar = null): ?DropiPedido
    {
        return $this->pedidos($operarioId, 2)->first(fn (DropiPedido $p) => $p->id !== $saltar);
    }

    /**
     * El primero de la cola que lleva este producto: escanear el producto sin
     * pedido abierto abre su pedido («escanea el producto y que le salga la guía»).
     */
    public function siguienteCon(int $operarioId, ?int $varianteId, ?int $productoId): ?DropiPedido
    {
        if (! $varianteId && ! $productoId) {
            return null;
        }
        $lleva = fn (Builder $q) => $q->whereHas('items', fn ($i) => $i
            ->when($varianteId, fn ($w) => $w->where('variante_id', $varianteId))
            ->when(! $varianteId, fn ($w) => $w->whereNull('variante_id')->where('producto_id', $productoId)));

        // El corte más nuevo primero, como la cola (1-dic-2026).
        foreach ($this->cortesDeLaEstacion() as $corteId) {
            $p = $lleva($this->delCorteEnCola($corteId, $operarioId))->whereNotNull('orden_empaque')
                ->orderBy('orden_empaque')->orderBy('id')->with(self::CON_ITEMS)->first()
                ?? ImprimirGuiasDropi::ordenar($lleva($this->delCorteEnCola($corteId, $operarioId))->whereNull('orden_empaque')->with(self::CON_ITEMS)->get())->first();
            if ($p) {
                return $p;
            }
        }

        return null;
    }

    /**
     * La cola de la estación: los cortes en trabajo del alistador, los dos
     * últimos generados (27-nov-2026: se colaban los de días anteriores, y al
     * generar el corte 2 desaparecía lo que le faltaba al 1). El mismo criterio
     * que el alistador, para que nunca se desfasen; sin corte en trabajo, la
     * cola está vacía.
     */
    private function deLaEstacion(?int $operarioId): Builder
    {
        $cortes = $this->cortesDeLaEstacion();

        return $this->base($operarioId)->whereIn('corte_id', $cortes ?: [0])
            ->when($this->productoId, fn ($q, $id) => $q->whereHas('items', fn ($i) => $i->where('producto_id', $id)));
    }

    /**
     * Los cortes en trabajo, del más NUEVO al más viejo (1-dic-2026, Samuel: al
     * abrir un corte nuevo, empezar de una vez con ése). Antes iba primero el
     * viejo —se imprimió antes— y el corte recién abierto esperaba a que se
     * terminara el otro. Lo que le quede al viejo sigue en la cola, después.
     *
     * @return list<int>
     */
    private function cortesDeLaEstacion(): array
    {
        $cortes = app(RecoleccionDelCorte::class)->cortesEnTrabajo()->pluck('id')->reverse()->values()->all();

        return $this->corteId && in_array($this->corteId, $cortes, true) ? [$this->corteId] : $cortes;
    }

    /** La cola de la estación dentro de un solo corte. */
    private function delCorteEnCola(int $corteId, ?int $operarioId): Builder
    {
        return $this->base($operarioId)->where('corte_id', $corteId)
            ->when($this->productoId, fn ($q, $id) => $q->whereHas('items', fn ($i) => $i->where('producto_id', $id)));
    }

    /** Lo que se puede empacar: impreso, despachable, fuera de un corte cerrado y sin otro empacador encima. */
    private function base(?int $operarioId): Builder
    {
        $ajenos = EmpaqueRegistro::query()->where('estado', 'en_curso')
            ->when($operarioId, fn ($q) => $q->where('operario_id', '!=', $operarioId))
            ->select('pedido_id');

        return DropiPedido::query()
            // También lo «pendiente por inventario» mientras no se exija stock del ERP.
            ->whereIn('estado', DropiPedido::estadosDespachables())
            ->guiaImpresa()
            // Un corte cerrado no deja tocar sus pedidos: abrirlo tumbaba la estación.
            ->whereDoesntHave('corte', fn ($q) => $q->where('estado', EstadoCorte::Cerrado->value))
            ->whereNotIn('id', $ajenos);
    }
}
