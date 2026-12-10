<?php

/**
 * Ocultar y mostrar productos en el catálogo de Dropi (reunión con Laida y
 * Ara, 9-dic-2026, punto 4). Oculto = privado en Dropi: archivar no se puede
 * con la subcuenta del ERP, y el `active` del guardado Dropi lo ignora. El
 * Dropi simulado aplica `privated_product` del PUT como el real (probado el
 * 10-dic en 2325807) y puede «aceptar sin guardar» para probar la relectura.
 */

use App\Modules\Dropi\Clients\DropiWebClient;
use App\Modules\Dropi\Filament\Pages\MisProductosDropi;
use App\Modules\Dropi\Jobs\CambiarVisibilidadDropiJob;
use App\Modules\Dropi\Models\DropiWebSesion;
use App\Modules\Dropi\Services\CatalogoDropi;
use App\Modules\Dropi\Services\DropiWebAuth;
use App\Modules\Dropi\Services\OcultosDropi;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Livewire\Livewire;

const VIS_BODEGA = 10548;

/** Dropi en memoria: fichas, PUTs recibidos y movimientos de stock. */
class VisDropiFalso
{
    public array $productos = [];
    public array $puts = [];
    /** Si se pone, Dropi responde «éxito» al PUT de este producto sin guardar nada. */
    public ?int $ignorarPutDe = null;
    /** Si se pone, el GET de este producto responde 429 «Too Many Attempts». */
    public ?int $limitarDe = null;

    public function __construct()
    {
        $this->productos = [
            10 => self::simple(10, 'Anillos apilables perrito', 0),
            20 => self::variable(20, 'Gimnasio maracas', [[21, 'ROSADO', 0], [22, 'AZUL', 0]]),
            30 => self::simple(30, 'Patito Juan', 12),
            40 => self::simple(40, 'Trampolín con red', 0, privado: true),
        ];
    }

    public static function simple(int $id, string $nombre, int $stock, bool $privado = false): array
    {
        return ['id' => $id, 'name' => $nombre, 'sku' => "SKU-{$id}", 'type' => 'SIMPLE', 'user_id' => 151057, 'sale_price' => '1000', 'suggested_price' => '2000',
            'privated_product' => $privado, 'active' => true, 'weight' => 1, 'length' => 1, 'width' => 1, 'height' => 1,
            'categories' => [['id' => 17, 'name' => 'Bebé', 'parent_category' => 0]], 'attributes' => [], 'variations' => [],
            'warehouse_product' => [['warehouse_id' => VIS_BODEGA, 'stock' => $stock]]];
    }

    public static function variable(int $id, string $nombre, array $vars): array
    {
        return ['id' => $id, 'name' => $nombre, 'sku' => "SKU-{$id}", 'type' => 'VARIABLE', 'user_id' => 151057, 'sale_price' => null, 'suggested_price' => null,
            'privated_product' => false, 'active' => true, 'weight' => 1, 'length' => 1, 'width' => 1, 'height' => 1,
            'categories' => [['id' => 26, 'name' => 'Jugueteria', 'parent_category' => 0]],
            'attributes' => [['id' => $id * 10, 'description' => 'COLOR', 'isVariation' => null, 'values' => array_map(fn ($v) => ['id' => $v[0] * 10, 'value' => $v[1], 'attribute_id' => $id * 10, 'attribute_name' => 'COLOR'], $vars)]],
            'variations' => array_map(fn ($v) => ['id' => $v[0], 'sku' => "SKU-{$v[0]}", 'sale_price' => '1000', 'suggested_price' => '2000', 'product_id' => $id, 'stock' => (string) $v[2],
                'attribute_values' => [['id' => $v[0] * 10, 'value' => $v[1], 'attribute_id' => $id * 10, 'attribute_name' => 'COLOR']],
                'warehouse_product_variation' => [['warehouse_id' => VIS_BODEGA, 'variation_id' => $v[0], 'stock' => $v[2]]]], $vars),
            'warehouse_product' => []];
    }

