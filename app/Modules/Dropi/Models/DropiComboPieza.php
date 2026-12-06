<?php

namespace App\Modules\Dropi\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Una pieza de la receta de un combo de Dropi (5-dic-2026): la llave del combo
 * (`sku_dropi`, por color) lleva `cantidad` de este producto o variante del ERP.
 *
 * Great Baby compra y vende las piezas sueltas; el combo sólo existe en Dropi.
 * Un pedido del combo guarda su línea tal como viene de Dropi y debajo una
 * línea por pieza con la llave de pieza (`PZ-v<variante>` / `PZ-p<producto>`),
 * que es la que se recoge, se escanea y descuenta del inventario. El stock del
 * combo es el de la pieza más escasa (como en el sistema anterior).
 */
class DropiComboPieza extends Model
{
    protected $table = 'dropi_combo_piezas';

    protected $fillable = ['sku_dropi', 'producto_id', 'variante_id', 'cantidad', 'creado_por'];

    protected $casts = ['cantidad' => 'integer'];

    public const PREFIJO_PIEZA = 'PZ-';

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    public function variante(): BelongsTo
    {
        return $this->belongsTo(ProductoVariante::class, 'variante_id');
    }

    /** La receta de una llave de Dropi; vacía si no es combo. */
    public static function recetaDe(?string $sku): Collection
    {
        if ($sku === null || $sku === '' || str_starts_with($sku, self::PREFIJO_PIEZA)) {
            return collect();
        }

        return static::query()->where('sku_dropi', $sku)->orderBy('id')->get();
    }

    /** La llave con que una pieza va en el pedido: `PZ-v12` (variante) o `PZ-p5` (producto sin variantes). */
    public static function llavePieza(?int $varianteId, ?int $productoId): string
    {
        return self::PREFIJO_PIEZA . ($varianteId ? "v{$varianteId}" : "p{$productoId}");
    }

    public function llave(): string
    {
        return self::llavePieza($this->variante_id, $this->producto_id);
    }

    /**
     * Lo que apunta una llave de pieza, en el formato de
     * ResolverEstadoInicial::destinoPara(); null si no es llave de pieza.
     *
     * @return array{variante_id: ?int, producto_id: ?int, unidades: int}|null
     */
    public static function destinoDeLlave(?string $sku): ?array
    {
        if ($sku === null || ! preg_match('/^' . self::PREFIJO_PIEZA . '([vp])(\d+)$/', $sku, $m)) {
            return null;
        }

        return $m[1] === 'v'
            ? ['variante_id' => (int) $m[2], 'producto_id' => null, 'unidades' => 1]
            : ['variante_id' => null, 'producto_id' => (int) $m[2], 'unidades' => 1];
    }

    /** «Casco infantil · ROJO» para mostrar la pieza. */
    public function nombre(): string
    {
        if ($this->variante) {
            $v = $this->variante;
            $detalle = collect([$v->color_nombre, $v->diseno_nombre, $v->talla])->filter()->implode(' ');

            return trim(($v->producto?->nombre ?? 'Variante') . ($detalle !== '' ? " · {$detalle}" : ''));
        }

        return (string) ($this->producto?->nombre ?? 'Producto');
    }
}
