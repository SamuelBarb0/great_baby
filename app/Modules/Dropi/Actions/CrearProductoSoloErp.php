<?php

namespace App\Modules\Dropi\Actions;

use App\Modules\Catalogo\Models\Impuesto;
use App\Modules\Compras\Services\ColoresDeImportacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Services\CatalogoDropi;
use App\Support\PasoNoPermitido;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Crea un producto que sólo vive en el ERP (audio del 16-dic-2026: «que sólo
 * aparezcan en el ERP para facturarse»). Nace sin stock ni costo: entran con la
 * compra. Nunca se manda a Dropi.
 *
 * Frena los repetidos, que es como la bicicleta XT-601 terminó con dos fichas:
 * una referencia que ya existe —en el ERP o como SKU en Dropi— no se vuelve a
 * crear, y un nombre parecido hay que confirmarlo.
 */
class CrearProductoSoloErp
{
    /** Palabras que no distinguen un producto de otro. */
    private const VACIAS = ['DE', 'DEL', 'LA', 'LAS', 'EL', 'LOS', 'CON', 'SIN', 'PARA', 'POR', 'EN', 'Y', 'X', 'UND', 'UNIDAD', 'SET'];

    /** Cuántos parecidos se muestran. */
    private const PARECIDOS = 6;

    /**
     * @param  array{nombre:string, referencia?:?string, colores?:?list<string>, lleva_iva?:bool, precio_venta?:float|string|null, es_nuevo?:bool}  $datos
     */
    public static function run(array $datos): Producto
    {
        $nombre = preg_replace('/\s+/u', ' ', trim((string) $datos['nombre']));
        $referencia = trim((string) ($datos['referencia'] ?? ''));
        if ($nombre === '') {
            throw new PasoNoPermitido('Escriba el nombre del producto.');
        }
        if ($error = self::errorReferencia($referencia)) {
            throw new PasoNoPermitido($error);
        }
        if (empty($datos['es_nuevo']) && self::parecidos($nombre)) {
            throw new PasoNoPermitido('Ya hay productos parecidos: confirme que no es ninguno de ellos.');
        }
        $iva = null;
        if (! empty($datos['lleva_iva'])) {
            $iva = Impuesto::where('tipo', 'iva')->where('activo', true)->where('porcentaje', 19)->value('id')
                ?? throw new PasoNoPermitido('No está configurado el IVA del 19 % en los impuestos.');
        }

        return DB::transaction(function () use ($nombre, $referencia, $datos, $iva) {
            $producto = Producto::sinKardexAutomatico(fn () => Producto::create([
                'referencia' => $referencia !== '' ? $referencia : self::referenciaLibre(),
                'nombre' => $nombre,
                'precio_proveedor' => 0,
                'impuesto_id' => $iva,
                'activo' => true,
                'desglose_stock' => false,
                'solo_erp' => true,
            ]));
            // El precio que propone Ventas directas: con IVA, como los de Dropi.
            if ((float) ($datos['precio_venta'] ?? 0) > 0) {
                $producto->forceFill(['precio_dropi' => round((float) $datos['precio_venta'], 2)])->save();
            }
            foreach ($datos['colores'] ?? [] as $color) {
                app(ColoresDeImportacion::class)->varianteDe($producto, mb_substr((string) $color, 0, 60));
            }

            return $producto->refresh();
        });
    }

    /** Por qué esa referencia no sirve para un producto nuevo, o null si sirve (vacía sirve: se pone sola). */
    public static function errorReferencia(string $referencia): ?string
    {
        $referencia = trim($referencia);
        if ($referencia === '') {
            return null;
        }
        if ($p = Producto::buscarPorReferencia($referencia) ?? Producto::withTrashed()->where('referencia', $referencia)->first()) {
            return "La referencia «{$referencia}» ya es de «{$p->nombre}» ({$p->referencia})".($p->trashed() ? ', que está en la papelera.' : '. Búsquelo y úselo: no lo cree otra vez.');
        }
        $catalogo = app(CatalogoDropi::class);
        $sku = mb_strtoupper($referencia);
        $enDropi = collect($catalogo->foto()['productos'] ?? [])->concat($catalogo->indice())
            ->first(fn ($p) => mb_strtoupper(trim((string) ($p['sku'] ?? ''))) === $sku);
        if (! $enDropi) {
            return null;
        }
        $ficha = Producto::where('dropi_sku', (string) $enDropi['id'])->first();

        return "«{$referencia}» ya está en Dropi: es «{$enDropi['nombre']}»".($ficha ? ", y en el ERP es {$ficha->referencia}. Búsquelo y úselo: no lo cree otra vez." : '. No es un producto sólo del ERP.');
    }

    /**
     * Productos activos con un nombre parecido, el más parecido primero. «BICICLETA»
     * se parece a todas las bicicletas: es un aviso, no un bloqueo.
     *
     * @return list<string> «XT-606 · BICICLETA»
     */
    public static function parecidos(string $nombre): array
    {
        $mias = self::palabras($nombre);
        if (! $mias) {
            return [];
        }

        return Producto::query()->where('activo', true)
            ->where(function ($q) use ($mias) {
                foreach ($mias as $w) {
                    $q->orWhere('nombre', 'like', '%'.addcslashes($w, '%_\\').'%');
                }
            })
            ->get(['id', 'referencia', 'nombre'])
            ->map(function (Producto $p) use ($mias) {
                $suyas = self::palabras($p->nombre);
                $comunes = count(array_intersect($mias, $suyas));

                return ['p' => $p, 'contenida' => $suyas ? $comunes / min(count($mias), count($suyas)) : 0,
                    'parecido' => $suyas ? 2 * $comunes / (count($mias) + count($suyas)) : 0];
            })
            ->filter(fn ($x) => $x['contenida'] >= 0.6)
            ->sortByDesc('parecido')->take(self::PARECIDOS)
            ->map(fn ($x) => "{$x['p']->referencia} · {$x['p']->nombre}")->values()->all();
    }

    /** @return list<string> las palabras que importan, sin tildes, en mayúscula y en singular */
    private static function palabras(string $nombre): array
    {
        $palabras = preg_split('/[^A-Z0-9]+/', mb_strtoupper(Str::ascii($nombre)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_map(
            fn ($w) => mb_strlen($w) > 4 ? preg_replace('/S$/', '', $w) : $w,
            array_filter($palabras, fn ($w) => mb_strlen($w) > 1 && ! in_array($w, self::VACIAS, true)),
        )));
    }

    /** ERP-0001, ERP-0002… la siguiente que nadie haya usado. */
    private static function referenciaLibre(): string
    {
        $n = (int) Producto::withTrashed()->where('referencia', 'REGEXP', '^ERP-[0-9]+$')->lockForUpdate()
            ->pluck('referencia')->map(fn ($r) => (int) substr($r, 4))->max();
        do {
            $referencia = 'ERP-'.str_pad((string) ++$n, 4, '0', STR_PAD_LEFT);
        } while (self::errorReferencia($referencia) !== null);

        return $referencia;
    }
}
