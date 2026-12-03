<?php

namespace App\Modules\Marketing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una campaña de Meta Ads del mes, tal como la reporta Meta. */
class InformeCampana extends Model
{
    protected $table = 'marketing_informe_campanas';

    protected $guarded = ['id'];

    protected $casts = [
        'resultados' => 'integer',
        'costo_resultado' => 'float',
        'inversion' => 'float',
        'impresiones' => 'integer',
        'alcance' => 'integer',
        'ctr' => 'float',
        'destacada' => 'boolean',
    ];

    public const UNIDADES = ['mayoristas' => 'Mayoristas', 'ecommerce' => 'E-commerce / Dropi'];

    public const TIPOS_RESULTADO = [
        'conversaciones' => 'Conversaciones',
        'compras' => 'Compras',
        'clientes_potenciales' => 'Clientes potenciales',
        'otro' => 'Otro',
    ];

    public function informe(): BelongsTo
    {
        return $this->belongsTo(InformeMarketing::class, 'informe_id');
    }

    /** Cómo se llama el resultado de esta campaña («Conversaciones», o el que escribieron). */
    public function resultadoLabel(): string
    {
        return $this->tipo_resultado === 'otro' && $this->resultado_otro
            ? $this->resultado_otro
            : (self::TIPOS_RESULTADO[$this->tipo_resultado] ?? $this->tipo_resultado);
    }
}
