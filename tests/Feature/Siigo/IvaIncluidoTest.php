<?php

/**
 * «Los productos ya incluyen el IVA» (la señora Lahida, 18-dic-2026).
 *
 * El total es lo que paga el cliente y no se corre ni un centavo: de ahí salen
 * la base y el IVA, en la factura, en el asiento y en lo que recibe SIIGO.
 */

use App\Models\Contacto;
use App\Models\User;
use App\Modules\Cartera\Enums\EstadoFactura;
use App\Modules\Cartera\Models\FacturaVenta;
use App\Modules\Cartera\Models\MovimientoContable;
use App\Modules\Cartera\Models\NotaCredito;
use App\Modules\Cartera\Support\IvaIncluido;
use App\Modules\Catalogo\Models\Impuesto;
use App\Modules\Contabilidad\Enums\DestinoFiscal;
use App\Modules\Dropi\Actions\CrearProductoSoloErp;
use App\Modules\Dropi\Actions\VentasDirectas;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\VentaDirecta;
use App\Modules\Siigo\Models\SiigoConfig;
use App\Modules\Siigo\Services\SiigoEmisionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Illuminate\Support\Facades\Queue::fake();
    $this->seed(Database\Seeders\PermisosSeeder::class);
    $this->user = User::factory()->create();
    $this->user->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $this->actingAs($this->user);
    $this->iva = Impuesto::updateOrCreate(['codigo' => 'IVA-19'], ['nombre' => 'IVA 19%', 'tipo' => 'iva', 'porcentaje' => 19, 'activo' => true]);
    $this->iva->forceFill(['siigo_id' => 16144])->save();
    $this->cliente = Contacto::create(['numero_documento' => '91234567', 'nombre_completo' => 'Doña Marta', 'es_cliente' => true]);
    $this->bodega = InventarioUbicacion::create(['codigo' => 'BOD-VD', 'nombre' => 'Bodega venta', 'activa' => true, 'categoria' => 'venta']);
});

function prodIva(string $ref, array $extra = []): Producto
{
    $p = Producto::create(['referencia' => $ref, 'nombre' => "Producto {$ref}", 'activo' => true, 'desglose_stock' => false] + $extra);
    InventarioMovimiento::create(['producto_id' => $p->id, 'ubicacion_id' => test()->bodega->id, 'tipo' => 'entrada_compra', 'cantidad' => 1000, 'costo_unit' => 8000]);

    return $p;
}

/** @param list<array{0:Producto,1:int,2:float,3?:float}> $lineas */
function ventaIva(array $lineas): VentaDirecta
{
    $v = VentasDirectas::crearPedido(['contacto_id' => test()->cliente->id, 'destino_fiscal' => DestinoFiscal::Siigo->value,
        'items' => array_map(fn ($l) => ['producto_id' => $l[0]->id, 'cantidad' => $l[1], 'precio_unit' => $l[2], 'descuento_pct' => $l[3] ?? 0], $lineas)], test()->user);

    return VentasDirectas::facturar($v, test()->user);
}

/** Haber − debe de una cuenta en los asientos de un documento. */
function cuentaIva(string $tipo, int $id, string $cuenta): float
{
    return round((float) MovimientoContable::where('origen_type', $tipo)->where('origen_id', $id)->where('cuenta_puc', $cuenta)
        ->selectRaw('COALESCE(SUM(haber - debe), 0) s')->value('s'), 2);
}

function cuadraIva(string $tipo, int $id): bool
{
    return abs((float) MovimientoContable::where('origen_type', $tipo)->where('origen_id', $id)->selectRaw('SUM(debe - haber) s')->value('s')) < 0.005;
}

it('el total es exacto con cualquier cantidad, precio y descuento', function () {
    foreach ([900, 5500, 16900, 22500, 23900, 26900, 34900, 65000, 115000] as $precio) {
        foreach ([1, 2, 3, 5, 7, 12, 24, 50, 137] as $cant) {
            foreach ([0, 5, 8, 12.5, 33.33] as $desc) {
                $p = IvaIncluido::partir($precio, $cant, 19, $desc);
                expect(round($p['bruto'] - $p['descuento'] + $p['iva'], 2))->toBe(round($precio * $cant * (1 - $desc / 100), 2))
                    ->and(abs($p['iva'] - $p['neto'] * 0.19))->toBeLessThan(0.011);
            }
        }
    }
});

