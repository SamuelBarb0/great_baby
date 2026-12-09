<?php

/**
 * Bajar guías por número en /admin → Pedidos Dropi (Samuel, 9-dic-2026): la guía
 * 240067110835, «Gestionado en Dropi» y sin corte, no salía en ninguna pantalla
 * para descargarla. Por número sale de cualquier estado o corte, con avisos.
 */

use App\Models\User;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Filament\Resources\DropiPedidoResource\Pages\ListDropiPedidos;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Support\GuiasPorNumero;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Queue::fake();
    config()->set('dropi.web.stickers_url', 'https://stickers.test');
});

function gnPedido(string $guia, string $orden, EstadoPedidoDropi $estado, ?int $corteId = null, bool $sticker = true): DropiPedido
{
    $p = DropiPedido::create([
        'guia' => $guia, 'dropi_orden_id' => $orden, 'transportadora' => 'INTERRAPIDISIMO',
        'cliente_nombre' => "Cliente {$orden}", 'monto_esperado_proveedor' => 1000, 'dropi_creado_at' => now()->subDays(9),
    ]);
    DropiPedido::whereKey($p->id)->update([
        'estado' => $estado->value, 'corte_id' => $corteId,
        'sticker_path' => $sticker ? "stickers/{$orden}.pdf" : null,
    ]);

    return $p->fresh();
}

it('encuentra por guía o por orden, de cualquier estado o corte, y avisa lo que hay que mirar', function () {
    $corte = DropiCorte::create(['fecha' => now()->toDateString(), 'numero' => 1]);
    $viejo = gnPedido('240067110835', '98904936', EstadoPedidoDropi::GestionadoEnDropi);
    $hoy = gnPedido('240067000001', '99000001', EstadoPedidoDropi::Pending, $corte->id);
    $salio = gnPedido('240067000002', '99000002', EstadoPedidoDropi::Despachado, $corte->id);
    $sinSticker = gnPedido('240067000003', '99000003', EstadoPedidoDropi::Pending, null, sticker: false);

    // Mezclado como lo pega bodega: saltos de línea, comas, espacios, repetidos y una orden.
    $r = GuiasPorNumero::buscar(" 240067110835\n240067000001, 99000002 ; 240067000003\n240067110835 NOEXISTE-1 ");

    expect($r['pedidos']->pluck('id')->all())->toEqualCanonicalizing([$viejo->id, $hoy->id, $salio->id, $sinSticker->id])
        ->and($r['con_sticker'])->toEqualCanonicalizing([$viejo->id, $hoy->id, $salio->id])
        ->and($r['no_encontrados'])->toBe(['NOEXISTE-1'])
        ->and($r['de_mas'])->toBe(0)
        ->and(implode("\n", $r['avisos']))
        ->toContain('240067110835 (Cliente 98904936): es del flujo anterior')
        ->toContain('240067000002 (Cliente 99000002): ya salió de bodega (Despachado)')
        ->toContain('240067000003 (Cliente 99000003): no tiene sticker en Dropi')
        ->not->toContain('240067000001');

    // Sólo lee: ningún pedido cambió.
    expect($viejo->fresh()->estado)->toBe(EstadoPedidoDropi::GestionadoEnDropi)
        ->and($viejo->fresh()->corte_id)->toBeNull()
        ->and($viejo->fresh()->guia_impresa_at)->toBeNull();
});

it('«Bajar guías por número» en /admin da el botón al PDF con las guías encontradas', function () {
    $this->seed(\Database\Seeders\PermisosSeeder::class);
    Filament::setCurrentPanel('admin');
    $u = User::factory()->create();
    $u->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $viejo = gnPedido('240067110835', '98904936', EstadoPedidoDropi::GestionadoEnDropi);
    $this->actingAs($u);

    Livewire::test(ListDropiPedidos::class)
        ->callAction('guiasPorNumero', data: ['numeros' => '240067110835'])
        ->assertHasNoActionErrors()
        ->assertNotified('1 guía lista');
});

it('sin nada que descargar lo dice, y nunca más de 300 guías de una vez', function () {
    expect(GuiasPorNumero::buscar("   \n ")['pedidos'])->toHaveCount(0);

    $r = GuiasPorNumero::buscar(implode(' ', array_map(fn ($i) => "X-{$i}", range(1, 305))));
    expect($r['de_mas'])->toBe(5)
        ->and($r['no_encontrados'])->toHaveCount(300);
});

it('mientras se escanea, cada guía sale en su línea con ✔, ⚠ o ✖, en el orden en que entró', function () {
    $hoy = gnPedido('240067000001', '99000001', EstadoPedidoDropi::Pending);
    $viejo = gnPedido('240067110835', '98904936', EstadoPedidoDropi::GestionadoEnDropi);

    // Como lo deja el escáner: cada guía con su Enter, y una repetida.
    $texto = "240067110835\n240067000001\nNOEXISTE-1\n240067110835\n";
    expect(GuiasPorNumero::filas($texto))->toBe([
        ['numero' => '240067110835', 'estado' => 'aviso', 'texto' => 'Cliente 98904936 · INTERRAPIDISIMO · es del flujo anterior (antes del 7-dic). Confirma en Dropi que no haya salido.'],
        ['numero' => '240067000001', 'estado' => 'ok', 'texto' => 'Cliente 99000001 · INTERRAPIDISIMO'],
        ['numero' => 'NOEXISTE-1', 'estado' => 'no', 'texto' => 'No está en el ERP'],
    ]);

    $vista = (string) ListDropiPedidos::vistaGuias($texto);
    expect($vista)->toContain('3 escaneada(s) · 2 encontrada(s)')
        ->toContain('✔ 240067000001')->toContain('⚠ 240067110835')->toContain('✖ NOEXISTE-1')
        ->and((string) ListDropiPedidos::vistaGuias(''))->toContain('Escanea la primera guía');
});
