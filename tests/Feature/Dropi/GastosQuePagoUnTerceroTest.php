<?php

/**
 * Gastos de Dropi que pagó Great Baby (audios y video del 15-dic-2026).
 *
 *  · Queda la deuda con quien pagó, se ve cuánto es y se cancela al pagarle,
 *    diciendo de qué banco sale y con la fecha en que se paga.
 *  · El voucher se sube al registrar, al pagar o después, y es privado.
 *  · Se dice si se declara: «sí» pide la factura, «no» pide el motivo.
 */

use App\Auth\Permisos;
use App\Models\Contacto;
use App\Models\User;
use App\Modules\Cartera\Models\MovimientoContable;
use App\Modules\Contabilidad\Actions\Gastos;
use App\Modules\Contabilidad\Enums\DestinoFiscal;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Contabilidad\Models\Caja;
use App\Modules\Contabilidad\Models\MovimientoCaja;
use App\Modules\Contabilidad\Models\PlanCuenta;
use App\Modules\Dropi\Filament\Pages\GastosDropi;
use App\Modules\Gerencia\Models\GastoOperativo;
use App\Modules\Tesoreria\Services\FlujoDeCaja;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    \App\Support\Reglas::limpiarRequestCache();
    $this->seed(Database\Seeders\PermisosSeeder::class);
    Filament::setCurrentPanel('admin');

    $rol = Role::firstOrCreate(['name' => 'Contador', 'guard_name' => 'web']);
    $rol->syncPermissions(collect(Permisos::MATRIZ)->filter(fn ($roles) => in_array('Contador', $roles, true))
        ->keys()->flatMap(fn ($s) => Permisos::permisosDe($s))->all());
    $this->contadora = User::factory()->create();
    $this->contadora->assignRole($rol);
    $this->aracely = User::factory()->create();
    $this->aracely->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));

    foreach ([cta('cta_bancos_default') => 'Bancolombia Great Baby', '11200599' => 'Banco de Dropi', '11050501' => 'Caja general'] as $codigo => $nombre) {
        PlanCuenta::firstOrCreate(['codigo' => (string) $codigo], ['nombre' => $nombre, 'clase' => '1', 'nivel' => 5,
            'naturaleza' => 'debito', 'permite_movimiento' => true, 'activa' => true]);
    }
    foreach (['2335' => ['Costos y gastos por pagar', false], '23359501' => ['Otros', true], '23809501' => ['Acreedores varios', true]] as $codigo => [$nombre, $recibe]) {
        PlanCuenta::firstOrCreate(['codigo' => (string) $codigo], ['nombre' => $nombre, 'clase' => '2', 'nivel' => strlen((string) $codigo),
            'naturaleza' => 'credito', 'permite_movimiento' => $recibe, 'activa' => true]);
    }
});

function terceroDeGasto(string $documento, string $nombre): int
{
    return Contacto::firstOrCreate(['numero_documento' => $documento], ['nombre_completo' => $nombre, 'tipo_documento' => 'CC',
        'es_proveedor' => true, 'activo' => true, 'en_dropi' => true, 'en_erp' => true])->id;
}

/** El caso del video: domicilio de bolsas, $7.000, lo pagó Great Baby. */
function domicilioDelVideo(array $extra = []): array
{
    return array_merge([
        'fecha' => now('America/Bogota')->subDays(3)->toDateString(), 'categoria' => 'envios', 'descripcion' => 'domicilios bolsas',
        'monto' => 7_000, 'proveedor_id' => terceroDeGasto('1010', 'Domiciliario'), 'declara' => 'no', 'factura_ref' => '629',
        'motivo_destino' => 'Recibo sin factura', 'metodo_pago' => 'por_pagar', 'acreedor_id' => terceroDeGasto('900', 'Great Baby'), 'tipo' => 'gasto',
    ], $extra);
}

function registrarGasto(array $datos): GastoOperativo
{
    Livewire::test(GastosDropi::class)->callAction('nuevo', $datos)->assertHasNoActionErrors();

    return GastoOperativo::latest('id')->firstOrFail();
}

