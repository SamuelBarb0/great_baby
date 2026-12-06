<?php

use App\Models\User;
use App\Modules\Dropi\Actions\ProcesarEscaneoEmpaque;
use App\Modules\Dropi\Filament\Pages\CatalogoProductosDropi;
use App\Modules\Dropi\Filament\Pages\KardexDropi;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoReferencia;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

/*
 * Varias referencias para un mismo producto en /admin (audio del 5-dic-2026:
 * «como en el sistema anterior»). Se editan con «Referencias» en «Buscar
 * producto» y con cualquiera se encuentra, se pistolea al empacar y suma en el
 * Excel de carga (ese caso está en CargaProductosDropiTest).
 */

beforeEach(function () {
    Queue::fake();
    Filament::setCurrentPanel('admin');
    $this->aracely = User::factory()->create();
    $this->aracely->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));

    $this->volante = Producto::create(['referencia' => 'OR-VOL', 'nombre' => 'Volante musical', 'desglose_stock' => false, 'activo' => true]);
    $this->tapete = Producto::create(['referencia' => 'OR-TAP', 'nombre' => 'Tapete de gateo', 'desglose_stock' => false, 'activo' => true]);
});

function orAccion(Producto $p): TestAction
{
    return TestAction::make('referencias')->table($p);
}

it('«Referencias» agrega otras referencias al producto con quién las puso', function () {
    $this->actingAs($this->aracely);

    Livewire::test(CatalogoProductosDropi::class)
        ->callAction(orAccion($this->volante), data: ['referencias' => [
            ['referencia' => ' VIEJA-123 ', 'motivo' => 'la del sistema anterior'],
            ['referencia' => 'PROV-9', 'motivo' => ''],
        ]])
        ->assertHasNoFormErrors();

    expect($this->volante->referenciasAlternas()->orderBy('referencia')->get(['referencia', 'motivo', 'creado_por'])->toArray())->toBe([
        ['referencia' => 'PROV-9', 'motivo' => null, 'creado_por' => $this->aracely->id],
        ['referencia' => 'VIEJA-123', 'motivo' => 'la del sistema anterior', 'creado_por' => $this->aracely->id],
    ]);
});

it('abre con las que tiene, y al guardar corrige, quita y agrega sin chocar', function () {
    $this->actingAs($this->aracely);
    $a = $this->volante->agregarReferencia('A-1', null, null);
    $b = $this->volante->agregarReferencia('B-2', 'proveedor', null);

    // La A pasa a llamarse como la B, la B se quita y entra una nueva.
    $lw = Livewire::test(CatalogoProductosDropi::class)->mountAction(orAccion($this->volante));
    expect(array_values($lw->get('mountedActions.0.data.referencias')))->toBe([
        ['id' => $a->id, 'referencia' => 'A-1', 'motivo' => null],
        ['id' => $b->id, 'referencia' => 'B-2', 'motivo' => 'proveedor'],
    ]);
    Livewire::test(CatalogoProductosDropi::class)
        ->callAction(orAccion($this->volante), data: ['referencias' => [
            ['id' => $a->id, 'referencia' => 'B-2', 'motivo' => 'renombrada'],
            ['id' => null, 'referencia' => 'C-3', 'motivo' => null],
        ]])
        ->assertHasNoFormErrors();

    expect($this->volante->referenciasAlternas()->orderBy('referencia')->pluck('referencia')->all())->toBe(['B-2', 'C-3'])
        ->and(ProductoReferencia::find($a->id)->referencia)->toBe('B-2')
        ->and(ProductoReferencia::find($b->id))->toBeNull();
});

it('no deja usar la referencia de otro producto, ni la principal, ni repetir', function () {
    $this->actingAs($this->aracely);
    $this->tapete->agregarReferencia('TAP-VIEJA', null, null);

    Livewire::test(CatalogoProductosDropi::class)
        ->callAction(orAccion($this->volante), data: ['referencias' => [['referencia' => 'OR-TAP']]])
        ->assertHasFormErrors(['referencias.0.referencia']);
    Livewire::test(CatalogoProductosDropi::class)
        ->callAction(orAccion($this->volante), data: ['referencias' => [['referencia' => 'TAP-VIEJA']]])
        ->assertHasFormErrors(['referencias.0.referencia']);
    Livewire::test(CatalogoProductosDropi::class)
        ->callAction(orAccion($this->volante), data: ['referencias' => [['referencia' => 'or-vol']]])
        ->assertHasFormErrors(['referencias.0.referencia']);
    Livewire::test(CatalogoProductosDropi::class)
        ->callAction(orAccion($this->volante), data: ['referencias' => [['referencia' => 'X-1'], ['referencia' => 'X-1']]])
        ->assertHasFormErrors();

    expect($this->volante->referenciasAlternas()->count())->toBe(0)
        ->and(CatalogoProductosDropi::errorOtraReferencia('TAP-VIEJA', $this->volante))->toBe('«TAP-VIEJA» ya es del producto Tapete de gateo (OR-TAP).');
});

it('sólo quien maneja los productos de Dropi ve «Referencias»', function () {
    $compras = User::factory()->create();
    $compras->assignRole(Role::firstOrCreate(['name' => 'Compras', 'guard_name' => 'web']));
    $this->actingAs($compras);

    Livewire::test(CatalogoProductosDropi::class)->assertActionHidden(orAccion($this->volante));
});

it('«Buscar producto» y el Kardex encuentran el producto por cualquiera de sus referencias', function () {
    $this->actingAs($this->aracely);
    $this->volante->agregarReferencia('VIEJA-123', null, null);

    Livewire::test(CatalogoProductosDropi::class)
        ->searchTable('VIEJA-123')
        ->assertCanSeeTableRecords([$this->volante])
        ->assertCanNotSeeTableRecords([$this->tapete])
        ->assertSee('También: VIEJA-123');

    expect(Producto::query()->whereIn('id', CatalogoProductosDropi::idsPorOtraReferencia('vieja'))->pluck('referencia')->all())->toBe(['OR-VOL']);
    $kardex = new KardexDropi;
    $kardex->buscar = 'VIEJA-123';
    expect(collect($kardex->getCoincidenciasProperty())->pluck('referencia')->all())->toBe(['OR-VOL']);
});

it('la pistola de empaque reconoce un producto agregado por su otra referencia', function () {
    $this->volante->agregarReferencia('VIEJA-123', null, null);

    [$variante, $producto] = ProcesarEscaneoEmpaque::productoDelCodigo('VIEJA-123');
    expect($variante)->toBeNull()->and($producto?->id)->toBe($this->volante->id);

    // La principal sigue mandando, y lo desconocido sigue sin reconocerse.
    expect(ProcesarEscaneoEmpaque::productoDelCodigo('OR-TAP')[1]?->id)->toBe($this->tapete->id)
        ->and(ProcesarEscaneoEmpaque::productoDelCodigo('NO-EXISTE'))->toBe([null, null]);
});
