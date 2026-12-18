<?php

/**
 * 5-dic-2026 (Lahida): Great Baby compra y vende cada pieza suelta (casco,
 * rodillera…) y en Dropi las vende en combo. El combo se arma con piezas del
 * ERP: el pedido se parte en sus piezas, que son las que se recogen, se
 * escanean y salen del inventario, y el stock del combo para Dropi es el de la
 * pieza más escasa (500, 300 y 200 dan 200 combos).
 */

use App\Modules\Dropi\Actions\CambiarVarianteAlEmpacar;
use App\Modules\Dropi\Actions\PartirComboEnPiezas;
use App\Modules\Dropi\Actions\ProcesarEscaneoEmpaque;
use App\Modules\Dropi\Actions\SincronizarPedidosDropi;
use App\Modules\Dropi\Actions\VincularProductoDropi;
use App\Modules\Dropi\DTOs\ItemDropiDTO;
use App\Modules\Dropi\DTOs\PedidoDropiDTO;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiPedidoItem;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Modules\Dropi\Services\CombosDropi;
use App\Modules\Dropi\Services\SalidaInventarioDropi;
use App\Modules\Dropi\Support\RecoleccionDelCorte;
use App\Support\Reglas;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('Requiere MySQL.');
    }
    Queue::fake();
    Reglas::set('empaque.foto_obligatoria', '0');
    $this->operario = App\Models\User::factory()->create();

    $this->venta = InventarioUbicacion::create(['codigo' => 'BOD-VENTA', 'nombre' => 'Bodega venta', 'activa' => true, 'categoria' => 'venta']);

    // Las piezas como se compran: un casco sin colores y una rodillera azul.
    $this->casco = Producto::create(['referencia' => 'CASCO-1', 'nombre' => 'Casco protector', 'desglose_stock' => false, 'activo' => true, 'precio_proveedor' => 20000]);
    $rodillera = Producto::create(['referencia' => 'ROD-1', 'nombre' => 'Rodillera de gateo', 'desglose_stock' => true, 'activo' => true, 'precio_proveedor' => 10000]);
    $this->rodillera = ProductoVariante::create(['producto_id' => $rodillera->id, 'color_codigo' => 'AZU', 'color_nombre' => 'Azul', 'codigo_barras' => 'ROD-1-AZU']);

    // Como está hoy en prod: el combo de Dropi vinculado a un producto «combo» del ERP.
    $this->productoCombo = Producto::create(['referencia' => 'DROPI-2023377', 'nombre' => 'COMBO CASCO + RODILLERA', 'desglose_stock' => false, 'activo' => true]);
    VincularProductoDropi::make()->aProducto('DV-9001', $this->productoCombo->id);

    $this->stock = function (int $casco, int $rodillera) {
        InventarioMovimiento::create(['producto_id' => $this->casco->id, 'ubicacion_id' => $this->venta->id, 'tipo' => 'entrada_compra', 'cantidad' => $casco, 'costo_unit' => 8000]);
        InventarioMovimiento::create(['variante_id' => $this->rodillera->id, 'ubicacion_id' => $this->venta->id, 'tipo' => 'entrada_compra', 'cantidad' => $rodillera, 'costo_unit' => 4000]);
    };
    $this->receta = fn () => app(CombosDropi::class)->guardarReceta('DV-9001', [
        ['destino' => 'p:' . $this->casco->id, 'cantidad' => 1],
        ['destino' => 'v:' . $this->rodillera->id, 'cantidad' => 2],
    ], $this->operario->id);
});

function comboPedido(string $orden, int $cantidad = 1, float $precio = 50000, ?string $color = 'NIÑO'): DropiPedido
{
    app(SincronizarPedidosDropi::class)->importarPedidos([new PedidoDropiDTO(
        guia: "G-{$orden}", dropiOrdenId: $orden, transportadora: 'ENVIA', tienda: 'T', vendedorNombre: 'V',
        vendedorIdentificacion: null, clienteNombre: 'Ana', clienteDoc: null, clienteTelefono: null,
        clienteDireccion: null, clienteCiudad: 'BOGOTA', clienteDepto: null, estadoDropi: 'sin_estado',
        montoEsperadoProveedor: $precio * $cantidad, montoClienteFinal: null, gananciaVendedor: null, fleteTransportadora: null,
        items: [new ItemDropiDTO('DV-9001', $cantidad, $precio, 'COMBO CASCO + RODILLERA', $color)],
        creadoAt: CarbonImmutable::parse('2026-12-05 09:00'),
    )]);

    return DropiPedido::where('dropi_orden_id', $orden)->with('items')->firstOrFail();
}

