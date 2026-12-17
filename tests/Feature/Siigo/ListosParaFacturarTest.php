<?php

/**
 * Lo que faltaba para facturar en la cuenta real de SIIGO (contabilidad,
 * 17-dic-2026): la pausa frena las facturas, los impuestos se emparejan por
 * tipo, cada documento lleva el centro de costo de su línea, la factura sale
 * con la fecha del envío y la tarjeta se separa en débito y crédito.
 */

use App\Jobs\ReintentarEmisionDian;
use App\Models\Contacto;
use App\Models\EmpresaConfig;
use App\Modules\Cartera\Models\FacturaVenta;
use App\Modules\Cartera\Models\FacturaVentaItem;
use App\Modules\Cartera\Models\MetodoPago;
use App\Modules\Cartera\Models\PagoProveedor;
use App\Modules\Cartera\Models\PagoVenta;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Contabilidad\Models\AsientoManual;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Siigo\Models\SiigoCatalogo;
use App\Modules\Siigo\Models\SiigoConfig;
use App\Modules\Siigo\Models\SiigoSyncLog;
use App\Modules\Siigo\Services\SiigoEmisionService;
use App\Modules\Siigo\Services\SiigoService;
use App\Modules\Siigo\Support\CentroCosto;
use App\Support\Reglas;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    config(['siigo.driver' => 'real']);
    SiigoConfig::current()->forceFill([
        'username' => 'api@greatbaby.co', 'access_key' => 'llave', 'activo' => true, 'push_auto' => true,
        'tipo_documento_id' => 100, 'tipo_documento_dropi_id' => 200, 'seller_id' => 300, 'payment_type_id' => 400,
    ])->save();
    SiigoConfig::invalidarPushAutoCache();
    Reglas::set('siigo.centro_costo_great_baby', 86);
    Reglas::set('siigo.centro_costo_dropi', 90);
    Reglas::set('siigo.doc_type_recibo', 28704);
    Reglas::set('siigo.doc_type_egreso', 28709);
    Reglas::set('siigo.doc_type_asiento_manual', 28730);
    Reglas::set('siigo.payment_type_recibo', 7135);

    DB::table('impuestos')->insert(['codigo' => 'IVA19', 'nombre' => 'IVA 19%', 'tipo' => 'iva', 'porcentaje' => 19,
        'activo' => true, 'siigo_id' => 16144, 'created_at' => now(), 'updated_at' => now()]);

    $this->cliente = Contacto::create(['numero_documento' => '901222333', 'nombre_completo' => 'Pañalera SAS', 'es_cliente' => true]);
    $this->cliente->forceFill(['siigo_id' => 'cli-1'])->save();

    Http::fake([
        'api.siigo.com/auth' => Http::response(['access_token' => 'tok', 'expires_in' => 86400]),
        'api.siigo.com/v1/invoices' => Http::response(['id' => 'inv-1', 'name' => 'FV-1-7', 'number' => 7, 'stamp' => ['status' => 'Draft']], 201),
        'api.siigo.com/v1/invoices/*' => Http::response(['id' => 'inv-1', 'name' => 'FV-1-7', 'number' => 7,
            'date' => '2026-12-18', 'payments' => [['id' => 7140, 'due_date' => '2026-12-28']]]),
        '*' => Http::response(['id' => 'doc-1', 'name' => 'X-1'], 201),
    ]);
});

function lpfFactura(LineaNegocio $linea, $cliente, string $emision = '2026-12-11', string $vence = '2026-12-11', ?string $siigoId = null): FacturaVenta
{
    $f = FacturaVenta::create([
        'empresa_id' => EmpresaConfig::current()->id, 'linea_negocio' => $linea,
        'numero' => 'T-'.fake()->unique()->numberBetween(1000, 999999), 'contacto_id' => $cliente->id,
        'fecha_emision' => $emision, 'fecha_vencimiento' => $vence,
        'subtotal' => 100000, 'descuento' => 0, 'impuestos' => 19000, 'total' => 119000, 'saldo' => 119000,
        'estado' => 'pendiente', 'es_electronica' => true,
    ]);
    $producto = Producto::sinKardexAutomatico(fn () => Producto::create([
        'referencia' => 'P-'.fake()->unique()->numberBetween(100, 999999), 'nombre' => 'Coche', 'desglose_stock' => false]));
    $producto->forceFill(['siigo_id' => 'prod-'.$producto->id])->save();
    FacturaVentaItem::create(['factura_id' => $f->id, 'producto_id' => $producto->id, 'descripcion' => 'Coche',
        'cantidad' => 1, 'precio_unit' => 100000, 'impuesto_pct' => 19, 'subtotal' => 100000]);
    if ($siigoId) {
        $f->forceFill(['siigo_id' => $siigoId])->save();
    }

    return $f->fresh();
}

function lpfEnviado(string $ruta): ?array
{
    $r = collect(Http::recorded())->map(fn ($p) => $p[0])
        ->first(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), $ruta));

    return $r?->data();
}

// ── 1 · La pausa ─────────────────────────────────────────────────────────

