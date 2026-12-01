<?php

/**
 * Guía anulada (1-dic-2026, la señora Lahida: «hay guías que toca cancelar porque
 * la transportadora no la recibe»): el pedido sale de la estación con su sticker
 * viejo, y «Lo que no salió del corte» dice que hay que generarle otra.
 */

use App\Modules\Dropi\Actions\ActualizarEstatusEnDropi;
use App\Modules\Dropi\Actions\SincronizarPedidosDropi;
use App\Modules\Dropi\Clients\DropiWebClient;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiLoteImpresion;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Services\MapearPedidoDropiWeb;
use App\Modules\Dropi\Support\ColaDeEmpaque;
use App\Modules\Dropi\Support\NoSalioDelCorte;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->corte = DropiCorte::create(['fecha' => now()->toDateString(), 'numero' => 1]);
    $this->lote = DropiLoteImpresion::create([
        'corte_id' => $this->corte->id, 'pedidos' => [], 'total' => 0, 'guias_pendientes' => 0,
        'estado' => DropiLoteImpresion::LISTO,
    ]);
});

/** Un pedido con guía real, impreso en el reporte del corte y en la pila de empaque. */
function gaPedido(string $orden, string $guia, ?\Carbon\CarbonInterface $impreso = null): DropiPedido
{
    $p = DropiPedido::create([
        'corte_id' => test()->corte->id, 'lote_impresion_id' => test()->lote->id,
        'guia' => $guia, 'dropi_orden_id' => $orden, 'transportadora' => 'INTERRAPIDISIMO',
        'cliente_nombre' => 'Ana Pérez', 'monto_esperado_proveedor' => 1000, 'dropi_creado_at' => now()->subDay(),
    ]);
    $p->items()->create(['sku_dropi' => 'TP', 'producto_nombre' => 'Producto TP', 'cantidad' => 1, 'precio_proveedor_unit' => 1000]);
    DropiPedido::whereKey($p->id)->update([
        'estado' => EstadoPedidoDropi::Pending->value, 'guia_impresa_at' => $impreso ?? now()->subHour(),
        'orden_empaque' => 1, 'sticker_path' => "stickers/{$orden}.pdf",
    ]);
    DB::table('dropi_web_huellas')->insert(['dropi_orden_id' => (int) $orden, 'huella' => 'x', 'estatus_dropi' => 'GUIA_GENERADA', 'guia_descargada' => true]);

    return $p->fresh();
}

/** El detalle de Dropi, con la forma real. */
function gaDetalle(string $orden, string $status, ?string $guia): array
{
    return [
        'id' => (int) $orden, 'status' => $status, 'shipping_guide' => $guia, 'shipping_company' => $guia ? 'INTERRAPIDISIMO' : null,
        'name' => 'Ana', 'surname' => 'Pérez', 'phone' => '3001112233', 'created_at' => now()->subDay()->toIso8601String(),
        'orderdetails' => [['quantity' => 1, 'supplier_price' => 1000, 'product' => ['sku' => 'TP', 'name' => 'Producto TP']]],
    ];
}

function gaSincronizar(array $detalle): void
{
    app(SincronizarPedidosDropi::class)->importarPedidos([app(MapearPedidoDropiWeb::class)->desdeDetalle($detalle)]);
}

it('«Anular guía» desde el ERP saca el pedido de la estación aunque Dropi siga mostrando la guía vieja', function () {
    $p = gaPedido('777001', '064109400001');
    expect(app(ColaDeEmpaque::class)->pedidos()->pluck('id'))->toContain($p->id);

    test()->partialMock(DropiWebClient::class, function ($m) {
        $m->shouldReceive('actualizarEstatus')->once()->andReturn(['shipping_guide' => null, 'shipping_company' => null, 'sticker' => null]);
        // Dropi todavía muestra la guía anulada en el detalle: no se vuelve a poner.
        $m->shouldReceive('pedidoDetalle')->andReturn(gaDetalle('777001', 'GUIA_ANULADA', '064109400001'));
    });

    ActualizarEstatusEnDropi::run($p, 'GUIA_ANULADA', null, null);

    $p->refresh();
    expect($p->guia)->toBe('777001')
        ->and($p->guia_impresa_at)->toBeNull()
        ->and($p->orden_empaque)->toBeNull()
        ->and($p->sticker_path)->toBeNull()
        ->and($p->corte_id)->toBe($this->corte->id)
        ->and(DB::table('dropi_web_huellas')->where('dropi_orden_id', 777001)->value('guia_descargada'))->toBeFalsy()
        ->and(app(ColaDeEmpaque::class)->pedidos()->pluck('id'))->not->toContain($p->id);

    $fila = collect(app(NoSalioDelCorte::class)->delCorte($this->corte->id)['filas'])->firstWhere('id', $p->id);
    expect($fila['motivo'])->toBe('Guía anulada: generar una nueva o, si el cliente canceló, rechazar el pedido');
});

