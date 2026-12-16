<?php

use App\Modules\Dropi\Actions\EjecutarOperacionDropi;
use App\Modules\Dropi\Clients\DropiWebClient;
use App\Modules\Dropi\Models\DropiCargaOperacion as Op;
use App\Modules\Dropi\Models\DropiCargaProducto as Carga;
use App\Modules\Dropi\Models\DropiWebSesion;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Services\DropiWebAuth;
use App\Modules\Dropi\Services\PlanificarCargaDropi;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/*
 * Crear productos y mover stock en Dropi desde el ERP. El Dropi simulado
 * guarda estado: aplica las ENTRADAS/SALIDAS que le llegan y exige el mismo
 * formato que el real (capturado en la web el 18-nov-2026), así que si el
 * cuerpo del PUT se arma mal el test falla igual que fallaría Dropi.
 */

const DC_BODEGA = 10548;
const DC_USUARIO = 1004954;

beforeEach(function () {
    config()->set('dropi.web', [
        'email' => 'c@e.co', 'password' => 'x', 'white_brand_id' => 1, 'timeout' => 5,
        'bff_url' => 'https://bff.test', 'legacy_url' => 'https://legacy.test', 'bodega_id' => DC_BODEGA,
    ]);
    app()->forgetInstance(DropiWebAuth::class);
    app()->singleton(DropiWebAuth::class, fn ($app) => new DropiWebAuth($app['config']->get('dropi.web')));
    $jwt = 'h.' . rtrim(strtr(base64_encode(json_encode(['sub' => (string) DC_USUARIO, 'exp' => time() + 3600])), '+/', '-_'), '=') . '.f';
    DropiWebSesion::create(['email' => 'c@e.co', 'estado' => DropiWebSesion::CONECTADO, 'token' => $jwt, 'expira_at' => now()->addHour()]);
    Cache::flush();
    Cache::forever('dropi.web.bodega.' . DC_BODEGA . '.nombre', 'Mimitos(calle 37)');

    $this->dropi = new DcDropiFalso();
    $this->dropi->instalar();
});

/** Dropi en memoria: productos, movimientos de stock y productos creados. */
class DcDropiFalso
{
    public array $productos = [];
    public array $puts = [];
    public array $creados = [];
    public int $siguienteId = 900;
    /** Si se pone, Dropi «acepta» el PUT pero no aplica este producto (para probar la verificación). */
    public ?int $ignorarPutDe = null;

    public function __construct()
    {
        $this->productos = [
            100 => self::simple(100, 'Patito Juan', '8899-303', 432),
            200 => self::variable(200, 'GUITARRA INFANTIL ANIMALITOS', 'DROP2606-59', [[201, 'ROSADO', 'DROP2606-59', 105], [202, 'AZUL', '-1', 105]]),
            300 => self::variable(300, 'Procesador de alimentos', null, [[301, 'ROSADO', '-0', 42], [302, 'VERDE', '-1', 46], [303, 'BLANCO', '-2', 48]]),
            400 => self::variable(400, 'TETERO SILICONA CON VÁLVULA', 'AND2410-441', [[401, '5oz', 'AND2411-04', 0], [402, '9oz', 'AND2410-441-4', 0], [403, 'Chupo', '2507-36-7', 3]]),
            500 => self::simple(500, 'GUSANOS MAGICOS MOVING', 'AND2606-41', 10),
            600 => self::simple(600, 'Libro de estudio', 'AND2410-526', 5),
        ];
    }

    public static function simple(int $id, string $nombre, ?string $sku, int $stock): array
    {
        return ['id' => $id, 'name' => $nombre, 'sku' => $sku, 'type' => 'SIMPLE', 'user_id' => 151057, 'sale_price' => '1000', 'suggested_price' => '2000',
            'privated_product' => false, 'active' => true, 'weight' => 1, 'length' => 1, 'width' => 1, 'height' => 1, 'categories' => [['id' => 17, 'name' => 'Bebé', 'parent_category' => 0]],
            'attributes' => [], 'variations' => [], 'warehouse_product' => [['warehouse_id' => DC_BODEGA, 'stock' => $stock]]];
    }

    public static function variable(int $id, string $nombre, ?string $sku, array $vars): array
    {
        return ['id' => $id, 'name' => $nombre, 'sku' => $sku, 'type' => 'VARIABLE', 'user_id' => 151057, 'sale_price' => null, 'suggested_price' => null,
            'privated_product' => false, 'active' => true, 'weight' => 1, 'length' => 1, 'width' => 1, 'height' => 1, 'categories' => [['id' => 26, 'name' => 'Jugueteria', 'parent_category' => 0]],
            'attributes' => [['id' => $id * 10, 'description' => 'COLOR', 'isVariation' => null, 'values' => array_map(fn ($v) => ['id' => $v[0] * 10, 'value' => $v[1], 'attribute_id' => $id * 10, 'attribute_name' => 'COLOR'], $vars)]],
            'variations' => array_map(fn ($v) => ['id' => $v[0], 'sku' => $v[2], 'sale_price' => '1000', 'suggested_price' => '2000', 'product_id' => $id, 'stock' => (string) $v[3],
                'attribute_values' => [['id' => $v[0] * 10, 'value' => $v[1], 'attribute_id' => $id * 10, 'attribute_name' => 'COLOR']],
                'warehouse_product_variation' => [['warehouse_id' => DC_BODEGA, 'variation_id' => $v[0], 'stock' => $v[3]]]], $vars),
            'warehouse_product' => []];
    }

    public function stock(int $productoId, ?int $variacionId = null): int
    {
        return EjecutarOperacionDropi::stockDe($this->productos[$productoId], $variacionId, DC_BODEGA);
    }

    public function instalar(): void
    {
        Http::fake(function (Request $q) {
            $url = $q->url();
            $ok = fn ($objects = [], $extra = []) => Http::response(['isSuccess' => true, 'status' => 200, 'message' => 'ok', 'objects' => $objects] + $extra);

            if (str_ends_with($url, '/products/index')) {
                // Como el real: con privated_product=null devuelve CERO productos.
                $pv = $q->data()['privated_product'] ?? null;
                if ($pv === null) {
                    return $ok([]);
                }
                $lista = array_values(array_filter($this->productos, fn ($p) => (bool) $p['privated_product'] === (bool) $pv));
                // Como el real: la palabra busca en el nombre y el SKU del producto (no en los de variación).
                $kw = mb_strtolower(trim((string) ($q->data()['keywords'] ?? '')));
                if ($kw !== '') {
                    $lista = array_values(array_filter($lista, fn ($p) => str_contains(mb_strtolower($p['name']), $kw) || str_contains(mb_strtolower((string) $p['sku']), $kw)));
                }

                return $ok(array_slice($lista, (int) $q['startData'], (int) $q['pageSize']));
            }
            if (str_ends_with($url, '/products/get_warehouses_stock')) {
                $vid = $q->data()['variation_id'] ?? null;
                $p = $vid ? collect($this->productos)->first(fn ($p) => collect($p['variations'])->contains('id', $vid)) : $this->productos[$q['product_id']];
                $filas = $vid
                    ? collect($p['variations'])->firstWhere('id', $vid)['warehouse_product_variation']
                    : $p['warehouse_product'];

                return $ok(array_map(fn ($w) => $w + ['fullName' => 'Mimitos(calle 37)', 'warehouse_white_brand' => false], $filas));
            }
            if (str_ends_with($url, '/productwarranty/create')) {
                $this->creados[$q['id']]['garantias'] = $q['warranties'];

                return $ok();
            }
            if ($q->method() === 'POST' && str_ends_with($url, '/products')) {
                $id = $this->siguienteId++;
                $vars = [];
                foreach ($q['variations'] as $k => $v) {
                    $vars[] = [$id * 10 + $k, $v['attribute_values'][0]['value'], $v['sku'], 0];
                }
                $this->productos[$id] = $vars ? self::variable($id, $q['name'], $q['sku'], $vars) : self::simple($id, $q['name'], $q['sku'], 0);
                $this->productos[$id]['warehouse_product'] = [];
                $this->creados[$id] = ['cuerpo' => $q->data()];

                return Http::response(['isSuccess' => true, 'message' => 'El item ha sido creado con exito!.', 'objects' => ['id' => $id, 'name' => $q['name'], 'variations' => []]]);
            }
            if (preg_match('#/products/(\d+)$#', $url, $m)) {
                $id = (int) $m[1];
                if ($q->method() === 'GET') {
                    return $ok($this->productos[$id]);
                }
                // PUT: valida el formato como el Dropi real y aplica los movimientos.
                $this->puts[] = ['id' => $id, 'cuerpo' => $q->data()];
                $p = &$this->productos[$id];
                $sel = $q['warehouselected'];
                if ($p['type'] === 'VARIABLE') {
                    if (! $sel || ! is_array($sel[0] ?? null) || isset($sel[0]['warehouse_id'])) {
                        return Http::response(['isSuccess' => false, 'message' => 'Trying to access array offset on value of type int'], 500);
                    }
                    $sel = array_merge(...$sel);
                }
                if ($this->ignorarPutDe === $id) {
                    return $ok();
                }
                foreach ($sel as $mv) {
                    if (! isset($mv['fullName']) && ! isset($mv['stock'])) {
                        return Http::response(['isSuccess' => false, 'message' => 'Undefined array key "fullName"'], 500);
                    }
                    $signo = $mv['type_movement'] === 'ENTRADA' ? 1 : -1;
                    $n = $signo * (int) $mv['quantity'];
                    if (! empty($mv['variation_id'])) {
                        foreach ($p['variations'] as &$v) {
                            if ($v['id'] === $mv['variation_id']) {
                                $v['warehouse_product_variation'] = $v['warehouse_product_variation'] ?: [['warehouse_id' => DC_BODEGA, 'variation_id' => $v['id'], 'stock' => 0]];
                                $v['warehouse_product_variation'][0]['stock'] += $n;
                            }
                        }
                        unset($v);
                    } else {
                        $p['warehouse_product'] = $p['warehouse_product'] ?: [['warehouse_id' => DC_BODEGA, 'stock' => 0]];
                        $p['warehouse_product'][0]['stock'] += $n;
                    }
                }

                return Http::response(['isSuccess' => true, 'status' => 200, 'message' => 'EL producto se ha actualizado con exito!.', 'objects' => []]);
            }

            return Http::response(['isSuccess' => false, 'message' => "ruta no simulada: {$q->method()} {$url}"], 404);
        });
    }
}

function dcFila(string $ref, string $nombre, float $cant, ?string $var = null, int $n = 2): array
{
    return ['fila' => $n, 'ref' => $ref, 'nombre' => $nombre, 'cantidad' => $cant, 'variaciones' => $var];
}

function dcPlan(array $filas): array
{
    return app(PlanificarCargaDropi::class)->planificar($filas, array_values(test()->dropi->productos), DC_BODEGA);
}