function saldoPorPagar(string $cuenta = '23359501'): float
{
    $q = MovimientoContable::where('cuenta_puc', $cuenta);

    return round((float) (clone $q)->sum('haber') - (float) (clone $q)->sum('debe'), 2);
}

it('lo que pagó Great Baby queda como deuda con él y al pagarle queda en cero', function () {
    $this->actingAs($this->aracely);
    $g = registrarGasto(domicilioDelVideo());

    expect($g->acreedor)->toBe('Great Baby')
        ->and($g->metodo_pago)->toBe('transferencia')
        ->and($g->linea_negocio)->toBe(LineaNegocio::Dropi)
        // «629» es el número de un recibo: tenerlo no lo vuelve declarable.
        ->and($g->factura_ref)->toBe('629')
        ->and($g->destino_fiscal)->toBe(DestinoFiscal::Interno)
        ->and($g->motivo_destino)->toBe('Recibo sin factura');

    // Sin aprobar todavía no es deuda.
    expect(collect(Livewire::test(GastosDropi::class)->instance()->resumen())->pluck('label'))->not->toContain('Se le debe a Great Baby · 900');

    Livewire::test(GastosDropi::class)->callTableAction('aprobar', $g)->assertHasNoTableActionErrors();
    expect(saldoPorPagar())->toBe(7_000.0)
        ->and(collect(Livewire::test(GastosDropi::class)->instance()->resumen())->firstWhere('label', 'Se le debe a Great Baby · 900')['valor'])->toBe('$ 7.000')
        ->and(MovimientoContable::where('origen_id', $g->id)->first()->descripcion)->toContain('lo pagó Great Baby');
    Livewire::test(GastosDropi::class)->assertSee('Se le debe a Great Baby · 900');

    // Sin decir el banco no deja: el de por defecto es el de Great Baby.
    Livewire::test(GastosDropi::class)->callTableAction('pagar', $g, ['metodo_pago' => 'transferencia'])
        ->assertHasTableActionErrors(['cuenta_banco']);
    expect($g->fresh()->estado)->toBe('aprobado');

    $hoy = now('America/Bogota')->toDateString();
    Livewire::test(GastosDropi::class)->callTableAction('pagar', $g, ['metodo_pago' => 'nequi', 'cuenta_banco' => '11200599', 'fecha_pago' => $hoy])
        ->assertHasNoTableActionErrors();

    $banco = MovimientoContable::where('origen_id', $g->id)->where('cuenta_puc', '11200599')->firstOrFail();
    expect(saldoPorPagar())->toBe(0.0)
        ->and($g->fresh()->estado)->toBe('pagado')
        ->and($g->fresh()->metodo_pago)->toBe('nequi')
        ->and((float) $banco->haber)->toBe(7_000.0)
        // El gasto es de hace 3 días; la plata sale hoy.
        ->and($banco->fecha->toDateString())->toBe($hoy)
        ->and(MovimientoContable::where('cuenta_puc', cta('cta_bancos_default'))->exists())->toBeFalse();
});

it('reclasificarlo después de pagado conserva el banco y la fecha del pago', function () {
    $this->actingAs($this->aracely);
    $g = registrarGasto(domicilioDelVideo());
    Gastos::aprobar($g, $this->aracely);
    $hoy = now('America/Bogota')->toDateString();
    Gastos::pagar($g->fresh(), $this->aracely, null, 'transferencia', '11200599', $hoy);

    Gastos::reclasificar($g->fresh(), $g->cuenta_puc, DestinoFiscal::Interno, 'Sigue interno');

    expect(MovimientoContable::where('origen_id', $g->id)->count())->toBe(4)
        ->and(MovimientoContable::where('origen_id', $g->id)->where('cuenta_puc', '11200599')->firstOrFail()->fecha->toDateString())->toBe($hoy)
        ->and(saldoPorPagar())->toBe(0.0);
});

