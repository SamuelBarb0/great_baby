<?php

/**
 * La transportadora grande y con su color al lado de la guía en la estación de
 * empaque (3-dic-2026), para reconocerla de un vistazo.
 */

use App\Models\User;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Filament\Pages\EstacionEmpaque;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Support\ColorTransportadora;
use App\Support\Reglas;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

it('cada transportadora tiene su color, sin importar mayúsculas ni tildes; otra sale en gris', function () {
    expect(ColorTransportadora::de('ENVIA'))->toBe(['#dc2626', '#ffffff'])
        ->and(ColorTransportadora::de('Interrapidísimo'))->toBe(['#f97316', '#111827'])
        ->and(ColorTransportadora::de('coordinadora'))->toBe(['#2563eb', '#ffffff'])
        ->and(ColorTransportadora::de('TCC'))->toBe(['#facc15', '#111827'])
        ->and(ColorTransportadora::de('SERVIENTREGA'))->toBe(['#4b5563', '#ffffff'])
        ->and(ColorTransportadora::de(null))->toBe(['#4b5563', '#ffffff']);
});

it('el pedido abierto muestra la transportadora con su color junto a la guía', function () {
    Queue::fake();
    $this->seed(\Database\Seeders\PermisosSeeder::class);
    Filament::setCurrentPanel('admin');
    Reglas::set('empaque.foto_obligatoria', '0');
    $u = User::factory()->create();
    $u->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $this->actingAs($u);

    $corte = DropiCorte::create(['fecha' => now()->toDateString(), 'numero' => 1]);
    $p = DropiPedido::create([
        'corte_id' => $corte->id, 'guia' => '064109700001', 'dropi_orden_id' => '970001', 'transportadora' => 'Coordinadora',
        'cliente_nombre' => 'Ana', 'monto_esperado_proveedor' => 1000, 'dropi_creado_at' => now()->subDay(),
    ]);
    $p->items()->create(['sku_dropi' => 'X', 'producto_nombre' => 'Algo', 'cantidad' => 1, 'precio_proveedor_unit' => 1000]);
    DropiPedido::whereKey($p->id)->update(['estado' => EstadoPedidoDropi::Pending->value, 'guia_impresa_at' => now()]);

    Livewire::test(EstacionEmpaque::class)
        ->set('codigo', $p->guia)->call('escanear')
        ->assertSet('pedidoActivoId', $p->id)
        ->assertSeeHtml('background:#2563eb;color:#ffffff')
        ->assertSee('🚚 COORDINADORA');
});
