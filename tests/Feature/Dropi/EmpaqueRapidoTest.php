<?php

/**
 * Empaque con pocos clics (reunión con la señora Lahida, 24-nov-2026): la cola
 * va en el orden de la pila de stickers (el producto con más pedidos primero),
 * «Siguiente pedido» abre el siguiente libre, escanear un producto abre el
 * pedido que lo lleva, y al confirmar se abre el siguiente solo.
 */

use App\Models\User;
use App\Modules\Dropi\Actions\SincronizarPedidosDropi;
use App\Modules\Dropi\Actions\VincularProductoDropi;
use App\Modules\Dropi\DTOs\ItemDropiDTO;
use App\Modules\Dropi\DTOs\PedidoDropiDTO;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Filament\Pages\EstacionEmpaque;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\EmpaqueRegistro;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Services\ImprimirGuiasDropi;
use App\Modules\Dropi\Support\ColaDeEmpaque;
use App\Support\Reglas;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Queue::fake();
    $this->seed(\Database\Seeders\PermisosSeeder::class);
    Filament::setCurrentPanel('admin');
    Reglas::set('empaque.foto_obligatoria', '0');

    $this->empacador = User::factory()->create();
    $this->empacador->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $this->otro = User::factory()->create();
    $this->otro->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));

    foreach (['ER-VOL' => 'Volante', 'ER-TAP' => 'Tapete'] as $ref => $nombre) {
        $p = Producto::create(['referencia' => $ref, 'nombre' => $nombre, 'desglose_stock' => false, 'activo' => true]);
        app(VincularProductoDropi::class)->aProducto("SKU-{$ref}", $p->id);
    }

    // La estación sólo trabaja el corte puesto en el alistador (27-nov-2026):
    //   el del último reporte que generó Aracely. Los pedidos de prueba van ahí.
    $this->corteEnTrabajo = \App\Modules\Dropi\Models\DropiCorte::create(['fecha' => '2026-11-20', 'numero' => 1]);
    \App\Modules\Dropi\Models\DropiLoteImpresion::create([
        'corte_id' => $this->corteEnTrabajo->id, 'pedidos' => [], 'total' => 0, 'guias_pendientes' => 0,
        'estado' => \App\Modules\Dropi\Models\DropiLoteImpresion::LISTO,
    ]);
});

/** Un pedido listo para empacar; por defecto con la guía ya impresa, que es lo que entra a la cola. */
function erPedido(string $guia, string $ref, string $creado, bool $impreso = true): DropiPedido
{
    app(SincronizarPedidosDropi::class)->importarPedidos([new PedidoDropiDTO(
        guia: $guia, dropiOrdenId: 'O-'.$guia, transportadora: 'X', tienda: 'T', vendedorNombre: 'Vendedora',
        vendedorIdentificacion: null, clienteNombre: 'Ana', clienteDoc: null, clienteTelefono: null,
        clienteDireccion: null, clienteCiudad: 'CALI', clienteDepto: null, estadoDropi: 'sin_estado',
        montoEsperadoProveedor: 30000, montoClienteFinal: null, gananciaVendedor: null, fleteTransportadora: null,
        items: [new ItemDropiDTO("SKU-{$ref}", 1, 30000, 'x', 'x')],
        creadoAt: CarbonImmutable::parse($creado),
    )]);
    $p = DropiPedido::where('guia', $guia)->firstOrFail();
    // Con stock o sin él, para la cola cuenta que esté listo para empacar.
    $p->estado = EstadoPedidoDropi::Pending;
    $p->save();
    DropiPedido::whereKey($p->id)->update(['corte_id' => test()->corteEnTrabajo->id]);
    if ($impreso) {
        // Impreso sin posición en la pila, como lo que se imprime en Dropi.
        DropiPedido::whereKey($p->id)->update(['guia_impresa_at' => now()]);
    }

    return $p;
}

it('la cola va como la pila de stickers: el producto con más pedidos primero, el más viejo dentro', function () {
    $tapete = erPedido('ER-1', 'ER-TAP', '2026-11-24 08:00');
    $vol2 = erPedido('ER-2', 'ER-VOL', '2026-11-24 09:30');
    $vol1 = erPedido('ER-3', 'ER-VOL', '2026-11-24 09:00');

    $orden = app(ColaDeEmpaque::class)->pedidos()->pluck('id')->all();

    expect($orden)->toBe([$vol1->id, $vol2->id, $tapete->id]);
});

it('sólo se empaca lo que Aracely imprimió: lo del ERP en el orden de la pila, lote tras lote, y después lo impreso en Dropi', function () {
    config()->set('dropi.web.stickers_url', 'https://stickers.test');
    \Illuminate\Support\Facades\Storage::fake('local');
    // El lote se arma con sus propios trabajos: que corran; lo demás sigue simulado.
    Queue::fake([\App\Modules\Dropi\Jobs\GenerarGuiasEnBloqueJob::class]);
    $f = new \FPDF('P', 'mm', [100, 150]);
    $f->AddPage();
    $sticker = $f->Output('S');
    Http::fake(['stickers.test/*' => Http::response($sticker, 200, ['Content-Type' => 'application/pdf'])]);

    $a = erPedido('ER-50', 'ER-VOL', '2026-11-24 08:00', impreso: false);
    $b = erPedido('ER-51', 'ER-TAP', '2026-11-24 08:10', impreso: false);
    $sinImprimir = erPedido('ER-52', 'ER-VOL', '2026-11-24 08:20', impreso: false);
    $enDropi = erPedido('ER-53', 'ER-TAP', '2026-11-24 07:00');
    DropiPedido::whereIn('id', [$a->id, $b->id, $sinImprimir->id])->update(['sticker_path' => 'g.pdf']);

    $cola = app(ColaDeEmpaque::class);
    expect($cola->pedidos()->pluck('id')->all())->toBe([$enDropi->id])
        ->and($cola->sinImprimir())->toBe(3);

    // El lote de las 9 (sólo el tapete) y después el de las 11 (el volante).
    app(ImprimirGuiasDropi::class)->lanzar([$b->id], $this->empacador->id);
    app(ImprimirGuiasDropi::class)->lanzar([$a->id], $this->empacador->id);

    expect($cola->pedidos()->pluck('id')->all())->toBe([$b->id, $a->id, $enDropi->id])
        ->and($cola->sinImprimir())->toBe(1);

    // Un corte cerrado no deja tocar sus pedidos: abrirlo tumbaba la estación (prueba del 24-nov-2026).
    $corte = \App\Modules\Dropi\Actions\AsignarCorteACarga::run(CarbonImmutable::now());
    $enDropi->forceFill(['corte_id' => $corte->id])->save();
    \App\Modules\Dropi\Models\DropiCorte::whereKey($corte->id)->update(['estado' => \App\Modules\Dropi\Enums\EstadoCorte::Cerrado->value]);
    expect($cola->pedidos()->pluck('id')->all())->not->toContain($enDropi->id);
});

it('en turno, con la cola vacía la estación abre sola el pedido apenas Aracely imprime; sin turno no toma nada', function () {
    $p = erPedido('ER-60', 'ER-VOL', '2026-11-24 09:00', impreso: false);

    $this->actingAs($this->empacador);
    $estacion = Livewire::test(EstacionEmpaque::class)
        ->call('siguientePedido')
        ->assertSet('pedidoActivoId', null)
        ->assertSet('enTurno', true);

    // Quien sólo mira la estación no se queda con el pedido.
    session()->flush(); // cada usuario tiene su sesión
    $this->actingAs($this->otro);
    $mirando = Livewire::test(EstacionEmpaque::class)->assertSet('enTurno', false);

    DropiPedido::whereKey($p->id)->update(['guia_impresa_at' => now(), 'orden_empaque' => 1]);
    $mirando->call('esperarPedido')->assertSet('pedidoActivoId', null);

    $this->actingAs($this->empacador);
    $estacion->call('esperarPedido')->assertSet('pedidoActivoId', $p->id);
});

it('«Siguiente pedido» abre el siguiente libre, y otro empacador recibe el que sigue', function () {
    $a = erPedido('ER-20', 'ER-VOL', '2026-11-24 09:00');
    $b = erPedido('ER-21', 'ER-VOL', '2026-11-24 09:05');

    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)->call('siguientePedido')->assertSet('pedidoActivoId', $a->id);

    $this->actingAs($this->otro);
    Livewire::test(EstacionEmpaque::class)->call('siguientePedido')->assertSet('pedidoActivoId', $b->id);

    expect(EmpaqueRegistro::where('pedido_id', $a->id)->value('operario_id'))->toBe($this->empacador->id)
        ->and(EmpaqueRegistro::where('pedido_id', $b->id)->value('operario_id'))->toBe($this->otro->id);
});