it('si se le paga en efectivo sale de una caja y se le entrega a quien lo pagó', function () {
    $this->actingAs($this->aracely);
    $caja = Caja::create(['codigo' => 'CM-01', 'nombre' => 'Caja menor', 'tipo' => 'menor', 'cuenta_puc' => '11050501', 'saldo_inicial' => 100_000, 'activa' => true]);
    $g = registrarGasto(domicilioDelVideo());
    Gastos::aprobar($g, $this->aracely);

    Livewire::test(GastosDropi::class)->callTableAction('pagar', $g, ['metodo_pago' => 'efectivo', 'caja_id' => $caja->id])
        ->assertHasNoTableActionErrors();

    expect(MovimientoCaja::firstOrFail()->entregado_a)->toBe('Great Baby')
        ->and($g->fresh()->caja_id)->toBe($caja->id)
        ->and($g->fresh()->cuenta_banco)->toBeNull()
        ->and(saldoPorPagar())->toBe(0.0);
});

it('/app no lo paga con el banco por defecto', function () {
    $g = GastoOperativo::create(['numero' => 'GO-T1', 'fecha' => now(), 'categoria' => 'envios', 'descripcion' => 'x', 'monto' => 7_000,
        'metodo_pago' => 'transferencia', 'tipo' => 'gasto', 'estado' => 'aprobado', 'acreedor' => 'Great Baby',
        'solicita_id' => $this->aracely->id, 'linea_negocio' => LineaNegocio::Dropi]);

    $this->actingAs($this->contadora)->post("/app/gastos/{$g->id}/pagado")->assertStatus(422);
    expect($g->fresh()->estado)->toBe('aprobado');
});

it('declararlo exige la factura y no declararlo exige el motivo', function () {
    $this->actingAs($this->contadora);
    $intento = fn (array $d) => Livewire::test(GastosDropi::class)->callAction('nuevo', domicilioDelVideo($d));

    $intento(['declara' => null])->assertHasActionErrors(['declara']);
    $intento(['declara' => 'si', 'factura_ref' => null])->assertHasActionErrors(['factura_ref']);
    $intento(['declara' => 'no', 'motivo_destino' => null])->assertHasActionErrors(['motivo_destino']);
    $intento(['acreedor_id' => null])->assertHasActionErrors(['acreedor_id']);
    $intento(['proveedor_id' => null])->assertHasActionErrors(['proveedor_id']);
    expect(GastoOperativo::count())->toBe(0);

    $g = registrarGasto(domicilioDelVideo(['declara' => 'si', 'factura_ref' => 'FE-1', 'metodo_pago' => 'efectivo']));
    expect($g->destino_fiscal)->toBe(DestinoFiscal::Siigo)
        ->and($g->motivo_destino)->toBeNull()
        // No lo pagó otro: se le debe a quien lo vendió.
        ->and($g->acreedor)->toBeNull()
        ->and($g->tercero()->numero_documento)->toBe('1010');
});

it('el voucher se sube al registrar, al pagar o después, y no reemplaza los anteriores', function () {
    $this->actingAs($this->aracely);
    $g = registrarGasto(domicilioDelVideo(['soportes' => [UploadedFile::fake()->image('recibo.jpg')]]));
    expect($g->adjuntos)->toHaveCount(1);

    Livewire::test(GastosDropi::class)->callTableAction('soportes', $g, ['soportes' => [UploadedFile::fake()->create('factura.pdf', 20, 'application/pdf')]])
        ->assertHasNoTableActionErrors();
    Gastos::aprobar($g->fresh(), $this->aracely);
    Livewire::test(GastosDropi::class)->callTableAction('pagar', $g, ['metodo_pago' => 'transferencia', 'cuenta_banco' => '11200599',
        'fecha_pago' => now('America/Bogota')->toDateString(), 'soportes' => [UploadedFile::fake()->image('voucher.png')]])
        ->assertHasNoTableActionErrors();

    $adjuntos = $g->fresh()->adjuntos;
    expect($adjuntos)->toHaveCount(3)->and($adjuntos[0])->toBe($g->adjuntos[0]);
    foreach ($adjuntos as $ruta) {
        Storage::disk('local')->assertExists($ruta);
    }

    $this->get(route('gastos.soporte', [$g->id, 2]))->assertOk();
    $this->get(route('gastos.soporte', [$g->id, 9]))->assertNotFound();
});

