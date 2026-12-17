<?php

/**
 * Imprimir en lote lo que no salió (WhatsApp de la señora Lahida, 2/3-dic-2026):
 * «Lo que no salió del corte» muestra lo pendiente de todos los cortes, se filtra
 * por producto, y las guías marcadas salen en un solo PDF, sin tocar la pila.
 */

use App\Models\User;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiLoteImpresion;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Services\ImprimirGuiasDropi;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Support\NoSalioDelCorte;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    config()->set('dropi.web.stickers_url', 'https://stickers.test');
    $this->corte1 = DropiCorte::create(['fecha' => now()->subDay()->toDateString(), 'numero' => 1]);
    $this->corte2 = DropiCorte::create(['fecha' => now()->toDateString(), 'numero' => 1]);
    $this->lote = DropiLoteImpresion::create([
        'corte_id' => $this->corte2->id, 'pedidos' => [], 'total' => 0, 'guias_pendientes' => 0,
        'estado' => DropiLoteImpresion::LISTO,
    ]);
});

/** Un PDF de una página con el ancho dado, para reconocer cada sticker en el resultado. */
function gvSticker(int $ancho): string
{
    $f = new \FPDF('P', 'mm', [$ancho, 150]);
    $f->AddPage();

    return $f->Output('S');
}

function gvPedido(DropiCorte $corte, string $orden, string $sku, EstadoPedidoDropi $estado = EstadoPedidoDropi::Pending, ?string $sticker = 'si'): DropiPedido
{
    $p = DropiPedido::create([
        'corte_id' => $corte->id, 'guia' => "0641094{$orden}", 'dropi_orden_id' => $orden, 'transportadora' => 'INTERRAPIDISIMO',
        'cliente_nombre' => 'Ana Pérez', 'monto_esperado_proveedor' => 1000, 'dropi_creado_at' => now()->subDay(),
    ]);
    $p->items()->create(['sku_dropi' => $sku, 'producto_nombre' => "Producto {$sku}", 'cantidad' => 1, 'precio_proveedor_unit' => 1000]);
    DropiPedido::whereKey($p->id)->update([
        'estado' => $estado->value,
        'sticker_path' => $sticker ? "stickers/{$orden}.pdf" : null,
    ]);

    return $p->fresh();
}

it('«Todos los cortes» trae lo pendiente de cualquier corte, sin lo cancelado ni lo ya empacado', function () {
    $viejo = gvPedido($this->corte1, '880001', 'A');
    $hoy = gvPedido($this->corte2, '880002', 'B', EstadoPedidoDropi::PendienteInventario);
    $cancelado = gvPedido($this->corte1, '880003', 'A', EstadoPedidoDropi::CanceladoDropi);
    $empacado = gvPedido($this->corte2, '880004', 'A', EstadoPedidoDropi::Empacado);

    $ns = app(NoSalioDelCorte::class)->delCorte(NoSalioDelCorte::TODOS);
    $ids = $ns['filas']->pluck('id')->all();

    expect($ids)->toContain($viejo->id, $hoy->id)
        ->not->toContain($cancelado->id)
        ->not->toContain($empacado->id)
        ->and($ns['filas']->firstWhere('id', $viejo->id)['corte'])->toBe($this->corte1->etiqueta())
        ->and($ns['filas']->firstWhere('id', $viejo->id)['imprimible'])->toBeTrue();
});

it('sin sticker de Dropi el pedido sale en la lista pero no se puede marcar para imprimir', function () {
    $sin = gvPedido($this->corte2, '880010', 'A', sticker: null);

    $fila = app(NoSalioDelCorte::class)->delCorte(NoSalioDelCorte::TODOS)['filas']->firstWhere('id', $sin->id);

    expect($fila)->not->toBeNull()
        ->and($fila['imprimible'])->toBeFalse();
});

