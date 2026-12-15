<?php

/**
 * Ventas directas del e-commerce (Lahida, reunión del 30-nov-2026): los
 * clientes que no compran por Dropi, con cotización → pedido → factura, y la
 * mercancía que sale del inventario con su costo.
 */

use App\Auth\Permisos;
use App\Models\Contacto;
use App\Models\User;
use App\Modules\Cartera\Models\FacturaVenta;
use App\Modules\Cartera\Models\MovimientoContable;
use App\Modules\Contabilidad\Enums\DestinoFiscal;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Dropi\Actions\VentasDirectas;
use App\Modules\Dropi\Filament\Pages\VentasDirectasDropi;
use App\Modules\Dropi\Models\DropiVinculoProducto;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Modules\Dropi\Models\VentaDirecta;
use App\Modules\Dropi\Services\CatalogoDropi;
use App\Support\PasoNoPermitido;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Illuminate\Support\Facades\Queue::fake();
    $this->user = User::factory()->create();
    $this->cliente = Contacto::create(['numero_documento' => '91234567', 'nombre_completo' => 'Don Jorge', 'es_cliente' => true, 'ciudad' => 'Bucaramanga']);
    $this->bodega = InventarioUbicacion::create(['codigo' => 'BOD-VD', 'nombre' => 'Bodega venta', 'activa' => true, 'categoria' => 'venta']);
    $this->producto = Producto::create(['referencia' => 'CUBO-1', 'nombre' => 'Cubo sensorial', 'activo' => true, 'desglose_stock' => false]);
    $this->producto->forceFill(['precio_dropi' => 20000])->save();
    InventarioMovimiento::create(['producto_id' => $this->producto->id, 'ubicacion_id' => $this->bodega->id,
        'tipo' => 'entrada_compra', 'cantidad' => 10, 'costo_unit' => 8000]);
});

function vdCotizacion(array $items, array $extra = []): VentaDirecta
{
    return VentasDirectas::guardar($extra + [
        'contacto_id' => test()->cliente->id,
        'destino_fiscal' => DestinoFiscal::Interno->value,
        'motivo_destino' => 'Venta a empleado, no se declara',
        'items' => $items,
    ], test()->user);
}

function vdSaldo(int $productoId): int
{
    return (int) InventarioMovimiento::where('producto_id', $productoId)->whereNull('variante_id')->sum('cantidad');
}

it('cotización → pedido → factura: sale del inventario con su costo y con las cuentas de Dropi', function () {
    $v = vdCotizacion([['producto_id' => $this->producto->id, 'cantidad' => 2, 'precio_unit' => 20000]]);
    expect($v->numero)->toBe('VD-'.now('America/Bogota')->year.'-000001')
        ->and($v->estado)->toBe(VentaDirecta::COTIZACION)
        ->and((float) $v->total)->toBe(40000.0)
        ->and($v->items->first()->descripcion)->toBe('Cubo sensorial');

    expect(fn () => VentasDirectas::facturar($v, $this->user))->toThrow(PasoNoPermitido::class, 'aceptar la cotización');

    VentasDirectas::aceptar($v);
    $v = VentasDirectas::facturar($v->refresh(), $this->user);

    $f = FacturaVenta::findOrFail($v->factura_venta_id);
    expect($v->estado)->toBe(VentaDirecta::FACTURADA)
        ->and($f->linea_negocio)->toBe(LineaNegocio::Dropi)
        // Consecutivo de Dropi, no el de Great Baby (FV-…).
        ->and($f->numero)->toStartWith('DRP-')
        ->and($f->destino_fiscal)->toBe(DestinoFiscal::Interno)
        ->and((float) $f->total)->toBe(40000.0)
        ->and(vdSaldo($this->producto->id))->toBe(8);

    $egreso = InventarioMovimiento::where('referencia_tipo', VentasDirectas::REFERENCIA)->where('referencia_id', $v->id)->sole();
    expect((int) $egreso->cantidad)->toBe(-2)->and((float) $egreso->costo_unit)->toBe(8000.0);

    $costo = MovimientoContable::where('origen_type', VentaDirecta::class)->where('origen_id', $v->id)->get();
    expect((float) $costo->sum('debe'))->toBe(16000.0)
        ->and($costo->firstWhere('debe', '>', 0)->cuenta_puc)->toBe((string) setting('contable.cta_dropi_costo_default'))
        ->and($costo->first()->linea_negocio)->toBe(LineaNegocio::Dropi);

    // Facturada no se anula ni se factura de nuevo.
    expect(fn () => VentasDirectas::anular($v))->toThrow(PasoNoPermitido::class, 'Anular factura')
        ->and(fn () => VentasDirectas::facturar($v, $this->user))->toThrow(PasoNoPermitido::class);
});

it('sin inventario suficiente no factura nada', function () {
    $v = VentasDirectas::aceptar(vdCotizacion([['producto_id' => $this->producto->id, 'cantidad' => 15, 'precio_unit' => 20000]]));

    expect(fn () => VentasDirectas::facturar($v, $this->user))->toThrow(PasoNoPermitido::class, 'pide 15, hay 10');
    expect($v->refresh()->estado)->toBe(VentaDirecta::PEDIDO)
        ->and(FacturaVenta::count())->toBe(0)
        ->and(vdSaldo($this->producto->id))->toBe(10);
});

