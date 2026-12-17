<?php

/**
 * Fase 1 de compras en el panel de Dropi: armar la OC, aprobarla y recibirla.
 *
 * Lo que importa probar: que la orden nace en la línea Dropi y que todo lo que
 * cuelga de ella (la recepción, el inventario, el asiento contable) sale de
 * Dropi, con las mismas acciones que /app. Y que desde este panel no se abre
 * una orden de Great Baby.
 */

use App\Models\Contacto;
use App\Models\User;
use App\Modules\Cartera\Models\MovimientoContable;
use App\Modules\Compras\Actions\CrearOrdenCompra;
use App\Modules\Compras\Enums\EstadoOrdenCompra;
use App\Modules\Compras\Models\OrdenCompra;
use App\Modules\Compras\Models\RecepcionCompra;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Dropi\Enums\CategoriaUbicacion;
use App\Modules\Dropi\Filament\Pages\NuevaOrdenCompraDropi;
use App\Modules\Dropi\Filament\Pages\RegistrarRecepcionDropi;
use App\Modules\Dropi\Filament\Pages\VerOrdenCompraDropi;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    $this->seed(Database\Seeders\PermisosSeeder::class);
    Filament::setCurrentPanel('admin');
    $this->deshacerRepeater = Repeater::fake();

    $this->aracely = User::factory()->create();
    $this->aracely->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));

    $this->bodega = InventarioUbicacion::create(['codigo' => 'ECO-1', 'nombre' => 'Bodega e-commerce', 'categoria' => CategoriaUbicacion::Venta, 'activa' => true]);
    $this->proveedor = Contacto::create(['numero_documento' => '901222333', 'nombre_completo' => 'Juguetes del Valle', 'es_proveedor' => true]);
    $this->producto = Producto::sinKardexAutomatico(fn () => Producto::create([
        'referencia' => 'DR-ABE', 'nombre' => 'Abejita musical', 'activo' => true, 'desglose_stock' => false, 'precio_proveedor' => 18000,
    ]));
});

afterEach(fn () => ($this->deshacerRepeater)());

function ocDropiPorPantalla(float $cantidad = 10, float $precio = 18000): OrdenCompra
{
    test()->actingAs(test()->aracely);
    Livewire::test(NuevaOrdenCompraDropi::class)
        ->fillForm([
            'proveedor_id' => test()->proveedor->id,
            'bodega_id' => test()->bodega->id,
            'items' => [[
                'producto_id' => test()->producto->id, 'descripcion' => 'Abejita musical',
                'cantidad' => $cantidad, 'precio_unit' => $precio, 'descuento_pct' => 0, 'iva_pct' => 0,
            ]],
        ])
        ->call('crear')
        ->assertHasNoFormErrors()
        ->assertRedirect();

    return OrdenCompra::latest('id')->firstOrFail();
}

it('«Nueva OC» crea la orden en la línea Dropi, en borrador', function () {
    $oc = ocDropiPorPantalla(10, 18000);

    expect($oc->linea_negocio)->toBe(LineaNegocio::Dropi)
        ->and($oc->estado)->toBe(EstadoOrdenCompra::Borrador)
        ->and($oc->tipo)->toBe('nacional')
        ->and((float) $oc->total)->toBe(180000.0)
        ->and($oc->items)->toHaveCount(1)
        ->and($oc->items->first()->producto_id)->toBe($this->producto->id);
});

it('«Bodega a donde llega» sale con la bodega de Dropi de las Reglas escogida y primera en la lista', function () {
    $this->actingAs($this->aracely);
    $eco = InventarioUbicacion::create(['codigo' => 'ECO-2', 'nombre' => 'Otra e-commerce', 'categoria' => CategoriaUbicacion::Venta, 'activa' => true]);
    $dropi = InventarioUbicacion::create(['codigo' => 'R-Z-01', 'nombre' => 'Bodega Dropi', 'categoria' => CategoriaUbicacion::Venta, 'activa' => true]);

    // Sin la regla de Dropi manda la de e-commerce de compras, como antes.
    App\Support\Reglas::set('compras.ubicacion_ecommerce', $eco->id);
    Livewire::test(NuevaOrdenCompraDropi::class)->assertFormSet(['bodega_id' => $eco->id]);

    // Con la regla, la de Dropi: escogida y de primera.
    App\Support\Reglas::set('dropi.bodega_compras', $dropi->id);
    Livewire::test(NuevaOrdenCompraDropi::class)->assertFormSet(['bodega_id' => $dropi->id]);
    expect(array_key_first(App\Modules\Dropi\Filament\Support\ComprasDropi::bodegas()))->toBe($dropi->id);

    // Una bodega inactiva no se preselecciona.
    $dropi->update(['activa' => false]);
    expect(App\Modules\Dropi\Filament\Support\ComprasDropi::bodegaPorDefecto())->toBe($eco->id);
});

