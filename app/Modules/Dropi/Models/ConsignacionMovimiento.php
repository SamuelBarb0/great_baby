<?php

namespace App\Modules\Dropi\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una línea del libro de consignación (11-dic-2026): unidades que están en
 * Dropi pero no en la bodega, porque las tiene la distribuidora. El saldo de
 * un producto o variante es la suma de sus líneas. Ver ConsignacionDropi.
 */
class ConsignacionMovimiento extends Model
{
    public const CARGA = 'carga';

    public const RECEPCION = 'recepcion';

    public const AJUSTE = 'ajuste';

    protected $table = 'dropi_consignacion_movimientos';

    protected $guarded = ['id'];

    protected $casts = ['cantidad' => 'integer'];

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }

    public function variante(): BelongsTo
    {
        return $this->belongsTo(ProductoVariante::class);
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** La llave del ERP (`v:ID` o `p:ID`), la misma de ResolverEstadoInicial. */
    public function llave(): string
    {
        return $this->variante_id ? 'v:'.$this->variante_id : 'p:'.$this->producto_id;
    }
}
