<?php

namespace App\Modules\Tareas\Models;

use App\Models\User;
use App\Modules\Compras\Models\Importacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Marketing\Models\Lanzamiento;
use App\Modules\Marketing\Models\MarketingPost;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Una tarea del equipo o una actividad que alguien anotó (3-dic-2026,
 * «Requerimientos Marketing V5», punto 2).
 *
 * Las dos viven en la misma tabla porque se consultan juntas —el seguimiento
 * del equipo y el historial las mezclan—, pero no se confunden: `tipo` dice
 * cuál es y cada una tiene sus propios estados.
 */
class Tarea extends Model
{
    use SoftDeletes;

    protected $table = 'tareas';

    protected $guarded = ['id'];

    protected $casts = [
        'fecha' => 'date',
        'requiere_aprobacion' => 'boolean',
        'aprobada_en' => 'datetime',
        'finalizada_en' => 'datetime',
        'aviso_vencimiento_en' => 'date',
    ];

    public const TAREA = 'tarea';
    public const ACTIVIDAD = 'actividad';

    /** Las cinco listas del tablero de Trello, con el mismo lenguaje. */
    public const ESTADOS_TAREA = [
        'por_hacer' => 'Por hacer',
        'en_proceso' => 'En proceso',
        'pendiente_aprobacion' => 'Pendiente de aprobación',
        'bloqueado' => 'Retenido / Bloqueado',
        'finalizado' => 'Finalizado',
    ];

    public const ESTADOS_ACTIVIDAD = [
        'realizada' => 'Realizada',
        'en_proceso' => 'En proceso',
        'pendiente_continuar' => 'Pendiente de continuar',
    ];

    public const UNIDADES = [
        'mayoristas' => 'Mayoristas',
        'ecommerce' => 'E-commerce / Dropi',
        'transversal' => 'Transversal',
    ];

    public const PRIORIDADES = [
        'normal' => 'Normal',
        'alta' => 'Alta',
        'urgente' => 'Urgente',
    ];

    /** Área o proceso de una actividad registrada. */
    public const AREAS = [
        'contenido' => 'Contenido',
        'campanas' => 'Campañas',
        'productos' => 'Productos',
        'lanzamientos' => 'Lanzamientos',
        'diseno' => 'Diseño',
        'otro' => 'Otro',
    ];

    /** Con qué se puede relacionar una tarea, y su modelo. */
    public const RELACIONABLES = [
        'producto' => ['label' => 'Producto', 'modelo' => Producto::class],
        'contenedor' => ['label' => 'Contenedor', 'modelo' => Importacion::class],
        'lanzamiento' => ['label' => 'Lanzamiento', 'modelo' => Lanzamiento::class],
        'post' => ['label' => 'Parrilla de contenido', 'modelo' => MarketingPost::class],
        'solicitud' => ['label' => 'Solicitud', 'modelo' => \App\Modules\Solicitudes\Models\Solicitud::class],
    ];

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    public function aprobador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprobada_por');
    }

    public function comentarios(): HasMany
    {
        return $this->hasMany(TareaComentario::class)->latest('id');
    }

    public function adjuntos(): HasMany
    {
        return $this->hasMany(TareaAdjunto::class)->latest('id');
    }

    public function esActividad(): bool
    {
        return $this->tipo === self::ACTIVIDAD;
    }

    public function abierta(): bool
    {
        return $this->esActividad()
            ? $this->estado !== 'realizada'
            : $this->estado !== 'finalizado';
    }

    /** Una tarea abierta cuya fecha de entrega ya pasó. Las actividades no vencen. */
    public function vencida(): bool
    {
        return ! $this->esActividad() && $this->abierta() && $this->fecha && $this->fecha->lt(now()->startOfDay());
    }

    public function estadoLabel(): string
    {
        $estados = $this->esActividad() ? self::ESTADOS_ACTIVIDAD : self::ESTADOS_TAREA;

        return $estados[$this->estado] ?? $this->estado;
    }

    /** El registro relacionado, si todavía existe. */
    public function relacionado(): ?Model
    {
        $modelo = self::RELACIONABLES[$this->relacionado_tipo]['modelo'] ?? null;

        return $modelo && $this->relacionado_id ? $modelo::find($this->relacionado_id) : null;
    }

    /** Cómo se nombra el registro relacionado y a dónde lleva. */
    public static function describirRelacionado(?string $tipo, ?Model $r): ?array
    {
        if (! $tipo || ! $r) {
            return null;
        }

        return match ($tipo) {
            'producto' => ['etiqueta' => trim(($r->referencia ? "{$r->referencia} · " : '').$r->nombre), 'url' => "/app/marketing/producto/{$r->id}/ficha"],
            'contenedor' => ['etiqueta' => trim("{$r->numero} ".($r->contenedor ? "· {$r->contenedor}" : '')), 'url' => "/app/compras/importacion/{$r->id}"],
            'lanzamiento' => ['etiqueta' => 'Lanzamiento '.($r->importacion?->numero ?? "#{$r->id}"), 'url' => "/app/marketing/lanzamientos/{$r->id}"],
            'post' => ['etiqueta' => trim(($r->fecha_publicacion?->format('Y-m-d') ?? '').' · '.($r->titulo ?: 'Publicación')), 'url' => '/app/marketing/parrilla'],
            'solicitud' => ['etiqueta' => "{$r->numero} · {$r->asunto}", 'url' => "/app/solicitudes?abierta={$r->id}"],
            default => null,
        };
    }
}
