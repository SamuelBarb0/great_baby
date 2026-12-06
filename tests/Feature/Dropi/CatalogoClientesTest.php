<?php

/**
 * Catálogo para clientes que no son dropshippers (2-dic-2026): un PDF con foto,
 * nombre, referencia y precio sugerido de lo que tiene stock en Dropi, y un ZIP
 * con las fotos grandes. Sale de la foto del catálogo de Dropi; las fotos se
 * bajan del CDN de Dropi (aquí falso).
 */

use App\Models\User;
use App\Modules\Dropi\Filament\Pages\MisProductosDropi;
use App\Modules\Dropi\Jobs\ArmarCatalogoClientesJob;
use App\Modules\Dropi\Services\CatalogoDropi;
use App\Modules\Dropi\Services\CatalogoParaClientes;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

function ccPng(int $w = 900, int $h = 600): string
{
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, imagecolorallocate($img, 200, 120, 40));
    ob_start();
    imagepng($img);

    return (string) ob_get_clean();
}

/** Producto crudo del listado de Dropi, como lo recibe CatalogoDropi::resumir. */
function ccSimple(int $id, string $nombre, ?string $sku, float $precio, ?float $sugerido, int $stock, ?string $foto = null): array
{
    return [
        'id' => $id, 'name' => $nombre, 'type' => 'SIMPLE', 'sku' => $sku,
        'sale_price' => $precio, 'suggested_price' => $sugerido, 'privated_product' => false,
        'categories' => [['name' => 'Juguetes']], 'variations' => [],
        'warehouse_product' => [['warehouse_id' => 10548, 'stock' => $stock]],
        'gallery' => $foto ? [['main' => false, 'urlS3' => 'colombia/products/' . $id . '/otra.png'], ['main' => true, 'urlS3' => $foto]] : [],
    ];
}

function ccCatalogo(array $crudos, ?string $leido = null): void
{
    Storage::disk('local')->put(CatalogoDropi::FOTO, json_encode([
        'leido_at' => $leido ?? now()->toIso8601String(),
        'productos' => array_map(fn ($p) => CatalogoDropi::resumir($p), $crudos),
    ]));
}

beforeEach(function () {
    Storage::fake('local');
});

it('guarda la foto principal de cada producto al leer el catálogo', function () {
    $r = CatalogoDropi::resumir(ccSimple(7, 'Tortuga', 'TOR1', 9000, 20000, 3, 'colombia/products/7/principal.png'));
    expect($r['foto'])->toBe('colombia/products/7/principal.png');

    expect(CatalogoDropi::resumir(ccSimple(8, 'Sin foto', null, 1, 2, 0))['foto'])->toBeNull();
    // Sin ninguna marcada como principal, la primera.
    expect(CatalogoDropi::fotoPrincipal([['main' => false, 'urlS3' => 'a.png'], ['main' => false, 'urlS3' => 'b.png']]))->toBe('a.png');
});

it('entra lo que tiene stock y un sugerido válido, con el rango de sus variaciones', function () {
    $variable = [
        'id' => 30, 'name' => 'BODY LEÓN', 'type' => 'VARIABLE', 'sku' => 'BODY-1', 'categories' => [['name' => 'Ropa']],
        'warehouse_product' => [], 'gallery' => [],
        'variations' => [
            ['id' => 301, 'sale_price' => 12000, 'suggested_price' => 25000, 'attribute_values' => [['value' => 'Azul']], 'warehouse_product_variation' => [['stock' => 4]]],
            ['id' => 302, 'sale_price' => 12000, 'suggested_price' => 32000, 'attribute_values' => [['value' => 'Rosa']], 'warehouse_product_variation' => [['stock' => 1]]],
            // Agotada: no cuenta para el precio ni sale nombrada.
            ['id' => 303, 'sale_price' => 12000, 'suggested_price' => 90000, 'attribute_values' => [['value' => 'Verde']], 'warehouse_product_variation' => [['stock' => 0]]],
        ],
    ];
    $productos = array_map(fn ($p) => CatalogoDropi::resumir($p), [
        ccSimple(1, 'Volante', 'VOL899', 30000, 45000, 9),
        ccSimple(2, 'Agotado', 'AGO1', 30000, 45000, 0),
        ccSimple(3, 'Limpiador oral', 'LIM1', 9500, 10, 5),       // sugerido de relleno
        ccSimple(4, 'Coche maleta', 'COC1', 375000, 300000, 2),   // sugerido menor que el precio
        ccSimple(5, 'Casco', '-0', 20000, 40000, 1),               // SKU de relleno
        $variable,
    ]);

    ['entran' => $entran, 'fuera' => $fuera] = CatalogoParaClientes::seleccionar($productos);

    expect(array_column($entran, 'id'))->toBe([5, 1, 30]); // Juguetes: Casco, Volante; luego Ropa
    $body = collect($entran)->firstWhere('id', 30);
    expect($body['nombre'])->toBe('Body león')
        ->and($body['sugerido_min'])->toBe(25000.0)
        ->and($body['sugerido_max'])->toBe(32000.0)
        ->and($body['variaciones'])->toBe(['Azul', 'Rosa']);
    expect(collect($entran)->firstWhere('id', 5)['sku'])->toBeNull();
    expect(collect($entran)->firstWhere('id', 1)['sku'])->toBe('VOL899');

    expect(collect($fuera)->pluck('motivo', 'nombre')->all())->toBe([
        'Agotado' => 'Sin stock en Dropi',
        'Coche maleta' => 'Sin precio sugerido en Dropi (o menor que el precio al dropshipper)',
        'Limpiador oral' => 'Sin precio sugerido en Dropi (o menor que el precio al dropshipper)',
    ]);
});