it('pide la variante en los productos por variante y el motivo si no va a SIIGO', function () {
    $porColor = Producto::create(['referencia' => 'CHUPO-1', 'nombre' => 'Chupo', 'activo' => true, 'desglose_stock' => true]);
    $azul = ProductoVariante::create(['producto_id' => $porColor->id, 'color_codigo' => 'AZU', 'color_nombre' => 'Azul', 'codigo_barras' => '7700000000701']);

    expect(fn () => vdCotizacion([['producto_id' => $porColor->id, 'cantidad' => 1, 'precio_unit' => 5000]]))
        ->toThrow(PasoNoPermitido::class, 'se maneja por variantes');
    expect(fn () => vdCotizacion([['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unit' => 5000]], ['motivo_destino' => '']))
        ->toThrow(PasoNoPermitido::class, 'por qué');

    $v = vdCotizacion([['producto_id' => $porColor->id, 'variante_id' => $azul->id, 'cantidad' => 1, 'precio_unit' => 5000, 'descuento_pct' => 10]]);
    expect($v->items->first()->descripcion)->toBe('Chupo · Azul')->and((float) $v->total)->toBe(4500.0);

    // Se corrige mientras es cotización o pedido (3-dic-2026: el pedido nace
    //   directo y hay que poder arreglarlo antes de facturar); anulada, ya no.
    VentasDirectas::aceptar($v);
    $v = VentasDirectas::guardar(['contacto_id' => $this->cliente->id, 'items' => [
        ['producto_id' => $porColor->id, 'variante_id' => $azul->id, 'cantidad' => 2, 'precio_unit' => 5000],
    ]], $this->user, $v->refresh());
    expect($v->estado)->toBe(VentaDirecta::PEDIDO)->and((float) $v->total)->toBe(10000.0);
    VentasDirectas::anular($v);
    expect(fn () => VentasDirectas::guardar(['contacto_id' => $this->cliente->id, 'items' => []], $this->user, $v->refresh()))
        ->toThrow(PasoNoPermitido::class, 'Sólo se corrige una cotización o un pedido');
});

it('la pantalla se abre con permiso de facturas y el PDF sale', function () {
    $this->seed(Database\Seeders\PermisosSeeder::class);
    $rol = Role::firstOrCreate(['name' => 'Contador', 'guard_name' => 'web']);
    $rol->syncPermissions(collect(Permisos::MATRIZ)->filter(fn ($roles) => in_array('Contador', $roles, true))
        ->keys()->flatMap(fn ($s) => Permisos::permisosDe($s))->all());
    $this->user->assignRole($rol);
    $this->actingAs($this->user);
    Filament::setCurrentPanel('admin');

    $v = vdCotizacion([['producto_id' => $this->producto->id, 'cantidad' => 3, 'precio_unit' => 20000]]);
    Livewire::test(VentasDirectasDropi::class)
        ->assertCanSeeTableRecords([$v])
        ->callTableAction('aceptar', $v)->assertHasNoTableActionErrors()
        ->callTableAction('facturar', $v)->assertHasNoTableActionErrors();
    expect($v->refresh()->estado)->toBe(VentaDirecta::FACTURADA);

    // «Ver factura» abre la factura dentro del panel de Dropi (11-dic-2026: daba 404).
    $url = \App\Modules\Dropi\Filament\Pages\VerFacturaDropi::urlDe($v->factura_venta_id);
    Livewire::test(VentasDirectasDropi::class)->assertTableActionHasUrl('verFactura', $url, $v);
    $this->get($url)->assertOk();

    Livewire::test(VentasDirectasDropi::class)
        ->callTableAction('anularFactura', $v, ['motivo' => 'Se facturó por error'])->assertHasNoTableActionErrors();
    expect($v->refresh()->estado)->toBe(VentaDirecta::ANULADA)
        ->and(vdSaldo($this->producto->id))->toBe(10);

    $otra = vdCotizacion([['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unit' => 20000]]);
    $this->get(route('dropi.venta-directa.pdf', $otra))->assertOk()->assertHeader('content-type', 'application/pdf');

    $this->actingAs(User::factory()->create());
    expect(VentasDirectasDropi::canAccess())->toBeFalse();
});

it('«Nuevo pedido» nace como pedido y se factura sin pasar por cotización ni «Aceptar»', function () {
    $v = VentasDirectas::crearPedido([
        'contacto_id' => $this->cliente->id,
        'items' => [['producto_id' => $this->producto->id, 'cantidad' => 2, 'precio_unit' => 20000]],
    ], $this->user);

    expect($v->estado)->toBe(VentaDirecta::PEDIDO)
        ->and(VentasDirectas::facturar($v, $this->user)->estado)->toBe(VentaDirecta::FACTURADA)
        ->and(vdSaldo($this->producto->id))->toBe(8);
});