    public function instalar(): void
    {
        Http::fake(function (Request $q) {
            $url = $q->url();
            $ok = fn ($objects = []) => Http::response(['isSuccess' => true, 'status' => 200, 'message' => 'EL producto se ha actualizado con exito!.', 'objects' => $objects]);

            if (str_ends_with($url, '/products/get_warehouses_stock')) {
                $vid = $q->data()['variation_id'] ?? null;
                $p = $vid ? collect($this->productos)->first(fn ($p) => collect($p['variations'])->contains('id', $vid)) : $this->productos[$q['product_id']];
                $filas = $vid ? collect($p['variations'])->firstWhere('id', $vid)['warehouse_product_variation'] : $p['warehouse_product'];

                return $ok(array_map(fn ($w) => $w + ['fullName' => 'Mimitos(calle 37)', 'warehouse_white_brand' => false], $filas));
            }
            if (! preg_match('#/products/(\d+)$#', $url, $m)) {
                return Http::response(['isSuccess' => false, 'message' => 'ruta no simulada: ' . $url], 404);
            }
            $id = (int) $m[1];
            if ($this->limitarDe === $id) {
                return Http::response(['message' => 'Too Many Attempts.'], 429);
            }
            if ($q->method() === 'GET') {
                return $ok($this->productos[$id]);
            }

            $this->puts[] = ['id' => $id, 'cuerpo' => $q->data()];
            if ($this->ignorarPutDe === $id) {
                return $ok();
            }
            $p = &$this->productos[$id];
            // Como el real: guarda `privated_product` y deja `active` como estaba.
            $p['privated_product'] = (bool) $q['privated_product'];
            $sel = $q['warehouselected'] ?? [];
            if ($p['type'] === 'VARIABLE' && $sel) {
                $sel = array_merge(...$sel);
            }
            foreach ($sel as $mv) {
                $n = ($mv['type_movement'] === 'ENTRADA' ? 1 : -1) * (int) $mv['quantity'];
                if (! empty($mv['variation_id'])) {
                    foreach ($p['variations'] as &$v) {
                        if ($v['id'] === $mv['variation_id']) {
                            $v['warehouse_product_variation'][0]['stock'] += $n;
                        }
                    }
                    unset($v);
                } else {
                    $p['warehouse_product'][0]['stock'] += $n;
                }
            }

            return $ok();
        });
    }

    /** La foto que lee «Mis productos en Dropi», como la deja la lectura. */
    public function fotoAlDisco(): void
    {
        Storage::disk('local')->put(CatalogoDropi::FOTO, json_encode([
            'leido_at' => now()->toIso8601String(),
            'productos' => array_map(fn ($p) => CatalogoDropi::resumir($p), array_values($this->productos)),
        ], JSON_UNESCAPED_UNICODE));
    }
}

function visUsuario(): App\Models\User
{
    $u = App\Models\User::factory()->create();
    $u->givePermissionTo([App\Auth\Permisos::permiso('dropi_mis_productos'), App\Auth\Permisos::permiso('dropi_productos')]);

    return $u;
}

function visCatalogo(): array
{
    return collect(app(CatalogoDropi::class)->misProductos()['productos'])->keyBy('id')->all();
}

beforeEach(function () {
    config()->set('dropi.driver', 'web');
    config()->set('dropi.web', [
        'email' => 'c@e.co', 'password' => 'x', 'white_brand_id' => 1, 'timeout' => 5,
        'bff_url' => 'https://bff.test', 'legacy_url' => 'https://legacy.test', 'bodega_id' => VIS_BODEGA,
    ]);
    app()->forgetInstance(DropiWebAuth::class);
    app()->singleton(DropiWebAuth::class, fn ($app) => new DropiWebAuth($app['config']->get('dropi.web')));
    $jwt = 'h.' . rtrim(strtr(base64_encode(json_encode(['sub' => '1004954', 'exp' => time() + 3600])), '+/', '-_'), '=') . '.f';
    DropiWebSesion::create(['email' => 'c@e.co', 'estado' => DropiWebSesion::CONECTADO, 'token' => $jwt, 'expira_at' => now()->addHour()]);
    Cache::flush();
    Storage::fake('local');
    Sleep::fake();

    $this->dropi = new VisDropiFalso();
    $this->dropi->instalar();
    $this->dropi->fotoAlDisco();
});

it('ocultar pone el producto privado en Dropi sin tocar colores, precios ni stock, y mostrar lo devuelve', function () {
    $c = app(DropiWebClient::class);
    $antes = $this->dropi->productos[20];

    expect($c->cambiarPrivado(20, true))->toBe('cambiado')
        ->and($this->dropi->productos[20]['privated_product'])->toBeTrue();
    $put = $this->dropi->puts[0]['cuerpo'];
    expect($put['privated_product'])->toBeTrue()
        ->and($put['warehouselected'])->toBe([])
        ->and(array_column($put['variations'], 'id'))->toBe([21, 22])
        ->and($put['name'])->toBe('Gimnasio maracas');

    expect($c->cambiarPrivado(20, false))->toBe('cambiado')
        ->and($this->dropi->productos[20])->toBe($antes);

    // Lo que ya está así no se vuelve a guardar.
    expect($c->cambiarPrivado(20, false))->toBe('igual')
        ->and($this->dropi->puts)->toHaveCount(2);
});