function dcExcel(array $filas): UploadedFile
{
    $libro = new Spreadsheet();
    $libro->getActiveSheet()->fromArray(array_merge([['PRODUCTO', 'CANT', 'COSTO', 'PRECIO DROPI', 'VARIACIONES']], $filas));
    $ruta = tempnam(sys_get_temp_dir(), 'dc') . '.xlsx';
    (new Xlsx($libro))->save($ruta);

    return new UploadedFile($ruta, 'inventario.xlsx', null, null, true);
}

/** La pantalla pide el catálogo de a una página hasta que la carga queda en borrador. */
function dcLeer(Carga $carga): Carga
{
    for ($i = 0; $i < 20 && $carga->refresh()->estado === Carga::LEYENDO; $i++) {
        test()->postJson("/app/dropi/carga-productos/{$carga->id}/leer")->assertOk();
    }

    return $carga->refresh();
}

function dcGerente(): \App\Models\User
{
    return \App\Models\User::factory()->create()->assignRole(\Spatie\Permission\Models\Role::findOrCreate('Aracely', 'web'));
}

// ───────────────────────── cliente ─────────────────────────

it('mueve stock de variaciones con el formato de la web: una lista por variación y el usuario de la sesión', function () {
    app(DropiWebClient::class)->moverStock(200, [
        ['variation_id' => 201, 'warehouse_id' => DC_BODEGA, 'quantity' => 5, 'type_movement' => 'SALIDA', 'concept' => 'x'],
        ['variation_id' => 202, 'warehouse_id' => DC_BODEGA, 'quantity' => 3, 'type_movement' => 'ENTRADA', 'concept' => 'x'],
    ]);

    $cuerpo = $this->dropi->puts[0]['cuerpo'];
    expect($cuerpo['user_id'])->toBe(DC_USUARIO)
        ->and($cuerpo['warehouselected'])->toHaveCount(2)
        ->and($cuerpo['warehouselected'][0][0])->toMatchArray(['variation_id' => 201, 'quantity' => '5', 'type_movement' => 'SALIDA'])
        ->and($cuerpo['variations'])->toHaveCount(2)
        ->and($cuerpo['attribute'][0]['isVariation'])->toBeNull()
        ->and($this->dropi->stock(200, 201))->toBe(100)
        ->and($this->dropi->stock(200, 202))->toBe(108);
});

it('mueve stock de un producto simple con lista plana y sin variaciones', function () {
    app(DropiWebClient::class)->moverStock(100, [['variation_id' => null, 'warehouse_id' => DC_BODEGA, 'quantity' => 1, 'type_movement' => 'ENTRADA', 'concept' => 'x']]);

    $cuerpo = $this->dropi->puts[0]['cuerpo'];
    expect($cuerpo['warehouselected'][0])->toMatchArray(['warehouse_id' => DC_BODEGA, 'quantity' => '1'])
        ->and($cuerpo['variations'])->toBe([])
        ->and($this->dropi->stock(100))->toBe(433);
});

it('no deja mandar un movimiento sin variación a un producto con variaciones', function () {
    app(DropiWebClient::class)->moverStock(200, [['variation_id' => null, 'warehouse_id' => DC_BODEGA, 'quantity' => 1, 'type_movement' => 'ENTRADA', 'concept' => 'x']]);
})->throws(InvalidArgumentException::class, 'necesita variation_id');

it('crea el producto con variaciones y sus cuatro garantías', function () {
    $r = app(DropiWebClient::class)->crearProducto([
        'nombre' => 'Nuevo', 'sku' => 'N-1', 'peso' => 1, 'largo' => 2, 'ancho' => 3, 'alto' => 4,
        'categorias' => [['id' => 17, 'name' => 'Bebé']],
        'variaciones' => [['valor' => 'Rojo', 'sku' => 'N-1-0', 'precio' => 1000, 'sugerido' => 2000], ['valor' => 'Azul', 'sku' => 'N-1-1', 'precio' => 1000, 'sugerido' => 2000]],
        'garantia_texto' => 'Con video',
    ]);

    $cuerpo = $this->dropi->creados[$r['id']]['cuerpo'];
    expect($cuerpo)->toMatchArray(['type' => 'VARIABLE', 'id' => null, 'user_id' => DC_USUARIO, 'sale_price' => null])
        ->and($cuerpo['attribute'][0]['values'][1])->toMatchArray(['id' => 0, 'value' => 'Azul'])
        ->and($cuerpo['variations'][0]['attribute_values'][0]['id'])->toBe('Rojo')
        ->and($this->dropi->creados[$r['id']]['garantias'])->toHaveCount(4)
        ->and($r['variaciones'])->toHaveKeys(['Rojo', 'Azul']);
});

it('el catálogo trae públicos y privados (Dropi no devuelve nada si no se dice cuáles)', function () {
    $this->dropi->productos[600]['privated_product'] = true;

    $ids = array_column(app(DropiWebClient::class)->catalogo(), 'id');

    expect($ids)->toHaveCount(6)->toContain(600)->toContain(100);
});

it('la vista previa lee el catálogo de a una página e incluye los privados', function () {
    $this->dropi->productos[600]['privated_product'] = true; // «Libro de estudio» privado
    $this->actingAs(dcGerente());
    $this->post('/app/dropi/carga-productos/excel', ['archivo' => dcExcel([['AND2410-526 LIBRO DE ESTUDIO', 2, 1, null, 'NO HAY VARIABLE']]), 'modo' => 'reemplazar', 'concepto' => 'Inventario noviembre']);
    $carga = Carga::latest('id')->first();

    $llamadas = 0;
    while ($carga->refresh()->estado === Carga::LEYENDO && $llamadas < 10) {
        $r = $this->postJson("/app/dropi/carga-productos/{$carga->id}/leer")->assertOk()->json();
        $llamadas++;
    }

    expect($llamadas)->toBe(2) // una página de públicos (5 < 50) y una de privados
        ->and($r)->toMatchArray(['estado' => 'borrador', 'leidos' => 6])
        ->and($carga->operaciones->first()->dropi_producto_id)->toBe(600);
});

it('procesar corta por tiempo y la pantalla vuelve a llamar hasta terminar', function () {
    $carga = Carga::create(['numero' => Carga::siguienteNumero(), 'origen' => 'excel', 'modo' => 'reemplazar', 'concepto' => 'Inventario prueba',
        'bodega_dropi_id' => DC_BODEGA, 'estado' => Carga::PROCESANDO, 'defaults_crear' => []]);
    foreach ([[100, null, 400], [500, null, 9]] as $k => [$id, $var, $cant]) {
        $carga->operaciones()->create(['fila' => $k + 2, 'tipo' => Op::ACTUALIZAR, 'estado' => Op::LISTO, 'dropi_producto_id' => $id,
            'detalle' => ['lineas' => [['variation_id' => $var, 'etiqueta' => 'P', 'cantidad' => $cant]]]]);
    }
    $this->actingAs(dcGerente());

    $r = $this->postJson("/app/dropi/carga-productos/{$carga->id}/procesar")->assertOk()->json();

    expect($r)->toMatchArray(['estado' => 'terminado', 'ok' => 2, 'pendientes' => 0])
        ->and($this->dropi->stock(100))->toBe(400)
        ->and($this->dropi->stock(500))->toBe(9);
});

// ───────────────────────── planificador ─────────────────────────

it('empareja por SKU, por la base del SKU de una variación y cambiando el prefijo DROP/AND', function () {
    $ops = collect(dcPlan([
        dcFila('8899-303', 'PATITO JUAN', 332),
        dcFila('2507-36', 'TETERO CON VÁLVULA 9OZ', 2, 'NO HAY VARIABLE'),
        dcFila('DROP2606-41', 'GUSANOS MÁGICOS', 178),
    ]))->keyBy('ref_excel');

    expect($ops['8899-303'])->toMatchArray(['tipo' => 'actualizar', 'estado' => 'listo', 'dropi_producto_id' => 100])
        ->and($ops['8899-303']['detalle']['lineas'][0])->toMatchArray(['stock_plan' => 432, 'cantidad' => 332.0])
        ->and($ops['2507-36']['dropi_producto_id'])->toBe(400)
        ->and(collect($ops['2507-36']['detalle']['lineas'])->firstWhere('variation_id', 403)['cantidad'])->toBe(2.0)
        ->and($ops['DROP2606-41']['dropi_producto_id'])->toBe(500)
        ->and($ops['DROP2606-41']['detalle']['como'])->toContain('otro prefijo');
});

it('reparte por color, avisa los colores que no existen y que la suma no cuadra', function () {
    $ops = collect(dcPlan([
        dcFila('DROP2606-59', 'GUITARRA ANIMALITOS', 216, '108 ROSADO- 108 AZUL'),
        dcFila('AND2605-25', 'PROCESADOR DE ALIMENTOS', 75, '19 BLACO- 19 AZUL- 19 VERDE- 18 ROSADO'),
    ]))->keyBy('ref_excel');

    expect($ops['DROP2606-59']['estado'])->toBe('listo')
        ->and(collect($ops['DROP2606-59']['detalle']['lineas'])->pluck('cantidad', 'variation_id')->all())->toBe([201 => 108.0, 202 => 108.0]);

    // Procesador: sin SKU en Dropi, casa por nombre; BLACO→BLANCO; AZUL no existe.
    expect($ops['AND2605-25'])->toMatchArray(['estado' => 'revisar', 'dropi_producto_id' => 300])
        ->and($ops['AND2605-25']['motivo'])->toContain('AZUL')
        ->and(collect($ops['AND2605-25']['detalle']['lineas'])->firstWhere('variation_id', 303)['cantidad'])->toBe(19.0);
});

it('deja para revisar lo parecido y propone crear lo que no existe', function () {
    $ops = collect(dcPlan([
        dcFila('CCA-64015', 'LIBRO DE ESTUDIO', 1),
        dcFila('557-6', 'PISTOLA DE BALONES', 43, '28 ROJO- 15 VERDE'),
    ]))->keyBy('ref_excel');

    expect($ops['CCA-64015'])->toMatchArray(['tipo' => 'actualizar', 'estado' => 'revisar', 'dropi_producto_id' => null])
        ->and($ops['CCA-64015']['candidato']['id'])->toBe(600)
        ->and($ops['557-6'])->toMatchArray(['tipo' => 'crear', 'estado' => 'revisar'])
        ->and($ops['557-6']['detalle']['variaciones'])->toHaveCount(2)
        ->and($ops['557-6']['detalle']['variaciones'][0])->toMatchArray(['valor' => 'Rojo', 'sku' => '557-6-0', 'cantidad' => 28.0]);
});

it('marca para revisar dos filas que cambian la misma variación', function () {
    $ops = dcPlan([dcFila('8899-303', 'PATITO JUAN', 10, null, 2), dcFila('8899-303', 'PATITO JUAN', 20, null, 3)]);

    expect(collect($ops)->pluck('estado')->unique()->all())->toBe(['revisar'])
        ->and($ops[0]['motivo'])->toContain('misma variación');
});

