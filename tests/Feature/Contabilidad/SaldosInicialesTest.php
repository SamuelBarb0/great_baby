<?php

/**
 * Saldos iniciales desde Excel (reunión de Lahida del 30-nov-2026: subir los
 * saldos iniciales del e-commerce «el miércoles»). Sale un asiento manual de
 * apertura de Dropi; el tercero de cada línea llega al libro.
 */

use App\Auth\Permisos;
use App\Models\Contacto;
use App\Models\User;
use App\Modules\Cartera\Models\MovimientoContable;
use App\Modules\Contabilidad\Actions\AsientosManuales;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Contabilidad\Models\AsientoManual;
use App\Modules\Contabilidad\Models\PlanCuenta;
use App\Modules\Contabilidad\Services\SaldosIniciales;
use App\Modules\Dropi\Filament\Pages\AsientosManualesDropi;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Illuminate\Support\Facades\Queue::fake();
    foreach ([
        ['11100501', 'Billetera Virtual Dropi', true], ['22050501', 'Proveedores nacionales', true],
        ['2205', 'Proveedores', false], ['13050501', 'Clientes nacionales', true],
        ['37050501', 'Utilidades acumuladas', true], ['143504', 'Juguetería', true],
    ] as [$codigo, $nombre, $hoja]) {
        PlanCuenta::create(['codigo' => $codigo, 'nombre' => $nombre, 'clase' => $codigo[0], 'nivel' => 4,
            'naturaleza' => in_array($codigo[0], ['1', '5', '6'], true) ? 'debito' : 'credito',
            'permite_movimiento' => $hoja, 'activa' => true]);
    }
    $this->proveedor = Contacto::create(['numero_documento' => '900123456', 'nombre_completo' => 'Textiles SAS', 'es_proveedor' => true, 'ciudad' => 'Bogotá']);
    $this->cliente = Contacto::create(['numero_documento' => '1.098.765.432', 'nombre_completo' => 'Don Jorge', 'es_cliente' => true, 'ciudad' => 'Bucaramanga']);
    $this->user = User::factory()->create();
});

/** Un Excel en disco con estas filas debajo del encabezado. */
function siExcel(array $filas, array $encabezado = ['CUENTA', 'TERCERO', 'DEBITO', 'CREDITO', 'DETALLE']): string
{
    $libro = new Spreadsheet();
    $libro->getActiveSheet()->fromArray([['Saldos iniciales Great Baby e-commerce'], $encabezado, ...$filas]);
    $ruta = tempnam(sys_get_temp_dir(), 'si').'.xlsx';
    (new Xlsx($libro))->save($ruta);

    return $ruta;
}

it('entiende el dinero como lo escribe la gente', function () {
    expect(SaldosIniciales::valor('1.500.000'))->toBe(1500000.0)
        ->and(SaldosIniciales::valor('$ 1.500.000,50'))->toBe(1500000.5)
        ->and(SaldosIniciales::valor('1,500,000.50'))->toBe(1500000.5)
        ->and(SaldosIniciales::valor('2500,75'))->toBe(2500.75)
        ->and(SaldosIniciales::valor(''))->toBe(0.0)
        ->and(SaldosIniciales::valor(1200))->toBe(1200.0)
        ->and(SaldosIniciales::valor('mil'))->toBeNull();
});

it('encuentra al tercero con o sin puntos y dígito de verificación', function () {
    expect(AsientosManuales::contactoPorDocumento('900.123.456-7'))->toBe($this->proveedor->id)
        ->and(AsientosManuales::contactoPorDocumento('900123456'))->toBe($this->proveedor->id)
        ->and(AsientosManuales::contactoPorDocumento('1098765432'))->toBe($this->cliente->id)
        ->and(AsientosManuales::contactoPorDocumento('555'))->toBeNull()
        ->and(AsientosManuales::contactoPorDocumento(''))->toBeNull();
});

it('lee el Excel, cuadra y avisa lo que conviene revisar sin frenar', function () {
    $r = app(SaldosIniciales::class)->leer(siExcel([
        [11100501, '', '1.500.000', '', 'Wallet al corte'],
        ['13050501', '1098765432', 300000, null, 'Factura de Don Jorge'],
        ['143504', '', 200000, '', ''],
        ['22050501', '900.123.456-7', '', 1200000, 'Factura 123'],
        ['22050501', '800999999', '', 800000, 'Proveedor sin crear'],
        ['', '', '', '', ''],
    ]));

    expect($r['errores'])->toBe([])
        ->and($r['lineas'])->toHaveCount(5)
        ->and($r['total_debe'])->toBe(2000000.0)
        ->and($r['total_haber'])->toBe(2000000.0)
        ->and($r['lineas'][0]['cuenta_puc'])->toBe('11100501')
        ->and($r['lineas'][2]['descripcion'])->toBe('Saldo inicial · Juguetería')
        ->and($r['lineas'][3]['tercero_nombre'])->toBe('Textiles SAS')
        ->and($r['avisos'])->toHaveCount(2)
        ->and(implode(' ', $r['avisos']))->toContain('800999999')->toContain('inventario');
});

