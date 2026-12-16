<?php

/**
 * Un solo pago para varias facturas de venta directa, con descuento sobre el
 * total (bodega, 14 y 16-dic-2026).
 */

use App\Models\Contacto;
use App\Models\User;
use App\Modules\Cartera\Enums\EstadoFactura;
use App\Modules\Cartera\Models\FacturaVenta;
use App\Modules\Cartera\Models\MovimientoContable;
use App\Modules\Cartera\Models\PagoVenta;
use App\Modules\Contabilidad\Enums\DestinoFiscal;
use App\Modules\Dropi\Actions\PagarVariasFacturas;
use App\Modules\Dropi\Actions\VentasDirectas;
use App\Modules\Dropi\Filament\Pages\VentasDirectasDropi;
use App\Modules\Dropi\Filament\Pages\VerFacturaDropi;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Support\PasoNoPermitido;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Illuminate\Support\Facades\Queue::fake();
    $this->seed(Database\Seeders\PermisosSeeder::class);
    $this->user = User::factory()->create();
    $this->user->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $this->actingAs($this->user);
    Filament::setCurrentPanel('admin');
    $this->cliente = Contacto::create(['numero_documento' => '91234567', 'nombre_completo' => 'Don Jorge', 'es_cliente' => true]);
    $this->producto = Producto::create(['referencia' => 'CUBO-1', 'nombre' => 'Cubo sensorial', 'activo' => true, 'desglose_stock' => false]);
    $bodega = InventarioUbicacion::create(['codigo' => 'BOD-VD', 'nombre' => 'Bodega venta', 'activa' => true, 'categoria' => 'venta']);
    InventarioMovimiento::create(['producto_id' => $this->producto->id, 'ubicacion_id' => $bodega->id, 'tipo' => 'entrada_compra', 'cantidad' => 100, 'costo_unit' => 8000]);
});

function facturaVd(float $precio, ?Contacto $cliente = null): FacturaVenta
{
    $v = VentasDirectas::crearPedido([
        'contacto_id' => ($cliente ?? test()->cliente)->id, 'destino_fiscal' => DestinoFiscal::Interno->value, 'motivo_destino' => 'No se declara',
        'items' => [['producto_id' => test()->producto->id, 'cantidad' => 1, 'precio_unit' => $precio]],
    ], test()->user);

    return FacturaVenta::findOrFail(VentasDirectas::facturar($v, test()->user)->factura_venta_id);
}

/** Debe − haber por cuenta del asiento de un pago; '' es el total, que tiene que dar cero. */
function asientoDe(PagoVenta $p): array
{
    $l = MovimientoContable::where('origen_type', PagoVenta::class)->where('origen_id', $p->id)->get();

    return ['' => round($l->sum('debe') - $l->sum('haber'), 2)]
        + $l->groupBy(fn ($m) => $m->cuenta_puc.'|'.$m->destino_fiscal->value)->map(fn ($g) => round($g->sum('debe') - $g->sum('haber'), 2))->all();
}

it('un pago con 10 % salda las dos facturas: cada una guarda su parte y el asiento cuadra', function () {
    [$a, $b] = [facturaVd(300_000), facturaVd(200_000)];

    Livewire::test(VentasDirectasDropi::class)->callAction('pagarVarias', [
        'contacto_id' => $this->cliente->id, 'facturas' => [$a->id, $b->id], 'debe' => 500_000,
        'tipo_descuento' => 'porcentaje', 'porcentaje' => 10, 'fecha' => now('America/Bogota')->format('Y-m-d 18:30:00'), 'medio' => 'transferencia', 'referencia' => 'TRF-9',
    ])->assertHasNoActionErrors()->assertNotified('2 facturas pagadas');

    $pagos = PagoVenta::orderBy('id')->get();
    expect($pagos->map(fn ($p) => [(float) $p->monto_recibido, (float) $p->diferencia, (float) $p->monto_aplicado])->all())
        ->toBe([[270_000.0, 30_000.0, 300_000.0], [180_000.0, 20_000.0, 200_000.0]])
        ->and($pagos->pluck('lote')->unique()->all())->toBe(['PJ-'.str_pad((string) $pagos[0]->id, 6, '0', STR_PAD_LEFT)])
        ->and($pagos[0]->notas)->toContain($a->numero, $b->numero, '$50.000', '(10 %)')
        ->and($pagos->pluck('referencia')->unique()->all())->toBe(['TRF-9']);
    foreach ([$a, $b] as $f) {
        expect((float) $f->refresh()->saldo)->toBe(0.0)->and($f->estado)->toBe(EstadoFactura::Pagada);
    }
    expect(asientoDe($pagos[0]))->toBe(['' => 0.0, setting('contable.cta_bancos_default').'|interno' => 270_000.0,
        setting('contable.cta_cxc_default').'|interno' => -300_000.0, '53053501|interno' => 30_000.0]);

    Livewire::withQueryParams(['factura' => $a->id])->test(VerFacturaDropi::class)->assertSee('fueron descuento')->assertSee($pagos[0]->lote);
});

