<?php

/**
 * «Guías sin despachar» (bodega, 15-dic-2026): cada día, qué quedó de días
 * anteriores, por qué y a quién le toca. Parte de lo que dice Dropi.
 */

use App\Models\User;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Filament\Pages\GuiasSinDespacharDropi;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiLoteImpresion;
use App\Modules\Dropi\Models\DropiManifiesto;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Services\GuiasSinDespachar;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Queue::fake();
    $this->travelTo('2026-12-15 14:30:00');
    $this->seed(\Database\Seeders\PermisosSeeder::class);
    Filament::setCurrentPanel('admin');
    $this->usuario = User::factory()->create();
    $this->usuario->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $this->actingAs($this->usuario);

    $this->corte = DropiCorte::create(['fecha' => '2026-12-10', 'numero' => 1]);
    $this->venta = InventarioUbicacion::create(['codigo' => 'R-A-01', 'nombre' => 'Bodega Dropi', 'activa' => true, 'categoria' => 'venta']);
    $this->reserva = InventarioUbicacion::create(['codigo' => 'RES-PROV-02', 'nombre' => 'Reserva', 'activa' => true, 'categoria' => 'reserva_proveedor']);
    $this->lagarto = Producto::create(['referencia' => 'SM51S', 'nombre' => 'Lagarto', 'desglose_stock' => false, 'activo' => true]);
    $this->celular = Producto::create(['referencia' => 'AND2505-917', 'nombre' => 'Celular', 'desglose_stock' => false, 'activo' => true]);
    InventarioMovimiento::create(['producto_id' => $this->lagarto->id, 'ubicacion_id' => $this->venta->id, 'tipo' => 'entrada_compra', 'cantidad' => 1, 'costo_unit' => 100]);
    InventarioMovimiento::create(['producto_id' => $this->celular->id, 'ubicacion_id' => $this->reserva->id, 'tipo' => 'entrada_compra', 'cantidad' => 1460, 'costo_unit' => 100]);
});

function gsdPedido(string $orden, array $cambios = [], string $estado = 'pending', string $enDropi = 'GUIA_GENERADA', ?Producto $producto = null): DropiPedido
{
    $cambios += ['corte_id' => test()->corte->id, 'guia' => "0641{$orden}", 'guia_impresa_at' => '2026-12-10 09:00:00'];
    $p = DropiPedido::create(['dropi_orden_id' => $orden, 'transportadora' => 'ENVIA', 'cliente_nombre' => 'Silvia', 'monto_esperado_proveedor' => 1000, 'dropi_creado_at' => '2026-12-09 10:00:00', 'guia' => $cambios['guia']]);
    $producto ??= test()->lagarto;
    $p->items()->create(['sku_dropi' => "S{$producto->id}", 'producto_nombre' => $producto->nombre, 'cantidad' => 1, 'precio_proveedor_unit' => 1000, 'producto_id' => $producto->id]);
    DropiPedido::whereKey($p->id)->update($cambios + ['estado' => $estado]);
    DB::table('dropi_web_huellas')->insert(['dropi_orden_id' => $orden, 'huella' => 'x', 'estatus_dropi' => $enDropi, 'visto_at' => now()]);

    return $p->fresh();
}

function gsdCausas(string $hasta = ''): array
{
    return app(GuiasSinDespachar::class)->filas($hasta)->pluck('causa', 'orden')->all();
}