// ───────────────────────── ejecutar ─────────────────────────

function dcCarga(array $op, string $modo = 'reemplazar', array $defaults = []): Op
{
    $carga = Carga::create(['numero' => Carga::siguienteNumero(), 'origen' => 'excel', 'modo' => $modo, 'concepto' => 'Inventario prueba',
        'bodega_dropi_id' => DC_BODEGA, 'estado' => Carga::PROCESANDO, 'defaults_crear' => $defaults]);

    return $carga->operaciones()->create($op + ['estado' => Op::LISTO, 'fila' => 2]);
}

it('manda la diferencia contra el stock vivo y verifica releyendo', function () {
    $op = dcCarga(['tipo' => Op::ACTUALIZAR, 'ref_excel' => 'DROP2606-59', 'dropi_producto_id' => 200, 'detalle' => ['lineas' => [
        ['variation_id' => 201, 'etiqueta' => 'ROSADO', 'cantidad' => 100], ['variation_id' => 202, 'etiqueta' => 'AZUL', 'cantidad' => 110],
    ]]]);

    $op = app(EjecutarOperacionDropi::class)->handle($op);

    expect($op->error)->toBeNull();
    expect($op->estado)->toBe(Op::OK)
        ->and($this->dropi->stock(200, 201))->toBe(100)
        ->and($this->dropi->stock(200, 202))->toBe(110)
        ->and($op->detalle['lineas'][0])->toMatchArray(['antes' => 105, 'movimiento' => 'SALIDA', 'unidades' => 5, 'despues' => 100])
        ->and($op->detalle['lineas'][1])->toMatchArray(['movimiento' => 'ENTRADA', 'unidades' => 5]);
    $mov = $this->dropi->puts[0]['cuerpo']['warehouselected'][0][0];
    expect($mov['concept'])->toContain('Inventario prueba')->toContain('DC-');
});

it('en modo sumar entra la cantidad del Excel tal cual', function () {
    $op = dcCarga(['tipo' => Op::ACTUALIZAR, 'dropi_producto_id' => 100, 'detalle' => ['lineas' => [['variation_id' => null, 'etiqueta' => 'P', 'cantidad' => 8]]]], 'sumar');

    app(EjecutarOperacionDropi::class)->handle($op);

    expect($this->dropi->stock(100))->toBe(440);
});

it('no manda nada si ya tenía el stock pedido', function () {
    $op = dcCarga(['tipo' => Op::ACTUALIZAR, 'dropi_producto_id' => 100, 'detalle' => ['lineas' => [['variation_id' => null, 'etiqueta' => 'P', 'cantidad' => 432]]]]);

    $op = app(EjecutarOperacionDropi::class)->handle($op);

    expect($op->estado)->toBe(Op::OK)->and($this->dropi->puts)->toBe([])->and($op->motivo)->toContain('no se movió');
});

it('queda en error si Dropi dice OK pero el stock no cambió', function () {
    $this->dropi->ignorarPutDe = 100;
    $op = dcCarga(['tipo' => Op::ACTUALIZAR, 'dropi_producto_id' => 100, 'detalle' => ['lineas' => [['variation_id' => null, 'etiqueta' => 'P', 'cantidad' => 300]]]]);

    $op = app(EjecutarOperacionDropi::class)->handle($op);

    expect($op->estado)->toBe(Op::ERROR)->and($op->error)->toContain('se pidió 300 y quedó 432');
});

it('crea el producto, carga su stock inicial y lo enlaza al producto del ERP', function () {
    $erp = Producto::create(['referencia' => '557-6', 'nombre' => 'Pistola de balones', 'desglose_stock' => false]);
    $op = dcCarga(['tipo' => Op::CREAR, 'ref_excel' => '557-6', 'detalle' => [
        'nombre' => 'Pistola De Balones', 'sku' => '557-6', 'descripcion' => '', 'precio' => 16000, 'sugerido' => 35000, 'cantidad' => 43,
        'variaciones' => [['valor' => 'Rojo', 'sku' => '557-6-0', 'cantidad' => 28], ['valor' => 'Verde', 'sku' => '557-6-1', 'cantidad' => 15]],
    ]], 'reemplazar', ['categoria' => ['id' => 26, 'name' => 'Jugueteria'], 'peso' => 0.5, 'largo' => 20, 'ancho' => 10, 'alto' => 10, 'privado' => false, 'garantia_dias' => 10, 'garantia_texto' => 'Con video']);

    $op = app(EjecutarOperacionDropi::class)->handle($op);

    $id = $op->dropi_producto_id;
    expect($op->estado)->toBe(Op::OK)
        ->and($this->dropi->productos[$id]['name'])->toBe('Pistola De Balones')
        ->and($this->dropi->stock($id, $id * 10))->toBe(28)
        ->and($this->dropi->stock($id, $id * 10 + 1))->toBe(15)
        ->and($erp->fresh()->dropi_sku)->toBe((string) $id);
});

// ───────────────────────── pantalla ─────────────────────────

it('solo quien tiene el permiso entra', function () {
    $this->actingAs(\App\Models\User::factory()->create())->get('/app/dropi/carga-productos')->assertForbidden();
    $this->actingAs(dcGerente())->get('/app/dropi/carga-productos')->assertOk()->assertInertia(fn ($p) => $p->component('Dropi/CargaProductos/Index')->has('cargas'));
    expect($this->getJson('/app/dropi/carga-productos/buscar?q=patito')->json())->toHaveCount(1)
        ->and($this->getJson('/app/dropi/carga-productos/buscar?q=AND2410-441')->json('0.id'))->toBe(400)
        ->and($this->getJson('/app/dropi/carga-productos/buscar?q=600')->json('0.nombre'))->toBe('Libro de estudio');
});

it('del Excel a Dropi: vista previa, corregir una fila, confirmar y procesar por tandas', function () {
    $this->actingAs(dcGerente());

    $this->post('/app/dropi/carga-productos/excel', [
        'archivo' => dcExcel([
            ['8899-303 PATITO JUAN', 332, 11661, null, 'NO HAY VARIABLE'],
            ['DROP2606-59 GUITARRA ANIMALITOS', 216, 10758, null, '108 ROSADO- 100 AZUL'],
            ['557-6 PISTOLA DE BALONES', 43, 16102, null, '28 ROJO- 15 VERDE'],
        ]),
        'modo' => 'reemplazar',
        'concepto' => 'Inventario noviembre',
    ])->assertRedirect();

    $carga = Carga::latest('id')->first();
    // Subir no lee Dropi (en Hostinger se cortaba): nace «leyendo», sin filas planeadas.
    expect($carga->estado)->toBe(Carga::LEYENDO)->and($carga->operaciones)->toHaveCount(0);
    $this->get("/app/dropi/carga-productos/{$carga->id}")->assertOk()->assertInertia(fn ($p) => $p->where('carga.estado', 'leyendo')->where('carga.filas_excel', 3));

    $carga = dcLeer($carga);
    $ops = $carga->operaciones->keyBy('ref_excel');
    expect(\Illuminate\Support\Facades\Storage::disk('local')->exists("dropi-cargas/catalogo-{$carga->id}.json"))->toBeFalse();

    // La vista previa arma lo que la pantalla necesita.
    $this->get("/app/dropi/carga-productos/{$carga->id}")->assertOk()->assertInertia(fn ($p) => $p
        ->component('Dropi/CargaProductos/Show')
        ->where('carga.editable', true)
        ->has('operaciones', 3)
        ->where('resumen.listo', 1)
        ->has('categorias', 2)
        ->where('operaciones.1.detalle.lineas.0.stock_plan', 105));

    expect($carga->estado)->toBe(Carga::BORRADOR)
        ->and($ops['8899-303']->estado)->toBe(Op::LISTO)
        ->and($ops['DROP2606-59']->estado)->toBe(Op::REVISAR) // suma 208 ≠ 216
        ->and($ops['557-6']->tipo)->toBe(Op::CREAR);
    expect($this->dropi->puts)->toBe([]); // la vista previa no escribe en Dropi

    // Corrige la guitarra y le pone precio a la pistola.
    $this->put("/app/dropi/carga-productos/{$carga->id}/operaciones/{$ops['DROP2606-59']->id}", ['accion' => 'guardar', 'lineas' => [['cantidad' => 108], ['cantidad' => 108]]]);
    $this->put("/app/dropi/carga-productos/{$carga->id}/operaciones/{$ops['557-6']->id}", ['accion' => 'guardar', 'detalle' => ['precio' => 16000, 'sugerido' => 35000]]);
    expect($ops['DROP2606-59']->fresh()->estado)->toBe(Op::LISTO)->and($ops['557-6']->fresh()->estado)->toBe(Op::LISTO);

    // Sin los datos para crear, no deja confirmar.
    $this->post("/app/dropi/carga-productos/{$carga->id}/confirmar")->assertSessionHasErrors('confirmar');

    $this->put("/app/dropi/carga-productos/{$carga->id}", ['concepto' => 'Inventario noviembre', 'modo' => 'reemplazar', 'defaults' => [
        'categoria_id' => 26, 'peso' => 0.5, 'largo' => 20, 'ancho' => 10, 'alto' => 10, 'privado' => false, 'garantia_dias' => 10, 'garantia_texto' => 'Con video',
    ]])->assertSessionHasNoErrors();
    $this->post("/app/dropi/carga-productos/{$carga->id}/confirmar")->assertSessionHasNoErrors();

    $r = $this->postJson("/app/dropi/carga-productos/{$carga->id}/procesar")->assertOk()->json();

    expect($r)->toMatchArray(['estado' => 'terminado', 'ok' => 3, 'errores' => 0, 'pendientes' => 0])
        ->and($this->dropi->stock(100))->toBe(332)
        ->and($this->dropi->stock(200, 202))->toBe(108);
});

it('una fila sin emparejar se resuelve eligiendo el candidato', function () {
    $this->actingAs(dcGerente());
    $this->post('/app/dropi/carga-productos/excel', ['archivo' => dcExcel([['CCA-64015 LIBRO DE ESTUDIO', 1, 11078, null, 'NO HAY VARIABLE']]), 'modo' => 'reemplazar', 'concepto' => 'Inventario noviembre']);
    $op = dcLeer(Carga::latest('id')->first())->operaciones->first();
    expect($op->estado)->toBe(Op::REVISAR);

    $this->put("/app/dropi/carga-productos/{$op->carga_id}/operaciones/{$op->id}", ['accion' => 'usar_producto', 'dropi_producto_id' => 600]);

    expect($op->fresh())->estado->toBe(Op::LISTO)->dropi_producto_id->toBe(600);
});

