<?php

/**
 * «Saldo de inventario por variante × ubicación» (/admin/inventario-en-vivo).
 *
 * Desde el stock dual (21-sep) los saldos van con llave «v-{variante}» o
 * «p-{producto}», pero la vista los seguía buscando por el id pelado: la tabla
 * salía toda en «·» aunque «Unidades totales» sí sumaba, y los productos sin
 * desglose no aparecían.
 */

use App\Models\User;
use App\Modules\Dropi\Enums\CategoriaUbicacion;
use App\Modules\Dropi\Filament\Pages\InventarioEnVivo;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Filament::setCurrentPanel('admin');

    $this->aracely = User::factory()->create();
    $this->aracely->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));

    $this->bodega = InventarioUbicacion::create(['codigo' => 'PPAL', 'nombre' => 'Principal', 'categoria' => CategoriaUbicacion::Venta, 'activa' => true]);
    $this->garantia = InventarioUbicacion::create(['codigo' => 'GAR', 'nombre' => 'Garantías', 'categoria' => CategoriaUbicacion::Garantia, 'activa' => true]);

    $this->conDesglose = Producto::sinKardexAutomatico(fn () => Producto::create([
        'referencia' => 'AND-VAR', 'nombre' => 'Andadera por colores', 'precio_proveedor' => 1, 'activo' => true, 'desglose_stock' => true,
    ]));
    $this->variante = ProductoVariante::create(['producto_id' => $this->conDesglose->id, 'color_nombre' => 'Rojo', 'talla' => 'U', 'codigo_barras' => 'AND-VAR-ROJO']);

    $this->agregado = Producto::sinKardexAutomatico(fn () => Producto::create([
        'referencia' => 'MOR-AGR', 'nombre' => 'Mordedera sin desglose', 'precio_proveedor' => 1, 'activo' => true, 'desglose_stock' => false,
    ]));

    $mov = fn (array $a) => InventarioMovimiento::create(['tipo' => 'ingreso', 'costo_unit' => 1, ...$a]);
    $mov(['producto_id' => $this->conDesglose->id, 'variante_id' => $this->variante->id, 'ubicacion_id' => $this->bodega->id, 'cantidad' => 4137]);
    $mov(['producto_id' => $this->conDesglose->id, 'variante_id' => $this->variante->id, 'ubicacion_id' => $this->garantia->id, 'cantidad' => 3]);
    $mov(['producto_id' => $this->agregado->id, 'ubicacion_id' => $this->bodega->id, 'cantidad' => 5258]);
});

it('pinta el saldo de cada variante y de cada producto sin desglose en su ubicación', function () {
    $this->actingAs($this->aracely);

    Livewire::test(InventarioEnVivo::class)
        ->assertSee('AND-VAR-ROJO')
        ->assertSeeHtml('>4137</span>')      // variante en PPAL
        ->assertSeeHtml('>3</span>')         // variante en garantías
        ->assertSee('4140')                  // total de la fila de la variante
        ->assertSee('Mordedera sin desglose')
        ->assertSee('AGREGADO')
        ->assertSeeHtml('>5258</span>')      // producto agregado en PPAL
        ->assertSee('9,398');                // «Unidades totales» cuadra con las celdas
});

it('sólo lista lo que tiene stock y dice en qué rack está (Samuel, 9-dic)', function () {
    $rack = InventarioUbicacion::create(['bodega_id' => $this->bodega->id, 'codigo' => 'R3-S2-N1-D', 'nombre' => 'Rack 3 · Sección 2 · Nivel 1', 'categoria' => CategoriaUbicacion::Venta, 'activa' => true]);
    $enRack = Producto::sinKardexAutomatico(fn () => Producto::create([
        'referencia' => 'RS-9021C', 'nombre' => 'La vaca lola', 'precio_proveedor' => 1, 'activo' => true, 'desglose_stock' => false,
    ]));
    InventarioMovimiento::create(['tipo' => 'ingreso', 'costo_unit' => 1, 'producto_id' => $enRack->id, 'ubicacion_id' => $rack->id, 'cantidad' => 174]);
    $agotado = Producto::sinKardexAutomatico(fn () => Producto::create([
        'referencia' => 'AGO-001', 'nombre' => 'Producto agotado', 'precio_proveedor' => 1, 'activo' => true, 'desglose_stock' => false,
    ]));
    InventarioMovimiento::create(['tipo' => 'ingreso', 'costo_unit' => 1, 'producto_id' => $agotado->id, 'ubicacion_id' => $this->bodega->id, 'cantidad' => 5]);
    InventarioMovimiento::create(['tipo' => 'egreso', 'costo_unit' => 1, 'producto_id' => $agotado->id, 'ubicacion_id' => $this->bodega->id, 'cantidad' => -5]);
    Producto::sinKardexAutomatico(fn () => Producto::create([
        'referencia' => 'SIN-MOV', 'nombre' => 'Nunca tuvo stock', 'precio_proveedor' => 1, 'activo' => true, 'desglose_stock' => false,
    ]));
    $this->actingAs($this->aracely);

    Livewire::test(InventarioEnVivo::class)
        ->assertSee('La vaca lola')
        ->assertSee('R3-S2-N1-D')
        ->assertSeeHtml('>174</span>')
        ->assertDontSee('Producto agotado')
        ->assertDontSee('Nunca tuvo stock')
        ->set('busqueda', 'R3-S2')
        ->assertSee('La vaca lola')
        ->assertDontSee('Mordedera sin desglose');
});

