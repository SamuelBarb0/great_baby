<?php

/**
 * Cierre contable por periodo (Lahida, reunión del 30-nov-2026): un clic que
 * lleva a cero ingresos, costos y gastos y deja la utilidad o la pérdida, con
 * una revisión previa en rojo (no deja cerrar) y amarillo (hay que aceptarlo).
 */

use App\Auth\Permisos;
use App\Models\User;
use App\Modules\Cartera\Models\MovimientoContable;
use App\Modules\Contabilidad\Actions\CerrarPeriodo;
use App\Modules\Contabilidad\Enums\DestinoFiscal;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Contabilidad\Models\CierreContable;
use App\Modules\Contabilidad\Models\PlanCuenta;
use App\Modules\Contabilidad\Support\EstadosFinancieros;
use App\Modules\Contabilidad\Support\FiltroEjes;
use App\Modules\Dropi\Actions\SincronizarPedidosDropi;
use App\Modules\Dropi\DTOs\ItemDropiDTO;
use App\Modules\Dropi\DTOs\PedidoDropiDTO;
use App\Modules\Dropi\Filament\Pages\CierreContableDropi;
use App\Modules\Dropi\Models\DropiPedido;
use App\Support\PasoNoPermitido;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Illuminate\Support\Facades\Queue::fake();
    foreach ([
        ['41350104', 'Juguetería', true], ['4135', 'Comercio', false], ['51350501', 'Servicios', true],
        ['61350504', 'Costo juguetería', true], ['11100501', 'Billetera Dropi', true], ['143504', 'Inventario', true],
        ['360505', 'Utilidad del ejercicio', true], ['361005', 'Pérdida del ejercicio', true],
    ] as [$codigo, $nombre, $hoja]) {
        PlanCuenta::create(['codigo' => $codigo, 'nombre' => $nombre, 'clase' => $codigo[0], 'nivel' => 4,
            'naturaleza' => in_array($codigo[0], ['1', '5', '6'], true) ? 'debito' : 'credito',
            'permite_movimiento' => $hoja, 'activa' => true]);
    }
    $this->user = User::factory()->create();
});

/** Un asiento cuadrado en el libro: [[cuenta, debe, haber], ...]. */
function ccAsiento(string $fecha, array $lineas, LineaNegocio $linea = LineaNegocio::Dropi, string $origen = 'App\\Prueba', int $id = 1): void
{
    MovimientoContable::registrarAsientoAtomico(array_map(fn ($l) => [
        'fecha' => $fecha, 'cuenta_puc' => $l[0], 'debe' => $l[1], 'haber' => $l[2], 'descripcion' => 'prueba',
        'origen_type' => $origen, 'origen_id' => $id, 'linea_negocio' => $linea, 'destino_fiscal' => DestinoFiscal::Interno,
    ], $lineas));
}

/** Noviembre de Dropi: vende 1.000.000, le cuesta 600.000 y gasta 100.000 → utilidad 300.000. */
function ccNoviembre(): void
{
    ccAsiento('2026-11-10', [['11100501', 1000000, 0], ['41350104', 0, 1000000]], id: 1);
    ccAsiento('2026-11-12', [['61350504', 600000, 0], ['143504', 0, 600000]], id: 2);
    ccAsiento('2026-11-20', [['51350501', 100000, 0], ['11100501', 0, 100000]], id: 3);
    // Lo de Great Baby y lo de diciembre no entran al cierre de noviembre de Dropi.
    ccAsiento('2026-11-15', [['11100501', 500000, 0], ['41350104', 0, 500000]], LineaNegocio::GreatBaby, id: 4);
    ccAsiento('2026-12-01', [['11100501', 70000, 0], ['41350104', 0, 70000]], id: 5);
}

it('arma el periodo por mes, semestre y año', function () {
    expect(CerrarPeriodo::periodo('mes', '2026-11'))->toBe(['mes', '2026-11-01', '2026-11-30'])
        ->and(CerrarPeriodo::periodo('mes', '2026-02'))->toBe(['mes', '2026-02-01', '2026-02-28'])
        ->and(CerrarPeriodo::periodo('semestre', '2026-S2'))->toBe(['semestre', '2026-07-01', '2026-12-31'])
        ->and(CerrarPeriodo::periodo('semestre', '2026-S1'))->toBe(['semestre', '2026-01-01', '2026-06-30'])
        ->and(CerrarPeriodo::periodo('anio', '2026'))->toBe(['anio', '2026-01-01', '2026-12-31'])
        ->and(CierreContable::nombrePeriodo('mes', '2026-11-01', '2026-11-30'))->toBe('Noviembre 2026');
});

