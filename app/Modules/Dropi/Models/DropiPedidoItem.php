<?php

namespace App\Modules\Dropi\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Re-audit DR-β + η + ο (DATOS-C1, C2, C3, SEG-M1) ·
 *   - $guarded reemplaza $fillable: `cantidad` y `precio_proveedor_unit`
 *     ya no pueden mass-asignarse desde payload de Filament/form.
 *   - SoftDeletes por retención DIAN 5 años.
 *   - Auditable: cambios a cantidad/precio DESPUÉS de cierre de corte
 *     ya no quedan sin traza (el corte tiene manifiesto_hash pero antes
 *     el line-item se editaba sin registro).
 */
class DropiPedidoItem extends Model implements AuditableContract
{
    use Auditable, SoftDeletes;

    protected $table = 'dropi_pedido_items';

    protected $guarded = ['id', 'created_at', 'updated_at', 'deleted_at'];

    protected $casts = [
        'cantidad' => 'integer',
        'pedia_variante_id' => 'integer',
        'pedia_producto_id' => 'integer',
        'cantidad_pickeada' => 'integer',
        'precio_proveedor_unit' => 'decimal:2',
        'despachado' => 'boolean',
        'pickeado_at' => 'datetime',
        'es_combo' => 'boolean',
        'es_detalle' => 'boolean',
    ];