it('la pistola agrega el producto con su precio de Dropi y suma si se escanea otra vez', function () {
    $p = Producto::create(['referencia' => 'COCHE-VD', 'nombre' => 'Coche', 'activo' => true, 'desglose_stock' => true]);
    $p->forceFill(['precio_dropi' => 90000])->save();
    $azul = ProductoVariante::create(['producto_id' => $p->id, 'color_codigo' => 'AZU', 'color_nombre' => 'Azul', 'codigo_barras' => '7700000000111']);

    // El renglón vacío con que abre el formulario se reemplaza.
    $r = VentasDirectas::agregarPorCodigo(['x' => ['producto_id' => null, 'cantidad' => 1]], ' 7700000000111 ');
    expect($r['ok'])->toBeTrue()
        ->and(array_values($r['items']))->toHaveCount(1)
        ->and(array_values($r['items'])[0])->toMatchArray(['producto_id' => $p->id, 'variante_id' => $azul->id, 'cantidad' => 1, 'precio_unit' => 90000.0]);

    $r = VentasDirectas::agregarPorCodigo($r['items'], '7700000000111');
    $r = VentasDirectas::agregarPorCodigo($r['items'], 'cubo-1'); // agregado: por referencia
    $items = array_values($r['items']);
    expect($items)->toHaveCount(2)
        ->and((float) $items[0]['cantidad'])->toBe(2.0)
        ->and($items[1])->toMatchArray(['producto_id' => $this->producto->id, 'variante_id' => null, 'precio_unit' => 20000.0]);

    $r = VentasDirectas::agregarPorCodigo($r['items'], 'NO-EXISTE');
    expect($r['ok'])->toBeFalse()->and($r['mensaje'])->toContain('NO-EXISTE')->and($r['items'])->toHaveCount(2);

    // Y el pedido se guarda con lo escaneado.
    $v = VentasDirectas::crearPedido(['contacto_id' => $this->cliente->id, 'items' => $r['items']], $this->user);
    expect($v->items()->count())->toBe(2);
});

it('el buscador de producto lista al abrir y busca palabra por palabra, también por color', function () {
    $bici = Producto::create(['referencia' => 'BICI-OJ', 'nombre' => 'Bicicleta de equilibrio ojitos', 'activo' => true, 'desglose_stock' => true]);
    ProductoVariante::create(['producto_id' => $bici->id, 'color_codigo' => 'AZU', 'color_nombre' => 'Azul', 'codigo_barras' => '7700000000999']);
    $otra = Producto::create(['referencia' => 'BICI-RO', 'nombre' => 'Bicicleta roja', 'activo' => true, 'desglose_stock' => false]);
    $vieja = Producto::create(['referencia' => 'BICI-OLD', 'nombre' => 'Bicicleta vieja', 'activo' => false, 'desglose_stock' => false]);

    // Con la caja vacía ya hay productos (sólo activos).
    $todos = VentasDirectas::buscarProductos();
    expect($todos)->toHaveKeys([$bici->id, $otra->id, $this->producto->id])
        ->and($todos)->not->toHaveKey($vieja->id);

    // «Bicicleta azul»: «azul» es el color de una variante, no parte del nombre.
    expect(array_keys(VentasDirectas::buscarProductos('Bicicleta azul')))->toBe([$bici->id])
        ->and(array_keys(VentasDirectas::buscarProductos('ojitos  bici')))->toBe([$bici->id])
        ->and(VentasDirectas::buscarProductos('bicicleta'))->toHaveKeys([$bici->id, $otra->id])
        ->and(VentasDirectas::buscarProductos('100%'))->toBe([]);
});

it('al escribir en «Producto» o en «Cliente» del formulario sí busca (video de bodega, 10-dic: «no me salen los productos»)', function () {
    // Filament le pasa el texto al closure POR NOMBRE ($search). Con `fn (string $s)`
    //   cada tecla lanzaba «[$s] was unresolvable» y el campo quedaba sin resultados.
    $campos = [];
    $recorrer = function (array $componentes) use (&$recorrer, &$campos) {
        foreach ($componentes as $c) {
            // Un botón dentro del formulario («Agregar otro cobro») no es un campo.
            if (! $c instanceof \Filament\Schemas\Components\Component) {
                continue;
            }
            if ($c instanceof \Filament\Forms\Components\Select) {
                $campos[$c->getName()] = $c;
            }
            $hijos = (new ReflectionProperty($c, 'childComponents'))->getValue($c);
            foreach ($hijos as $grupo) {
                $recorrer(is_array($grupo) ? $grupo : []);
            }
        }
    };
    $recorrer((new ReflectionMethod(VentasDirectasDropi::class, 'formulario'))->invoke(null));

    expect($campos['producto_id']->getSearchResults('cubo'))->toHaveKey($this->producto->id)
        ->and($campos['contacto_id']->getSearchResults('jorge'))->toHaveKey($this->cliente->id);
});