it('cierra el mes: ingresos, costos y gastos a cero y la utilidad a 360505', function () {
    ccNoviembre();
    $r = CerrarPeriodo::revisar(LineaNegocio::Dropi, '2026-11-01', '2026-11-30');
    expect($r['bloqueos'])->toBe([])->and($r['avisos'])->toBe([])
        ->and($r['ingresos'])->toBe(1000000.0)->and($r['costos'])->toBe(600000.0)
        ->and($r['gastos'])->toBe(100000.0)->and($r['resultado'])->toBe(300000.0)
        ->and($r['cuentas'])->toHaveCount(3);

    $c = CerrarPeriodo::cerrar(LineaNegocio::Dropi, 'mes', '2026-11-01', '2026-11-30', $this->user);

    $lineas = MovimientoContable::where('origen_type', CierreContable::class)->where('origen_id', $c->id)->get();
    expect($lineas)->toHaveCount(4)
        ->and((float) $lineas->firstWhere('cuenta_puc', '41350104')->debe)->toBe(1000000.0)
        ->and((float) $lineas->firstWhere('cuenta_puc', '61350504')->haber)->toBe(600000.0)
        ->and((float) $lineas->firstWhere('cuenta_puc', '51350501')->haber)->toBe(100000.0)
        ->and((float) $lineas->firstWhere('cuenta_puc', '360505')->haber)->toBe(300000.0)
        ->and($lineas->every(fn ($l) => $l->fecha->toDateString() === '2026-11-30'
            && $l->destino_fiscal === DestinoFiscal::Interno && $l->linea_negocio === LineaNegocio::Dropi))->toBeTrue()
        ->and((float) $c->resultado)->toBe(300000.0);

    $ejes = FiltroEjes::de('dropi', 'todas');
    // El balance (con el cierre) ve las cuentas de resultado en cero y la utilidad en el patrimonio…
    $conCierre = EstadosFinancieros::saldosPorCuenta('2026-11-01', '2026-11-30', false, $ejes);
    expect(EstadosFinancieros::agruparClase($conCierre, '4', 'credito')['total'])->toBe(0.0)
        ->and(EstadosFinancieros::agruparClase($conCierre, '3', 'credito')['total'])->toBe(300000.0);
    // …y el estado de resultados sigue mostrando lo que se vendió y gastó.
    $sinCierre = EstadosFinancieros::saldosPorCuenta('2026-11-01', '2026-11-30', false, $ejes, sinCierres: true);
    expect(EstadosFinancieros::agruparClase($sinCierre, '4', 'credito')['total'])->toBe(1000000.0);
    expect(app(App\Modules\Dropi\Services\ContabilidadDropi::class)->delMes('2026-11'))->toHaveKey('periodo');

    // Otra vez el mismo mes: no deja.
    expect(CerrarPeriodo::revisar(LineaNegocio::Dropi, '2026-11-01', '2026-11-30')['bloqueos'][0])->toContain('Ya está cerrado Noviembre 2026');
    expect(fn () => CerrarPeriodo::cerrar(LineaNegocio::Dropi, 'mes', '2026-11-01', '2026-11-30', $this->user))->toThrow(PasoNoPermitido::class);

    // Anulado, el periodo se abre y se puede cerrar de nuevo.
    CerrarPeriodo::anular($c, $this->user, 'Faltaba una factura de noviembre');
    expect(MovimientoContable::where('origen_type', CierreContable::class)->where('origen_id', $c->id)->count())->toBe(0);
    $otro = CerrarPeriodo::cerrar(LineaNegocio::Dropi, 'mes', '2026-11-01', '2026-11-30', $this->user);
    expect((float) $otro->resultado)->toBe(300000.0);
});

it('con pérdida, la diferencia va al débito de 361005', function () {
    ccAsiento('2026-11-10', [['11100501', 100000, 0], ['41350104', 0, 100000]]);
    ccAsiento('2026-11-12', [['61350504', 250000, 0], ['143504', 0, 250000]], id: 2);

    $c = CerrarPeriodo::cerrar(LineaNegocio::Dropi, 'mes', '2026-11-01', '2026-11-30', $this->user);

    $perdida = MovimientoContable::where('origen_type', CierreContable::class)->where('cuenta_puc', '361005')->sole();
    expect((float) $perdida->debe)->toBe(150000.0)->and((float) $c->resultado)->toBe(-150000.0);
});