it('dice por qué está cada una y reparte el saldo desde la más vieja', function () {
    gsdPedido('1001');
    gsdPedido('1002', ['guia_impresa_at' => '2026-12-11 09:00:00'], 'alistando');
    gsdPedido('1003', producto: $this->celular);
    gsdPedido('1004', ['corte_id' => null, 'guia_impresa_at' => null]);
    gsdPedido('1005', ['guia' => '1005', 'corte_id' => null, 'guia_impresa_at' => null], enDropi: 'PENDIENTE');
    gsdPedido('1006', [], 'empacado');
    gsdPedido('1007', [], 'empacado');
    DropiManifiesto::create(['dropi_id' => 1, 'dropi_creado_at' => '2026-12-11 16:00:00', 'guias' => [['orden' => '1007', 'guia' => '06411007']]]);

    expect(gsdCausas())->toMatchArray([
        '1004' => 'sin_corte', '1005' => 'sin_guia', '1003' => 'sin_saldo', '1006' => 'sin_manifiesto', '1007' => 'sin_recibir',
    ]);

    // 1004 es la más vieja y se lleva el único lagarto; a la 1001 ya no le alcanza.
    $filas = app(GuiasSinDespachar::class)->filas()->keyBy('orden');
    expect($filas['1001']['causa'])->toBe('sin_saldo')
        ->and($filas['1001']['detalle'])->toContain('no queda saldo')
        ->and($filas['1001']['dias'])->toBe(5)
        ->and($filas['1005']['guia'])->toBe('')
        ->and($filas['1007']['detalle'])->toContain('Manifiesto del 11/12');

    InventarioMovimiento::create(['producto_id' => $this->lagarto->id, 'ubicacion_id' => $this->venta->id, 'tipo' => 'entrada_compra', 'cantidad' => 10, 'costo_unit' => 100]);
    expect(gsdCausas())->toMatchArray(['1001' => 'sin_empacar', '1002' => 'sin_empacar', '1003' => 'sin_saldo']);
});

it('lo que entró después del último corte espera el próximo y no cuenta como atrasado', function () {
    $sinGuia = ['corte_id' => null, 'guia_impresa_at' => null];
    gsdPedido('1101');
    // Estaba en el ERP cuando se generó el corte y quedó por fuera: eso sí es un atraso.
    gsdPedido('1102', $sinGuia + ['guia' => '1102', 'created_at' => '2026-12-14 11:00:00'], enDropi: 'PENDIENTE');
    // Vieja en Dropi, pero la confirmaron después del corte.
    gsdPedido('1103', $sinGuia + ['guia' => '1103', 'created_at' => '2026-12-14 16:00:00'], enDropi: 'PENDIENTE');
    gsdPedido('1104', $sinGuia + ['guia' => '1104', 'created_at' => '2026-12-14 16:00:00', 'fuera_de_corte_at' => '2026-12-14 17:00:00'], enDropi: 'PENDIENTE');
    expect(gsdCausas()['1103'])->toBe('sin_guia'); // Sin ningún corte generado no hay con qué comparar.

    $lote = fn (string $cuando) => DropiLoteImpresion::forceCreate(['corte_id' => $this->corte->id, 'pedidos' => [], 'total' => 0, 'guias_pendientes' => 0, 'estado' => DropiLoteImpresion::LISTO, 'created_at' => $cuando]);
    $lote('2026-12-14 12:30:00');
    expect(gsdCausas())->toMatchArray(['1102' => 'sin_guia', '1103' => 'espera_corte', '1104' => 'sin_guia']);

    Livewire::test(GuiasSinDespacharDropi::class)->assertSee('Esperan el próximo corte')->assertSee('No cuentan como atrasadas')
        ->assertSee('3 de 3')->assertSee('Orden 1102')->assertDontSee('Orden 1103')
        ->call('verCausa', 'espera_corte')->assertSee('Orden 1103')->assertDontSee('Orden 1102')->assertDontSee('1 de 3')
        ->call('verCausa', 'espera_corte')->set('buscar', '1103')->assertSee('Orden 1103')->assertSee('1 de 1');

    $vistas = [];
    View::composer('dropi.pdf.guias-sin-despachar', function ($v) use (&$vistas) { $vistas[] = $v->getData(); });
    $this->get(route('dropi.sin-despachar.pdf'))->assertOk();
    $this->get(route('dropi.sin-despachar.pdf', ['causa' => 'espera_corte']))->assertOk();
    expect($vistas[0]['total'])->toBe(3)->and($vistas[0]['partes']->keys()->all())->not->toContain('espera_corte')
        ->and($vistas[1]['total'])->toBe(1);

    // Sale otro corte y la 1103 no entró: ahora sí está atrasada.
    $lote('2026-12-15 09:00:00');
    expect(gsdCausas()['1103'])->toBe('sin_guia');
});

