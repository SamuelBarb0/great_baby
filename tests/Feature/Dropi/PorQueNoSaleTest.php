<?php

/**
 * «¿Por qué no sale?» (14-dic-2026): los casos por los que el equipo le escribía
 * a Samuel —GB-019 en Dropi y sin ficha, GB-014 con otra referencia, la guitarra
 * comprada sin color, el pedido sin corte— explicados en el ERP y con su botón.
 */

use App\Models\User;
use App\Modules\Compras\Enums\EstadoOrdenCompra;
use App\Modules\Compras\Models\OrdenCompra;
use App\Modules\Compras\Models\OrdenCompraItem;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Models\Contacto;
use App\Modules\Dropi\Enums\CategoriaUbicacion;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Filament\Pages\NuevaOrdenCompraDropi;
use App\Modules\Dropi\Filament\Pages\PorQueNoSaleDropi;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiPedidoItem;
use App\Modules\Dropi\Models\DropiVinculoProducto;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Modules\Dropi\Services\CatalogoDropi;
use App\Modules\Dropi\Services\PorQueNoSale;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('Requiere MySQL.');
    }
    Queue::fake();
    Http::preventStrayRequests();
    Storage::fake('local');
    Cache::flush();
    // El rol antes de sembrar: los permisos se reparten a los que ya existen.
    Role::firstOrCreate(['name' => 'Alistador', 'guard_name' => 'web']);
    $this->seed(\Database\Seeders\PermisosSeeder::class);
    Filament::setCurrentPanel('admin');
    $this->aracely = User::factory()->create();
    $this->aracely->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $this->rack = InventarioUbicacion::create(['codigo' => 'R3-S2-N1', 'nombre' => 'Rack 3', 'categoria' => CategoriaUbicacion::Venta, 'activa' => true]);
});

/** Lo que el ERP guardó de Dropi: la foto (con stock) y el índice (todo lo visto). */
function pqDropi(array $foto, array $indice = [], ?string $completoAt = null): void
{
    $ahora = now()->toIso8601String();
    Storage::disk('local')->put(CatalogoDropi::FOTO, json_encode(['leido_at' => $ahora, 'productos' => $foto]));
    Storage::disk('local')->put(CatalogoDropi::INDICE, json_encode([
        'actualizado_at' => $ahora, 'completo_at' => $completoAt ?? now()->subDay()->toIso8601String(),
        'productos' => collect([...$foto, ...$indice])->mapWithKeys(fn ($p) => [$p['id'] => [
            'id' => $p['id'], 'nombre' => $p['nombre'], 'sku' => $p['sku'], 'llaves' => array_column($p['llaves'], 'llave'),
            'ficha' => $p, 'visto_at' => $p['visto_at'] ?? $ahora, 'nuevo' => false,
        ]])->all(),
    ]));
}

/** Un producto de Dropi como lo deja CatalogoDropi::resumir(); $colores: variación => [nombre, stock]. */
function pqProductoDropi(int $id, ?string $sku, string $nombre, array $colores, array $mas = []): array
{
    return $mas + [
        'id' => $id, 'nombre' => $nombre, 'tipo' => 'VARIABLE', 'sku' => $sku, 'sku_valido' => filled($sku), 'privado' => false, 'categorias' => [], 'descripcion' => null,
        'llaves' => array_map(fn ($vid, $c) => ['llave' => "DV-{$vid}", 'variacion_id' => $vid, 'variacion' => $c[0], 'precio' => 30000.0, 'stock' => $c[1]], array_keys($colores), $colores),
    ];
}

/** Un producto por colores, con lo que hay de cada uno en el rack y vinculado a Dropi. */
function pqProducto(string $ref, string $nombre, array $colores, int $llave): Producto
{
    $p = Producto::create(['referencia' => $ref, 'nombre' => $nombre, 'desglose_stock' => true, 'activo' => true]);
    foreach ($colores as $color => $hay) {
        $v = ProductoVariante::create(['producto_id' => $p->id, 'color_codigo' => mb_substr($color, 0, 3), 'color_nombre' => $color, 'codigo_barras' => "{$ref}-{$color}"]);
        DropiVinculoProducto::create(['sku_dropi' => 'DV-'.$llave++, 'variante_id' => $v->id, 'producto_nombre' => $nombre, 'variacion' => $color]);
        if ($hay) {
            InventarioMovimiento::create(['variante_id' => $v->id, 'ubicacion_id' => test()->rack->id, 'tipo' => 'entrada_compra', 'cantidad' => $hay, 'costo_unit' => 8000]);
        }
    }

    return $p;
}

