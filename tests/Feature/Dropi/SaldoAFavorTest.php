<?php

/**
 * Saldo a favor en ventas directas (bodega, 17-dic-2026): una clienta pagó la
 * factura y en la misma transferencia el flete de un pedido pendiente.
 */

use App\Models\Contacto;
use App\Models\User;
use App\Modules\Cartera\Enums\EstadoFactura;
use App\Modules\Cartera\Models\FacturaVenta;
use App\Modules\Cartera\Models\MovimientoContable;
use App\Modules\Cartera\Models\PagoVenta;
use App\Modules\Contabilidad\Enums\DestinoFiscal;
use App\Modules\Dropi\Actions\SaldoAFavor;
use App\Modules\Dropi\Actions\VentasDirectas;
use App\Modules\Dropi\Filament\Pages\PagosRecibidosDropi;
use App\Modules\Dropi\Filament\Pages\VentasDirectasDropi;
use App\Modules\Dropi\Filament\Pages\VerFacturaDropi;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\VentaDirecta;
use App\Modules\Tesoreria\Services\FlujoDeCaja;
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
    $this->cliente = Contacto::create(['numero_documento' => '91234567', 'nombre_completo' => 'Doña Marta', 'es_cliente' => true]);
    $this->producto = Producto::create(['referencia' => 'CUBO-1', 'nombre' => 'Cubo sensorial', 'activo' => true, 'desglose_stock' => false]);
    $bodega = InventarioUbicacion::create(['codigo' => 'BOD-VD', 'nombre' => 'Bodega venta', 'activa' => true, 'categoria' => 'venta']);
    InventarioMovimiento::create(['producto_id' => $this->producto->id, 'ubicacion_id' => $bodega->id, 'tipo' => 'entrada_compra', 'cantidad' => 100, 'costo_unit' => 8000]);
    $this->hoy = now()->toDateString();
});

function ventaSaf(float $precio, ?Contacto $cliente = null, DestinoFiscal $destino = DestinoFiscal::Interno): VentaDirecta
{
    $v = VentasDirectas::crearPedido([
        'contacto_id' => ($cliente ?? test()->cliente)->id, 'destino_fiscal' => $destino->value, 'motivo_destino' => 'No se declara',
        'items' => [['producto_id' => test()->producto->id, 'cantidad' => 1, 'precio_unit' => $precio]],
    ], test()->user);

    return VentasDirectas::facturar($v, test()->user);
}

function facturaSaf(float $precio, ?Contacto $cliente = null, DestinoFiscal $destino = DestinoFiscal::Interno): FacturaVenta
{
    return FacturaVenta::findOrFail(ventaSaf($precio, $cliente, $destino)->factura_venta_id);
}

/** Debe − haber de una cuenta en los asientos de los pagos, en un libro o en los dos. */
function cuentaSaf(string $cuenta, ?string $destino = null): float
{
    return round((float) MovimientoContable::where('origen_type', PagoVenta::class)->where('cuenta_puc', $cuenta)
        ->when($destino, fn ($q) => $q->where('destino_fiscal', $destino))->selectRaw('COALESCE(SUM(debe - haber), 0) s')->value('s'), 2);
}

/** Cada libro por su cuenta tiene que dar cero. */
function cuadranSaf(): void
{
    foreach (MovimientoContable::where('origen_type', PagoVenta::class)->selectRaw('destino_fiscal d, SUM(debe - haber) s')->groupBy('destino_fiscal')->toBase()->get() as $l) {
        expect(round((float) $l->s, 2))->toBe(0.0);
    }
}

