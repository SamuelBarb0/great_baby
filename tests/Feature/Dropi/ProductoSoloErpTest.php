<?php

use App\Models\Contacto;
use App\Models\User;
use App\Modules\Contabilidad\Enums\DestinoFiscal;
use App\Modules\Catalogo\Models\Impuesto;
use App\Modules\Compras\Models\OrdenCompra;
use App\Modules\Dropi\Actions\CrearProductoSoloErp;
use App\Modules\Dropi\Actions\VentasDirectas;
use App\Modules\Dropi\Enums\CategoriaUbicacion;
use App\Modules\Dropi\Filament\Pages\CatalogoProductosDropi;
use App\Modules\Dropi\Filament\Pages\NuevaOrdenCompraDropi;
use App\Modules\Dropi\Filament\Pages\RegistrarRecepcionDropi;
use App\Modules\Dropi\Filament\Pages\VerOrdenCompraDropi;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\VentaDirecta;
use App\Modules\Dropi\Services\CatalogoDropi;
use App\Modules\Dropi\Services\ProductosSinDropi;
use App\Support\PasoNoPermitido;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

/*
 * Productos «Sólo ERP» (audio del 16-dic-2026): se compran y se facturan por
 * bodega sin pasar por Dropi, y se crean desde la misma orden de compra.
 */

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    $this->seed(Database\Seeders\PermisosSeeder::class);
    Filament::setCurrentPanel('admin');
    $this->aracely = User::factory()->create();
    $this->aracely->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $this->actingAs($this->aracely);

    Impuesto::firstOrCreate(['codigo' => 'IVA-19'], ['nombre' => 'IVA 19%', 'tipo' => 'iva', 'porcentaje' => 19, 'activo' => true]);
    $this->bodega = InventarioUbicacion::create(['codigo' => 'ECO-1', 'nombre' => 'Bodega e-commerce', 'categoria' => CategoriaUbicacion::Venta, 'activa' => true]);
    $this->proveedor = Contacto::create(['numero_documento' => '901222333', 'nombre_completo' => 'Juguetes del Valle', 'es_proveedor' => true, 'es_cliente' => true]);
    $this->bici = Producto::sinKardexAutomatico(fn () => Producto::create([
        'referencia' => 'DROPI-1969368', 'nombre' => 'BICICLETA CON CANASTO PARA NIÑA', 'activo' => true, 'desglose_stock' => false,
    ]));
    $this->bici->agregarReferencia('XT-601', null, null);
});

function seCrear(array $datos): Producto
{
    return CrearProductoSoloErp::run($datos);
}

it('se crea con el «+» de la orden, se recibe y se factura sin tocar Dropi', function () {
    $deshacer = Repeater::fake();
    $pantalla = Livewire::test(NuevaOrdenCompraDropi::class)
        ->fillForm(['proveedor_id' => $this->proveedor->id, 'bodega_id' => $this->bodega->id, 'items' => [['producto_id' => null, 'cantidad' => 1]]])
        ->callAction(TestAction::make('createOption')->schemaComponent('items.0.producto_id'), data: [
            'nombre' => ' Andador  de madera ', 'referencia' => '', 'colores' => [], 'lleva_iva' => true, 'precio_venta' => '119.000',
        ])
        ->assertHasNoFormErrors();

    $p = Producto::where('solo_erp', true)->sole();
    expect($p->only(['referencia', 'nombre', 'dropi_sku', 'desglose_stock', 'activo']))
        ->toBe(['referencia' => 'ERP-0001', 'nombre' => 'Andador de madera', 'dropi_sku' => null, 'desglose_stock' => false, 'activo' => true])
        ->and((float) $p->precio_dropi)->toBe(119000.0)
        ->and((float) $p->impuesto->porcentaje)->toBe(19.0)
        ->and(InventarioMovimiento::where('producto_id', $p->id)->exists())->toBeFalse();

    // Queda escogido en el renglón, con su descripción.
    $pantalla->assertFormSet(['items.0.producto_id' => $p->id, 'items.0.descripcion' => 'Andador de madera'])
        ->fillForm(['items.0.precio_unit' => 60000, 'items.0.descuento_pct' => 0, 'items.0.iva_pct' => 0])
        ->call('crear')->assertHasNoFormErrors();
    $oc = OrdenCompra::latest('id')->firstOrFail();
    Livewire::test(VerOrdenCompraDropi::class, ['orden' => $oc->id])->callAction('aprobar');
    Livewire::test(RegistrarRecepcionDropi::class, ['orden' => $oc->id])
        ->fillForm(['items' => [['orden_item_id' => $oc->items->first()->id, 'cantidad_recibida' => 1, 'clasificacion' => 'apto']]])
        ->call('confirmar')->assertHasNoFormErrors();
    $deshacer();
    expect((int) InventarioMovimiento::where('producto_id', $p->id)->sum('cantidad'))->toBe(1);

    // Recibido, y aun así no «falta» en Dropi ni se puede mandar por error.
    $sinDropi = app(ProductosSinDropi::class);
    expect(array_column($sinDropi->lista(), 'referencia'))->not->toContain('ERP-0001')
        ->and(fn () => $sinDropi->cargaCrear($p, $this->aracely->id))->toThrow(DomainException::class, 'Sólo ERP');

    $v = VentasDirectas::guardar([
        'contacto_id' => $this->proveedor->id, 'destino_fiscal' => DestinoFiscal::Interno->value, 'motivo_destino' => 'Venta de bodega',
        'items' => [['producto_id' => $p->id, 'cantidad' => 1, 'precio_unit' => 119000]],
    ], $this->aracely);
    VentasDirectas::aceptar($v);
    expect(VentasDirectas::facturar($v->refresh(), $this->aracely)->estado)->toBe(VentaDirecta::FACTURADA)
        ->and((int) InventarioMovimiento::where('producto_id', $p->id)->sum('cantidad'))->toBe(0);

    // Sin la marca vuelve a ser uno de los que faltan por crear allá.
    $p->update(['solo_erp' => false]);
    expect(array_column($sinDropi->lista(), 'referencia'))->toContain('ERP-0001');
});

