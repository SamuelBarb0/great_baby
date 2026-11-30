<?php

/**
 * 29-nov-2026 · El inventario inicial de Dropi entró en $0 (CI-2026-000001) y
 * cada empaque desde entonces causó costo de ventas en cero. Samuel: valorizar
 * con el precio de Dropi, sincronizar ese precio a la ficha y llenar el costo
 * que dice cero.
 */

use App\Modules\Cartera\Models\MovimientoContable;
use App\Modules\Dropi\Actions\SincronizarPedidosDropi;
use App\Modules\Dropi\Actions\SincronizarPreciosDropi;
use App\Modules\Dropi\Actions\ValorizarInventarioDropi;
use App\Modules\Dropi\Actions\VincularProductoDropi;
use App\Modules\Dropi\DTOs\ItemDropiDTO;
use App\Modules\Dropi\DTOs\PedidoDropiDTO;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiVinculoProducto;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Modules\Dropi\Services\SalidaInventarioDropi;
use App\Modules\Inventario\Actions\RegistrarCargaInventario;
use App\Modules\Inventario\Enums\MotivoCargaInventario;
use App\Modules\Inventario\Models\CargaInventario;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('Requiere MySQL.');
    }
    Illuminate\Support\Facades\Queue::fake();

    $this->user = App\Models\User::factory()->create();
    $this->venta = InventarioUbicacion::create([
        'codigo' => 'BOD-VAL', 'nombre' => 'Bodega venta', 'activa' => true, 'categoria' => 'venta',
    ]);
});

function valPedido(string $guia, string $sku, int $cantidad): DropiPedido
{
    app(SincronizarPedidosDropi::class)->importarPedidos([new PedidoDropiDTO(
        guia: $guia, dropiOrdenId: 'O-'.$guia, transportadora: 'X', tienda: 'T', vendedorNombre: 'V',
        vendedorIdentificacion: null, clienteNombre: 'Ana', clienteDoc: null, clienteTelefono: null,
        clienteDireccion: null, clienteCiudad: null, clienteDepto: null, estadoDropi: 'sin_estado',
        montoEsperadoProveedor: 90000, montoClienteFinal: null, gananciaVendedor: null, fleteTransportadora: null,
        items: [new ItemDropiDTO($sku, $cantidad, 30000, 'Producto', null)],
        creadoAt: CarbonImmutable::now(),
    )]);

    return DropiPedido::where('guia', $guia)->firstOrFail();
}

/** La carga inicial de Dropi como quedó en producción: unidades sin costo y sin asiento. */
function valCargaSinCosto(int $ubicacionId, Producto $producto, int $unidades): CargaInventario
{
    $carga = RegistrarCargaInventario::abrir([
        'motivo' => MotivoCargaInventario::SaldoInicial,
        'observacion' => 'Inventario inicial de Dropi',
        'ubicacion_id' => $ubicacionId,
        'canal' => 'dropi',
    ]);
    InventarioMovimiento::create([
        'producto_id' => $producto->id, 'ubicacion_id' => $ubicacionId, 'tipo' => 'carga_inicial_cliente',
        'cantidad' => $unidades, 'costo_unit' => null,
        'referencia_tipo' => CargaInventario::class, 'referencia_id' => $carga->id,
    ]);

    return RegistrarCargaInventario::cerrar($carga);
}

function valSaldo(int $productoId): int
{
    return (int) InventarioMovimiento::where('producto_id', $productoId)->whereNull('variante_id')->sum('cantidad');
}