it('con los envíos en pausa una factura no sale, ni se crea el cliente, y no cuenta como fallo', function () {
    SiigoConfig::current()->forceFill(['push_auto' => false])->save();
    SiigoConfig::invalidarPushAutoCache();
    $this->cliente->forceFill(['siigo_id' => null])->save();
    $f = lpfFactura(LineaNegocio::Dropi, $this->cliente);

    (new ReintentarEmisionDian($f->id))->handle(app(SiigoEmisionService::class));

    Http::assertNothingSent();
    expect($f->fresh()->siigo_id)->toBeNull()
        ->and(SiigoSyncLog::where('recurso', 'facturas_venta')->where('estado', 'omitido')->where('mensaje', 'like', '%en pausa%')->count())->toBe(1);
});

it('sin la pausa la misma factura sí sale', function () {
    $f = lpfFactura(LineaNegocio::Dropi, $this->cliente);

    (new ReintentarEmisionDian($f->id))->handle(app(SiigoEmisionService::class));

    expect(lpfEnviado('/v1/invoices'))->not->toBeNull();
});

it('«Reenviar a SIIGO» avisa que está en pausa y no encola nada', function () {
    SiigoConfig::current()->forceFill(['push_auto' => false])->save();
    SiigoConfig::invalidarPushAutoCache();
    $f = lpfFactura(LineaNegocio::GreatBaby, $this->cliente);

    $r = app(App\Http\Controllers\App\FacturasSiigoAccionesController::class)->reenviarSiigo($f);

    expect($r->getSession()->get('flash')['message'])->toContain('en pausa');
    Queue::assertNotPushed(ReintentarEmisionDian::class);
});

// ── 2 · Los impuestos ────────────────────────────────────────────────────

it('cada impuesto queda con el de SIIGO de su mismo tipo, no con el que tenga igual porcentaje', function () {
    $impuesto = fn (string $cod, string $tipo, float $pct, ?int $siigo) => DB::table('impuestos')->insertGetId([
        'codigo' => $cod, 'nombre' => $cod, 'tipo' => $tipo, 'porcentaje' => $pct, 'activo' => true,
        'siigo_id' => $siigo, 'created_at' => now(), 'updated_at' => now()]);
    $iva5 = $impuesto('IVA5', 'iva', 5, 16169);                  // apuntaba a ReteICA 5
    $fuente = $impuesto('RF25', 'retencion_fuente', 2.5, 16167); // apuntaba a ReteICA 2,5
    $ica6 = $impuesto('ICA6', 'retencion_ica', 0.6, 1270);       // del sandbox: allá no hay 6 x mil
    $ica8 = $impuesto('ICA8', 'retencion_ica', 0.8, null);
    $elegido = $impuesto('IVA0', 'iva', 0, 16999);               // lo eligió una persona entre dos iguales

    // En el orden en que SIIGO los entrega: los ReteICA primero.
    foreach ([[16169, 'ReteICA', 5], [16167, 'ReteICA', 2.5], [16154, 'ReteICA', 8], [16165, 'IVA', 0], [16999, 'IVA', 0],
        [16150, 'Retefuente', 2.5], [16145, 'IVA', 5], [16144, 'IVA', 19]] as [$id, $tipo, $pct]) {
        SiigoCatalogo::create(['tipo' => 'taxes', 'codigo' => (string) $id, 'nombre' => "{$tipo} {$pct}",
            'payload' => ['id' => $id, 'type' => $tipo, 'percentage' => $pct]]);
    }

    $m = new ReflectionMethod(SiigoService::class, 'propagarSiigoIdsALocales');
    $m->invoke(app(SiigoService::class));
    $m->invoke(app(SiigoService::class)); // la de la madrugada siguiente no lo daña

    $siigo = fn ($id) => DB::table('impuestos')->where('id', $id)->value('siigo_id');
    expect((int) $siigo($iva5))->toBe(16145)
        ->and((int) $siigo($fuente))->toBe(16150)
        ->and($siigo($ica6))->toBeNull()
        ->and((int) $siigo($ica8))->toBe(16154)
        ->and((int) $siigo($elegido))->toBe(16999)
        ->and((int) DB::table('impuestos')->where('codigo', 'IVA19')->value('siigo_id'))->toBe(16144);
});

// ── 3 · El centro de costo ───────────────────────────────────────────────

it('la factura lleva el centro de costo de su línea', function (LineaNegocio $linea, int $centro) {
    app(SiigoEmisionService::class)->emitir(lpfFactura($linea, $this->cliente));

    expect(lpfEnviado('/v1/invoices')['cost_center'])->toBe($centro);
})->with([[LineaNegocio::GreatBaby, 86], [LineaNegocio::Dropi, 90]]);

it('el recibo lleva el centro de la factura y cruza con las fechas que tiene SIIGO', function () {
    $f = lpfFactura(LineaNegocio::Dropi, $this->cliente, siigoId: 'inv-1');
    $pago = PagoVenta::create(['factura_id' => $f->id, 'contacto_id' => $this->cliente->id, 'fecha' => '2026-12-12',
        'monto_recibido' => 119000, 'monto_aplicado' => 119000, 'diferencia' => 0, 'medio_pago' => 'transferencia']);

    app(SiigoEmisionService::class)->emitirVoucher($pago);

    $r = lpfEnviado('/v1/vouchers');
    expect($r['cost_center'])->toBe(90)
        ->and($r['date'])->toBe('2026-12-18')                       // no antes que la factura
        ->and($r['items'][0]['due']['date'])->toBe('2026-12-28');
});