it('con colores crea una variante por color, con su código de barras', function () {
    $p = seCrear(['nombre' => 'Tobogán plegable', 'referencia' => 'TOB-1', 'colores' => ['Azul', 'Rosado', 'azul']]);

    expect($p->desglose_stock)->toBeTrue()
        ->and($p->variantes()->orderBy('id')->pluck('color_nombre')->all())->toBe(['Azul', 'Rosado'])
        ->and($p->variantes()->whereNull('codigo_barras')->count())->toBe(0)
        ->and($p->impuesto_id)->toBeNull();
});

it('una referencia que ya existe no se repite: principal, alterna, en la papelera o SKU de Dropi', function () {
    Producto::create(['referencia' => 'VIEJO-1', 'nombre' => 'Viejo', 'activo' => true])->delete();
    Storage::disk('local')->put(CatalogoDropi::FOTO, json_encode(['leido_at' => now()->toIso8601String(), 'productos' => [
        ['id' => 777, 'nombre' => 'Moto', 'sku' => 'MT-9', 'llaves' => []],
    ]]));

    expect(CrearProductoSoloErp::errorReferencia('dropi-1969368'))->toContain('BICICLETA CON CANASTO')
        ->and(CrearProductoSoloErp::errorReferencia('XT-601'))->toContain('DROPI-1969368')
        ->and(CrearProductoSoloErp::errorReferencia('VIEJO-1'))->toContain('papelera')
        ->and(CrearProductoSoloErp::errorReferencia('mt-9'))->toContain('ya está en Dropi')
        ->and(CrearProductoSoloErp::errorReferencia('NUEVA-1'))->toBeNull();

    Livewire::test(CatalogoProductosDropi::class)
        ->callAction('nuevoSoloErp', data: ['nombre' => 'Carpa', 'referencia' => 'XT-601'])
        ->assertHasFormErrors(['referencia']);
    expect(Producto::where('nombre', 'Carpa')->exists())->toBeFalse();
});

it('un nombre parecido hay que confirmarlo; uno distinto pasa derecho', function () {
    expect(CrearProductoSoloErp::parecidos('Bicicletas canasto'))->toBe(['DROPI-1969368 · BICICLETA CON CANASTO PARA NIÑA'])
        ->and(CrearProductoSoloErp::parecidos('Carpa de camping'))->toBe([])
        ->and(fn () => seCrear(['nombre' => 'Bicicleta con canasto']))->toThrow(PasoNoPermitido::class, 'parecidos');

    Livewire::test(CatalogoProductosDropi::class)
        ->callAction('nuevoSoloErp', data: ['nombre' => 'Bicicleta con canasto'])
        ->assertHasFormErrors(['es_nuevo']);
    Livewire::test(CatalogoProductosDropi::class)
        ->callAction('nuevoSoloErp', data: ['nombre' => 'Bicicleta con canasto', 'es_nuevo' => true])
        ->assertHasNoFormErrors();
    expect(Producto::where('nombre', 'Bicicleta con canasto')->value('solo_erp'))->toBeTrue();
});

it('la referencia que pone el ERP sigue la última usada', function () {
    expect(seCrear(['nombre' => 'Carpa'])->referencia)->toBe('ERP-0001')
        ->and(seCrear(['nombre' => 'Piscina'])->referencia)->toBe('ERP-0002');
});

it('«Buscar producto» marca y desmarca, y al marcado no le ofrece «Crear en Dropi»', function () {
    $p = seCrear(['nombre' => 'Carpa']);
    $this->bici->forceFill(['dropi_sku' => '1969368'])->save();

    Livewire::test(CatalogoProductosDropi::class)
        ->assertActionHidden(TestAction::make('crearEnDropi')->table($p))
        ->assertActionHidden(TestAction::make('soloErp')->table($this->bici))
        ->callAction(TestAction::make('soloErp')->table($p));
    expect($p->fresh()->solo_erp)->toBeFalse();
    Livewire::test(CatalogoProductosDropi::class)->assertActionVisible(TestAction::make('crearEnDropi')->table($p->fresh()));
});

it('quien no puede crear productos no ve el botón', function () {
    $otro = User::factory()->create();
    $otro->givePermissionTo(Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'dropi_productos', 'guard_name' => 'web']));
    $this->actingAs($otro);

    expect(App\Modules\Dropi\Filament\Support\ProductoSoloErpForm::puede())->toBeFalse();
});

it('las otras referencias también encuentran el producto al vender y al comprar', function () {
    foreach (['XT-601', 'xt601', 'canasto xt601'] as $texto) {
        expect(VentasDirectas::buscarProductos($texto))->toBe([$this->bici->id => 'DROPI-1969368 · BICICLETA CON CANASTO PARA NIÑA']);
    }
});
