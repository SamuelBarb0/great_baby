<?php

/**
 * Informe de precios (reunión con Laida, 9-dic-2026, punto 14): lo que tiene
 * stock con su precio de Dropi y el sugerido, por categoría; marca lo que no
 * tiene precio y lo que se vende por debajo del costo.
 */

use App\Models\User;
use App\Modules\Catalogo\Models\Categoria;
use App\Modules\Dropi\Filament\Pages\CatalogoProductosDropi;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Modules\Dropi\Services\InformePreciosDropi;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Illuminate\Support\Facades\Queue::fake();
    $u = InventarioUbicacion::create(['codigo' => 'IP-B', 'nombre' => 'Bodega', 'categoria' => 'venta', 'activa' => true]);
    $did = Categoria::create(['codigo' => 'IPDID', 'nombre' => 'DIDACTICOS', 'activa' => true]);
    $entra = fn (array $x) => InventarioMovimiento::create($x + ['ubicacion_id' => $u->id, 'tipo' => 'entrada_compra']);

    // Con precio y margen: costo 10.000, Dropi 15.000, sugerido 25.000.
    // Los precios los escribe SincronizarPreciosDropi con forceFill (no son fillable).
    $precios = fn ($m, array $x) => tap($m)->forceFill($x)->save();
    $this->bloques = Producto::create(['referencia' => 'IP-BLO', 'nombre' => 'Bloques', 'activo' => true, 'desglose_stock' => false, 'categoria_id' => $did->id]);
    $precios($this->bloques, ['precio_dropi' => 15000, 'precio_sugerido_dropi' => 25000, 'precios_dropi_at' => '2026-12-10 09:00:00']);
    $entra(['producto_id' => $this->bloques->id, 'cantidad' => 6, 'costo_unit' => 10000]);

    // Con colores: el ROJO tiene precio propio, el AZUL usa el del producto.
    $this->coche = Producto::create(['referencia' => 'IP-COC', 'nombre' => 'Coche', 'activo' => true, 'desglose_stock' => true, 'categoria_id' => $did->id]);
    $precios($this->coche, ['precio_dropi' => 80000, 'precio_sugerido_dropi' => 120000]);
    $rojo = ProductoVariante::create(['producto_id' => $this->coche->id, 'color_nombre' => 'ROJO', 'color_codigo' => 'R', 'codigo_barras' => 'IP-COC-R']);
    $precios($rojo, ['precio_dropi' => 85000, 'precio_sugerido_dropi' => 130000]);
    $azul = ProductoVariante::create(['producto_id' => $this->coche->id, 'color_nombre' => 'AZUL', 'color_codigo' => 'A', 'codigo_barras' => 'IP-COC-A']);
    $entra(['producto_id' => $this->coche->id, 'variante_id' => $rojo->id, 'cantidad' => 2, 'costo_unit' => 60000]);
    $entra(['producto_id' => $this->coche->id, 'variante_id' => $azul->id, 'cantidad' => 1, 'costo_unit' => 60000]);

    // Por debajo del costo, sin precio y sin stock.
    $barato = Producto::create(['referencia' => 'IP-BAR', 'nombre' => 'Barato', 'activo' => true, 'desglose_stock' => false]);
    $precios($barato, ['precio_dropi' => 4000, 'precio_sugerido_dropi' => 9000]);
    $entra(['producto_id' => $barato->id, 'cantidad' => 3, 'costo_unit' => 5000]);
    $sinPrecio = Producto::create(['referencia' => 'IP-SIN', 'nombre' => 'Sin precio', 'activo' => true, 'desglose_stock' => false]);
    $entra(['producto_id' => $sinPrecio->id, 'cantidad' => 4, 'costo_unit' => 2000]);
    $agotado = Producto::create(['referencia' => 'IP-AGO', 'nombre' => 'Agotado', 'activo' => true, 'desglose_stock' => false]);
    $precios($agotado, ['precio_dropi' => 1000]);
    $entra(['producto_id' => $agotado->id, 'cantidad' => 2, 'costo_unit' => 500]);
    InventarioMovimiento::create(['producto_id' => $agotado->id, 'ubicacion_id' => $u->id, 'tipo' => 'egreso', 'cantidad' => -2, 'costo_unit' => 500]);
});

it('trae lo que tiene stock con sus precios, margen y ganancia, por categoría, y marca lo que hay que revisar', function () {
    $inf = app(InformePreciosDropi::class)->generar();
    $filas = collect($inf['grupos'])->flatMap(fn ($g) => collect($g['filas'])->map(fn ($f) => $f + ['categoria' => $g['categoria']]))->keyBy('referencia');

    expect($inf['productos'])->toBe(5)
        ->and($filas->keys()->all())->not->toContain('IP-AGO')
        ->and(array_column($inf['grupos'], 'categoria'))->toBe(['DIDACTICOS', InformePreciosDropi::SIN_CATEGORIA])
        ->and($filas['IP-BLO'])->toMatchArray(['stock' => 6.0, 'costo' => 10000.0, 'precio_dropi' => 15000.0, 'sugerido' => 25000.0, 'margen_pct' => 50.0, 'ganancia_dropshipper' => 10000.0, 'estado' => InformePreciosDropi::OK])
        ->and($filas['IP-COC-R'])->toMatchArray(['descripcion' => 'Coche · ROJO', 'precio_dropi' => 85000.0, 'sugerido' => 130000.0])
        ->and($filas['IP-COC-A'])->toMatchArray(['precio_dropi' => 80000.0, 'sugerido' => 120000.0])
        ->and($filas['IP-BAR']['estado'])->toBe(InformePreciosDropi::BAJO_COSTO)
        ->and($filas['IP-SIN'])->toMatchArray(['estado' => InformePreciosDropi::SIN_PRECIO, 'precio_dropi' => null, 'margen_pct' => null])
        ->and($inf['sin_precio'])->toBe(1)
        ->and($inf['bajo_costo'])->toBe(1)
        ->and($inf['precios_at'])->toBe('2026-12-10 09:00')
        // Sin foto del catálogo no se inventa una lectura.
        ->and($inf['leido_at'])->toBeNull();
});

it('se baja en Excel desde «Buscar producto», con el resumen y las filas marcadas', function () {
    $this->seed(\Database\Seeders\PermisosSeeder::class);
    $aracely = User::factory()->create();
    $aracely->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    Filament::setCurrentPanel('admin');
    $this->actingAs($aracely);

    Livewire::test(CatalogoProductosDropi::class)->callAction('informePrecios')->assertFileDownloaded();

    $servicio = app(InformePreciosDropi::class);
    $hoja = \PhpOffice\PhpSpreadsheet\IOFactory::load($ruta = $servicio->excel($servicio->generar()))->getActiveSheet();
    $texto = collect($hoja->toArray(null, false, false))->map(fn ($f) => implode('|', array_map(fn ($c) => (string) $c, $f)));
    @unlink($ruta);

    expect($texto->first(fn ($f) => str_contains($f, '5 referencias con stock · 1 sin precio de Dropi · 1 con precio de Dropi por debajo del costo')))->not->toBeNull()
        ->and($texto->first(fn ($f) => str_starts_with($f, 'IP-BAR|') && str_contains($f, 'por debajo del costo')))->not->toBeNull()
        ->and($texto->first(fn ($f) => str_starts_with($f, 'IP-BLO|Bloques|6|10000|15000|25000|0.5|10000')))->not->toBeNull();
});