it('pasa los precios de Dropi a la ficha por unidad del ERP y llena el costo que está en cero', function () {
    $suelto = Producto::create(['referencia' => 'SUELTO-1', 'nombre' => 'Sonajero', 'desglose_stock' => false]);
    $suelto->forceFill(['dropi_sku' => '500'])->save();
    DropiVinculoProducto::create(['sku_dropi' => 'DP-500', 'producto_id' => $suelto->id]);
    DropiVinculoProducto::create(['sku_dropi' => 'DP-501', 'producto_id' => $suelto->id, 'unidades' => 2]);

    $soloPack = Producto::create(['referencia' => 'PACK-1', 'nombre' => 'Pañitos', 'desglose_stock' => false]);
    DropiVinculoProducto::create(['sku_dropi' => 'DP-550', 'producto_id' => $soloPack->id, 'unidades' => 2]);

    $porColor = Producto::create(['referencia' => 'COLOR-1', 'nombre' => 'Chupo', 'desglose_stock' => true]);
    $azul = ProductoVariante::create(['producto_id' => $porColor->id, 'color_codigo' => 'AZU', 'color_nombre' => 'Azul', 'codigo_barras' => '7700000000601']);
    $rojo = ProductoVariante::create(['producto_id' => $porColor->id, 'color_codigo' => 'ROJ', 'color_nombre' => 'Rojo', 'codigo_barras' => '7700000000602']);
    DropiVinculoProducto::create(['sku_dropi' => 'DV-601', 'variante_id' => $azul->id]);
    DropiVinculoProducto::create(['sku_dropi' => 'DV-602', 'variante_id' => $rojo->id]);

    $conCosto = Producto::create(['referencia' => 'COSTO-1', 'nombre' => 'Babero', 'desglose_stock' => false, 'precio_proveedor' => 7000]);
    DropiVinculoProducto::create(['sku_dropi' => 'DP-700', 'producto_id' => $conCosto->id]);

    $comprado = Producto::create(['referencia' => 'COMPRA-1', 'nombre' => 'Mordedor', 'desglose_stock' => false]);
    DropiVinculoProducto::create(['sku_dropi' => 'DP-800', 'producto_id' => $comprado->id]);
    InventarioMovimiento::create([
        'producto_id' => $comprado->id, 'ubicacion_id' => $this->venta->id, 'tipo' => 'entrada_compra',
        'cantidad' => 10, 'costo_unit' => 4000,
    ]);

    $foto = ['leido_at' => now()->toIso8601String(), 'productos' => [
        ['id' => 500, 'llaves' => [
            ['llave' => 'DP-500', 'precio' => 20000, 'precio_sugerido' => 45000],
            ['llave' => 'DP-501', 'precio' => 30000, 'precio_sugerido' => 80000],
        ]],
        ['id' => 550, 'llaves' => [['llave' => 'DP-550', 'precio' => 30000, 'precio_sugerido' => 70000]]],
        ['id' => 600, 'llaves' => [
            ['llave' => 'DV-601', 'precio' => 12000, 'precio_sugerido' => 30000],
            ['llave' => 'DV-602', 'precio' => 14500, 'precio_sugerido' => 30000],
        ]],
        ['id' => 700, 'llaves' => [['llave' => 'DP-700', 'precio' => 9000, 'precio_sugerido' => 20000]]],
        ['id' => 800, 'llaves' => [['llave' => 'DP-800', 'precio' => 10000, 'precio_sugerido' => 25000]]],
        ['id' => 999, 'llaves' => [['llave' => 'DP-999', 'precio' => 5000, 'precio_sugerido' => 9000]]],
    ]];

    $r = app(SincronizarPreciosDropi::class)->handle($foto);

    // La llave suelta manda sobre la del pack.
    expect((float) $suelto->refresh()->precio_dropi)->toBe(20000.0)
        ->and((float) $suelto->precio_sugerido_dropi)->toBe(45000.0)
        ->and((float) $suelto->precio_proveedor)->toBe(20000.0)
        ->and($suelto->precios_dropi_at)->not->toBeNull()
        // Sólo pack: el precio de Dropi entre las unidades del pack.
        ->and((float) $soloPack->refresh()->precio_dropi)->toBe(15000.0)
        ->and((float) $soloPack->precio_sugerido_dropi)->toBe(35000.0)
        // Cada variante el suyo; la ficha, el más barato.
        ->and((float) $azul->refresh()->precio_dropi)->toBe(12000.0)
        ->and((float) $rojo->refresh()->precio_dropi)->toBe(14500.0)
        ->and((float) $porColor->refresh()->precio_dropi)->toBe(12000.0)
        ->and((float) $porColor->precio_proveedor)->toBe(12000.0)
        // Un costo puesto a mano no se toca.
        ->and((float) $conCosto->refresh()->precio_proveedor)->toBe(7000.0)
        ->and((float) $conCosto->precio_dropi)->toBe(9000.0)
        // Con compra, el costo es el de la compra y no el precio de Dropi.
        ->and((float) $comprado->refresh()->precio_proveedor)->toBe(4000.0)
        ->and($r['llaves_sin_erp'])->toBe(1)
        ->and($r['costos_llenados'])->toBe(4);

    // Correrlo de nuevo no cambia nada.
    $otra = app(SincronizarPreciosDropi::class)->handle($foto);
    expect($otra['productos'])->toBe(0)->and($otra['variantes'])->toBe(0)->and($otra['costos_llenados'])->toBe(0);
});