it('anular una venta facturada hace la nota crédito, devuelve la mercancía con su costo y reversa el costo de ventas', function () {
    $v = VentasDirectas::aceptar(vdCotizacion([['producto_id' => $this->producto->id, 'cantidad' => 2, 'precio_unit' => 20000]]));
    $v = VentasDirectas::facturar($v, $this->user);
    expect(vdSaldo($this->producto->id))->toBe(8);

    expect(fn () => VentasDirectas::anularFactura($v, 'corto', $this->user))->toThrow(PasoNoPermitido::class, 'motivo');

    $nc = VentasDirectas::anularFactura($v, 'El cliente no se llevó la mercancía', $this->user);
    $f = FacturaVenta::findOrFail($v->factura_venta_id);

    expect($v->refresh()->estado)->toBe(VentaDirecta::ANULADA)
        ->and((int) $nc->factura_id)->toBe($f->id)
        ->and((float) $nc->valor)->toBe(40000.0)
        ->and($nc->motivo)->toContain($v->numero)
        // La mercancía vuelve a la misma bodega y con el mismo costo.
        ->and(vdSaldo($this->producto->id))->toBe(10);

    $reingreso = InventarioMovimiento::where('referencia_tipo', VentasDirectas::REFERENCIA)
        ->where('referencia_id', $v->id)->where('cantidad', '>', 0)->sole();
    expect((int) $reingreso->cantidad)->toBe(2)
        ->and((float) $reingreso->costo_unit)->toBe(8000.0)
        ->and((int) $reingreso->ubicacion_id)->toBe($this->bodega->id);

    // El costo de ventas queda en cero: lo que se cargó al facturar se reversa.
    $costo = MovimientoContable::where('origen_type', VentaDirecta::class)->where('origen_id', $v->id)->get();
    $cta = (string) setting('contable.cta_dropi_costo_default');
    expect((float) $costo->where('cuenta_puc', $cta)->sum('debe') - (float) $costo->where('cuenta_puc', $cta)->sum('haber'))->toBe(0.0)
        ->and(round((float) $costo->sum('debe') - (float) $costo->sum('haber'), 2))->toBe(0.0)
        // La nota crédito le baja el saldo a la factura.
        ->and((float) $f->refresh()->saldo)->toBe(0.0);

    // Ya anulada no se anula otra vez.
    expect(fn () => VentasDirectas::anularFactura($v, 'Otra vez por error', $this->user))->toThrow(PasoNoPermitido::class, 'Sólo se anula una venta facturada');
});

it('«Imprimir factura» y «Registrar pago» desde Ventas directas y desde la factura (audio de la señora Lahida, 11-dic)', function () {
    $this->seed(Database\Seeders\PermisosSeeder::class);
    // Un rol que factura ventas directas pero no es contable: el PDF del ERP
    //   antes le daba 403.
    $rol = Role::firstOrCreate(['name' => 'Bodega VD', 'guard_name' => 'web']);
    $rol->syncPermissions(Permisos::permisosDe('facturas'));
    $this->user->assignRole($rol);
    $this->actingAs($this->user);
    Filament::setCurrentPanel('admin');
    expect($this->user->refresh()->esContable())->toBeFalse();

    $v = VentasDirectas::crearPedido([
        'contacto_id' => $this->cliente->id, 'destino_fiscal' => DestinoFiscal::Interno->value,
        'motivo_destino' => 'Venta a empleado, no se declara',
        'items' => [['producto_id' => $this->producto->id, 'cantidad' => 2, 'precio_unit' => 20000]],
    ], $this->user);
    $v = VentasDirectas::facturar($v, $this->user);
    $f = FacturaVenta::findOrFail($v->factura_venta_id);
    $saldo = (float) $f->saldo;
    expect($saldo)->toBeGreaterThan(0);

    // El número de factura se ve debajo del de la venta y se busca por él.
    $otraVenta = VentasDirectas::crearPedido([
        'contacto_id' => $this->cliente->id, 'destino_fiscal' => DestinoFiscal::Interno->value,
        'motivo_destino' => 'Venta a empleado, no se declara',
        'items' => [['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unit' => 20000]],
    ], $this->user);
    Livewire::test(VentasDirectasDropi::class)
        ->assertSee("Factura {$f->numero}")
        ->searchTable($f->numero)->assertCanSeeTableRecords([$v])->assertCanNotSeeTableRecords([$otraVenta]);
    $otraVenta->delete();

    // Imprimir: el PDF del ERP, también para quien no es contable.
    $pdf = route('cartera.factura.pdf', $f->id, false);
    Livewire::test(VentasDirectasDropi::class)->assertTableActionHasUrl('imprimir', $pdf, $v);
    $this->get($pdf)->assertOk()->assertHeader('content-type', 'application/pdf');

    // Un abono desde la tabla y el resto desde la factura.
    Livewire::test(VentasDirectasDropi::class)
        ->assertTableActionVisible('registrarPago', $v)
        ->callTableAction('registrarPago', $v, ['monto' => 10000, 'fecha' => now()->toDateString(), 'medio' => 'efectivo', 'referencia' => null])
        ->assertHasNoTableActionErrors();
    expect((float) $f->refresh()->saldo)->toBe(round($saldo - 10000, 2))
        ->and($f->pagos()->count())->toBe(1);

    Livewire::test(\App\Modules\Dropi\Filament\Pages\VerFacturaDropi::class, ['factura' => $f->id])
        ->assertActionVisible('imprimir')
        ->callAction('registrarPago', ['monto' => $saldo - 10000, 'fecha' => now()->toDateString(), 'medio' => 'transferencia', 'referencia' => 'TRF-123'])
        ->assertHasNoActionErrors();
    expect((float) $f->refresh()->saldo)->toBe(0.0)
        ->and($f->pagos()->latest('id')->first()->referencia)->toBe('TRF-123');

    // Pagada: el botón ya no sale y la acción no deja pasar otro pago.
    Livewire::test(VentasDirectasDropi::class)->assertTableActionHidden('registrarPago', $v);
    expect(fn () => VentasDirectas::registrarPago($f->id, 1000, now()->toDateString(), 'efectivo', null, $this->user))
        ->toThrow(PasoNoPermitido::class, 'ya está pagada');

    // Una factura que no es de Dropi sigue cerrada para este rol.
    $vOtra = VentasDirectas::facturar(VentasDirectas::crearPedido([
        'contacto_id' => $this->cliente->id, 'destino_fiscal' => DestinoFiscal::Interno->value,
        'motivo_destino' => 'Venta a empleado, no se declara',
        'items' => [['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unit' => 20000]],
    ], $this->user), $this->user);
    Illuminate\Support\Facades\DB::table('facturas_venta')->where('id', $vOtra->factura_venta_id)->update(['linea_negocio' => LineaNegocio::GreatBaby->value]);
    $otra = FacturaVenta::findOrFail($vOtra->factura_venta_id);
    $this->get(route('cartera.factura.pdf', $otra->id, false))->assertForbidden();
    expect(fn () => VentasDirectas::registrarPago($otra->id, 1000, now()->toDateString(), 'efectivo', null, $this->user))
        ->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class);
});

