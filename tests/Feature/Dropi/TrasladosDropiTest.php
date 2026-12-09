<?php

/**
 * Traslados desde el panel de Dropi (reunión con Laida y Ara, 9-dic-2026).
 *
 *   · de un rack a otro de la misma bodega se mueve en un paso, con su costo;
 *   · lo que sale de una bodega con encargado espera su aprobación, y sólo él
 *     (o root) la da; al aprobar sale y el destino lo recibe;
 *   · sin saldo no queda nada a medias;
 *   · anular devuelve la mercancía;
 *   · de un rack a otro no se manda asiento a SIIGO si la cuenta es la misma,
 *     y sí cuando cambia;
 *   · la bodega de almacenaje no cuenta como stock vendible;
 *   · el comando crea la bodega con sus racks sin duplicar.
 */

use App\Auth\Permisos;
use App\Models\User;
use App\Modules\Dropi\Enums\CategoriaUbicacion;
use App\Modules\Dropi\Filament\Pages\TrasladosDropi as Pagina;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Services\ProductosSinDropi;
use App\Modules\Dropi\Services\TrasladosDropi;
use App\Modules\Inventario\Enums\EstadoTraslado;
use App\Modules\Inventario\Models\Traslado;
use App\Modules\Siigo\Jobs\PushAsientoASiigo;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Queue::fake();
    $this->seed(\Database\Seeders\PermisosSeeder::class);

    $rol = Role::firstOrCreate(['name' => 'OperadorDropiTraslados', 'guard_name' => 'web']);
    $rol->givePermissionTo(Spatie\Permission\Models\Permission::firstOrCreate(['name' => Permisos::permiso('dropi_traslados'), 'guard_name' => 'web']));
    $this->ara = User::factory()->create(['name' => 'Ara']);
    $this->ara->assignRole($rol);
    $this->jorge = User::factory()->create(['name' => 'Don Jorge']);

    // La bodega de Ara, con dos racks de venta.
    $this->sede = InventarioUbicacion::create(['codigo' => 'ARA', 'nombre' => 'Bodega Ara', 'categoria' => CategoriaUbicacion::Venta, 'activa' => true]);
    $this->r1 = InventarioUbicacion::create(['bodega_id' => $this->sede->id, 'codigo' => 'ARA-R1', 'nombre' => 'Rack 1', 'categoria' => CategoriaUbicacion::Venta, 'activa' => true]);
    $this->r2 = InventarioUbicacion::create(['bodega_id' => $this->sede->id, 'codigo' => 'ARA-R2', 'nombre' => 'Rack 2', 'categoria' => CategoriaUbicacion::Venta, 'activa' => true]);
    // Su espacio en la bodega grande: almacenaje, encargado don Jorge.
    $this->alm = InventarioUbicacion::create(['codigo' => 'DROPI-ALM', 'nombre' => 'Bodegaje Dropi', 'categoria' => CategoriaUbicacion::Almacenaje, 'activa' => true, 'responsable_user_id' => $this->jorge->id]);
    $this->almR1 = InventarioUbicacion::create(['bodega_id' => $this->alm->id, 'codigo' => 'DROPI-ALM-R1', 'nombre' => 'Bodegaje · Rack 1', 'categoria' => CategoriaUbicacion::Almacenaje, 'activa' => true]);

    $this->producto = Producto::sinKardexAutomatico(fn () => Producto::create([
        'referencia' => 'RS-9021C', 'nombre' => 'La vaca lola', 'desglose_stock' => false, 'stock_directo' => 0, 'precio_proveedor' => 13063,
    ]));
    foreach ([[$this->r1, 40], [$this->almR1, 20]] as [$ubic, $n]) {
        InventarioMovimiento::create(['producto_id' => $this->producto->id, 'ubicacion_id' => $ubic->id, 'tipo' => 'entrada_compra', 'cantidad' => $n, 'costo_unit' => 13063]);
    }
    $this->saldo = fn (InventarioUbicacion $u) => (int) InventarioMovimiento::where('producto_id', $this->producto->id)->where('ubicacion_id', $u->id)->sum('cantidad');
    $this->linea = fn (int $n) => [['sujeto' => "p-{$this->producto->id}", 'cantidad' => $n]];
});

it('mueve de un rack a otro de la misma bodega en un solo paso, con su costo y sin asiento a SIIGO', function () {
    $this->actingAs($this->ara);
    $t = app(TrasladosDropi::class)->crear($this->r1->id, $this->r2->id, ($this->linea)(10), null, $this->ara);

    expect($t->estado)->toBe(EstadoTraslado::Recibido)
        ->and($t->motivo)->toBe(Traslado::MOTIVO_DROPI)
        ->and(($this->saldo)($this->r1))->toBe(30)
        ->and(($this->saldo)($this->r2))->toBe(10);
    $entrada = InventarioMovimiento::where('referencia_tipo', Traslado::class)->where('referencia_id', $t->id)->where('tipo', 'traslado_entrada')->first();
    expect((float) $entrada->costo_unit)->toBe(13063.0);
    Queue::assertNotPushed(PushAsientoASiigo::class);
});

