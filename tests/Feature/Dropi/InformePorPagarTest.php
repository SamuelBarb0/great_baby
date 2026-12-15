<?php

/**
 * Audios del 15-dic-2026, 5:20 p. m. · quien registra los gastos pide puntos de
 * miles en el monto (puso 120.000 por 12.000) y un informe de lo que se le debe
 * a Great Baby, «tanto de facturas como de gastos», agrupado, desglosado y por edades.
 */

use App\Models\Contacto;
use App\Models\User;
use App\Modules\Compras\Models\OrdenCompra;
use App\Modules\Compras\Models\RecepcionCompra;
use App\Modules\Compras\Services\CuentasPorPagar;
use App\Modules\Contabilidad\Support\FiltroEjes;
use App\Modules\Dropi\Filament\Pages\CuentasPorPagarDropi;
use App\Modules\Dropi\Filament\Pages\GastosDropi;
use App\Modules\Dropi\Filament\Support\CampoPesos;
use App\Modules\Dropi\Filament\Support\InformePorPagar;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Services\PorPagarDropi;
use App\Modules\Gerencia\Models\GastoOperativo;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    \App\Support\Reglas::limpiarRequestCache();
    $this->seed(Database\Seeders\PermisosSeeder::class);
    Filament::setCurrentPanel('admin');
    $this->aracely = User::factory()->create();
    $this->aracely->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $this->actingAs($this->aracely);

    $this->greatBaby = Contacto::create(['numero_documento' => '901', 'nombre_completo' => 'Great Baby', 'tipo_documento' => 'NIT', 'es_proveedor' => true, 'activo' => true]);
    $this->papeleria = Contacto::create(['numero_documento' => '800', 'nombre_completo' => 'Papelería', 'tipo_documento' => 'NIT', 'es_proveedor' => true, 'activo' => true]);
});

function gastoPorPagar(float $monto, int $diasAtras, array $extra = []): GastoOperativo
{
    static $n = 0;

    return GastoOperativo::create($extra + ['numero' => 'GO-I'.++$n, 'fecha' => now('America/Bogota')->subDays($diasAtras)->toDateString(),
        'categoria' => 'papeleria', 'descripcion' => 'cajas', 'monto' => $monto, 'metodo_pago' => 'transferencia', 'tipo' => 'gasto',
        'estado' => 'aprobado', 'solicita_id' => test()->aracely->id, 'linea_negocio' => 'dropi', 'destino_fiscal' => 'interno',
        'proveedor' => 'Papelería', 'proveedor_id' => test()->papeleria->id]);
}

function compraPorPagar(float $valor, int $diasAtras, ?string $factura, string $linea = 'dropi'): RecepcionCompra
{
    static $n = 0;
    $n++;
    $bodega = InventarioUbicacion::firstOrCreate(['codigo' => 'R-A-01'], ['nombre' => 'Rack A', 'categoria' => 'venta', 'activa' => true]);
    $oc = OrdenCompra::create(['numero' => "OC-I{$n}", 'proveedor_id' => test()->greatBaby->id, 'tipo' => 'nacional', 'moneda' => 'COP',
        'fecha_emision' => now()->toDateString(), 'subtotal' => $valor, 'total' => $valor, 'estado' => 'aprobada', 'linea_negocio' => $linea]);

    return RecepcionCompra::create(['numero' => "REC-I{$n}", 'orden_id' => $oc->id, 'bodega_id' => $bodega->id, 'linea_negocio' => $linea,
        'fecha_recepcion' => now('America/Bogota')->subDays($diasAtras)->toDateString(), 'factura_proveedor' => $factura,
        'estado' => 'confirmada', 'total_recibido' => $valor, 'confirmada_at' => now()]);
}

it('lee los pesos como se escriben acá y no adivina lo que está mal escrito', function (mixed $escrito, ?float $esperado) {
    expect(CampoPesos::aNumero($escrito))->toBe($esperado);
})->with([
    ['12.000', 12_000.0], ['120.000', 120_000.0], ['1.234.567,50', 1_234_567.5], ['7000', 7_000.0], ['950,5', 950.5],
    [7_000, 7_000.0], [1234.5, 1234.5], ['1234.5', null], ['12.00', null], ['12,000', null], ['doce', null], ['-5', null], ['', null],
]);

