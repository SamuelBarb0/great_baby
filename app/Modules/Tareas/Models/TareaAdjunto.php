<?php

namespace App\Modules\Tareas\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un archivo o un enlace de apoyo (o de evidencia) de una tarea. */
class TareaAdjunto extends Model
{
    protected $table = 'tarea_adjuntos';

    protected $guarded = ['id'];

    /** Disco privado: los archivos se sirven por el controlador, con permiso. */
    public const DISCO = 'local';

    public const MAX_KB = 20 * 1024;

    public const MIMES = 'jpg,jpeg,png,webp,gif,heic,pdf,doc,docx,xls,xlsx,ppt,pptx,csv,txt,zip,mp4,mov';

    public function tarea(): BelongsTo
    {
        return $this->belongsTo(Tarea::class);
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
