<?php

/**
 * Enviar otro color al empacar (WhatsApp de la señora Lahida, 3-dic-2026: la
 * clienta negoció otro color o el diseño que pidió se agotó). Escanear otro
 * color del mismo producto pregunta; al confirmar, la línea pasa a ese color y
 * el inventario descuenta lo que de verdad sale.
 */

use App\Models\User;
use App\Modules\Dropi\Actions\CambiarVarianteAlEmpacar;
use App\Modules\Dropi\Actions\DeshacerCambioAlEmpacar;
use App\Modules\Dropi\Actions\ProcesarEscaneoEmpaque;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Filament\Pages\EstacionEmpaque;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\EmpaqueRegistro;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Support\Reglas;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Queue::fake();
    $this->seed(\Database\Seeders\PermisosSeeder::class);
    Filament::setCurrentPanel('admin');
    Reglas::set('empaque.foto_obligatoria', '0');

    $this->empacador = User::factory()->create();
    $this->empacador->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $this->actingAs($this->empacador);

    $this->corte = DropiCorte::create(['fecha' => now()->toDateString(), 'numero' => 1]);
    $carro = Producto::create(['referencia' => 'OC-CAR', 'nombre' => 'Carrito', 'desglose_stock' => true, 'activo' => true]);
    $this->rojo = ProductoVariante::create(['producto_id' => $carro->id, 'color_codigo' => 'ROJ', 'color_nombre' => 'Rojo', 'codigo_barras' => 'OC-CAR-ROJ']);
    $this->azul = ProductoVariante::create(['producto_id' => $carro->id, 'color_codigo' => 'AZU', 'color_nombre' => 'Azul', 'codigo_barras' => 'OC-CAR-AZU']);
    $pelota = Producto::create(['referencia' => 'OC-PEL', 'nombre' => 'Pelota', 'desglose_stock' => true, 'activo' => true]);
    $this->pelota = ProductoVariante::create(['producto_id' => $pelota->id, 'color_codigo' => 'VER', 'color_nombre' => 'Verde', 'codigo_barras' => 'OC-PEL-VER']);
});

/** Un pedido de un carrito rojo, listo para empacar. */
function ocPedido(string $orden, int $cantidad = 1): DropiPedido
{
    $p = DropiPedido::create([
        'corte_id' => test()->corte->id, 'guia' => "0641095{$orden}", 'dropi_orden_id' => $orden, 'transportadora' => 'X',
        'cliente_nombre' => 'Ana', 'monto_esperado_proveedor' => 1000, 'dropi_creado_at' => now()->subDay(),
    ]);
    $p->items()->create([
        'sku_dropi' => 'SKU-CAR', 'producto_nombre' => 'Carrito', 'variacion' => 'ROJO', 'cantidad' => $cantidad,
        'precio_proveedor_unit' => 1000, 'variante_id' => test()->rojo->id,
    ]);
    DropiPedido::whereKey($p->id)->update(['estado' => EstadoPedidoDropi::Pending->value, 'guia_impresa_at' => now()]);

    return $p->fresh();
}

it('escanear otro color del mismo producto pregunta, y al confirmar la línea pasa a ese color y queda escaneada', function () {
    $p = ocPedido('990001');

    $estacion = Livewire::test(EstacionEmpaque::class)
        ->set('codigo', $p->guia)->call('escanear')
        ->assertSet('pedidoActivoId', $p->id)
        ->set('codigo', 'OC-CAR-AZU')->call('escanear')
        ->assertSet('ultimoResultado.tipo', 'otra_variante')
        ->assertSee('Sí, enviar Azul')
        ->assertSee('o escanea Rojo');

    // Todavía no se cambió nada: sólo se preguntó.
    expect($p->items()->first()->variante_id)->toBe($this->rojo->id);

    $estacion->call('enviarOtraVariante')
        ->assertSet('ultimoResultado.tipo', 'variante_marcada')
        ->assertDispatched('empaque-completo');

    $item = $p->items()->first();
    expect($item->variante_id)->toBe($this->azul->id)
        ->and($item->cantidad_pickeada)->toBe(1)
        ->and($item->pickeado_at)->not->toBeNull()
        // Lo que pidió la clienta en Dropi queda como estaba.
        ->and($item->variacion)->toBe('ROJO');
});

