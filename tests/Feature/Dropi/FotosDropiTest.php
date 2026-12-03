<?php

/**
 * Fotos de los productos sacadas de Dropi (3-dic-2026): el empaque, «Buscar
 * producto» y «Mis productos en Dropi» muestran la foto principal de Dropi,
 * bajada una sola vez y servida reducida desde el ERP.
 */

use App\Models\User;
use App\Modules\Dropi\Actions\VincularProductoDropi;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Filament\Pages\CatalogoProductosDropi;
use App\Modules\Dropi\Filament\Pages\EstacionEmpaque;
use App\Modules\Dropi\Filament\Pages\MisProductosDropi;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Services\CatalogoDropi;
use App\Modules\Dropi\Services\FotosDropi;
use App\Support\Reglas;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

function fdPng(): string
{
    $img = imagecreatetruecolor(1200, 800);
    imagefill($img, 0, 0, imagecolorallocate($img, 30, 140, 200));
    ob_start();
    imagepng($img);

    return (string) ob_get_clean();
}

/** Un producto simple de Dropi con su foto principal, como lo trae el listado. */
function fdDropi(int $id, string $nombre, string $sku, ?string $foto): array
{
    return [
        'id' => $id, 'name' => $nombre, 'type' => 'SIMPLE', 'sku' => $sku, 'sale_price' => 10000, 'suggested_price' => 20000,
        'privated_product' => false, 'categories' => [], 'variations' => [],
        'warehouse_product' => [['warehouse_id' => 1, 'stock' => 5]],
        'gallery' => $foto ? [['main' => true, 'urlS3' => $foto]] : [],
    ];
}

/** La llave con que llegan los pedidos de ese producto de Dropi. */
function fdLlave(int $id): string
{
    return CatalogoDropi::resumir(fdDropi($id, 'x', "SKU{$id}", null))['llaves'][0]['llave'];
}

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    Storage::fake('public');
    config()->set('dropi.web.stickers_url', 'https://cdn.test');
    $this->seed(\Database\Seeders\PermisosSeeder::class);
    Filament::setCurrentPanel('admin');

    // Dropi: la volqueta (con foto), su pack «X 2» (otra foto) y uno sin foto.
    Storage::disk('local')->put(CatalogoDropi::FOTO, json_encode([
        'leido_at' => now()->toIso8601String(),
        'productos' => array_map(fn ($p) => CatalogoDropi::resumir($p), [
            fdDropi(501, 'VOLQUETA', 'SKU501', 'colombia/products/501/volqueta.png'),
            fdDropi(502, 'VOLQUETA X 2', 'SKU502', 'colombia/products/502/pack.png'),
            fdDropi(503, 'SIN FOTO', 'SKU503', null),
        ]),
    ]));

    $this->volqueta = Producto::create(['referencia' => 'FD-VOL', 'nombre' => 'Volqueta', 'desglose_stock' => false, 'activo' => true]);
    app(VincularProductoDropi::class)->aProducto(fdLlave(501), $this->volqueta->id);
    app(VincularProductoDropi::class)->aProducto(fdLlave(502), $this->volqueta->id);
    $this->sinFoto = Producto::create(['referencia' => 'FD-SIN', 'nombre' => 'Sin foto', 'desglose_stock' => false, 'activo' => true]);
    app(VincularProductoDropi::class)->aProducto(fdLlave(503), $this->sinFoto->id);

    $this->user = User::factory()->create();
    $this->user->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $this->actingAs($this->user);
});

it('a cada producto y a cada llave le toca la foto de su producto en Dropi; el pack trae la suya', function () {
    $fotos = app(FotosDropi::class);

    expect($fotos->urlDeDropi(501))->toBe(route('dropi.foto', 501))
        ->and($fotos->urlDeDropi(503))->toBeNull()
        ->and($fotos->urlDeProducto($this->sinFoto->id))->toBeNull()
        ->and($fotos->urlDeProducto($this->volqueta->id))->not->toBeNull();

    // Creado en el ERP desde el de Dropi: manda ese, aunque haya empate de vínculos.
    $this->volqueta->forceFill(['dropi_sku' => '502'])->save();
    $otra = new FotosDropi(app(CatalogoDropi::class));
    expect($otra->urlDeProducto($this->volqueta->id))->toBe(route('dropi.foto', 502));

    // La línea del pedido usa la llave que compró la clienta.
    $item = new \App\Modules\Dropi\Models\DropiPedidoItem(['sku_dropi' => fdLlave(501), 'producto_id' => $this->volqueta->id]);
    expect($otra->urlDeItem($item))->toBe(route('dropi.foto', 501));
});