function lineasTodas(DropiPedido $p)
{
    return DropiPedidoItem::withoutGlobalScope(DropiPedidoItem::SCOPE_SIN_LINEA_COMBO)->where('pedido_id', $p->id)->orderBy('id')->get();
}

it('reparte el precio del combo entre las piezas sin perder centavos', function () {
    // Casco 20.000 ×1 y rodillera 10.000 ×2: mitad y mitad de 50.000.
    expect(PartirComboEnPiezas::repartirPrecio(50000, [['por_combo' => 1, 'peso' => 20000], ['por_combo' => 2, 'peso' => 10000]]))
        ->toBe([25000.0, 12500.0]);

    $u = PartirComboEnPiezas::repartirPrecio(10000, [['por_combo' => 1, 'peso' => 0], ['por_combo' => 1, 'peso' => 0], ['por_combo' => 1, 'peso' => 0]]);
    expect(round($u[0] + $u[1] + $u[2], 2))->toBe(10000.0);
});

it('el sync parte el combo en sus piezas: la línea de Dropi queda escondida y las piezas valen lo mismo', function () {
    ($this->stock)(10, 10);
    ($this->receta)();
    $p = comboPedido('9101', 2);

    $piezas = $p->items->sortBy('id')->values();
    expect($piezas)->toHaveCount(2)
        ->and($piezas[0]->producto_id)->toBe($this->casco->id)
        ->and($piezas[0]->cantidad)->toBe(2)
        ->and($piezas[1]->variante_id)->toBe($this->rodillera->id)
        ->and($piezas[1]->cantidad)->toBe(4)
        ->and(round($piezas->sum(fn ($i) => $i->subtotal()), 2))->toBe(100000.0)
        ->and($p->estado)->toBe(EstadoPedidoDropi::Pending);

    $combo = lineasTodas($p)->firstWhere('es_combo', true);
    expect($combo->sku_dropi)->toBe('DV-9001')
        ->and($combo->cantidad)->toBe(2)
        ->and($combo->variante_id)->toBeNull()
        ->and($combo->producto_id)->toBeNull()
        ->and($piezas->pluck('combo_de_id')->unique()->all())->toBe([$combo->id]);

    // Volver a sincronizar no duplica nada.
    comboPedido('9101', 2);
    expect(lineasTodas($p))->toHaveCount(3);

    // Dropi cambia la cantidad antes de alistar: las piezas se rearman.
    $p = comboPedido('9101', 3);
    expect($p->items->sortBy('id')->pluck('cantidad')->all())->toBe([3, 6])
        ->and(lineasTodas($p))->toHaveCount(3);
});

it('si falta una pieza el pedido queda pendiente por inventario aunque la otra alcance', function () {
    ($this->stock)(10, 3); // 1 combo pide 2 rodilleras: alcanza para 1, no para 2
    ($this->receta)();

    expect(comboPedido('9102', 1)->estado)->toBe(EstadoPedidoDropi::Pending)
        ->and(comboPedido('9103', 2)->estado)->toBe(EstadoPedidoDropi::PendienteInventario);
});