it('vuelve a leer el catálogo si es viejo o no trae las fotos', function () {
    $conFoto = ['leido_at' => now()->toIso8601String(), 'productos' => [CatalogoDropi::resumir(ccSimple(1, 'A', null, 1, 2, 1))]];
    expect(CatalogoParaClientes::hayQueReleer($conFoto))->toBeFalse();
    expect(CatalogoParaClientes::hayQueReleer(['leido_at' => now()->subDays(2)->toIso8601String()] + $conFoto))->toBeTrue();

    $sinFoto = $conFoto;
    unset($sinFoto['productos'][0]['foto']);
    expect(CatalogoParaClientes::hayQueReleer($sinFoto))->toBeTrue();
    expect(CatalogoParaClientes::hayQueReleer(null))->toBeTrue();
});

it('arma el PDF y el ZIP con las fotos del CDN, y un producto cuya foto falla sale sin foto', function () {
    ccCatalogo([
        ccSimple(1, 'Volante con sonido', 'VOL899', 30000, 45000, 9, 'colombia/products/1/v.png'),
        ccSimple(2, 'Volante con sonido', 'VOL900', 30000, 47000, 2, 'colombia/products/2/v.png'),
        ccSimple(3, 'Casco', 'CASCO', 20000, 40000, 1, 'colombia/products/3/roto.png'),
        ccSimple(4, 'Agotado', 'AGO', 20000, 40000, 0, 'colombia/products/4/a.png'),
    ]);
    Http::fake([
        '*/colombia/products/3/roto.png' => Http::response('no', 404),
        '*/colombia/products/*' => Http::response(ccPng(2400, 1600), 200, ['Content-Type' => 'image/png']),
    ]);

    $r = app(CatalogoParaClientes::class)->armar();

    expect($r['productos'])->toBe(3)->and($r['con_foto'])->toBe(2)
        ->and(array_column($r['fuera'], 'nombre'))->toBe(['Agotado']);
    Storage::disk('local')->assertExists(CatalogoParaClientes::PDF);
    expect(Storage::disk('local')->get(CatalogoParaClientes::PDF))->toStartWith('%PDF');

    $zip = new ZipArchive;
    $zip->open(Storage::disk('local')->path(CatalogoParaClientes::ZIP));
    $nombres = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $nombres[] = $zip->getNameIndex($i);
    }
    sort($nombres);
    expect($nombres)->toBe(['volante-con-sonido-VOL899.jpg', 'volante-con-sonido-VOL900.jpg']);
    // La grande se achica a 1200 px de lado mayor, en JPG (6-dic-2026, antes 1600).
    $s = getimagesizefromstring($zip->getFromName('volante-con-sonido-VOL899.jpg'));
    expect([$s[0], $s[1], $s['mime']])->toBe([1200, 800, 'image/jpeg']);
    $zip->close();

    // La segunda vez no vuelve a bajar las fotos.
    Http::fake(fn () => throw new RuntimeException('no debía llamar al CDN'));
    Http::preventStrayRequests();
    expect(app(CatalogoParaClientes::class)->armar()['con_foto'])->toBe(2);
});

