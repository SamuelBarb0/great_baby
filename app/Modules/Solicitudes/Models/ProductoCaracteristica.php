<?php

namespace App\Modules\Solicitudes\Models;

use App\Models\User;
use App\Modules\Compras\Models\Importacion;
use App\Modules\Dropi\Models\Producto;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lo que Compras informa de una referencia («Requerimientos Marketing V5», 4.5):
 * Marketing lo ve en la ficha del producto antes de fotografiar o describirlo.
 */
class ProductoCaracteristica extends Model
{
    protected $table = 'producto_caracteristicas';

    protected $guarded = ['id'];

    public const CATEGORIAS = [
        'caracteristicas' => 'Características',
        'elementos_especiales' => 'Elementos especiales',
        'variantes' => 'Variantes',
        'observaciones' => 'Observaciones',
    ];

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }

    public function importacion(): BelongsTo
    {
        return $this->belongsTo(Importacion::class);
    }

    public function solicitud(): BelongsTo
    {
        return $this->belongsTo(Solicitud::class);
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    public function paraVista(): array
    {
        return [
            'id' => $this->id,
            'categoria' => $this->categoria,
            'categoria_label' => self::CATEGORIAS[$this->categoria] ?? $this->categoria,
            'texto' => $this->texto,
            'producto' => $this->producto ? trim(($this->producto->referencia ? "{$this->producto->referencia} · " : '').$this->producto->nombre) : null,
            'contenedor' => $this->importacion?->numero,
            'solicitud' => $this->solicitud?->numero,
            'solicitud_id' => $this->solicitud_id,
            'autor' => $this->autor?->name,
            'en' => $this->created_at?->format('Y-m-d H:i'),
        ];
    }
}