it('no deja pasar cuentas de grupo, inventadas, filas con las dos columnas ni un archivo descuadrado', function () {
    $r = app(SaldosIniciales::class)->leer(siExcel([
        ['2205', '', '', 100, 'Grupo'],
        ['99999999', '', 100, '', 'No existe'],
        ['11100501', '', 50, 50, 'Las dos'],
        ['11100501', '', 'mucho', '', 'Ilegible'],
        ['11100501', '', 1000, '', 'Bien'],
        ['22050501', '', '', 900, 'Bien'],
    ]));

    expect($r['errores'])->toHaveCount(5)
        ->and($r['errores'][0])->toContain('Fila 3')->toContain('de grupo')
        ->and($r['errores'][1])->toContain('no existe')
        ->and($r['errores'][2])->toContain('a la vez')
        ->and($r['errores'][3])->toContain('no es un número')
        ->and($r['errores'][4])->toContain('No cuadra')->toContain('100,00');

    $sinEncabezado = app(SaldosIniciales::class)->leer(siExcel([['11100501', 100]], ['COD', 'VALOR']));
    expect($sinEncabezado['errores'][0])->toContain('No encontré el encabezado');
});

it('crea un solo asiento de apertura de Dropi, con el tercero en el libro, y no deja cargarlo dos veces', function () {
    $svc = app(SaldosIniciales::class);
    $r = $svc->leer(siExcel([
        ['11100501', '', 1500000, '', 'Wallet'],
        ['22050501', '900123456-7', '', 1500000, 'Factura 123'],
    ]));
    $a = $svc->crear($r['lineas'], '2026-11-30', $this->user, LineaNegocio::Dropi, 'saldos.xlsx');

    expect($a->linea_negocio)->toBe(LineaNegocio::Dropi)
        ->and($a->glosa)->toStartWith(SaldosIniciales::GLOSA)->toContain('30/11/2026')
        ->and((float) $a->valor_total)->toBe(1500000.0)
        ->and($a->lineas)->toHaveCount(2);

    $libro = MovimientoContable::where('origen_type', AsientoManual::class)->where('origen_id', $a->id)->get();
    expect($libro)->toHaveCount(2)
        ->and($libro->firstWhere('cuenta_puc', '22050501')->tercero_id)->toBe($this->proveedor->id)
        ->and($libro->firstWhere('cuenta_puc', '22050501')->tercero_type)->toBe(Contacto::class)
        ->and($libro->firstWhere('cuenta_puc', '11100501')->tercero_id)->toBeNull()
        ->and($libro->first()->fecha->toDateString())->toBe('2026-11-30')
        ->and($libro->first()->linea_negocio)->toBe(LineaNegocio::Dropi);

    // Otra vez: la revisión lo dice y crear lo frena.
    $otra = $svc->leer(siExcel([['11100501', '', 1, '', 'x'], ['22050501', '', '', 1, 'y']]));
    expect(end($otra['errores']))->toContain("#{$a->id}");
    expect(fn () => $svc->crear($otra['lineas'], '2026-11-30', $this->user))->toThrow(App\Support\PasoNoPermitido::class);

    // Anulado, se puede volver a cargar.
    AsientosManuales::anular($a, $this->user, 'Se cargó con el archivo equivocado');
    expect($svc->leer(siExcel([['11100501', '', 1, '', 'x'], ['22050501', '', '', 1, 'y']]))['errores'])->toBe([]);
});

it('la plantilla se lee sin errores', function () {
    $ruta = tempnam(sys_get_temp_dir(), 'pl').'.xlsx';
    SaldosIniciales::escribirPlantilla($ruta);

    $r = app(SaldosIniciales::class)->leer($ruta);
    expect($r['errores'])->toBe([])->and($r['lineas'])->toHaveCount(2);
});

it('en el panel de Dropi: la revisión muestra los errores y sin ellos crea el asiento', function () {
    $this->seed(Database\Seeders\PermisosSeeder::class);
    $rol = Role::firstOrCreate(['name' => 'Contador', 'guard_name' => 'web']);
    $rol->syncPermissions(collect(Permisos::MATRIZ)->filter(fn ($roles) => in_array('Contador', $roles, true))
        ->keys()->flatMap(fn ($s) => Permisos::permisosDe($s))->all());
    $this->user->assignRole($rol);
    $this->actingAs($this->user);
    Filament::setCurrentPanel('admin');

    $svc = app(SaldosIniciales::class);
    $malo = $svc->leer(siExcel([['11100501', '', 10, '', 'x'], ['22050501', '', '', 9, 'y']]));
    Cache::put('saldos-iniciales:malo', $malo + ['fecha' => '2026-11-30', 'archivo' => 'malo.xlsx', 'user_id' => $this->user->id], 600);
    Livewire::test(AsientosManualesDropi::class)
        ->assertActionExists('saldosIniciales')
        ->assertActionExists('plantillaSaldos')
        ->mountAction('confirmarSaldos', ['token' => 'malo'])
        ->assertMountedActionModalSee('No cuadra')
        ->callMountedAction();
    expect(AsientoManual::count())->toBe(0);

    $bueno = $svc->leer(siExcel([['11100501', '', 10, '', 'x'], ['22050501', '900123456', '', 10, 'y']]));
    Cache::put('saldos-iniciales:bueno', $bueno + ['fecha' => '2026-11-30', 'archivo' => 'bueno.xlsx', 'user_id' => $this->user->id], 600);
    Livewire::test(AsientosManualesDropi::class)
        ->mountAction('confirmarSaldos', ['token' => 'bueno'])
        ->assertMountedActionModalSee(['Textiles SAS', 'Crear asiento de apertura'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $a = AsientoManual::sole();
    expect($a->linea_negocio)->toBe(LineaNegocio::Dropi)
        ->and($a->glosa)->toContain('archivo bueno.xlsx')
        ->and(Cache::has('saldos-iniciales:bueno'))->toBeFalse();
});