it('el caso de la clienta: paga de más, queda a favor y paga con eso parte de la otra factura', function (DestinoFiscal $destino) {
    [$banco, $cxc] = [(string) setting('contable.cta_bancos_default'), (string) setting('contable.cta_cxc_default')];
    $a = facturaSaf(100_000, destino: $destino);

    // Sin marcar la casilla no se registra nada.
    Livewire::withQueryParams(['factura' => $a->id])->test(VerFacturaDropi::class)
        ->callAction('registrarPago', ['monto' => 115_000, 'fecha' => $this->hoy, 'medio' => 'transferencia'])
        ->assertHasActionErrors(['dejar_favor']);
    expect(PagoVenta::count())->toBe(0);

    Livewire::withQueryParams(['factura' => $a->id])->test(VerFacturaDropi::class)
        ->callAction('registrarPago', ['monto' => 115_000, 'dejar_favor' => true, 'fecha' => $this->hoy, 'medio' => 'transferencia', 'referencia' => 'TRF-1'])
        ->assertHasNoActionErrors()->assertSee('quedaron a favor del cliente');
    $p = PagoVenta::sole();
    expect([(float) $p->monto_recibido, (float) $p->monto_aplicado, (float) $p->diferencia])->toBe([115_000.0, 100_000.0, -15_000.0])
        ->and($a->refresh()->estado)->toBe(EstadoFactura::Pagada)
        ->and(SaldoAFavor::de($this->cliente->id))->toBe(15_000.0)
        ->and(cuentaSaf($banco))->toBe(115_000.0)->and(cuentaSaf('28050501'))->toBe(-15_000.0);
    cuadranSaf();

    // La otra factura, desde la tabla de ventas directas: 15.000 a favor y 35.000 en efectivo.
    $v = ventaSaf(50_000, destino: $destino);
    Livewire::test(VentasDirectasDropi::class)->mountTableAction('registrarPago', $v)
        ->assertMountedActionModalSee('Usar su saldo a favor: $15.000')
        ->setTableActionData(['usar_favor' => true])->assertTableActionDataSet(['monto' => 35_000.0])
        ->setTableActionData(['medio' => 'transferencia'])->callMountedTableAction()->assertHasNoTableActionErrors();
    $uso = PagoVenta::where('medio_pago', PagoVenta::SALDO_FAVOR)->sole();
    expect([(float) $uso->monto_recibido, (float) $uso->monto_aplicado])->toBe([0.0, 15_000.0])
        ->and(FacturaVenta::find($v->factura_venta_id)->estado)->toBe(EstadoFactura::Pagada)
        ->and(SaldoAFavor::de($this->cliente->id))->toBe(0.0)
        // Entraron 150.000 de verdad: ni un peso más en el banco ni en el flujo de caja.
        ->and(cuentaSaf($banco))->toBe(150_000.0)->and(cuentaSaf('28050501'))->toBe(0.0)->and(cuentaSaf($cxc))->toBe(-150_000.0)
        ->and((new FlujoDeCaja)->realesDelPeriodo(now()->startOfDay(), now()->endOfDay())['recaudo_cartera'])->toBe(150_000.0);
    cuadranSaf();
    if ($destino === DestinoFiscal::Siigo) {
        // El libro fiscal es lo que viaja a SIIGO: las dos facturas cobradas y ningún anticipo.
        expect(cuentaSaf($cxc, 'siigo'))->toBe(-150_000.0)->and(cuentaSaf('28050501', 'siigo'))->toBe(0.0);
    }

    Livewire::withQueryParams(['factura' => $v->factura_venta_id])->test(VerFacturaDropi::class)->assertSee('Saldo a favor')->assertDontSee('fueron descuento');
    Livewire::test(PagosRecibidosDropi::class)->assertSee('Saldo a favor')->assertTableColumnStateSet('a_favor', 15_000.0, $p)->assertTableColumnStateSet('diferencia', null, $uso);
})->with([DestinoFiscal::Interno, DestinoFiscal::Siigo]);