it('al empacar sale cada pieza del inventario, no el producto «combo»', function () {
    ($this->stock)(10, 10);
    ($this->receta)();
    $p = comboPedido('9104', 2);

    $p->transicionar(EstadoPedidoDropi::Alistando, 'manual', $this->operario->id);
    $p->transicionar(EstadoPedidoDropi::Empacado, 'manual', $this->operario->id);

    $egresos = InventarioMovimiento::where('referencia_tipo', SalidaInventarioDropi::EGRESO)->get();
    expect((int) $egresos->where('producto_id', $this->casco->id)->whereNull('variante_id')->sum('cantidad'))->toBe(-2)
        ->and((int) $egresos->where('variante_id', $this->rodillera->id)->sum('cantidad'))->toBe(-4)
        ->and($egresos->where('producto_id', $this->productoCombo->id)->isEmpty())->toBeTrue()
        ->and(SalidaInventarioDropi::unidadesDescontables($p->fresh()))->toBe(6);
});

function abrirComboEnEmpaque(DropiPedido $p, $operario): void
{
    $corte = DropiCorte::create(['fecha' => now()->toDateString(), 'numero' => DropiCorte::max('numero') + 1]);
    DropiPedido::whereKey($p->id)->update(['corte_id' => $corte->id, 'guia_impresa_at' => now()]);
    $abrir = ProcesarEscaneoEmpaque::run(codigo: $p->guia, pedidoActivoId: null, operarioId: $operario->id);
    expect($abrir['tipo'])->toBe('pedido_abierto');
}

it('en empaque una sola pieza escaneada completa el combo entero (7-dic, Combo de Sensorial)', function () {
    ($this->stock)(10, 10);
    ($this->receta)();
    $p = comboPedido('9105', 1);
    abrirComboEnEmpaque($p, $this->operario);

    $casco = ProcesarEscaneoEmpaque::run(codigo: 'CASCO-1', pedidoActivoId: $p->id, operarioId: $this->operario->id);

    expect($casco['tipo'])->toBe('variante_marcada')
        ->and($casco['mensaje'])->toContain('COMBO CASCO + RODILLERA')
        ->and($casco['mensaje'])->toContain('mete: Casco protector, 2 Rodillera de gateo')
        ->and($p->items()->get()->every(fn ($i) => $i->cantidad_pickeada === $i->unidadesErp()))->toBeTrue()
        ->and((int) App\Modules\Dropi\Models\EmpaqueRegistro::where('pedido_id', $p->id)->where('estado', 'en_curso')->value('items_escaneados'))->toBe(3);

    // Otra pieza del mismo combo ya no suma: avisa que está completo.
    $rod = ProcesarEscaneoEmpaque::run(codigo: 'ROD-1-AZU', pedidoActivoId: $p->id, operarioId: $this->operario->id);
    expect($rod['tipo'])->toBe('variante_ya_marcada')
        ->and($rod['mensaje'])->toContain('ya está completo (1/1)');
});

it('con 2 combos en el pedido se escanea una pieza por combo, cualquiera', function () {
    ($this->stock)(10, 10);
    ($this->receta)();
    $p = comboPedido('9106', 2);
    abrirComboEnEmpaque($p, $this->operario);

    $uno = ProcesarEscaneoEmpaque::run(codigo: 'ROD-1-AZU', pedidoActivoId: $p->id, operarioId: $this->operario->id);
    $piezas = $p->items()->orderBy('id')->get();
    expect($uno['mensaje'])->toContain('(1/2)')->and($uno['mensaje'])->toContain('faltan 1 combo')
        ->and($piezas->pluck('cantidad_pickeada')->all())->toBe([1, 2]);

    $dos = ProcesarEscaneoEmpaque::run(codigo: 'CASCO-1', pedidoActivoId: $p->id, operarioId: $this->operario->id);
    expect($dos['tipo'])->toBe('variante_marcada')->and($dos['mensaje'])->toContain('(2/2)')
        ->and($p->items()->get()->every(fn ($i) => $i->cantidad_pickeada === $i->unidadesErp()))->toBeTrue();

    $tres = ProcesarEscaneoEmpaque::run(codigo: 'CASCO-1', pedidoActivoId: $p->id, operarioId: $this->operario->id);
    expect($tres['tipo'])->toBe('variante_ya_marcada');
});