it('el filtro por producto lista los productos con cuántos pedidos tienen, el de más pedidos primero', function () {
    gvPedido($this->corte1, '880020', 'A');
    gvPedido($this->corte2, '880021', 'A');
    gvPedido($this->corte2, '880022', 'B');

    $filas = app(NoSalioDelCorte::class)->delCorte(NoSalioDelCorte::TODOS)['filas'];
    $productos = NoSalioDelCorte::productosDe($filas);

    expect(array_values($productos))->toBe(['Producto A (2 pedidos)', 'Producto B (1 pedido)']);

    $llaveA = array_key_first($productos);
    $soloA = $filas->filter(fn ($f) => collect($f['items'])->contains('llave', $llaveA));
    expect($soloA)->toHaveCount(2);
});

it('si en Dropi se llama distinto, lo dice en la lista y en el filtro; si se llama igual, no lo repite (16-dic-2026)', function () {
    $bici = Producto::create(['referencia' => 'GV-BICI', 'nombre' => 'Bicicleta de equilibrio infantil', 'desglose_stock' => false, 'activo' => true]);
    $tapete = Producto::create(['referencia' => 'GV-TAP', 'nombre' => 'Tapete Didáctico', 'desglose_stock' => false, 'activo' => true]);
    $distinto = gvPedido($this->corte1, '880060', 'A');
    $distinto->items()->update(['producto_id' => $bici->id, 'producto_nombre' => 'triciclo  infantil', 'variacion' => 'cafe']);
    $igual = gvPedido($this->corte1, '880061', 'B');
    $igual->items()->update(['producto_id' => $tapete->id, 'producto_nombre' => 'TAPETE  DIDACTICO']);
    $combo = gvPedido($this->corte1, '880062', 'C');
    $linea = $combo->items()->first();
    $linea->forceFill(['es_combo' => true, 'producto_nombre' => 'COMBO GIMNASIO + TAPETE'])->save();
    $combo->items()->create(['sku_dropi' => 'PZ-1', 'combo_de_id' => $linea->id, 'producto_id' => $tapete->id, 'producto_nombre' => 'Tapete Didáctico', 'cantidad' => 1, 'precio_proveedor_unit' => 1000]);

    $filas = app(NoSalioDelCorte::class)->delCorte($this->corte1->id)['filas']->keyBy('id');
    expect($filas[$distinto->id]['items'][0]['en_dropi'])->toBe('triciclo infantil')
        ->and($filas[$distinto->id]['productos'])->toBe('Bicicleta de equilibrio infantil · cafe ×1 (en Dropi: triciclo infantil)')
        ->and($filas[$igual->id]['items'][0]['en_dropi'])->toBeNull()
        ->and($filas[$combo->id]['items'][0]['en_dropi'])->toBe('COMBO GIMNASIO + TAPETE');

    $productos = NoSalioDelCorte::productosDe($filas->values());
    expect($productos["p{$bici->id}|cafe"])->toBe('Bicicleta de equilibrio infantil · cafe (1 pedido) — en Dropi: triciclo infantil');

    $ns = app(NoSalioDelCorte::class)->delCorte($this->corte1->id);
    $datos = ['ns' => $ns + ['cortes' => collect(), 'corteId' => $this->corte1->id, 'producto' => null, 'productos' => $productos]];
    \Filament\Facades\Filament::setCurrentPanel('admin');
    expect(view('dropi.pages.partials.no-salio-del-corte', $datos)->render())->toContain('En Dropi: triciclo infantil')
        ->and(view('dropi.pdf.no-salio-del-corte', $datos)->render())->toContain('(en Dropi: triciclo infantil)');
});