function pqPedido(string $guia, string $orden, EstadoPedidoDropi $estado, array $mas = [], ?ProductoVariante $v = null, int $cantidad = 1): DropiPedido
{
    $p = DropiPedido::create(['guia' => $guia, 'dropi_orden_id' => $orden, 'transportadora' => 'ENVIA', 'cliente_nombre' => 'Ana Ruiz', 'monto_esperado_proveedor' => 1000, 'dropi_creado_at' => now()]);
    DropiPedido::whereKey($p->id)->update(['estado' => $estado->value] + $mas);
    if ($v) {
        DropiPedidoItem::create(['pedido_id' => $p->id, 'sku_dropi' => "PQ-{$v->id}", 'variante_id' => $v->id, 'cantidad' => $cantidad, 'precio_proveedor_unit' => 1000]);
    }
    DB::table('dropi_web_huellas')->insert(['dropi_orden_id' => $orden, 'estatus_dropi' => 'GUIA_GENERADA', 'huella' => '', 'sincronizado_at' => now()]);

    return $p->fresh();
}

/** Todo lo que dice de un texto, y los botones que ofrece. */
function pqDice(string $texto): array
{
    $h = collect(app(PorQueNoSale::class)->explicar($texto))->flatMap(fn ($c) => $c['hallazgos']);

    return [$h->map(fn ($x) => $x['que'].' '.$x['hacer'])->implode("\n"), $h->pluck('boton')->filter()->values()->all()];
}

it('GB-019: está en Dropi en cero y sin ficha, y desde ahí mismo se crea con sus colores', function () {
    // De los viejos: ya estaba cuando se leyó el catálogo completo, así que no se crea solo.
    pqDropi([], [pqProductoDropi(90, 'GB-019', 'BICICLETA DE PEDALES', [901 => ['Rojo', 0], 902 => ['Azul', 0]])]);

    [$dice, $botones] = pqDice('gb-019');
    expect($dice)->toContain('no tiene ficha en el ERP')->toContain('En Dropi está en cero')
        ->and($botones)->toContain('crear_ficha');

    $this->actingAs($this->aracely);
    Livewire::test(PorQueNoSaleDropi::class, ['buscar' => 'GB-019'])
        ->assertSee('BICICLETA DE PEDALES')
        ->callAction('crearFicha', arguments: ['dropi_id' => 90, 'nombre' => 'BICICLETA DE PEDALES'])
        ->assertNotified('«BICICLETA DE PEDALES» ya está en el ERP')
        ->assertSee('no hay ni una unidad');

    expect(Producto::where('referencia', 'GB-019')->firstOrFail()->variantes()->orderBy('id')->pluck('color_nombre')->all())->toBe(['Rojo', 'Azul']);
});

it('lo archivado en Dropi no ofrece crear la ficha, ni se deja crear', function () {
    pqDropi([], [pqProductoDropi(91, 'VIEJO-1', 'Coche viejo', [911 => ['Rojo', 0]], ['visto_at' => now()->subMonth()->toIso8601String()])]);

    [$dice, $botones] = pqDice('VIEJO-1');
    expect($dice)->toContain('Dropi ya no lo muestra')->and($botones)->not->toContain('crear_ficha');

    $this->actingAs($this->aracely);
    Livewire::test(PorQueNoSaleDropi::class)->callAction('crearFicha', arguments: ['dropi_id' => 91, 'nombre' => 'Coche viejo'])->assertNotified('No se creó');
    expect(Producto::where('referencia', 'VIEJO-1')->exists())->toBeFalse();
});

