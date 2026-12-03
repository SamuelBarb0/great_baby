<?php

namespace App\Modules\Solicitudes\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un archivo o enlace de una solicitud (el listado de Compras, fotos, fichas técnicas…). */
class SolicitudAdjunto extends Model
{
    protected $table = 'solicitud_adjuntos';

    protected $guarded = ['id'];

    public const DISCO = 'local';

    public const MAX_KB = 20 * 1024;

    public const MIMES = 'jpg,jpeg,png,webp,gif,heic,pdf,doc,docx,xls,xlsx,ppt,pptx,csv,txt,zip,mp4,mov';

    public function solicitud(): BelongsTo
    {
        return $this->belongsTo(Solicitud::class);
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