it('separa los colores de un producto sin variantes en el ERP, en el filtro y al imprimir (16-dic-2026)', function () {
    $this->seed(\Database\Seeders\PermisosSeeder::class);
    \Filament\Facades\Filament::setCurrentPanel('admin');
    $aracely = User::factory()->create();
    $aracely->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $this->actingAs($aracely);
    $bici = Producto::create(['referencia' => 'GV-BICI2', 'nombre' => 'Bicicleta', 'desglose_stock' => false, 'activo' => true]);
    $pedidos = [];
    foreach (['rosada', 'Café', ' cafe ', 'verde', null] as $k => $color) {
        $pedidos[$k] = gvPedido($this->corte1, "88007{$k}", 'A');
        $pedidos[$k]->items()->update(['producto_id' => $bici->id, 'producto_nombre' => 'Bicicleta', 'variacion' => $color]);
    }

    $productos = NoSalioDelCorte::productosDe(app(NoSalioDelCorte::class)->delCorte(NoSalioDelCorte::TODOS)['filas']);
    // «Café» y «cafe» son el mismo color; sin color va aparte.
    expect($productos)->toEqualCanonicalizing([
        'Bicicleta · Café (2 pedidos)', 'Bicicleta · rosada (1 pedido)', 'Bicicleta · verde (1 pedido)', 'Bicicleta (1 pedido)',
    ]);

    $pagina = \Livewire\Livewire::test(\App\Modules\Dropi\Filament\Pages\EstacionEmpaque::class)
        ->set('verGuias', true)->call('filtrarProductoGuias', "p{$bici->id}|cafe")
        ->call('escogerCorteNoSalio', $this->corte1->id)->call('filtrarProductoNoSalio', "p{$bici->id}|verde");
    expect($pagina->instance()->guiasPorProducto()['filas']->pluck('id')->all())->toEqualCanonicalizing([$pedidos[1]->id, $pedidos[2]->id])
        ->and($pagina->instance()->noSalio()['filas']->pluck('id')->all())->toBe([$pedidos[3]->id]);
});

it('une los stickers marcados en un PDF, en el orden de la pila, y no cambia la cola de empaque', function () {
    $a1 = gvPedido($this->corte1, '880030', 'A');
    $b = gvPedido($this->corte2, '880031', 'B');
    $a2 = gvPedido($this->corte2, '880032', 'A');
    $sin = gvPedido($this->corte2, '880033', 'B', sticker: null);
    DropiPedido::whereKey($b->id)->update(['orden_empaque' => 7, 'lote_impresion_id' => $this->lote->id]);
    Http::fake([
        'stickers.test/stickers/880030.pdf' => Http::response(gvSticker(101), 200, ['Content-Type' => 'application/pdf']),
        'stickers.test/stickers/880031.pdf' => Http::response(gvSticker(102), 200, ['Content-Type' => 'application/pdf']),
        'stickers.test/stickers/880032.pdf' => Http::response(gvSticker(103), 200, ['Content-Type' => 'application/pdf']),
    ]);

    $r = app(ImprimirGuiasDropi::class)->unirStickers([$b->id, $a2->id, $sin->id, $a1->id]);

    // El orden de la pila: el producto con más pedidos primero (A, A) y después B.
    $esperado = ImprimirGuiasDropi::ordenar(DropiPedido::whereIn('id', [$a1->id, $a2->id, $b->id])->with('items')->get())
        ->pluck('dropi_orden_id')->map(fn ($o) => ['880030' => 101, '880031' => 102, '880032' => 103][$o])->all();
    $pdf = new \setasign\Fpdi\Fpdi();
    $n = $pdf->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($r['pdf']));
    $anchos = collect(range(1, 3))->map(fn ($i) => (int) round($pdf->getTemplateSize($pdf->importPage($i))['width']))->all();

    expect($r['impresos'])->toBe(3)
        ->and($r['sin_sticker'])->toBe([$sin->guia])
        ->and($n)->toBe(4) // tres stickers y la hoja de «Pedidos sin sticker»
        ->and($anchos)->toBe($esperado)
        ->and(DropiPedido::find($b->id)->orden_empaque)->toBe(7)
        ->and(DropiPedido::find($b->id)->lote_impresion_id)->toBe($this->lote->id)
        ->and(DropiPedido::find($a1->id)->orden_empaque)->toBeNull()
        ->and(DropiPedido::find($a1->id)->guia_impresa_at)->toBeNull();

    // La segunda vez no vuelve a CloudFront: usa los guardados.
    Http::fake(fn () => Http::response('caído', 500));
    expect(app(ImprimirGuiasDropi::class)->unirStickers([$a1->id])['impresos'])->toBe(1);
});

