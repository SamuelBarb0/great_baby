<?php

namespace App\Modules\Contabilidad\Models;

use App\Models\User;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * El cierre de un periodo de una empresa: el asiento que lleva a cero las
 * cuentas de resultado y deja la utilidad o la pérdida (CerrarPeriodo).
 */
class CierreContable extends Model
{
    protected $table = 'cierres_contables';

    protected $guarded = ['id'];

    protected $casts = [
        'linea_negocio' => LineaNegocio::class,
        'desde' => 'date',
        'hasta' => 'date',
        'ingresos' => 'decimal:2',
        'costos' => 'decimal:2',
        'gastos' => 'decimal:2',
        'resultado' => 'decimal:2',
        'avisos' => 'array',
        'anulado_at' => 'datetime',
    ];

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @param  Builder<self>  $q */
    public function scopeVigentes(Builder $q): Builder
    {
        return $q->whereNull('anulado_at');
    }

    /** «Noviembre 2026», «1.er semestre 2026», «Año 2026». */
    public function periodo(): string
    {
        return self::nombrePeriodo($this->tipo, $this->desde->toDateString(), $this->hasta->toDateString());
    }

    public static function nombrePeriodo(string $tipo, string $desde, string $hasta): string
    {
        $d = \Illuminate\Support\Carbon::parse($desde)->locale('es');

        return match ($tipo) {
            'mes' => ucfirst($d->translatedFormat('F Y')),
            'semestre' => ($d->month <= 6 ? '1.er' : '2.º').' semestre '.$d->year,
            'anio' => 'Año '.$d->year,
            default => $desde.' a '.$hasta,
        };
    }
}