it('el comprobante de la transferencia se sube al registrar el pago o después, y sólo lo abre quien ve la factura', function () {
    Illuminate\Support\Facades\Storage::fake('local');
    $this->seed(Database\Seeders\PermisosSeeder::class);
    $rol = Role::firstOrCreate(['name' => 'Bodega VD', 'guard_name' => 'web']);
    $rol->syncPermissions(Permisos::permisosDe('facturas'));
    $this->user->assignRole($rol);
    $this->actingAs($this->user);
    Filament::setCurrentPanel('admin');

    $v = VentasDirectas::facturar(VentasDirectas::crearPedido([
        'contacto_id' => $this->cliente->id, 'destino_fiscal' => DestinoFiscal::Interno->value,
        'motivo_destino' => 'Venta a empleado, no se declara',
        'items' => [['producto_id' => $this->producto->id, 'cantidad' => 2, 'precio_unit' => 20000]],
    ], $this->user), $this->user);
    $f = FacturaVenta::findOrFail($v->factura_venta_id);
    $saldo = (float) $f->saldo;
    $foto = Illuminate\Http\UploadedFile::fake()->image('transferencia.jpg');

    // Al registrar el pago, desde la tabla.
    Livewire::test(VentasDirectasDropi::class)
        ->callTableAction('registrarPago', $v, ['monto' => 10000, 'fecha' => now()->toDateString(), 'medio' => 'transferencia', 'referencia' => null, 'comprobante' => $foto])
        ->assertHasNoTableActionErrors();
    $p1 = $f->pagos()->firstOrFail();
    expect($p1->adjuntos)->toHaveCount(1)
        ->and($p1->adjuntos[0])->toStartWith('comprobantes-pago/');
    Illuminate\Support\Facades\Storage::disk('local')->assertExists($p1->adjuntos[0]);

    // Un pago sin comprobante y luego se le sube desde la factura.
    Livewire::test(\App\Modules\Dropi\Filament\Pages\VerFacturaDropi::class, ['factura' => $f->id])
        ->callAction('registrarPago', ['monto' => $saldo - 10000, 'fecha' => now()->toDateString(), 'medio' => 'efectivo', 'referencia' => null])
        ->assertHasNoActionErrors();
    $p2 = $f->pagos()->latest('id')->firstOrFail();
    expect($p2->adjuntos)->toBeNull();
    $asientosAntes = MovimientoContable::count();

    Livewire::test(\App\Modules\Dropi\Filament\Pages\VerFacturaDropi::class, ['factura' => $f->id])
        ->assertSee('Ver comprobante')
        ->callAction('subirComprobante', ['comprobante' => Illuminate\Http\UploadedFile::fake()->create('soporte.pdf', 50, 'application/pdf')], ['pago' => $p2->id])
        ->assertHasNoActionErrors();
    expect($p2->refresh()->adjuntos)->toHaveCount(1)
        ->and(MovimientoContable::count())->toBe($asientosAntes)  // no rehace el asiento
        ->and((float) $f->refresh()->saldo)->toBe(0.0);

    // Se abre con sesión; uno que no existe da 404.
    $this->get(route('cartera.pago.comprobante', ['pago' => $p1->id, 'i' => 0], false))->assertOk()
        ->assertHeader('content-type', 'image/jpeg');
    $this->get(route('cartera.pago.comprobante', ['pago' => $p2->id, 'i' => 0], false))->assertOk();
    $this->get(route('cartera.pago.comprobante', ['pago' => $p1->id, 'i' => 1], false))->assertNotFound();

    // Un archivo que no es foto ni PDF no entra.
    Livewire::test(\App\Modules\Dropi\Filament\Pages\VerFacturaDropi::class, ['factura' => $f->id])
        ->callAction('subirComprobante', ['comprobante' => Illuminate\Http\UploadedFile::fake()->create('virus.exe', 10, 'application/x-msdownload')], ['pago' => $p2->id])
        ->assertHasActionErrors(['comprobante']);
    expect($p2->refresh()->adjuntos)->toHaveCount(1);

    // Quien no ve facturas de Dropi no lo abre, ni el pago de una factura que no es de Dropi.
    $extrano = User::factory()->create();
    $this->actingAs($extrano)->get(route('cartera.pago.comprobante', ['pago' => $p1->id, 'i' => 0], false))->assertForbidden();
    $this->actingAs($this->user);
    Illuminate\Support\Facades\DB::table('facturas_venta')->where('id', $f->id)->update(['linea_negocio' => LineaNegocio::GreatBaby->value]);
    $this->get(route('cartera.pago.comprobante', ['pago' => $p1->id, 'i' => 0], false))->assertForbidden();
    expect(fn () => VentasDirectas::adjuntarComprobante($p1->id, 'comprobantes-pago/x.jpg'))
        ->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class);
});