it('la ruta sólo la abre quien empaca, y pide de 1 a ' . ImprimirGuiasDropi::MAX_VARIAS . ' guías', function () {
    $this->seed(\Database\Seeders\PermisosSeeder::class);
    $p = gvPedido($this->corte2, '880040', 'A');
    Http::fake(['stickers.test/*' => Http::response(gvSticker(100), 200, ['Content-Type' => 'application/pdf'])]);

    $this->actingAs(User::factory()->create())
        ->get(route('dropi.guias.varias', ['ids' => $p->id]))->assertForbidden();

    $aracely = User::factory()->create();
    $aracely->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $this->actingAs($aracely);

    $this->get(route('dropi.guias.varias'))->assertNotFound();
    $this->get(route('dropi.guias.varias', ['ids' => implode(',', range(1, ImprimirGuiasDropi::MAX_VARIAS + 1))]))->assertStatus(422);
    $this->get(route('dropi.guias.varias', ['ids' => $p->id]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');
});

it('la vista marca las guías imprimibles y muestra el corte de cada pedido en «Todos los cortes»', function () {
    \Filament\Facades\Filament::setCurrentPanel('admin');
    $con = gvPedido($this->corte1, '880050', 'A');
    gvPedido($this->corte2, '880051', 'B', sticker: null);

    $ns = app(NoSalioDelCorte::class)->delCorte(NoSalioDelCorte::TODOS);
    $html = view('dropi.pages.partials.no-salio-del-corte', [
        'ns' => $ns + ['cortes' => collect(), 'corteId' => NoSalioDelCorte::TODOS, 'producto' => null, 'productos' => NoSalioDelCorte::productosDe($ns['filas'])],
    ])->render();

    expect($html)->toContain('Todos los cortes — lo pendiente')
        ->and($html)->toContain(str_replace('/', '\/', route('dropi.guias.varias'))) // @js escapa las barras
        ->and(substr_count($html, 'x-model.number="sel"'))->toBe(1)
        ->and($html)->toContain('value="' . $con->id . '"')
        ->and($html)->toContain($this->corte1->etiqueta())
        ->and($html)->toContain('Producto A (1 pedido)');
});

it('el panel «🖨 Guías» de la pestaña Empaque filtra por producto y lleva esas guías al mismo PDF', function () {
    $this->seed(\Database\Seeders\PermisosSeeder::class);
    \Filament\Facades\Filament::setCurrentPanel('admin');
    $aracely = User::factory()->create();
    $aracely->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $this->actingAs($aracely);

    $a1 = gvPedido($this->corte1, '880060', 'A');
    $a2 = gvPedido($this->corte2, '880061', 'A');
    $aSin = gvPedido($this->corte2, '880062', 'A', sticker: null);
    $b = gvPedido($this->corte2, '880063', 'B');
    $llaveA = NoSalioDelCorte::llaveProducto($a1->items->first());

    $pagina = \Livewire\Livewire::test(\App\Modules\Dropi\Filament\Pages\EstacionEmpaque::class)
        // Cerrado no calcula nada: cada escaneo vuelve a pintar la página.
        ->assertDontSee('Escoge un producto…')
        ->set('verGuias', true)
        ->assertSee('Escoge un producto…')
        ->call('filtrarProductoGuias', $llaveA);

    $gp = $pagina->instance()->guiasPorProducto();
    expect($gp['producto'])->toBe($llaveA)
        ->and($gp['filas']->pluck('id')->sort()->values()->all())->toBe(collect([$a1->id, $a2->id])->sort()->values()->all())
        ->and($gp['sin_sticker'])->toBe(1);
    $pagina->assertSee(str_replace('/', '\/', route('dropi.guias.varias')), false)
        ->assertSee('1 pedido de este producto sin sticker todavía')
        ->assertDontSee('0641094880063');

    // El filtro del informe «Lo que no salió del corte» no se mueve.
    expect($pagina->get('productoNoSalio'))->toBeNull();
});

it('el PDF y el Excel también salen con todos los cortes, dicen el corte y respetan el filtro de producto (17-dic-2026)', function () {
    $this->seed(\Database\Seeders\PermisosSeeder::class);
    \Filament\Facades\Filament::setCurrentPanel('admin');
    gvPedido($this->corte1, '880080', 'A');
    gvPedido($this->corte2, '880081', 'A');
    gvPedido($this->corte2, '880082', 'B');
    $this->actingAs(User::factory()->create())->get(route('dropi.no-salio.pdf', 0))->assertForbidden();
    $aracely = User::factory()->create();
    $aracely->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $this->actingAs($aracely);
    $llaveA = array_key_first(NoSalioDelCorte::productosDe(app(NoSalioDelCorte::class)->delCorte(NoSalioDelCorte::TODOS)['filas']));

    // Los botones, en la pantalla de verdad: con todos los cortes y con el producto escogido.
    $pagina = \Livewire\Livewire::test(\App\Modules\Dropi\Filament\Pages\EstacionEmpaque::class)
        ->call('verPestana', 'no_salio')->call('escogerCorteNoSalio', NoSalioDelCorte::TODOS)
        ->assertSeeHtml('href="' . e(route('dropi.no-salio.pdf', 0)) . '"')
        ->assertSeeHtml('href="' . e(route('dropi.no-salio.excel', 0)) . '"')
        ->call('filtrarProductoNoSalio', $llaveA)
        ->assertSeeHtml('href="' . e(route('dropi.no-salio.pdf', ['corte' => 0, 'producto' => $llaveA])) . '"');
    expect($pagina->instance()->noSalio()['filas'])->toHaveCount(2);

    $hoja = function (int $corte, ?string $producto = null) {
        $r = $this->get(route('dropi.no-salio.excel', array_filter(['corte' => $corte, 'producto' => $producto], fn ($v) => $v !== null)))->assertOk();
        $f = tempnam(sys_get_temp_dir(), 'ns');
        file_put_contents($f, $r->streamedContent());

        return \PhpOffice\PhpSpreadsheet\IOFactory::load($f)->getActiveSheet()->toArray();
    };
    $todos = $hoja(0);
    expect($todos[0][0])->toBe('Lo que no salió · Todos los cortes — lo pendiente')
        ->and(array_search('Corte', $todos[2], true))->toBe(8)
        ->and(collect($todos)->skip(3)->pluck(8)->sort()->values()->all())
        ->toBe(collect([$this->corte1, $this->corte2, $this->corte2])->map->etiqueta()->sort()->values()->all());
    $soloA = $hoja(0, $llaveA);
    expect($soloA)->toHaveCount(5)->and($soloA[0][0])->toContain('Sólo: Producto A (2 pedidos)');
    // Un corte solo, como antes: sin la columna, y también con el filtro.
    expect($hoja($this->corte2->id)[2])->not->toContain('Corte')
        ->and($hoja($this->corte2->id))->toHaveCount(5)
        ->and($hoja($this->corte2->id, $llaveA))->toHaveCount(4);

    $this->get(route('dropi.no-salio.pdf', ['corte' => 0, 'producto' => $llaveA]))->assertOk()->assertHeader('content-type', 'application/pdf');
    $this->get(route('dropi.no-salio.pdf', 999999))->assertNotFound();
    $html = view('dropi.pdf.no-salio-del-corte', ['ns' => NoSalioDelCorte::filtrar(app(NoSalioDelCorte::class)->delCorte(0), $llaveA)])->render();
    expect($html)->toContain('<th>Corte</th>', $this->corte1->etiqueta(), 'Producto A (2 pedidos)')->not->toContain('Producto B');
    if ($ver = getenv('VER_PDF')) {
        file_put_contents($ver, $this->get(route('dropi.no-salio.pdf', 0))->getContent());
    }
});