it('tras confirmar no se puede editar la carga', function () {
    $op = dcCarga(['tipo' => Op::ACTUALIZAR, 'dropi_producto_id' => 100, 'detalle' => ['lineas' => [['variation_id' => null, 'etiqueta' => 'P', 'cantidad' => 1]]]]);
    $this->actingAs(dcGerente())
        ->put("/app/dropi/carga-productos/{$op->carga_id}/operaciones/{$op->id}", ['accion' => 'omitir'])
        ->assertStatus(422);
});

// ───────────────────────── razón por fila y Excel ─────────────────────────

it('cada fila manda su propia razón a Dropi y la razón se puede editar después', function () {
    $op = dcCarga(['tipo' => Op::ACTUALIZAR, 'dropi_producto_id' => 100, 'razon' => 'Sobrante del conteo de bodega',
        'detalle' => ['lineas' => [['variation_id' => null, 'etiqueta' => 'P', 'cantidad' => 2]]]], 'sumar');

    app(EjecutarOperacionDropi::class)->handle($op);

    expect($this->dropi->puts[0]['cuerpo']['warehouselected'][0]['concept'])->toStartWith('Sobrante del conteo de bodega · DC-')
        ->and($op->fresh()->razon_enviada)->toBe('Sobrante del conteo de bodega');

    // Ya terminada, se edita en el ERP; lo enviado a Dropi queda como estaba.
    $op->carga->forceFill(['estado' => Carga::TERMINADO])->save();
    $this->actingAs(dcGerente())
        ->put("/app/dropi/carga-productos/{$op->carga_id}/operaciones/{$op->id}/razon", ['razon' => 'Devolución de cliente'])
        ->assertRedirect();
    expect($op->fresh())->razon->toBe('Devolución de cliente')->razon_enviada->toBe('Sobrante del conteo de bodega');

    // Vacía = vuelve al concepto de la carga.
    $this->put("/app/dropi/carga-productos/{$op->carga_id}/operaciones/{$op->id}/razon", ['razon' => '']);
    expect($op->fresh()->razon)->toBeNull()
        ->and(EjecutarOperacionDropi::razon($op->carga, $op->fresh()))->toBe('Inventario prueba');
});

it('el Excel del resultado dice qué se actualizó, qué se creó y qué no, con su razón', function () {
    $hecha = dcCarga(['tipo' => Op::ACTUALIZAR, 'ref_excel' => '8899-303', 'nombre_excel' => 'PATITO JUAN', 'dropi_producto_id' => 100,
        'detalle' => ['lineas' => [['variation_id' => null, 'etiqueta' => 'Producto', 'cantidad' => 8]]]], 'sumar');
    app(EjecutarOperacionDropi::class)->handle($hecha);
    $carga = $hecha->carga;
    $carga->operaciones()->create(['fila' => 3, 'ref_excel' => '557-6', 'nombre_excel' => 'PISTOLA', 'tipo' => Op::CREAR, 'estado' => Op::REVISAR,
        'motivo' => 'Falta el precio y el precio sugerido.', 'razon' => 'Producto nuevo de importación', 'detalle' => ['nombre' => 'Pistola', 'variaciones' => []]]);

    $r = $this->actingAs(dcGerente())->get("/app/dropi/carga-productos/{$carga->id}/excel")->assertOk();
    $ruta = tempnam(sys_get_temp_dir(), 'dcx') . '.xlsx';
    file_put_contents($ruta, $r->streamedContent());
    $libro = \PhpOffice\PhpSpreadsheet\IOFactory::load($ruta);
    $filas = $libro->getSheetByName('Productos')->toArray(null, true, false, false);

    expect($libro->getSheetNames())->toBe(['Resumen', 'Productos'])
        ->and($filas[1])->toMatchArray([1 => '8899-303', 5 => 'Actualizado', 7 => 100, 10 => 'Inventario prueba'])
        ->and($filas[1][9])->toContain('ENTRADA 8 (432 → 440)')
        ->and($filas[2])->toMatchArray([1 => '557-6', 5 => 'Pendiente: crear', 10 => 'Producto nuevo de importación'])
        ->and($filas[2][6])->toContain('Falta el precio');
});

// ───────────────────────── primero el inventario del ERP (CI-), luego Dropi ─────────────────────────

function dcBodegaErp(): \App\Modules\Dropi\Models\InventarioUbicacion
{
    return \App\Modules\Dropi\Models\InventarioUbicacion::firstOrCreate(['codigo' => 'DC-ERP'], ['nombre' => 'Bodega ERP', 'activa' => true, 'categoria' => 'venta']);
}

function dcCargaConIngreso(array $filas, string $modo = 'sumar', array $ingreso = []): Carga
{
    test()->post('/app/dropi/carga-productos/excel', ['archivo' => dcExcel($filas), 'modo' => $modo, 'concepto' => 'INTRODUCCION DE PRODUCTOS DROPI ERP']);
    $carga = dcLeer(Carga::latest('id')->first());
    test()->put("/app/dropi/carga-productos/{$carga->id}", ['concepto' => 'INTRODUCCION DE PRODUCTOS DROPI ERP', 'modo' => $modo, 'ingreso_erp' => $ingreso + [
        'activo' => true, 'motivo' => 'saldo_inicial', 'observacion' => 'Inventario recibido en bodega', 'ubicacion_id' => dcBodegaErp()->id,
    ]])->assertSessionHasNoErrors();

    return $carga->refresh();
}

it('al confirmar registra primero el ingreso al ERP (CI- con kardex, costo y asiento) y después manda a Dropi', function () {
    \Illuminate\Support\Facades\Queue::fake(); // los productos nuevos se envían a SIIGO por cola
    $this->actingAs(dcGerente());
    $existente = Producto::create(['referencia' => '8899-303', 'nombre' => 'Patito Juan', 'desglose_stock' => false, 'precio_proveedor' => 0]);

    $carga = dcCargaConIngreso([
        ['8899-303 PATITO JUAN', 10, 11661, null, 'NO HAY VARIABLE'],
        ['NUEVO-1 PRODUCTO QUE EL ERP NO TIENE', 3, 2000, null, 'NO HAY VARIABLE'],
    ]);
    expect($this->dropi->puts)->toBe([]);

    $this->post("/app/dropi/carga-productos/{$carga->id}/confirmar")->assertSessionHasNoErrors();
    $carga->refresh();

    // 1 · el ERP: un CI- con las dos filas, el producto nuevo creado y el costo del Excel
    $ci = \App\Modules\Inventario\Models\CargaInventario::findOrFail($carga->carga_inventario_id);
    $nuevo = Producto::where('referencia', 'NUEVO-1')->sole();
    expect($ci->motivo->value)->toBe('saldo_inicial')
        ->and($ci->canal)->toBe('dropi')
        ->and((float) $ci->total_unidades)->toBe(13.0)
        ->and((float) $ci->total_valor)->toBe(10 * 11661 + 3 * 2000.0)
        ->and((float) $existente->fresh()->precio_proveedor)->toBe(11661.0) // estaba en 0: lo llena
        ->and($nuevo->desglose_stock)->toBeFalse()
        ->and((float) $nuevo->precio_proveedor)->toBe(2000.0)
        ->and(InventarioMovimiento::where('referencia_tipo', \App\Modules\Inventario\Models\CargaInventario::class)->where('referencia_id', $ci->id)->count())->toBe(2)
        ->and($carga->ingreso_erp['resultado'])->toMatchArray(['creados' => 1, 'actualizados' => 1, 'movimientos' => 2])
        ->and($carga->ingreso_erp['resultado']['filas']['NUEVO-1'])->toBe('creado en el ERP');
    $asiento = \App\Modules\Cartera\Models\MovimientoContable::where('origen_type', \App\Modules\Inventario\Models\CargaInventario::class)->where('origen_id', $ci->id)->get();
    expect((float) $asiento->sum('debe'))->toBe(122610.0)->and((float) $asiento->sum('haber'))->toBe(122610.0);

    // 2 · después Dropi: el Patito suma sus 10
    $this->postJson("/app/dropi/carga-productos/{$carga->id}/procesar")->assertOk();
    expect($this->dropi->stock(100))->toBe(442);

    // Confirmar de nuevo (otra carga) no duplica el ingreso de ésta.
    expect(fn () => app(\App\Modules\Dropi\Actions\RegistrarIngresoErpDesdeCarga::class)->handle($carga->fresh()))->not->toThrow(Throwable::class);
    expect(InventarioMovimiento::where('notas', 'like', "{$carga->numero} · Ingreso al ERP%")->count())->toBe(2);
});

it('no registra ingreso al ERP si el Excel dice cuánto debe quedar, ni manda nada a Dropi', function () {
    $this->actingAs(dcGerente());
    $carga = dcCargaConIngreso([['8899-303 PATITO JUAN', 10, 11661, null, 'NO HAY VARIABLE']], 'reemplazar');

    $this->post("/app/dropi/carga-productos/{$carga->id}/confirmar")->assertSessionHasErrors('confirmar');

    expect($carga->fresh()->estado)->toBe(Carga::BORRADOR)
        ->and($carga->fresh()->carga_inventario_id)->toBeNull()
        ->and($this->dropi->puts)->toBe([]);
});

it('una compra al ERP exige el proveedor antes de confirmar', function () {
    $this->actingAs(dcGerente());
    $carga = dcCargaConIngreso([['8899-303 PATITO JUAN', 10, 11661, null, 'NO HAY VARIABLE']], 'sumar', ['motivo' => 'compra']);

    $this->post("/app/dropi/carga-productos/{$carga->id}/confirmar")->assertSessionHasErrors(['confirmar' => 'Para registrar el ingreso al inventario del ERP falta: el proveedor.']);
});

it('el ingreso al ERP usa el producto traído de Dropi aunque la referencia del Excel sea otra', function () {
    \Illuminate\Support\Facades\Queue::fake();
    $this->actingAs(dcGerente());
    // Así quedó el ERP tras reimportar desde Dropi: referencia de Dropi y su id guardado.
    $erp = Producto::create(['referencia' => 'AND2606-41', 'nombre' => 'Gusanos magicos moving', 'desglose_stock' => false, 'precio_proveedor' => 0]);
    $erp->forceFill(['dropi_sku' => '500'])->save(); // no es asignable en masa

    $carga = dcCargaConIngreso([['DROP2606-41 GUSANOS MÁGICOS', 178, 4754, null, 'NO HAY VARIABLE']]);
    $this->post("/app/dropi/carga-productos/{$carga->id}/confirmar")->assertSessionHasNoErrors();

    expect(Producto::where('referencia', 'DROP2606-41')->exists())->toBeFalse() // no se duplicó
        ->and((int) InventarioMovimiento::where('producto_id', $erp->id)->sum('cantidad'))->toBe(178)
        ->and((float) $erp->fresh()->precio_proveedor)->toBe(4754.0)
        ->and($carga->fresh()->ingreso_erp['resultado'])->toMatchArray(['creados' => 0, 'actualizados' => 1]);
});

