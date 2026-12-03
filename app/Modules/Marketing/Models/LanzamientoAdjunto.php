<?php

namespace App\Modules\Marketing\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un archivo (disco privado) o un enlace de una tarjeta del lanzamiento. */
class LanzamientoAdjunto extends Model
{
    protected $table = 'marketing_lanzamiento_adjuntos';

    protected $guarded = ['id'];

    public const DISCO = 'local';

    public const MAX_KB = 20 * 1024;

    public const MIMES = 'jpg,jpeg,png,webp,gif,heic,pdf,doc,docx,xls,xlsx,ppt,pptx,csv,txt,zip,mp4,mov';

    public function tarjeta(): BelongsTo
    {
        return $this->belongsTo(LanzamientoTarjeta::class, 'tarjeta_id');
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