it('valoriza la carga inicial y le pone a lo ya vendido el costo que le faltó', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-19 10:00', 'America/Bogota'));
    $p = Producto::create(['referencia' => 'DIDA-1', 'nombre' => 'Tablero LED', 'desglose_stock' => false]);
    $p->forceFill(['precio_dropi' => 10000])->save();
    VincularProductoDropi::make()->aProducto('DP-1', $p->id);
    $carga = valCargaSinCosto($this->venta->id, $p, 100);
    // Como la de producción: abierta antes de las cuentas de Dropi, con la del ERP.
    $carga->forceFill(['cuenta_contrapartida' => '3705'])->save();

    expect(MovimientoContable::where('origen_type', CargaInventario::class)->where('origen_id', $carga->id)->exists())->toBeFalse();

    // Se vendió antes de tener costo: egreso en $0 y sin asiento.
    $this->travelTo(CarbonImmutable::parse('2026-11-21 15:00', 'America/Bogota'));
    $pedido = valPedido('GV-1', 'DP-1', 3);
    DB::transaction(fn () => app(SalidaInventarioDropi::class)->descontar($pedido->refresh(), $this->user->id, false));
    expect(SalidaInventarioDropi::costosDeSalida($pedido->id)['p:'.$p->id])->toBe(0.0)
        ->and(MovimientoContable::where('origen_type', DropiPedido::class)->where('origen_id', $pedido->id)->exists())->toBeFalse();

    $this->travelTo(CarbonImmutable::parse('2026-11-29 09:00', 'America/Bogota'));

    // La simulación no escribe.
    $movs = InventarioMovimiento::count();
    $sim = app(ValorizarInventarioDropi::class)->handle(false);
    expect(InventarioMovimiento::count())->toBe($movs)
        ->and($sim['cargas'][0]['valor'])->toBe(1000000.0)
        ->and($sim['pedidos'])->toBe(1)
        ->and($sim['valor_pedidos'])->toBe(30000.0);

    $r = app(ValorizarInventarioDropi::class)->handle(true, $this->user->id);

    // Las unidades no cambian: 100 que entraron menos 3 que salieron.
    expect(valSaldo($p->id))->toBe(97)
        ->and($r['cargas'][0]['asiento'])->toBe('asiento de la carga')
        ->and($r['pedidos'])->toBe(1)
        ->and($r['valor_pedidos'])->toBe(30000.0);

    // El asiento de la carga: inventario contra el inventario inicial de Dropi, el día de la carga.
    $deCarga = MovimientoContable::where('origen_type', CargaInventario::class)->where('origen_id', $carga->id)->get();
    expect((float) $deCarga->sum('debe'))->toBe(1000000.0)
        ->and((float) $deCarga->sum('haber'))->toBe(1000000.0)
        ->and($deCarga->firstWhere('haber', '>', 0)->cuenta_puc)->toBe((string) setting('contable.cta_dropi_carga_saldo_inicial'))
        ->and($deCarga->first()->fecha->toDateString())->toBe('2026-11-19');

    $carga->refresh();
    expect($carga->referencias)->toBe(1)
        ->and($carga->referencias_sin_costo)->toBe(0)
        ->and((float) $carga->total_unidades)->toBe(100.0)
        ->and((float) $carga->total_valor)->toBe(1000000.0);

    // El costo de ventas del pedido, el día que salió; y la devolución reversaría eso.
    $dePedido = MovimientoContable::where('origen_type', DropiPedido::class)->where('origen_id', $pedido->id)->get();
    expect((float) $dePedido->sum('debe'))->toBe(30000.0)
        ->and($dePedido->first()->fecha->toDateString())->toBe('2026-11-21')
        ->and(SalidaInventarioDropi::costosDeSalida($pedido->id)['p:'.$p->id])->toBe(10000.0)
        ->and(SalidaInventarioDropi::unidadesFuera($pedido->id))->toBe(3);

    // Otra corrida no duplica nada.
    $movs = InventarioMovimiento::count();
    $asientos = MovimientoContable::count();
    $otra = app(ValorizarInventarioDropi::class)->handle(true);
    expect(InventarioMovimiento::count())->toBe($movs)
        ->and(MovimientoContable::count())->toBe($asientos)
        ->and($otra['pedidos'])->toBe(0)
        ->and($otra['cargas'][0]['valor'])->toBe(0.0);

    // Y lo que se empaca desde ahora ya sale con costo.
    $nuevo = valPedido('GV-2', 'DP-1', 2);
    DB::transaction(fn () => app(SalidaInventarioDropi::class)->descontar($nuevo->refresh(), $this->user->id, false));
    expect(SalidaInventarioDropi::costosDeSalida($nuevo->id)['p:'.$p->id])->toBe(10000.0);
});