it('lo que no es pieza del combo no entra solo: pregunta en lugar de qué pieza va, y sale del inventario lo que se envió (16-dic)', function () {
    ($this->stock)(10, 10);
    ($this->receta)();
    $p = comboPedido('9107', 1);
    abrirComboEnEmpaque($p, $this->operario);
    $otro = Producto::create(['referencia' => 'OTRO-1', 'nombre' => 'Casco de reemplazo', 'desglose_stock' => false, 'activo' => true]);
    InventarioMovimiento::create(['producto_id' => $otro->id, 'ubicacion_id' => $this->venta->id, 'tipo' => 'entrada_compra', 'cantidad' => 5, 'costo_unit' => 8000]);

    $r = ProcesarEscaneoEmpaque::run(codigo: 'OTRO-1', pedidoActivoId: $p->id, operarioId: $this->operario->id);
    expect($r['tipo'])->toBe('escoger_reemplazo')
        ->and($r['opciones'])->toHaveCount(2)
        ->and($r['opciones'][0]['combo'])->toBeTrue()
        ->and($p->items()->sum('cantidad_pickeada'))->toBe(0);

    $pieza = $p->items()->where('producto_id', $this->casco->id)->first();
    expect(CambiarVarianteAlEmpacar::run($p->id, $pieza->id, null, $this->operario->id, $otro->id)['ok'])->toBeTrue();

    // Un escaneo completa el combo, con la pieza que sí va en la bolsa.
    $marcado = ProcesarEscaneoEmpaque::run(codigo: 'OTRO-1', pedidoActivoId: $p->id, operarioId: $this->operario->id);
    expect($marcado['tipo'])->toBe('variante_marcada')
        ->and($marcado['mensaje'])->toContain('mete: Casco de reemplazo, 2 Rodillera de gateo');

    $p->fresh()->transicionar(EstadoPedidoDropi::Empacado, 'manual', $this->operario->id);
    $egresos = InventarioMovimiento::where('referencia_tipo', SalidaInventarioDropi::EGRESO)->get();
    expect((int) $egresos->where('producto_id', $otro->id)->sum('cantidad'))->toBe(-1)
        ->and((int) $egresos->where('variante_id', $this->rodillera->id)->sum('cantidad'))->toBe(-2)
        ->and($egresos->where('producto_id', $this->casco->id)->isEmpty())->toBeTrue();
});

it('deshacer el cambio de una pieza devuelve la pieza y deja el combo entero en cero (18-dic)', function () {
    ($this->stock)(10, 10);
    ($this->receta)();
    $p = comboPedido('9110', 1);
    abrirComboEnEmpaque($p, $this->operario);
    $otro = Producto::create(['referencia' => 'OTRO-2', 'nombre' => 'Casco de reemplazo', 'desglose_stock' => false, 'activo' => true]);
    $pieza = $p->items()->where('producto_id', $this->casco->id)->first();
    CambiarVarianteAlEmpacar::run($p->id, $pieza->id, null, $this->operario->id, $otro->id);
    ProcesarEscaneoEmpaque::run(codigo: 'OTRO-2', pedidoActivoId: $p->id, operarioId: $this->operario->id);
    expect((int) $p->items()->sum('cantidad_pickeada'))->toBe(3);

    expect(App\Modules\Dropi\Actions\DeshacerCambioAlEmpacar::run($p->id, $pieza->id, $this->operario->id)['ok'])->toBeTrue()
        ->and($pieza->fresh()->producto_id)->toBe($this->casco->id)
        ->and((int) $p->items()->sum('cantidad_pickeada'))->toBe(0)
        ->and($p->items()->whereNotNull('pickeado_at')->count())->toBe(0)
        ->and((int) App\Modules\Dropi\Models\EmpaqueRegistro::where('pedido_id', $p->id)->where('estado', 'en_curso')->value('items_escaneados'))->toBe(0);
});

it('la lista de recolección pide las piezas, no el combo', function () {
    ($this->stock)(10, 10);
    ($this->receta)();
    $p1 = comboPedido('9106', 1);
    $p2 = comboPedido('9107', 2);

    $grupos = collect(app(RecoleccionDelCorte::class)->totalesDe(collect([$p1, $p2])));
    expect($grupos->pluck('total_unidades', 'producto')->all())->toBe([
        'Rodillera de gateo' => 6,
        'Casco protector' => 3,
    ]);
});