it('un combo sin armar manda a armarlo con piezas, no a crear una ficha', function () {
    pqDropi([pqProductoDropi(92, 'AND-1 + 25-2', 'Asiento entrenador + panti', [921 => ['Rosa', 4]])]);

    [$dice, $botones] = pqDice('AND-1 + 25-2');
    expect($dice)->toContain('parece un combo')->and($botones)->toBe(['mis_productos']);
});

it('la referencia de Dropi que en el ERP se llama distinto dice cómo buscarla en la compra', function () {
    $p = pqProducto('DROPI-77', 'Monopatín', ['Rosa' => 5], 771);
    pqDropi([pqProductoDropi(77, 'BICI-003', 'Monopatín', [771 => ['Rosa', 5]])]);

    [$dice] = pqDice('BICI-003');
    expect($dice)->toContain('«BICI-003» en el ERP está como DROPI-77')->and($p->fresh()->referencia)->toBe('DROPI-77');
});

it('GB-014: avisa cuando la misma referencia es de un producto en el ERP y de otro en Dropi', function () {
    pqProducto('GB-014', 'Patineta panda', ['Negro' => 5], 141);
    pqProducto('OTRO-1', 'Monopatín astronauta', ['Azul' => 5], 151);
    pqDropi([pqProductoDropi(14, 'X-1', 'Patineta panda', [141 => ['Negro', 5]]), pqProductoDropi(15, 'GB-014', 'Monopatín astronauta', [151 => ['Azul', 5]])]);

    expect(pqDice('GB-014')[0])->toContain('En Dropi la referencia GB-014 es de otro producto: «Monopatín astronauta»');
});

it('CH1327: si Dropi tiene la referencia repetida lo dice, sin acusar al producto correcto', function () {
    pqProducto('CH1327', 'Set bloques', ['Verde' => 5], 161);
    pqProducto('OTRO-2', 'Set magnéticos X2', ['Azul' => 5], 171);
    pqDropi([pqProductoDropi(16, 'CH1327', 'Set bloques', [161 => ['Verde', 5]]), pqProductoDropi(17, 'CH1327', 'Set magnéticos X2', [171 => ['Azul', 5]])]);

    expect(pqDice('CH1327')[0])->toContain('está repetida: también la tiene «Set magnéticos X2»')->not->toContain('es de otro producto');
});

it('un combo que ya tiene ficha no se manda a comprar: sin piezas, a armarlo; con piezas, a mirarlas', function () {
    $combo = Producto::create(['referencia' => 'CAR + GUI', 'nombre' => 'caracol + guitarra', 'desglose_stock' => false, 'activo' => true]);
    DropiVinculoProducto::create(['sku_dropi' => 'DV-181', 'producto_id' => $combo->id, 'producto_nombre' => 'caracol + guitarra']);
    $pieza = pqProducto('GUI-9', 'Guitarra', ['Azul' => 4], 191);
    pqDropi([pqProductoDropi(18, 'CAR + GUI', 'caracol + guitarra', [181 => [null, 4]])]);

    [$dice, $botones] = pqDice('CAR + GUI');
    expect($dice)->toContain('no sabe qué piezas lleva')->and($botones)->toBe(['mis_productos']);

    app(App\Modules\Dropi\Services\CombosDropi::class)->guardarReceta('DV-181', [['destino' => 'v:'.$pieza->variantes()->first()->id, 'cantidad' => 1]], $this->aracely->id);
    [$dice, $botones] = pqDice('CAR + GUI');
    expect($dice)->toContain('Es un combo armado')->toContain('Lleva Guitarra (GUI-9)')->and($botones)->toBe(['explicar']);
});

it('un producto sano dice cuánto hay y en qué rack, sin inventar problemas', function () {
    pqProducto('SANO-1', 'Piano', ['Azul' => 6, 'Rosa' => 4], 200);
    pqDropi([pqProductoDropi(20, 'SANO-1', 'Piano', [200 => ['Azul', 6], 201 => ['Rosa', 4]])]);

    $casos = app(PorQueNoSale::class)->explicar('SANO-1');
    expect($casos)->toHaveCount(1)
        ->and($casos[0]['hallazgos'])->toHaveCount(1)
        ->and($casos[0]['hallazgos'][0]['tono'])->toBe('verde')
        ->and($casos[0]['hallazgos'][0]['que'])->toBe('Está bien: hay 10 para vender, en R3-S2-N1.')
        ->and($casos[0]['colores'])->toBe([
            ['color' => 'Azul', 'hay' => 6, 'pedidas' => 0, 'dropi' => 6],
            ['color' => 'Rosa', 'hay' => 4, 'pedidas' => 0, 'dropi' => 4],
        ]);
});