it('aprobar y recibir: sube el inventario y la recepción y su asiento son de Dropi', function () {
    $oc = ocDropiPorPantalla(10, 18000);

    Livewire::test(VerOrdenCompraDropi::class, ['orden' => $oc->id])
        ->callAction('aprobar')
        ->assertNotified("OC {$oc->numero} aprobada");
    expect($oc->fresh()->estado)->toBe(EstadoOrdenCompra::Aprobada);

    Livewire::test(RegistrarRecepcionDropi::class, ['orden' => $oc->id])
        ->fillForm([
            'factura_proveedor' => 'FV-889',
            'items' => [['orden_item_id' => $oc->items->first()->id, 'cantidad_recibida' => 10, 'clasificacion' => 'apto']],
        ])
        ->call('confirmar')
        ->assertHasNoFormErrors()
        ->assertRedirect();

    $rc = RecepcionCompra::where('orden_id', $oc->id)->firstOrFail();
    expect($rc->estado)->toBe('confirmada')
        ->and($rc->linea_negocio)->toBe(LineaNegocio::Dropi)
        ->and($rc->factura_proveedor)->toBe('FV-889')
        ->and($oc->fresh()->estado)->toBe(EstadoOrdenCompra::Recibida)
        ->and((int) InventarioMovimiento::where('producto_id', $this->producto->id)->sum('cantidad'))->toBe(10);

    $asiento = MovimientoContable::where('origen_type', RecepcionCompra::class)->where('origen_id', $rc->id)->get();
    expect($asiento)->not->toBeEmpty()
        ->and($asiento->every(fn ($m) => $m->linea_negocio === LineaNegocio::Dropi))->toBeTrue();
});

it('recibir de a partes deja la orden parcial y sólo pide lo que falta', function () {
    $oc = ocDropiPorPantalla(10, 18000);
    Livewire::test(VerOrdenCompraDropi::class, ['orden' => $oc->id])->callAction('aprobar');

    Livewire::test(RegistrarRecepcionDropi::class, ['orden' => $oc->id])
        ->fillForm(['items' => [['orden_item_id' => $oc->items->first()->id, 'cantidad_recibida' => 4, 'clasificacion' => 'apto']]])
        ->call('confirmar')->assertHasNoFormErrors();

    expect($oc->fresh()->estado)->toBe(EstadoOrdenCompra::Parcial);

    $linea = collect(Livewire::test(RegistrarRecepcionDropi::class, ['orden' => $oc->id])->get('data.items'))->first();
    expect((float) $linea['pendiente'])->toBe(6.0)
        ->and((float) $linea['cantidad_recibida'])->toBe(6.0);
});

