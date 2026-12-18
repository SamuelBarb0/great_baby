<?php

/**
 * Abrir la Estación de Empaque desde una guía (bodega, 18-dic-2026): el botón de
 * «¿Por qué no sale?» llevaba a la estación sin decirle cuál, y en turno abría
 * la siguiente del corte de hoy en vez de la de ayer.
 */

use App\Models\User;
use App\Modules\Dropi\Filament\Pages\EstacionEmpaque;
use App\Modules\Dropi\Filament\Pages\GuiasSinDespacharDropi;
use App\Modules\Dropi\Filament\Pages\PorQueNoSaleDropi;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiLoteImpresion;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\EmpaqueRegistro;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Queue::fake();
    $this->travelTo('2026-12-18 09:30:00');
    $this->seed(\Database\Seeders\PermisosSeeder::class);
    Filament::setCurrentPanel('admin');
    [$this->empacador, $this->otro] = User::factory()->count(2)->create()
        ->each(fn ($u) => $u->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web'])))->all();
    $this->actingAs($this->empacador);

    $venta = InventarioUbicacion::create(['codigo' => 'R-A-01', 'nombre' => 'Bodega Dropi', 'activa' => true, 'categoria' => 'venta']);
    $this->triciclo = Producto::create(['referencia' => 'TRI-01', 'nombre' => 'Triciclo', 'desglose_stock' => false, 'activo' => true]);
    InventarioMovimiento::create(['producto_id' => $this->triciclo->id, 'ubicacion_id' => $venta->id, 'tipo' => 'entrada_compra', 'cantidad' => 10, 'costo_unit' => 100]);

    // Tres cortes: el de la guía vieja ya no es de los dos que se están trabajando.
    $cortes = collect(['2026-12-16', '2026-12-17', '2026-12-18'])->map(fn ($f) => DropiCorte::create(['fecha' => $f, 'numero' => 1]));
    $cortes->each(fn ($c) => DropiLoteImpresion::create(['corte_id' => $c->id, 'pedidos' => [], 'total' => 0, 'guias_pendientes' => 0, 'estado' => DropiLoteImpresion::LISTO]));
    $this->vieja = edePedido('9001', $cortes[0], '2026-12-16 09:00:00');
    $this->deHoy = edePedido('9002', $cortes[2], '2026-12-18 09:00:00');
});

function edePedido(string $orden, DropiCorte $corte, string $impresa): DropiPedido
{
    $p = DropiPedido::create(['dropi_orden_id' => $orden, 'guia' => "0641{$orden}", 'transportadora' => 'ENVIA', 'cliente_nombre' => 'Ana', 'monto_esperado_proveedor' => 1000, 'dropi_creado_at' => $impresa]);
    $p->items()->create(['sku_dropi' => 'TRI', 'producto_nombre' => 'Triciclo', 'cantidad' => 2, 'precio_proveedor_unit' => 1000, 'producto_id' => test()->triciclo->id]);
    DropiPedido::whereKey($p->id)->update(['estado' => 'pending', 'corte_id' => $corte->id, 'guia_impresa_at' => $impresa]);
    DB::table('dropi_web_huellas')->insert(['dropi_orden_id' => $orden, 'huella' => 'x', 'estatus_dropi' => 'GUIA_GENERADA', 'visto_at' => now()]);

    return $p->fresh();
}

function edeAbrir(DropiPedido $p)
{
    return Livewire::withQueryParams(['pedido' => (string) $p->id])->test(EstacionEmpaque::class);
}

it('en turno abre la guía del enlace y no la siguiente del corte de hoy', function () {
    session(['empaque.en_turno' => true]);

    edeAbrir($this->vieja)
        ->assertSeeHtml('wire:init="abrirDesdeEnlace"')
        ->assertSet('pedidoActivoId', null) // entrar a la página no toma el pedido
        ->call('abrirDesdeEnlace')
        ->assertSet('pedidoActivoId', $this->vieja->id)
        ->assertSet('pedidoEnlace', '')
        ->assertDontSeeHtml('abrirDesdeEnlace')
        ->call('esperarPedido')
        ->assertSet('pedidoActivoId', $this->vieja->id);
});

it('con otro pedido a medias pregunta, y se puede seguir con el que estaba o cambiar', function () {
    Livewire::test(EstacionEmpaque::class)->set('codigo', $this->deHoy->guia)->call('escanear')->set('codigo', 'TRI-01')->call('escanear');
    $escaneados = fn () => (int) EmpaqueRegistro::where('pedido_id', $this->deHoy->id)->where('estado', 'en_curso')->value('items_escaneados');
    expect($escaneados())->toBe(1);

    edeAbrir($this->vieja)->call('abrirDesdeEnlace')
        ->assertSet('pedidoActivoId', $this->deHoy->id)
        ->assertSee('Seguir con esta')
        ->call('descartarEnlace')
        ->assertDontSee('Seguir con esta')
        ->assertSet('pedidoActivoId', $this->deHoy->id);
    expect($escaneados())->toBe(1);

    edeAbrir($this->vieja)->call('abrirDesdeEnlace')
        ->call('abrirPedido', $this->vieja->id)
        ->assertSet('pedidoActivoId', $this->vieja->id)
        ->assertDontSee('Seguir con esta');
});

it('una ya empacada sólo avisa y no suelta el pedido abierto', function () {
    DropiPedido::whereKey($this->vieja->id)->update(['estado' => 'empacado']);
    Livewire::test(EstacionEmpaque::class)->set('codigo', $this->deHoy->guia)->call('escanear');

    edeAbrir($this->vieja)->call('abrirDesdeEnlace')
        ->assertSet('ultimoResultado.tipo', 'ya_empacado')
        ->assertSet('pedidoActivoId', $this->deHoy->id);
});

it('la que tiene otra persona no se abre ni suelta el pedido abierto', function () {
    $this->actingAs($this->otro);
    Livewire::test(EstacionEmpaque::class)->set('codigo', $this->vieja->guia)->call('escanear')->assertSet('pedidoActivoId', $this->vieja->id);

    $this->actingAs($this->empacador);
    edeAbrir($this->vieja)->call('abrirDesdeEnlace')->assertSet('pedidoActivoId', null)->assertSet('ultimoResultado.tipo', 'error');
    Livewire::test(EstacionEmpaque::class)->set('codigo', $this->deHoy->guia)->call('escanear');
    edeAbrir($this->vieja)->call('abrirDesdeEnlace')->assertSet('pedidoActivoId', $this->deHoy->id);
});

it('un enlace que no existe no hace nada', function (string $id) {
    Livewire::withQueryParams(['pedido' => $id])->test(EstacionEmpaque::class)
        ->call('abrirDesdeEnlace')->assertSet('pedidoActivoId', null)->assertOk();
})->with(['999999', 'abc']);

it('los botones de las dos pantallas llevan el pedido', function () {
    $url = e(EstacionEmpaque::urlDelPedido($this->vieja->id));
    expect($url)->toContain("pedido={$this->vieja->id}");
    $empacada = edePedido('9003', $this->vieja->corte, '2026-12-16 10:00:00');
    DropiPedido::whereKey($empacada->id)->update(['estado' => 'empacado']);

    Livewire::test(PorQueNoSaleDropi::class, ['buscar' => $this->vieja->guia])->assertSeeHtml($url);
    Livewire::test(GuiasSinDespacharDropi::class)->assertSeeHtml($url)
        ->assertSee($empacada->guia)
        ->assertDontSeeHtml(e(EstacionEmpaque::urlDelPedido($empacada->id)));
});
