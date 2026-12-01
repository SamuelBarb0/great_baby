<?php

namespace App\Modules\Dropi\Models;

use App\Models\Contacto;
use App\Models\User;
use App\Modules\Cartera\Models\FacturaVenta;
use App\Modules\Contabilidad\Enums\DestinoFiscal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Una venta directa del e-commerce: cotización → pedido → facturada.
 * Ver Dropi\Actions\VentasDirectas.
 */
class VentaDirecta extends Model
{
    public const COTIZACION = 'cotizacion';

    public const PEDIDO = 'pedido';

    public const FACTURADA = 'facturada';

    public const ANULADA = 'anulada';

    protected $table = 'dropi_ventas_directas';

    protected $guarded = ['id'];

    protected $casts = [
        'fecha' => 'date',
        'valida_hasta' => 'date',
        'total' => 'decimal:2',
        'destino_fiscal' => DestinoFiscal::class,
        'aceptada_at' => 'datetime',
        'facturada_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(VentaDirectaItem::class, 'venta_id');
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Contacto::class, 'contacto_id');
    }

    public function factura(): BelongsTo
    {
        return $this->belongsTo(FacturaVenta::class, 'factura_venta_id');
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function etiquetaEstado(): string
    {
        return match ($this->estado) {
            self::COTIZACION => 'Cotización',
            self::PEDIDO => 'Pedido',
            self::FACTURADA => 'Facturada',
            self::ANULADA => 'Anulada',
            default => (string) $this->estado,
        };
    }
}