it('la recepción trae escogido el rack donde ya está el producto, se puede cambiar y lo dañado no va a un rack', function () {
    $rackA = InventarioUbicacion::create(['codigo' => 'R1-S1-N1-D', 'nombre' => 'R1-S1-N1-D', 'categoria' => CategoriaUbicacion::Venta, 'activa' => true, 'bodega_id' => $this->bodega->id]);
    $rackB = InventarioUbicacion::create(['codigo' => 'R2-S1-N1-D', 'nombre' => 'R2-S1-N1-D', 'categoria' => CategoriaUbicacion::Venta, 'activa' => true, 'bodega_id' => $this->bodega->id]);
    InventarioMovimiento::create(['producto_id' => $this->producto->id, 'ubicacion_id' => $rackA->id, 'tipo' => 'ajuste_saldo_inicial', 'cantidad' => 7, 'costo_unit' => 18000]);

    // Un producto que nunca ha estado en un rack sale sin escoger.
    expect(App\Modules\Dropi\Filament\Support\ComprasDropi::rackActual(null, 999999, $this->bodega->id))->toBeNull();

    $oc = ocDropiPorPantalla(10, 18000);
    Livewire::test(VerOrdenCompraDropi::class, ['orden' => $oc->id])->callAction('aprobar');
    $itemId = $oc->items->first()->id;
    $enRack = fn ($rack) => (int) InventarioMovimiento::where('producto_id', $this->producto->id)->where('ubicacion_id', $rack->id)->sum('cantidad');

    // 1) Sale escogido el rack donde está, con lo que tiene.
    $pantalla = Livewire::test(RegistrarRecepcionDropi::class, ['orden' => $oc->id]);
    $linea = collect($pantalla->get('data.items'))->first();
    expect((int) $linea['ubicacion_id'])->toBe($rackA->id)
        ->and($linea['rack_hoy'])->toContain('R1-S1-N1-D (7 u)');
    $pantalla->fillForm(['items' => [['orden_item_id' => $itemId, 'cantidad_recibida' => 4, 'clasificacion' => 'apto', 'ubicacion_id' => $linea['ubicacion_id']]]])
        ->call('confirmar')->assertHasNoFormErrors();
    expect($enRack($rackA))->toBe(11);

    // 2) Se cambia a otro rack.
    Livewire::test(RegistrarRecepcionDropi::class, ['orden' => $oc->id])
        ->fillForm(['items' => [['orden_item_id' => $itemId, 'cantidad_recibida' => 3, 'clasificacion' => 'apto', 'ubicacion_id' => $rackB->id]]])
        ->call('confirmar')->assertHasNoFormErrors();
    expect($enRack($rackB))->toBe(3);

    // 3) Lo que llega dañado no queda en el rack aunque tenga uno escogido.
    Livewire::test(RegistrarRecepcionDropi::class, ['orden' => $oc->id])
        ->fillForm(['items' => [['orden_item_id' => $itemId, 'cantidad_recibida' => 3, 'clasificacion' => 'averia', 'motivo_clasificacion' => 'Cajas rotas', 'ubicacion_id' => $rackA->id]]])
        ->call('confirmar')->assertHasNoFormErrors();
    expect($enRack($rackA))->toBe(11)
        ->and($oc->fresh()->estado)->toBe(EstadoOrdenCompra::Recibida);
});