it('si Dropi responde «éxito» pero no guarda el cambio, avisa en vez de darlo por hecho', function () {
    $this->dropi->ignorarPutDe = 10;

    expect(fn () => app(DropiWebClient::class)->cambiarPrivado(10, true))
        ->toThrow(RuntimeException::class, 'no guardó el cambio');
});

it('al ocultar en bloque no toca uno que ya tiene stock en Dropi', function () {
    expect(app(DropiWebClient::class)->cambiarPrivado(30, true, soloSinStock: true))->toBe('con_stock')
        ->and($this->dropi->puts)->toBe([])
        ->and($this->dropi->productos[30]['privated_product'])->toBeFalse();
});

it('«Ocultar los sin stock» oculta solo lo visible y en cero, y deja la lista del ERP', function () {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('Requiere MySQL.');
    }
    $this->seed(\Database\Seeders\PermisosSeeder::class);
    Filament::setCurrentPanel('admin');
    $this->actingAs($u = visUsuario());
    Queue::fake();

    Livewire::test(MisProductosDropi::class)
        ->assertSee('🙈 Oculto en Dropi')                 // el trampolín ya era privado
        ->callAction('ocultarSinStock')
        ->assertHasNoActionErrors();

    // Los candidatos: anillos y gimnasio. El patito tiene stock y el trampolín ya está oculto.
    Queue::assertPushed(CambiarVisibilidadDropiJob::class, fn ($j) => $j->ocultar === true
        && collect(array_keys($j->productos))->sort()->values()->all() === [10, 20]);

    // Corre el trabajo como lo haría el worker.
    $job = Queue::pushed(CambiarVisibilidadDropiJob::class)->first();
    $job->handle(app(DropiWebClient::class), app(OcultosDropi::class));

    expect($this->dropi->productos[10]['privated_product'])->toBeTrue()
        ->and($this->dropi->productos[20]['privated_product'])->toBeTrue()
        ->and($this->dropi->productos[30]['privated_product'])->toBeFalse()
        ->and(app(OcultosDropi::class)->ids())->toEqualCanonicalizing([10, 20])
        ->and(app(OcultosDropi::class)->todos()[10]['por'])->toBe($u->id);

    // La pantalla lo muestra ya, sin esperar la próxima lectura de Dropi.
    $cat = visCatalogo();
    expect($cat[10]['privado'])->toBeTrue()->and($cat[20]['privado'])->toBeTrue()->and($cat[30]['privado'])->toBeFalse();
    expect(Cache::get(CambiarVisibilidadDropiJob::ESTADO))->toMatchArray(['estado' => 'listo', 'total' => 2, 'hechos' => 2, 'cambiados' => 2]);

    Livewire::test(MisProductosDropi::class)
        ->assertSee('listo: 2 de 2 ocultados')
        ->set('filtro', 'ocultos')
        ->assertSee('Anillos apilables perrito')
        ->assertSee('Trampolín con red')
        ->assertDontSee('Patito Juan');
});

it('«Mostrar los que ocultó el ERP» no toca lo que Ara dejó privado a propósito', function () {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('Requiere MySQL.');
    }
    $this->seed(\Database\Seeders\PermisosSeeder::class);
    Filament::setCurrentPanel('admin');
    $this->actingAs(visUsuario());
    Queue::fake();

    app(DropiWebClient::class)->cambiarPrivado(10, true);
    app(OcultosDropi::class)->agregar([10], null);
    CatalogoDropi::anotarPrivado([10], true);

    Livewire::test(MisProductosDropi::class)->callAction('mostrarOcultos')->assertHasNoActionErrors();

    Queue::assertPushed(CambiarVisibilidadDropiJob::class, fn ($j) => $j->ocultar === false && array_keys($j->productos) === [10]);
    Queue::pushed(CambiarVisibilidadDropiJob::class)->first()->handle(app(DropiWebClient::class), app(OcultosDropi::class));

    expect($this->dropi->productos[10]['privated_product'])->toBeFalse()
        ->and($this->dropi->productos[40]['privated_product'])->toBeTrue()
        ->and(app(OcultosDropi::class)->ids())->toBe([]);
});