it('la recolección dice el color que pidieron en el combo, sin partir los totales (18-dic, gimnasios)', function () {
    ($this->stock)(20, 20);
    ($this->receta)();
    $pedidos = collect([
        comboPedido('9121', 1, color: 'ROSADO'), comboPedido('9122', 2, color: 'Rosado'),
        comboPedido('9123', 1, color: 'VERDE LIMON'), comboPedido('9124', 1, color: null),
    ]);
    $suelto = DropiPedido::find($pedidos[0]->id);
    $suelto->items()->create(['sku_dropi' => 'DV-CASCO', 'producto_nombre' => 'Casco', 'variacion' => 'ROJO', 'cantidad' => 1, 'precio_proveedor_unit' => 1, 'producto_id' => $this->casco->id]);
    $pedidos[0] = $suelto->fresh('items');

    $grupos = app(RecoleccionDelCorte::class)->totalesDe($pedidos);
    $casco = $grupos['PZ-p' . $this->casco->id];
    expect($casco['total_unidades'])->toBe(5)
        ->and($casco['pedidos'])->toBe(4)
        ->and($casco['del_combo'])->toBe('3 ROSADO · 1 VERDE LIMON · 1 sin color')
        // La pieza con su propio color lo conserva, y se cuentan sus unidades.
        ->and($grupos['PZ-v' . $this->rodillera->id]['variante'])->toBe('Azul')
        ->and($grupos['PZ-v' . $this->rodillera->id]['del_combo'])->toBe('6 ROSADO · 2 VERDE LIMON · 2 sin color')
        // Lo que no es de un combo sigue igual.
        ->and($grupos['DV-CASCO']['del_combo'])->toBe('')
        ->and($grupos['DV-CASCO']['variante'])->toBe('ROJO');

    $sinColor = app(RecoleccionDelCorte::class)->totalesDe(collect([$pedidos[3]]));
    expect($sinColor['PZ-p' . $this->casco->id]['del_combo'])->toBe('');

    $filas = array_map(fn ($f) => $f + ['marcada' => false, 'faltan' => 0], array_values($grupos));
    $hoja = view('dropi.pdf.recoleccion', ['corte' => null, 'titulo' => 'Prueba', 'filas' => $filas, 'unidades' => 1, 'generado' => now()])->render();
    expect($hoja)->toContain('Del combo:')->toContain('3 ROSADO · 1 VERDE LIMON · 1 sin color');
});

it('armar el combo parte los pedidos que no se han alistado y deja quietos los que ya se alistan', function () {
    ($this->stock)(10, 10);
    $antes = comboPedido('9108', 1);   // entró cuando el combo era un producto
    $alistando = comboPedido('9109', 1);
    $alistando->transicionar(EstadoPedidoDropi::Alistando, 'manual', $this->operario->id);
    expect($antes->items->sole()->producto_id)->toBe($this->productoCombo->id);

    $r = ($this->receta)();

    expect($r['lineas'])->toBe(1)
        ->and($antes->fresh()->items->pluck('sku_dropi')->sort()->values()->all())->toBe(['PZ-p' . $this->casco->id, 'PZ-v' . $this->rodillera->id])
        ->and($alistando->fresh()->items->sole()->producto_id)->toBe($this->productoCombo->id);

    // Quitar las piezas deja de ser combo: vuelve al producto vinculado.
    app(CombosDropi::class)->guardarReceta('DV-9001', [], $this->operario->id);
    expect($antes->fresh()->items->sole()->producto_id)->toBe($this->productoCombo->id)
        ->and(lineasTodas($antes))->toHaveCount(1);
});

it('armar el combo saca de «pendiente por inventario» lo que ya alcanza con las piezas', function () {
    ($this->stock)(10, 10);
    $p = comboPedido('9110', 1); // el producto «combo» no tiene stock en el ERP
    expect($p->estado)->toBe(EstadoPedidoDropi::PendienteInventario);

    $r = ($this->receta)();
    expect($r['pedidos_liberados'])->toBe(1)
        ->and($p->fresh()->estado)->toBe(EstadoPedidoDropi::Pending);
});