it('la estación da los pedidos de los dos últimos cortes generados: los de cortes anteriores no se cuelan (27-nov-2026)', function () {
    $viejo = erPedido('ER-80', 'ER-VOL', '2026-11-24 08:00');
    $deHoy1 = erPedido('ER-81', 'ER-VOL', '2026-11-24 09:00');
    $deHoy2 = erPedido('ER-82', 'ER-TAP', '2026-11-24 09:30');

    // Aracely genera dos cortes más: en trabajo quedan los dos últimos (27-nov-2026),
    //   y el del beforeEach, más viejo, ya no se cuela.
    $medio = \App\Modules\Dropi\Models\DropiCorte::create(['fecha' => '2026-11-21', 'numero' => 1]);
    $hoy = \App\Modules\Dropi\Models\DropiCorte::create(['fecha' => '2026-11-22', 'numero' => 1]);
    foreach ([$medio, $hoy] as $c) {
        \App\Modules\Dropi\Models\DropiLoteImpresion::create([
            'corte_id' => $c->id, 'pedidos' => [], 'total' => 0, 'guias_pendientes' => 0,
            'estado' => \App\Modules\Dropi\Models\DropiLoteImpresion::LISTO,
        ]);
    }
    DropiPedido::whereKey($deHoy1->id)->update(['corte_id' => $medio->id]);
    DropiPedido::whereKey($deHoy2->id)->update(['corte_id' => $hoy->id]);

    $cola = app(ColaDeEmpaque::class);
    expect(app(\App\Modules\Dropi\Support\RecoleccionDelCorte::class)->cortesEnTrabajo()->pluck('id')->all())->toBe([$medio->id, $hoy->id])
        // Qué pedidos, no en qué orden: con un pedido por producto, el empate de la pila depende de los ids.
        ->and($cola->pedidos()->pluck('id')->sort()->values()->all())->toBe([$deHoy1->id, $deHoy2->id])
        ->and($cola->contar())->toBe(2)
        ->and($cola->siguienteCon($this->empacador->id, null, Producto::where('referencia', 'ER-VOL')->value('id'))?->id)->toBe($deHoy1->id);

    // 1-dic-2026: el corte más nuevo va primero aunque el viejo se haya impreso
    //   antes (su posición en la pila es menor): al abrir un corte se empieza con él.
    DropiPedido::whereKey($deHoy1->id)->update(['orden_empaque' => 10]);
    DropiPedido::whereKey($deHoy2->id)->update(['orden_empaque' => 20]);
    expect($cola->pedidos()->pluck('id')->all())->toBe([$deHoy2->id, $deHoy1->id])
        ->and($cola->siguiente($this->empacador->id)?->id)->toBe($deHoy2->id);

    // «Siguiente pedido» abre el primero de esa cola, nunca el del corte anterior.
    $primero = $cola->pedidos()->first()->id;
    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)->call('siguientePedido')->assertSet('pedidoActivoId', $primero)
        ->call('siguientePedido'); // con uno abierto no toma otro

    expect(EmpaqueRegistro::where('pedido_id', $viejo->id)->exists())->toBeFalse();
});

it('con dos empacadores al tiempo nadie recibe ni toca el pedido que tiene el otro (25-nov-2026)', function () {
    $x = erPedido('ER-50', 'ER-VOL', '2026-11-24 09:00');
    $y = erPedido('ER-51', 'ER-VOL', '2026-11-24 09:05');
    $z = erPedido('ER-52', 'ER-VOL', '2026-11-24 09:10');

    $this->actingAs($this->empacador);
    $estacionA = Livewire::test(EstacionEmpaque::class)->call('siguientePedido')->assertSet('pedidoActivoId', $x->id);

    // B escanea la guía del pedido de A: se rechaza y no lo abre.
    $this->actingAs($this->otro);
    $estacionB = Livewire::test(EstacionEmpaque::class)->set('codigo', 'ER-50')->call('escanear')->assertSet('pedidoActivoId', null);
    expect($estacionB->get('ultimoResultado')['mensaje'])->toContain('otro operario');

    // B escanea el producto: le abre el libre que sigue, no el de A, y a A no le marca nada.
    $estacionB->set('codigo', 'ER-VOL')->call('escanear')->assertSet('pedidoActivoId', $y->id);
    expect((int) $x->items()->first()->cantidad_pickeada)->toBe(0)
        ->and((int) $y->items()->first()->cantidad_pickeada)->toBe(1)
        ->and(collect($estacionB->instance()->proximosPedidos())->pluck('id')->all())->toBe([$z->id]);

    // La «Cola de corte» de A tampoco muestra el que tiene B.
    $this->actingAs($this->empacador);
    expect(collect($estacionA->instance()->proximosPedidos())->pluck('id')->all())->toBe([$z->id]);

    // A termina y le llega el que queda libre.
    $estacionA->set('codigo', 'ER-VOL')->call('escanear')->call('confirmarYSiguiente')->assertSet('pedidoActivoId', $z->id);
    expect(EmpaqueRegistro::where('pedido_id', $y->id)->where('estado', 'en_curso')->value('operario_id'))->toBe($this->otro->id);
});

it('escanear un producto sin pedido abierto abre el pedido que lo lleva y lo marca', function () {
    erPedido('ER-30', 'ER-VOL', '2026-11-24 08:00');
    $tapete = erPedido('ER-31', 'ER-TAP', '2026-11-24 09:00');

    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)
        ->set('codigo', 'er-tap')
        ->call('escanear')
        ->assertSet('pedidoActivoId', $tapete->id);

    expect($tapete->fresh()->estado)->toBe(EstadoPedidoDropi::Alistando)
        ->and((int) $tapete->items()->first()->cantidad_pickeada)->toBe(1);
});

it('el código corto de la etiqueta (GBP/GBV) abre el pedido y marca el producto, como su código real (26-nov-2026)', function () {
    $tapete = erPedido('ER-35', 'ER-TAP', '2026-11-24 09:00');
    $producto = Producto::where('referencia', 'ER-TAP')->firstOrFail();

    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)
        ->set('codigo', 'gbp' . $producto->id)
        ->call('escanear')
        ->assertSet('pedidoActivoId', $tapete->id);

    expect((int) $tapete->items()->first()->cantidad_pickeada)->toBe(1);

    // El de una variante también, y uno que no existe no se confunde con nada.
    $body = Producto::create(['referencia' => 'ER-BODY', 'nombre' => 'Body', 'desglose_stock' => true, 'activo' => true]);
    $azul = \App\Modules\Dropi\Models\ProductoVariante::create(['producto_id' => $body->id, 'color_nombre' => 'Azul', 'codigo_barras' => 'AND2507-94/800-05ELF-18M']);
    expect(\App\Modules\Dropi\Actions\ProcesarEscaneoEmpaque::productoDelCodigo('GBV' . $azul->id)[0]?->id)->toBe($azul->id)
        ->and(\App\Modules\Dropi\Actions\ProcesarEscaneoEmpaque::productoDelCodigo('GBV999999'))->toBe([null, null])
        ->and(\App\Modules\Dropi\Actions\ProcesarEscaneoEmpaque::productoDelCodigo('GBP' . $body->id))->toBe([null, null]);
});

it('el código corto numérico de la etiqueta (1/2 + id) abre el pedido y marca el producto; el código real gana si coinciden (27-nov-2026)', function () {
    $tapete = erPedido('ER-36', 'ER-TAP', '2026-11-24 09:00');
    $producto = Producto::where('referencia', 'ER-TAP')->firstOrFail();

    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)
        ->set('codigo', \App\Support\CodigoCortoEtiqueta::deProducto($producto->id))
        ->call('escanear')
        ->assertSet('pedidoActivoId', $tapete->id);

    expect((int) $tapete->items()->first()->cantidad_pickeada)->toBe(1);

    $body = Producto::create(['referencia' => 'ER-BODY', 'nombre' => 'Body', 'desglose_stock' => true, 'activo' => true]);
    $azul = \App\Modules\Dropi\Models\ProductoVariante::create(['producto_id' => $body->id, 'color_nombre' => 'Azul', 'codigo_barras' => 'AND2505-917']);
    $corto = \App\Support\CodigoCortoEtiqueta::deVariante($azul->id);
    expect($corto)->toMatch('/^1\d{7}$/')
        ->and(\App\Modules\Dropi\Actions\ProcesarEscaneoEmpaque::productoDelCodigo($corto)[0]?->id)->toBe($azul->id)
        ->and(\App\Modules\Dropi\Actions\ProcesarEscaneoEmpaque::productoDelCodigo('19999999'))->toBe([null, null])
        ->and(\App\Modules\Dropi\Actions\ProcesarEscaneoEmpaque::productoDelCodigo(\App\Support\CodigoCortoEtiqueta::deProducto($body->id)))->toBe([null, null]);

    // Una variante cuyo código real es igual a un corto: se queda con el real.
    $pijama = Producto::create(['referencia' => 'ER-PIJ', 'nombre' => 'Pijama', 'desglose_stock' => true, 'activo' => true]);
    $rosa = \App\Modules\Dropi\Models\ProductoVariante::create(['producto_id' => $pijama->id, 'color_nombre' => 'Rosa', 'codigo_barras' => $corto === '10000001' ? '10000002' : '10000001']);
    expect(\App\Modules\Dropi\Actions\ProcesarEscaneoEmpaque::productoDelCodigo($rosa->codigo_barras)[0]?->id)->toBe($rosa->id);
});

it('al confirmar se abre solo el siguiente de la cola', function () {
    $a = erPedido('ER-40', 'ER-VOL', '2026-11-24 09:00');
    $b = erPedido('ER-41', 'ER-VOL', '2026-11-24 09:05');

    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)
        ->call('siguientePedido')
        ->set('codigo', 'ER-VOL')->call('escanear')
        ->call('confirmarYSiguiente')
        ->assertSet('pedidoActivoId', $b->id);

    expect($a->fresh()->estado)->toBe(EstadoPedidoDropi::Empacado);
});