it('lo que sale de la bodega con encargado espera su aprobación, y al aprobar sale y se recibe', function () {
    $this->actingAs($this->ara);
    $t = app(TrasladosDropi::class)->crear($this->almR1->id, $this->r1->id, ($this->linea)(5), 'Para despachar', $this->ara);

    expect($t->estado)->toBe(EstadoTraslado::Borrador)
        ->and($t->requiereAprobacionDelOrigen())->toBeTrue()
        ->and(($this->saldo)($this->almR1))->toBe(20)
        ->and(TrasladosDropi::puedeAprobar($t, $this->ara))->toBeFalse()
        ->and(TrasladosDropi::puedeAprobar($t, $this->jorge))->toBeTrue();
    expect(fn () => app(\App\Modules\Inventario\Actions\EjecutarTraslado::class)->enviar($t))
        ->toThrow(InvalidArgumentException::class, 'falta la aprobación');

    $this->actingAs($this->jorge);
    $t = app(TrasladosDropi::class)->aprobar($t, $this->jorge);
    expect($t->estado)->toBe(EstadoTraslado::EnTransito)
        ->and((int) $t->aprobado_por)->toBe($this->jorge->id)
        ->and(($this->saldo)($this->almR1))->toBe(15)
        ->and(($this->saldo)($this->r1))->toBe(40);

    $this->actingAs($this->ara);
    $t = app(TrasladosDropi::class)->recibir($t);
    expect($t->estado)->toBe(EstadoTraslado::Recibido)
        ->and(($this->saldo)($this->r1))->toBe(45);
});

it('el encargado mueve lo suyo sin pedirse aprobación a sí mismo', function () {
    $this->actingAs($this->jorge);
    $t = app(TrasladosDropi::class)->crear($this->almR1->id, $this->r1->id, ($this->linea)(2), null, $this->jorge);

    expect($t->requiereAprobacionDelOrigen())->toBeFalse()->and($t->estado)->toBe(EstadoTraslado::EnTransito);
});

it('sin saldo en el origen no queda nada a medias', function () {
    $this->actingAs($this->ara);
    expect(fn () => app(TrasladosDropi::class)->crear($this->r1->id, $this->r2->id, ($this->linea)(50), null, $this->ara))
        ->toThrow(InvalidArgumentException::class, 'Stock insuficiente');

    expect(Traslado::count())->toBe(0)->and(($this->saldo)($this->r1))->toBe(40);
});

it('anular un traslado hecho devuelve la mercancía a donde estaba', function () {
    $this->actingAs($this->ara);
    $t = app(TrasladosDropi::class)->crear($this->r1->id, $this->r2->id, ($this->linea)(10), null, $this->ara);
    $t = app(TrasladosDropi::class)->anular($t, 'Se movió al rack equivocado');

    expect($t->estado)->toBe(EstadoTraslado::Anulado)
        ->and(($this->saldo)($this->r1))->toBe(40)
        ->and(($this->saldo)($this->r2))->toBe(0);
});

it('sí manda el asiento a SIIGO cuando las dos puntas tienen cuentas distintas', function () {
    $this->r2->forceFill(['cta_inventario' => '14359901'])->save();
    $this->r1->forceFill(['cta_inventario' => '14350501'])->save();
    $this->actingAs($this->ara);
    app(TrasladosDropi::class)->crear($this->r1->id, $this->r2->id, ($this->linea)(3), null, $this->ara);

    Queue::assertPushed(PushAsientoASiigo::class, 2);
});

it('la bodega de almacenaje no cuenta como stock vendible para Dropi', function () {
    expect(CategoriaUbicacion::Almacenaje->disponibleParaVenta())->toBeFalse()
        ->and($this->alm->fresh()->disponible_para_venta)->toBeFalse()
        ->and(ProductosSinDropi::stockErp($this->producto)['total'])->toBe(40);
});

it('la página sólo la ve quien tiene la casilla, y lista los traslados de Dropi', function () {
    Filament\Facades\Filament::setCurrentPanel('admin');
    $this->actingAs($this->ara);
    app(TrasladosDropi::class)->crear($this->r1->id, $this->r2->id, ($this->linea)(1), null, $this->ara);

    expect(Pagina::canAccess())->toBeTrue();
    Livewire\Livewire::test(Pagina::class)->assertOk()->assertSee('ARA-R2');
    expect(Pagina::buscarEnOrigen($this->r1->id, 'vaca'))->toHaveKey("p-{$this->producto->id}");

    $this->actingAs(User::factory()->create());
    expect(Pagina::canAccess())->toBeFalse();
});

it('«Nuevo traslado» de la página crea y mueve', function () {
    Filament\Facades\Filament::setCurrentPanel('admin');
    $this->actingAs($this->ara);

    Livewire\Livewire::test(Pagina::class)
        ->callAction('nuevo', data: [
            'origen_id' => $this->r1->id, 'destino_id' => $this->r2->id,
            'items' => [['sujeto' => "p-{$this->producto->id}", 'cantidad' => 7]],
        ])
        ->assertHasNoActionErrors();

    expect(Traslado::where('motivo', Traslado::MOTIVO_DROPI)->first()?->estado)->toBe(EstadoTraslado::Recibido)
        ->and(($this->saldo)($this->r2))->toBe(7);
});

it('el comando crea la bodega con sus racks y no los duplica al repetirlo', function () {
    $this->artisan('inventario:crear-bodega', ['codigo' => 'BOD-NUEVA', 'nombre' => 'Bodegaje nuevo', '--racks' => 3, '--responsable' => $this->jorge->id])->assertSuccessful();
    $this->artisan('inventario:crear-bodega', ['codigo' => 'BOD-NUEVA', 'nombre' => 'Bodegaje nuevo', '--racks' => 4])->assertSuccessful();

    $sede = InventarioUbicacion::where('codigo', 'BOD-NUEVA')->first();
    expect($sede->bodega_id)->toBeNull()
        ->and($sede->categoria)->toBe(CategoriaUbicacion::Almacenaje)
        ->and((int) $sede->responsable_user_id)->toBe($this->jorge->id)
        ->and(InventarioUbicacion::where('bodega_id', $sede->id)->orderBy('codigo')->pluck('codigo')->all())
        ->toBe(['BOD-NUEVA-R1', 'BOD-NUEVA-R2', 'BOD-NUEVA-R3', 'BOD-NUEVA-R4']);
});
