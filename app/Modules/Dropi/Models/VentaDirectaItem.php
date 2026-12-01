<?php

namespace App\Modules\Dropi\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VentaDirectaItem extends Model
{
    protected $table = 'dropi_venta_directa_items';

    protected $guarded = ['id'];

    protected $casts = [
        'cantidad' => 'decimal:3',
        'precio_unit' => 'decimal:2',
        'descuento_pct' => 'decimal:2',
    ];

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    public function variante(): BelongsTo
    {
        return $this->belongsTo(ProductoVariante::class, 'variante_id');
    }

    /** Lo que vale la línea con IVA, después del descuento. */
    public function total(): float
    {
        return round((float) $this->cantidad * (float) $this->precio_unit * (1 - (float) $this->descuento_pct / 100), 2);
    }
}