it('el botón de la tarjeta oculta y muestra un producto al instante', function () {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('Requiere MySQL.');
    }
    $this->seed(\Database\Seeders\PermisosSeeder::class);
    Filament::setCurrentPanel('admin');
    $this->actingAs(visUsuario());

    Livewire::test(MisProductosDropi::class)
        ->assertSee('🙈 Ocultar en Dropi')
        ->callAction('cambiarVisibilidad', arguments: ['producto' => 10])
        ->assertHasNoActionErrors()
        ->assertNotified('Oculto en Dropi: Anillos apilables perrito');
    expect($this->dropi->productos[10]['privated_product'])->toBeTrue()
        ->and(app(OcultosDropi::class)->ids())->toBe([10])
        ->and(visCatalogo()[10]['privado'])->toBeTrue();

    Livewire::test(MisProductosDropi::class)
        ->callAction('cambiarVisibilidad', arguments: ['producto' => 10])
        ->assertNotified('Visible en Dropi: Anillos apilables perrito');
    expect($this->dropi->productos[10]['privated_product'])->toBeFalse()
        ->and(app(OcultosDropi::class)->ids())->toBe([]);

    // Esconder uno con stock es decisión de Ara: no se muestra solo al llegar más.
    Livewire::test(MisProductosDropi::class)->callAction('cambiarVisibilidad', arguments: ['producto' => 30]);
    expect($this->dropi->productos[30]['privated_product'])->toBeTrue()
        ->and(app(OcultosDropi::class)->ids())->toBe([]);
});

it('cuando le entra mercancía, lo que ocultó el ERP vuelve a verse en el mismo guardado', function () {
    $c = app(DropiWebClient::class);
    $c->cambiarPrivado(10, true);
    app(OcultosDropi::class)->agregar([10], null);
    $c->cambiarPrivado(40, true);          // ya era privado: decisión de Ara, no está en la lista

    $c->moverStock(10, [['variation_id' => null, 'warehouse_id' => VIS_BODEGA, 'quantity' => 5, 'type_movement' => 'ENTRADA', 'concept' => 'Recepción OC-1']]);
    $c->moverStock(40, [['variation_id' => null, 'warehouse_id' => VIS_BODEGA, 'quantity' => 3, 'type_movement' => 'ENTRADA', 'concept' => 'Recepción OC-1']]);

    expect($this->dropi->productos[10]['privated_product'])->toBeFalse()
        ->and($this->dropi->productos[10]['warehouse_product'][0]['stock'])->toBe(5)
        ->and(app(OcultosDropi::class)->ids())->toBe([])
        ->and(visCatalogo()[10]['privado'])->toBeFalse()
        ->and($this->dropi->productos[40]['privated_product'])->toBeTrue()
        ->and($this->dropi->productos[40]['warehouse_product'][0]['stock'])->toBe(3);

    // Una salida no lo muestra.
    $c->cambiarPrivado(10, true);
    app(OcultosDropi::class)->agregar([10], null);
    $c->moverStock(10, [['variation_id' => null, 'warehouse_id' => VIS_BODEGA, 'quantity' => 1, 'type_movement' => 'SALIDA', 'concept' => 'Ajuste']]);
    expect($this->dropi->productos[10]['privated_product'])->toBeTrue();
});

it('si Dropi pide esperar, el trabajo se vuelve a encolar con lo que falta', function () {
    Queue::fake();
    $this->dropi->limitarDe = 20;
    CambiarVisibilidadDropiJob::iniciar([10 => 'Anillos apilables perrito', 20 => 'Gimnasio maracas'], true, null);
    Queue::pushed(CambiarVisibilidadDropiJob::class)->first()->handle(app(DropiWebClient::class), app(OcultosDropi::class));

    expect($this->dropi->productos[10]['privated_product'])->toBeTrue();
    $otra = Queue::pushed(CambiarVisibilidadDropiJob::class)->last();
    expect(array_keys($otra->productos))->toBe([20])
        ->and($otra->delay)->not->toBeNull()
        ->and(CambiarVisibilidadDropiJob::enCurso())->toBeTrue()
        ->and(CambiarVisibilidadDropiJob::iniciar([30 => 'Patito Juan'], true, null))->toBeFalse();   // uno a la vez
});

it('va en lotes cortos: lo que no cabe en una corrida sigue en otro trabajo', function () {
    Queue::fake();
    foreach (range(100, 100 + CambiarVisibilidadDropiJob::LOTE + 2) as $id) {
        $this->dropi->productos[$id] = VisDropiFalso::simple($id, "Producto {$id}", 0);
    }
    $lista = array_column(array_slice($this->dropi->productos, 4, null, true), 'name', 'id');
    CambiarVisibilidadDropiJob::iniciar($lista, true, null);
    Queue::pushed(CambiarVisibilidadDropiJob::class)->first()->handle(app(DropiWebClient::class), app(OcultosDropi::class));

    expect(count(app(OcultosDropi::class)->ids()))->toBe(CambiarVisibilidadDropiJob::LOTE)
        ->and(count(Queue::pushed(CambiarVisibilidadDropiJob::class)->last()->productos))->toBe(3)
        ->and(Cache::get(CambiarVisibilidadDropiJob::ESTADO)['estado'])->toBe('trabajando');
});