it('escanear el color pedido después de la pregunta sigue como siempre', function () {
    $p = ocPedido('990002');

    Livewire::test(EstacionEmpaque::class)
        ->set('codigo', $p->guia)->call('escanear')
        ->set('codigo', 'OC-CAR-AZU')->call('escanear')
        ->assertSet('ultimoResultado.tipo', 'otra_variante')
        ->set('codigo', 'OC-CAR-ROJ')->call('escanear')
        ->assertSet('ultimoResultado.tipo', 'variante_marcada')
        // La pregunta ya no está: no se puede confirmar el cambio con lo último escaneado.
        ->call('enviarOtraVariante');

    expect($p->items()->first()->variante_id)->toBe($this->rojo->id);
});

it('otro producto también se ofrece (10-dic-2026), y al confirmar la línea pasa a ese producto', function () {
    $p = ocPedido('990003');

    $estacion = Livewire::test(EstacionEmpaque::class)
        ->set('codigo', $p->guia)->call('escanear')
        ->set('codigo', 'OC-PEL-VER')->call('escanear')
        ->assertSet('ultimoResultado.tipo', 'otra_variante')
        ->assertSet('ultimoResultado.otro_producto', true)
        ->assertSee('OTRO producto')
        ->assertSee('Sí, enviar Pelota Verde')
        ->assertSee('o escanea Carrito Rojo');

    expect($p->items()->first()->variante_id)->toBe($this->rojo->id);

    $estacion->call('enviarOtraVariante')
        ->assertSet('ultimoResultado.tipo', 'variante_marcada')
        ->assertDispatched('empaque-completo');

    $item = $p->items()->first();
    expect($item->variante_id)->toBe($this->pelota->id)
        ->and($item->producto_id)->toBe($this->pelota->producto_id)
        ->and($item->cantidad_pickeada)->toBe(1)
        ->and($item->variacion)->toBe('ROJO');
});

it('una línea vinculada sólo al producto (sin color) también se reemplaza (pedido 10859)', function () {
    $triciclo = Producto::create(['referencia' => 'OC-TRI', 'nombre' => 'Triciclo ojitos', 'desglose_stock' => false, 'activo' => true]);
    $p = DropiPedido::create([
        'corte_id' => $this->corte->id, 'guia' => '240067741389', 'dropi_orden_id' => '990010', 'transportadora' => 'X',
        'cliente_nombre' => 'Loren', 'monto_esperado_proveedor' => 1000, 'dropi_creado_at' => now()->subDay(),
    ]);
    $p->items()->create([
        'sku_dropi' => 'DV-2549479', 'producto_nombre' => 'triciclo ojitos', 'variacion' => 'Azul', 'cantidad' => 1,
        'precio_proveedor_unit' => 1000, 'variante_id' => null, 'producto_id' => $triciclo->id,
    ]);
    DropiPedido::whereKey($p->id)->update(['estado' => EstadoPedidoDropi::Pending->value, 'guia_impresa_at' => now()]);

    Livewire::test(EstacionEmpaque::class)
        ->set('codigo', $p->guia)->call('escanear')
        ->set('codigo', 'OC-PEL-VER')->call('escanear')
        ->assertSet('ultimoResultado.tipo', 'otra_variante')
        ->assertSet('ultimoResultado.otro_producto', true)
        ->assertSee('Sí, enviar Pelota Verde')
        ->call('enviarOtraVariante')
        ->assertSet('ultimoResultado.tipo', 'variante_marcada');

    $item = $p->items()->first();
    expect($item->variante_id)->toBe($this->pelota->id)
        ->and($item->producto_id)->toBe($this->pelota->producto_id)
        ->and($item->cantidad_pickeada)->toBe(1);
});

it('el reemplazo puede ser un producto agregado (sin colores)', function () {
    $patito = Producto::create(['referencia' => 'OC-PAT', 'nombre' => 'Patito', 'desglose_stock' => false, 'activo' => true]);
    $p = ocPedido('990011');

    Livewire::test(EstacionEmpaque::class)
        ->set('codigo', $p->guia)->call('escanear')
        ->set('codigo', 'OC-PAT')->call('escanear')
        ->assertSet('ultimoResultado.tipo', 'otra_variante')
        ->assertSet('ultimoResultado.otro_producto', true)
        ->assertSee('Sí, enviar Patito')
        ->call('enviarOtraVariante')
        ->assertSet('ultimoResultado.tipo', 'variante_marcada');

    $item = $p->items()->first();
    expect($item->variante_id)->toBeNull()
        ->and($item->producto_id)->toBe($patito->id)
        ->and($item->cantidad_pickeada)->toBe(1);
});

