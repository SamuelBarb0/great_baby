<?php

/**
 * 14-dic-2026 · Guía 240068394739: Dropi mandó el mismo volante en dos renglones
 * (1 + 1) y el ERP guardó y descontó uno solo.
 */

use App\Modules\Cartera\Models\MovimientoContable;
use App\Modules\Dropi\Actions\SincronizarPedidosDropi;
use App\Modules\Dropi\Actions\VincularProductoDropi;
use App\Modules\Dropi\Clients\DropiWebClient;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Modules\Dropi\Services\MapearPedidoDropiWeb;
use App\Modules\Dropi\Services\SalidaInventarioDropi;
use Illuminate\Support\Facades\DB;

function rrRenglon(int $cantidad, int $variacion = 901, float $precio = 12500): array
{
    return [
        'quantity' => $cantidad, 'supplier_price' => $precio, 'product_id' => 77, 'variation_id' => $variacion,
        'product' => ['id' => 77, 'sku' => '899', 'name' => 'Volante de Juguete con Música'],
        'variation' => ['id' => $variacion, 'sku' => '899-'.$variacion, 'attribute_values' => [['value' => 'COLOR-'.$variacion]]],
    ];
}

function rrDetalle(array $renglones): array
{
    return [
        'id' => 55001, 'status' => 'GUIA_GENERADA', 'shipping_guide' => '240068394739', 'name' => 'Ana', 'surname' => 'Prueba',
        'orderdetails' => $renglones, 'history' => [], 'created_at' => '2026-12-12T13:00:00.000000Z',
    ];
}

function rrImportar(array $renglones): DropiPedido
{
    $r = app(SincronizarPedidosDropi::class)->importarPedidos([app(MapearPedidoDropiWeb::class)->desdeDetalle(rrDetalle($renglones))]);
    expect($r['errores'])->toBe(0)->and($r['rechazados'])->toBe(0);

    return DropiPedido::where('dropi_orden_id', '55001')->sole();
}

function rrSaldo(int $varianteId): int
{
    return (int) InventarioMovimiento::where('variante_id', $varianteId)->sum('cantidad');
}

function rrCosto(DropiPedido $p): float
{
    return (float) MovimientoContable::where('origen_type', DropiPedido::class)->where('origen_id', $p->id)->sum('debe');
}

beforeEach(function () {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('Requiere MySQL.');
    }
    Illuminate\Support\Facades\Queue::fake();

    $this->operario = App\Models\User::factory()->create();
    $venta = InventarioUbicacion::create(['codigo' => 'BOD-VENTA', 'nombre' => 'Bodega venta', 'activa' => true, 'categoria' => 'venta']);
    $producto = Producto::create(['referencia' => '899', 'nombre' => 'Volante', 'desglose_stock' => true]);
    $this->variantes = [];
    foreach ([901, 902] as $n) {
        $v = ProductoVariante::create([
            'producto_id' => $producto->id, 'color_codigo' => "C{$n}", 'color_nombre' => "Color {$n}", 'codigo_barras' => "7700000000{$n}",
        ]);
        VincularProductoDropi::run(app(MapearPedidoDropiWeb::class)->desdeDetalle(rrDetalle([rrRenglon(1, $n)]))->items[0]->skuDropi, $v->id);
        InventarioMovimiento::create([
            'variante_id' => $v->id, 'ubicacion_id' => $venta->id, 'tipo' => 'entrada_compra', 'cantidad' => 10, 'costo_unit' => 5000,
        ]);
        $this->variantes[$n] = $v;
    }

    $this->empacar = function (DropiPedido $p) {
        $p->transicionar(EstadoPedidoDropi::Alistando, 'manual', $this->operario->id);
        $p->transicionar(EstadoPedidoDropi::Empacado, 'manual', $this->operario->id);
    };
    // Como quedaron los pedidos de antes del arreglo: un solo renglón guardado y descontado.
    $this->pedidoViejo = function (): DropiPedido {
        $p = rrImportar([rrRenglon(1)]);
        ($this->empacar)($p);

        return $p;
    };
});

it('el mismo producto y color en dos renglones se suma, y al empacar descuenta los dos', function () {
    $p = rrImportar([rrRenglon(1), rrRenglon(1)]);

    $linea = $p->items()->sole();
    expect($linea->cantidad)->toBe(2)
        ->and((float) $linea->precio_proveedor_unit)->toBe(12500.0)
        ->and((float) $p->monto_esperado_proveedor)->toBe(25000.0);

    ($this->empacar)($p->fresh());
    expect(rrSaldo($this->variantes[901]->id))->toBe(8)
        ->and(SalidaInventarioDropi::unidadesFuera($p->id))->toBe(2);
});