it('un pago por más del saldo o con fecha futura no se registra', function () {
    $v = VentasDirectas::facturar(VentasDirectas::crearPedido([
        'contacto_id' => $this->cliente->id, 'destino_fiscal' => DestinoFiscal::Interno->value,
        'motivo_destino' => 'Venta a empleado, no se declara',
        'items' => [['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unit' => 20000]],
    ], $this->user), $this->user);
    $f = FacturaVenta::findOrFail($v->factura_venta_id);

    expect(fn () => VentasDirectas::registrarPago($f->id, (float) $f->saldo + 5000, now()->toDateString(), 'efectivo', null, $this->user))
        ->toThrow(PasoNoPermitido::class, 'baje el monto')
        ->and(fn () => VentasDirectas::registrarPago($f->id, 1000, now()->addDay()->toDateString(), 'efectivo', null, $this->user))
        ->toThrow(PasoNoPermitido::class, 'fecha futura')
        ->and($f->pagos()->count())->toBe(0);
});

it('el campo «Cliente» solo ofrece terceros activos (Lahida, 11-dic: facturaban con un consumidor final de prueba)', function () {
    $bueno = \App\Models\Contacto::create(['tipo_documento' => 'NIT', 'numero_documento' => '222222222222', 'nombre_completo' => 'CONSUMIDOR FINAL', 'es_cliente' => true, 'activo' => true]);
    $prueba = \App\Models\Contacto::create(['tipo_documento' => '13', 'numero_documento' => '2222222222221', 'nombre_completo' => 'Consumidor Final 2', 'es_cliente' => true, 'activo' => false]);

    $porNombre = \App\Modules\Dropi\Filament\Pages\VentasDirectasDropi::buscarClientes('consumidor');
    $porDocumento = \App\Modules\Dropi\Filament\Pages\VentasDirectasDropi::buscarClientes('2222');

    expect($porNombre)->toHaveKey($bueno->id)->not->toHaveKey($prueba->id)
        ->and($porDocumento)->toHaveKey($bueno->id)->not->toHaveKey($prueba->id);
});

/** DOMICILIO: el servicio de «Agregar domicilio» (sin control de stock). */
function vdDomicilio(): Producto
{
    $p = Producto::create(['referencia' => VentasDirectas::REF_DOMICILIO, 'nombre' => 'DOMICILIO', 'activo' => true, 'desglose_stock' => false]);
    $p->forceFill(['stock_control' => false])->save();

    return $p->refresh();
}

it('el domicilio (audio del 11-dic) va en la factura y no toca el inventario; el concepto es opcional', function () {
    $dom = vdDomicilio();
    $v = VentasDirectas::aceptar(vdCotizacion([
        ['producto_id' => $this->producto->id, 'cantidad' => 2, 'precio_unit' => 20000],
        ['producto_id' => $dom->id, 'descripcion' => 'Domicilio Cra 27', 'cantidad' => 1, 'precio_unit' => 8000],
        ['producto_id' => $dom->id, 'descripcion' => '', 'cantidad' => 1, 'precio_unit' => 3000],
    ]));
    expect((float) $v->total)->toBe(51000.0);

    $v = VentasDirectas::facturar($v, $this->user);
    $f = FacturaVenta::with('items')->findOrFail($v->factura_venta_id);

    expect((float) $f->total)->toBe(51000.0)
        // Con concepto sale el concepto; sin concepto, el nombre del servicio.
        ->and($f->items->pluck('descripcion')->all())->toContain('Domicilio Cra 27', 'DOMICILIO')
        // Sólo el producto sale del inventario; el domicilio no tiene kardex.
        ->and(vdSaldo($this->producto->id))->toBe(8)
        ->and(InventarioMovimiento::where('producto_id', $dom->id)->exists())->toBeFalse();

    // El costo de ventas es sólo el del producto (2 × 8.000).
    $costo = MovimientoContable::where('origen_type', VentaDirecta::class)->where('origen_id', $v->id)->get();
    expect((float) $costo->sum('debe'))->toBe(16000.0);

    // Anular: la nota crédito es por todo y sólo vuelve el producto.
    $nc = VentasDirectas::anularFactura($v, 'El cliente no recibió el pedido', $this->user);
    expect((float) $nc->valor)->toBe(51000.0)
        ->and(vdSaldo($this->producto->id))->toBe(10)
        ->and(InventarioMovimiento::where('producto_id', $dom->id)->exists())->toBeFalse();
});