it('si el saldo alcanza paga toda la factura sin registrar otro pago, y sobra el resto', function () {
    VentasDirectas::registrarPago(facturaSaf(100_000)->id, 180_000, $this->hoy, 'efectivo', null, $this->user, null, true);
    $b = facturaSaf(30_000);

    Livewire::withQueryParams(['factura' => $b->id])->test(VerFacturaDropi::class)
        ->callAction('registrarPago', ['usar_favor' => true, 'monto' => 0, 'fecha' => $this->hoy, 'medio' => 'transferencia'])->assertHasNoActionErrors();
    expect((float) $b->refresh()->saldo)->toBe(0.0)->and($b->pagos()->count())->toBe(1)->and(SaldoAFavor::de($this->cliente->id))->toBe(50_000.0);
    cuadranSaf();
});

it('no deja usar lo que no hay, ni el de otra persona, ni a nombre de Consumidor Final', function () {
    $otra = Contacto::create(['numero_documento' => '55', 'nombre_completo' => 'Otra', 'es_cliente' => true]);
    $final = Contacto::create(['numero_documento' => '222222222222', 'nombre_completo' => 'Consumidor Final', 'es_cliente' => true]);
    VentasDirectas::registrarPago(facturaSaf(100_000)->id, 120_000, $this->hoy, 'efectivo', null, $this->user, null, true);
    $ajena = facturaSaf(50_000, $otra);
    $delFinal = facturaSaf(50_000, $final);
    $n = PagoVenta::count();

    expect(fn () => SaldoAFavor::usar($ajena->id, $this->hoy, $this->user))->toThrow(PasoNoPermitido::class, 'ya no tiene saldo')
        ->and(fn () => VentasDirectas::registrarPago($delFinal->id, 60_000, $this->hoy, 'efectivo', null, $this->user, null, true))->toThrow(PasoNoPermitido::class, 'varios clientes')
        ->and(fn () => VentasDirectas::registrarPago($ajena->id, 60_000, $this->hoy, 'efectivo', null, $this->user))->toThrow(PasoNoPermitido::class, 'baje el monto')
        ->and(PagoVenta::count())->toBe($n);

    // Si el resto no se puede registrar, el saldo tampoco se gasta.
    $mia = facturaSaf(50_000);
    expect(fn () => VentasDirectas::cobrar($mia->id, 90_000, true, false, $this->hoy, 'efectivo', null, $this->user))->toThrow(PasoNoPermitido::class)
        ->and(SaldoAFavor::de($this->cliente->id))->toBe(20_000.0)->and((float) $mia->refresh()->saldo)->toBe(50_000.0);
});

it('no se borra el pago que dejó el saldo si ya se usó; al anular la factura el saldo vuelve', function () {
    $pago = VentasDirectas::registrarPago(facturaSaf(100_000)->id, 120_000, $this->hoy, 'efectivo', null, $this->user, null, true);
    $v = ventaSaf(50_000);
    SaldoAFavor::usar($v->factura_venta_id, $this->hoy, $this->user);

    expect(fn () => $pago->delete())->toThrow(PasoNoPermitido::class, 'ya se usó')->and(PagoVenta::find($pago->id))->not->toBeNull();

    VentasDirectas::anularFactura($v, 'La clienta canceló el pedido', $this->user);
    expect(SaldoAFavor::de($this->cliente->id))->toBe(20_000.0)->and(cuentaSaf('28050501'))->toBe(-20_000.0);
    cuadranSaf();

    $pago->fresh()->delete();
    expect(SaldoAFavor::de($this->cliente->id))->toBe(0.0)->and(cuentaSaf('28050501'))->toBe(0.0);
});

it('desde /app/pagos no se puede escribir «saldo a favor» como medio', function () {
    $f = facturaSaf(50_000);
    $this->post('/app/pagos', ['factura_id' => $f->id, 'fecha' => $this->hoy, 'monto_recibido' => 50_000, 'monto_aplicado' => 50_000, 'medio_pago' => PagoVenta::SALDO_FAVOR])
        ->assertSessionHasErrors('medio_pago');
    expect(PagoVenta::count())->toBe(0);
});