it('el voucher no lo abre quien no ve los gastos de Dropi', function () {
    $this->actingAs($this->aracely);
    $g = registrarGasto(domicilioDelVideo(['soportes' => [UploadedFile::fake()->image('recibo.jpg')]]));

    $this->actingAs(User::factory()->create())->get(route('gastos.soporte', [$g->id, 0]))->assertForbidden();

    // Ni por acá los de las otras empresas.
    $g->update(['linea_negocio' => LineaNegocio::GreatBaby]);
    $this->actingAs($this->aracely)->get(route('gastos.soporte', [$g->id, 0]))->assertForbidden();

    auth()->logout();
    $this->get(route('gastos.soporte', [$g->id, 0]))->assertRedirect();
});

it('«Sólo lo que se debe» y «Lo pagó» filtran la lista', function () {
    $this->actingAs($this->aracely);
    $deuda = registrarGasto(domicilioDelVideo());
    Gastos::aprobar($deuda, $this->aracely);
    $propio = registrarGasto(domicilioDelVideo(['metodo_pago' => 'transferencia']));

    Livewire::test(GastosDropi::class)->filterTable('por_pagar', true)->assertCanSeeTableRecords([$deuda])->assertCanNotSeeTableRecords([$propio]);
    Livewire::test(GastosDropi::class)->filterTable('acreedor', 'Great Baby')->assertCanSeeTableRecords([$deuda])->assertCanNotSeeTableRecords([$propio]);
});

it('el flujo de caja lo cuenta el día que salió la plata', function () {
    GastoOperativo::create(['numero' => 'GO-T2', 'fecha' => '2026-11-20', 'pagado_el' => '2026-12-05', 'categoria' => 'envios', 'descripcion' => 'x',
        'monto' => 7_000, 'metodo_pago' => 'transferencia', 'tipo' => 'gasto', 'estado' => 'pagado', 'solicita_id' => $this->aracely->id]);
    $gastos = fn ($d, $h) => app(FlujoDeCaja::class)->realesDelPeriodo(\Illuminate\Support\Carbon::parse($d), \Illuminate\Support\Carbon::parse($h))['gastos_caja'];

    expect($gastos('2026-11-01', '2026-11-30'))->toBe(0.0)->and($gastos('2026-12-01', '2026-12-31'))->toBe(7_000.0);
});

it('un texto largo cabe en el libro', function () {
    $this->actingAs($this->aracely);
    $g = registrarGasto(domicilioDelVideo(['descripcion' => str_repeat('a', 200), 'acreedor_id' => terceroDeGasto('901', str_repeat('b', 180))]));
    Gastos::aprobar($g, $this->aracely);
    Gastos::pagar($g->fresh(), $this->aracely, null, 'transferencia', '11200599', now()->toDateString());
    expect(MovimientoContable::where('origen_id', $g->id)->count())->toBe(4);
});

it('la cuenta de la deuda la escogen en la pantalla, y la próxima vez ya sale esa', function () {
    $this->actingAs($this->aracely);
    // Sin tocarla sale una que sí recibe movimiento, no el encabezado 2335 de la regla.
    expect(registrarGasto(domicilioDelVideo())->cuenta_por_pagar)->toBe('23359501');

    $g = registrarGasto(domicilioDelVideo(['cuenta_por_pagar' => '23809501']));
    Gastos::aprobar($g, $this->aracely);
    expect(saldoPorPagar('23809501'))->toBe(7_000.0)->and(saldoPorPagar('2335'))->toBe(0.0);
    Gastos::pagar($g->fresh(), $this->aracely, null, 'transferencia', '11200599', now()->toDateString());
    expect(saldoPorPagar('23809501'))->toBe(0.0);

    expect(registrarGasto(domicilioDelVideo())->cuenta_por_pagar)->toBe('23809501');

    foreach (['2335', '11200599', null] as $mala) {
        Livewire::test(GastosDropi::class)->callAction('nuevo', domicilioDelVideo(['cuenta_por_pagar' => $mala]))
            ->assertHasActionErrors(['cuenta_por_pagar']);
    }
});