it('los racks salen en orden de número y uno nuevo se crea desde la recepción, sin duplicarse, para cualquier producto', function () {
    $ComprasDropi = App\Modules\Dropi\Filament\Support\ComprasDropi::class;
    foreach (['R10-S1-N1-D', 'R2-S4-N1-D', 'Z-LOCAL', 'R1-S1-N1-D', 'R6.5-S1-N1', 'R6-S1-N1-D'] as $c) {
        InventarioUbicacion::create(['codigo' => $c, 'nombre' => $c, 'categoria' => CategoriaUbicacion::Venta, 'activa' => true, 'bodega_id' => $this->bodega->id]);
    }

    // 1) Orden de número: el R2 ya no queda después del R10.
    expect(array_values($ComprasDropi::racksDe($this->bodega->id)))
        ->toBe(['R1-S1-N1-D', 'R2-S4-N1-D', 'R6-S1-N1-D', 'R6.5-S1-N1', 'R10-S1-N1-D', 'Z-LOCAL']);

    // 2) Un rack nuevo queda en la bodega, con nombre armado, vendible y con quién lo creó.
    $nuevo = $ComprasDropi::crearRack($this->bodega->id, ' r16-s1-n2-i ', $this->aracely, 'OC-2026-000099');
    expect($nuevo->codigo)->toBe('R16-S1-N2-I')
        ->and($nuevo->nombre)->toBe('Rack 16 · Sección 1 · Nivel 2 · Izquierda')
        ->and($nuevo->bodega_id)->toBe($this->bodega->id)
        ->and($nuevo->disponible_para_venta)->toBeTrue()
        ->and($nuevo->notas)->toContain('OC-2026-000099')->toContain($this->aracely->name)
        ->and($ComprasDropi::racksDe($this->bodega->id))->toHaveKey($nuevo->id);

    // 3) Otro código sin la forma de siempre se guarda con el código como nombre.
    expect($ComprasDropi::crearRack($this->bodega->id, 'Z-MESA', $this->aracely)->nombre)->toBe('Z-MESA');

    // 4) Escribirlo otra vez no lo duplica, y uno desactivado se vuelve a activar.
    $nuevo->forceFill(['activa' => false])->save();
    expect($ComprasDropi::crearRack($this->bodega->id, 'R16-S1-N2-I', $this->aracely)->id)->toBe($nuevo->id)
        ->and($nuevo->fresh()->activa)->toBeTrue()
        ->and(InventarioUbicacion::where('codigo', 'R16-S1-N2-I')->count())->toBe(1);

    // 5) El código de otra ubicación o vacío no se acepta.
    expect(fn () => $ComprasDropi::crearRack($this->bodega->id, $this->bodega->codigo, $this->aracely))->toThrow(DomainException::class, 'ya es de otra ubicación')
        ->and(fn () => $ComprasDropi::crearRack($this->bodega->id, '   ', $this->aracely))->toThrow(DomainException::class, 'Escriba el código');

    // 6) La mercancía entra al rack nuevo al recibir.
    $oc = ocDropiPorPantalla(5, 18000);
    Livewire::test(VerOrdenCompraDropi::class, ['orden' => $oc->id])->callAction('aprobar');
    Livewire::test(RegistrarRecepcionDropi::class, ['orden' => $oc->id])
        ->fillForm(['items' => [['orden_item_id' => $oc->items->first()->id, 'cantidad_recibida' => 5, 'clasificacion' => 'apto', 'ubicacion_id' => $nuevo->id]]])
        ->call('confirmar')->assertHasNoFormErrors();
    expect((int) InventarioMovimiento::where('ubicacion_id', $nuevo->id)->sum('cantidad'))->toBe(5);
});

it('cada recepción lleva su factura interna FC continua, aparte de la del proveedor, y sin factura del proveedor no entra a cuentas por pagar', function () {
    $oc = ocDropiPorPantalla(10, 18000);
    Livewire::test(VerOrdenCompraDropi::class, ['orden' => $oc->id])->callAction('aprobar');
    $itemId = $oc->items->first()->id;
    $recibir = fn (int $cant, ?string $factura) => Livewire::test(RegistrarRecepcionDropi::class, ['orden' => $oc->id])
        ->fillForm(['factura_proveedor' => $factura, 'items' => [['orden_item_id' => $itemId, 'cantidad_recibida' => $cant, 'clasificacion' => 'apto']]])
        ->call('confirmar')->assertHasNoFormErrors();

    $recibir(4, null);
    $recibir(6, 'FE-7788');
    [$sinFactura, $conFactura] = App\Modules\Compras\Models\RecepcionCompra::where('orden_id', $oc->id)->orderBy('id')->get()->all();

    // Consecutivas y sin año; la del proveedor se guarda aparte.
    $n = (int) substr($sinFactura->factura_interna, 3);
    expect($sinFactura->factura_interna)->toMatch('/^FC-\d{6}$/')
        ->and($conFactura->factura_interna)->toBe(sprintf('FC-%06d', $n + 1))
        ->and($sinFactura->factura_proveedor)->toBeNull()
        ->and($conFactura->factura_proveedor)->toBe('FE-7788');

    // Cuentas por pagar sigue contando sólo la que trae factura del proveedor.
    $cxp = app(App\Modules\Compras\Services\CuentasPorPagar::class)->pendientes()->pluck('recepcion_id');
    expect($cxp)->toContain($conFactura->id)->not->toContain($sinFactura->id);

    // Se ve en la orden y en la lista de recepciones.
    Livewire::test(VerOrdenCompraDropi::class, ['orden' => $oc->id])
        ->assertSee($sinFactura->factura_interna)->assertSee($conFactura->factura_interna);
    Livewire::test(App\Modules\Dropi\Filament\Pages\RecepcionesDropi::class)
        ->searchTable($conFactura->factura_interna)->assertCanSeeTableRecords([$conFactura])->assertCanNotSeeTableRecords([$sinFactura]);
});