it('sin descuento y con abonos anteriores cobra lo que falta; en pesos reparte sin perder un centavo', function () {
    [$a, $b, $c] = [facturaVd(100_000), facturaVd(33_333), facturaVd(50_000)];
    VentasDirectas::registrarPago($a->id, 40_000, now()->toDateString(), 'efectivo', null, $this->user);

    $pagos = PagarVariasFacturas::run([$a->id, $b->id], 93_333, 'pesos', 10_000, now('America/Bogota')->toDateString(), 'efectivo', null, $this->user);
    expect((float) $pagos->sum('diferencia'))->toBe(10_000.0)->and((float) $pagos->sum('monto_recibido'))->toBe(83_333.0)
        ->and((float) $a->refresh()->saldo)->toBe(0.0)->and((float) $c->refresh()->saldo)->toBe(50_000.0);

    $solo = PagarVariasFacturas::run([$c->id], 50_000, 'ninguno', 0, now('America/Bogota')->toDateString(), 'efectivo', null, $this->user)->sole();
    expect($solo->lote)->toBeNull()->and($solo->clasificacion_diferencia)->toBeNull()->and((float) $c->refresh()->saldo)->toBe(0.0);

    $partes = PagarVariasFacturas::repartir([1 => 10.0, 2 => 10.0, 3 => 10.0], 10.0);
    expect(round(array_sum($partes), 2))->toBe(10.0);
});

it('no registra nada si algo no cuadra', function () {
    [$a, $b] = [facturaVd(100_000), facturaVd(50_000)];
    $ajena = facturaVd(50_000, Contacto::create(['numero_documento' => '55', 'nombre_completo' => 'Otra', 'es_cliente' => true]));
    $pagar = fn (array $ids, float $debe, string $tipo = 'ninguno', float $valor = 0, ?string $fecha = null) => fn () => PagarVariasFacturas::run($ids, $debe, $tipo, $valor,
        $fecha ?? now('America/Bogota')->toDateString(), 'efectivo', null, $this->user);

    expect($pagar([$a->id, $ajena->id], 150_000))->toThrow(PasoNoPermitido::class, 'mismo cliente')
        ->and($pagar([$a->id, $b->id], 160_000))->toThrow(PasoNoPermitido::class, 'cambió')
        ->and($pagar([$a->id, $b->id], 150_000, 'pesos', 150_000))->toThrow(PasoNoPermitido::class, 'menor')
        ->and($pagar([$a->id, $b->id], 150_000, 'porcentaje', 100))->toThrow(PasoNoPermitido::class)
        ->and($pagar([$a->id, $b->id], 150_000, 'pesos', -5))->toThrow(PasoNoPermitido::class)
        ->and($pagar([], 0))->toThrow(PasoNoPermitido::class, 'Marque')
        ->and($pagar([$a->id], 100_000, 'ninguno', 0, now('America/Bogota')->addDay()->toDateString()))->toThrow(PasoNoPermitido::class, 'futura')
        ->and(PagoVenta::count())->toBe(0);

    $pagar([$a->id], 100_000)();
    expect($pagar([$a->id, $b->id], 150_000))->toThrow(PasoNoPermitido::class, 'ya se pagó')->and(PagoVenta::count())->toBe(1);
});

it('en una factura declarada o repartida el descuento también cuadra en cada libro', function () {
    $siigo = facturaVd(100_000);
    $siigo->forceFill(['destino_fiscal' => DestinoFiscal::Siigo])->saveQuietly();
    $reparto = facturaVd(100_000);
    $reparto->forceFill(['destino_fiscal' => DestinoFiscal::Reparto, 'monto_fiscal' => 95_000])->saveQuietly();

    [$p1, $p2] = PagarVariasFacturas::run([$siigo->id, $reparto->id], 200_000, 'porcentaje', 10, now('America/Bogota')->toDateString(), 'transferencia', null, $this->user)->all();
    [$banco, $cxc] = [setting('contable.cta_bancos_default'), setting('contable.cta_cxc_default')];
    expect(asientoDe($p1))->toEqual(['' => 0.0, "{$banco}|siigo" => 90_000.0, "{$cxc}|siigo" => -100_000.0, '53053501|siigo' => 10_000.0])
        // De los 10.000, los 5.000 internos se perdonan primero.
        ->and(asientoDe($p2))->toEqual(['' => 0.0, "{$banco}|siigo" => 90_000.0, "{$cxc}|siigo" => -95_000.0,
            "{$cxc}|interno" => -5_000.0, '53053501|siigo' => 5_000.0, '53053501|interno' => 5_000.0]);

    // El recibo con descuento no se manda a SIIGO como si hubiera entrado todo.
    $siigo->forceFill(['siigo_id' => 'x-1'])->saveQuietly();
    expect(fn () => app(\App\Modules\Siigo\Services\SiigoEmisionService::class)->emitirVoucher($p1->fresh()))->toThrow(\App\Modules\Siigo\Exceptions\PagoConDescuento::class);
});