it('lo que no tiene ningún costo se deja como está y se avisa', function () {
    $p = Producto::create(['referencia' => 'SIN-PRECIO', 'nombre' => 'Sin precio', 'desglose_stock' => false]);
    valCargaSinCosto($this->venta->id, $p, 5);
    $movs = InventarioMovimiento::count();

    $r = app(ValorizarInventarioDropi::class)->handle(true);

    expect($r['sin_costo'])->toBe(['SIN-PRECIO'])
        ->and($r['cargas'][0]['referencias'])->toBe(0)
        ->and(InventarioMovimiento::count())->toBe($movs);
});

it('«Buscar producto» muestra sólo los precios que trae Dropi, sin el costo', function () {
    $p = Producto::create(['referencia' => 'PROM-1', 'nombre' => 'Cojín', 'desglose_stock' => false, 'precio_proveedor' => 99999]);
    $p->forceFill(['dropi_sku' => '747624', 'precio_dropi' => 107000, 'precio_sugerido_dropi' => 159000])->save();

    $admin = App\Models\User::factory()->create();
    $admin->assignRole(Spatie\Permission\Models\Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $this->actingAs($admin);
    Filament\Facades\Filament::setCurrentPanel('admin');

    Livewire\Livewire::test(App\Modules\Dropi\Filament\Pages\CatalogoProductosDropi::class)
        ->assertTableColumnDoesNotExist('precio_proveedor')
        ->assertTableColumnDoesNotExist('costo_promedio')
        ->assertTableColumnStateSet('precio_dropi', 107000, $p)
        ->assertTableColumnStateSet('precio_sugerido_dropi', 159000, $p);
});

it('no valoriza una compra a precio de Dropi', function () {
    $p = Producto::create(['referencia' => 'COMPRA-DROPI', 'nombre' => 'Comprado', 'desglose_stock' => false]);
    $p->forceFill(['precio_dropi' => 10000])->save();
    $proveedor = App\Models\Contacto::create([
        'numero_documento' => '900123457', 'nombre_completo' => 'Proveedor SAS', 'es_proveedor' => true, 'ciudad' => 'Bogotá',
    ]);
    $carga = RegistrarCargaInventario::abrir([
        'motivo' => MotivoCargaInventario::Compra, 'observacion' => 'Compra sin costo',
        'tercero_id' => $proveedor->id, 'ubicacion_id' => $this->venta->id, 'canal' => 'dropi',
    ]);
    InventarioMovimiento::create([
        'producto_id' => $p->id, 'ubicacion_id' => $this->venta->id, 'tipo' => 'carga_inicial_cliente',
        'cantidad' => 4, 'costo_unit' => null,
        'referencia_tipo' => CargaInventario::class, 'referencia_id' => $carga->id,
    ]);

    $r = app(ValorizarInventarioDropi::class)->handle(true);

    expect($r['cargas'])->toBe([])
        ->and(InventarioMovimiento::where('tipo', 'ajuste_costo')->count())->toBe(0);
});