it('sólo trae lo de días anteriores que Dropi sigue viendo sin despachar', function () {
    gsdPedido('2001');
    gsdPedido('2002', ['guia_impresa_at' => '2026-12-15 08:00:00']);
    gsdPedido('2003', [], 'empacado', 'DESPACHADA');
    gsdPedido('2004', [], 'despachado');
    gsdPedido('2005', [], 'cancelado_dropi');

    expect(array_keys(gsdCausas()))->toBe([2001])
        ->and(array_keys(gsdCausas('todos')))->toBe([2001, 2002]);
});

it('lo que Dropi dejó de mostrar no cuenta, y si la lectura se cae la lista no se vacía', function () {
    gsdPedido('2101');
    gsdPedido('2102');
    DB::table('dropi_web_huellas')->where('dropi_orden_id', 2102)->update(['visto_at' => now()->subDays(3)]);
    \Illuminate\Support\Facades\Cache::forever(\App\Modules\Dropi\Actions\SincronizarDropiWeb::CACHE_ULTIMA, now()->toIso8601String());

    expect(array_keys(gsdCausas()))->toBe([2101]);

    // Ocho horas sin hablar con Dropi: sigue saliendo lo último que se supo.
    $this->travel(8)->hours();
    expect(array_keys(gsdCausas()))->toBe([2101]);
});

it('la pantalla filtra por causa, mes y texto', function () {
    gsdPedido('3001');
    gsdPedido('3002', ['guia_impresa_at' => '2026-11-28 08:00:00'], 'empacado');

    Livewire::test(GuiasSinDespacharDropi::class)
        ->assertSee('06413001')->assertSee('06413002')->assertSee('17')
        ->call('verCausa', 'sin_manifiesto')->assertDontSee('06413001')->assertSee('06413002')
        ->call('verCausa', 'sin_manifiesto')->assertSee('06413001')
        ->set('mes', '2026-12')->assertSee('06413001')->assertDontSee('06413002')
        ->set('mes', '')->set('buscar', '3002')->assertDontSee('06413001')->assertSee('06413002')
        ->set('buscar', '')->set('causa', 'inventada')->assertSee('06413001')->assertSee('06413002');
});

it('el Excel respeta los filtros y no le quita el 0 a la guía', function () {
    gsdPedido('4001');
    gsdPedido('4002', [], 'empacado');

    $r = $this->get(route('dropi.sin-despachar.excel', ['causa' => 'sin_manifiesto']))->assertOk();
    $archivo = tempnam(sys_get_temp_dir(), 'gsd');
    file_put_contents($archivo, $r->streamedContent());
    $hoja = IOFactory::createReader('Xlsx')->load($archivo)->getActiveSheet();
    unlink($archivo);

    expect($hoja->getCell('C4')->getValue())->toBe('06414002')
        ->and($hoja->getCell('H4')->getValue())->toBe('Bodega')
        ->and($hoja->getHighestDataRow())->toBe(4);
});