it('si la escogieron mal, «Reclasificar» pasa la deuda a la otra cuenta', function () {
    $this->actingAs($this->aracely);
    $g = registrarGasto(domicilioDelVideo());
    Gastos::aprobar($g, $this->aracely);

    Livewire::test(GastosDropi::class)->callTableAction('reclasificar', $g, ['cuenta_por_pagar' => '23809501'])
        ->assertHasNoTableActionErrors();

    expect(saldoPorPagar('23359501'))->toBe(0.0)
        ->and(saldoPorPagar('23809501'))->toBe(7_000.0)
        ->and($g->fresh()->motivo_destino)->toBe('Recibo sin factura');
});

/** Lo que se le debe a un tercero en la cuenta, según el libro. */
function deudaCon(int $terceroId, string $cuenta = '23359501'): float
{
    $q = MovimientoContable::where('cuenta_puc', $cuenta)->where('tercero_type', Contacto::class)->where('tercero_id', $terceroId);

    return round((float) (clone $q)->sum('haber') - (float) (clone $q)->sum('debe'), 2);
}

it('varias deudas en la misma cuenta: cada una con su tercero, y pagar una no toca las demás', function () {
    $this->actingAs($this->aracely);
    $papeleria = terceroDeGasto('800', 'Papelería Bogotá');
    $senor = terceroDeGasto('123', 'Juan Pérez');
    // Otra persona que se llama igual: son dos deudas, no una.
    $tocayo = terceroDeGasto('456', 'Juan Pérez');

    $gastos = [];
    foreach ([[$papeleria, 10_000], [$senor, 20_000], [$tocayo, 30_000], [$papeleria, 5_000]] as [$quien, $monto]) {
        $gastos[] = $g = registrarGasto(domicilioDelVideo(['metodo_pago' => 'transferencia', 'proveedor_id' => $quien, 'monto' => $monto]));
        Gastos::aprobar($g, $this->aracely);
    }
    expect([deudaCon($papeleria), deudaCon($senor), deudaCon($tocayo), saldoPorPagar()])->toBe([15_000.0, 20_000.0, 30_000.0, 65_000.0]);

    $arriba = fn () => collect(Livewire::test(GastosDropi::class)->instance()->resumen())->pluck('valor', 'label')->all();
    expect($arriba())->toMatchArray(['Se le debe a Papelería Bogotá · 800' => '$ 15.000', 'Se le debe a Juan Pérez · 123' => '$ 20.000',
        'Se le debe a Juan Pérez · 456' => '$ 30.000', 'Otros gastos por pagar' => '$ 0']);

    Livewire::test(GastosDropi::class)->callTableAction('pagar', $gastos[1], ['cuenta_banco' => '11200599',
        'fecha_pago' => now('America/Bogota')->toDateString()])->assertHasNoTableActionErrors();
    expect([deudaCon($papeleria), deudaCon($senor), deudaCon($tocayo)])->toBe([15_000.0, 0.0, 30_000.0])
        ->and($arriba())->not->toHaveKey('Se le debe a Juan Pérez · 123')
        ->and(MovimientoContable::whereNull('tercero_id')->count())->toBe(0);
});

it('si lo pagó otro, el gasto es con quien vendió y la deuda con quien lo pagó', function () {
    $this->actingAs($this->aracely);
    $g = registrarGasto(domicilioDelVideo());
    Gastos::aprobar($g, $this->aracely);

    expect(deudaCon($g->acreedor_id))->toBe(7_000.0)->and(deudaCon($g->proveedor_id))->toBe(0.0)
        ->and(MovimientoContable::where('origen_id', $g->id)->where('debe', '>', 0)->value('tercero_id'))->toBe($g->proveedor_id);
    // La próxima vez ya sale quien pagó.
    Livewire::test(GastosDropi::class)->mountAction('nuevo')->assertActionDataSet(['acreedor_id' => $g->acreedor_id, 'proveedor_id' => null]);
});