it('el egreso y el asiento manual llevan el centro: en la raíz y en cada línea', function () {
    $prov = Contacto::create(['numero_documento' => '901000111', 'nombre_completo' => 'Textiles SAS', 'es_proveedor' => true]);
    $egreso = new PagoProveedor(['contacto_id' => $prov->id, 'fecha' => '2026-12-17', 'monto_neto' => 50000, 'monto_bruto' => 50000,
        'monto_retenciones' => 0, 'metodo' => 'transferencia', 'cuenta_puc_egreso' => '11200501', 'estado' => 'confirmado', 'user_id' => App\Models\User::factory()->create()->id]);
    PagoProveedor::withoutEvents(fn () => $egreso->save());
    app(SiigoEmisionService::class)->emitirVoucherEgreso($egreso);

    expect(lpfEnviado('/v1/payment-receipts')['cost_center'])->toBe(86);

    $asiento = AsientoManual::withoutEvents(fn () => AsientoManual::create(['fecha' => '2026-12-17', 'glosa' => 'Prueba',
        'linea_negocio' => LineaNegocio::Dropi, 'estado' => 'aprobado', 'valor_total' => 1000,
        'user_id' => App\Models\User::factory()->create()->id]));
    $asiento->lineas()->create(['orden' => 1, 'cuenta_puc' => '11200501', 'descripcion' => 'a', 'debe' => 1000, 'haber' => 0]);
    $asiento->lineas()->create(['orden' => 2, 'cuenta_puc' => '28050501', 'descripcion' => 'b', 'debe' => 0, 'haber' => 1000]);
    app(SiigoEmisionService::class)->emitirAsientoManual($asiento);

    $j = lpfEnviado('/v1/journals');
    expect(array_column($j['items'], 'cost_center'))->toBe([90, 90])
        ->and($j)->not->toHaveKey('cost_center');
});

it('sin centro configurado no se manda nada, y en compras queda el general de respaldo', function () {
    Reglas::set('siigo.centro_costo_great_baby', 0);
    expect(CentroCosto::bloque(LineaNegocio::GreatBaby))->toBe([]);

    Reglas::set('siigo.cost_center_compras', 77);
    expect(CentroCosto::de(LineaNegocio::GreatBaby, 'siigo.cost_center_compras'))->toBe(77)
        ->and(CentroCosto::de(LineaNegocio::Dropi, 'siigo.cost_center_compras'))->toBe(90);
});

// ── 4 · La fecha ─────────────────────────────────────────────────────────

it('la factura sale con la fecha del envío y nunca vence antes', function (string $vence, string $esperado) {
    $this->travelTo(Illuminate\Support\Carbon::parse('2026-12-19 02:00', 'UTC')); // 18-dic, 9 p. m. en Colombia
    $f = lpfFactura(LineaNegocio::Dropi, $this->cliente, '2026-12-11', $vence);

    app(SiigoEmisionService::class)->emitir($f);

    $r = lpfEnviado('/v1/invoices');
    expect($r['date'])->toBe('2026-12-18')
        ->and($r['payments'][0]['due_date'])->toBe($esperado)
        ->and($f->fresh()->fecha_emision->format('Y-m-d'))->toBe('2026-12-11'); // en el ERP no cambia
})->with([['2026-12-11', '2026-12-18'], ['2027-01-10', '2027-01-10']]);

// ── 5 · La tarjeta ───────────────────────────────────────────────────────

it('«Tarjeta» se separa en débito y crédito y la de antes queda apagada, no borrada', function () {
    DB::table('metodos_pago')->whereIn('codigo', ['tarjeta', 'tarjeta_debito', 'tarjeta_credito'])->delete();
    MetodoPago::create(['codigo' => 'tarjeta', 'nombre' => 'Tarjeta', 'tipo' => 'tarjeta', 'requiere_referencia' => true,
        'requiere_banco' => false, 'requiere_comprobante' => true, 'cuenta_puc' => '111005', 'activo' => true, 'orden' => 6]);
    $m = require database_path('migrations/2026_12_17_130000_tarjeta_debito_y_credito.php');
    $m->up();
    $m->up(); // repetirla no duplica

    expect(array_intersect_key(MetodoPago::opciones(), array_flip(['tarjeta', 'tarjeta_debito', 'tarjeta_credito'])))
        ->toEqualCanonicalizing(['tarjeta_debito' => 'Tarjeta débito', 'tarjeta_credito' => 'Tarjeta crédito'])
        ->and(MetodoPago::porCodigo('tarjeta')->activo)->toBeFalse()
        ->and(MetodoPago::porCodigo('tarjeta_credito')->cuenta_puc)->toBe('111005')
        ->and((new PagoVenta(['medio_pago' => 'tarjeta_debito']))->nombreMedio())->toBe('Tarjeta débito');
});