it('el ingreso al ERP reconoce la otra referencia del producto y no crea uno repetido (5-dic-2026)', function () {
    \Illuminate\Support\Facades\Queue::fake();
    $this->actingAs(dcGerente());
    $erp = Producto::create(['referencia' => 'GB-777', 'nombre' => 'Patito Juan', 'desglose_stock' => false, 'precio_proveedor' => 0]);
    $erp->agregarReferencia('8899-303', 'la del sistema anterior', null);

    $carga = dcCargaConIngreso([['8899-303 PATITO JUAN', 3, 2000, null, 'NO HAY VARIABLE']]);
    $this->post("/app/dropi/carga-productos/{$carga->id}/confirmar")->assertSessionHasNoErrors();

    expect(Producto::where('referencia', '8899-303')->exists())->toBeFalse()
        ->and((int) InventarioMovimiento::where('producto_id', $erp->id)->sum('cantidad'))->toBe(3)
        ->and($carga->fresh()->ingreso_erp['resultado'])->toMatchArray(['creados' => 0, 'actualizados' => 1]);
});

/*
 * «Vincular con el ERP» en el otro sentido y el stock que sube al recibir
 * (reunión con la señora Lahida, 24-nov-2026: de 16 productos del SA383, 15 no
 * existían en Dropi y la recepción no tenía a dónde mandar el stock).
 */