it('el buscador y el filtro de categoría siguen filtrando filas y columnas', function () {
    $this->actingAs($this->aracely);

    Livewire::test(InventarioEnVivo::class)
        ->set('busqueda', 'Mordedera')
        ->assertSee('Mordedera sin desglose')
        ->assertDontSee('AND-VAR-ROJO')
        ->set('busqueda', '')
        ->set('filtroCategoria', CategoriaUbicacion::Garantia->value)
        ->assertSee('GAR')
        ->assertDontSeeHtml('>4137</span>');  // la columna PPAL ya no se pinta
});

it('dice cuántas están pedidas y cuántas quedan libres, aunque ya no haya unidades (14-dic)', function () {
    $sinStock = Producto::sinKardexAutomatico(fn () => Producto::create([
        'referencia' => 'TRA-001', 'nombre' => 'Trampolín', 'precio_proveedor' => 1, 'activo' => true, 'desglose_stock' => false,
    ]));
    $vinculo = fn (string $sku, array $a) => App\Modules\Dropi\Models\DropiVinculoProducto::create(['sku_dropi' => $sku] + $a);
    $vinculo('SK-X3', ['producto_id' => $this->agregado->id, 'unidades' => 3]);
    $pedido = function (string $estado, array $items) {
        static $n = 0;
        $p = App\Modules\Dropi\Models\DropiPedido::create(['guia' => 'G-'.(++$n), 'cliente_nombre' => 'C', 'monto_esperado_proveedor' => 1]);
        App\Modules\Dropi\Models\DropiPedido::whereKey($p->id)->update(['estado' => $estado]);
        foreach ($items as $i) {
            App\Modules\Dropi\Models\DropiPedidoItem::create($i + ['pedido_id' => $p->id, 'producto_nombre' => 'X', 'cantidad' => 1, 'precio_proveedor_unit' => 1]);
        }
    };
    $pedido('pending', [['sku_dropi' => 'SK-X3', 'producto_id' => $this->agregado->id, 'cantidad' => 2], ['sku_dropi' => 'SK-T', 'producto_id' => $sinStock->id, 'cantidad' => 4]]);
    $pedido('pending', [['sku_dropi' => 'SK-R', 'variante_id' => $this->variante->id, 'cantidad' => 4138]]);
    $pedido('empacado', [['sku_dropi' => 'SK-X3', 'producto_id' => $this->agregado->id, 'cantidad' => 9]]);
    $cliente = App\Models\Contacto::create(['numero_documento' => '1', 'nombre_completo' => 'Clienta', 'es_cliente' => true]);
    foreach (['pedido' => 5, 'cotizacion' => 70] as $estado => $cant) {
        $venta = App\Modules\Dropi\Models\VentaDirecta::create(['numero' => "VD-{$estado}", 'estado' => $estado, 'contacto_id' => $cliente->id, 'fecha' => now(), 'total' => 0]);
        $venta->items()->create(['producto_id' => $this->agregado->id, 'descripcion' => 'Mordedera', 'cantidad' => $cant, 'precio_unit' => 1, 'subtotal' => $cant]);
    }
    $this->actingAs($this->aracely);

    $filas = fn ($pagina) => collect($pagina->instance()->getFilasConStock())->keyBy('ref');
    $pagina = Livewire::test(InventarioEnVivo::class)->assertSee('Pedidas')->assertSee('Libres')->assertSee('Trampolín');
    $f = $filas($pagina);

    // Un pack cuenta por sus unidades; lo empacado ya salió y la cotización no compromete.
    expect($f['MOR-AGR'])->toMatchArray(['total' => 5258, 'pedidasDropi' => 6, 'pedidasDirectas' => 5, 'libres' => 5247])
        // Lo que está en garantías no se puede vender: 4137 − 4138.
        ->and($f['AND-VAR'])->toMatchArray(['total' => 4140, 'pedidasDropi' => 4138, 'libres' => -1])
        ->and($f['TRA-001'])->toMatchArray(['total' => 0, 'pedidasDropi' => 4, 'libres' => -4, 'ubicaciones' => []]);

    // Buscar no cambia las cuentas, y lo agotado con pedidos también se encuentra.
    expect($filas($pagina->set('busqueda', 'GAR'))['AND-VAR']['libres'])->toBe(-1)
        ->and($filas($pagina->set('busqueda', 'trampol'))->keys()->all())->toBe(['TRA-001']);
});