it('el stock del combo es el de la pieza más escasa, menos lo que piden los pedidos sin empacar', function () {
    ($this->stock)(5, 7); // 5 cascos, 7 rodilleras de a 2 → 3 combos
    ($this->receta)();
    $combos = app(CombosDropi::class);
    expect($combos->stockCalculado('DV-9001'))->toBe(3)
        ->and($combos->stockCalculado('DV-OTRO'))->toBeNull();

    comboPedido('9111', 1); // aparta 1 casco y 2 rodilleras
    expect(app(CombosDropi::class)->stockCalculado('DV-9001'))->toBe(2);

    $plan = app(CombosDropi::class)->plan(['productos' => [[
        'id' => 2023377, 'nombre' => 'COMBO CASCO + RODILLERA',
        'variaciones' => [
            ['llave' => 'DV-9001', 'variacion' => 'NIÑO', 'variacion_id' => 9001, 'stock' => 1],
            ['llave' => 'DV-9002', 'variacion' => 'NIÑA', 'variacion_id' => 9002, 'stock' => 0],
        ],
    ]]]);
    expect($plan)->toHaveCount(1)
        ->and($plan[0])->toMatchArray(['llave' => 'DV-9001', 'en_dropi' => 1, 'calculado' => 2]);
});

it('una pieza que ya no existe no deja guardar la receta', function () {
    expect(fn () => app(CombosDropi::class)->guardarReceta('DV-9001', [['destino' => 'p:999999', 'cantidad' => 1]], null))
        ->toThrow(DomainException::class);
});

it('«Armar combo» en Mis productos guarda las mismas piezas para todos los colores y muestra el combo', function () {
    Illuminate\Support\Facades\Storage::fake('local');
    $this->seed(\Database\Seeders\PermisosSeeder::class);
    Filament\Facades\Filament::setCurrentPanel('admin');
    $u = App\Models\User::factory()->create();
    $u->givePermissionTo([App\Auth\Permisos::permiso('dropi_mis_productos'), App\Auth\Permisos::permiso('dropi_productos')]);
    $this->actingAs($u);

    Illuminate\Support\Facades\Storage::disk('local')->put(App\Modules\Dropi\Services\CatalogoDropi::FOTO, json_encode([
        'leido_at' => now()->toIso8601String(),
        'productos' => [App\Modules\Dropi\Services\CatalogoDropi::resumir(
            ['id' => 2023377, 'name' => 'COMBO GATEO TAPETE, CASCO + RODILLERA', 'type' => 'VARIABLE', 'sku' => null, 'warehouse_product' => [],
             'variations' => [
                 ['id' => 9001, 'sale_price' => '50000', 'attribute_values' => [['value' => 'NIÑO']], 'warehouse_product_variation' => [['stock' => 1]]],
                 ['id' => 9002, 'sale_price' => '50000', 'attribute_values' => [['value' => 'NIÑA']], 'warehouse_product_variation' => [['stock' => 0]]],
             ]]
        )],
    ]));

    $pagina = Livewire\Livewire::test(App\Modules\Dropi\Filament\Pages\MisProductosDropi::class)
        ->assertSee('Armar combo con piezas');

    $pagina->callAction('armarCombo', data: [
        'mismas' => true,
        'todas' => [
            ['destino' => 'p:' . $this->casco->id, 'cantidad' => 1],
            ['destino' => 'v:' . $this->rodillera->id, 'cantidad' => 2],
        ],
    ], arguments: ['producto' => 2023377])->assertHasNoActionErrors();

    foreach (['DV-9001', 'DV-9002'] as $llave) {
        expect(App\Modules\Dropi\Models\DropiComboPieza::where('sku_dropi', $llave)->orderBy('id')->pluck('cantidad')->all())->toBe([1, 2]);
    }
    Livewire\Livewire::test(App\Modules\Dropi\Filament\Pages\MisProductosDropi::class)
        ->assertSee('Combo: 1× Casco protector + 2× Rodillera de gateo · Azul')
        ->assertSee('Cambiar piezas del combo');
});
