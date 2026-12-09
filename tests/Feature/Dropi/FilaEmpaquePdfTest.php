<?php

/**
 * La fila de empaque impresa (la señora Lahida, 9-dic-2026: «una lista de cómo
 * viene la fila para que los chicos vayan organizando la mercancía»): el mismo
 * orden de «Siguiente pedido», sin lo que alguien está empacando, con el corte
 * y el producto de la estación, y el rack de cada producto.
 */

use App\Http\Controllers\Dropi\FilaEmpaquePdfController as Fila;
use App\Models\User;
use App\Modules\Dropi\Actions\SincronizarPedidosDropi;
use App\Modules\Dropi\Actions\VincularProductoDropi;
use App\Modules\Dropi\DTOs\ItemDropiDTO;
use App\Modules\Dropi\DTOs\PedidoDropiDTO;
use App\Modules\Dropi\Enums\CategoriaUbicacion;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Filament\Pages\EstacionEmpaque;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiLoteImpresion;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Support\ColaDeEmpaque;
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

    $this->lahida = User::factory()->create();
    $this->lahida->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $this->otro = User::factory()->create();
    $this->otro->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));

    $this->productos = [];
    foreach (['FE-VOL' => 'Volante', 'FE-TAP' => 'Tapete'] as $ref => $nombre) {
        $this->productos[$ref] = Producto::sinKardexAutomatico(fn () => Producto::create(['referencia' => $ref, 'nombre' => $nombre, 'desglose_stock' => false, 'activo' => true]));
        app(VincularProductoDropi::class)->aProducto("SKU-{$ref}", $this->productos[$ref]->id);
    }
    $sede = InventarioUbicacion::create(['codigo' => 'FE-BOD', 'nombre' => 'Bodega', 'categoria' => CategoriaUbicacion::Venta, 'activa' => true]);
    $rack = InventarioUbicacion::create(['bodega_id' => $sede->id, 'codigo' => 'R3-S2-N1-D', 'nombre' => 'Rack 3', 'categoria' => CategoriaUbicacion::Venta, 'activa' => true, 'pasillo' => 3]);
    InventarioMovimiento::create(['tipo' => 'ingreso', 'costo_unit' => 1, 'producto_id' => $this->productos['FE-VOL']->id, 'ubicacion_id' => $rack->id, 'cantidad' => 50]);

    $this->corte = DropiCorte::create(['fecha' => '2026-12-09', 'numero' => 1]);
    DropiLoteImpresion::create(['corte_id' => $this->corte->id, 'pedidos' => [], 'total' => 0, 'guias_pendientes' => 0, 'estado' => DropiLoteImpresion::LISTO]);
});

/** Un pedido impreso y en la fila, en el puesto `$puesto` de la pila. */
function fePedido(string $guia, string $ref, int $puesto, int $cantidad = 1): DropiPedido
{
    app(SincronizarPedidosDropi::class)->importarPedidos([new PedidoDropiDTO(
        guia: $guia, dropiOrdenId: 'O-'.$guia, transportadora: 'ENVIA', tienda: 'T', vendedorNombre: 'Vendedora',
        vendedorIdentificacion: null, clienteNombre: 'Ana', clienteDoc: null, clienteTelefono: null,
        clienteDireccion: null, clienteCiudad: 'CALI', clienteDepto: null, estadoDropi: 'sin_estado',
        montoEsperadoProveedor: 30000, montoClienteFinal: null, gananciaVendedor: null, fleteTransportadora: null,
        items: [new ItemDropiDTO("SKU-{$ref}", $cantidad, 30000, 'x', 'x')],
        creadoAt: CarbonImmutable::parse('2026-12-09 08:00'),
    )]);
    $p = DropiPedido::where('guia', $guia)->firstOrFail();
    $p->estado = EstadoPedidoDropi::Pending;
    $p->save();
    DropiPedido::whereKey($p->id)->update(['corte_id' => test()->corte->id, 'guia_impresa_at' => now(), 'orden_empaque' => $puesto]);

    return $p->fresh();
}

it('va en el mismo orden de «Siguiente pedido», con su puesto y el rack de cada producto', function () {
    $c = fePedido('FE-3', 'FE-TAP', 3);
    $a = fePedido('FE-1', 'FE-VOL', 1, cantidad: 2);
    $b = fePedido('FE-2', 'FE-TAP', 2);

    $filas = Fila::filas(null, null, 50);

    expect(array_map(fn ($f) => $f['pedido']->id, $filas))->toBe(app(ColaDeEmpaque::class)->pedidos()->pluck('id')->all())
        ->and(array_map(fn ($f) => $f['pedido']->id, $filas))->toBe([$a->id, $b->id, $c->id])
        ->and(array_column($filas, 'puesto'))->toBe([1, 2, 3])
        ->and($filas[0]['productos'][0])->toMatchArray(['cantidad' => 2, 'rack' => 'R3-S2-N1-D'])
        ->and($filas[0]['productos'][0]['nombre'])->toContain('Volante')
        ->and($filas[1]['productos'][0]['rack'])->toBeNull(); // el tapete no tiene saldo en ningún rack
});

it('no lista lo que alguien está empacando ni lo ya empacado, y respeta corte, producto y cantidad', function () {
    $a = fePedido('FE-10', 'FE-VOL', 1);
    $b = fePedido('FE-11', 'FE-TAP', 2);
    $c = fePedido('FE-12', 'FE-VOL', 3);
    $d = fePedido('FE-13', 'FE-TAP', 4);

    // Otro empacador tiene abierto el primero, y el último ya se empacó.
    $this->actingAs($this->otro);
    Livewire::test(EstacionEmpaque::class)->call('siguientePedido')->assertSet('pedidoActivoId', $a->id);
    $d->estado = EstadoPedidoDropi::Empacado;
    $d->save();

    expect(array_map(fn ($f) => $f['pedido']->id, Fila::filas(null, null, 50)))->toBe([$b->id, $c->id])
        ->and(array_map(fn ($f) => $f['pedido']->id, Fila::filas(null, $this->productos['FE-VOL']->id, 50)))->toBe([$c->id])
        ->and(Fila::filas(null, null, 1))->toHaveCount(1)
        ->and(Fila::filas($this->corte->id, null, 50))->toHaveCount(2);
});

it('el PDF lo baja quien tiene la estación de empaque; los demás no', function () {
    fePedido('FE-20', 'FE-VOL', 1);

    $this->actingAs($this->lahida)->get(route('dropi.empaque.fila.pdf', ['cantidad' => 'todos']))
        ->assertOk()->assertHeader('Content-Type', 'application/pdf');

    $this->actingAs(User::factory()->create())->get(route('dropi.empaque.fila.pdf'))->assertForbidden();
});

it('la estación muestra los botones de la lista con el corte y el producto escogidos', function () {
    fePedido('FE-30', 'FE-VOL', 1);
    $this->actingAs($this->lahida);

    Livewire::test(EstacionEmpaque::class)
        ->assertSee('Lista de la fila')
        ->assertSee('Toda la fila')
        ->call('filtrarProducto', $this->productos['FE-VOL']->id)
        ->assertSeeHtml('producto='.$this->productos['FE-VOL']->id);
});
