<?php

/**
 * Productos por consignación (reunión con Laida y Ara, 9-dic-2026, punto 5):
 * Ara les pone stock en Dropi a mano para pautar; sin la OC recibida su pedido
 * no se empaca, y «Qué pedir a la distribuidora» dice cuánto falta.
 */

use App\Models\User;
use App\Modules\Dropi\Actions\ProcesarEscaneoEmpaque;
use App\Modules\Dropi\Actions\SincronizarPedidosDropi;
use App\Modules\Dropi\Actions\VincularProductoDropi;
use App\Modules\Dropi\DTOs\ItemDropiDTO;
use App\Modules\Dropi\DTOs\PedidoDropiDTO;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\EmpaqueRegistro;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Services\ConsignacionDropi;
use App\Support\Reglas;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Reglas::set('empaque.foto_obligatoria', '0');
    $this->operario = User::factory()->create();

    $this->consig = Producto::create(['referencia' => 'CS-CEL', 'nombre' => 'Celular de juguete', 'desglose_stock' => false, 'activo' => true, 'consignacion' => true]);
    $this->normal = Producto::create(['referencia' => 'CS-TAP', 'nombre' => 'Tapete', 'desglose_stock' => false, 'activo' => true]);
    app(VincularProductoDropi::class)->aProducto('SKU-CS-CEL', $this->consig->id);
    app(VincularProductoDropi::class)->aProducto('SKU-CS-TAP', $this->normal->id);
});

/** Pedido sin stock en el ERP («Pendiente por inventario»). */
function csPedido(string $guia, string $sku, int $cantidad = 1): DropiPedido
{
    app(SincronizarPedidosDropi::class)->importarPedidos([new PedidoDropiDTO(
        guia: $guia, dropiOrdenId: 'O-'.$guia, transportadora: 'X', tienda: 'T', vendedorNombre: 'Vendedora',
        vendedorIdentificacion: null, clienteNombre: 'Ana', clienteDoc: null, clienteTelefono: null,
        clienteDireccion: null, clienteCiudad: 'CALI', clienteDepto: null, estadoDropi: 'sin_estado',
        montoEsperadoProveedor: 30000, montoClienteFinal: null, gananciaVendedor: null, fleteTransportadora: null,
        items: [new ItemDropiDTO($sku, $cantidad, 30000, 'x', 'x')],
        creadoAt: CarbonImmutable::parse('2026-12-10 08:00'),
    )]);
    $p = DropiPedido::where('guia', $guia)->firstOrFail();
    DB::table('dropi_pedidos')->where('id', $p->id)->update(['estado' => EstadoPedidoDropi::PendienteInventario->value]);

    return $p->fresh();
}

it('un pedido por consignación sin stock en el ERP no se deja escanear ni abre empaque', function () {
    $p = csPedido('CS-1', 'SKU-CS-CEL');

    $r = ProcesarEscaneoEmpaque::run(codigo: 'CS-1', pedidoActivoId: null, operarioId: $this->operario->id);

    expect($r['tipo'])->toBe('error')
        ->and($r['mensaje'])->toContain('consignación')
        ->and($p->fresh()->estado)->toBe(EstadoPedidoDropi::PendienteInventario)
        ->and(EmpaqueRegistro::where('pedido_id', $p->id)->exists())->toBeFalse();
});

it('un producto normal sin stock sigue como hoy: se abre (con la regla general apagada)', function () {
    $p = csPedido('CS-2', 'SKU-CS-TAP');

    $r = ProcesarEscaneoEmpaque::run(codigo: 'CS-2', pedidoActivoId: null, operarioId: $this->operario->id);

    expect($r['tipo'])->not->toBe('error')
        ->and($p->fresh()->estado)->toBe(EstadoPedidoDropi::Alistando);
});

it('«Qué pedir a la distribuidora» suma lo que piden los pedidos en espera, solo de consignación', function () {
    csPedido('CS-3', 'SKU-CS-CEL', 2);
    csPedido('CS-4', 'SKU-CS-CEL', 1);
    csPedido('CS-5', 'SKU-CS-TAP', 4);

    $filas = app(ConsignacionDropi::class)->porPedir();

    expect($filas)->toHaveCount(1)
        ->and($filas[0])->toMatchArray(['referencia' => 'CS-CEL', 'pedidos' => 2, 'piden' => 3, 'en_erp' => 0, 'faltan' => 3]);
});
