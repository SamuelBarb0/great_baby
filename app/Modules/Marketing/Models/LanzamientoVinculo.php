<?php

namespace App\Modules\Marketing\Models;

use App\Models\User;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Solicitudes\Models\Solicitud;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una referencia de producto o una solicitud del contenedor ligada a una tarjeta. */
class LanzamientoVinculo extends Model
{
    protected $table = 'marketing_lanzamiento_vinculos';

    protected $guarded = ['id'];

    public const TIPOS = [
        'producto' => ['label' => 'Producto', 'modelo' => Producto::class],
        'solicitud' => ['label' => 'Solicitud', 'modelo' => Solicitud::class],
    ];

    public function tarjeta(): BelongsTo
    {
        return $this->belongsTo(LanzamientoTarjeta::class, 'tarjeta_id');
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