it('la ruta sirve la foto reducida, la baja de Dropi una sola vez y pide sesión', function () {
    Http::fake(['cdn.test/*' => Http::response(fdPng(), 200, ['Content-Type' => 'image/png'])]);
    $r = $this->get(route('dropi.foto', 501))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    [$w, $h] = getimagesizefromstring(file_get_contents($r->baseResponse->getFile()->getPathname()));
    expect(max($w, $h))->toBe(500);

    $this->get(route('dropi.foto', 501))->assertOk();
    Http::assertSentCount(1);

    $this->get(route('dropi.foto', 503))->assertNotFound();
    $this->get(route('dropi.foto', 999))->assertNotFound();

    auth()->logout();
    $this->get(route('dropi.foto', 501))->assertRedirect();
});

it('si Dropi no entrega la foto, no se vuelve a pedir en cada pantalla', function () {
    Http::fake(['cdn.test/*' => Http::response('caído', 503)]);

    $this->get(route('dropi.foto', 501))->assertNotFound();
    $this->get(route('dropi.foto', 501))->assertNotFound();

    Http::assertSentCount(2); // los dos intentos de la primera vez (retry(2)), y nada más
});

it('el empaque muestra la foto en cada línea del pedido abierto', function () {
    Reglas::set('empaque.foto_obligatoria', '0');
    $corte = DropiCorte::create(['fecha' => now()->toDateString(), 'numero' => 1]);
    $p = DropiPedido::create([
        'corte_id' => $corte->id, 'guia' => '064109600001', 'dropi_orden_id' => '960001', 'transportadora' => 'X',
        'cliente_nombre' => 'Ana', 'monto_esperado_proveedor' => 1000, 'dropi_creado_at' => now()->subDay(),
    ]);
    $p->items()->create(['sku_dropi' => fdLlave(502), 'producto_nombre' => 'VOLQUETA X 2', 'cantidad' => 1, 'precio_proveedor_unit' => 1000, 'producto_id' => $this->volqueta->id]);
    DropiPedido::whereKey($p->id)->update(['estado' => EstadoPedidoDropi::Pending->value, 'guia_impresa_at' => now()]);

    Livewire::test(EstacionEmpaque::class)
        ->set('codigo', $p->guia)->call('escanear')
        ->assertSet('pedidoActivoId', $p->id)
        ->assertSeeHtml(route('dropi.foto', 502));
});

it('al escanear una variante sale la foto de su producto (Dropi no tiene foto por color)', function () {
    Reglas::set('empaque.foto_obligatoria', '0');
    $carro = Producto::create(['referencia' => 'FD-CAR', 'nombre' => 'Carro', 'desglose_stock' => true, 'activo' => true]);
    $rojo = \App\Modules\Dropi\Models\ProductoVariante::create(['producto_id' => $carro->id, 'color_codigo' => 'ROJ', 'color_nombre' => 'Rojo', 'codigo_barras' => 'FD-CAR-ROJ']);
    // En Dropi las dos son variaciones del producto 501 (una sola foto).
    app(VincularProductoDropi::class)->handle(fdLlave(501), $rojo->id);

    $corte = DropiCorte::create(['fecha' => now()->toDateString(), 'numero' => 1]);
    $p = DropiPedido::create([
        'corte_id' => $corte->id, 'guia' => '064109600002', 'dropi_orden_id' => '960002', 'transportadora' => 'X',
        'cliente_nombre' => 'Ana', 'monto_esperado_proveedor' => 1000, 'dropi_creado_at' => now()->subDay(),
    ]);
    $p->items()->create(['sku_dropi' => fdLlave(501), 'producto_nombre' => 'CARRO', 'cantidad' => 2, 'precio_proveedor_unit' => 1000, 'variante_id' => $rojo->id]);
    DropiPedido::whereKey($p->id)->update(['estado' => EstadoPedidoDropi::Pending->value, 'guia_impresa_at' => now()]);

    $estacion = Livewire::test(EstacionEmpaque::class)
        ->set('codigo', $p->guia)->call('escanear')
        ->set('codigo', 'FD-CAR-ROJ')->call('escanear')
        ->assertSet('ultimoResultado.tipo', 'variante_marcada');
    expect(substr_count($estacion->html(), route('dropi.foto', 501)))->toBe(2); // el aviso y la línea
});

it('«Buscar producto» y «Mis productos en Dropi» muestran la foto', function () {
    $this->volqueta->forceFill(['dropi_sku' => '501'])->save();

    Livewire::test(CatalogoProductosDropi::class)
        ->assertSeeHtml(route('dropi.foto', 501));

    Livewire::test(MisProductosDropi::class)
        ->assertSeeHtml(route('dropi.foto', 501))
        ->assertSeeHtml(route('dropi.foto', 502))
        ->assertDontSeeHtml(route('dropi.foto', 503));
});
