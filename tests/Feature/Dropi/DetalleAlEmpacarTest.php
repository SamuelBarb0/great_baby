<?php

/**
 * Nota de voz de bodega del 18-dic-2026: mandar un detalle que se descuente del
 * inventario sin cobrarlo.
 */

use App\Models\User;
use App\Modules\Dropi\Actions\AgregarDetalleAlEmpacar;
use App\Modules\Dropi\Actions\RegistrarDevolucion;
use App\Modules\Dropi\Actions\SincronizarPedidosDropi;
use App\Modules\Dropi\DTOs\ItemDropiDTO;
use App\Modules\Dropi\DTOs\PedidoDropiDTO;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Filament\Pages\EstacionEmpaque;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\EmpaqueRegistro;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Modules\Dropi\Support\RecoleccionDelCorte;
use App\Support\Reglas;
use Carbon\CarbonImmutable;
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
    $venta = InventarioUbicacion::create(['codigo' => 'BOD-VENTA', 'nombre' => 'Bodega venta', 'activa' => true, 'categoria' => 'venta']);
    $this->kart = Producto::create(['referencia' => 'GB-008', 'nombre' => 'Go kart', 'desglose_stock' => false, 'activo' => true]);
    $sonajero = Producto::create(['referencia' => 'SON-1', 'nombre' => 'Sonajero', 'desglose_stock' => true, 'activo' => true]);
    $this->sonajero = ProductoVariante::create(['producto_id' => $sonajero->id, 'color_codigo' => 'AZU', 'color_nombre' => 'Azul', 'codigo_barras' => 'SON-1-AZU']);
    InventarioMovimiento::create(['producto_id' => $this->kart->id, 'ubicacion_id' => $venta->id, 'tipo' => 'entrada_compra', 'cantidad' => 5, 'costo_unit' => 100]);
    InventarioMovimiento::create(['variante_id' => $this->sonajero->id, 'ubicacion_id' => $venta->id, 'tipo' => 'entrada_compra', 'cantidad' => 5, 'costo_unit' => 10]);
    $this->quedan = fn () => [
        (int) InventarioMovimiento::where('producto_id', $this->kart->id)->sum('cantidad'),
        (int) InventarioMovimiento::where('variante_id', $this->sonajero->id)->sum('cantidad'),
    ];
});

function dtPedido(string $orden, int $cantidad = 1): DropiPedido
{
    $p = DropiPedido::create([
        'corte_id' => test()->corte->id, 'guia' => "0641096{$orden}", 'dropi_orden_id' => $orden, 'transportadora' => 'X',
        'cliente_nombre' => 'Ana', 'monto_esperado_proveedor' => 1000 * $cantidad, 'dropi_creado_at' => now()->subDay(),
    ]);
    $p->items()->create(['sku_dropi' => 'DP-8', 'producto_nombre' => 'Go kart', 'variacion' => 'SPIDERMAN', 'cantidad' => $cantidad,
        'precio_proveedor_unit' => 1000, 'producto_id' => test()->kart->id]);
    DropiPedido::whereKey($p->id)->update(['estado' => EstadoPedidoDropi::Pending->value, 'guia_impresa_at' => now()]);

    return $p->fresh();
}

it('con el botón, lo escaneado va de detalle: no cambia el cobro y se descuenta una sola vez', function () {
    $p = dtPedido('990101');
    $e = Livewire::test(EstacionEmpaque::class)
        ->set('codigo', $p->guia)->call('escanear')
        ->call('alternarDetalle')->assertSee('Escanea el producto que va como detalle')
        ->set('codigo', 'son-1-azu')->call('escanear')
        ->assertSet('ultimoResultado.tipo', 'detalle_agregado')
        ->assertSet('detallePara', null)
        ->assertNotDispatched('empaque-completo')
        ->assertSee('Detalle, sin cobrar')
        ->set('codigo', 'GB-008')->call('escanear')
        ->assertDispatched('empaque-completo');

    $detalle = $p->items()->where('es_detalle', true)->sole();
    expect($detalle->variante_id)->toBe($this->sonajero->id)
        ->and((float) $detalle->precio_proveedor_unit)->toBe(0.0)
        ->and((float) $p->fresh()->items->sum(fn ($i) => $i->subtotal()))->toBe(1000.0)
        ->and((float) $p->fresh()->monto_esperado_proveedor)->toBe(1000.0)
        ->and(($this->quedan)())->toBe([5, 5]);

    $e->call('confirmarYSiguiente', null, $p->id);
    $r = EmpaqueRegistro::where('pedido_id', $p->id)->sole();
    expect($p->fresh()->estado)->toBe(EstadoPedidoDropi::Empacado)
        ->and(($this->quedan)())->toBe([4, 4])
        ->and([(int) $r->items_totales, (int) $r->items_escaneados])->toBe([2, 2])
        ->and(RegistrarDevolucion::esperados($p->fresh()))->toHaveCount(2);
});