it('si la guía se anula en la web de Dropi, el sync la saca de la estación', function () {
    $p = gaPedido('777002', '064109400002');

    gaSincronizar(gaDetalle('777002', 'GUIA_ANULADA', null));

    expect($p->fresh()->guia)->toBe('777002')
        ->and($p->fresh()->guia_impresa_at)->toBeNull()
        ->and(\App\Modules\Dropi\Actions\AnularGuiaEnErp::anulados([$p->id])[$p->id]['guia'])->toBe('064109400002');
});

it('Dropi sin la guía y en PENDIENTE: sólo cuenta como anulada si se imprimió hace rato (recién generada, Dropi a veces se demora)', function () {
    $recien = gaPedido('777003', '064109400003', now()->subMinutes(2));
    $vieja = gaPedido('777004', '064109400004', now()->subMinutes(30));

    gaSincronizar(gaDetalle('777003', 'PENDIENTE', null));
    gaSincronizar(gaDetalle('777004', 'PENDIENTE', null));

    expect($recien->fresh()->guia)->toBe('064109400003')
        ->and($recien->fresh()->guia_impresa_at)->not->toBeNull()
        ->and($vieja->fresh()->guia)->toBe('777004')
        ->and($vieja->fresh()->guia_impresa_at)->toBeNull();
});

it('una guía que cambia por otra real no es una anulación', function () {
    $p = gaPedido('777005', '064109400005');

    gaSincronizar(gaDetalle('777005', 'GUIA_GENERADA', '240099900005'));

    expect($p->fresh()->guia)->toBe('240099900005')
        ->and(\App\Modules\Dropi\Actions\AnularGuiaEnErp::anulados([$p->id]))->toBe([]);
});

it('empacado con la guía anulada: vuelve a alistar y avisa que hay que cambiar el sticker', function () {
    $p = gaPedido('777006', '064109400006');
    DropiPedido::whereKey($p->id)->update(['estado' => EstadoPedidoDropi::Empacado->value]);

    gaSincronizar(gaDetalle('777006', 'GUIA_ANULADA', null));

    expect($p->fresh()->estado)->toBe(EstadoPedidoDropi::Alistando);
    $fila = collect(app(NoSalioDelCorte::class)->delCorte($this->corte->id)['filas'])->firstWhere('id', $p->id);
    expect($fila['motivo'])->toBe('Guía anulada: generar una nueva o, si el cliente canceló, rechazar el pedido (y cambiar el sticker del paquete)');
});

it('lo ya despachado no se toca aunque Dropi diga guía anulada', function () {
    $p = gaPedido('777007', '064109400007');
    DropiPedido::whereKey($p->id)->update(['estado' => EstadoPedidoDropi::Despachado->value]);

    expect(\App\Modules\Dropi\Actions\AnularGuiaEnErp::aplicar($p->fresh(), 'prueba'))->toBeFalse()
        ->and($p->fresh()->guia)->toBe('064109400007');
});

it('anulada porque el pedido se cayó: al cancelarlo en Dropi pasa a «Cancelado», no a «generar una nueva»', function () {
    $p = gaPedido('777008', '064109400008');

    gaSincronizar(gaDetalle('777008', 'GUIA_ANULADA', null));
    gaSincronizar(gaDetalle('777008', 'CANCELADO', null));

    expect($p->fresh()->estado)->toBe(EstadoPedidoDropi::CanceladoDropi);
    $fila = collect(app(NoSalioDelCorte::class)->delCorte($this->corte->id)['filas'])->firstWhere('id', $p->id);
    expect($fila['motivo'])->toBe('Cancelado en Dropi')
        ->and(app(ColaDeEmpaque::class)->pedidos()->pluck('id'))->not->toContain($p->id);
});

it('cancelado directo (sin anular antes): sale de la estación como cancelado', function () {
    $p = gaPedido('777009', '064109400009');

    gaSincronizar(gaDetalle('777009', 'RECHAZADO', '064109400009'));

    expect($p->fresh()->estado)->toBe(EstadoPedidoDropi::CanceladoDropi)
        ->and(app(ColaDeEmpaque::class)->pedidos()->pluck('id'))->not->toContain($p->id);
    $fila = collect(app(NoSalioDelCorte::class)->delCorte($this->corte->id)['filas'])->firstWhere('id', $p->id);
    expect($fila['motivo'])->toBe('Cancelado en Dropi');
});