it('otro producto con varias líneas sin escanear pregunta en lugar de cuál va (16-dic-2026, un gimnasio por otro)', function () {
    $p = ocPedido('990006');
    $osito = Producto::create(['referencia' => 'OC-OSO', 'nombre' => 'Osito', 'desglose_stock' => true, 'activo' => true]);
    $cafe = ProductoVariante::create(['producto_id' => $osito->id, 'color_codigo' => 'CAF', 'color_nombre' => 'Café', 'codigo_barras' => 'OC-OSO-CAF']);
    $oso = $p->items()->create([
        'sku_dropi' => 'SKU-OSO', 'producto_nombre' => 'Osito', 'variacion' => 'CAFE', 'cantidad' => 1,
        'precio_proveedor_unit' => 1000, 'variante_id' => $cafe->id,
    ]);
    $carrito = $p->items()->where('sku_dropi', 'SKU-CAR')->first();
    $ajeno = ocPedido('990007')->items()->first();

    $estacion = Livewire::test(EstacionEmpaque::class)
        ->set('codigo', $p->guia)->call('escanear')
        ->set('codigo', 'OC-PEL-VER')->call('escanear')
        ->assertSet('ultimoResultado.tipo', 'escoger_reemplazo')
        ->assertSee('Pelota Verde no está en este pedido')
        ->assertSee('En lugar de Carrito Rojo')
        ->assertSee('En lugar de Osito Café')
        // Sin escoger, o con una línea que no se ofreció, no pasa nada.
        ->call('enviarOtraVariante')
        ->call('enviarOtraVariante', $ajeno->id);
    expect($carrito->fresh()->variante_id)->toBe($this->rojo->id)
        ->and($oso->fresh()->variante_id)->toBe($cafe->id)
        ->and($ajeno->fresh()->variante_id)->toBe($this->rojo->id);

    $estacion->call('enviarOtraVariante', $oso->id)
        ->assertSet('ultimoResultado.tipo', 'variante_marcada')
        ->assertNotDispatched('empaque-completo');
    expect($oso->fresh()->variante_id)->toBe($this->pelota->id)
        ->and($oso->fresh()->cantidad_pickeada)->toBe(1)
        ->and($carrito->fresh()->variante_id)->toBe($this->rojo->id)
        ->and($carrito->fresh()->cantidad_pickeada)->toBe(0);

    // Lo demás sigue igual: se escanea el carrito y el pedido queda completo.
    $estacion->set('codigo', 'OC-CAR-ROJ')->call('escanear')->assertDispatched('empaque-completo');
});

it('con el mismo producto en dos colores, se escoge cuál de los dos se cambia', function () {
    $p = ocPedido('990008');
    $verde = ProductoVariante::create(['producto_id' => $this->rojo->producto_id, 'color_codigo' => 'VER', 'color_nombre' => 'Verde', 'codigo_barras' => 'OC-CAR-VER']);
    foreach ([['SKU-CAR-V', $verde->id], ['SKU-PEL', $this->pelota->id]] as [$sku, $v]) {
        $p->items()->create(['sku_dropi' => $sku, 'producto_nombre' => 'X', 'variacion' => 'VERDE', 'cantidad' => 1, 'precio_proveedor_unit' => 1000, 'variante_id' => $v]);
    }
    ProcesarEscaneoEmpaque::run(codigo: $p->guia, pedidoActivoId: null, operarioId: $this->empacador->id);

    $r = ProcesarEscaneoEmpaque::run(codigo: 'OC-CAR-AZU', pedidoActivoId: $p->id, operarioId: $this->empacador->id);
    // La pelota no se ofrece: el pedido ya lleva carritos.
    expect($r['tipo'])->toBe('escoger_reemplazo')
        ->and(array_column($r['opciones'], 'pedia'))->toBe(['Carrito Rojo', 'Carrito Verde']);
});

it('una línea con unidades ya escaneadas no se cambia de color a medias', function () {
    $p = ocPedido('990004', cantidad: 2);
    ProcesarEscaneoEmpaque::run(codigo: $p->guia, pedidoActivoId: null, operarioId: $this->empacador->id);
    ProcesarEscaneoEmpaque::run(codigo: 'OC-CAR-ROJ', pedidoActivoId: $p->id, operarioId: $this->empacador->id);

    $r = ProcesarEscaneoEmpaque::run(codigo: 'OC-CAR-AZU', pedidoActivoId: $p->id, operarioId: $this->empacador->id);
    expect($r['tipo'])->toBe('error');

    $directo = CambiarVarianteAlEmpacar::run($p->id, $p->items()->first()->id, $this->azul->id, $this->empacador->id);
    expect($directo['ok'])->toBeFalse()
        ->and($p->items()->first()->variante_id)->toBe($this->rojo->id);
});