it('releer el mismo pedido no vuelve a sumar, y otro color sigue en su propio renglón', function () {
    $renglones = [rrRenglon(1), rrRenglon(3, 902), rrRenglon(2)];
    $p = rrImportar($renglones);
    rrImportar($renglones);

    expect($p->items()->orderBy('cantidad')->pluck('cantidad', 'variante_id')->all())
        ->toBe([$this->variantes[901]->id => 3, $this->variantes[902]->id => 3]);
});

it('si los renglones repetidos traen precios distintos, la línea vale lo mismo que el pedido', function () {
    $linea = rrImportar([rrRenglon(1, precio: 10000), rrRenglon(3, precio: 14000)])->items()->sole();

    expect($linea->cantidad)->toBe(4)->and((float) $linea->precio_proveedor_unit)->toBe(13000.0);
});

it('un pedido sin existencias para los dos renglones nace pendiente de inventario', function () {
    // Cada renglón solo cabe en las 10 que hay; los dos juntos, no.
    $dto = app(MapearPedidoDropiWeb::class)->desdeDetalle(rrDetalle([rrRenglon(6), rrRenglon(6)]));
    $dto->estadoDropi = 'sin_estado';
    app(SincronizarPedidosDropi::class)->importarPedidos([$dto]);

    expect(DropiPedido::where('dropi_orden_id', '55001')->sole()->estado)->toBe(EstadoPedidoDropi::PendienteInventario);
});

it('el comando descuenta sólo lo que faltó, al mismo costo, y correrlo otra vez no descuenta doble', function () {
    $p = ($this->pedidoViejo)();
    expect(rrSaldo($this->variantes[901]->id))->toBe(9)->and(rrCosto($p))->toBe(5000.0);
    $this->partialMock(DropiWebClient::class, fn ($m) => $m->shouldReceive('pedidoDetalle')->with(55001)->andReturn(rrDetalle([rrRenglon(1), rrRenglon(1)])));

    // Sin --aplicar no escribe.
    $this->artisan('dropi:renglones-repetidos', ['guias' => ['240068394739']])->assertSuccessful();
    expect(rrSaldo($this->variantes[901]->id))->toBe(9)->and($p->items()->sole()->cantidad)->toBe(1);

    foreach ([1, 2] as $vez) {
        $this->artisan('dropi:renglones-repetidos', ['guias' => ['240068394739'], '--aplicar' => true])->assertSuccessful();
        expect(rrSaldo($this->variantes[901]->id))->toBe(8)
            ->and($p->items()->sole()->cantidad)->toBe(2)
            ->and(rrCosto($p))->toBe(10000.0)
            ->and($p->fresh()->estado)->toBe(EstadoPedidoDropi::Empacado);
    }

    $nuevo = InventarioMovimiento::where('referencia_tipo', SalidaInventarioDropi::EGRESO)->latest('id')->first();
    expect($nuevo->cantidad)->toBe(-1)->and((float) $nuevo->costo_unit)->toBe(5000.0)
        ->and($nuevo->notas)->toContain('Lo que faltó descontar de la guía 240068394739');
});

it('a un pedido sin empacar el comando sólo le corrige la cantidad', function () {
    $p = rrImportar([rrRenglon(1)]);
    $this->partialMock(DropiWebClient::class, fn ($m) => $m->shouldReceive('pedidoDetalle')->andReturn(rrDetalle([rrRenglon(1), rrRenglon(1)])));

    $this->artisan('dropi:renglones-repetidos', ['guias' => ['240068394739'], '--aplicar' => true])->assertSuccessful();

    expect($p->items()->sole()->cantidad)->toBe(2)->and(rrSaldo($this->variantes[901]->id))->toBe(10);
});

it('si no hay saldo para lo que faltó, no deja nada a medias', function () {
    $p = ($this->pedidoViejo)();
    InventarioMovimiento::create([
        'variante_id' => $this->variantes[901]->id, 'ubicacion_id' => InventarioUbicacion::where('codigo', 'BOD-VENTA')->value('id'),
        'tipo' => 'egreso', 'cantidad' => -9,
    ]);
    $this->partialMock(DropiWebClient::class, fn ($m) => $m->shouldReceive('pedidoDetalle')->andReturn(rrDetalle([rrRenglon(1), rrRenglon(1)])));

    $this->artisan('dropi:renglones-repetidos', ['guias' => ['240068394739'], '--aplicar' => true])
        ->expectsOutputToContain('necesita 1, hay 0')->assertFailed();

    expect($p->items()->sole()->cantidad)->toBe(1)->and(rrSaldo($this->variantes[901]->id))->toBe(0)->and(rrCosto($p))->toBe(5000.0);
});

it('sin guías lista los pedidos que valen más que sus líneas', function () {
    $p = rrImportar([rrRenglon(1)]);
    $this->artisan('dropi:renglones-repetidos')->expectsOutputToContain('0 pedidos valen más')->assertSuccessful();

    $p->forceFill(['monto_esperado_proveedor' => 25000])->save();
    $this->artisan('dropi:renglones-repetidos')->expectsOutputToContain('1 pedidos valen más')->assertSuccessful();
});