it('lo impreso sin stock en el ERP también llega a empaque, marcado; con «Exigir stock del ERP» no (la señora Lahida, 46:50)', function () {
    $p = erPedido('ER-70', 'ER-VOL', '2026-11-24 09:00');
    \Illuminate\Support\Facades\DB::table('dropi_pedidos')->where('id', $p->id)->update(['estado' => EstadoPedidoDropi::PendienteInventario->value]);

    expect(app(ColaDeEmpaque::class)->pedidos()->pluck('id')->all())->toBe([$p->id]);
    // Un escaneo que quedó de antes no cuenta al abrirlo.
    $p->items()->update(['cantidad_pickeada' => 1, 'pickeado_at' => now()]);

    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)->call('siguientePedido')
        ->assertSet('pedidoActivoId', $p->id)
        ->assertSee('Sin stock en el ERP');
    expect($p->fresh()->estado)->toBe(EstadoPedidoDropi::Alistando)
        ->and($p->fresh()->abiertoSinStockErp())->toBeTrue()
        ->and($p->items()->first()->pickeado_at)->toBeNull();

    // Con el inventario completo se exige stock: ni entra a la cola ni se deja abrir.
    $q = erPedido('ER-71', 'ER-VOL', '2026-11-24 09:05');
    \Illuminate\Support\Facades\DB::table('dropi_pedidos')->where('id', $q->id)->update(['estado' => EstadoPedidoDropi::PendienteInventario->value]);
    Reglas::set('dropi.exigir_stock_erp', '1');
    expect(app(ColaDeEmpaque::class)->pedidos()->pluck('id')->all())->not->toContain($q->id)
        ->and(\App\Modules\Dropi\Actions\ProcesarEscaneoEmpaque::run(codigo: 'ER-71', pedidoActivoId: null, operarioId: $this->otro->id)['tipo'])->toBe('error');
});

it('al escanear lo último, sin foto obligatoria, se confirma solo ese pedido y la guía espera al cierre (25-nov y 15-dic-2026)', function () {
    $p = erPedido('ER-60', 'ER-VOL', '2026-11-24 09:00');
    DropiPedido::whereKey($p->id)->update(['sticker_path' => 'colombia/guias/er-60.pdf']);

    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)
        ->set('codigo', 'ER-VOL')->call('escanear')
        ->assertSet('pedidoActivoId', $p->id)
        ->assertDispatched('empaque-completo', pedido: $p->id)
        ->assertNotDispatched('empaque-imprimir');

    // Con foto obligatoria se espera la foto y el botón para confirmar.
    Reglas::set('empaque.foto_obligatoria', '1');
    $q = erPedido('ER-61', 'ER-TAP', '2026-11-24 09:10');
    $this->actingAs($this->otro);
    Livewire::test(EstacionEmpaque::class)
        ->set('codigo', 'ER-TAP')->call('escanear')
        ->assertNotDispatched('empaque-completo');
    expect($q->fresh()->estado)->toBe(EstadoPedidoDropi::Alistando);
});

it('mientras falte algo del pedido no se imprime ni se confirma', function () {
    app(SincronizarPedidosDropi::class)->importarPedidos([new PedidoDropiDTO(
        guia: 'ER-70', dropiOrdenId: 'O-ER-70', transportadora: 'X', tienda: 'T', vendedorNombre: 'Vendedora',
        vendedorIdentificacion: null, clienteNombre: 'Ana', clienteDoc: null, clienteTelefono: null,
        clienteDireccion: null, clienteCiudad: 'CALI', clienteDepto: null, estadoDropi: 'sin_estado',
        montoEsperadoProveedor: 60000, montoClienteFinal: null, gananciaVendedor: null, fleteTransportadora: null,
        items: [new ItemDropiDTO('SKU-ER-VOL', 1, 30000, 'x', 'x'), new ItemDropiDTO('SKU-ER-TAP', 1, 30000, 'x', 'x')],
        creadoAt: CarbonImmutable::parse('2026-11-24 09:00'),
    )]);
    $p = DropiPedido::where('guia', 'ER-70')->firstOrFail();
    $p->estado = EstadoPedidoDropi::Pending;
    $p->save();
    DropiPedido::whereKey($p->id)->update(['guia_impresa_at' => now(), 'sticker_path' => 'colombia/guias/er-70.pdf', 'corte_id' => $this->corteEnTrabajo->id]);

    $this->actingAs($this->empacador);
    $lw = Livewire::test(EstacionEmpaque::class)
        ->set('codigo', 'ER-VOL')->call('escanear')
        ->assertSet('pedidoActivoId', $p->id)
        ->assertNotDispatched('empaque-completo');

    $lw->set('codigo', 'ER-TAP')->call('escanear')
        ->assertDispatched('empaque-completo', pedido: $p->id);
});

it('«Confirmar empaque» da por empacado lo que falte, imprime la guía y abre el siguiente (27-nov-2026)', function () {
    app(SincronizarPedidosDropi::class)->importarPedidos([new PedidoDropiDTO(
        guia: 'ER-90', dropiOrdenId: 'O-ER-90', transportadora: 'X', tienda: 'T', vendedorNombre: 'Vendedora',
        vendedorIdentificacion: null, clienteNombre: 'Ana', clienteDoc: null, clienteTelefono: null,
        clienteDireccion: null, clienteCiudad: 'CALI', clienteDepto: null, estadoDropi: 'sin_estado',
        montoEsperadoProveedor: 60000, montoClienteFinal: null, gananciaVendedor: null, fleteTransportadora: null,
        items: [new ItemDropiDTO('SKU-ER-VOL', 1, 30000, 'x', 'x'), new ItemDropiDTO('SKU-ER-TAP', 2, 30000, 'x', 'x')],
        creadoAt: CarbonImmutable::parse('2026-11-24 08:00'),
    )]);
    $p = DropiPedido::where('guia', 'ER-90')->firstOrFail();
    $p->estado = EstadoPedidoDropi::Pending;
    $p->save();
    DropiPedido::whereKey($p->id)->update(['guia_impresa_at' => now(), 'sticker_path' => 'colombia/guias/er-90.pdf', 'corte_id' => $this->corteEnTrabajo->id]);
    $siguiente = erPedido('ER-91', 'ER-VOL', '2026-11-24 09:00');

    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)
        ->set('codigo', 'ER-90')->call('escanear')->assertSet('pedidoActivoId', $p->id)
        ->set('codigo', 'ER-VOL')->call('escanear')          // falta escanear los 2 tapetes
        ->call('confirmarYSiguiente')
        ->assertDispatched('empaque-imprimir', sticker: route('dropi.pedido.sticker', $p))
        ->assertSet('pedidoActivoId', $siguiente->id);

    $p->refresh()->load('items');
    $registro = EmpaqueRegistro::where('pedido_id', $p->id)->where('estado', 'completado')->firstOrFail();
    $bitacora = \Illuminate\Support\Facades\DB::table('dropi_estados_bitacora')->where('pedido_id', $p->id)
        ->where('estado_hasta', EstadoPedidoDropi::Empacado->value)->value('payload');

    expect($p->estado)->toBe(EstadoPedidoDropi::Empacado)
        ->and($p->items->every(fn ($it) => (int) $it->cantidad_pickeada === (int) $it->cantidad && $it->pickeado_at))->toBeTrue()
        // Rastro: 1 de 3 unidades escaneada, 2 confirmadas a mano.
        ->and($registro->items_escaneados)->toBe(1)->and($registro->items_totales)->toBe(3)
        ->and(json_decode($bitacora, true)['confirmado_a_mano'] ?? null)->toBe(2);
});

it('dos tallas del mismo producto agrupado (mismo código): cada escaneo marca una línea y el pedido se completa (27-nov-2026)', function () {
    $tapete = Producto::where('referencia', 'ER-TAP')->value('id');
    app(VincularProductoDropi::class)->aProducto('SKU-ER-TAP-22', $tapete); // otra talla en Dropi, el mismo producto en el ERP
    app(SincronizarPedidosDropi::class)->importarPedidos([new PedidoDropiDTO(
        guia: 'ER-TALLAS', dropiOrdenId: 'O-ER-TALLAS', transportadora: 'X', tienda: 'T', vendedorNombre: 'Vendedora',
        vendedorIdentificacion: null, clienteNombre: 'Ana', clienteDoc: null, clienteTelefono: null,
        clienteDireccion: null, clienteCiudad: 'CALI', clienteDepto: null, estadoDropi: 'sin_estado',
        montoEsperadoProveedor: 60000, montoClienteFinal: null, gananciaVendedor: null, fleteTransportadora: null,
        items: [new ItemDropiDTO('SKU-ER-TAP', 1, 30000, 'x', 'x'), new ItemDropiDTO('SKU-ER-TAP-22', 1, 30000, 'x', 'x')],
        creadoAt: CarbonImmutable::parse('2026-11-24 08:00'),
    )]);
    $p = DropiPedido::where('guia', 'ER-TALLAS')->firstOrFail();
    $p->estado = EstadoPedidoDropi::Pending;
    $p->save();
    DropiPedido::whereKey($p->id)->update(['guia_impresa_at' => now(), 'sticker_path' => 'colombia/guias/tallas.pdf', 'corte_id' => $this->corteEnTrabajo->id]);

    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)
        ->set('codigo', 'ER-TALLAS')->call('escanear')
        ->set('codigo', 'ER-TAP')->call('escanear')->assertNotDispatched('empaque-completo')
        ->set('codigo', 'ER-TAP')->call('escanear')->assertDispatched('empaque-completo');

    expect($p->items()->pluck('cantidad_pickeada')->all())->toBe([1, 1]);
});