it('no deja cerrar con saldos en cuentas de grupo o fuera del plan, ni sin nada que cerrar', function () {
    expect(CerrarPeriodo::revisar(LineaNegocio::Dropi, '2026-11-01', '2026-11-30')['bloqueos'][0])->toContain('no hay nada que cerrar');

    ccAsiento('2026-11-10', [['11100501', 1000, 0], ['4135', 0, 1000]]);
    ccAsiento('2026-11-11', [['11100501', 500, 0], ['49999999', 0, 500]], id: 2);
    $b = CerrarPeriodo::revisar(LineaNegocio::Dropi, '2026-11-01', '2026-11-30')['bloqueos'];

    expect(implode(' ', $b))->toContain('4135 es de grupo')->toContain('49999999 no está en el plan');
    expect(fn () => CerrarPeriodo::cerrar(LineaNegocio::Dropi, 'mes', '2026-11-01', '2026-11-30', $this->user, true))->toThrow(PasoNoPermitido::class);
});

it('avisa el costo de ventas sin su factura y sólo cierra si alguien lo acepta', function () {
    app(SincronizarPedidosDropi::class)->importarPedidos([new PedidoDropiDTO(
        guia: 'GCC-1', dropiOrdenId: 'O-GCC-1', transportadora: 'X', tienda: 'T', vendedorNombre: 'V',
        vendedorIdentificacion: null, clienteNombre: 'Ana', clienteDoc: null, clienteTelefono: null,
        clienteDireccion: null, clienteCiudad: null, clienteDepto: null, estadoDropi: 'sin_estado',
        montoEsperadoProveedor: 90000, montoClienteFinal: null, gananciaVendedor: null, fleteTransportadora: null,
        items: [new ItemDropiDTO('DP-1', 1, 30000, 'Producto', null)], creadoAt: CarbonImmutable::now(),
    )]);
    $pedido = DropiPedido::where('guia', 'GCC-1')->sole();
    ccAsiento('2026-11-21', [['61350504', 18000, 0], ['143504', 0, 18000]], origen: DropiPedido::class, id: $pedido->id);

    $r = CerrarPeriodo::revisar(LineaNegocio::Dropi, '2026-11-01', '2026-11-30');
    expect($r['bloqueos'])->toBe([])
        ->and($r['avisos'][0])->toContain('1 pedidos tienen costo causado por $18.000 y no tienen factura');

    expect(fn () => CerrarPeriodo::cerrar(LineaNegocio::Dropi, 'mes', '2026-11-01', '2026-11-30', $this->user))
        ->toThrow(PasoNoPermitido::class, 'avisos sin revisar');
    $c = CerrarPeriodo::cerrar(LineaNegocio::Dropi, 'mes', '2026-11-01', '2026-11-30', $this->user, avisosRevisados: true);
    expect($c->avisos)->toHaveCount(1);
});

it('avisa lo que entró a un mes ya cerrado', function () {
    ccNoviembre();
    CerrarPeriodo::cerrar(LineaNegocio::Dropi, 'mes', '2026-11-01', '2026-11-30', $this->user);
    $this->travel(2)->minutes();
    // Una venta de noviembre que llegó después del cierre.
    ccAsiento('2026-11-28', [['11100501', 40000, 0], ['41350104', 0, 40000]], id: 9);

    $r = CerrarPeriodo::revisar(LineaNegocio::Dropi, '2026-12-01', '2026-12-31');
    expect(implode(' ', $r['avisos']))->toContain('Después del cierre de Noviembre 2026 entraron 1 movimientos');
});

it('en el panel de Dropi: se escoge el mes, se revisa y se cierra', function () {
    ccNoviembre();
    $this->seed(Database\Seeders\PermisosSeeder::class);
    $rol = Role::firstOrCreate(['name' => 'Contador', 'guard_name' => 'web']);
    $rol->syncPermissions(collect(Permisos::MATRIZ)->filter(fn ($roles) => in_array('Contador', $roles, true))
        ->keys()->flatMap(fn ($s) => Permisos::permisosDe($s))->all());
    $this->user->assignRole($rol);
    $this->actingAs($this->user);
    Filament::setCurrentPanel('admin');

    $t = Livewire::test(CierreContableDropi::class)
        ->callAction('revisarCierre', data: ['tipo' => 'mes', 'periodo' => '2026-11'])
        ->assertMountedActionModalSee(['Noviembre 2026', 'Utilidad', '$300.000', 'Todo cuadra']);
    $t->callMountedAction()->assertHasNoActionErrors();

    $c = CierreContable::sole();
    expect($c->hasta->toDateString())->toBe('2026-11-30')->and((float) $c->resultado)->toBe(300000.0);
    Livewire::test(CierreContableDropi::class)->assertCanSeeTableRecords([$c])
        ->callTableAction('anular', $c, data: ['motivo' => 'Se cerró antes de tiempo'])->assertHasNoTableActionErrors();
    expect($c->refresh()->anulado_at)->not->toBeNull();
});