it('la recepción dice la variante de cada línea (tres «CARRO GOKART» no decían qué color era cada una)', function () {
    // Un producto por variante (el del beforeEach es agregado: no admite variantes).
    $carro = Producto::sinKardexAutomatico(fn () => Producto::create([
        'referencia' => 'DR-CAR', 'nombre' => 'Carro gokart', 'activo' => true, 'desglose_stock' => true, 'precio_proveedor' => 18000,
    ]));
    $rojo = App\Modules\Dropi\Models\ProductoVariante::create(['producto_id' => $carro->id, 'color_codigo' => 'ROJ', 'color_nombre' => 'Rojo', 'codigo_barras' => 'CAR-ROJ']);
    $azul = App\Modules\Dropi\Models\ProductoVariante::create(['producto_id' => $carro->id, 'color_codigo' => 'AZU', 'color_nombre' => 'Azul', 'codigo_barras' => 'CAR-AZU']);

    $oc = ocDropiPorPantalla(2, 18000);
    $linea = $oc->items->first();
    $linea->update(['producto_id' => $carro->id, 'descripcion' => 'Carro gokart', 'variante_id' => $rojo->id]);
    $otra = $linea->replicate();
    $otra->variante_id = $azul->id;
    $otra->save();
    $sinVariante = $linea->replicate();
    $sinVariante->variante_id = null;
    $sinVariante->save();
    Livewire::test(VerOrdenCompraDropi::class, ['orden' => $oc->id])->callAction('aprobar');

    $nombres = collect(Livewire::test(RegistrarRecepcionDropi::class, ['orden' => $oc->id])->get('data.items'))->pluck('descripcion', 'orden_item_id');
    expect($nombres[$linea->id])->toBe('Carro gokart · Rojo · CAR-ROJ')
        ->and($nombres[$otra->id])->toBe('Carro gokart · Azul · CAR-AZU')
        ->and($nombres[$sinVariante->id])->toBe('Carro gokart');
});

it('anular pide motivo y duplicar conserva la línea Dropi', function () {
    $oc = ocDropiPorPantalla(5, 18000);

    Livewire::test(VerOrdenCompraDropi::class, ['orden' => $oc->id])
        ->callAction('duplicar');
    $copia = OrdenCompra::latest('id')->first();
    expect($copia->id)->not->toBe($oc->id)
        ->and($copia->linea_negocio)->toBe(LineaNegocio::Dropi);

    Livewire::test(VerOrdenCompraDropi::class, ['orden' => $oc->id])
        ->callAction('anular', ['motivo' => 'corto'])
        ->assertHasFormErrors(['motivo']);
    Livewire::test(VerOrdenCompraDropi::class, ['orden' => $oc->id])
        ->callAction('anular', ['motivo' => 'El proveedor no tiene el producto'])
        ->assertHasNoFormErrors();
    expect($oc->fresh()->estado)->toBe(EstadoOrdenCompra::Anulada);
});

it('duplicar desde /app también conserva la línea (antes la copia nacía de Great Baby)', function () {
    $oc = ocDropiPorPantalla(5, 18000);

    $this->post("/app/compras/oc/{$oc->id}/duplicar")->assertRedirect();

    expect(OrdenCompra::latest('id')->first()->linea_negocio)->toBe(LineaNegocio::Dropi);
});

it('desde el panel de Dropi no se abre una orden de Great Baby', function () {
    $gb = CrearOrdenCompra::run([
        'proveedor_id' => $this->proveedor->id, 'bodega_id' => $this->bodega->id,
        'items' => [['descripcion' => 'GB', 'cantidad' => 1, 'precio_unit' => 1000]],
    ]);
    expect($gb->linea_negocio)->toBe(LineaNegocio::GreatBaby);

    $this->actingAs($this->aracely)->get(VerOrdenCompraDropi::getUrl(['orden' => $gb->id]))->assertNotFound();
    $this->actingAs($this->aracely)->get(RegistrarRecepcionDropi::getUrl(['orden' => $gb->id]))->assertNotFound();
});