it('el cambio sólo lo hace quien tiene el pedido abierto', function () {
    $p = ocPedido('990005');
    ProcesarEscaneoEmpaque::run(codigo: $p->guia, pedidoActivoId: null, operarioId: $this->empacador->id);
    $item = $p->items()->first();
    $otro = User::factory()->create();

    expect(CambiarVarianteAlEmpacar::run($p->id, $item->id, $this->azul->id, $otro->id)['ok'])->toBeFalse()
        ->and(CambiarVarianteAlEmpacar::run($p->id, $item->id, $this->pelota->id, $otro->id)['ok'])->toBeFalse()
        ->and($item->fresh()->variante_id)->toBe($this->rojo->id)
        ->and(CambiarVarianteAlEmpacar::run($p->id, $item->id, $this->azul->id, $this->empacador->id)['ok'])->toBeTrue()
        ->and($item->fresh()->variante_id)->toBe($this->azul->id);
});

/** Dos triciclos ojitos (rosado y azul) sin variantes y un patito suelto: la guía 064109596428. */
function ocOjitos(string $orden): array
{
    $ojitos = Producto::create(['referencia' => 'OC-OJI', 'nombre' => 'Bicicleta ojitos', 'desglose_stock' => false, 'activo' => true]);
    $patito = Producto::create(['referencia' => 'OC-PAT', 'nombre' => 'Bicicleta Patito', 'desglose_stock' => false, 'activo' => true]);
    $p = ocPedido($orden);
    $p->items()->first()->forceDelete();
    foreach (['Rosado', 'Azul'] as $color) {
        $p->items()->create(['sku_dropi' => "OJI-{$color}", 'producto_nombre' => 'triciclo ojitos', 'variacion' => $color,
            'cantidad' => 1, 'precio_proveedor_unit' => 1000, 'producto_id' => $ojitos->id]);
    }

    return [$p, $ojitos, $patito, $p->items()->where('variacion', 'Rosado')->first()];
}

it('«Deshacer cambio» devuelve la línea a lo que pedía y salen del inventario los dos ojitos (18-dic, 064109596428)', function () {
    [$p, $ojitos, $patito, $rosado] = ocOjitos('990020');
    $venta = InventarioUbicacion::create(['codigo' => 'OC-VENTA', 'nombre' => 'Venta', 'categoria' => 'venta', 'disponible_para_venta' => true, 'activa' => true]);
    foreach ([$ojitos, $patito] as $prod) {
        InventarioMovimiento::create(['producto_id' => $prod->id, 'ubicacion_id' => $venta->id, 'tipo' => 'entrada_compra', 'cantidad' => 5, 'costo_unit' => 100]);
    }

    $estacion = Livewire::test(EstacionEmpaque::class)
        ->set('codigo', $p->guia)->call('escanear')
        ->assertDontSee('Deshacer cambio')
        ->set('codigo', 'OC-PAT')->call('escanear')
        ->call('enviarOtraVariante', $rosado->id)
        ->assertSee('Pedía:')->assertSee('Bicicleta ojitos Rosado')->assertSee('Deshacer cambio')
        ->call('deshacerCambio', $rosado->id)
        ->assertSet('ultimoResultado.tipo', 'cambio_deshecho')
        ->assertDontSee('Deshacer cambio');

    expect($rosado->fresh())->producto_id->toBe($ojitos->id)->variante_id->toBeNull()->cantidad_pickeada->toBe(0)
        ->pickeado_at->toBeNull()->pedia_producto_id->toBeNull();
    expect((int) EmpaqueRegistro::where('pedido_id', $p->id)->where('estado', 'en_curso')->value('items_escaneados'))->toBe(0);

    $estacion->set('codigo', 'OC-OJI')->call('escanear')->assertNotDispatched('empaque-completo')
        ->set('codigo', 'OC-OJI')->call('escanear')->assertDispatched('empaque-completo')
        ->call('confirmarYSiguiente', null, $p->id);

    expect($p->fresh()->estado)->toBe(EstadoPedidoDropi::Empacado)
        ->and((int) InventarioMovimiento::where('producto_id', $ojitos->id)->sum('cantidad'))->toBe(3)
        ->and((int) InventarioMovimiento::where('producto_id', $patito->id)->sum('cantidad'))->toBe(5);
});