it('un pack «X 2 CAJAS» se escanea dos veces antes de completarse (27-nov-2026)', function () {
    $tapete = Producto::where('referencia', 'ER-TAP')->value('id');
    app(VincularProductoDropi::class)->aProducto('SKU-ER-TAP-X2', $tapete, null, ['variacion' => 'X 2 CAJAS']);
    app(SincronizarPedidosDropi::class)->importarPedidos([new PedidoDropiDTO(
        guia: 'ER-PACK', dropiOrdenId: 'O-ER-PACK', transportadora: 'X', tienda: 'T', vendedorNombre: 'Vendedora',
        vendedorIdentificacion: null, clienteNombre: 'Ana', clienteDoc: null, clienteTelefono: null,
        clienteDireccion: null, clienteCiudad: 'CALI', clienteDepto: null, estadoDropi: 'sin_estado',
        montoEsperadoProveedor: 60000, montoClienteFinal: null, gananciaVendedor: null, fleteTransportadora: null,
        items: [new ItemDropiDTO('SKU-ER-TAP-X2', 1, 60000, 'Tapete', 'X 2 CAJAS')],
        creadoAt: CarbonImmutable::parse('2026-11-24 08:00'),
    )]);
    $p = DropiPedido::where('guia', 'ER-PACK')->firstOrFail();
    $p->estado = EstadoPedidoDropi::Pending;
    $p->save();
    DropiPedido::whereKey($p->id)->update(['guia_impresa_at' => now(), 'sticker_path' => 'colombia/guias/pack.pdf', 'corte_id' => $this->corteEnTrabajo->id]);

    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)
        ->set('codigo', 'ER-PACK')->call('escanear')->assertSee('X 2 CAJAS · 2 u. c/u')->assertSee('×2')
        ->set('codigo', 'ER-TAP')->call('escanear')->assertNotDispatched('empaque-completo')
        ->set('codigo', 'ER-TAP')->call('escanear')->assertDispatched('empaque-completo');

    expect($p->items()->value('cantidad_pickeada'))->toBe(2)
        ->and($p->items()->value('cantidad'))->toBe(1);
});

it('«Dejar para después» manda el pedido al final de la fila y abre el siguiente (27-nov-2026)', function () {
    $a = erPedido('ER-A1', 'ER-VOL', '2026-11-24 08:00');
    $b = erPedido('ER-A2', 'ER-TAP', '2026-11-24 08:10');
    $c = erPedido('ER-A3', 'ER-VOL', '2026-11-24 08:20');
    foreach ([$a, $b, $c] as $i => $p) {
        DropiPedido::whereKey($p->id)->update(['orden_empaque' => 100 + $i]);
    }

    $this->actingAs($this->empacador);
    $lw = Livewire::test(EstacionEmpaque::class)
        ->call('siguientePedido')->assertSet('pedidoActivoId', $a->id)
        ->set('codigo', 'ER-VOL')->call('escanear')   // alcanzó a escanear algo
        ->call('dejarParaDespues')
        ->assertSet('pedidoActivoId', $b->id);       // sigue con el siguiente

    expect(app(ColaDeEmpaque::class)->pedidos($this->otro->id)->pluck('id')->all())->toBe([$c->id, $a->id])
        ->and(EmpaqueRegistro::where('pedido_id', $a->id)->value('estado')?->value ?? EmpaqueRegistro::where('pedido_id', $a->id)->value('estado'))->toBe('anulado')
        ->and((int) $a->items()->sum('cantidad_pickeada'))->toBe(0);

    // Vuelve a salir al final: o antes, escaneando su guía.
    $lw->call('cancelarPedido')->set('codigo', 'ER-A1')->call('escanear')->assertSet('pedidoActivoId', $a->id);
});

it('con todo escaneado, la guía sale al confirmar y no antes (15-dic-2026)', function () {
    $p = erPedido('ER-95', 'ER-VOL', '2026-11-24 09:00');
    DropiPedido::whereKey($p->id)->update(['sticker_path' => 'colombia/guias/er-95.pdf']);

    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)
        ->set('codigo', 'ER-95')->call('escanear')
        ->set('codigo', 'ER-VOL')->call('escanear')->assertNotDispatched('empaque-imprimir')
        ->call('confirmarYSiguiente')
        ->assertDispatched('empaque-imprimir', pedido: $p->id, origen: 'estacion');

    expect($p->fresh()->estado)->toBe(EstadoPedidoDropi::Empacado)
        ->and(EmpaqueRegistro::where('pedido_id', $p->id)->value('items_escaneados'))->toBe(1);
});

it('el sticker de la guía se sirve desde el ERP, se baja una sola vez y sólo para quien empaca', function () {
    \Illuminate\Support\Facades\Storage::fake('local');
    Http::fake(['*' => Http::response('%PDF-1.4 sticker', 200)]);
    $p = erPedido('ER-80', 'ER-VOL', '2026-11-24 09:00');
    $sin = erPedido('ER-81', 'ER-TAP', '2026-11-24 09:05');
    DropiPedido::whereKey($p->id)->update(['sticker_path' => 'colombia/guias/er-80.pdf']);

    $this->actingAs($this->empacador);
    $this->get(route('dropi.pedido.sticker', $p))->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        // La estación lo enmarca; el resto del ERP sigue sin dejarse enmarcar.
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    $this->get(route('dropi.pedido.sticker', $p))->assertOk();
    Http::assertSentCount(1);
    Http::assertSent(fn ($req) => str_ends_with($req->url(), '/colombia/guias/er-80.pdf'));

    $this->get(route('dropi.pedido.sticker', $sin))->assertNotFound()->assertHeader('X-Frame-Options', 'DENY');

    $this->actingAs(User::factory()->create());
    $this->get(route('dropi.pedido.sticker', $p))->assertForbidden();
});

it('si Dropi todavía no publica el sticker no se guarda nada y se puede reintentar', function () {
    \Illuminate\Support\Facades\Storage::fake('local');
    Http::fake(['*' => Http::sequence()->push('<Error>NoSuchKey</Error>', 403)->push('%PDF-1.4 ya', 200)]);
    $p = erPedido('ER-90', 'ER-VOL', '2026-11-24 09:00');
    DropiPedido::whereKey($p->id)->update(['sticker_path' => 'colombia/guias/er-90.pdf']);

    $this->actingAs($this->empacador);
    $this->get(route('dropi.pedido.sticker', $p))->assertNotFound();
    $this->get(route('dropi.pedido.sticker', $p))->assertOk();
});

it('la estación muestra el avance del corte en vivo: lo que falta arriba y lo empacado abajo (27-nov-2026)', function () {
    $a = erPedido('ER-AV1', 'ER-VOL', '2026-11-24 08:00');
    $b = erPedido('ER-AV2', 'ER-TAP', '2026-11-24 08:10');
    DropiPedido::whereIn('id', [$a->id, $b->id])->update(['lote_impresion_id' => \App\Modules\Dropi\Models\DropiLoteImpresion::value('id')]);

    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)->assertSeeLivewire(\App\Livewire\AvanceCorteEmpaque::class)
        ->set('codigo', 'ER-AV1')->call('escanear')
        ->set('codigo', 'ER-VOL')->call('escanear')
        ->call('confirmarYSiguiente');

    Livewire::test(\App\Livewire\AvanceCorteEmpaque::class)
        ->assertSee('wire:poll.5s', false)
        ->assertSeeText('1 de 2 empacados')
        ->assertSeeInOrder(['Por empacar · 1', 'ER-AV2', 'Empacados · 1', 'ER-AV1'])
        ->assertSee($this->empacador->name);
});

it('la estación va en dos columnas: el trabajo y el panel con Corte, Mis stickers y Equipo; sin la cola repetida (27-nov-2026)', function () {
    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)
        ->assertSeeHtml('class="estacion-layout"')
        ->assertSeeHtml('class="estacion-lateral"')
        ->assertSee(['📦 Corte', '🏷 Stickers · 0', '🏆 Equipo', 'Mis stickers de hoy (0)', 'Empacados hoy', '🔎 Buscar guía, orden o cliente'])
        ->assertDontSee('Cola de corte');
});