it('la foto grande guardada antes a 1600 px se reduce a 1200 sin volver a bajarla de Dropi (6-dic-2026)', function () {
    $ruta = 'colombia/products/2/v.png';
    $clave = substr(sha1($ruta), 0, 16);
    $disco = Storage::disk('local');
    $img = imagecreatefromstring(ccPng(1600, 1067));
    ob_start();
    imagejpeg($img, null, 88);
    $disco->put(\App\Modules\Dropi\Services\FotosDropi::DIR . "/{$clave}-zip.jpg", (string) ob_get_clean());
    $disco->put(\App\Modules\Dropi\Services\FotosDropi::DIR . "/{$clave}-pdf.jpg", 'chica');
    Http::fake(fn () => throw new RuntimeException('no debía llamar al CDN'));
    Http::preventStrayRequests();

    [, $grande] = app(\App\Modules\Dropi\Services\FotosDropi::class)->bajar($ruta);

    $s = getimagesize($grande);
    expect($grande)->toEndWith("{$clave}-zip-1200.jpg")
        ->and([$s[0], $s[1], $s['mime']])->toBe([1200, 800, 'image/jpeg']);
    $disco->assertMissing(\App\Modules\Dropi\Services\FotosDropi::DIR . "/{$clave}-zip.jpg");
});

it('el PDF muestra el precio sugerido y el rango de las variaciones', function () {
    $productos = CatalogoParaClientes::seleccionar([CatalogoDropi::resumir(ccSimple(1, 'Volante', 'VOL899', 30000, 45000, 9))])['entran'];
    $productos[] = ['id' => 2, 'nombre' => 'Body', 'sku' => null, 'categoria' => 'Ropa', 'foto' => null, 'foto_pdf' => null, 'foto_url' => null,
        'sugerido_min' => 25000.0, 'sugerido_max' => 32000.0, 'variaciones' => ['Azul', 'Rosa'], 'variaciones_mas' => 3];
    $productos[0] += ['foto_pdf' => null, 'foto_url' => null];

    $html = view('dropi.pdf.catalogo-clientes', ['productos' => $productos, 'generado' => now()])->render();

    expect($html)->toContain('$45.000')->toContain('$25.000 – $32.000')->toContain('Ref. VOL899')
        ->toContain('Azul · Rosa · +3 más')->toContain('Sin foto');
});

describe('en la pantalla', function () {
    beforeEach(function () {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('Requiere MySQL.');
        }
        $this->seed(\Database\Seeders\PermisosSeeder::class);
        $this->aracely = User::factory()->create();
        $this->aracely->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
        Filament::setCurrentPanel('admin');
        ccCatalogo([ccSimple(1, 'Volante', 'VOL899', 30000, 45000, 9)]);
    });

    it('«Catálogo para clientes» lo manda a armar en segundo plano', function () {
        Queue::fake();
        $this->actingAs($this->aracely);

        Livewire::test(MisProductosDropi::class)->callAction('armarCatalogoClientes');

        Queue::assertPushed(ArmarCatalogoClientesJob::class);
        expect(cache()->get(ArmarCatalogoClientesJob::ESTADO)['estado'])->toBe('en_cola');
    });

    it('también se arma y se descarga desde «Buscar producto» (el catálogo de productos de /admin)', function () {
        Queue::fake();
        Http::fake(['*' => Http::response(ccPng(), 200)]);
        app(CatalogoParaClientes::class)->armar();
        $this->actingAs($this->aracely);

        Livewire::test(\App\Modules\Dropi\Filament\Pages\CatalogoProductosDropi::class)
            ->assertSee('Descargar PDF')
            ->callAction('armarCatalogoClientes');

        Queue::assertPushed(ArmarCatalogoClientesJob::class);
    });

    it('las descargas: 404 sin catálogo armado, y luego el PDF y el ZIP', function () {
        $this->actingAs($this->aracely);
        $this->get(route('dropi.catalogo-clientes.pdf'))->assertNotFound();

        Http::fake(['*' => Http::response(ccPng(), 200)]);
        app(CatalogoParaClientes::class)->armar();

        $this->get(route('dropi.catalogo-clientes.pdf'))->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename=catalogo-great-baby-' . now()->format('Y-m-d') . '.pdf');
        $this->get(route('dropi.catalogo-clientes.fotos'))->assertOk();

        Livewire::test(MisProductosDropi::class)->assertSee('Descargar PDF')->assertSee('Descargar fotos (ZIP)');
    });

    it('sin permiso de «Mis productos en Dropi» no se descarga', function () {
        Http::fake(['*' => Http::response(ccPng(), 200)]);
        app(CatalogoParaClientes::class)->armar();
        $this->actingAs(User::factory()->create());

        $this->get(route('dropi.catalogo-clientes.pdf'))->assertForbidden();
    });
});