it('deshacer conserva lo escaneado en las otras líneas', function () {
    [$p, $ojitos, $patito, $rosado] = ocOjitos('990021');
    $p->items()->create(['sku_dropi' => 'SKU-PEL', 'producto_nombre' => 'Pelota', 'cantidad' => 1, 'precio_proveedor_unit' => 1000, 'variante_id' => $this->pelota->id]);

    Livewire::test(EstacionEmpaque::class)
        ->set('codigo', $p->guia)->call('escanear')
        ->set('codigo', 'OC-PEL-VER')->call('escanear')
        ->set('codigo', 'OC-PAT')->call('escanear')
        ->call('enviarOtraVariante', $rosado->id)
        ->call('deshacerCambio', $rosado->id);

    expect($p->items()->where('variante_id', $this->pelota->id)->first()->cantidad_pickeada)->toBe(1)
        ->and((int) EmpaqueRegistro::where('pedido_id', $p->id)->where('estado', 'en_curso')->value('items_escaneados'))->toBe(1);
});

it('tras dos cambios se vuelve a lo primero, y volver a poner lo pedido ya no deja nada por deshacer', function () {
    $p = ocPedido('990022');
    ProcesarEscaneoEmpaque::run(codigo: $p->guia, pedidoActivoId: null, operarioId: $this->empacador->id);
    $item = $p->items()->first();
    $yo = $this->empacador->id;

    CambiarVarianteAlEmpacar::run($p->id, $item->id, $this->azul->id, $yo);
    CambiarVarianteAlEmpacar::run($p->id, $item->id, $this->pelota->id, $yo);
    expect($item->fresh()->loQuePedia())->toBe('Carrito Rojo')
        ->and(DeshacerCambioAlEmpacar::run($p->id, $item->id, $yo)['ok'])->toBeTrue()
        ->and($item->fresh()->variante_id)->toBe($this->rojo->id)
        ->and($item->fresh()->producto_id)->toBe($this->rojo->producto_id);

    CambiarVarianteAlEmpacar::run($p->id, $item->id, $this->azul->id, $yo);
    CambiarVarianteAlEmpacar::run($p->id, $item->id, $this->rojo->id, $yo);
    expect($item->fresh()->fueCambiada())->toBeFalse()
        ->and(DeshacerCambioAlEmpacar::run($p->id, $item->id, $yo)['ok'])->toBeFalse();
});

it('no se deshace lo de otra persona, ni con todo escaneado, ni un pedido ya empacado', function () {
    [$p, $ojitos, $patito, $rosado] = ocOjitos('990023');
    $estacion = Livewire::test(EstacionEmpaque::class)
        ->set('codigo', $p->guia)->call('escanear')
        ->set('codigo', 'OC-PAT')->call('escanear')
        ->call('enviarOtraVariante', $rosado->id);

    expect(DeshacerCambioAlEmpacar::run($p->id, $rosado->id, User::factory()->create()->id)['ok'])->toBeFalse();

    // Todo escaneado: el empaque se está cerrando solo.
    $estacion->set('codigo', 'OC-OJI')->call('escanear')->assertDispatched('empaque-completo')
        ->assertSee('Pedía:')->assertDontSee('Deshacer cambio')
        ->call('deshacerCambio', $rosado->id)->assertSet('ultimoResultado.tipo', 'error');
    expect($rosado->fresh()->producto_id)->toBe($patito->id);

    $estacion->call('confirmarYSiguiente', null, $p->id);
    expect($p->fresh()->estado)->toBe(EstadoPedidoDropi::Empacado)
        ->and(DeshacerCambioAlEmpacar::run($p->id, $rosado->id, $this->empacador->id)['ok'])->toBeFalse()
        ->and($rosado->fresh()->producto_id)->toBe($patito->id);
});