it('una venta directa cobra lo mismo, separa el IVA y queda pagada con el pago exacto', function () {
    $v = ventaIva([[prodIva('A'), 12, 10000], [prodIva('B'), 7, 34900, 8]]);
    $f = FacturaVenta::findOrFail($v->factura_venta_id);
    $total = 120000 + round(7 * 34900 * 0.92, 2);

    expect((float) $f->total)->toBe($total)->toBe((float) $v->total)
        ->and((float) $f->impuestos)->toBe(round($total - ((float) $f->subtotal - (float) $f->descuento), 2))
        ->and(abs((float) $f->impuestos - ($total - $total / 1.19)))->toBeLessThan(0.02)
        ->and((float) $f->items[0]->precio_con_iva)->toBe(10000.0)
        ->and(cuentaIva(FacturaVenta::class, $f->id, (string) setting('contable.cta_dropi_iva_venta')))->toBe((float) $f->impuestos)
        ->and(cuadraIva(FacturaVenta::class, $f->id))->toBeTrue();

    VentasDirectas::registrarPago($f->id, $total, now()->toDateString(), 'efectivo', null, $this->user);
    expect((float) $f->fresh()->saldo)->toBe(0.0)->and($f->fresh()->estado)->toBe(EstadoFactura::Pagada);
});

it('a SIIGO viaja el precio con IVA y el pago por lo que pagó el cliente', function () {
    $f = FacturaVenta::findOrFail(ventaIva([[prodIva('A'), 12, 10000]])->factura_venta_id);
    $f->items[0]->producto->forceFill(['siigo_id' => 'p-1', 'siigo_code' => 'A'])->save();
    $this->cliente->forceFill(['siigo_id' => 'c-1'])->save();
    config(['siigo.driver' => 'real']);
    SiigoConfig::current()->forceFill(['username' => 'a@b.co', 'access_key' => 'x', 'activo' => true, 'push_auto' => true,
        'tipo_documento_id' => 100, 'tipo_documento_dropi_id' => 200, 'seller_id' => 300, 'payment_type_id' => 400])->save();
    Http::fake(['api.siigo.com/auth' => Http::response(['access_token' => 't', 'expires_in' => 86400]),
        '*' => Http::response(['id' => 'i-1', 'name' => 'FV-1-1', 'number' => 1, 'stamp' => ['status' => 'Draft']], 201)]);

    app(SiigoEmisionService::class)->emitir($f->fresh());

    $r = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn ($r) => str_ends_with($r->url(), '/v1/invoices'))->data();
    expect((float) $r['items'][0]['taxed_price'])->toBe(10000.0)
        ->and($r['items'][0]['price'])->toBe(8403.361345)
        ->and($r['items'][0]['taxes'])->toBe([['id' => 16144]])
        ->and((float) $r['payments'][0]['value'])->toBe(120000.0);
});

it('un producto que llega sin decir su impuesto nace con el 19 % incluido', function () {
    $p = prodIva('NUEVO')->fresh();
    expect($p->impuesto_id)->toBe($this->iva->id)->and($p->tax_included)->toBeTrue()
        ->and(CrearProductoSoloErp::run(['nombre' => 'Bolsa de regalo', 'lleva_iva' => false])->impuesto_id)->toBeNull()
        ->and(prodIva('SIN', ['impuesto_id' => null])->fresh()->impuesto_id)->toBeNull();
});