describe('lo recibido en el ERP llega a Dropi (24-nov-2026)', function () {
    beforeEach(function () {
        \Illuminate\Support\Facades\Queue::fake();
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->seed(\Database\Seeders\PermisosSeeder::class);
        $u = \App\Models\User::factory()->create();
        $u->assignRole(\Spatie\Permission\Models\Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
        $this->actingAs($u);
        $this->bodegaErp = \App\Modules\Dropi\Models\InventarioUbicacion::create(['codigo' => 'VD-RA1', 'nombre' => 'Rack A · Nivel 01',
            'categoria' => \App\Modules\Dropi\Enums\CategoriaUbicacion::Venta, 'activa' => true, 'disponible_para_venta' => true]);
        $this->proveedor = \App\Models\Contacto::create(['tipo_documento' => 'NIT', 'numero_documento' => '901738354', 'nombre_completo' => 'GREAT BABY', 'es_proveedor' => true, 'en_dropi' => true, 'activo' => true]);
        // La foto del catálogo de Dropi, como la deja «Leer de Dropi».
        \Illuminate\Support\Facades\Storage::disk('local')->put(\App\Modules\Dropi\Services\CatalogoDropi::FOTO, json_encode([
            'leido_at' => now()->toIso8601String(),
            'productos' => array_map(fn ($p) => \App\Modules\Dropi\Services\CatalogoDropi::resumir($p), array_values($this->dropi->productos)),
        ]));
    });

    it('lo recibido que Dropi no conoce aparece en «Del ERP, no están en Dropi»; lo vinculado no', function () {
        $nuevo = vdProducto('VD-TIB', 'TIBURON');
        $conDropi = vdProducto('VD-PAT', 'Patito');
        $conDropi->forceFill(['dropi_sku' => '100'])->save();
        vdRecibir([[$nuevo, null, 192], [$conDropi, null, 10]]);

        $lista = app(\App\Modules\Dropi\Services\ProductosSinDropi::class)->lista();

        expect(array_column($lista, 'referencia'))->toBe(['VD-TIB'])
            ->and($lista[0]['stock'])->toBe(192);
    });

    it('«Asociar» vincula cada llave de Dropi con la ficha y «Igualar» deja en Dropi el stock del ERP', function () {
        $p = vdProducto('VD-PAT', 'Pato de hule');
        vdRecibir([[$p, null, 20]]);
        $servicio = app(\App\Modules\Dropi\Services\ProductosSinDropi::class);

        $servicio->asociar($p, 100, auth()->id());

        expect($p->fresh()->dropi_sku)->toBe('100')
            ->and(\App\Modules\Dropi\Models\DropiVinculoProducto::where('sku_dropi', '8899-303')->value('producto_id'))->toBe($p->id)
            ->and($servicio->lista())->toBe([]);

        // Igualar: borrador con el antes y el después; nada sube hasta ejecutarlo.
        $carga = $servicio->cargaIgualar($p->fresh(), auth()->id());
        $op = $carga->operaciones()->first();
        expect($carga->estado)->toBe(Carga::BORRADOR)
            ->and($op->estado)->toBe(Op::LISTO)
            ->and($this->dropi->stock(100))->toBe(432);

        app(EjecutarOperacionDropi::class)->handle($op);

        expect($op->fresh()->estado)->toBe(Op::OK)
            ->and($this->dropi->stock(100))->toBe(20);
    });

    it('«Igualar con Dropi» de una compra arma una sola carga con sus vinculados, y otro clic la reabre (25-nov-2026)', function () {
        $vinculado = vdProducto('VD-IGU', 'Pato de hule');
        $sinDropi = vdProducto('VD-NUE', 'Tambor');
        vdRecibir([[$vinculado, null, 20], [$sinDropi, null, 5]]);
        $servicio = app(\App\Modules\Dropi\Services\ProductosSinDropi::class);
        $servicio->asociar($vinculado, 100, auth()->id());

        // Como el SA383: lo recibido antes del envío automático no está en Dropi.
        $carga = $servicio->cargaIgualarVarios([$vinculado->fresh(), $sinDropi->fresh()], 'Igualar con Dropi OC-PRUEBA', auth()->id());
        $op = $carga->operaciones()->sole();
        expect($carga->estado)->toBe(Carga::BORRADOR)
            ->and($op->ref_excel)->toBe('VD-IGU')
            ->and((int) $op->cantidad_excel)->toBe(20)
            ->and($this->dropi->stock(100))->toBe(432); // nada sube hasta ejecutarla

        expect($servicio->cargaIgualarVarios([$vinculado->fresh()], 'Igualar con Dropi OC-PRUEBA', auth()->id())->id)->toBe($carga->id)
            ->and($servicio->cargaIgualarVarios([$sinDropi->fresh()], 'Igualar con Dropi OC-OTRA', auth()->id()))->toBeNull();

        app(EjecutarOperacionDropi::class)->handle($op);
        expect($this->dropi->stock(100))->toBe(20);
    });

    it('«Igualar con Dropi» está en «Vincular con el ERP»: un modal con los vinculados y lleva a la carga', function () {
        $p = vdProducto('VD-MOD', 'Pato de hule');
        vdRecibir([[$p, null, 20]]);
        app(\App\Modules\Dropi\Services\ProductosSinDropi::class)->asociar($p, 100, auth()->id());
        \Filament\Facades\Filament::setCurrentPanel('admin');

        \Livewire\Livewire::test(\App\Modules\Dropi\Filament\Pages\ProductosDeDropi::class)
            ->callAction('igualarDropi', data: ['productos' => [$p->id]])
            ->assertHasNoActionErrors()
            ->assertRedirect();

        $carga = Carga::where('concepto', 'Igualar con Dropi: VD-MOD')->sole();
        expect($carga->estado)->toBe(Carga::BORRADOR)
            ->and($carga->operaciones()->sole()->ref_excel)->toBe('VD-MOD');
    });

    it('«Asociar» no vincula nada si a la ficha le falta un color de Dropi', function () {
        $p = vdProducto('VD-GUI', 'Guitarra', ['ROSADO']);

        expect(fn () => app(\App\Modules\Dropi\Services\ProductosSinDropi::class)->asociar($p, 200, auth()->id()))
            ->toThrow(\DomainException::class, 'AZUL');

        expect(\App\Modules\Dropi\Models\DropiVinculoProducto::count())->toBe(0)
            ->and($p->fresh()->dropi_sku)->toBeNull();
    });

    it('«Crear en Dropi» arma el producto con los colores y el stock del ERP y nace vinculado por color', function () {
        $p = vdProducto('VD-CAR', 'Carro didáctico', ['ROJO', 'AZUL']);
        [$rojo, $azul] = [$p->variantes->firstWhere('color_nombre', 'ROJO'), $p->variantes->firstWhere('color_nombre', 'AZUL')];
        vdRecibir([[$p, $rojo, 5], [$p, $azul, 3]]);

        $carga = app(\App\Modules\Dropi\Services\ProductosSinDropi::class)->cargaCrear($p, auth()->id());
        $op = $carga->operaciones()->first();
        expect($op->tipo)->toBe(Op::CREAR)
            ->and(collect($op->detalle['variaciones'])->pluck('cantidad', 'valor')->all())->toBe(['Rojo' => 5, 'Azul' => 3]);

        // Lo que bodega llena en la carga antes de confirmar.
        $carga->forceFill(['defaults_crear' => ['categoria' => ['id' => 26, 'name' => 'Jugueteria'], 'peso' => 1, 'largo' => 10, 'ancho' => 10, 'alto' => 10,
            'privado' => false, 'garantia_dias' => 10, 'garantia_texto' => 'Garantía por defectos de fábrica']])->save();
        $op->forceFill(['estado' => Op::LISTO, 'detalle' => ['precio' => 20000, 'sugerido' => 40000] + $op->detalle])->save();

        app(EjecutarOperacionDropi::class)->handle($op);

        $op->refresh();
        $id = $op->dropi_producto_id;
        $vars = collect($this->dropi->productos[$id]['variations'])->mapWithKeys(fn ($v) => [$v['attribute_values'][0]['value'] => $v['id']]);
        expect($op->estado)->toBe(Op::OK)
            ->and($p->fresh()->dropi_sku)->toBe((string) $id)
            ->and($this->dropi->stock($id, $vars['Rojo']))->toBe(5)
            ->and($this->dropi->stock($id, $vars['Azul']))->toBe(3)
            ->and(\App\Modules\Dropi\Models\DropiVinculoProducto::where('sku_dropi', 'DV-' . $vars['Rojo'])->value('variante_id'))->toBe($rojo->id)
            ->and(\App\Modules\Dropi\Models\DropiVinculoProducto::where('sku_dropi', 'DV-' . $vars['Azul'])->value('variante_id'))->toBe($azul->id);
    });

    it('un segundo clic en «Crear en Dropi» reabre la carga abierta en vez de armar otra (dos serían dos productos en Dropi)', function () {
        $p = vdProducto('VD-DOS', 'Tambor');
        vdRecibir([[$p, null, 4]]);
        $servicio = app(\App\Modules\Dropi\Services\ProductosSinDropi::class);

        $primera = $servicio->cargaCrear($p, auth()->id());
        expect($servicio->cargaCrear($p, auth()->id())->id)->toBe($primera->id)
            ->and(\App\Modules\Dropi\Models\DropiCargaProducto::whereHas('operaciones', fn ($q) => $q->where('tipo', Op::CREAR))->count())->toBe(1);

        // Ya terminada, sí se puede armar otra (por ejemplo, si falló en Dropi y se reintenta).
        $primera->forceFill(['estado' => \App\Modules\Dropi\Models\DropiCargaProducto::TERMINADO])->save();
        expect($servicio->cargaCrear($p, auth()->id())->id)->not->toBe($primera->id);
    });

    it('al recibir, lo apto se SUMA al stock de Dropi y queda la carga como constancia; lo que Dropi no conoce queda omitido', function () {
        $guitarra = vdProducto('VD-GUI', 'Guitarra', ['ROSADO', 'AZUL']);
        $guitarra->forceFill(['dropi_sku' => '200'])->save();
        $sinDropi = vdProducto('VD-TIB', 'TIBURON');
        $rec = vdRecibir([
            [$guitarra, $guitarra->variantes->firstWhere('color_nombre', 'ROSADO'), 4],
            [$guitarra, $guitarra->variantes->firstWhere('color_nombre', 'AZUL'), 6],
            [$sinDropi, null, 192],
        ]);

        \Illuminate\Support\Facades\Queue::assertPushed(\App\Modules\Dropi\Jobs\EnviarStockRecepcionADropiJob::class);
        app()->call([new \App\Modules\Dropi\Jobs\EnviarStockRecepcionADropiJob($rec->id), 'handle']);

        $carga = Carga::where('recepcion_id', $rec->id)->firstOrFail();
        $ops = $carga->operaciones->keyBy('ref_excel');
        expect($carga->estado)->toBe(Carga::TERMINADO)
            ->and($carga->modo)->toBe('sumar')
            ->and($ops['VD-GUI']->estado)->toBe(Op::OK)
            ->and($ops['VD-TIB']->estado)->toBe(Op::OMITIDO)
            ->and($this->dropi->stock(200, 201))->toBe(105 + 4)
            ->and($this->dropi->stock(200, 202))->toBe(105 + 6);

        // Si el job corre otra vez no suma dos veces.
        app()->call([new \App\Modules\Dropi\Jobs\EnviarStockRecepcionADropiJob($rec->id), 'handle']);
        expect($this->dropi->stock(200, 201))->toBe(109)
            ->and(Carga::where('recepcion_id', $rec->id)->count())->toBe(1);
    });

    it('saldo en consignación: lo recibido sale primero de lo que tiene la distribuidora y solo lo propio se suma a Dropi (audio de Ara, 11-dic)', function () {
        $p = vdProducto('VD-CON', 'Celular de juguete');
        $p->forceFill(['dropi_sku' => '100', 'consignacion' => true])->save();
        $cs = \App\Modules\Dropi\Services\ConsignacionDropi::class;
        $cs::fijarSaldo('p:'.$p->id, 200, 'Lo que Ara ya había puesto', auth()->id());

        // Llegan 150 de la distribuidora: todo sale del saldo, Dropi no cambia.
        $rec = vdRecibir([[$p, null, 150]]);
        app()->call([new \App\Modules\Dropi\Jobs\EnviarStockRecepcionADropiJob($rec->id), 'handle']);
        $op = Carga::where('recepcion_id', $rec->id)->firstOrFail()->operaciones->first();
        expect($op->estado)->toBe(Op::OMITIDO)
            ->and($op->motivo)->toContain('150 de consignación')
            ->and($this->dropi->stock(100))->toBe(432)
            ->and($cs::saldo('p:'.$p->id))->toBe(50);

        // El job otra vez no descuenta dos veces.
        app()->call([new \App\Modules\Dropi\Jobs\EnviarStockRecepcionADropiJob($rec->id), 'handle']);
        expect($cs::saldo('p:'.$p->id))->toBe(50);

        // Llegan 80: 50 son de consignación y 30 son compra propia, que sí suben.
        $rec2 = vdRecibir([[$p, null, 80]]);
        app()->call([new \App\Modules\Dropi\Jobs\EnviarStockRecepcionADropiJob($rec2->id), 'handle']);
        $op2 = Carga::where('recepcion_id', $rec2->id)->firstOrFail()->operaciones->first();
        expect($op2->estado)->toBe(Op::OK)
            ->and($op2->motivo)->toContain('50 de consignación')
            ->and($this->dropi->stock(100))->toBe(432 + 30)
            ->and($cs::saldo('p:'.$p->id))->toBe(0);

        // Sin saldo, aunque siga marcado por consignación, lo que llega es propio y se suma.
        $rec3 = vdRecibir([[$p, null, 10]]);
        app()->call([new \App\Modules\Dropi\Jobs\EnviarStockRecepcionADropiJob($rec3->id), 'handle']);
        expect($this->dropi->stock(100))->toBe(472);
    });

    it('el saldo en consignación va por color', function () {
        $g = vdProducto('VD-GUI', 'Guitarra', ['ROSADO', 'AZUL']);
        $g->forceFill(['dropi_sku' => '200', 'consignacion' => true])->save();
        [$rosado, $azul] = [$g->variantes->firstWhere('color_nombre', 'ROSADO'), $g->variantes->firstWhere('color_nombre', 'AZUL')];
        $cs = \App\Modules\Dropi\Services\ConsignacionDropi::class;
        $cs::fijarSaldo('v:'.$rosado->id, 5, 'Saldo inicial', auth()->id());

        $rec = vdRecibir([[$g, $rosado, 4], [$g, $azul, 6]]);
        app()->call([new \App\Modules\Dropi\Jobs\EnviarStockRecepcionADropiJob($rec->id), 'handle']);

        expect($this->dropi->stock(200, 201))->toBe(105)
            ->and($this->dropi->stock(200, 202))->toBe(105 + 6)
            ->and($cs::saldo('v:'.$rosado->id))->toBe(1)
            ->and($cs::saldo('v:'.$azul->id))->toBe(0);
    });

    it('con la regla apagada no sube nada', function () {
        \App\Support\Reglas::set('dropi.stock_al_recibir', '0');
        $p = vdProducto('VD-PAT', 'Pato');
        $p->forceFill(['dropi_sku' => '100'])->save();
        $rec = vdRecibir([[$p, null, 10]]);

        app()->call([new \App\Modules\Dropi\Jobs\EnviarStockRecepcionADropiJob($rec->id), 'handle']);

        expect(Carga::where('recepcion_id', $rec->id)->exists())->toBeFalse()
            ->and($this->dropi->stock(100))->toBe(432);
    });

    describe('cambiar la variante de lo recibido (16-dic-2026)', function () {
        beforeEach(function () {
            $this->guitarra = vdProducto('VD-GUI', 'Guitarra', ['ROSADO', 'AZUL']);
            $this->guitarra->forceFill(['dropi_sku' => '200'])->save();
            $this->rosado = $this->guitarra->variantes->firstWhere('color_nombre', 'ROSADO');
            $this->azul = $this->guitarra->variantes->firstWhere('color_nombre', 'AZUL');
            $this->saldo = fn ($v, $u = null) => (int) InventarioMovimiento::where('variante_id', $v->id)->when($u, fn ($q) => $q->where('ubicacion_id', $u))->sum('cantidad');
            $this->rec = vdRecibir([[$this->guitarra, $this->rosado, 10]]);
            $this->subir = fn () => app()->call([new \App\Modules\Dropi\Jobs\EnviarStockRecepcionADropiJob($this->rec->id), 'handle']);
            $this->cambiar = fn (int $n, $a = null, $fila = null) => \App\Modules\Dropi\Actions\CambiarVarianteRecibida::run(
                $fila ?? $this->rec->items()->orderBy('id')->value('id'), ($a ?? $this->azul)->id, $n, 'Llegó de otro color', auth()->user());
            $this->correrJob = function () {
                $job = null;
                \Illuminate\Support\Facades\Queue::assertPushed(\App\Modules\Dropi\Jobs\CambiarVarianteEnDropiJob::class, function ($j) use (&$job) {
                    $job = $j;

                    return true;
                });
                app()->call([$job, 'handle']);

                return $job;
            };
        });

        it('pasa una parte al otro color: mismo rack, mismo costo, la línea partida y Dropi corregido una sola vez', function () {
            ($this->subir)();
            expect($this->dropi->stock(200, 201))->toBe(115);
            $valor = fn () => (float) InventarioMovimiento::where('producto_id', $this->guitarra->id)->selectRaw('SUM(cantidad * costo_unit) v')->value('v');
            $antes = $valor();

            \Filament\Facades\Filament::setCurrentPanel('admin');
            \Livewire\Livewire::test(\App\Modules\Dropi\Filament\Pages\RecepcionesDropi::class)
                ->callTableAction('cambiarVariante', $this->rec, ['linea' => $this->rec->items()->value('id'), 'variante_id' => $this->azul->id,
                    'cantidad' => 4, 'motivo' => 'Llegó de otro color'])->assertHasNoTableActionErrors();

            expect(($this->saldo)($this->rosado))->toBe(6)
                ->and(($this->saldo)($this->azul, $this->bodegaErp->id))->toBe(4)
                ->and($valor())->toBe($antes)
                ->and($this->rec->items()->orderBy('id')->get()->map(fn ($i) => [$i->variante_id, (int) $i->cantidad_recibida, (float) $i->subtotal])->all())
                    ->toBe([[$this->rosado->id, 6, 6000.0], [$this->azul->id, 4, 4000.0]])
                ->and((float) $this->rec->fresh()->total_recibido)->toBe((float) $this->rec->total_recibido);
            $m = InventarioMovimiento::where('tipo', 'reclasificacion_entrada')->sole();
            expect($m->notas)->toContain('ROSADO → AZUL', 'Llegó de otro color')->and($m->user_id)->toBe(auth()->id())
                ->and(\App\Modules\Dropi\Filament\Pages\KardexDropi::explicar($m)[0])->toBe('Cambio de variante');

            $job = ($this->correrJob)();
            app()->call([$job, 'handle']);
            expect($this->dropi->stock(200, 201))->toBe(111)->and($this->dropi->stock(200, 202))->toBe(109)
                ->and(Carga::where('origen', 'variante')->sole()->operaciones->sole()->estado)->toBe(Op::OK);
            \Livewire\Livewire::withQueryParams(['orden' => $this->rec->orden_id])->test(\App\Modules\Dropi\Filament\Pages\VerOrdenCompraDropi::class)
                ->assertSee('Corregido en Dropi')->assertActionVisible('cambiarVariante');
        });

        it('cambia la línea completa sin partirla y en Dropi baja sólo lo que queda sin vender', function () {
            ($this->subir)();
            // En Dropi ya se vendieron casi todos los rosados.
            app(DropiWebClient::class)->moverStock(200, [['variation_id' => 201, 'warehouse_id' => DC_BODEGA, 'quantity' => 112, 'type_movement' => 'SALIDA', 'concept' => 'x']]);
            ($this->cambiar)(10);
            ($this->correrJob)();

            expect($this->rec->items()->count())->toBe(1)->and($this->rec->items()->value('variante_id'))->toBe($this->azul->id)
                ->and($this->dropi->stock(200, 201))->toBe(0)->and($this->dropi->stock(200, 202))->toBe(115);
        });

        it('si la caja se trasladó de rack, se cambia donde está, y lo que ya salió no se cambia', function () {
            ($this->subir)();
            $otro = \App\Modules\Dropi\Models\InventarioUbicacion::create(['codigo' => 'VD-RA2', 'nombre' => 'Rack A · Nivel 02',
                'categoria' => \App\Modules\Dropi\Enums\CategoriaUbicacion::Venta, 'activa' => true, 'disponible_para_venta' => true]);
            foreach ([[$this->bodegaErp->id, -10], [$otro->id, 7]] as [$u, $n]) {
                InventarioMovimiento::create(['variante_id' => $this->rosado->id, 'ubicacion_id' => $u, 'tipo' => $n > 0 ? 'traslado_entrada' : 'traslado_salida', 'cantidad' => $n, 'costo_unit' => 1000]);
            }
            expect(fn () => ($this->cambiar)(8))->toThrow(\App\Support\PasoNoPermitido::class, 'En bodega quedan 7');
            ($this->cambiar)(7);
            expect(($this->saldo)($this->azul, $otro->id))->toBe(7)->and(($this->saldo)($this->rosado))->toBe(0);
        });

        it('no deja cambiar antes de que suba a Dropi, a la misma variante, a otro producto ni sin motivo', function () {
            $paso = \App\Support\PasoNoPermitido::class;
            expect(fn () => ($this->cambiar)(2))->toThrow($paso, 'todavía se está subiendo');
            ($this->subir)();
            $ajena = vdProducto('VD-OTR', 'Otro', ['VERDE'])->variantes->first();
            expect(fn () => ($this->cambiar)(2, $this->rosado))->toThrow($paso, 'otra variante')
                ->and(fn () => ($this->cambiar)(2, $ajena))->toThrow($paso, 'otra variante')
                ->and(fn () => ($this->cambiar)(11))->toThrow($paso, 'sólo tiene 10')
                ->and(fn () => ($this->cambiar)(0))->toThrow($paso)
                ->and(($this->saldo)($this->rosado))->toBe(10);
            \Illuminate\Support\Facades\Queue::assertNotPushed(\App\Modules\Dropi\Jobs\CambiarVarianteEnDropiJob::class);
        });

        it('si el color no está en Dropi o lo recibido no subió, no mueve nada allá y dice qué hacer', function () {
            ($this->subir)();
            $morado = \App\Modules\Dropi\Models\ProductoVariante::create(['producto_id' => $this->guitarra->id, 'color_nombre' => 'MORADO', 'color_codigo' => 'MOR', 'codigo_barras' => 'VD-GUI-MOR']);
            ($this->cambiar)(2, $morado);
            ($this->correrJob)();
            $op = Carga::where('origen', 'variante')->sole()->operaciones->sole();
            expect($op->estado)->toBe(Op::OMITIDO)->and($op->motivo)->toContain('MORADO', 'a mano')
                ->and($this->dropi->stock(200, 201))->toBe(115);

            Carga::where('origen', 'recepcion')->sole()->operaciones()->update(['estado' => Op::ERROR]);
            ($this->cambiar)(1);
            ($this->correrJob)();
            expect(Carga::where('origen', 'variante')->latest('id')->first()->operaciones->sole()->motivo)->toContain('no alcanzó a subir')
                ->and($this->dropi->stock(200, 201))->toBe(115);
        });
    });
});

/** Compra de Dropi aprobada y recibida apta: [[producto, variante|null, cantidad], …]. */
function vdRecibir(array $lineas): \App\Modules\Compras\Models\RecepcionCompra
{
    $oc = \App\Modules\Compras\Actions\CrearOrdenCompra::run([
        'proveedor_id' => test()->proveedor->id, 'bodega_id' => test()->bodegaErp->id, 'tipo' => 'nacional',
        'moneda' => 'COP', 'tasa_cambio' => 1, 'linea_negocio' => \App\Modules\Contabilidad\Enums\LineaNegocio::Dropi,
        'items' => array_map(fn ($l) => ['producto_id' => $l[0]->id, 'variante_id' => $l[1]?->id, 'descripcion' => $l[0]->nombre,
            'cantidad' => $l[2], 'precio_unit' => 1000, 'descuento_pct' => 0, 'iva_pct' => 0], $lineas),
    ]);
    \App\Modules\Compras\Actions\AprobarOrdenCompra::run($oc);

    return \App\Modules\Compras\Actions\RegistrarRecepcion::run([
        'orden_id' => $oc->id, 'factura_proveedor' => 'SA383',
        'items' => $oc->items->map(fn ($i) => ['orden_item_id' => $i->id, 'cantidad_recibida' => $i->cantidad, 'clasificacion' => 'apto'])->all(),
    ]);
}

function vdProducto(string $ref, string $nombre, array $colores = []): Producto
{
    $p = Producto::sinKardexAutomatico(fn () => Producto::create(['referencia' => $ref, 'nombre' => $nombre, 'activo' => true, 'desglose_stock' => $colores !== []]));
    foreach ($colores as $c) {
        \App\Modules\Dropi\Models\ProductoVariante::create(['producto_id' => $p->id, 'color_nombre' => $c, 'color_codigo' => $c, 'codigo_barras' => "{$ref}-{$c}"]);
    }

    return $p->load('variantes');
}

// ───────────────────────── plantilla del ERP (4-dic-2026) ─────────────────────────

function dcPlantilla(array $filas): UploadedFile
{
    $libro = new Spreadsheet();
    $libro->getActiveSheet()->fromArray(array_merge([\App\Modules\Dropi\Services\LeerExcelProductosDropi::PLANTILLA], $filas));
    $ruta = tempnam(sys_get_temp_dir(), 'dcp') . '.xlsx';
    (new Xlsx($libro))->save($ruta);

    return new UploadedFile($ruta, 'plantilla.xlsx', null, null, true);
}

it('la plantilla se descarga con sus columnas, la hoja vacía y los ejemplos aparte', function () {
    $this->actingAs(dcGerente());

    $r = $this->get('/app/dropi/carga-productos/plantilla')->assertOk();
    $ruta = tempnam(sys_get_temp_dir(), 'pl') . '.xlsx';
    file_put_contents($ruta, $r->streamedContent());
    $libro = \PhpOffice\PhpSpreadsheet\IOFactory::load($ruta);

    expect($libro->getSheetNames())->toBe(['Productos', 'Cómo se llena', 'Categorías', 'Racks'])
        ->and($libro->getSheet(0)->toArray()[0])->toBe(\App\Modules\Dropi\Services\LeerExcelProductosDropi::PLANTILLA)
        ->and($libro->getSheet(0)->getHighestRow())->toBe(1);
});

it('con la plantilla, un producto nuevo con sus precios queda listo y se crea con sus medidas y su categoría', function () {
    $this->actingAs(dcGerente());

    $this->post('/app/dropi/carga-productos/excel', [
        'archivo' => dcPlantilla([
            // Ya existe en Dropi: solo stock.
            ['8899-303', 'Patito Juan', '', '', 300, '', '', '', '', '', '', '', ''],
            // Nuevo, sin variaciones, con todo.
            ['CEP-001', 'Cepillo dental infantil', 'Cepillo con base', '', 24, 9000, 19900, 5200, 0.2, 25, 8, 8, 'Jugueteria'],
            // Nuevo con tres colores: los datos solo en su primera fila.
            ['CUAT-002', 'Cuatrimoto montable', '', 'ROJO', 4, 320000, 459900, '', 12, 90, 50, 55, 'jugueteria'],
            ['CUAT-002', '', '', 'AZUL', 6, '', '', '', '', '', '', '', ''],
            ['CUAT-002', '', '', 'ROSADO', 2, '', '', '', '', '', '', '', ''],
            // Sin precio y con una categoría que no está en Dropi: a revisar.
            ['SINP-1', 'Sin precio', '', '', 5, '', '', '', '', '', '', '', ''],
            ['CAT-9', 'Categoría rara', '', '', 5, 1000, 2000, '', '', '', '', '', 'Inventada'],
        ]),
        'modo' => 'sumar',
        'concepto' => 'Productos nuevos diciembre',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $carga = dcLeer(Carga::latest('id')->first());
    $ops = $carga->operaciones->keyBy('ref_excel');

    expect($ops)->toHaveCount(5)
        ->and($ops['8899-303']->tipo)->toBe(Op::ACTUALIZAR)
        ->and($ops['CEP-001']->only(['tipo', 'estado']))->toBe(['tipo' => Op::CREAR, 'estado' => Op::LISTO])
        ->and($ops['CEP-001']->detalle)->toMatchArray(['precio' => 9000.0, 'sugerido' => 19900.0, 'descripcion' => 'Cepillo con base', 'peso' => 0.2, 'categoria' => ['id' => 26, 'name' => 'Jugueteria', 'parent_category' => 0]])
        ->and($ops['CUAT-002']->estado)->toBe(Op::LISTO)
        ->and((float) $ops['CUAT-002']->cantidad_excel)->toBe(12.0)
        ->and(array_column($ops['CUAT-002']->detalle['variaciones'], 'valor'))->toBe(['Rojo', 'Azul', 'Rosado'])
        ->and(array_column($ops['CUAT-002']->detalle['variaciones'], 'cantidad'))->toEqual([4, 6, 2])
        ->and($ops['SINP-1']->estado)->toBe(Op::REVISAR)
        ->and($ops['SINP-1']->motivo)->toContain('precio')
        ->and($ops['CAT-9']->estado)->toBe(Op::REVISAR)
        ->and($ops['CAT-9']->motivo)->toContain('Inventada');

    // Las filas traen categoría y medidas: de la carga solo hace falta la garantía.
    $this->put("/app/dropi/carga-productos/{$carga->id}", ['concepto' => 'Productos nuevos diciembre', 'modo' => 'sumar', 'defaults' => [
        'privado' => false, 'garantia_dias' => 10, 'garantia_texto' => 'Con video',
    ]])->assertSessionHasNoErrors();
    $this->post("/app/dropi/carga-productos/{$carga->id}/confirmar")->assertSessionHasNoErrors();
    $r = $this->postJson("/app/dropi/carga-productos/{$carga->id}/procesar")->assertOk()->json();
    expect($r)->toMatchArray(['estado' => 'terminado', 'errores' => 0]);

    $lav = collect($this->dropi->creados)->first(fn ($c) => ($c['cuerpo']['sku'] ?? null) === 'CEP-001')['cuerpo'];
    expect($lav)->toMatchArray(['name' => 'Cepillo Dental Infantil', 'sale_price' => 9000.0, 'suggested_price' => 19900.0, 'weight' => 0.2, 'length' => 25.0, 'type' => 'SIMPLE'])
        ->and($lav['categories'][0]['id'])->toBe(26);
    $cuat = collect($this->dropi->creados)->first(fn ($c) => ($c['cuerpo']['sku'] ?? null) === 'CUAT-002')['cuerpo'];
    expect($cuat['type'])->toBe('VARIABLE')->and($cuat['weight'])->toBe(12.0)->and($cuat['variations'])->toHaveCount(3);
});

it('sin categoría ni medidas en la fila, se piden en los datos de la carga como antes', function () {
    $this->actingAs(dcGerente());
    $this->post('/app/dropi/carga-productos/excel', [
        'archivo' => dcPlantilla([['NUEVO-1', 'Producto nuevo', '', '', 3, 1000, 2500, '', '', '', '', '', '']]),
        'modo' => 'sumar', 'concepto' => 'Productos nuevos diciembre',
    ]);
    $carga = dcLeer(Carga::latest('id')->first());
    expect($carga->operaciones->first()->estado)->toBe(Op::LISTO);

    $this->post("/app/dropi/carga-productos/{$carga->id}/confirmar")->assertSessionHasErrors('confirmar');
});

// ───────────────────────── RACK en la plantilla (5-dic-2026) ─────────────────────────

function dcRack(string $codigo, \App\Modules\Dropi\Models\InventarioUbicacion $bodega): \App\Modules\Dropi\Models\InventarioUbicacion
{
    [$r, $s, $n] = explode('-', $codigo);

    return \App\Modules\Dropi\Models\InventarioUbicacion::create([
        'codigo' => $codigo, 'nombre' => "Rack {$codigo}", 'bodega_id' => $bodega->id,
        'pasillo' => ltrim($r, 'R'), 'estante' => ltrim($s, 'S'), 'nivel' => ltrim($n, 'N'),
        'activa' => true, 'categoria' => 'venta',
    ]);
}

/** Sube la plantilla y deja la carga lista para confirmar (con o sin ingreso al ERP). */
function dcPlantillaCarga(array $filas, ?array $ingreso = null): Carga
{
    test()->post('/app/dropi/carga-productos/excel', ['archivo' => dcPlantilla($filas), 'modo' => 'sumar', 'concepto' => 'Mercancia con rack'])
        ->assertSessionHasNoErrors();
    $carga = dcLeer(Carga::latest('id')->first());
    test()->put("/app/dropi/carga-productos/{$carga->id}", ['concepto' => 'Mercancia con rack', 'modo' => 'sumar'] + ($ingreso === null ? [] : ['ingreso_erp' => $ingreso + [
        'activo' => true, 'motivo' => 'saldo_inicial', 'observacion' => 'Inventario recibido en bodega',
    ]]))->assertSessionHasNoErrors();

    return $carga->refresh();
}

it('el RACK de la plantilla deja las unidades en esa posición de la bodega y el producto recuerda dónde vive', function () {
    \Illuminate\Support\Facades\Queue::fake();
    $this->actingAs(dcGerente());
    $bodega = dcBodegaErp();
    $r1 = dcRack('R12-S1-N1', $bodega);
    $r2 = dcRack('R12-S1-N2', $bodega);
    $patito = Producto::create(['referencia' => '8899-303', 'nombre' => 'Patito Juan', 'desglose_stock' => false, 'precio_proveedor' => 1000]);

    $carga = dcPlantillaCarga([
        ['8899-303', 'Patito Juan', '', '', 10, '', '', '', '', '', '', '', '', 'R12-S1-N1'],
        ['8899-303', '', '', '', 5, '', '', '', '', '', '', '', '', 'r12 - s1 - n2'], // se escribe como sea
        ['8899-303', '', '', '', 3, '', '', '', '', '', '', '', '', ''],              // sin rack: a la bodega
    ], ['ubicacion_id' => $bodega->id]);
    expect($carga->operaciones->first()->estado)->toBe(Op::LISTO);

    $this->post("/app/dropi/carga-productos/{$carga->id}/confirmar")->assertSessionHasNoErrors();

    $saldo = fn ($u) => (int) InventarioMovimiento::where('producto_id', $patito->id)->where('ubicacion_id', $u)->sum('cantidad');
    expect($saldo($r1->id))->toBe(10)
        ->and($saldo($r2->id))->toBe(5)
        ->and($saldo($bodega->id))->toBe(3)
        ->and($patito->fresh()->posicion_bodega)->toBe('R12-S1-N1, R12-S1-N2')
        ->and((float) \App\Modules\Inventario\Models\CargaInventario::findOrFail($carga->fresh()->carga_inventario_id)->total_unidades)->toBe(18.0);

    // Dropi recibe las 18 juntas: allá no hay racks.
    $this->postJson("/app/dropi/carga-productos/{$carga->id}/procesar")->assertOk();
    expect($this->dropi->stock(100))->toBe(450);
});

it('un RACK que no existe en el ERP deja la fila a revisar y no inventa la posición', function () {
    $this->actingAs(dcGerente());
    dcRack('R12-S1-N1', dcBodegaErp());

    $carga = dcPlantillaCarga([['8899-303', 'Patito Juan', '', '', 10, '', '', '', '', '', '', '', '', 'R99-S9-N9']]);
    $op = $carga->operaciones->first();

    expect($op->estado)->toBe(Op::REVISAR)
        ->and($op->motivo)->toContain('R99-S9-N9')
        ->and(\App\Modules\Dropi\Models\InventarioUbicacion::where('codigo', 'R99-S9-N9')->exists())->toBeFalse();
});

it('no confirma el ingreso si el RACK es de otra bodega', function () {
    $this->actingAs(dcGerente());
    $otra = \App\Modules\Dropi\Models\InventarioUbicacion::create(['codigo' => 'OTRA', 'nombre' => 'Otra bodega', 'activa' => true, 'categoria' => 'venta']);
    dcRack('R5-S1-N1', $otra);

    $carga = dcPlantillaCarga([['8899-303', 'Patito Juan', '', '', 10, '', '', '', '', '', '', '', '', 'R5-S1-N1']], ['ubicacion_id' => dcBodegaErp()->id]);

    $this->post("/app/dropi/carga-productos/{$carga->id}/confirmar")->assertSessionHasErrors('confirmar');
    expect(session('errors')->first('confirmar'))->toContain('R5-S1-N1')
        ->and($carga->fresh()->estado)->toBe(Carga::BORRADOR)
        ->and(InventarioMovimiento::count())->toBe(0);
});

it('sin ingreso al ERP el stock no se mueve, pero el producto anota su rack', function () {
    $this->actingAs(dcGerente());
    dcRack('R6-S2-N1', dcBodegaErp());
    $patito = Producto::create(['referencia' => '8899-303', 'nombre' => 'Patito Juan', 'desglose_stock' => false, 'precio_proveedor' => 0]);

    $carga = dcPlantillaCarga([['8899-303', 'Patito Juan', '', '', 10, '', '', '', '', '', '', '', '', 'R6-S2-N1']]);
    $this->post("/app/dropi/carga-productos/{$carga->id}/confirmar")->assertSessionHasNoErrors();

    expect($patito->fresh()->posicion_bodega)->toBe('R6-S2-N1')
        ->and(InventarioMovimiento::where('producto_id', $patito->id)->count())->toBe(0);
});

// ───────────────────────── carga de consignación (11-dic-2026) ─────────────────────────

it('«Subir stock en consignación» arma la carga del producto y lo que sube queda como saldo, sin tocar el inventario del ERP', function () {
    $this->actingAs(dcGerente());
    $p = Producto::sinKardexAutomatico(fn () => Producto::create(['referencia' => 'CS-PAT', 'nombre' => 'Patito', 'activo' => true, 'desglose_stock' => false]));
    $p->forceFill(['dropi_sku' => '100'])->save();

    $this->get('/app/dropi/carga-productos/consignacion/100')->assertRedirect();
    $carga = Carga::latest('id')->firstOrFail();
    expect($carga->consignacion)->toBeTrue()->and($carga->modo)->toBe('sumar');

    // De consignación no lleva ingreso al ERP: esas unidades no están en la bodega.
    $this->put("/app/dropi/carga-productos/{$carga->id}", ['concepto' => 'Stock en consignación', 'modo' => 'sumar', 'consignacion' => true, 'ingreso_erp' => ['activo' => true]])->assertRedirect();
    expect($carga->fresh()->ingreso_erp['activo'])->toBeFalse()->and($carga->fresh()->consignacion)->toBeTrue();

    // Ara escribe cuánto sube y confirma.
    $op = $carga->operaciones()->firstOrFail();
    $detalle = $op->detalle;
    $detalle['lineas'][0]['cantidad'] = 200;
    $op->forceFill(['detalle' => $detalle, 'estado' => Op::LISTO])->save();
    $this->post("/app/dropi/carga-productos/{$carga->id}/confirmar")->assertRedirect();
    app(EjecutarOperacionDropi::class)->handle($op->refresh());

    expect($op->refresh()->estado)->toBe(Op::OK)
        ->and($this->dropi->stock(100))->toBe(432 + 200)
        ->and(\App\Modules\Dropi\Services\ConsignacionDropi::saldo('p:'.$p->id))->toBe(200)
        ->and($p->fresh()->consignacion)->toBeTrue()
        ->and(InventarioMovimiento::where('producto_id', $p->id)->exists())->toBeFalse();

    // Ejecutarla otra vez no anota dos veces.
    app(\App\Modules\Dropi\Services\ConsignacionDropi::class)->anotarCarga($op->refresh());
    expect(\App\Modules\Dropi\Services\ConsignacionDropi::saldo('p:'.$p->id))->toBe(200);

});

it('la tarjeta separa lo de la bodega de lo que tiene la distribuidora', function () {
    $p = Producto::sinKardexAutomatico(fn () => Producto::create(['referencia' => 'CS-TAR', 'nombre' => 'Tarjeta', 'activo' => true, 'desglose_stock' => false, 'consignacion' => true]));
    $bodega = \App\Modules\Dropi\Models\InventarioUbicacion::create(['codigo' => 'CS-B1', 'nombre' => 'Bodega', 'activa' => true, 'categoria' => 'venta']);
    InventarioMovimiento::create(['producto_id' => $p->id, 'ubicacion_id' => $bodega->id, 'tipo' => 'entrada_compra', 'cantidad' => 6, 'costo_unit' => 1000]);
    \App\Modules\Dropi\Services\ConsignacionDropi::fijarSaldo('p:'.$p->id, 200, 'Saldo inicial', null);

    $tarjeta = ['nombre' => 'Tarjeta', 'consignacion' => true, 'variaciones' => [['variacion' => null, 'llave_erp' => 'p:'.$p->id]]];
    expect(\App\Modules\Dropi\Filament\Pages\MisProductosDropi::consignacionDe($tarjeta, \App\Modules\Dropi\Services\ConsignacionDropi::saldos()))
        ->toBe(['bodega' => 6, 'consignacion' => 200])
        ->and(\App\Modules\Dropi\Filament\Pages\MisProductosDropi::consignacionDe(['consignacion' => false, 'variaciones' => []], []))->toBeNull()
        ->and(fn () => \App\Modules\Dropi\Services\ConsignacionDropi::fijarSaldo('p:'.$p->id, -1, 'x', null))->toThrow(\InvalidArgumentException::class);
});
