<?php

namespace App\Modules\Marketing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una publicación del mes en el informe: reel, carrusel o publicación. */
class InformePublicacion extends Model
{
    protected $table = 'marketing_informe_publicaciones';

    protected $guarded = ['id'];

    protected $casts = [
        'fecha' => 'date',
        'destacada' => 'boolean',
    ];

    public const TIPOS = ['reel' => 'Reel', 'carrusel' => 'Carrusel', 'publicacion' => 'Publicación'];

    public function informe(): BelongsTo
    {
        return $this->belongsTo(InformeMarketing::class, 'informe_id');
    }
}