it('explica lo comprado sin color, lo guardado donde no se vende y la orden sin recibir', function () {
    $p = pqProducto('GUIT-1', 'Guitarra', ['Café' => 0], 300);
    $almacen = InventarioUbicacion::create(['codigo' => 'PRESTADO', 'nombre' => 'Bodega grande', 'categoria' => CategoriaUbicacion::Almacenaje, 'activa' => true, 'disponible_para_venta' => false]);
    InventarioMovimiento::create(['variante_id' => $p->variantes()->first()->id, 'ubicacion_id' => $almacen->id, 'tipo' => 'entrada_compra', 'cantidad' => 12, 'costo_unit' => 8000]);
    // Como quedó la guitarra real: en el producto, sin variante.
    DB::table('inventario_movimientos')->insert(['producto_id' => $p->id, 'ubicacion_id' => $this->rack->id, 'tipo' => 'entrada_compra', 'cantidad' => 30, 'costo_unit' => 8000, 'created_at' => now(), 'updated_at' => now()]);
    $oc = OrdenCompra::create(['numero' => 'OC-PQ-1', 'proveedor_id' => Contacto::create(['numero_documento' => '901', 'nombre_completo' => 'Prov', 'es_proveedor' => true])->id,
        'bodega_id' => $this->rack->id, 'tipo' => 'nacional', 'moneda' => 'COP', 'tasa_cambio' => 1, 'fecha_emision' => now(), 'estado' => EstadoOrdenCompra::Aprobada, 'linea_negocio' => LineaNegocio::Dropi]);
    OrdenCompraItem::create(['orden_id' => $oc->id, 'producto_id' => $p->id, 'variante_id' => $p->variantes()->first()->id, 'descripcion' => 'Guitarra', 'cantidad' => 50, 'precio_unit' => 8000]);
    pqDropi([pqProductoDropi(30, 'GUIT-1', 'Guitarra', [300 => ['Café', 7]])]);

    [$dice, $botones] = pqDice('GUIT-1');
    expect($dice)->toContain('no hay ni una unidad para vender')
        ->toContain('Hay 12 en PRESTADO')
        ->toContain('Hay 30 que entraron sin decir el color')
        ->toContain('La orden OC-PQ-1 trae 50 y no se ha recibido')
        ->toContain('Dropi dice que hay 7')
        ->and($botones)->toContain('recibir', 'traslado', 'carga')
        // Ya hay una orden en camino: no se manda a hacer otra.
        ->not->toContain('oc');
});

it('lo que ya está pedido no cuenta como libre, color por color', function () {
    $p = pqProducto('PED-1', 'Tetero', ['Azul' => 2, 'Rosa' => 5], 400);
    pqDropi([pqProductoDropi(40, 'PED-1', 'Tetero', [400 => ['Azul', 0], 401 => ['Rosa', 5]])]);
    pqPedido('G-400', '4000', EstadoPedidoDropi::Pending, [], $p->variantes()->where('color_nombre', 'Azul')->first(), 2);

    [$dice] = pqDice('PED-1');
    expect($dice)->toContain('No queda de este color: Azul.')->not->toContain('Rosa');
});