it('el gasto queda por lo que se escribió, con puntos y centavos', function () {
    $datos = fn (string $monto) => ['fecha' => now('America/Bogota')->toDateString(), 'categoria' => 'papeleria', 'descripcion' => 'cajas', 'monto' => $monto,
        'proveedor_id' => $this->papeleria->id, 'declara' => 'no', 'motivo_destino' => 'Sin factura', 'metodo_pago' => 'transferencia',
        'cuenta_por_pagar' => null, 'tipo' => 'gasto'];
    App\Modules\Contabilidad\Models\PlanCuenta::firstOrCreate(['codigo' => '23359501'], ['nombre' => 'Otros', 'clase' => '2', 'nivel' => 8,
        'naturaleza' => 'credito', 'permite_movimiento' => true, 'activa' => true]);

    foreach (['12.000' => '12000.00', '1.234.567,50' => '1234567.50'] as $escrito => $guardado) {
        Livewire::test(GastosDropi::class)->callAction('nuevo', ['cuenta_por_pagar' => '23359501'] + $datos($escrito))->assertHasNoActionErrors();
        expect(GastoOperativo::latest('id')->value('monto'))->toBe($guardado);
    }
    foreach (['1234.5', '0', ''] as $malo) {
        Livewire::test(GastosDropi::class)->callAction('nuevo', ['cuenta_por_pagar' => '23359501'] + $datos($malo))->assertHasActionErrors(['monto']);
    }
    expect(GastoOperativo::count())->toBe(2);
});

it('junta facturas y gastos de cada tercero, con sus edades, y deja por fuera lo que no se debe', function () {
    $pagadoPorGb = ['acreedor' => 'Great Baby', 'acreedor_id' => $this->greatBaby->id];
    compraPorPagar(1_000_000.92, 8, 'SA415');
    compraPorPagar(500_000, 45, null);
    compraPorPagar(9_999, 1, 'DE-LA-OTRA-EMPRESA', 'great_baby');
    gastoPorPagar(7_000, 0, $pagadoPorGb);
    gastoPorPagar(20_000, 100);
    gastoPorPagar(1, 0, ['estado' => 'pendiente']);
    gastoPorPagar(2, 0, ['estado' => 'pagado']);
    gastoPorPagar(3, 0, ['estado' => 'rechazado']);

    $docs = app(PorPagarDropi::class)->documentos();
    $gb = $docs->where('clave', 'f'.$this->greatBaby->id);
    expect($docs)->toHaveCount(4)->and(round($docs->sum('saldo'), 2))->toBe(1_527_000.92)
        ->and($gb->pluck('saldo', 'edad')->all())->toBe(['31 a 60 días' => 500_000.0, '1 a 30 días' => 1_000_000.92, 'Por vencer' => 7_000.0])
        ->and($gb->firstWhere('saldo', 500_000.0)['factura'])->toBe('Falta la factura')
        ->and($docs->firstWhere('edad', 'Más de 90 días')['tercero'])->toBe('Papelería')
        // La pantalla de siempre no cambia: sigue mostrando sólo lo que tiene factura.
        ->and(app(CuentasPorPagar::class)->pendientes(FiltroEjes::de('dropi', null)))->toHaveCount(1)
        // Por tercero y por fechas.
        ->and(app(PorPagarDropi::class)->documentos('f'.$this->papeleria->id)->sum('saldo'))->toBe(20_000.0)
        ->and(app(PorPagarDropi::class)->documentos(null, now('America/Bogota')->subDays(10)->toDateString())->count())->toBe(2)
        ->and(app(PorPagarDropi::class)->terceros())->toBe(['f'.$this->greatBaby->id => 'Great Baby · 901', 'f'.$this->papeleria->id => 'Papelería · 800']);
});

it('el Excel trae el total por tercero y el detalle, y los dos suman lo mismo', function () {
    compraPorPagar(1_000_000.92, 8, 'SA415');
    gastoPorPagar(7_000, 0, ['acreedor' => 'Great Baby', 'acreedor_id' => $this->greatBaby->id, 'descripcion' => '=1+1']);
    gastoPorPagar(20_000, 100);

    $libro = InformePorPagar::libro(app(PorPagarDropi::class)->documentos());
    [$resumen, $detalle] = [$libro->getSheetByName('Por tercero'), $libro->getSheetByName('Uno por uno')];
    expect($resumen->getCell('A4')->getValue())->toBe('Great Baby')
        ->and(round($resumen->getCell('E4')->getCalculatedValue(), 2))->toBe(1_007_000.92)
        ->and(round($resumen->getCell('E6')->getCalculatedValue(), 2))->toBe(1_027_000.92)
        ->and(round($resumen->getCell('J6')->getCalculatedValue(), 2))->toBe(20_000.0)
        ->and(round($detalle->getCell('O7')->getCalculatedValue(), 2))->toBe(1_027_000.92)
        ->and($detalle->getCell('F5')->getDataType())->toBe('s');
});

it('se baja desde las dos pantallas y avisa si no hay nada', function () {
    foreach ([GastosDropi::class, CuentasPorPagarDropi::class] as $pantalla) {
        Livewire::test($pantalla)->callAction('informePorPagar', [])->assertNotified('No se debe nada con ese filtro');
    }
    gastoPorPagar(7_000, 0);
    foreach ([GastosDropi::class, CuentasPorPagarDropi::class] as $pantalla) {
        Livewire::test($pantalla)->callAction('informePorPagar', ['tercero' => 'f'.$this->papeleria->id])
            ->assertHasNoActionErrors()->assertFileDownloaded('por-pagar-dropi-'.now('America/Bogota')->format('Y-m-d').'.xlsx');
    }
});