it('la búsqueda del corte dice si un pedido está empacado, por empacar o empacándose, y en qué puesto (27-nov-2026)', function () {
    $listo = erPedido('ER-SB1', 'ER-VOL', '2026-11-24 08:00');
    $falta1 = erPedido('ER-SB2', 'ER-TAP', '2026-11-24 08:10');
    $falta2 = erPedido('ER-SB3', 'ER-TAP', '2026-11-24 08:20');
    $lote = \App\Modules\Dropi\Models\DropiLoteImpresion::value('id');
    DropiPedido::whereIn('id', [$listo->id, $falta1->id, $falta2->id])->update(['lote_impresion_id' => $lote]);
    foreach ([$falta1, $falta2] as $i => $p) {
        DropiPedido::whereKey($p->id)->update(['orden_empaque' => 500 + $i]);
    }

    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)
        ->set('codigo', 'ER-SB1')->call('escanear')->set('codigo', 'ER-VOL')->call('escanear')->call('confirmarYSiguiente');
    // El que sigue (ER-SB2) quedó abierto por el empacador.

    $panel = Livewire::test(\App\Livewire\AvanceCorteEmpaque::class);
    $panel->set('buscar', 'ER-SB1')->assertSee(['✔ Empacado', $this->empacador->name]);
    $panel->set('buscar', 'ER-SB2')->assertSee(['📦 Empacando', $this->empacador->name]);
    $panel->set('buscar', 'ER-SB3')->assertSee(['⏳ Por empacar', '#2 en la fila']);
    $panel->set('buscar', 'NO-EXISTE')->assertSee('Ningún pedido con «NO-EXISTE»');

    // 1-dic-2026: lo que se encuentra por empacar trae «Empacar →» en el resultado
    //   (antes sólo decía dónde estaba); lo empacado, no.
    $resultado = fn (string $html) => \Illuminate\Support\Str::between($html, 'role="status"', '</div>'."\n".'    </div>');
    expect($resultado($panel->set('buscar', 'ER-SB3')->html()))->toContain("pedidoId: {$falta2->id}")->toContain('Empacar →');
    expect($resultado($panel->set('buscar', 'ER-SB1')->html()))->not->toContain("pedidoId: {$listo->id}");
});

it('escanear una guía ya empacada dice cuándo y quién, y deja reimprimir su guía (27-nov-2026)', function () {
    $p = erPedido('ER-RE1', 'ER-VOL', '2026-11-24 08:00');
    DropiPedido::whereKey($p->id)->update(['sticker_path' => 'colombia/guias/re1.pdf']);

    $this->actingAs($this->empacador);
    $estacion = Livewire::test(EstacionEmpaque::class)
        ->set('codigo', 'ER-RE1')->call('escanear')->set('codigo', 'ER-VOL')->call('escanear')->call('confirmarYSiguiente')
        ->set('codigo', 'ER-RE1')->call('escanear');

    expect($estacion->get('ultimoResultado')['tipo'])->toBe('ya_empacado')
        ->and($estacion->get('ultimoResultado')['mensaje'])->toContain('Ya está Empacado')->toContain('por ' . $this->empacador->name);
    $estacion->assertSee('🖨 Reimprimir guía')->assertSet('pedidoActivoId', null);
});

it('«Cancelar» en turno suelta el pedido y pausa: no se vuelve a abrir solo el mismo pedido (27-nov-2026)', function () {
    $a = erPedido('ER-CA1', 'ER-VOL', '2026-11-24 08:00');
    erPedido('ER-CA2', 'ER-VOL', '2026-11-24 09:00');

    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)
        ->call('siguientePedido')->assertSet('pedidoActivoId', $a->id)->assertSet('enTurno', true)
        ->call('cancelarPedido')
        ->assertSet('pedidoActivoId', null)->assertSet('enTurno', false)
        // El refresco de cada 3 s ya no lo vuelve a abrir.
        ->call('esperarPedido')->assertSet('pedidoActivoId', null)
        ->assertSee('▶ Empezar a empacar');

    expect(EmpaqueRegistro::where('pedido_id', $a->id)->value('estado'))->not->toBe('en_curso');
});

it('lo que quedó de cortes anteriores sale aparte, con cuántos y qué productos, y «Empacar →» lo abre en la estación (28-nov-2026)', function () {
    $lote = \App\Modules\Dropi\Models\DropiLoteImpresion::value('id');
    $v1 = erPedido('ER-Q1', 'ER-VOL', '2026-11-20 08:00');
    $v2 = erPedido('ER-Q2', 'ER-TAP', '2026-11-20 08:10');
    $v3 = erPedido('ER-Q3', 'ER-VOL', '2026-11-20 08:20');
    DropiPedido::whereIn('id', [$v1->id, $v2->id, $v3->id])->update(['lote_impresion_id' => $lote]);

    // Aracely genera dos cortes más: el del 20 deja de estar en trabajo con 3 pedidos sin empacar.
    foreach ([['2026-11-27', 1], ['2026-11-28', 1]] as [$fecha, $numero]) {
        $c = \App\Modules\Dropi\Models\DropiCorte::create(['fecha' => $fecha, 'numero' => $numero]);
        \App\Modules\Dropi\Models\DropiLoteImpresion::create([
            'corte_id' => $c->id, 'pedidos' => [], 'total' => 0, 'guias_pendientes' => 0,
            'estado' => \App\Modules\Dropi\Models\DropiLoteImpresion::LISTO,
        ]);
    }

    $this->actingAs($this->empacador);
    Livewire::test(\App\Livewire\AvanceCorteEmpaque::class)
        ->assertSeeText('Quedaron de cortes anteriores · 3')
        ->assertSeeText('2026-11-20 — Corte 1')
        ->assertSeeText('faltan 3 pedidos')
        ->assertSeeText('2× Volante (x), 1× Tapete (x)')
        ->assertSeeInOrder(['ER-Q1', 'Empacar →', 'ER-Q2', 'ER-Q3'])
        // 1-dic-2026: el refresco de cada 5 s ya no cierra el desplegable que alguien abrió.
        ->assertSeeHtml('wire:ignore.self')
        ->assertSee("empaque-abrir-pedido', { pedidoId: {$v2->id} }", false);

    // «Empacar →» abre ese pedido; con uno abierto sin nada escaneado, cambia
    //   al otro (30-nov-2026) y el que se suelta deja de estar en curso.
    Livewire::test(EstacionEmpaque::class)
        ->dispatch('empaque-abrir-pedido', pedidoId: $v1->id)
        ->assertSet('pedidoActivoId', $v1->id)
        ->dispatch('empaque-abrir-pedido', pedidoId: $v2->id)
        ->assertSet('pedidoActivoId', $v2->id);
    expect(EmpaqueRegistro::where('pedido_id', $v1->id)->where('estado', 'en_curso')->exists())->toBeFalse();

    // Empacándose, ya no ofrece «Empacar →» para ese pedido.
    Livewire::test(\App\Livewire\AvanceCorteEmpaque::class)
        ->assertDontSee("empaque-abrir-pedido', { pedidoId: {$v2->id} }", false)
        ->assertSee("empaque-abrir-pedido', { pedidoId: {$v1->id} }", false);
});

it('un corte anterior de hace más de 15 días ya no se lista (28-nov-2026)', function () {
    $this->corteEnTrabajo->update(['fecha' => now()->subDays(20)->toDateString()]);
    $p = erPedido('ER-Q9', 'ER-VOL', '2026-11-01 08:00');
    DropiPedido::whereKey($p->id)->update(['lote_impresion_id' => \App\Modules\Dropi\Models\DropiLoteImpresion::value('id')]);
    foreach ([['2026-11-27', 1], ['2026-11-28', 1]] as [$fecha, $numero]) {
        $c = \App\Modules\Dropi\Models\DropiCorte::create(['fecha' => $fecha, 'numero' => $numero]);
        \App\Modules\Dropi\Models\DropiLoteImpresion::create([
            'corte_id' => $c->id, 'pedidos' => [], 'total' => 0, 'guias_pendientes' => 0,
            'estado' => \App\Modules\Dropi\Models\DropiLoteImpresion::LISTO,
        ]);
    }

    $this->actingAs($this->empacador);
    Livewire::test(\App\Livewire\AvanceCorteEmpaque::class)->assertDontSeeText('Quedaron de cortes anteriores');
});

it('«Empacar →» con productos ya escaneados en el abierto: el primer toque avisa y el segundo cambia, sin perder el lugar en la pila (30-nov-2026)', function () {
    $a = erPedido('ER-CB1', 'ER-VOL', '2026-11-24 08:00');
    $b = erPedido('ER-CB2', 'ER-TAP', '2026-11-24 09:00');
    // Dos unidades: un escaneo no lo completa (si no, se confirmaría solo).
    $a->items()->update(['cantidad' => 2]);
    $orden = DropiPedido::whereKey($a->id)->value('orden_empaque');

    $this->actingAs($this->empacador);
    $estacion = Livewire::test(EstacionEmpaque::class)
        ->dispatch('empaque-abrir-pedido', pedidoId: $a->id)->assertSet('pedidoActivoId', $a->id)
        ->set('codigo', 'ER-VOL')->call('escanear');
    expect((int) $a->items()->sum('cantidad_pickeada'))->toBe(1);

    $estacion->dispatch('empaque-abrir-pedido', pedidoId: $b->id)
        ->assertSet('pedidoActivoId', $a->id)
        ->assertDispatched('empaque-scan', sonido: 'warn', mensaje: 'Tienes 1 producto escaneado en la guía ER-CB1. Toca «Empacar →» otra vez para dejarlo y abrir ER-CB2.');

    $estacion->dispatch('empaque-abrir-pedido', pedidoId: $b->id)->assertSet('pedidoActivoId', $b->id);

    // El que se soltó: sin empaque en curso, lo escaneado en cero y en el mismo lugar de la pila.
    expect(EmpaqueRegistro::where('pedido_id', $a->id)->where('estado', 'en_curso')->exists())->toBeFalse()
        ->and((int) $a->items()->sum('cantidad_pickeada'))->toBe(0)
        ->and(DropiPedido::whereKey($a->id)->value('orden_empaque'))->toBe($orden);
});

