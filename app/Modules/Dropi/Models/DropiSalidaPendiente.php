<?php

namespace App\Modules\Dropi\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Unidades que salieron en un paquete sin bajar del inventario, porque el ERP no
 * tenía saldo cuando se empacó (15-dic-2026). Abierta mientras `resuelta_at` esté
 * vacío; se resuelve en «Salió sin descontar».
 */
class DropiSalidaPendiente extends Model
{
    /** Ya bajó del inventario. */
    public const DESCONTADA = 'descontada';

    /** Un conteo físico posterior ya la tuvo en cuenta: no se descuenta otra vez. */
    public const CONTADA = 'contada';

    /** El paquete se desempacó o se canceló antes de salir. */
    public const ANULADA = 'anulada';

    protected $table = 'dropi_salidas_pendientes';

    protected $fillable = [
        'pedido_id', 'variante_id', 'producto_id', 'cantidad', 'salio_at',
        'resuelta_at', 'resuelta_por', 'resolucion',
    ];

    protected $casts = ['cantidad' => 'integer', 'salio_at' => 'datetime', 'resuelta_at' => 'datetime'];

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(DropiPedido::class, 'pedido_id')->withTrashed();
    }

    public function variante(): BelongsTo
    {
        return $this->belongsTo(ProductoVariante::class, 'variante_id');
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    public function scopeAbiertas($q)
    {
        return $q->whereNull('resuelta_at');
    }

    /** Las del mismo color o, si el producto se maneja sin colores, las del producto. */
    public function scopeDelSujeto($q, ?int $varianteId, ?int $productoId)
    {
        return $varianteId
            ? $q->where('variante_id', $varianteId)
            : $q->whereNull('variante_id')->where('producto_id', $productoId);
    }

    public function resolver(string $resolucion, ?int $userId): void
    {
        $this->update(['resuelta_at' => now(), 'resuelta_por' => $userId, 'resolucion' => $resolucion]);
    }
}