it('lo de ayer que entró al corte de hoy no se mezcla, y se puede escoger hasta qué corte', function () {
    $ayer = DropiCorte::create(['fecha' => '2026-12-14', 'numero' => 2]);
    $hoy = DropiCorte::create(['fecha' => '2026-12-15', 'numero' => 1]);
    gsdPedido('5001');
    gsdPedido('5002', ['corte_id' => $ayer->id, 'guia_impresa_at' => '2026-12-14 15:00:00']);
    // La guía de un corte viejo que salió hoy: sólo si se pide ese corte.
    gsdPedido('5003', ['corte_id' => $ayer->id, 'guia_impresa_at' => '2026-12-15 08:00:00']);
    gsdPedido('5004', ['corte_id' => $hoy->id, 'guia_impresa_at' => null]);
    gsdPedido('5005', ['corte_id' => null, 'guia_impresa_at' => null]);
    $ordenes = fn (string $hasta) => collect(array_keys(gsdCausas($hasta)))->sort()->values()->all();

    expect($ordenes(''))->toBe([5001, 5002, 5005])
        ->and($ordenes((string) $this->corte->id))->toBe([5001, 5005])
        ->and($ordenes((string) $ayer->id))->toBe([5001, 5002, 5003, 5005])
        ->and($ordenes((string) $hoy->id))->toBe([5001, 5002, 5003, 5004, 5005])
        ->and($ordenes('todos'))->toBe([5001, 5002, 5003, 5004, 5005])
        ->and($ordenes('999999'))->toBe([5001, 5002, 5005]);

    Livewire::test(GuiasSinDespacharDropi::class)->assertSee('2026-12-15 — Corte 1')->assertDontSee('06415004')
        ->set('hasta', (string) $hoy->id)->assertSee('06415004')
        ->assertSee(route('dropi.sin-despachar.pdf', ['hasta' => $hoy->id]), false)
        ->set('hasta', (string) $this->corte->id)->assertDontSee('06415002')->assertSee('06415001');

    $vista = null;
    View::composer('dropi.pdf.guias-sin-despachar', function ($v) use (&$vista) { $vista = $v->getData(); });
    $this->get(route('dropi.sin-despachar.pdf', ['hasta' => $ayer->id]))->assertOk();
    expect($vista['total'])->toBe(4)->and($vista['hasta'])->toBe('Hasta 2026-12-14 — Corte 2');
});

it('la pantalla ofrece el PDF y el Excel con los filtros puestos', function () {
    gsdPedido('4001');

    Livewire::withQueryParams(['buscar' => '4001'])->test(GuiasSinDespacharDropi::class)
        ->assertSee(route('dropi.sin-despachar.pdf', ['buscar' => '4001']), false)->assertSee(route('dropi.sin-despachar.excel', ['buscar' => '4001']), false);
});

it('el PDF respeta los filtros, va por causa y no pierde el 0 de la guía', function () {
    gsdPedido('4001');
    gsdPedido('4002', [], 'empacado');
    $vistas = [];
    View::composer('dropi.pdf.guias-sin-despachar', function ($v) use (&$vistas) { $vistas[] = $v->getData(); });

    $r = $this->get(route('dropi.sin-despachar.pdf', ['causa' => 'sin_manifiesto']))->assertOk()->assertHeader('content-type', 'application/pdf');
    $this->get(route('dropi.sin-despachar.pdf', ['causa' => 'inventada']))->assertOk();
    $this->get(route('dropi.sin-despachar.pdf', ['buscar' => 'no existe']))->assertOk();
    expect($r->getContent())->toStartWith('%PDF')
        ->and($vistas[0]['total'])->toBe(1)->and($vistas[0]['partes']->keys()->all())->toBe(['sin_manifiesto'])
        ->and($vistas[1]['total'])->toBe(2)->and($vistas[2]['total'])->toBe(0);

    $html = view('dropi.pdf.guias-sin-despachar', $vistas[0])->render();
    expect($html)->toContain('06414002')->toContain('Le toca a: <strong>Bodega</strong>')->not->toContain('06414001');
});

it('sin permiso de pedidos ni de empaque no se ve ni se descarga', function () {
    $this->actingAs(User::factory()->create());

    expect(GuiasSinDespacharDropi::canAccess())->toBeFalse();
    $this->get(route('dropi.sin-despachar.excel'))->assertForbidden();
    $this->get(route('dropi.sin-despachar.pdf'))->assertForbidden();
});
