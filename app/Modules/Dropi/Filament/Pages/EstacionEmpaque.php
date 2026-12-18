<?php

namespace App\Modules\Dropi\Filament\Pages;

use App\Auth\Permisos;
use App\Modules\Dropi\Actions\ConfirmarEmpaqueYSiguiente;
use App\Modules\Dropi\Actions\GenerarGuiaDropi;
use App\Modules\Dropi\Actions\ProcesarEscaneoEmpaque;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\EmpaqueRegistro;
use App\Modules\Dropi\Support\ColaDeEmpaque;
use App\Modules\Dropi\Support\ImpresionesDeGuia;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class EstacionEmpaque extends Page
{
    protected string $view = 'dropi.pages.estacion-empaque';

    /** A lo ancho (27-nov-2026): el trabajo a la izquierda y el panel del corte a la derecha. */
    protected \Filament\Support\Enums\Width|string|null $maxContentWidth = \Filament\Support\Enums\Width::Full;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-qr-code';

    protected static ?string $navigationLabel = '📦 Estación de Empaque';

    protected static ?string $title = 'Estación de Empaque';

    protected static string|\UnitEnum|null $navigationGroup = 'Operación';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'estacion-empaque';

    public string $codigo = '';

    public ?int $pedidoActivoId = null;

    public ?array $ultimoResultado = null;

    /** Pestaña de arriba: «empaque» o «no_salio» (Lo que no salió del corte, 1-dic-2026). */
    public string $pestana = 'empaque';

    /** El corte que se mira en «Lo que no salió del corte» (null = el más nuevo con faltantes). */
    public ?int $corteNoSalio = null;

    public function verPestana(string $pestana): void
    {
        $this->pestana = in_array($pestana, ['empaque', 'no_salio'], true) ? $pestana : 'empaque';
    }

    /** El producto que se filtra en «Lo que no salió del corte» (llave de NoSalioDelCorte::llaveProducto). */
    public ?string $productoNoSalio = null;

    public function escogerCorteNoSalio(int $corteId): void
    {
        $this->corteNoSalio = $corteId;
        $this->productoNoSalio = null;
    }

    public function filtrarProductoNoSalio(string $llave): void
    {
        $this->productoNoSalio = $llave !== '' ? $llave : null;
    }

    /**
     * Panel «🖨 Guías» de la pestaña Empaque (4-dic-2026, Samuel: imprimir las
     * guías de un producto también desde donde se empaca, no sólo en «Lo que no
     * salió del corte»). Su filtro va aparte para no pisar el del informe, y sólo
     * se calcula con el panel abierto: cada escaneo vuelve a pintar la página.
     */
    public bool $verGuias = false;

    public ?string $productoGuias = null;

    public function filtrarProductoGuias(string $llave): void
    {
        $this->productoGuias = $llave !== '' ? $llave : null;
    }

    /**
     * Lo pendiente de todos los cortes, para escoger un producto y sacar juntas las
     * guías que ya tienen sticker (mismo listado y mismo PDF que el informe).
     *
     * @return array{productos: array<string,string>, producto: ?string, filas: \Illuminate\Support\Collection, sin_sticker: int}
     */
    public function guiasPorProducto(): array
    {
        $filas = app(\App\Modules\Dropi\Support\NoSalioDelCorte::class)
            ->delCorte(\App\Modules\Dropi\Support\NoSalioDelCorte::TODOS)['filas'];
        $productos = \App\Modules\Dropi\Support\NoSalioDelCorte::productosDe($filas);
        $producto = $this->productoGuias !== null && isset($productos[$this->productoGuias]) ? $this->productoGuias : null;
        if ($producto === null) {
            return ['productos' => $productos, 'producto' => null, 'filas' => collect(), 'sin_sticker' => 0];
        }

        $delProducto = $filas->filter(fn ($f) => collect($f['items'])->contains('llave', $producto));

        return [
            'productos' => $productos,
            'producto' => $producto,
            'filas' => $delProducto->where('imprimible', true)->values(),
            'sin_sticker' => $delProducto->where('imprimible', false)->count(),
        ];
    }

    /** «Empacar →» desde el informe: vuelve a la pestaña de empaque con ese pedido abierto. */
    public function empacarDesdeInforme(int $pedidoId): void
    {
        $this->pestana = 'empaque';
        $this->abrirPedido($pedidoId);
    }

    /** Lo que muestra la pestaña «Lo que no salió del corte». */
    public function noSalio(): array
    {
        $servicio = app(\App\Modules\Dropi\Support\NoSalioDelCorte::class);
        $cortes = $servicio->cortes();
        $corteId = $this->corteNoSalio
            ?? ($cortes->first(fn ($c) => $c['faltan'] > 0) ?? $cortes->first())['id'] ?? null;
        $ns = $corteId !== null && ($cortes->isNotEmpty() || $corteId === \App\Modules\Dropi\Support\NoSalioDelCorte::TODOS)
            ? $servicio->delCorte($corteId)
            : ['corte' => null, 'filas' => collect(), 'resumen' => []];

        return ['cortes' => $cortes, 'corteId' => $corteId]
            + \App\Modules\Dropi\Support\NoSalioDelCorte::filtrar($ns, $this->productoNoSalio);
    }

    /**
     * La lupa 🔍 de «Lo que no salió del corte» (2-dic-2026, bodega: para ver qué
     * pidió la clienta copiaban la guía y la buscaban en Dropi). Lo del ERP y lo
     * que dice Dropi ahora, con las notas; sólo lee.
     */
    public function verPedidoAction(): \Filament\Actions\Action
    {
        return \Filament\Actions\Action::make('verPedido')
            ->iconButton()
            ->icon('heroicon-o-magnifying-glass')
            ->color('gray')
            ->size('lg')
            ->tooltip('Ver el pedido')
            ->modalHeading(fn (array $arguments) => 'Pedido ' . (DropiPedido::withTrashed()->find($arguments['pedido'] ?? 0)?->dropi_orden_id ?? ''))
            ->modalContent(fn (array $arguments) => view('dropi.pages.partials.ver-pedido',
                app(\App\Modules\Dropi\Support\DetallePedidoParaBodega::class)->armar(DropiPedido::withTrashed()->findOrFail($arguments['pedido'] ?? 0))))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Cerrar')
            ->modalWidth('2xl');
    }

    public static function canAccess(): bool
    {
        // Antes era `hasAnyRole(['Alistador'])`: la casilla «Estación de
        //   empaque» de Roles no abría esta pantalla. La casilla manda.
        return Permisos::puede(auth()->user(), 'estacion_empaque');
    }

    /**
     * Re-audit DR-α UX (UX-C2) · recuperación de sesión al reload.
     *
     *   Antes: `pedidoActivoId` era estado Livewire volátil. Si la tablet
     *   se refrescaba, perdía WebSocket o el operario cerraba el tab con
     *   5 items pickeados, el pedido activo se perdía y su foto quedaba
     *   huérfana.
     *
     *   Ahora: al montar buscamos el EmpaqueRegistro `en_curso` del
     *   operario logueado y rehidratamos `pedidoActivoId`.
     */
    public function mount(): void
    {
        $registro = EmpaqueRegistro::query()
            ->where('operario_id', auth()->id())
            ->where('estado', 'en_curso')
            ->orderByDesc('id')
            ->first();
        if ($registro) {
            $this->pedidoActivoId = $registro->pedido_id;
        }
        $this->enTurno = (bool) session(self::TURNO, false);
        $this->soloProducto = session(self::SOLO_PRODUCTO) ?: null;
        $this->soloCorte = session(self::SOLO_CORTE) ?: null;
        // El corte escogido ya no está en trabajo (se cerró o salió de los dos últimos): se suelta.
        if ($this->soloCorte && ! app(\App\Modules\Dropi\Support\RecoleccionDelCorte::class)->cortesEnTrabajo()->contains('id', $this->soloCorte)) {
            $this->soloCorte = null;
            session()->forget(self::SOLO_CORTE);
        }
    }

    /**
     * En turno, los pedidos llegan solos (24-nov-2026: «que los que empacan
     * vayan teniendo un flujo de pedidos»): al confirmar se abre el siguiente y,
     * con la cola vacía, la pantalla mira cada 3 s si Aracely imprimió otro
     * lote. Se entra con un clic y no al abrir la página, para que quien sólo
     * mira la estación no se quede con un pedido bloqueado.
     */
    public bool $enTurno = false;

    private const TURNO = 'empaque.en_turno';

    /** wire:poll con la cola vacía: abre el pedido apenas Aracely imprima. */
    public function esperarPedido(): void
    {
        if (! $this->enTurno || $this->pedidoActivoId) {
            return;
        }
        if ($this->abrirSiguiente()) {
            $this->dispatch('empaque-scan', sonido: 'ok', mensaje: $this->tomarAvisoFiltro() . '📦 Llegó un pedido: ' . (DropiPedido::find($this->pedidoActivoId)?->guia ?? ''));
        }
    }

    public function pausarTurno(): void
    {
        $this->enTurno = false;
        session()->forget(self::TURNO);
    }

    /**
     * «🎯 Empacar solo» (30-nov-2026, la señora Lahida: con 105 celulares en un
     * corte, empacarlos seguidos): «Siguiente», el turno y la lista de próximos
     * sólo traen pedidos que llevan ese producto, hasta quitarlo. Se guarda en
     * la sesión del operario, para que no se pierda al recargar.
     */
    public ?int $soloProducto = null;

    private const SOLO_PRODUCTO = 'empaque.solo_producto';

    public function filtrarProducto(mixed $productoId): void
    {
        $this->soloProducto = (int) $productoId ?: null;
        $this->soloProducto ? session([self::SOLO_PRODUCTO => $this->soloProducto]) : session()->forget(self::SOLO_PRODUCTO);

        // El pedido abierto no lleva ese producto (30-nov-2026, Samuel: «que cambie el
        //   pedido que está por uno que tenga ese producto»): se suelta y se abre el
        //   primero que lo lleva. Con productos ya escaneados no se suelta solo.
        if (! $this->soloProducto || ! $this->pedidoActivoId) {
            return;
        }
        $lleva = \App\Modules\Dropi\Models\DropiPedidoItem::where('pedido_id', $this->pedidoActivoId)
            ->where('producto_id', $this->soloProducto)->exists();
        if ($lleva) {
            return;
        }
        $escaneados = (int) EmpaqueRegistro::where('pedido_id', $this->pedidoActivoId)->where('estado', 'en_curso')
            ->where('operario_id', auth()->id())->value('items_escaneados');
        $actual = DropiPedido::find($this->pedidoActivoId)?->guia;
        if ($escaneados > 0) {
            $this->dispatch('empaque-scan', sonido: 'warn', mensaje: "La guía {$actual} ya tiene productos escaneados: termínala o déjala para después, y sigue con el producto escogido.");

            return;
        }

        $this->soltarPedidoActivo();
        $this->dispatch('empaque-scan', sonido: $this->abrirSiguiente() ? 'ok' : 'warn',
            mensaje: $this->pedidoActivoId
                ? "Dejé la guía {$actual} en la pila. " . $this->tomarAvisoFiltro() . 'Abierto: ' . DropiPedido::find($this->pedidoActivoId)?->guia . '.'
                : "Dejé la guía {$actual} en la pila; no queda ningún pedido para abrir.");
    }

    /**
     * «📌 Empacar solo este corte» (1-dic-2026, la señora Lahida: «si selecciono el
     * corte 1, que me salgan todas las guías del corte 1 hasta que yo seleccione el
     * que quiero seguir»). Como el producto: «Siguiente», el turno y los próximos
     * sólo traen pedidos de ese corte, se guarda en la sesión y se quita solo al
     * acabarse el corte. Se combina con el producto.
     */
    public ?int $soloCorte = null;

    public const SOLO_CORTE = 'empaque.solo_corte';

    /** El botón de cada corte en el panel «Corte» (AvanceCorteEmpaque). */
    #[\Livewire\Attributes\On('empaque-solo-corte')]
    public function filtrarCorte(mixed $corteId = null): void
    {
        $id = (int) $corteId ?: null;
        if ($id && ! app(\App\Modules\Dropi\Support\RecoleccionDelCorte::class)->cortesEnTrabajo()->contains('id', $id)) {
            $id = null;
        }
        $this->soloCorte = $id;
        $id ? session([self::SOLO_CORTE => $id]) : session()->forget(self::SOLO_CORTE);

        // El pedido abierto es de otro corte: se suelta y se abre el primero del
        //   escogido, como con el producto. Con productos ya escaneados no se suelta.
        if (! $id || ! $this->pedidoActivoId || (int) DropiPedido::whereKey($this->pedidoActivoId)->value('corte_id') === $id) {
            return;
        }
        $escaneados = (int) EmpaqueRegistro::where('pedido_id', $this->pedidoActivoId)->where('estado', 'en_curso')
            ->where('operario_id', auth()->id())->value('items_escaneados');
        $actual = DropiPedido::find($this->pedidoActivoId)?->guia;
        if ($escaneados > 0) {
            $this->dispatch('empaque-scan', sonido: 'warn', mensaje: "La guía {$actual} ya tiene productos escaneados: termínala o déjala para después, y sigue con el corte escogido.");

            return;
        }

        $this->soltarPedidoActivo();
        $this->dispatch('empaque-scan', sonido: $this->abrirSiguiente() ? 'ok' : 'warn',
            mensaje: $this->pedidoActivoId
                ? "Dejé la guía {$actual} en la pila. " . $this->tomarAvisoFiltro() . 'Abierto: ' . DropiPedido::find($this->pedidoActivoId)?->guia . '.'
                : "Dejé la guía {$actual} en la pila; no queda ningún pedido para abrir.");
    }

    /** Cómo se llama el corte escogido, para el aviso de arriba. */
    public function corteEscogido(): ?string
    {
        return $this->soloCorte ? \App\Modules\Dropi\Models\DropiCorte::find($this->soloCorte)?->etiqueta() : null;
    }

    /** La cola de la estación, con el corte y el producto escogidos si los hay. */
    private function cola(): ColaDeEmpaque
    {
        return app(ColaDeEmpaque::class)->soloCorte($this->soloCorte)->soloProducto($this->soloProducto);
    }

    /** @return \Illuminate\Support\Collection<int, array{id:int, nombre:string, pedidos:int}> */
    public function productosEnCola(): \Illuminate\Support\Collection
    {
        // Con un corte escogido, los productos (y sus cuentas) son los de ese corte.
        return app(ColaDeEmpaque::class)->soloCorte($this->soloCorte)->productosEnCola((int) auth()->id());
    }

    /** @return array{en_cola: int, sin_imprimir: int} */
    public function getColaInfoProperty(): array
    {
        $cola = $this->cola();

        return ['en_cola' => $cola->contar((int) auth()->id()), 'sin_imprimir' => $cola->sinImprimir()];
    }

    /**
     * El pedido para el que se oprimió «🎁 Agregar detalle»: lo próximo que se
     * escanee va como detalle. Con otro pedido abierto ya no aplica.
     */
    public ?int $detallePara = null;

    public function esperandoDetalle(): bool
    {
        return $this->pedidoActivoId !== null && $this->detallePara === $this->pedidoActivoId;
    }

    /** «🎁 Agregar detalle» / «Cancelar detalle» (bodega, 18-dic-2026). */
    public function alternarDetalle(): void
    {
        $this->detallePara = $this->esperandoDetalle() ? null : $this->pedidoActivoId;
        $this->ultimoResultado = null;
    }

    /** «🎁 Va como detalle»: lo que se acaba de escanear y no pide el pedido. */
    public function enviarComoDetalle(): void
    {
        $r = $this->ultimoResultado;
        if (! self::puedeSerDetalle($r)) {
            return;
        }
        $this->agregarDetalle(! empty($r['variante_id']) ? (int) $r['variante_id'] : null, ! empty($r['producto_id']) ? (int) $r['producto_id'] : null);
    }

    /** ¿Lo último escaneado es un producto que no quedó marcado en el pedido? */
    public static function puedeSerDetalle(?array $r): bool
    {
        return in_array($r['tipo'] ?? null, ['error', 'otra_variante', 'escoger_reemplazo', 'variante_ya_marcada'], true)
            && (! empty($r['variante_id']) || ! empty($r['producto_id']));
    }

    private function agregarDetalle(?int $varianteId, ?int $productoId): void
    {
        if (! $this->pedidoActivoId) {
            return;
        }
        $r = \App\Modules\Dropi\Actions\AgregarDetalleAlEmpacar::run($this->pedidoActivoId, $varianteId, $productoId, (int) auth()->id());
        $this->detallePara = null;
        $this->avisar($r, 'detalle_agregado', ['variante_id' => $varianteId, 'producto_id' => $productoId]);
    }

    /** «✕ Quitar detalle»: la línea sale del pedido y no se descuenta. */
    public function quitarDetalle(int $itemId): void
    {
        if (! $this->pedidoActivoId) {
            return;
        }
        $r = $this->puedeDeshacerCambio(DropiPedido::with('items')->find($this->pedidoActivoId))
            ? \App\Modules\Dropi\Actions\AgregarDetalleAlEmpacar::make()->quitar($this->pedidoActivoId, $itemId, (int) auth()->id())
            : ['ok' => false, 'mensaje' => 'Ya está todo escaneado y el empaque se está cerrando: no se puede quitar aquí.'];
        $this->avisar($r, 'detalle_quitado');
        // Era lo único sin escanear: el pedido quedó completo.
        if ($r['ok']) {
            $this->alCompletar();
        }
    }

    /** @param  array{ok: bool, mensaje: string}  $r */
    private function avisar(array $r, string $tipo, array $mas = []): void
    {
        $sonido = $r['ok'] ? 'ok' : 'error';
        $this->ultimoResultado = ['tipo' => $r['ok'] ? $tipo : 'error', 'mensaje' => $r['mensaje'], 'sonido' => $sonido] + ($r['ok'] ? $mas : []);
        $this->registroCache = null;
        $this->dispatch('empaque-scan', sonido: $sonido, mensaje: $r['mensaje']);
    }

    public function escanear(): void
    {
        if (trim($this->codigo) === '') {
            return;
        }

        if ($this->esperandoDetalle()) {
            [$variante, $producto] = ProcesarEscaneoEmpaque::productoDelCodigo(strtoupper(trim($this->codigo)));
            if ($variante || $producto) {
                $this->codigo = '';
                $this->agregarDetalle($variante?->id, $variante ? null : $producto->id);

                return;
            }
        }

        $resultado = ProcesarEscaneoEmpaque::run(
            codigo: $this->codigo,
            pedidoActivoId: $this->pedidoActivoId,
            operarioId: auth()->id(),
        );

        // Producto escaneado sin pedido abierto: se abre el primero de la cola que
        //   lo lleva y se marca (24-nov-2026: «escanea el producto y que le salga la guía»).
        if ($resultado['tipo'] === 'variante_sin_pedido' && ($desdeProducto = $this->abrirPorProducto($this->codigo))) {
            $resultado = $desdeProducto;
        }

        if ($resultado['tipo'] === 'pedido_abierto') {
            $this->pedidoActivoId = $resultado['pedido_id'];
        }

        $this->ultimoResultado = $resultado;
        $this->codigo = '';

        $this->dispatch('empaque-scan', sonido: $resultado['sonido'], mensaje: $resultado['mensaje']);

        if ($resultado['tipo'] === 'variante_marcada') {
            $this->alCompletar();
        }
    }

    /**
     * «Sí, enviar este color» (3-dic-2026): tras escanear otro color del mismo
     * producto, la línea pasa a ese color y el escaneo cuenta como cualquier otro.
     * Con varias líneas por escanear llega la que se escogió (16-dic-2026).
     */
    public function enviarOtraVariante(?int $itemId = null): void
    {
        $r = $this->ultimoResultado;
        if (($r['tipo'] ?? null) === 'escoger_reemplazo') {
            $r['item_id'] = in_array($itemId, array_column($r['opciones'] ?? [], 'item_id'), true) ? $itemId : null;
        } elseif (($r['tipo'] ?? null) !== 'otra_variante') {
            return;
        }
        if (empty($r['item_id']) || ! $this->pedidoActivoId) {
            return;
        }

        $cambio = \App\Modules\Dropi\Actions\CambiarVarianteAlEmpacar::run(
            $this->pedidoActivoId, (int) $r['item_id'],
            ! empty($r['variante_id']) ? (int) $r['variante_id'] : null, (int) auth()->id(),
            ! empty($r['producto_id']) ? (int) $r['producto_id'] : null,
        );
        if (! $cambio['ok']) {
            $this->ultimoResultado = ['tipo' => 'error', 'mensaje' => $cambio['mensaje'], 'sonido' => 'error'];
            $this->dispatch('empaque-scan', sonido: 'error', mensaje: $cambio['mensaje']);

            return;
        }

        $resultado = ProcesarEscaneoEmpaque::run(codigo: (string) $r['codigo'], pedidoActivoId: $this->pedidoActivoId, operarioId: (int) auth()->id());
        if ($resultado['tipo'] === 'variante_marcada') {
            $resultado['mensaje'] = $cambio['mensaje'] . ' ' . $resultado['mensaje'];
        }
        $this->ultimoResultado = $resultado;
        $this->dispatch('empaque-scan', sonido: $resultado['sonido'], mensaje: $resultado['mensaje']);

        if ($resultado['tipo'] === 'variante_marcada') {
            $this->alCompletar();
        }
    }

    /**
     * ¿Se puede deshacer un cambio ahora? Con todo escaneado y sin foto
     * obligatoria, el empaque ya se está cerrando solo (ver alCompletar).
     */
    public function puedeDeshacerCambio(?DropiPedido $pedido): bool
    {
        return $pedido !== null && ((bool) setting('empaque.foto_obligatoria', true)
            || $pedido->items->contains(fn ($it) => $it->pickeado_at === null));
    }

    /** «↩ Deshacer cambio» (18-dic-2026): la línea vuelve a lo que pedía la clienta. */
    public function deshacerCambio(int $itemId): void
    {
        if (! $this->pedidoActivoId) {
            return;
        }
        $r = $this->puedeDeshacerCambio(DropiPedido::with('items')->find($this->pedidoActivoId))
            ? \App\Modules\Dropi\Actions\DeshacerCambioAlEmpacar::run($this->pedidoActivoId, $itemId, (int) auth()->id())
            : ['ok' => false, 'mensaje' => 'Ya está todo escaneado y el empaque se está cerrando: no se puede deshacer aquí.'];

        $sonido = $r['ok'] ? 'ok' : 'error';
        $this->ultimoResultado = ['tipo' => $r['ok'] ? 'cambio_deshecho' : 'error', 'mensaje' => $r['mensaje'], 'sonido' => $sonido];
        $this->registroCache = null;
        $this->dispatch('empaque-scan', sonido: $sonido, mensaje: $r['mensaje']);
    }

    /**
     * Con lo último escaneado, sin foto obligatoria, el empaque se confirma solo
     * (señora Lahida, 25-nov-2026: «uno solo escanea y ahí imprime la guía»; son
     * cientos de paquetes). Lo hace el navegador, con la ubicación del equipo.
     *
     * La guía sale cuando el empaque YA cerró (15-dic-2026): antes se imprimía
     * aquí mismo y, si el cierre fallaba, el paquete quedaba armado y con guía,
     * pero el pedido volvía a la fila y se armaba otra vez.
     */
    private function alCompletar(): void
    {
        $pedido = $this->pedidoActivoId ? DropiPedido::with('items')->find($this->pedidoActivoId) : null;
        if (! $pedido || $pedido->items->isEmpty() || $pedido->items->contains(fn ($it) => $it->pickeado_at === null)) {
            return;
        }

        // Con foto obligatoria se espera la foto y el botón «Confirmar empaque».
        if (! (bool) setting('empaque.foto_obligatoria', true)) {
            $this->dispatch('empaque-completo', pedido: $pedido->id);
        }
    }

    /**
     * @param  ?int  $pedidoId  El pedido que se estaba viendo al confirmar. La
     *                          confirmación sola y el botón pueden llegar seguidos:
     *                          la segunda encontraba abierto el siguiente de la fila
     *                          y lo daba por empacado sin escanear nada (15-dic-2026).
     */
    public function confirmarYSiguiente(?array $gps = null, ?int $pedidoId = null): void
    {
        if (! $this->pedidoActivoId || ($pedidoId !== null && $pedidoId !== $this->pedidoActivoId)) {
            return;
        }

        // Bloqueo: exigir foto del paquete cerrado antes de confirmar, si la
        //   regla lo pide. Es la misma regla que respeta la estación de la app
        //   (EstacionEmpaqueController); acá estaba fija y la bodega pidió
        //   poder confirmar sin foto (reunión del 19-nov-2026).
        $registro = EmpaqueRegistro::where('pedido_id', $this->pedidoActivoId)
            ->where('estado', 'en_curso')
            ->latest('inicio_at')->first();

        if ((bool) setting('empaque.foto_obligatoria', true) && ! $registro?->foto_path) {
            Notification::make()
                ->title('Falta la foto del paquete')
                ->body('Toma una foto del paquete cerrado antes de confirmar (evidencia contra reclamos).')
                ->warning()->send();
            $this->dispatch('empaque-scan', sonido: 'warn', mensaje: '📸 Falta foto del paquete');
            return;
        }

        try {
            $pedidoId = $this->pedidoActivoId;
            // «Confirmar empaque» es «ya empaqué todo» (27-nov-2026): lo que falte
            //   por escanear se da por empacado y queda contado en la bitácora.
            $res = ConfirmarEmpaqueYSiguiente::run($pedidoId, auth()->id(), $gps, completarFaltantes: true);
            $this->pedidoActivoId = null;
            $this->ultimoResultado = null;

            // La guía de Dropi y su sticker, como en la estación de /app (24-nov-2026:
            //   «tiene que ser aquí en admin/estacion-empaque»). Queda en «Mis
            //   stickers de hoy» para imprimirla o reintentarla.
            $guia = GenerarGuiaDropi::alEmpacar($pedidoId, auth()->id());
            // El empaque ya cerró: ahora sí sale la guía, una sola vez. Si ya había
            //   salido por esta impresora no se repite; para eso está «Reimprimir».
            $empacado = DropiPedido::find($pedidoId);
            $yaImpresa = '';
            if ($empacado?->stickerUrl()) {
                if (ImpresionesDeGuia::enEstacion($empacado)) {
                    $yaImpresa = ' La guía ya se imprimió ' . ImpresionesDeGuia::ultima($empacado) . ': si no la tienes, está en «Mis stickers de hoy».';
                } else {
                    $this->imprimirGuia($empacado, ImpresionesDeGuia::ESTACION);
                }
                // Que el aviso no mande a imprimirla otra vez: ya salió o está saliendo.
                $guia['texto'] = str_replace(': imprime el sticker.', $yaImpresa === '' ? ': se está imprimiendo.' : '.', (string) ($guia['texto'] ?? ''));
            }
            $n = Notification::make()->title($res['msg'])->body(trim(($guia['texto'] ?? '') . $yaImpresa) ?: null);
            ($guia['error'] ?? false) || $yaImpresa !== '' || $res['sin_descontar'] > 0 ? $n->warning()->persistent()->send() : $n->success()->send();

            // El siguiente de la cola se abre solo: escanear → confirmar → siguiente
            //   (24-nov-2026: «entre menos clics, mejor»; son 300 a 800 paquetes).
            $abierto = $this->abrirSiguiente();
            $sig = $abierto
                ? ' ' . $this->tomarAvisoFiltro() . 'Siguiente: ' . DropiPedido::find($this->pedidoActivoId)?->guia . '.'
                : ($this->soloProducto
                    ? ' No quedan pedidos con el producto escogido: quita «🎯 Empacar solo» para seguir con la pila.'
                    : ' No quedan guías impresas: el siguiente llega solo cuando Aracely imprima.');
            // El siguiente ya se había empezado (7-dic-2026): que se oiga y se lea.
            $sig = $yaImpresa . $sig;
            $yaEmpezado = $abierto ? (string) ($this->ultimoResultado['ya_empezado'] ?? '') : '';
            $sig .= $yaEmpezado !== '' ? ' ' . $yaEmpezado : '';

            $this->dispatch('empaque-scan', sonido: ($guia['error'] ?? false) || $yaEmpezado !== '' || $yaImpresa !== '' || ($res['sin_descontar'] ?? 0) > 0 ? 'warn' : 'ok', mensaje: '✅ ' . $res['msg'] . ($guia['texto'] ?? '') . $sig);
        } catch (\Throwable $e) {
            // En grande y con sonido: un aviso que se va solo no lo vio nadie.
            $mensaje = '⛔ El empaque NO quedó cerrado y la guía no se imprimió: ' . $e->getMessage();
            $this->ultimoResultado = ['tipo' => 'error', 'mensaje' => $mensaje, 'sonido' => 'error'];
            $this->dispatch('empaque-scan', sonido: 'error', mensaje: $mensaje);
            Notification::make()->title('El empaque no quedó cerrado')->body($e->getMessage())->danger()->persistent()->send();
        }
    }

    /** El navegador la imprime y avisa con `guiaImpresa` cuando la mandó a la impresora. */
    private function imprimirGuia(DropiPedido $pedido, string $origen): void
    {
        $this->dispatch('empaque-imprimir', sticker: route('dropi.pedido.sticker', $pedido), pedido: $pedido->id, origen: $origen);
    }

    /** La guía salió hacia la impresora: queda quién y a qué hora. */
    #[\Livewire\Attributes\Renderless]
    public function guiaImpresa(int $pedidoId, string $origen): void
    {
        ImpresionesDeGuia::registrar([$pedidoId],
            $origen === ImpresionesDeGuia::ESTACION ? ImpresionesDeGuia::ESTACION : ImpresionesDeGuia::REIMPRESION,
            (int) auth()->id());
    }

    /**
     * Los botones «🖨» de la estación (15-dic-2026). Si la guía ya salió, o el
     * empaque todavía no cierra, pregunta primero: cada guía de más es un paquete
     * que se puede armar dos veces.
     */
    public function reimprimir(int $pedidoId): void
    {
        $pedido = DropiPedido::withTrashed()->find($pedidoId);
        if (! $pedido?->stickerUrl()) {
            $this->dispatch('empaque-scan', sonido: 'error', mensaje: 'Este pedido todavía no tiene guía para imprimir.');

            return;
        }

        self::avisoAlImprimir($pedido) === null
            ? $this->imprimirGuia($pedido, ImpresionesDeGuia::REIMPRESION)
            : $this->mountAction('reimprimirGuia', ['pedido' => $pedido->id]);
    }

    private static function avisoAlImprimir(DropiPedido $pedido): ?string
    {
        if ($ultima = ImpresionesDeGuia::ultima($pedido)) {
            return "La guía {$pedido->guia} ya se imprimió {$ultima}. Imprímela otra vez sólo si se dañó o se perdió, y bota la anterior.";
        }

        return in_array($pedido->estado, [EstadoPedidoDropi::Pending, EstadoPedidoDropi::PendienteInventario, EstadoPedidoDropi::Alistando], true)
            ? "El pedido {$pedido->guia} todavía no está cerrado. La guía sale sola al terminar de empacar; si la imprimes ahora, no saldrá otra."
            : null;
    }

    public function reimprimirGuiaAction(): \Filament\Actions\Action
    {
        return \Filament\Actions\Action::make('reimprimirGuia')
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-printer')
            ->modalHeading('¿Imprimir esta guía?')
            ->modalDescription(function (array $arguments) {
                $pedido = DropiPedido::withTrashed()->find($arguments['pedido'] ?? 0);

                return $pedido ? self::avisoAlImprimir($pedido) : null;
            })
            ->modalSubmitActionLabel('Sí, imprimir')
            ->modalCancelActionLabel('No')
            ->action(function (array $arguments) {
                $pedido = DropiPedido::withTrashed()->find($arguments['pedido'] ?? 0);
                if ($pedido?->stickerUrl()) {
                    $this->imprimirGuia($pedido, ImpresionesDeGuia::REIMPRESION);
                }
            });
    }

    /**
     * El pedido al que se pidió cambiar con «Empacar →» teniendo otro abierto
     * con productos ya escaneados: el segundo toque en el mismo confirma.
     */
    public ?int $cambioPendiente = null;

    /**
     * «Empacar →» en la lista del corte o de los cortes anteriores (28-nov-2026):
     * abre ese pedido como si se hubiera escaneado su guía, con las mismas
     * reglas (quién lo tiene, si ya está empacado…).
     *
     * Con otro pedido abierto, cambia a este (30-nov-2026: «si quiero entrar a
     * otro pedido pero tengo uno abierto, no me deja»). El abierto se suelta como
     * con «Cancelar» y conserva su lugar en la pila. Si ya tiene productos
     * escaneados, el primer toque avisa y el segundo cambia: un clic sin querer
     * no borra lo escaneado.
     */
    #[\Livewire\Attributes\On('empaque-abrir-pedido')]
    public function abrirPedido(int $pedidoId): void
    {
        $pedido = DropiPedido::find($pedidoId);
        if (! $pedido) {
            return;
        }
        if ($this->pedidoActivoId === $pedidoId) {
            $this->dispatch('empaque-scan', sonido: 'warn', mensaje: "El pedido {$pedido->guia} ya lo tienes abierto.");

            return;
        }

        if ($this->pedidoActivoId) {
            // Si el nuevo lo tiene otro operario, el tuyo no se suelta.
            if (EmpaqueRegistro::where('pedido_id', $pedidoId)->where('estado', 'en_curso')->where('operario_id', '!=', auth()->id())->exists()) {
                $this->dispatch('empaque-scan', sonido: 'error', mensaje: "Pedido {$pedido->guia} lo está empacando otro operario.");

                return;
            }

            // Lo escaneado se cuenta en el empaque en curso: `pickeado_por` sólo se
            //   llena cuando la línea se completa, y un 1 de 2 también se perdería.
            $escaneados = (int) EmpaqueRegistro::where('pedido_id', $this->pedidoActivoId)->where('estado', 'en_curso')
                ->where('operario_id', auth()->id())->value('items_escaneados');
            if ($escaneados > 0 && $this->cambioPendiente !== $pedidoId) {
                $this->cambioPendiente = $pedidoId;
                $actual = DropiPedido::find($this->pedidoActivoId)?->guia;
                $this->dispatch('empaque-scan', sonido: 'warn', mensaje: "Tienes {$escaneados} " . ($escaneados === 1 ? 'producto escaneado' : 'productos escaneados')
                    . " en la guía {$actual}. Toca «Empacar →» otra vez para dejarlo y abrir {$pedido->guia}.");

                return;
            }

            $this->soltarPedidoActivo();
        }

        $this->cambioPendiente = null;
        $this->codigo = (string) $pedido->guia;
        $this->escanear();
    }

    /**
     * El pedido que trae el enlace (bodega, 18-dic-2026: «Ir a la Estación de
     * Empaque» desde una guía de ayer abría la siguiente del corte de hoy). Se
     * borra de la dirección al usarlo: recargar no lo vuelve a abrir.
     */
    #[\Livewire\Attributes\Url(as: 'pedido', history: false)]
    public string $pedidoEnlace = '';

    /** El pedido que estaba abierto, con productos escaneados, cuando llegó el enlace: la pantalla pregunta. */
    public ?int $enlaceSobre = null;

    /** La estación, con este pedido abierto al entrar. */
    public static function urlDelPedido(int $pedidoId): string
    {
        return self::getUrl(['pedido' => $pedidoId]);
    }

    /** wire:init: con la pantalla ya cargada, para que suene y avise como un escaneo. */
    public function abrirDesdeEnlace(): void
    {
        $id = ctype_digit($this->pedidoEnlace) ? (int) $this->pedidoEnlace : 0;
        $this->pedidoEnlace = '';
        $pedido = DropiPedido::find($id);
        if (! $pedido) {
            return;
        }

        // Lo que ya se empacó o ya no se empaca sólo se avisa: el pedido abierto no se suelta.
        if (! in_array($pedido->estado, DropiPedido::estadosDespachables(), true)) {
            $this->codigo = (string) $pedido->guia;
            $this->escanear();

            return;
        }

        $this->abrirPedido($id);
        $this->enlaceSobre = $this->cambioPendiente === $id ? $this->pedidoActivoId : null;
    }

    /** «Seguir con este»: se queda con el que tenía abierto. */
    public function descartarEnlace(): void
    {
        $this->enlaceSobre = null;
        $this->cambioPendiente = null;
    }

    /**
     * Suelta el pedido abierto como «Cancelar», pero sin pausar el turno ni
     * moverlo de la pila: su empaque queda anulado y lo escaneado vuelve a cero.
     * Todo el pedido, también lo escaneado a medias (sin `pickeado_por`): el
     * empaque en curso era de este operario, nadie más lo estaba escaneando.
     */
    private function soltarPedidoActivo(): void
    {
        EmpaqueRegistro::soltar((int) $this->pedidoActivoId, (int) auth()->id());
        $this->pedidoActivoId = null;
        $this->ultimoResultado = null;
        $this->registroCache = null;
    }

    /** «▶ Siguiente pedido»: abre el primero libre de la cola, sin escanear la guía. */
    public function siguientePedido(): void
    {
        if ($this->pedidoActivoId) {
            return;
        }
        $this->enTurno = true;
        session([self::TURNO => true]);
        if (! $this->abrirSiguiente()) {
            $this->dispatch('empaque-scan', sonido: 'warn', mensaje: $this->soloProducto
                ? 'No quedan pedidos con el producto escogido: quita «🎯 Empacar solo» para seguir con la pila.'
                : 'Todavía no hay guías impresas para empacar: llegan solas cuando Aracely imprima.');

            return;
        }
        $this->dispatch('empaque-scan', sonido: $this->ultimoResultado['sonido'] ?? 'ok', mensaje: $this->tomarAvisoFiltro() . ($this->ultimoResultado['mensaje'] ?? ''));
    }

    /** Abre el siguiente libre de la cola; false si no queda ninguno. */
    private function abrirSiguiente(): bool
    {
        if ($this->abrirPrimeroDe($this->cola())) {
            return true;
        }

        // Se acabaron los pedidos del producto escogido (30-nov-2026, Samuel: «que
        //   continúe normal con los pedidos»): se quita el filtro y sigue la pila.
        if ($this->soloProducto && $this->cola()->contar((int) auth()->id()) === 0) {
            $nombre = \App\Modules\Dropi\Models\Producto::whereKey($this->soloProducto)->value('nombre');
            $this->filtrarProducto(null);
            $this->avisoFiltro = $this->soloCorte
                ? "Se acabaron los pedidos de {$nombre} en este corte: sigo con el resto del corte. "
                : "Se acabaron los pedidos de {$nombre}: sigo con la pila completa. ";

            if ($this->abrirPrimeroDe($this->cola())) {
                return true;
            }
        }

        // Se acabó el corte escogido (1-dic-2026): se quita y sigue la pila.
        if ($this->soloCorte && $this->cola()->contar((int) auth()->id()) === 0) {
            $nombre = $this->corteEscogido() ?? 'el corte';
            $this->filtrarCorte(null);
            $this->avisoFiltro = ($this->avisoFiltro ?? '') . "Se acabó {$nombre}: sigo con la pila completa. ";

            return $this->abrirPrimeroDe($this->cola());
        }

        return false;
    }

    /** Lo que se le dice al operario cuando el filtro de producto se quitó solo; se lee una vez. */
    private ?string $avisoFiltro = null;

    private function tomarAvisoFiltro(): string
    {
        $aviso = $this->avisoFiltro ?? '';
        $this->avisoFiltro = null;

        return $aviso;
    }

    /** Abre el primero libre de esta cola; false si no queda ninguno que se deje abrir. */
    private function abrirPrimeroDe(ColaDeEmpaque $cola): bool
    {
        $operario = (int) auth()->id();
        // Si otro lo toma en el mismo instante, ProcesarEscaneoEmpaque lo rechaza: se prueba con el que sigue.
        $intentados = [];
        // Sólo los primeros de la cola: con 800 impresos no se cargan todos por un clic.
        foreach ($cola->pedidos($operario, 5) as $p) {
            $intentados[] = $p->id;
            // Si uno no se deja abrir, se salta: el flujo de pedidos no se detiene por uno.
            try {
                $r = ProcesarEscaneoEmpaque::run(codigo: (string) $p->guia, pedidoActivoId: null, operarioId: $operario);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('dropi.empaque.no_abre', ['pedido_id' => $p->id, 'msg' => $e->getMessage()]);

                continue;
            }
            if ($r['tipo'] === 'pedido_abierto') {
                $this->pedidoActivoId = $r['pedido_id'];
                $this->ultimoResultado = $r;
                $this->registroCache = null;

                return true;
            }
        }

        return false;
    }

    /** El pedido de la cola que lleva el producto escaneado, abierto y con ese producto ya marcado. */
    private function abrirPorProducto(string $codigo): ?array
    {
        $codigo = strtoupper(trim($codigo)); // como ProcesarEscaneoEmpaque
        [$variante, $producto] = ProcesarEscaneoEmpaque::productoDelCodigo($codigo, soloActivos: false);
        // Con un corte escogido, primero en ese corte; si ahí no está, en toda la pila.
        $pedido = app(ColaDeEmpaque::class)->soloCorte($this->soloCorte)->siguienteCon((int) auth()->id(), $variante?->id, $producto?->id)
            ?? ($this->soloCorte ? app(ColaDeEmpaque::class)->siguienteCon((int) auth()->id(), $variante?->id, $producto?->id) : null);
        if (! $pedido) {
            return null;
        }

        $abierto = ProcesarEscaneoEmpaque::run(codigo: (string) $pedido->guia, pedidoActivoId: null, operarioId: (int) auth()->id());
        if ($abierto['tipo'] !== 'pedido_abierto') {
            return null;
        }
        $this->pedidoActivoId = $abierto['pedido_id'];
        $this->registroCache = null;
        $marcado = ProcesarEscaneoEmpaque::run(codigo: $codigo, pedidoActivoId: $this->pedidoActivoId, operarioId: (int) auth()->id());

        return ['mensaje' => "Pedido {$pedido->guia} abierto por el producto · " . $marcado['mensaje']] + $marcado + ['pedido_id' => $this->pedidoActivoId];
    }

    /** «🏷 Mis stickers de hoy»: lo que este operario empacó hoy, con su guía y sticker. */
    public function misStickers(): array
    {
        return EmpaqueRegistro::stickersDeHoy((int) auth()->id());
    }

    /**
     * «↻ Pedir guía» / «↻ Traer sticker» de un pedido ya empacado. Sólo quien lo
     * empacó, o Aracely (igual que la estación de /app).
     */
    public function pedirGuia(int $pedidoId): void
    {
        $u = auth()->user();
        $pedido = DropiPedido::find($pedidoId);
        $loEmpaco = EmpaqueRegistro::where('pedido_id', $pedidoId)
            ->where('estado', 'completado')->where('operario_id', $u->id)->exists();
        if (! $pedido || ! ($loEmpaco || $u->esAracely())) {
            Notification::make()->title('Solo quien empacó el pedido (o Aracely) puede pedir su guía.')->danger()->send();

            return;
        }
        if (! $pedido->tieneGuiaReal() && ! GenerarGuiaDropi::activa()) {
            Notification::make()->title('Este pedido no tiene guía')
                ->body('Generar la guía desde el ERP está apagado en Reglas: se genera en Dropi.')->warning()->send();

            return;
        }

        try {
            $g = GenerarGuiaDropi::make()->handle($pedido, $u->id);
        } catch (\Throwable $e) {
            Notification::make()->title('Dropi no dio la guía')->body($e->getMessage())->danger()->persistent()->send();

            return;
        }

        $g['sticker_url']
            ? Notification::make()->title("Guía {$g['guia']}: sticker listo para imprimir.")->success()->send()
            : Notification::make()->title("Guía {$g['guia']}: Dropi aún no publica el sticker, reintenta en un momento.")->warning()->send();
    }

    /**
     * Guarda una foto capturada desde la webcam.
     * Se almacena en storage/app/private/empaques (NO servida por Nginx),
     * y se sirve a Aracely/Alistador por EmpaqueFotoController.
     *
     * Valida tamaño antes del base64_decode para evitar memory bombs.
     */
    public function guardarFoto(string $dataUri): void
    {
        if (! $this->pedidoActivoId) {
            return;
        }

        if (! str_starts_with($dataUri, 'data:image/')) {
            Notification::make()->title('Formato inválido')->danger()->send();
            return;
        }

        [$meta, $b64] = explode(',', $dataUri, 2);

        // Guard rail ANTES de decodificar: base64 ≈ 4/3 del binario.
        // Aceptamos hasta 3MB de imagen → 4.1M chars de base64.
        if (strlen($b64) > 4_200_000) {
            Notification::make()->title('La foto pesa demasiado (máx 3MB)')->warning()->send();
            return;
        }

        $ext = str_contains($meta, 'jpeg') ? 'jpg' : (str_contains($meta, 'png') ? 'png' : 'webp');
        $bin = base64_decode($b64, strict: true);

        // Validación real de contenido con GD (previene binarios disfrazados de imagen)
        if (! $bin || @getimagesizefromstring($bin) === false) {
            Notification::make()->title('El archivo no es una imagen válida')->danger()->send();
            return;
        }

        // Storage privado — nunca queda accesible desde el navegador
        // Sufijo aleatorio evita colisión mismo segundo por mismo pedido
        $rel = 'empaques/emp-' . $this->pedidoActivoId . '-' . now()->format('YmdHis') . '-' . \Illuminate\Support\Str::random(6) . '.' . $ext;
        \Illuminate\Support\Facades\Storage::disk('local')->put($rel, $bin);

        // Ownership check: solo el operario que abrió el registro sobreescribe su foto
        $filas = EmpaqueRegistro::where('pedido_id', $this->pedidoActivoId)
            ->where('estado', 'en_curso')
            ->where('operario_id', auth()->id())
            ->update(['foto_path' => $rel, 'foto_at' => now()]);

        if ($filas === 0) {
            Notification::make()->title('No podés subir foto de un pedido de otro operario')->danger()->send();
            return;
        }
        $this->registroCache = null;

        $this->dispatch('empaque-scan', sonido: 'ok', mensaje: '📸 Foto guardada — ya puedes confirmar');
    }

    /**
     * Próximos pedidos pendientes por empacar (para "cola" en el UI y anuncio del siguiente).
     * @return array<int, array{id:int, guia:string, cliente:string, ciudad:string, items:int}>
     */
    public function proximosPedidos(int $limit = 5): array
    {
        // El corte en trabajo, en el orden de la pila de stickers (ColaDeEmpaque).
        return $this->cola()->pedidos((int) auth()->id(), $limit + 1)
            ->reject(fn ($p) => $p->id === $this->pedidoActivoId)
            ->take($limit)
            ->load('corte:id,numero,fecha')
            ->map(fn ($p) => [
                'id' => $p->id,
                'guia' => (string) $p->guia,
                'cliente' => (string) $p->cliente_nombre,
                'ciudad' => (string) $p->cliente_ciudad,
                'items' => $p->items->count(),
                'corte' => $p->corte ? 'Corte ' . $p->corte->numero . ' · ' . $p->corte->fecha->format('d/m') : null,
            ])
            ->toArray();
    }

    public function cancelarPedido(): void
    {
        if ($this->pedidoActivoId) {
            // Re-audit DR-α UX (SEG-M2, UX-C3) · sólo cancela si el operario
            //   ES DUEÑO del EmpaqueRegistro en_curso. Antes: cualquier
            //   Alistador cancelaba el picking de OTRO borrando su trabajo
            //   (el update de items no filtraba por `pickeado_por`).
            $miRegistro = EmpaqueRegistro::where('pedido_id', $this->pedidoActivoId)
                ->where('estado', 'en_curso')
                ->where('operario_id', auth()->id())
                ->first();

            if (! $miRegistro) {
                \Filament\Notifications\Notification::make()
                    ->title('No puedes cancelar')
                    ->body('Este empaque lo tomó otro operario.')
                    ->danger()->send();
                return;
            }

            $miRegistro->update(['estado' => 'anulado', 'fin_at' => now()]);

            // Reset SOLO de items pickeados por ESTE operario (no destruir
            //   trabajo ajeno si por alguna razón hubo picking mixto).
            \App\Modules\Dropi\Models\DropiPedidoItem::where('pedido_id', $this->pedidoActivoId)
                ->where('pickeado_por', auth()->id())
                ->update(['cantidad_pickeada' => 0, 'pickeado_at' => null, 'pickeado_por' => null]);

            \Filament\Notifications\Notification::make()
                ->title('Empaque cancelado')
                ->body('Tu picking de este pedido fue liberado. Para seguir, «▶ Empezar a empacar»; para saltarlo, «⏭ Dejar para después».')
                ->success()->send();
        }
        $this->pedidoActivoId = null;
        $this->ultimoResultado = null;
        $this->registroCache = null;

        // Cancelar también pausa el turno (27-nov-2026): en turno, la pantalla
        //   volvía a abrir el mismo pedido al instante, porque sigue siendo el
        //   primero de la fila. Quien quiera saltarlo usa «Dejar para después».
        $this->pausarTurno();
    }

    /**
     * «⏭ Dejar para después» (27-nov-2026: «hay productos que aún no tenemos
     * listos… que nos quede de última fila»): suelta el pedido como «Cancelar»
     * y lo manda al final de la pila, así la estación sigue con el siguiente.
     * Vuelve a salir cuando se acaben los demás, o antes escaneando su guía.
     */
    public function dejarParaDespues(): void
    {
        $pedidoId = $this->pedidoActivoId;
        if (! $pedidoId) {
            return;
        }
        $miRegistro = EmpaqueRegistro::where('pedido_id', $pedidoId)
            ->where('estado', 'en_curso')
            ->where('operario_id', auth()->id())
            ->first();
        if (! $miRegistro) {
            Notification::make()->title('No puedes dejarlo para después')->body('Este empaque lo tomó otro operario.')->danger()->send();

            return;
        }

        DB::transaction(function () use ($miRegistro, $pedidoId) {
            $miRegistro->update(['estado' => 'anulado', 'fin_at' => now()]);
            \App\Modules\Dropi\Models\DropiPedidoItem::where('pedido_id', $pedidoId)
                ->where('pickeado_por', auth()->id())
                ->update(['cantidad_pickeada' => 0, 'pickeado_at' => null, 'pickeado_por' => null]);
            // Al final de la pila: detrás de todo lo impreso hasta ahora.
            DropiPedido::whereKey($pedidoId)->update([
                'orden_empaque' => (int) DropiPedido::withTrashed()->max('orden_empaque') + 1,
            ]);
        });

        $guia = DropiPedido::find($pedidoId)?->guia;
        $this->pedidoActivoId = null;
        $this->ultimoResultado = null;
        $this->registroCache = null;

        $abierto = $this->enTurno && $this->abrirSiguiente();
        $this->dispatch('empaque-scan', sonido: 'ok', mensaje: "⏭ Pedido {$guia} al final de la fila."
            . ($abierto ? ' ' . $this->tomarAvisoFiltro() . 'Siguiente: ' . DropiPedido::find($this->pedidoActivoId)?->guia . '.' : ''));
    }

    public function pedidoActivo(): ?DropiPedido
    {
        if (! $this->pedidoActivoId) {
            return null;
        }

        return DropiPedido::with(['items.variante.producto.imagenes', 'items.producto.imagenes', 'items.combo', 'corte'])->find($this->pedidoActivoId);
    }

    /**
     * Registro de empaque en curso del pedido activo (foto, tiempo, operario).
     * Se cachea en memoria del componente para no golpear BD desde el Blade.
     */
    private ?EmpaqueRegistro $registroCache = null;

    public function registroActivo(): ?EmpaqueRegistro
    {
        if (! $this->pedidoActivoId) {
            return null;
        }
        if ($this->registroCache) {
            return $this->registroCache;
        }
        return $this->registroCache = EmpaqueRegistro::where('pedido_id', $this->pedidoActivoId)
            ->where('estado', 'en_curso')
            ->latest('inicio_at')
            ->first();
    }

    public function metricas(): array
    {
        $hoy = today();
        $miHoy = EmpaqueRegistro::where('operario_id', auth()->id())
            ->where('estado', 'completado')
            ->whereDate('fin_at', $hoy)
            ->get();

        $promedio = $miHoy->avg('duracion_segundos') ?? 0;

        return [
            'mis_empaques_hoy' => $miHoy->count(),
            'promedio_seg' => (int) $promedio,
            'promedio_display' => $promedio > 0 ? gmdate('i:s', (int) $promedio) : '—',
            'mejor_tiempo_seg' => (int) ($miHoy->min('duracion_segundos') ?? 0),
        ];
    }

    public function ranking(): array
    {
        return DB::table('empaques_registro')
            ->join('users', 'users.id', '=', 'empaques_registro.operario_id')
            ->whereDate('fin_at', today())
            ->where('estado', 'completado')
            ->selectRaw('users.name, COUNT(*) as total, AVG(duracion_segundos) as prom')
            ->groupBy('users.id', 'users.name')
            ->orderByDesc('total')
            ->limit(5)
            ->get()
            ->map(fn ($r) => [
                'nombre' => $r->name,
                'total' => (int) $r->total,
                'prom' => (int) ($r->prom ?? 0),
            ])
            ->toArray();
    }

}