    /** Scope global que oculta la línea de un combo: se recogen, escanean y descuentan sus piezas. */
    public const SCOPE_SIN_LINEA_COMBO = 'sin_linea_combo';

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(DropiPedido::class, 'pedido_id');
    }

    public function variante(): BelongsTo
    {
        return $this->belongsTo(ProductoVariante::class, 'variante_id');
    }

    // C-F-QA1 · Item polimórfico: variante granular O producto agregado.
    public function producto(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Dropi\Models\Producto::class, 'producto_id');
    }

    /** Lo que pedía la línea antes de «Enviar en su lugar» al empacar (18-dic-2026). */
    public function pediaVariante(): BelongsTo
    {
        return $this->belongsTo(ProductoVariante::class, 'pedia_variante_id');
    }

    public function pediaProducto(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'pedia_producto_id');
    }

    /** ¿Al empacar se cambió por otro color u otro producto? */
    public function fueCambiada(): bool
    {
        return $this->pedia_variante_id !== null || $this->pedia_producto_id !== null;
    }

    /** «Bicicleta de equilibrio ojitos Rosado»: lo que pedía antes del cambio; null si no se cambió. */
    public function loQuePedia(): ?string
    {
        if (! $this->fueCambiada()) {
            return null;
        }
        $producto = $this->pediaVariante?->producto ?? $this->pediaProducto;

        return trim(($producto?->nombre ?? $this->producto_nombre ?? 'el producto')
            . ' ' . ($this->pediaVariante?->color_nombre ?: trim((string) $this->variacion)));
    }

    /** La línea del combo de Dropi de la que esta pieza hace parte. */
    public function combo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'combo_de_id')->withoutGlobalScope(self::SCOPE_SIN_LINEA_COMBO);
    }

    public function esPiezaDeCombo(): bool
    {
        return $this->combo_de_id !== null;
    }

    /**
     * El color que pidió la clienta en el combo («ROSADO»): Dropi lo manda en la
     * línea del combo y la pieza nace sin él (bodega, 18-dic-2026: tres gimnasios
     * sin saber cuál recoger). El ERP no sabe a cuál pieza le toca, así que se
     * muestra aparte y no como la variante de la pieza. Vacío si no hay.
     */
    public function variacionDelCombo(): string
    {
        return $this->esPiezaDeCombo() ? trim((string) $this->combo?->variacion) : '';
    }

    /**
     * La llave de un detalle (AgregarDetalleAlEmpacar): propia, para que el sync no
     * la confunda con una línea de Dropi ni un combo con una de sus piezas.
     */
    public static function llaveDetalle(?int $varianteId, ?int $productoId): string
    {
        return 'DET-' . ($varianteId ? "v{$varianteId}" : "p{$productoId}");
    }

    public function esAgregado(): bool
    {
        return $this->variante_id === null && $this->producto_id !== null;
    }

    /** El vínculo de su llave de Dropi con el ERP (de ahí salen las unidades por pack). */
    public function vinculo(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(DropiVinculoProducto::class, 'sku_dropi', 'sku_dropi');
    }

    /**
     * Unidades del ERP que trae cada una de Dropi (27-nov-2026): «X 2 CAJAS»
     * vinculada a la caja suelta del ERP son 2. Sin vínculo, 1.
     */
    public function unidadesPorUnidad(): int
    {
        return max(1, (int) ($this->vinculo?->unidades ?? 1));
    }

    /**
     * Lo que se recoge, se escanea y sale del inventario: la cantidad de Dropi
     * por las unidades de cada pack. `cantidad` sigue siendo la de Dropi (la
     * compara el sync y la usan la factura, las devoluciones y las garantías).
     */
    public function unidadesErp(): int
    {
        return (int) ($this->cantidad ?? 1) * $this->unidadesPorUnidad();
    }

    /** «X 2 CAJAS» y, si es un pack, cuántas unidades son: «X 2 CAJAS · 2 u.». */
    public function variacionConUnidades(): string
    {
        $v = $this->nombreVariante();
        $u = $this->unidadesPorUnidad();

        return $u > 1 ? trim($v . ' · ' . $u . ' u. c/u') : $v;
    }

    /**
     * Qué variante sacar del estante: la del ERP si el ítem apunta a una; si
     * no, la variación que mandó Dropi («ROJO», «SALMÓN / 20-21»).
     *
     * Casi todo lo de Dropi se vincula a un producto SIN variantes, así que la
     * lista de recolección y el empaque, que sólo miraban la variante del ERP,
     * salían con «—» en todas las filas: dos cuatrimotos sin saber cuál era la
     * verde y cuál la roja (bodega, 23-nov-2026). Cadena vacía si no hay nada.
     */
    public function nombreVariante(): string
    {
        $erp = $this->variante
            ? collect([$this->variante->color_nombre, $this->variante->diseno_nombre, $this->variante->talla])->filter()->implode(' ')
            : '';

        return $erp !== '' ? $erp : trim((string) $this->variacion);
    }

    /**
     * Nuestra referencia (26-nov-2026: bodega no reconoce «DV-922933», reconoce
     * «2504-17»): el código de la variante del ERP o, si el ítem es de un
     * producto sin variantes, la referencia del producto. Null sin vínculo.
     */
    public function referenciaErp(): ?string
    {
        $producto = $this->variante?->producto ?? $this->producto;

        return ($this->variante?->codigo_barras ?: $producto?->referencia) ?: null;
    }

    public function ubicacionAsignada(): BelongsTo
    {
        return $this->belongsTo(InventarioUbicacion::class, 'ubicacion_asignada_id');
    }

    public function subtotal(): float
    {
        return (float) $this->precio_proveedor_unit * $this->cantidad;
    }

    /**
     * Fix QA E2E re-audit · auto-poblar producto_id desde variante_id.
     *   SincronizarPedidosDropi hace updateOrCreate seteando sólo variante_id;
     *   sin este hook cada nuevo item importado desde Dropi entraba con
     *   producto_id NULL → ProcesarEscaneoEmpaque no matcheaba por producto,
     *   y los reportes de ventas por producto perdían filas.
     */
    protected static function booted(): void
    {
        // Combos (5-dic-2026): la línea del combo tal como la manda Dropi sólo la
        //   usa el sync; el resto del ERP (recolección, empaque, inventario,
        //   devoluciones, factura) trabaja con sus piezas. Quien necesite la línea
        //   la pide con withoutGlobalScope(self::SCOPE_SIN_LINEA_COMBO).
        static::addGlobalScope(self::SCOPE_SIN_LINEA_COMBO, fn ($q) => $q->where($q->qualifyColumn('es_combo'), false));

        static::creating(function (self $item) {
            if ($item->producto_id === null && $item->variante_id !== null) {
                $item->producto_id = ProductoVariante::whereKey($item->variante_id)->value('producto_id');
            }
        });
    }
}