it('el comando separa el IVA de lo ya facturado sin cambiarle un peso a nadie', function () {
    $viejo = fn (string $r) => prodIva($r, ['impuesto_id' => null, 'tax_included' => false]);
    [$a, $b, $c, $libro] = [$viejo('A'), $viejo('B'), $viejo('C'), $viejo('LIBRO')];
    $domicilio = prodIva('DOM'); // como en producción: el único que ya tenía IVA
    $pagada = FacturaVenta::findOrFail(ventaIva([[$a, 12, 10000], [$b, 5, 34900, 8], [$domicilio, 1, 25000]])->factura_venta_id);
    $abonada = FacturaVenta::findOrFail(ventaIva([[$c, 3, 22500], [$libro, 1, 30000]])->factura_venta_id);
    $ventaAnulada = ventaIva([[$a, 50, 1150]]);
    $enSiigo = FacturaVenta::findOrFail(ventaIva([[$c, 1, 9000]])->factura_venta_id);
    $enSiigo->forceFill(['siigo_id' => 'ya-esta'])->save();
    VentasDirectas::registrarPago($pagada->id, (float) $pagada->total, now()->toDateString(), 'efectivo', null, $this->user);
    VentasDirectas::registrarPago($abonada->id, 50000, now()->toDateString(), 'efectivo', null, $this->user);
    VentasDirectas::anularFactura($ventaAnulada, 'Se facturó de más por error', $this->user);
    DB::table('factura_venta_items')->update(['precio_con_iva' => null]); // como nacieron
    $foto = fn () => FacturaVenta::orderBy('id')->get()->map(fn ($f) => [$f->id, (float) $f->total, (float) $f->saldo, $f->estado])->all();
    $antes = $foto();

    // Sin --aplicar no escribe.
    $this->artisan('ventas:iva-incluido')->assertSuccessful();
    expect($a->fresh()->impuesto_id)->toBeNull()->and((float) $abonada->fresh()->impuestos)->toBe(0.0);
    $this->artisan('ventas:iva-incluido', ['--excluir' => 'NO-EXISTE', '--aplicar' => true])->assertFailed();

    $this->artisan('ventas:iva-incluido', ['--excluir' => 'LIBRO', '--aplicar' => true])->assertSuccessful();

    expect($foto())->toBe($antes)
        ->and($a->fresh()->impuesto_id)->toBe($this->iva->id)
        ->and($libro->fresh()->impuesto_id)->toBeNull()
        ->and((float) $enSiigo->fresh()->impuestos)->toBe(0.0)
        // 67.500 con IVA y el libro sin él.
        ->and((float) $abonada->fresh()->impuestos)->toBe(round(67500 - round(67500 / 1.19, 2), 2))
        ->and((float) $pagada->fresh()->items[2]->precio_con_iva)->toBe(25000.0);

    $ivaCta = (string) setting('contable.cta_dropi_iva_venta');
    foreach ([$pagada, $abonada] as $f) {
        expect(cuentaIva(FacturaVenta::class, $f->id, $ivaCta))->toBe((float) $f->fresh()->impuestos)
            ->and(cuadraIva(FacturaVenta::class, $f->id))->toBeTrue()
            ->and(MovimientoContable::where('origen_type', FacturaVenta::class)->where('origen_id', $f->id)->whereNull('user_id')->count())->toBe(0);
    }
    // La anulada: su nota crédito devuelve el mismo IVA que ahora tiene la factura.
    $nc = NotaCredito::sole();
    expect(cuentaIva(NotaCredito::class, $nc->id, $ivaCta))->toBe(-1 * (float) $nc->factura->impuestos)
        ->and((float) $nc->factura->impuestos)->toBeGreaterThan(0.0)
        ->and(cuadraIva(NotaCredito::class, $nc->id))->toBeTrue();

    // Repetirlo no cambia nada.
    $mov = MovimientoContable::max('id');
    $this->artisan('ventas:iva-incluido', ['--excluir' => 'LIBRO', '--aplicar' => true])->assertSuccessful();
    expect(MovimientoContable::max('id'))->toBe($mov);
});

it('lo facturado en 0 % antes de ponerle el IVA al producto también se corrige, una sola vez', function () {
    $a = prodIva('A', ['impuesto_id' => null, 'tax_included' => false]);
    $libro = prodIva('LIBRO', ['impuesto_id' => null, 'tax_included' => false]);
    $f = FacturaVenta::findOrFail(ventaIva([[$a, 3, 22500], [$libro, 1, 30000], [prodIva('DOM'), 1, 25000]])->factura_venta_id);
    expect((float) $f->items[0]->precio_con_iva)->toBe(22500.0)->and((float) $f->items[0]->impuesto_pct)->toBe(0.0);

    $this->artisan('ventas:iva-incluido', ['--excluir' => 'LIBRO', '--aplicar' => true])->assertSuccessful();

    $esperado = round(67500 - round(67500 / 1.19, 2), 2) + round(25000 - round(25000 / 1.19, 2), 2);
    expect((float) $f->fresh()->total)->toBe(122500.0)
        ->and((float) $f->fresh()->impuestos)->toBe(round($esperado, 2))
        ->and((float) $f->fresh()->items[1]->impuesto_pct)->toBe(0.0)
        ->and(cuadraIva(FacturaVenta::class, $f->id))->toBeTrue();

    $mov = MovimientoContable::max('id');
    $this->artisan('ventas:iva-incluido', ['--excluir' => 'LIBRO', '--aplicar' => true])->assertSuccessful();
    expect(MovimientoContable::max('id'))->toBe($mov);
});
