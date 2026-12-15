<?php

/**
 * Un paquete, una guía y un descuento (bodega, 15-dic-2026).
 *
 * Había cinco paquetes armados dos veces y 675 celulares que salieron sin bajar
 * del inventario. La estación imprimía la guía antes de saber si el empaque
 * cerraba, y con 1 de 2 unidades en el ERP no cerraba; con 0 cerraba callada.
 */

use App\Models\User;
use App\Modules\Cartera\Models\MovimientoContable;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Filament\Pages\EstacionEmpaque;
use App\Modules\Dropi\Filament\Pages\PorQueNoSaleDropi;
use App\Modules\Dropi\Filament\Pages\SalioSinDescontarDropi;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiSalidaPendiente;
use App\Modules\Dropi\Models\EmpaqueRegistro;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Services\SalidaInventarioDropi;
use App\Support\Reglas;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Queue::fake();
    $this->seed(\Database\Seeders\PermisosSeeder::class);
    Filament::setCurrentPanel('admin');
    Reglas::set('empaque.foto_obligatoria', '0');
    config()->set('dropi.web.stickers_url', 'https://stickers.test');

    $this->empacador = User::factory()->create(['name' => 'Aracely']);
    $this->empacador->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $this->actingAs($this->empacador);

    $this->corte = DropiCorte::create(['fecha' => now()->toDateString(), 'numero' => 1]);
    $this->venta = InventarioUbicacion::create(['codigo' => 'R-A-01', 'nombre' => 'Bodega Dropi', 'activa' => true, 'categoria' => 'venta']);
    $this->reserva = InventarioUbicacion::create(['codigo' => 'RES-PROV-02', 'nombre' => 'Reserva proveedor Kidzworld', 'activa' => true, 'categoria' => 'reserva_proveedor']);
    $this->lagarto = Producto::create(['referencia' => 'SM51S', 'nombre' => 'Lagarto', 'desglose_stock' => false, 'activo' => true]);
    $this->celular = Producto::create(['referencia' => 'AND2505-917', 'nombre' => 'Celular', 'desglose_stock' => false, 'activo' => true]);
});

/** Un pedido con la guía ya impresa en el corte, como llega a la estación. */
function upPedido(string $orden, Producto $producto, int $cantidad): DropiPedido
{
    $p = DropiPedido::create([
        'corte_id' => test()->corte->id, 'guia' => "2400{$orden}", 'dropi_orden_id' => $orden, 'transportadora' => 'X',
        'cliente_nombre' => 'Silvia', 'monto_esperado_proveedor' => 1000, 'dropi_creado_at' => now()->subDay(),
    ]);
    $p->items()->create([
        'sku_dropi' => "SKU-{$producto->referencia}", 'producto_nombre' => $producto->nombre, 'cantidad' => $cantidad,
        'precio_proveedor_unit' => 1000, 'producto_id' => $producto->id,
    ]);
    DropiPedido::whereKey($p->id)->update(['estado' => EstadoPedidoDropi::Pending->value, 'guia_impresa_at' => now(), 'sticker_path' => "colombia/guias/{$orden}.pdf"]);

    return $p->fresh();
}

function upEntra(Producto $producto, InventarioUbicacion $donde, int $cantidad, float $costo = 7890): void
{
    InventarioMovimiento::create(['producto_id' => $producto->id, 'ubicacion_id' => $donde->id, 'tipo' => 'entrada_compra', 'cantidad' => $cantidad, 'costo_unit' => $costo]);
}

function upSaldo(Producto $producto): int
{
    return (int) InventarioMovimiento::where('producto_id', $producto->id)->where('ubicacion_id', test()->venta->id)->sum('cantidad');
}

/** Empaca de punta a punta: guía, producto las veces que pida y confirmar. */
function upEmpacar(DropiPedido $p, Producto $producto, int $veces)
{
    $lw = Livewire::test(EstacionEmpaque::class)->set('codigo', $p->guia)->call('escanear');
    foreach (range(1, $veces) as $_) {
        $lw->set('codigo', $producto->referencia)->call('escanear');
    }

    return $lw->call('confirmarYSiguiente', null, $p->id);
}