it('el pedido: sin corte, sin stock, de vuelta, cancelado y el que no existe', function () {
    $p = pqProducto('PE-1', 'Sonajero', ['Azul' => 1], 500);
    $v = $p->variantes()->first();
    pqDropi([]);
    pqPedido('GUIA-1', '5001', EstadoPedidoDropi::Pending, [], $v);
    pqPedido('GUIA-2', '5002', EstadoPedidoDropi::PendienteInventario, ['corte_id' => DropiCorte::create(['fecha' => now()->toDateString(), 'numero' => 1])->id], $v, 3);
    pqPedido('GUIA-3', '5003', EstadoPedidoDropi::DevolucionEnCamino);
    pqPedido('GUIA-4', '5004', EstadoPedidoDropi::CanceladoDropi);

    [$dice, $botones] = pqDice('guia-1');
    expect($dice)->toContain('No está en ningún corte')->toContain('todavía no está impresa')->and($botones)->toContain('pedidos');

    [$dice] = pqDice('5002');
    expect($dice)->toContain('Sonajero · Azul: pide 3 y en el ERP hay 1.')->toContain('no es de los dos que se están trabajando');

    expect(pqDice('GUIA-3')[1])->toBe(['devolucion'])
        ->and(pqDice('GUIA-4')[0])->toContain('Está cancelado en Dropi')
        ->and(pqDice('240099999999')[0])->toContain('No hay ningún pedido con ese número')
        ->and(pqDice('3000123456789')[0])->toContain('guía de devolución de Interrapidísimo')
        ->and(pqDice('NADA-QUE-VER')[1])->toBe(['leer_dropi']);

    // Sólo lee: ningún pedido se movió.
    expect(DropiPedido::where('guia', 'GUIA-1')->first()->estado)->toBe(EstadoPedidoDropi::Pending);
});

it('cada quien ve sólo los botones que puede usar, y lo demás dice a quién pasárselo', function () {
    pqDropi([], [pqProductoDropi(90, 'GB-019', 'BICICLETA DE PEDALES', [901 => ['Rojo', 0]])]);
    $alistador = User::factory()->create();
    $alistador->assignRole('Alistador');
    $this->actingAs($alistador);

    expect(PorQueNoSaleDropi::canAccess())->toBeTrue();
    Livewire::test(PorQueNoSaleDropi::class, ['buscar' => 'GB-019'])
        ->assertSee('no tiene ficha en el ERP')
        ->assertSee('«Crear la ficha» no está en tus permisos')
        ->assertActionHidden('crearFicha');

    $this->actingAs(User::factory()->create());
    expect(PorQueNoSaleDropi::canAccess())->toBeFalse();
});

// ── El color, obligatorio al comprar ────────────────────────────────────────

it('la orden de compra no deja pasar sin color un producto que se lleva por color, y deja crear el que falta', function () {
    $deshacer = Repeater::fake();
    $p = pqProducto('GUIT-2', 'Guitarra', ['Café' => 0], 600);
    $suelto = Producto::create(['referencia' => 'SUELTO-1', 'nombre' => 'Bloques', 'desglose_stock' => false, 'activo' => true]);
    $prov = Contacto::create(['numero_documento' => '902', 'nombre_completo' => 'Prov', 'es_proveedor' => true]);
    $this->actingAs($this->aracely);
    $linea = fn (array $mas) => $mas + ['descripcion' => 'x', 'cantidad' => 10, 'precio_unit' => 8000, 'descuento_pct' => 0, 'iva_pct' => 0];
    $datos = ['proveedor_id' => $prov->id, 'bodega_id' => $this->rack->id];

    Livewire::test(NuevaOrdenCompraDropi::class)
        ->fillForm($datos + ['items' => [$linea(['producto_id' => $p->id]), $linea(['producto_id' => $suelto->id])]])
        ->call('crear')
        ->assertHasFormErrors(['items.0.variante_id' => 'required'])
        ->assertHasNoFormErrors(['items.1.variante_id']);
    expect(OrdenCompra::count())->toBe(0);

    // Llegó un color que no estaba: se crea sin salir de la orden, y la orden lo lleva.
    Livewire::test(NuevaOrdenCompraDropi::class)
        ->fillForm($datos + ['items' => [$linea(['producto_id' => $p->id])]])
        ->callAction(\Filament\Actions\Testing\TestAction::make('createOption')->schemaComponent('items.0.variante_id'), data: ['color' => ' Negro '])
        ->assertHasNoFormErrors()
        ->call('crear')
        ->assertHasNoFormErrors();

    $negro = $p->variantes()->where('color_nombre', 'Negro')->firstOrFail();
    expect(OrdenCompra::firstOrFail()->items->first()->variante_id)->toBe($negro->id);
    $deshacer();
});