it('«Lo que no salió del corte» dice por qué Dropi no dio la guía y qué hacer (1-dic-2026, mensajes reales)', function () {
    $tp = \App\Modules\Dropi\Models\Producto::sinKardexAutomatico(fn () => \App\Modules\Dropi\Models\Producto::create(['referencia' => 'TP-01', 'nombre' => 'Producto TP', 'desglose_stock' => false, 'activo' => true]));
    $sinGuia = function (string $orden) use ($tp) {
        $p = gaPedido($orden, $orden);
        DropiPedido::whereKey($p->id)->update(['guia_impresa_at' => null, 'orden_empaque' => null, 'sticker_path' => null]);
        $p->items()->update(['producto_id' => $tp->id]);

        return $p->fresh();
    };
    $cobertura = $sinGuia('99127589');
    $apellido = $sinGuia('98924389');
    $ciudad = $sinGuia('99132455');
    $demora = $sinGuia('99000001');
    $nada = $sinGuia('99000002');

    // Lo que dejó el reporte del corte (GenerarGuiasEnBloqueJob).
    $this->lote->update(['resultados' => [
        ['pedido_id' => $cobertura->id, 'orden' => '99127589', 'cliente' => 'Ana', 'tipo' => 'sin_cobertura', 'detalle' => 'Lo sentimos, no hay cobertura disponible para el tipo de envío especificado en la dirección', 'guia' => null],
        ['pedido_id' => $ciudad->id, 'orden' => '99132455', 'cliente' => 'Ana', 'tipo' => 'error', 'detalle' => 'Dropi: «TCC: Número de Remesa:  - Error: No se encontro la ciudad y centro de operacion para la ciudad DANE 52356».', 'guia' => null],
    ]]);
    // Lo que quedó en la bitácora de acciones con Dropi.
    DB::table('dropi_web_acciones')->insert([
        ['pedido_id' => $apellido->id, 'dropi_orden_id' => '98924389', 'accion' => 'actualizar_estatus', 'estatus_pedido' => 'GUIA_GENERADA', 'exito' => false,
         'respuesta' => 'Dropi no cambió el pedido 98924389: Error al actualizar la orden: El campo PrimerApellidoDestinatario es obligatorio o tiene un valor incorrecto.', 'created_at' => now(), 'updated_at' => now()],
        ['pedido_id' => $demora->id, 'dropi_orden_id' => '99000001', 'accion' => 'actualizar_estatus', 'estatus_pedido' => 'GUIA_GENERADA', 'exito' => false,
         'respuesta' => 'cURL error 28: Operation timed out after 20001 milliseconds with 0 bytes received', 'created_at' => now(), 'updated_at' => now()],
    ]);

    $filas = collect(app(NoSalioDelCorte::class)->delCorte($this->corte->id)['filas'])->keyBy('id');

    expect($filas[$cobertura->id]['motivo'])->toBe('Sin cobertura en esa dirección: cambiar la transportadora o el tipo de envío en Dropi')
        ->and($filas[$cobertura->id]['dropi_dice'])->toBe('Lo sentimos, no hay cobertura disponible para el tipo de envío especificado en la dirección')
        ->and($filas[$apellido->id]['motivo'])->toBe('Falta el apellido del cliente: corregirlo en Dropi')
        ->and($filas[$apellido->id]['dropi_dice'])->toBe('El campo PrimerApellidoDestinatario es obligatorio o tiene un valor incorrecto.')
        ->and($filas[$ciudad->id]['motivo'])->toBe('La transportadora no llega a esa ciudad: cambiarla en Dropi')
        ->and($filas[$ciudad->id]['dropi_dice'])->toStartWith('TCC: Número de Remesa:')
        ->and($filas[$demora->id]['motivo'])->toBe('Dropi no respondió al pedir la guía: volver a generarla')
        ->and($filas[$nada->id]['motivo'])->toBe('Sin guía de la transportadora')
        ->and($filas[$nada->id]['dropi_dice'])->toBeNull();

    // Y se ve en la pantalla.
    $html = view('dropi.pages.partials.no-salio-del-corte', ['ns' => app(NoSalioDelCorte::class)->delCorte($this->corte->id) + ['cortes' => collect(), 'corteId' => $this->corte->id]])->render();
    expect($html)->toContain('Dropi dice: «Lo sentimos, no hay cobertura disponible')
        // Con qué transportadora sale (1-dic-2026).
        ->and($html)->toContain('Transportadora')
        ->and($filas[$cobertura->id]['transportadora'])->toBe('INTERRAPIDISIMO')
        ->and($html)->toContain('INTERRAPIDISIMO');
});