it('el caso de los 2 lagartos con 1 en el ERP: cierra a la primera, sale una guía y queda 1 pendiente', function () {
    upEntra($this->lagarto, $this->venta, 1);
    $p = upPedido('68410458', $this->lagarto, 2);

    upEmpacar($p, $this->lagarto, 2)
        ->assertDispatched('empaque-imprimir', sticker: route('dropi.pedido.sticker', $p), pedido: $p->id, origen: 'estacion')
        ->assertDispatched('empaque-scan', fn ($n, $d) => $d['sonido'] === 'warn' && str_contains($d['mensaje'], '1 unidad(es) sin saldo'));

    expect($p->fresh()->estado)->toBe(EstadoPedidoDropi::Empacado)
        ->and(upSaldo($this->lagarto))->toBe(0)
        ->and(DropiSalidaPendiente::abiertas()->sole()->cantidad)->toBe(1);
});

it('si el empaque no cierra no sale ninguna guía y lo dice en grande', function () {
    $p = upPedido('1', $this->lagarto, 1);
    $lw = Livewire::test(EstacionEmpaque::class)->set('codigo', $p->guia)->call('escanear')
        ->set('codigo', 'SM51S')->call('escanear');
    // Otro equipo lo soltó mientras tanto: el cierre falla.
    EmpaqueRegistro::where('pedido_id', $p->id)->update(['estado' => 'anulado']);

    $lw->call('confirmarYSiguiente', null, $p->id)
        ->assertNotDispatched('empaque-imprimir')
        ->assertSet('ultimoResultado.sonido', 'error')
        ->assertSee('El empaque NO quedó cerrado');
    expect($p->fresh()->estado)->toBe(EstadoPedidoDropi::Alistando);
});

it('confirmar dos veces seguidas no da por empacado el siguiente de la fila', function () {
    upEntra($this->lagarto, $this->venta, 10);
    \App\Modules\Dropi\Models\DropiLoteImpresion::create([
        'corte_id' => $this->corte->id, 'pedidos' => [], 'total' => 0, 'guias_pendientes' => 0,
        'estado' => \App\Modules\Dropi\Models\DropiLoteImpresion::LISTO,
    ]);
    $a = upPedido('1', $this->lagarto, 1);
    $b = upPedido('2', $this->lagarto, 1);

    upEmpacar($a, $this->lagarto, 1)
        ->assertSet('pedidoActivoId', $b->id)
        // El botón que se tocó mientras el primero se confirmaba solo.
        ->call('confirmarYSiguiente', null, $a->id)
        ->assertSet('pedidoActivoId', $b->id);

    expect($b->fresh()->estado)->toBe(EstadoPedidoDropi::Alistando)
        ->and(upSaldo($this->lagarto))->toBe(9);
});

it('una guía que ya salió no se repite sola, y reimprimirla pregunta primero y deja rastro', function () {
    upEntra($this->lagarto, $this->venta, 10);
    $p = upPedido('1', $this->lagarto, 1);
    $lw = upEmpacar($p, $this->lagarto, 1);
    $lw->call('guiaImpresa', $p->id, 'estacion');
    expect(DB::table('dropi_guia_impresiones')->where('pedido_id', $p->id)->get(['guia', 'origen', 'user_id'])->map(fn ($f) => (array) $f)->all())
        ->toBe([['guia' => $p->guia, 'origen' => 'estacion', 'user_id' => $this->empacador->id]]);

    Livewire::test(EstacionEmpaque::class)->call('reimprimir', $p->id)
        ->assertNotDispatched('empaque-imprimir')
        ->assertActionMounted('reimprimirGuia')
        ->assertMountedActionModalSee('ya se imprimió hoy a las')
        ->callMountedAction()
        ->assertDispatched('empaque-imprimir', pedido: $p->id, origen: 'reimpresion');

    // Se desempacó y se volvió a empacar: la guía que ya está pegada no sale otra vez.
    $p->fresh()->transicionar(EstadoPedidoDropi::Alistando, 'manual', $this->empacador->id);
    $p->items()->update(['cantidad_pickeada' => 0, 'pickeado_at' => null]);
    upEmpacar($p, $this->lagarto, 1)
        ->assertNotDispatched('empaque-imprimir')
        ->assertDispatched('empaque-scan', fn ($n, $d) => str_contains($d['mensaje'], 'La guía ya se imprimió'));

    // Dropi dio otra guía: esa todavía no ha salido.
    DropiPedido::whereKey($p->id)->update(['guia' => '999000111']);
    Livewire::test(EstacionEmpaque::class)->call('reimprimir', $p->id)->assertDispatched('empaque-imprimir', pedido: $p->id);
});

