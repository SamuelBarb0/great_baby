<?php

/**
 * Enviar otro color al empacar (WhatsApp de la señora Lahida, 3-dic-2026: la
 * clienta negoció otro color o el diseño que pidió se agotó). Escanear otro
 * color del mismo producto pregunta; al confirmar, la línea pasa a ese color y
 * el inventario descuenta lo que de verdad sale.
 */

use App\Models\User;
use App\Modules\Dropi\Actions\CambiarVarianteAlEmpacar;
use App\Modules\Dropi\Actions\ProcesarEscaneoEmpaque;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Filament\Pages\EstacionEmpaque;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiPedido;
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

it('otro producto con varias líneas sin escanear no adivina cuál reemplazar', function () {
    $p = ocPedido('990006');
    $osito = Producto::create(['referencia' => 'OC-OSO', 'nombre' => 'Osito', 'desglose_stock' => true, 'activo' => true]);
    $cafe = ProductoVariante::create(['producto_id' => $osito->id, 'color_codigo' => 'CAF', 'color_nombre' => 'Café', 'codigo_barras' => 'OC-OSO-CAF']);
    $p->items()->create([
        'sku_dropi' => 'SKU-OSO', 'producto_nombre' => 'Osito', 'variacion' => 'CAFE', 'cantidad' => 1,
        'precio_proveedor_unit' => 1000, 'variante_id' => $cafe->id,
    ]);
    ProcesarEscaneoEmpaque::run(codigo: $p->guia, pedidoActivoId: null, operarioId: $this->empacador->id);

    $r = ProcesarEscaneoEmpaque::run(codigo: 'OC-PEL-VER', pedidoActivoId: $p->id, operarioId: $this->empacador->id);
    expect($r['tipo'])->toBe('error')
        ->and($r['mensaje'])->toContain('no está en el pedido actual');

    // Escaneado el osito, queda una sola línea sin nada: ahí sí se ofrece.
    ProcesarEscaneoEmpaque::run(codigo: 'OC-OSO-CAF', pedidoActivoId: $p->id, operarioId: $this->empacador->id);
    $r = ProcesarEscaneoEmpaque::run(codigo: 'OC-PEL-VER', pedidoActivoId: $p->id, operarioId: $this->empacador->id);
    expect($r['tipo'])->toBe('otra_variante')
        ->and($r['otro_producto'])->toBeTrue();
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