it('«Empacar →» hacia un pedido que empaca otro operario no suelta el tuyo (30-nov-2026)', function () {
    $mio = erPedido('ER-CC1', 'ER-VOL', '2026-11-24 08:00');
    $ajeno = erPedido('ER-CC2', 'ER-TAP', '2026-11-24 09:00');

    $this->actingAs($this->otro);
    Livewire::test(EstacionEmpaque::class)->dispatch('empaque-abrir-pedido', pedidoId: $ajeno->id)->assertSet('pedidoActivoId', $ajeno->id);

    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)
        ->dispatch('empaque-abrir-pedido', pedidoId: $mio->id)->assertSet('pedidoActivoId', $mio->id)
        ->dispatch('empaque-abrir-pedido', pedidoId: $ajeno->id)
        ->assertSet('pedidoActivoId', $mio->id)
        ->assertDispatched('empaque-scan', sonido: 'error', mensaje: 'Pedido ER-CC2 lo está empacando otro operario.');

    expect(EmpaqueRegistro::where('pedido_id', $mio->id)->where('estado', 'en_curso')->value('operario_id'))->toBe($this->empacador->id);
});

it('el avance lista todos los por empacar de cada corte en su caja; la búsqueda los filtra (1-dic-2026)', function () {
    $lote = \App\Modules\Dropi\Models\DropiLoteImpresion::value('id');
    foreach (range(1, 23) as $i) {
        $p = erPedido(sprintf('ER-L%02d', $i), 'ER-VOL', '2026-11-24 08:' . sprintf('%02d', $i));
        DropiPedido::whereKey($p->id)->update(['lote_impresion_id' => $lote, 'orden_empaque' => $i]);
    }

    $this->actingAs($this->empacador);
    Livewire::test(\App\Livewire\AvanceCorteEmpaque::class)
        ->assertSeeText('Por empacar · 23')
        ->assertSeeText('ER-L01')
        ->assertSeeText('ER-L21')
        ->assertSeeText('ER-L23')
        ->assertDontSeeText('más en la pila')
        ->set('buscar', 'ER-L22')
        ->assertSee("Empacar →", false)
        ->assertSeeText('ER-L22')
        ->assertDontSeeText('ER-L21');
});

it('«🎯 Empacar solo» un producto: «Siguiente» sólo abre pedidos que lo llevan, hasta quitarlo (30-nov-2026)', function () {
    $tapete = erPedido('ER-SP1', 'ER-TAP', '2026-11-24 08:00');
    $volante1 = erPedido('ER-SP2', 'ER-VOL', '2026-11-24 09:00');
    $volante2 = erPedido('ER-SP3', 'ER-VOL', '2026-11-24 10:00');
    // Impresos desde el ERP, con su lugar en la pila: el tapete primero.
    foreach ([$tapete, $volante1, $volante2] as $i => $p) {
        DropiPedido::whereKey($p->id)->update(['orden_empaque' => $i + 1]);
    }
    $idVolante = Producto::where('referencia', 'ER-VOL')->value('id');

    $this->actingAs($this->empacador);
    $estacion = Livewire::test(EstacionEmpaque::class);
    expect($estacion->instance()->productosEnCola()->firstWhere('id', $idVolante)['pedidos'])->toBe(2);

    $estacion->call('filtrarProducto', $idVolante)->assertSee('🎯 Empacar solo')
        ->call('siguientePedido')->assertSet('pedidoActivoId', $volante1->id)
        ->call('dejarParaDespues')->call('siguientePedido')->assertSet('pedidoActivoId', $volante2->id);
    expect(session('empaque.solo_producto'))->toBe($idVolante);

    // Se acaban los volantes: el siguiente es el tapete, el filtro se quita solo y se avisa (30-nov-2026).
    DropiPedido::whereKey($volante1->id)->update(['estado' => EstadoPedidoDropi::Empacado->value]);
    $estacion->call('cancelarPedido');
    DropiPedido::whereKey($volante2->id)->update(['estado' => EstadoPedidoDropi::Empacado->value]);
    $estacion->call('siguientePedido')
        ->assertSet('pedidoActivoId', $tapete->id)->assertSet('soloProducto', null)
        ->assertDispatched('empaque-scan', fn ($evento, $p) => str_contains($p['mensaje'], 'Se acabaron los pedidos de Volante: sigo con la pila completa.'));
    expect(session('empaque.solo_producto'))->toBeNull();
});

it('escoger un producto con un pedido abierto que no lo lleva cambia a uno que sí (30-nov-2026)', function () {
    $tapete = erPedido('ER-SQ1', 'ER-TAP', '2026-11-24 08:00');
    $volante = erPedido('ER-SQ2', 'ER-VOL', '2026-11-24 09:00');
    foreach ([$tapete, $volante] as $i => $p) {
        DropiPedido::whereKey($p->id)->update(['orden_empaque' => $i + 1]);
    }

    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)
        ->call('siguientePedido')->assertSet('pedidoActivoId', $tapete->id)
        ->call('filtrarProducto', Producto::where('referencia', 'ER-VOL')->value('id'))
        ->assertSet('pedidoActivoId', $volante->id);

    expect(EmpaqueRegistro::where('pedido_id', $tapete->id)->where('estado', 'en_curso')->exists())->toBeFalse();
});

it('al cerrar la pestaña el pedido abierto queda libre, y nadie suelta el de otro (1-dic-2026)', function () {
    $p = erPedido('ER-CT1', 'ER-VOL', '2026-11-24 08:00');

    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)
        ->set('codigo', 'ER-CT1')->call('escanear')
        ->set('codigo', 'ER-VOL')->call('escanear')
        // La vista lleva el aviso que el navegador manda al cerrar.
        // @js escapa las barras de la URL.
        ->assertSeeHtml(str_replace('/', '\/', route('dropi.empaque.soltar')));
    $abierto = fn () => EmpaqueRegistro::where('pedido_id', $p->id)->where('estado', 'en_curso')->count();
    expect($abierto())->toBe(1)
        ->and((int) \App\Modules\Dropi\Models\DropiPedidoItem::where('pedido_id', $p->id)->sum('cantidad_pickeada'))->toBe(1);

    // Otro usuario no puede soltar el pedido de quien lo empaca.
    $this->actingAs($this->otro)->post(route('dropi.empaque.soltar'), ['pedido_id' => $p->id])->assertNoContent();
    expect($abierto())->toBe(1);

    // El aviso de quien lo tenía, al cerrar la pestaña: queda libre y lo escaneado
    //   se conserva (7-dic-2026: lo que ya va en la bolsa no se vuelve a escanear).
    $this->actingAs($this->empacador)->post(route('dropi.empaque.soltar'), ['pedido_id' => $p->id])->assertNoContent();
    expect($abierto())->toBe(0)
        ->and(EmpaqueRegistro::where('pedido_id', $p->id)->value('estado')->value)->toBe('anulado')
        ->and((int) \App\Modules\Dropi\Models\DropiPedidoItem::where('pedido_id', $p->id)->sum('cantidad_pickeada'))->toBe(1);

    // Otro empacador ya lo puede abrir, y sigue donde iba.
    $this->actingAs($this->otro);
    Livewire::test(EstacionEmpaque::class)->set('codigo', 'ER-CT1')->call('escanear')->assertSet('pedidoActivoId', $p->id)
        ->assertSee('van 1 de 1');
});

it('un pedido soltado a medias no vuelve a salir en cero: al recargar sigue donde iba y avisa que ya se empezó (7-dic-2026, pedido 10808)', function () {
    $p = erPedido('ER-MD1', 'ER-VOL', '2026-11-24 08:00');
    $p->items()->update(['cantidad' => 2]); // «lagarto x2»: dos unidades en la línea
    $pickeado = fn () => (int) \App\Modules\Dropi\Models\DropiPedidoItem::where('pedido_id', $p->id)->sum('cantidad_pickeada');
    $this->actingAs($this->empacador);

    // Se abre, va 1 de 2 en la bolsa y la pestaña se recarga.
    Livewire::test(EstacionEmpaque::class)->set('codigo', 'ER-MD1')->call('escanear')->set('codigo', 'ER-VOL')->call('escanear');
    $this->post(route('dropi.empaque.soltar'), ['pedido_id' => $p->id])->assertNoContent();
    expect($pickeado())->toBe(1);

    // Vuelve a salir por ser el primero de la pila: en 1 de 2, con el aviso, y basta escanear el que falta.
    $estacion = Livewire::test(EstacionEmpaque::class)->call('siguientePedido')
        ->assertSet('pedidoActivoId', $p->id)
        ->assertSet('ultimoResultado.sonido', 'warn')
        ->assertSee('Ya se había empezado')
        ->assertSee('van 1 de 2');
    expect($pickeado())->toBe(1)
        ->and(EmpaqueRegistro::where('pedido_id', $p->id)->where('estado', 'en_curso')->value('items_escaneados'))->toBe(1);
    $estacion->set('codigo', 'ER-VOL')->call('escanear')->assertSet('ultimoResultado.tipo', 'variante_marcada');
    expect($pickeado())->toBe(2);
});