it('los celulares en la reserva: salen, quedan en la lista con el motivo, y se descuentan una sola vez al trasladarlos', function () {
    upEntra($this->celular, $this->reserva, 1460);
    $a = upPedido('1', $this->celular, 2);
    $b = upPedido('2', $this->celular, 3);
    upEmpacar($a, $this->celular, 2);
    upEmpacar($b, $this->celular, 3);

    Livewire::test(PorQueNoSaleDropi::class)->assertSee('5 unidades salieron');
    $fila = fn () => DropiSalidaPendiente::abiertas()->orderBy('id')->first();
    Livewire::test(SalioSinDescontarDropi::class)
        ->assertSee('AND2505-917')->assertSee('«Reserva proveedor Kidzworld» (1460)', false)
        ->assertTableColumnStateSet('cantidad', 5, $fila()->id)
        ->assertTableActionHidden('descontar', $fila()->id);

    // Llegan 4 a un rack de venta: alcanza para 4 de las 5, de la más vieja a la más nueva.
    upEntra($this->celular, $this->venta, 4);
    Livewire::test(SalioSinDescontarDropi::class)->callTableAction('descontar', $fila()->id)->assertNotified();
    expect(upSaldo($this->celular))->toBe(0)
        ->and(SalidaInventarioDropi::unidadesFuera($a->id))->toBe(2)
        ->and(SalidaInventarioDropi::unidadesFuera($b->id))->toBe(2)
        ->and(SalidaInventarioDropi::unidadesPendientes($b->id))->toBe(1)
        ->and((float) MovimientoContable::where('origen_type', DropiPedido::class)->where('cuenta_puc', (string) setting('contable.cta_dropi_costo_default'))->sum('debe'))->toBe(31560.0);

    upEntra($this->celular, $this->venta, 10);
    Livewire::test(SalioSinDescontarDropi::class)->callTableAction('descontar', $fila()->id);
    expect(upSaldo($this->celular))->toBe(9)->and(DropiSalidaPendiente::abiertas()->count())->toBe(0);

    // Que Dropi lo despache después no descuenta otra vez.
    $b->fresh()->transicionar(EstadoPedidoDropi::Despachado, 'api');
    expect(upSaldo($this->celular))->toBe(9);
});

it('«Ya está contado» cierra sin mover el inventario, y desempacar anula lo pendiente', function () {
    $a = upPedido('1', $this->celular, 2);
    upEmpacar($a, $this->celular, 2);
    upEntra($this->celular, $this->venta, 50);
    Livewire::test(SalioSinDescontarDropi::class)->callTableAction('contado', DropiSalidaPendiente::sole()->id);
    expect(upSaldo($this->celular))->toBe(50)->and(DropiSalidaPendiente::sole()->resolucion)->toBe('contada');

    $b = upPedido('2', $this->lagarto, 1);
    upEmpacar($b, $this->lagarto, 1);
    $b->fresh()->transicionar(EstadoPedidoDropi::CanceladoDropi, 'api');
    expect(DropiSalidaPendiente::where('pedido_id', $b->id)->sole()->resolucion)->toBe('anulada');
});

it('el comando llena la lista con lo que ya había salido, sin tocar el inventario y sin repetir', function () {
    $p = upPedido('1', $this->celular, 2);
    upEmpacar($p, $this->celular, 2);
    DropiSalidaPendiente::query()->delete(); // como quedaba antes de existir la lista
    $q = upPedido('2', $this->lagarto, 1);
    upEntra($this->lagarto, $this->venta, 3);
    upEmpacar($q, $this->lagarto, 1);        // este sí descontó
    $movimientos = InventarioMovimiento::count();

    $desde = ['--desde' => now()->subDay()->format('Y-m-d H:i')];
    $this->artisan('dropi:salidas-sin-descontar', $desde)->assertSuccessful();
    expect(DropiSalidaPendiente::count())->toBe(0);
    foreach ([1, 2] as $_) {
        $this->artisan('dropi:salidas-sin-descontar', $desde + ['--aplicar' => true])->assertSuccessful();
    }
    expect(DropiSalidaPendiente::sole()->only(['pedido_id', 'producto_id', 'cantidad']))
        ->toBe(['pedido_id' => $p->id, 'producto_id' => $this->celular->id, 'cantidad' => 2])
        ->and(InventarioMovimiento::count())->toBe($movimientos);
});

it('sólo quien mueve el inventario de Dropi entra a «Salió sin descontar»', function () {
    expect(SalioSinDescontarDropi::canAccess())->toBeTrue();
    $this->actingAs(User::factory()->create());
    expect(SalioSinDescontarDropi::canAccess())->toBeFalse();
});