it('una venta de sólo domicilio se factura aunque no haya nada en bodega', function () {
    $dom = vdDomicilio();
    $v = VentasDirectas::aceptar(vdCotizacion([['producto_id' => $dom->id, 'cantidad' => 2, 'precio_unit' => 15000]]));
    $v = VentasDirectas::facturar($v, $this->user);

    expect($v->estado)->toBe(VentaDirecta::FACTURADA)
        ->and((float) FacturaVenta::findOrFail($v->factura_venta_id)->total)->toBe(30000.0)
        ->and(InventarioMovimiento::where('referencia_tipo', VentasDirectas::REFERENCIA)->where('referencia_id', $v->id)->exists())->toBeFalse();
});

it('el domicilio necesita su valor', function () {
    $dom = vdDomicilio();

    expect(fn () => vdCotizacion([['producto_id' => $dom->id, 'descripcion' => 'Domicilio Cra 27', 'cantidad' => 1, 'precio_unit' => 0]]))
        ->toThrow(PasoNoPermitido::class, 'Escriba el valor de «Domicilio Cra 27»')
        ->and(fn () => vdCotizacion([['producto_id' => $dom->id, 'cantidad' => 1, 'precio_unit' => 0]]))
        ->toThrow(PasoNoPermitido::class, 'Escriba el valor de «DOMICILIO»');
});

it('el botón «Agregar domicilio» depende de que exista DOMICILIO activo, y sólo los servicios se saltan el inventario', function () {
    expect(VentasDirectas::domicilio())->toBeNull();

    $dom = vdDomicilio();
    expect(VentasDirectas::domicilio()?->id)->toBe($dom->id)
        ->and(VentasDirectas::sinInventario($dom))->toBeTrue()
        ->and(VentasDirectas::sinInventario($this->producto->refresh()))->toBeFalse();

    $dom->update(['activo' => false]);
    expect(VentasDirectas::domicilio())->toBeNull();
});

/**
 * La abeja del video de bodega (15-dic-2026): una sola ficha en el ERP, sin
 * variantes, y en Dropi Negro y Rojo. Con una presentación de 2 cajas, que no es color.
 */
function vdAbeja(): Producto
{
    Illuminate\Support\Facades\Storage::fake('local');
    $p = Producto::create(['referencia' => '5907B', 'nombre' => 'ABEJA BAILARINA', 'activo' => true, 'desglose_stock' => false]);
    $p->forceFill(['precio_dropi' => 28000])->save();
    InventarioMovimiento::create(['producto_id' => $p->id, 'ubicacion_id' => test()->bodega->id, 'tipo' => 'entrada_compra', 'cantidad' => 10, 'costo_unit' => 9000]);
    $variacion = fn (int $id, string $nombre) => ['id' => $id, 'sale_price' => 28000, 'suggested_price' => 65000,
        'attribute_values' => [['value' => $nombre]], 'warehouse_product_variation' => [['stock' => 5]]];
    Illuminate\Support\Facades\Storage::disk('local')->put(CatalogoDropi::FOTO, json_encode([
        'leido_at' => now()->toIso8601String(),
        'productos' => [CatalogoDropi::resumir([
            'id' => 2253194, 'name' => 'Abejita chiquitica', 'type' => 'VARIABLE', 'sku' => '5907B', 'categories' => [],
            'warehouse_product' => [], 'gallery' => [],
            'variations' => [$variacion(2351084, 'Negro'), $variacion(2351083, 'Rojo'), $variacion(2351085, 'X 2 CAJAS')],
        ])],
    ]));
    foreach ([2351084, 2351083, 2351085] as $id) {
        DropiVinculoProducto::create(['sku_dropi' => "DV-{$id}", 'producto_id' => $p->id]);
    }

    return $p;
}

it('un producto sin variantes en el ERP ofrece los colores que tiene en Dropi; los demás no', function () {
    $abeja = vdAbeja();
    $conVariantes = Producto::create(['referencia' => 'COCHE-VD', 'nombre' => 'Coche', 'activo' => true, 'desglose_stock' => true]);

    expect(VentasDirectas::variacionesDropi($abeja))->toBe(['Negro', 'Rojo']) // sin «X 2 CAJAS»
        ->and(VentasDirectas::variacionesDropi($this->producto))->toBe([])
        ->and(VentasDirectas::variacionesDropi($conVariantes))->toBe([])
        ->and(VentasDirectas::variacionesDropi(null))->toBe([]);
});