it('soltarlo a propósito para abrir otro sí lo deja en cero, pero al volver avisa que ya se había empezado (7-dic-2026)', function () {
    $a = erPedido('ER-MD2', 'ER-VOL', '2026-11-24 08:00');
    $a->items()->update(['cantidad' => 2]);
    $b = erPedido('ER-MD3', 'ER-TAP', '2026-11-24 08:05');
    $this->actingAs($this->empacador);

    // 1 de 2 en el primero y se cambia al otro (el segundo toque confirma el cambio).
    Livewire::test(EstacionEmpaque::class)->set('codigo', 'ER-MD2')->call('escanear')->set('codigo', 'ER-VOL')->call('escanear')
        ->call('abrirPedido', $b->id)->call('abrirPedido', $b->id)
        ->assertSet('pedidoActivoId', $b->id);
    expect((int) \App\Modules\Dropi\Models\DropiPedidoItem::where('pedido_id', $a->id)->sum('cantidad_pickeada'))->toBe(0);

    // Al volver al primero: en cero, con el aviso de revisar si ya hay una bolsa.
    $this->actingAs($this->otro);
    Livewire::test(EstacionEmpaque::class)->set('codigo', 'ER-MD2')->call('escanear')
        ->assertSet('pedidoActivoId', $a->id)
        ->assertSet('ultimoResultado.sonido', 'warn')
        ->assertSee('1 de 2) y se soltó');

    // Un pedido que nadie había empezado abre sin aviso.
    $c = erPedido('ER-MD4', 'ER-TAP', '2026-11-24 08:10');
    Livewire::test(EstacionEmpaque::class)->set('codigo', 'ER-MD4')->call('escanear')
        ->assertSet('ultimoResultado.sonido', 'ok')
        ->assertDontSee('Ya se había empezado');
});

it('«Lo que no salió del corte» lista lo que falta del corte con su porqué, aparte del empaque, y se baja en PDF y Excel (1-dic-2026)', function () {
    $impreso = erPedido('ER-NS1', 'ER-VOL', '2026-11-24 08:00');
    $sinImprimir = erPedido('ER-NS2', 'ER-TAP', '2026-11-24 08:10', impreso: false);
    $sinGuia = erPedido('ER-NS3', 'ER-VOL', '2026-11-24 08:20');
    DropiPedido::whereKey($sinGuia->id)->update(['guia' => $sinGuia->dropi_orden_id]);
    $sinStock = erPedido('ER-NS4', 'ER-TAP', '2026-11-24 08:30');
    DropiPedido::whereKey($sinStock->id)->update(['estado' => EstadoPedidoDropi::PendienteInventario->value]);
    $cancelado = erPedido('ER-NS5', 'ER-VOL', '2026-11-24 08:40');
    DropiPedido::whereKey($cancelado->id)->update(['estado' => EstadoPedidoDropi::CanceladoDropi->value]);
    $sinVincular = erPedido('ER-NS6', 'ER-VOL', '2026-11-24 08:50');
    \App\Modules\Dropi\Models\DropiPedidoItem::where('pedido_id', $sinVincular->id)->update(['producto_id' => null, 'variante_id' => null]);
    $empacado = erPedido('ER-NS7', 'ER-VOL', '2026-11-24 09:00');
    DropiPedido::whereKey($empacado->id)->update(['estado' => EstadoPedidoDropi::Empacado->value]);

    $ns = app(\App\Modules\Dropi\Support\NoSalioDelCorte::class)->delCorte($this->corteEnTrabajo->id);
    $motivo = fn (DropiPedido $p) => $ns['filas']->firstWhere('id', $p->id)['motivo'] ?? null;
    expect($ns['filas'])->toHaveCount(6)
        ->and($motivo($empacado))->toBeNull()
        ->and($motivo($impreso))->toBe('Impreso, sin empacar')
        ->and($motivo($sinImprimir))->toBe('Sin imprimir')
        ->and($motivo($sinGuia))->toBe('Sin guía de la transportadora')
        ->and($motivo($sinStock))->toBe('Sin stock en el ERP')
        ->and($motivo($cancelado))->toBe('Cancelado en Dropi')
        ->and($motivo($sinVincular))->toBe('Producto sin vincular al ERP')
        ->and($ns['filas']->firstWhere('id', $sinGuia->id)['guia'])->toBeNull()
        ->and($ns['filas']->firstWhere('id', $impreso->id)['productos'])->toContain('Volante');

    // En la estación es otra pestaña arriba: el empaque sólo se oculta.
    $this->actingAs($this->empacador);
    $estacion = Livewire::test(EstacionEmpaque::class)
        ->assertSee(['📦 Empaque', '🧾 Lo que no salió del corte'])
        ->assertDontSee('Por qué no salió')
        ->call('verPestana', 'no_salio')
        ->assertSee(['Por qué no salió', 'Impreso, sin empacar', 'Producto sin vincular al ERP', 'ER-NS1', 'no salieron 6'])
        ->assertDontSee('ER-NS7');
    // «Empacar →» desde el informe vuelve al empaque con ese pedido abierto.
    $estacion->call('empacarDesdeInforme', $impreso->id)->assertSet('pestana', 'empaque')->assertSet('pedidoActivoId', $impreso->id);

    $this->get(route('dropi.no-salio.pdf', $this->corteEnTrabajo->id))->assertOk()->assertHeader('content-type', 'application/pdf');
    $this->get(route('dropi.no-salio.excel', $this->corteEnTrabajo->id))->assertOk()->assertDownload();
});

it('«📌 Empacar solo este corte»: «Siguiente» se queda en el corte escogido aunque haya uno más nuevo, hasta quitarlo o acabarlo (1-dic-2026)', function () {
    $c1a = erPedido('ER-PC1', 'ER-VOL', '2026-11-24 08:00');
    $c1b = erPedido('ER-PC2', 'ER-TAP', '2026-11-24 08:10');
    $c2a = erPedido('ER-PC3', 'ER-VOL', '2026-11-24 09:00');
    $corte2 = \App\Modules\Dropi\Models\DropiCorte::create(['fecha' => '2026-11-21', 'numero' => 1]);
    \App\Modules\Dropi\Models\DropiLoteImpresion::create([
        'corte_id' => $corte2->id, 'pedidos' => [], 'total' => 0, 'guias_pendientes' => 0,
        'estado' => \App\Modules\Dropi\Models\DropiLoteImpresion::LISTO,
    ]);
    DropiPedido::whereKey($c2a->id)->update(['corte_id' => $corte2->id]);
    foreach ([$c1a, $c1b, $c2a] as $i => $p) {
        DropiPedido::whereKey($p->id)->update(['orden_empaque' => $i + 1, 'lote_impresion_id' => \App\Modules\Dropi\Models\DropiLoteImpresion::where('corte_id', $p->fresh()->corte_id)->value('id')]);
    }
    $this->actingAs($this->empacador);

    // Sin escoger, el corte más nuevo va primero (1-dic-2026).
    Livewire::test(EstacionEmpaque::class)->call('siguientePedido')->assertSet('pedidoActivoId', $c2a->id)->call('cancelarPedido');

    // El botón de cada corte en el panel «Corte».
    Livewire::test(\App\Livewire\AvanceCorteEmpaque::class)
        ->assertSee("empaque-solo-corte', { corteId: {$this->corteEnTrabajo->id} }", false)
        ->assertSeeText('Empacar solo este corte');

    // Con el corte 1 escogido, «Siguiente» se queda en el 1.
    $estacion = Livewire::test(EstacionEmpaque::class)
        ->dispatch('empaque-solo-corte', corteId: $this->corteEnTrabajo->id)
        ->assertSet('soloCorte', $this->corteEnTrabajo->id)
        ->assertSeeText('Empacando solo ' . $this->corteEnTrabajo->etiqueta())
        ->call('siguientePedido')->assertSet('pedidoActivoId', $c1a->id);
    expect(session(EstacionEmpaque::SOLO_CORTE))->toBe($this->corteEnTrabajo->id);
    Livewire::test(\App\Livewire\AvanceCorteEmpaque::class)->assertSeeText('Empacando solo este corte');

    // Sobrevive a recargar la página.
    DropiPedido::whereKey($c1a->id)->update(['estado' => EstadoPedidoDropi::Empacado->value]);
    $estacion->call('cancelarPedido');
    Livewire::test(EstacionEmpaque::class)->assertSet('soloCorte', $this->corteEnTrabajo->id)
        ->call('siguientePedido')->assertSet('pedidoActivoId', $c1b->id)
        ->call('cancelarPedido');

    // Se acaba el corte 1: se quita solo, avisa y sigue con el 2.
    DropiPedido::whereKey($c1b->id)->update(['estado' => EstadoPedidoDropi::Empacado->value]);
    Livewire::test(EstacionEmpaque::class)->call('siguientePedido')
        ->assertSet('pedidoActivoId', $c2a->id)->assertSet('soloCorte', null)
        ->assertDispatched('empaque-scan', fn ($evento, $p) => str_contains($p['mensaje'], 'Se acabó ' . $this->corteEnTrabajo->etiqueta() . ': sigo con la pila completa.'));
    expect(session(EstacionEmpaque::SOLO_CORTE))->toBeNull();
});

