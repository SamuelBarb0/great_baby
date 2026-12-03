<?php

namespace App\Modules\Solicitudes\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un comentario o el rastro de un cambio en una solicitud: quién, qué y cuándo. */
class SolicitudComentario extends Model
{
    protected $table = 'solicitud_comentarios';

    protected $guarded = ['id'];

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
