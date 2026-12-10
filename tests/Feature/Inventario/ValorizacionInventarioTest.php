<?php

/**
 * Valorización de inventario por categoría (reunión con Laida, 9-dic-2026,
 * punto 8): referencia, descripción, cantidad, costo y total, con subtotal por
 * categoría. El del inventario inicial tiene que cuadrar con la carga y su
 * asiento: es lo que se le entrega a Ana como saldos iniciales.
 */

use App\Models\User;
use App\Modules\Catalogo\Models\Categoria;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Modules\Inventario\Actions\RegistrarCargaInventario;
use App\Modules\Inventario\Models\CargaInventario;
use App\Modules\Inventario\Services\ValorizacionInventario;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Illuminate\Support\Facades\Queue::fake();
    $this->bodega = InventarioUbicacion::create(['codigo' => 'VAL-B', 'nombre' => 'Bodega', 'categoria' => 'venta', 'activa' => true]);
    $this->rack = InventarioUbicacion::create(['codigo' => 'VAL-R1', 'nombre' => 'Rack 1', 'categoria' => 'venta', 'activa' => true]);
    $didacticos = Categoria::create(['codigo' => 'VDID', 'nombre' => 'DIDACTICOS', 'activa' => true]);
    $grandes = Categoria::create(['codigo' => 'VGRA', 'nombre' => 'ARTICULOS GRANDES', 'activa' => true]);

    $this->bloques = Producto::create(['referencia' => 'VAL-BLO', 'nombre' => 'Bloques', 'activo' => true, 'desglose_stock' => false, 'categoria_id' => $didacticos->id]);
    $this->coche = Producto::create(['referencia' => 'VAL-COC', 'nombre' => 'Coche', 'activo' => true, 'desglose_stock' => true, 'categoria_id' => $grandes->id]);
    $this->cocheRojo = ProductoVariante::create(['producto_id' => $this->coche->id, 'color_nombre' => 'ROJO', 'color_codigo' => 'R', 'codigo_barras' => '7701234567890']);
    $this->suelto = Producto::create(['referencia' => 'VAL-SUE', 'nombre' => 'Sonajero', 'activo' => true, 'desglose_stock' => false]);

    $this->carga = CargaInventario::create([
        'numero' => 'CI-TEST-000001', 'motivo' => 'saldo_inicial', 'observacion' => 'Arranque', 'ubicacion_id' => $this->bodega->id,
        'canal' => 'dropi', 'cuenta_contrapartida' => '3705',
    ]);
    $mov = fn (array $x) => InventarioMovimiento::create($x + ['tipo' => 'carga_inicial_cliente', 'referencia_tipo' => CargaInventario::class, 'referencia_id' => $this->carga->id]);
    // Bloques en dos racks, como entró el arranque: una sola fila en el informe.
    $mov(['producto_id' => $this->bloques->id, 'ubicacion_id' => $this->bodega->id, 'cantidad' => 10, 'costo_unit' => 1500]);
    $mov(['producto_id' => $this->bloques->id, 'ubicacion_id' => $this->rack->id, 'cantidad' => 5, 'costo_unit' => 1500]);
    $mov(['producto_id' => $this->coche->id, 'variante_id' => $this->cocheRojo->id, 'ubicacion_id' => $this->bodega->id, 'cantidad' => 2, 'costo_unit' => 250000.33]);
    $mov(['producto_id' => $this->suelto->id, 'ubicacion_id' => $this->bodega->id, 'cantidad' => 7, 'costo_unit' => 3333.333]);
});

it('el inventario inicial suma por referencia, agrupa por categoría y cuadra con la carga', function () {
    RegistrarCargaInventario::cerrar($this->carga);
    $inf = app(ValorizacionInventario::class)->deCarga($this->carga->fresh());

    expect(array_column($inf['grupos'], 'categoria'))->toBe(['ARTICULOS GRANDES', 'DIDACTICOS', ValorizacionInventario::SIN_CATEGORIA])
        ->and($inf['grupos'][1]['filas'])->toHaveCount(1)
        ->and($inf['grupos'][1]['filas'][0])->toMatchArray(['referencia' => 'VAL-BLO', 'cantidad' => 15.0, 'costo' => 1500.0, 'total' => 22500.0])
        ->and($inf['grupos'][0]['filas'][0])->toMatchArray(['referencia' => '7701234567890', 'descripcion' => 'Coche · ROJO'])
        ->and($inf['cantidad'])->toBe(24.0)
        // Al peso con la carga (y su asiento).
        ->and($inf['total'])->toBe((float) $this->carga->fresh()->total_valor)
        ->and(round(array_sum(array_column($inf['grupos'], 'total')), 2))->toBe($inf['total']);
});

it('el de hoy valoriza el saldo a costo promedio y deja fuera el saldo negativo', function () {
    // Se vendieron 4 bloques y entró una compra de 5 a 2.100: promedio (15×1.500 + 5×2.100) / 20 = 1.650.
    InventarioMovimiento::create(['producto_id' => $this->bloques->id, 'ubicacion_id' => $this->rack->id, 'tipo' => 'egreso', 'cantidad' => -4, 'costo_unit' => 1500]);
    InventarioMovimiento::create(['producto_id' => $this->bloques->id, 'ubicacion_id' => $this->rack->id, 'tipo' => 'entrada_compra', 'cantidad' => 5, 'costo_unit' => 2100]);
    // El sonajero se empacó de más sin stock en el ERP.
    InventarioMovimiento::create(['producto_id' => $this->suelto->id, 'ubicacion_id' => $this->bodega->id, 'tipo' => 'egreso', 'cantidad' => -9, 'costo_unit' => 0]);

    $inf = app(ValorizacionInventario::class)->deHoy();
    $bloques = collect($inf['grupos'])->firstWhere('categoria', 'DIDACTICOS')['filas'][0];

    expect($bloques)->toMatchArray(['cantidad' => 16.0, 'costo' => 1650.0, 'total' => 26400.0])
        ->and(collect($inf['grupos'])->pluck('categoria')->all())->not->toContain(ValorizacionInventario::SIN_CATEGORIA)
        ->and($inf['negativos'])->toBe(1);
});

it('baja el Excel con subtotales y total, y solo para bodega o contabilidad', function () {
    RegistrarCargaInventario::cerrar($this->carga);
    $bodega = User::factory()->create();
    $bodega->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $nadie = User::factory()->create();

    $this->actingAs($nadie)->get("/app/inventario/cargas/{$this->carga->id}/valorizacion")->assertForbidden();

    $r = $this->actingAs($bodega)->get("/app/inventario/cargas/{$this->carga->id}/valorizacion")->assertOk();
    $hoja = \PhpOffice\PhpSpreadsheet\IOFactory::load($r->baseResponse->getFile()->getPathname())->getActiveSheet();
    $celdas = collect($hoja->toArray(null, false, false))->map(fn ($f) => implode('|', array_map(fn ($c) => (string) $c, $f)));

    expect($celdas->first(fn ($f) => str_starts_with($f, '7701234567890')))->not->toBeNull()
        ->and($celdas->first(fn ($f) => str_contains($f, 'Subtotal DIDACTICOS|15')))->not->toBeNull()
        ->and($celdas->first(fn ($f) => str_contains($f, 'TOTAL GENERAL|24')))->toContain((string) (float) $this->carga->fresh()->total_valor);

    $this->actingAs($bodega)->get('/app/inventario/valorizacion')->assertOk();
});