it('la pistola abre otro renglón cuando el color del anterior ya está escogido', function () {
    $abeja = vdAbeja();

    // Dos lecturas sin escoger: un renglón con 2 y el aviso.
    $r = VentasDirectas::agregarPorCodigo([], '5907b');
    $r = VentasDirectas::agregarPorCodigo($r['items'], '5907b');
    expect($r['items'])->toHaveCount(1)->and($r['mensaje'])->toContain('ahora 2')->toContain('escoja el color');

    $k = array_key_first($r['items']);
    $r['items'][$k]['variacion'] = 'Negro';
    $r = VentasDirectas::agregarPorCodigo($r['items'], '5907b');
    $items = array_values($r['items']);
    expect($items)->toHaveCount(2)
        ->and((float) $items[0]['cantidad'])->toBe(2.0)->and($items[0]['variacion'])->toBe('Negro')
        ->and((float) $items[1]['cantidad'])->toBe(1.0)->and($items[1]['variacion'])->toBeNull()
        ->and($items[1]['producto_id'])->toBe($abeja->id);

    // Lo que no tiene colores suma como siempre, sin aviso.
    $r = VentasDirectas::agregarPorCodigo(VentasDirectas::agregarPorCodigo([], 'CUBO-1')['items'], 'CUBO-1');
    expect($r['items'])->toHaveCount(1)->and($r['mensaje'])->not->toContain('color');
});

it('el color escogido sale en la factura y el inventario descuenta del total del producto', function () {
    $abeja = vdAbeja();
    $fila = fn (?string $color) => ['producto_id' => $abeja->id, 'variacion' => $color, 'cantidad' => 1, 'precio_unit' => 28000];

    expect(fn () => vdCotizacion([$fila('Negro'), $fila(null)]))->toThrow(PasoNoPermitido::class, 'Escoja el color');

    $v = VentasDirectas::facturar(VentasDirectas::aceptar(vdCotizacion([$fila('Negro'), $fila('Rojo'), $fila(VentasDirectas::SIN_ESPECIFICAR)])), $this->user);

    expect($v->items()->pluck('variacion')->all())->toBe(['Negro', 'Rojo', VentasDirectas::SIN_ESPECIFICAR])
        ->and(FacturaVenta::find($v->factura_venta_id)->items()->pluck('descripcion')->all())
        ->toBe(['ABEJA BAILARINA · Negro', 'ABEJA BAILARINA · Rojo', 'ABEJA BAILARINA'])
        ->and(vdSaldo($abeja->id))->toBe(7)
        // Una sola salida por las tres, con su costo, como antes.
        ->and((float) MovimientoContable::where('origen_type', VentaDirecta::class)->where('origen_id', $v->id)->sum('debe'))->toBe(27000.0);
});

it('en la pantalla: se escanea, se escoge el color, se guarda y al corregir sigue ahí', function () {
    $abeja = vdAbeja();
    $this->seed(Database\Seeders\PermisosSeeder::class);
    $rol = Role::firstOrCreate(['name' => 'Contador', 'guard_name' => 'web']);
    $rol->syncPermissions(collect(Permisos::MATRIZ)->filter(fn ($roles) => in_array('Contador', $roles, true))
        ->keys()->flatMap(fn ($s) => Permisos::permisosDe($s))->all());
    $this->user->assignRole($rol);
    $this->actingAs($this->user);
    Filament::setCurrentPanel('admin');

    $p = Livewire::test(VentasDirectasDropi::class)->mountAction('nueva')
        ->fillForm(['contacto_id' => $this->cliente->id, 'destino_fiscal' => DestinoFiscal::Interno->value, 'motivo_destino' => 'Prueba interna'])
        ->fillForm(['escanear' => '5907B']);
    $k = array_key_first($p->get('mountedActions.0.data.items'));
    // Sin color no guarda.
    $p->callMountedAction()->assertHasFormErrors(["items.{$k}.variacion"]);
    expect(VentaDirecta::count())->toBe(0);

    $p->fillForm(["items.{$k}.variacion" => 'Rojo'])->callMountedAction()->assertHasNoFormErrors();
    $v = VentaDirecta::firstOrFail();
    expect($v->items->first()->descripcion)->toBe('ABEJA BAILARINA · Rojo');

    // Corregir: aunque Dropi ya no lo tenga en la lista, el color del pedido se conserva.
    Illuminate\Support\Facades\Storage::disk('local')->delete(CatalogoDropi::FOTO);
    Illuminate\Support\Once::flush();
    $c = Livewire::test(VentasDirectasDropi::class)->mountAction(TestAction::make('editar')->table($v));
    $k = array_key_first($c->get('mountedActions.0.data.items'));
    expect($c->get("mountedActions.0.data.items.{$k}.variacion"))->toBe('Rojo');
    $c->fillForm(["items.{$k}.cantidad" => 3])->callMountedAction()->assertHasNoFormErrors();
    $it = $v->refresh()->items->first();
    expect($it->descripcion)->toBe('ABEJA BAILARINA · Rojo')->and((float) $it->cantidad)->toBe(3.0);
});
