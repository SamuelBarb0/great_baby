<?php

namespace App\Modules\Tareas\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un comentario o el rastro de un cambio en una tarea: quién, qué y cuándo. */
class TareaComentario extends Model
{
    protected $table = 'tarea_comentarios';

    protected $guarded = ['id'];

    public function tarea(): BelongsTo
    {
        return $this->belongsTo(Tarea::class);
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