it('un gasto escrito a mano se queda en «Otros» hasta que «Reclasificar» le pone el tercero', function () {
    $this->actingAs($this->aracely);
    $g = Gastos::crear(['fecha' => now()->toDateString(), 'categoria' => 'envios', 'descripcion' => 'papelería', 'monto' => 9_000,
        'proveedor' => 'La señora tal CC 77', 'metodo_pago' => 'transferencia', 'tipo' => 'gasto', 'cuenta_por_pagar' => '23359501'], $this->aracely, LineaNegocio::Dropi);
    Gastos::aprobar($g, $this->aracely);
    expect(collect(Livewire::test(GastosDropi::class)->instance()->resumen())->firstWhere('label', 'Otros gastos por pagar')['valor'])->toBe('$ 9.000');

    $senora = terceroDeGasto('77', 'La Señora Tal');
    Livewire::test(GastosDropi::class)->callTableAction('reclasificar', $g, ['proveedor_id' => $senora])->assertHasNoTableActionErrors();
    expect(deudaCon($senora))->toBe(9_000.0)->and(saldoPorPagar())->toBe(9_000.0)->and($g->fresh()->proveedor)->toBe('La Señora Tal');
});

it('los gastos se imprimen: el listado con los filtros de la pantalla y cada uno en su hoja', function () {
    $this->actingAs($this->aracely);
    $viejo = registrarGasto(domicilioDelVideo(['descripcion' => 'domicilio viejo', 'fecha' => '2026-11-02']));
    $nuevo = registrarGasto(domicilioDelVideo(['descripcion' => 'domicilio nuevo', 'monto' => 12_500, 'fecha' => '2026-12-10']));

    // El filtro de fechas es el mismo de la tabla y el del PDF.
    $pantalla = Livewire::test(GastosDropi::class)->filterTable('fecha', ['desde' => '2026-12-01', 'hasta' => null])
        ->assertCanSeeTableRecords([$nuevo])->assertCanNotSeeTableRecords([$viejo]);
    $pantalla->callAction('imprimir')->assertFileDownloaded('gastos-dropi-'.now('America/Bogota')->format('Y-m-d').'.pdf');
    $hoja = view('dropi.pdf.gastos', ['gastos' => $pantalla->instance()->getFilteredSortedTableQuery()->get(), 'filtros' => ['Desde 01/12/2026']])->render();
    expect($hoja)->toContain('domicilio nuevo', '$ 12.500', 'Desde 01/12/2026', '1 gasto')->not->toContain('domicilio viejo');

    Livewire::test(GastosDropi::class)->filterTable('estado', 'rechazado')->callAction('imprimir')->assertNotified('No hay gastos con ese filtro');

    // Con una foto y un PDF de soporte: la foto va en la hoja y el PDF se avisa.
    Storage::disk('local')->put('soportes-gastos/foto.jpg', UploadedFile::fake()->image('foto.jpg', 1600, 900)->getContent());
    Storage::disk('local')->put('soportes-gastos/recibo.pdf', '%PDF-1.4');
    $nuevo->update(['adjuntos' => ['soportes-gastos/foto.jpg', 'soportes-gastos/recibo.pdf', 'soportes-gastos/borrada.png']]);
    $ruta = route('dropi.gasto.pdf', $nuevo, false);
    $this->get($ruta)->assertOk()->assertHeader('content-type', 'application/pdf');
    Livewire::test(GastosDropi::class)->assertTableActionHasUrl('imprimirGasto', $ruta, $nuevo);

    // Un gasto de Great Baby no se abre por aquí, ni entra quien no ve la pantalla.
    $ajeno = Gastos::crear(['fecha' => now()->toDateString(), 'categoria' => 'envios', 'descripcion' => 'x', 'monto' => 1_000,
        'metodo_pago' => 'transferencia', 'tipo' => 'gasto'], $this->aracely, LineaNegocio::GreatBaby);
    $this->get(route('dropi.gasto.pdf', $ajeno, false))->assertForbidden();
    $this->actingAs(User::factory()->create())->get($ruta)->assertForbidden();
});