it('escoger un corte con un pedido abierto de otro corte cambia a uno del corte escogido (1-dic-2026)', function () {
    $viejo = erPedido('ER-PD1', 'ER-VOL', '2026-11-24 08:00');
    $nuevo = erPedido('ER-PD2', 'ER-TAP', '2026-11-24 09:00');
    $corte2 = \App\Modules\Dropi\Models\DropiCorte::create(['fecha' => '2026-11-21', 'numero' => 1]);
    \App\Modules\Dropi\Models\DropiLoteImpresion::create([
        'corte_id' => $corte2->id, 'pedidos' => [], 'total' => 0, 'guias_pendientes' => 0,
        'estado' => \App\Modules\Dropi\Models\DropiLoteImpresion::LISTO,
    ]);
    DropiPedido::whereKey($nuevo->id)->update(['corte_id' => $corte2->id]);
    $this->actingAs($this->empacador);

    Livewire::test(EstacionEmpaque::class)
        ->call('siguientePedido')->assertSet('pedidoActivoId', $nuevo->id)
        ->call('filtrarCorte', $this->corteEnTrabajo->id)
        ->assertSet('pedidoActivoId', $viejo->id)
        ->call('filtrarCorte', null)->assertSet('soloCorte', null);

    expect(EmpaqueRegistro::where('pedido_id', $nuevo->id)->where('estado', 'en_curso')->exists())->toBeFalse();
});

it('la estación ya no tiene «Cancelar»: para soltar un pedido queda «Dejar para después» (1-dic-2026)', function () {
    $p = erPedido('ER-SC1', 'ER-VOL', '2026-11-24 08:00');
    $this->actingAs($this->empacador);

    Livewire::test(EstacionEmpaque::class)
        ->call('siguientePedido')->assertSet('pedidoActivoId', $p->id)
        ->assertDontSee('wire:click="cancelarPedido"', false)
        ->assertSee('wire:click="dejarParaDespues"', false)
        ->assertSeeText('Dejar para después');
});

/** Detalle de Dropi con dos zapatos (el caso del video del 2-dic-2026). */
function erDetalleZapatos(int $cantGris = 1): array
{
    $linea = fn (int $varId, string $color, int $cant) => [
        'quantity' => $cant, 'supplier_price' => 14500, 'product_id' => 1937178,
        'product' => ['sku' => 'AND2512-45', 'name' => 'Zapato suela en goma AND2512-45'],
        'variation_id' => $varId, 'variation' => ['id' => $varId, 'attribute_values' => [['value' => '20-21'], ['value' => $color]]],
    ];

    return [
        'id' => 98922803, 'status' => 'GUIA_GENERADA', 'shipping_guide' => '064109483294', 'shipping_company' => 'ENVIA',
        'created_at' => '2026-11-30T09:32:00', 'name' => 'Adelfa', 'surname' => 'Castañeda', 'notes' => 'GRIS Y AZUL OSCURO TALLA 20-21',
        'orderdetails' => [$linea(1749088, 'AZUL-OSCURO', 1), $linea(1749091, 'GRIS', $cantGris)], 'history' => [],
    ];
}

/** Un pedido sin empacar del corte con los dos zapatos, como lo trae el sync de Dropi. */
function erPedidoZapatos(): DropiPedido
{
    $p = erPedido('ER-ZAP', 'ER-VOL', '2026-11-24 08:00');
    $items = app(\App\Modules\Dropi\Services\MapearPedidoDropiWeb::class)->desdeDetalle(erDetalleZapatos())->items;
    \App\Modules\Dropi\Models\DropiPedidoItem::where('pedido_id', $p->id)->forceDelete();
    foreach ($items as $i) {
        \App\Modules\Dropi\Models\DropiPedidoItem::create([
            'pedido_id' => $p->id, 'sku_dropi' => $i->skuDropi, 'producto_nombre' => $i->productoNombre,
            'variacion' => $i->variacion, 'cantidad' => $i->cantidad, 'precio_proveedor_unit' => $i->precioProveedorUnit,
        ]);
    }

    return $p->fresh();
}

it('«Lo que no salió del corte» pone un producto por renglón con el total: dos zapatos no se leen como uno (2-dic-2026)', function () {
    $p = erPedidoZapatos();

    $fila = app(\App\Modules\Dropi\Support\NoSalioDelCorte::class)->delCorte($this->corteEnTrabajo->id)['filas']->firstWhere('id', $p->id);
    expect($fila['unidades'])->toBe(2)
        ->and(collect($fila['items'])->pluck('variacion')->all())->toBe(['20-21 / AZUL-OSCURO', '20-21 / GRIS']);

    $this->actingAs($this->empacador);
    Livewire::test(EstacionEmpaque::class)->call('verPestana', 'no_salio')
        ->assertSeeText('2 productos · 2 unidades')
        ->assertSeeText('· 20-21 / AZUL-OSCURO')
        ->assertSeeText('· 20-21 / GRIS');
});

it('la lupa 🔍 muestra el pedido del ERP y de Dropi con las notas, y avisa si no coinciden (2-dic-2026)', function () {
    $p = erPedidoZapatos();
    $this->actingAs($this->empacador);

    // Coinciden: dos zapatos en los dos lados, con la nota de la clienta.
    test()->partialMock(\App\Modules\Dropi\Clients\DropiWebClient::class, fn ($m) => $m->shouldReceive('pedidoDetalle')->andReturn(erDetalleZapatos()));
    Livewire::test(EstacionEmpaque::class)->call('verPestana', 'no_salio')
        ->mountAction('verPedido', ['pedido' => $p->id])
        ->assertMountedActionModalSee('GRIS Y AZUL OSCURO TALLA 20-21')
        ->assertMountedActionModalSee('El ERP y Dropi coinciden: 2 unidades')
        ->assertMountedActionModalSee('En Dropi ahora · 2 productos · 2 unidades');

    // En Dropi ahora son dos grises: lo dice en rojo.
    test()->partialMock(\App\Modules\Dropi\Clients\DropiWebClient::class, fn ($m) => $m->shouldReceive('pedidoDetalle')->andReturn(erDetalleZapatos(cantGris: 2)));
    Livewire::test(EstacionEmpaque::class)->call('verPestana', 'no_salio')
        ->mountAction('verPedido', ['pedido' => $p->id])
        ->assertMountedActionModalSee('El ERP y Dropi NO coinciden')
        ->assertMountedActionModalSee('En Dropi ahora · 2 productos · 3 unidades');

    // Dropi no responde: igual muestra lo del ERP.
    test()->partialMock(\App\Modules\Dropi\Clients\DropiWebClient::class, fn ($m) => $m->shouldReceive('pedidoDetalle')->andThrow(new RuntimeException('cURL error 28: timeout')));
    Livewire::test(EstacionEmpaque::class)->call('verPestana', 'no_salio')
        ->mountAction('verPedido', ['pedido' => $p->id])
        ->assertMountedActionModalSee('No se pudo consultar Dropi')
        ->assertMountedActionModalSee('En el ERP · 2 productos · 2 unidades');

    // Sólo leyó: el pedido sigue igual.
    expect((int) $p->fresh()->items()->sum('cantidad'))->toBe(2);
});

it('escanear un pedido que no se empaca dice por qué y no revienta la pantalla (9-dic-2026)', function () {
    // Video de bodega: la guía 36397408313, «Gestionado en Dropi» desde el arranque,
    //   salía con «Error al cargar la página» (transición inválida → alistando).
    $this->actingAs($this->empacador);
    $estados = [
        'ER-GES' => EstadoPedidoDropi::GestionadoEnDropi,
        'ER-CAN' => EstadoPedidoDropi::CanceladoGb,
        'ER-DEV' => EstadoPedidoDropi::DevolucionEnCamino,
    ];
    foreach ($estados as $guia => $estado) {
        $p = erPedido($guia, 'ER-VOL', '2026-11-30 08:00');
        DropiPedido::whereKey($p->id)->update(['estado' => $estado->value]);

        Livewire::test(EstacionEmpaque::class)
            ->set('codigo', $guia)
            ->call('escanear')
            ->assertSet('pedidoActivoId', null)
            ->assertSet('ultimoResultado.tipo', 'error')
            ->assertSet('ultimoResultado.mensaje', "Pedido {$guia} está «{$estado->label()}»: no se empaca aquí. Si sí va a salir, avísale a Samuel.");

        // Nada cambió: ni estado ni registro de empaque.
        expect($p->fresh()->estado)->toBe($estado)
            ->and(EmpaqueRegistro::where('pedido_id', $p->id)->exists())->toBeFalse();
    }

    // Un pedido normal se sigue abriendo.
    $ok = erPedido('ER-OK', 'ER-VOL', '2026-11-30 09:00');
    Livewire::test(EstacionEmpaque::class)->set('codigo', 'ER-OK')->call('escanear')
        ->assertSet('pedidoActivoId', $ok->id)
        ->assertSet('ultimoResultado.tipo', 'pedido_abierto');
});