it('dos patitos en lugar de los dos ojitos: el segundo también pregunta y salen del inventario 2 patitos (18-dic, 064109596428)', function () {
    [$p, $ojitos, $patito, $rosado] = ocOjitos('990024');
    $azul = $p->items()->where('variacion', 'Azul')->first();
    $venta = InventarioUbicacion::create(['codigo' => 'OC-VENTA', 'nombre' => 'Venta', 'categoria' => 'venta', 'disponible_para_venta' => true, 'activa' => true]);
    foreach ([$ojitos, $patito] as $prod) {
        InventarioMovimiento::create(['producto_id' => $prod->id, 'ubicacion_id' => $venta->id, 'tipo' => 'entrada_compra', 'cantidad' => 5, 'costo_unit' => 100]);
    }

    $estacion = Livewire::test(EstacionEmpaque::class)
        ->set('codigo', $p->guia)->call('escanear')
        ->set('codigo', 'OC-PAT')->call('escanear')
        ->call('enviarOtraVariante', $rosado->id)
        ->set('codigo', 'OC-PAT')->call('escanear')
        ->assertSet('ultimoResultado.tipo', 'otra_variante')
        ->assertSee('Bicicleta Patito ya está completo (1/1). ¿Vas a enviar otro en lugar de Bicicleta ojitos Azul?')
        ->assertSee('Sí, enviar otro Bicicleta Patito');
    // La pistola pudo leer dos veces: sin confirmar no cambia nada.
    expect($azul->fresh())->producto_id->toBe($ojitos->id)->cantidad_pickeada->toBe(0);

    $estacion->call('enviarOtraVariante')
        ->assertDispatched('empaque-completo')
        ->call('confirmarYSiguiente', null, $p->id);

    expect($p->fresh()->estado)->toBe(EstadoPedidoDropi::Empacado)
        ->and($azul->fresh()->loQuePedia())->toBe('Bicicleta ojitos Azul')
        ->and((int) InventarioMovimiento::where('producto_id', $patito->id)->sum('cantidad'))->toBe(3)
        ->and((int) InventarioMovimiento::where('producto_id', $ojitos->id)->sum('cantidad'))->toBe(5);
});

it('repetir un producto completo pregunta en lugar de cuál con varias pendientes, y sin pendientes sólo avisa', function () {
    [$p, $ojitos, $patito, $rosado] = ocOjitos('990025');
    $p->items()->create(['sku_dropi' => 'SKU-PEL', 'producto_nombre' => 'Pelota', 'cantidad' => 1, 'precio_proveedor_unit' => 1000, 'variante_id' => $this->pelota->id]);
    $yo = $this->empacador->id;
    $escanear = fn (string $c) => ProcesarEscaneoEmpaque::run(codigo: $c, pedidoActivoId: $p->id, operarioId: $yo);
    ProcesarEscaneoEmpaque::run(codigo: $p->guia, pedidoActivoId: null, operarioId: $yo);

    $escanear('OC-PEL-VER');
    $r = $escanear('OC-PEL-VER');
    expect($r['tipo'])->toBe('escoger_reemplazo')
        ->and($r['mensaje'])->toContain('Pelota ya está completo (1/1)')->not->toContain('no está en este pedido')
        ->and($r['opciones'])->toHaveCount(2);

    $escanear('OC-OJI');
    $escanear('OC-OJI');
    expect($escanear('OC-OJI')['tipo'])->toBe('variante_ya_marcada');
});

it('la pieza de un combo muestra en la estación y en el alistador el color que pidieron en el combo (18-dic, gimnasios)', function () {
    $p = ocPedido('990030');
    $gim = Producto::create(['referencia' => 'OC-GIM', 'nombre' => 'Gimnasio', 'desglose_stock' => false, 'activo' => true]);
    $combo = $p->items()->create(['sku_dropi' => 'DV-COMBO', 'producto_nombre' => 'COMBO GIMNASIO + TAPETE', 'variacion' => 'VERDE LIMON', 'cantidad' => 1, 'precio_proveedor_unit' => 1000, 'es_combo' => true]);
    $p->items()->create(['sku_dropi' => 'PZ-p' . $gim->id, 'producto_nombre' => 'Gimnasio', 'cantidad' => 1, 'precio_proveedor_unit' => 1000, 'producto_id' => $gim->id, 'combo_de_id' => $combo->id]);

    Livewire::test(\App\Modules\Dropi\Filament\Pages\VistaAlistador::class)
        ->set('corteId', $this->corte->id)->call('cambiarModo', 'empaque')
        ->assertSee('Combo: VERDE LIMON');
    $html = Livewire::test(EstacionEmpaque::class)->set('codigo', $p->guia)->call('escanear')->assertSee('VERDE LIMON')->html();
    // Sólo en la pieza: el carrito suelto no es de ningún combo.
    expect(substr_count($html, 'Combo:</span> VERDE LIMON'))->toBe(1);
});