it('el proveedor se crea desde la orden con la misma regla que /app', function () {
    $this->actingAs($this->aracely);
    Contacto::create(['numero_documento' => '800999888', 'nombre_completo' => 'Ya es cliente', 'es_cliente' => true, 'es_proveedor' => false]);

    $r = \App\Modules\Compras\Actions\RegistrarProveedor::run(['nombre' => 'Otro nombre', 'tipo_documento' => 'NIT', 'numero_documento' => '800999888']);

    expect($r['ya_existia'])->toBeTrue()
        ->and($r['contacto']->es_proveedor)->toBeTrue()
        ->and(Contacto::where('numero_documento', '800999888')->count())->toBe(1);
});

it('el Alistador no arma órdenes de Dropi', function () {
    $alistador = User::factory()->create();
    $alistador->assignRole(Role::firstOrCreate(['name' => 'Alistador', 'guard_name' => 'web']));

    $this->actingAs($alistador)->get(NuevaOrdenCompraDropi::getUrl())->assertForbidden();
});

function pelucheConColor(): array
{
    $p = Producto::sinKardexAutomatico(fn () => Producto::create([
        'referencia' => 'AND2512-18', 'nombre' => 'Peluche de Jesus Que Respira', 'activo' => true, 'desglose_stock' => true, 'precio_proveedor' => 20116,
    ]));
    $azul = App\Modules\Dropi\Models\ProductoVariante::create(['producto_id' => $p->id, 'color_codigo' => '02', 'color_nombre' => 'Azul', 'codigo_barras' => 'AND2512-18-02']);

    return [$p, $azul];
}

it('lo que lleva inventario por color no se compra sin color, y volver a tocar el producto no lo borra (peluche, 14-dic)', function () {
    [$peluche, $azul] = pelucheConColor();
    $this->actingAs($this->aracely);
    $linea = ['producto_id' => $peluche->id, 'descripcion' => 'Peluche', 'cantidad' => 1, 'precio_unit' => 20116, 'descuento_pct' => 0, 'iva_pct' => 0];
    $pagina = Livewire::test(NuevaOrdenCompraDropi::class)
        ->fillForm(['proveedor_id' => $this->proveedor->id, 'bodega_id' => $this->bodega->id, 'items' => [$linea]])
        ->call('crear')
        ->assertHasFormErrors(['items.0.variante_id' => 'required']);
    expect(OrdenCompra::count())->toBe(0);

    $pagina->set('data.items.0.variante_id', $azul->id)
        ->set('data.items.0.producto_id', $peluche->id);
    expect((int) $pagina->get('data.items.0.variante_id'))->toBe($azul->id);

    // Otro producto sí lo quita: el color era del peluche.
    $pagina->set('data.items.0.producto_id', $this->producto->id);
    expect($pagina->get('data.items.0.variante_id'))->toBeNull();

    $pagina->set('data.items.0.producto_id', $peluche->id)->set('data.items.0.variante_id', $azul->id)
        ->call('crear')->assertHasNoFormErrors();
    expect(OrdenCompra::latest('id')->first()->items->first()->variante_id)->toBe($azul->id);
});

it('una orden vieja sin color lo pide al recibir y entra a esa variante', function () {
    [$peluche, $azul] = pelucheConColor();
    $oc = ocDropiPorPantalla(2, 20116);
    $oc->items->first()->update(['producto_id' => $peluche->id, 'descripcion' => 'Peluche', 'variante_id' => null]);
    Livewire::test(VerOrdenCompraDropi::class, ['orden' => $oc->id])->callAction('aprobar');

    $pagina = Livewire::test(RegistrarRecepcionDropi::class, ['orden' => $oc->id]);
    $k = array_key_first($pagina->get('data.items'));
    $pagina->call('confirmar')->assertHasFormErrors(["items.{$k}.variante_id" => 'required']);
    expect(RecepcionCompra::count())->toBe(0);

    $pagina->set("data.items.{$k}.variante_id", $azul->id)->call('confirmar')->assertHasNoFormErrors();
    expect((int) InventarioMovimiento::where('variante_id', $azul->id)->sum('cantidad'))->toBe(2)
        ->and((int) InventarioMovimiento::where('producto_id', $peluche->id)->whereNull('variante_id')->sum('cantidad'))->toBe(0)
        ->and($oc->items()->first()->variante_id)->toBe($azul->id);
});
