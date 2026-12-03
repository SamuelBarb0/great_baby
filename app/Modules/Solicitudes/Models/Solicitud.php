<?php

namespace App\Modules\Solicitudes\Models;

use App\Models\User;
use App\Modules\Compras\Models\Importacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Marketing\Models\Lanzamiento;
use App\Modules\Tareas\Models\Tarea;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

/**
 * Lo que un área le pide a otra (3-dic-2026, «Requerimientos Marketing V5»,
 * punto 3). Cada una con su número, su estado y su historial; si es de un
 * contenedor, aparece en el historial de ese contenedor.
 */
class Solicitud extends Model
{
    use SoftDeletes;

    protected $table = 'solicitudes';

    protected $guarded = ['id'];

    protected $casts = [
        'fecha_requerida' => 'date',
        'finalizada_en' => 'datetime',
    ];

    public const AREAS = [
        'marketing' => 'Marketing',
        'compras' => 'Compras',
        'bodega' => 'Bodega',
        'ventas_mayoristas' => 'Ventas Mayoristas',
        'ecommerce' => 'E-commerce / Dropi',
        'administracion' => 'Administración',
    ];

    /**
     * Qué roles forman cada área. E-commerce no tiene rol propio: lo lleva
     * Aracely (root), que ve todas.
     */
    public const ROLES_DE_AREA = [
        'marketing' => ['Marketing', 'Director de Marketing'],
        'compras' => ['Compras'],
        'bodega' => ['AdminBodega'],
        'ventas_mayoristas' => ['Vendedor', 'ServicioCliente'],
        'ecommerce' => [],
        'administracion' => ['Gerente', 'Contador'],
    ];

    public const ESTADOS = [
        'pendiente' => 'Pendiente de respuesta',
        'aceptada' => 'Aceptada',
        'en_proceso' => 'En proceso',
        'requiere_info' => 'Requiere información',
        'finalizada' => 'Finalizada',
        'rechazada' => 'Rechazada',
        'retenida' => 'Retenida',
    ];

    /** Estados que exigen explicar el porqué. */
    public const CON_MOTIVO = ['requiere_info', 'rechazada', 'retenida'];

    public const CERRADAS = ['finalizada', 'rechazada'];

    public const RELACIONABLES = [
        'contenedor' => ['label' => 'Contenedor', 'modelo' => Importacion::class],
        'producto' => ['label' => 'Producto', 'modelo' => Producto::class],
        'lanzamiento' => ['label' => 'Lanzamiento', 'modelo' => Lanzamiento::class],
        'tarea' => ['label' => 'Tarea', 'modelo' => Tarea::class],
    ];

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    public function tarea(): BelongsTo
    {
        return $this->belongsTo(Tarea::class);
    }

    public function comentarios(): HasMany
    {
        return $this->hasMany(SolicitudComentario::class)->latest('id');
    }

    public function adjuntos(): HasMany
    {
        return $this->hasMany(SolicitudAdjunto::class)->latest('id');
    }

    public function caracteristicas(): HasMany
    {
        return $this->hasMany(ProductoCaracteristica::class)->latest('id');
    }

    public function abierta(): bool
    {
        return ! in_array($this->estado, self::CERRADAS, true);
    }

    public function vencida(): bool
    {
        return $this->abierta() && $this->fecha_requerida && $this->fecha_requerida->lt(now()->startOfDay());
    }

    /** El contenedor de la solicitud: el relacionado, o el del lanzamiento relacionado. */
    public function importacionId(): ?int
    {
        return match ($this->relacionado_tipo) {
            'contenedor' => $this->relacionado_id,
            'lanzamiento' => Lanzamiento::whereKey($this->relacionado_id)->value('importacion_id'),
            default => null,
        };
    }

    public static function siguienteNumero(): string
    {
        $ultimo = (int) static::withTrashed()->max('id');

        return 'SOL-'.str_pad((string) ($ultimo + 1), 4, '0', STR_PAD_LEFT);
    }

    /** Las áreas de una persona; root, todas. */
    public static function areasDe(?User $u): array
    {
        if (! $u) {
            return [];
        }
        if ($u->hasAnyRole(['Aracely', 'Gerencia'])) {
            return array_keys(self::AREAS);
        }

        return array_values(array_filter(array_keys(self::AREAS), fn ($a) => self::ROLES_DE_AREA[$a] && $u->hasAnyRole(self::ROLES_DE_AREA[$a])));
    }

    /** Quiénes atienden un área. Si el área no tiene a nadie, la atiende root. */
    public static function miembros(string $area): Collection
    {
        $roles = \Spatie\Permission\Models\Role::whereIn('name', self::ROLES_DE_AREA[$area] ?? [])->pluck('name')->all();
        $gente = $roles ? User::role($roles)->get(['users.id', 'users.name']) : collect();
        if ($gente->isEmpty()) {
            $root = \Spatie\Permission\Models\Role::whereIn('name', ['Aracely', 'Gerencia'])->pluck('name')->all();
            $gente = $root ? User::role($root)->get(['users.id', 'users.name']) : collect();
        }

        return $gente->unique('id')->sortBy('name')->values();
    }

    public static function describirRelacionado(?string $tipo, ?Model $r): ?array
    {
        if (! $tipo || ! $r) {
            return null;
        }
        if ($tipo === 'tarea') {
            return ['etiqueta' => "Tarea #{$r->id} · {$r->titulo}", 'url' => "/app/tareas?abierta={$r->id}"];
        }

        return Tarea::describirRelacionado($tipo, $r);
    }

    public function relacionado(): ?Model
    {
        $modelo = self::RELACIONABLES[$this->relacionado_tipo]['modelo'] ?? null;

        return $modelo && $this->relacionado_id ? $modelo::find($this->relacionado_id) : null;
    }
}
