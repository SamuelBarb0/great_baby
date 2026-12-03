<?php

namespace App\Modules\Marketing\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * El informe de Marketing de un mes (3-dic-2026, «Requerimientos Marketing
 * V5», punto 6). Lo que se digita, lo que trae el ERP y los textos viven aquí;
 * los cálculos los hace `InformeMensual` cada vez, para que nunca queden
 * desactualizados.
 */
class InformeMarketing extends Model
{
    protected $table = 'marketing_informes';

    protected $guarded = ['id'];

    protected $casts = [
        'metricas' => 'array',
        'resultados' => 'array',
        'textos' => 'array',
        'generado_en' => 'datetime',
    ];

    public const DISCO = 'local';

    public const PLATAFORMAS = ['instagram' => 'Instagram', 'facebook' => 'Facebook'];

    /** Las métricas de redes que se piden por plataforma (6.3). */
    public const METRICAS = [
        'visualizaciones_organicas' => 'Visualizaciones orgánicas',
        'visualizaciones_pagadas' => 'Visualizaciones pagadas',
        'visualizaciones_total' => 'Visualizaciones (total)',
        'interacciones' => 'Interacciones',
        'seguidores_nuevos' => 'Seguidores nuevos',
        'seguidores_variacion' => 'Variación neta de seguidores',
        'alcance' => 'Alcance',
    ];

    public const MESES = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    public function publicaciones(): HasMany
    {
        return $this->hasMany(InformePublicacion::class, 'informe_id')->orderBy('fecha')->orderBy('id');
    }

    public function campanas(): HasMany
    {
        return $this->hasMany(InformeCampana::class, 'informe_id')->orderBy('id');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    public function inicio(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d', $this->periodo.'-01', 'America/Bogota')->startOfDay();
    }

    /** «Noviembre 2026». */
    public function periodoLabel(): string
    {
        $i = $this->inicio();

        return ucfirst(self::MESES[$i->month]).' '.$i->year;
    }

    public static function periodoAnterior(string $periodo): string
    {
        return CarbonImmutable::createFromFormat('Y-m-d', $periodo.'-01')->subMonthNoOverflow()->format('Y-m');
    }
}