it('lo escaneado que no pide el pedido también se ofrece como detalle, y se puede quitar', function () {
    $p = dtPedido('990102');
    $e = Livewire::test(EstacionEmpaque::class)
        ->set('codigo', $p->guia)->call('escanear')
        ->set('codigo', 'SON-1-AZU')->call('escanear')
        ->assertSet('ultimoResultado.tipo', 'otra_variante')
        ->assertSee('Va como detalle')
        ->call('enviarComoDetalle')
        ->assertSet('ultimoResultado.tipo', 'detalle_agregado');
    expect($p->items()->where('es_detalle', false)->sole()->producto_id)->toBe($this->kart->id);

    $e->call('quitarDetalle', $p->items()->where('es_detalle', true)->sole()->id)->assertSet('ultimoResultado.tipo', 'detalle_quitado');
    $r = EmpaqueRegistro::where('pedido_id', $p->id)->sole();
    expect($p->items()->count())->toBe(1)->and([(int) $r->items_totales, (int) $r->items_escaneados])->toBe([1, 0]);

    $e->set('codigo', 'GB-008')->call('escanear')->call('confirmarYSiguiente', null, $p->id);
    expect(($this->quedan)())->toBe([4, 5]);
});

it('el detalle puede ser el mismo producto del pedido, y dos iguales quedan en una línea', function () {
    $p = dtPedido('990103');
    $e = Livewire::test(EstacionEmpaque::class)->set('codigo', $p->guia)->call('escanear');
    foreach ([1, 2] as $n) {
        $e->call('alternarDetalle')->set('codigo', 'GB-008')->call('escanear');
    }
    expect((int) $p->items()->where('es_detalle', true)->sole()->cantidad)->toBe(2);
    $e->set('codigo', 'GB-008')->call('escanear')->assertDispatched('empaque-completo')->call('confirmarYSiguiente', null, $p->id);
    expect(($this->quedan)())->toBe([2, 5]);
});

it('si el empaque se suelta, el detalle vuelve a pedirse y no se duplica', function () {
    $p = dtPedido('990104');
    $e = Livewire::test(EstacionEmpaque::class)->set('codigo', $p->guia)->call('escanear')
        ->call('alternarDetalle')->set('codigo', 'SON-1-AZU')->call('escanear')->call('dejarParaDespues')
        ->set('codigo', $p->guia)->call('escanear');
    expect((int) $p->items()->where('es_detalle', true)->sole()->cantidad_pickeada)->toBe(0);

    // Por el botón o escaneándolo normal, es el mismo detalle.
    $e->call('alternarDetalle')->set('codigo', 'SON-1-AZU')->call('escanear');
    $d = $p->items()->where('es_detalle', true)->sole();
    expect([$d->cantidad, $d->cantidad_pickeada])->toBe([1, 1])
        ->and((int) EmpaqueRegistro::where('pedido_id', $p->id)->where('estado', 'en_curso')->sole()->items_totales)->toBe(2);
});

it('sólo lo agrega quien tiene el pedido abierto y mientras se empaca', function () {
    $p = dtPedido('990105');
    expect(AgregarDetalleAlEmpacar::run($p->id, $this->sonajero->id, null, $this->empacador->id)['ok'])->toBeFalse();
    Livewire::test(EstacionEmpaque::class)->set('codigo', $p->guia)->call('escanear');
    expect(AgregarDetalleAlEmpacar::run($p->id, $this->sonajero->id, null, User::factory()->create()->id)['ok'])->toBeFalse()
        ->and(AgregarDetalleAlEmpacar::make()->quitar($p->id, $p->items()->sole()->id, $this->empacador->id)['ok'])->toBeFalse()
        ->and($p->items()->count())->toBe(1);
});

it('sincronizar con Dropi no borra ni cambia el detalle, y no sale en la hoja', function () {
    $p = dtPedido('990106');
    Livewire::test(EstacionEmpaque::class)->set('codigo', $p->guia)->call('escanear')
        ->call('alternarDetalle')->set('codigo', 'SON-1-AZU')->call('escanear');
    app(SincronizarPedidosDropi::class)->importarPedidos([new PedidoDropiDTO(
        guia: $p->guia, dropiOrdenId: $p->dropi_orden_id, transportadora: 'X', tienda: 'T', vendedorNombre: 'V',
        vendedorIdentificacion: null, clienteNombre: 'Ana', clienteDoc: null, clienteTelefono: null, clienteDireccion: null,
        clienteCiudad: 'BOGOTA', clienteDepto: null, estadoDropi: 'sin_estado', montoEsperadoProveedor: 1000.0,
        montoClienteFinal: null, gananciaVendedor: null, fleteTransportadora: null,
        items: [new ItemDropiDTO('DP-8', 1, 1000.0, 'Go kart', 'SPIDERMAN')], creadoAt: CarbonImmutable::parse('2026-12-17 09:00'),
    )]);
    $p = DropiPedido::with('items')->find($p->id);
    $hoja = app(RecoleccionDelCorte::class)->totalesDe(collect([$p]));
    expect($p->items)->toHaveCount(2)
        ->and((int) $p->items->firstWhere('es_detalle', true)->cantidad)->toBe(1)
        ->and(array_keys($hoja))->toBe(['DP-8']);
});
