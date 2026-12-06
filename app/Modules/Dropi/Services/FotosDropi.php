<?php

namespace App\Modules\Dropi\Services;

use App\Modules\Dropi\Models\DropiPedidoItem;
use App\Modules\Dropi\Models\DropiVinculoProducto;
use App\Modules\Dropi\Models\Producto;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Las fotos de los productos, sacadas de Dropi (3-dic-2026, Samuel: «ahora con
 * todos los productos sincronizados, ponerle imágenes a los productos» en el
 * empaque, en «Buscar producto» y en «Mis productos en Dropi»).
 *
 * El ERP no guarda fotos: la principal de cada producto vive en el CDN de Dropi
 * y viene en la foto del catálogo (CatalogoDropi::resumir). Aquí se sabe cuál
 * le toca a cada cosa del ERP y se baja una sola vez, reducida, para servirla
 * desde el ERP (route dropi.foto): las originales son PNG grandes y lentos para
 * la PC de bodega. Dropi no tiene foto por color: es una por producto.
 *
 * Es la misma caché del catálogo en PDF (CatalogoParaClientes): el nombre del
 * archivo lleva la ruta del CDN, así que si Dropi cambia la foto se baja la nueva.
 */
class FotosDropi
{
    public const DIR = CatalogoParaClientes::DIR . '/fotos';

    /** Si Dropi no entregó una foto, no se vuelve a pedir en este tiempo. */
    private const MINUTOS_SIN_REINTENTO = 60;

    public function __construct(protected CatalogoDropi $catalogo) {}

    /**
     * Lo que sale del catálogo leído, ya cruzado con los vínculos: qué producto
     * de Dropi le toca a cada llave y a cada producto del ERP. Se recalcula cuando
     * se relee Dropi o cambian los vínculos.
     *
     * @return array{rutas: array<int, string>, llaves: array<string, int>, productos: array<int, int>}
     */
    public function mapa(): array
    {
        return $this->mapa ??= $this->leerMapa();
    }

    /** Armado en esta petición (la clase es scoped: una por petición). */
    private ?array $mapa = null;

    private function leerMapa(): array
    {
        $foto = $this->catalogo->foto();
        if (! $foto) {
            return ['rutas' => [], 'llaves' => [], 'productos' => []];
        }
        $firmaVinculos = DropiVinculoProducto::query()->selectRaw('COUNT(*) as n, MAX(updated_at) as u')->first();
        $clave = 'dropi:fotos:mapa:' . md5(($foto['leido_at'] ?? '') . '|' . $firmaVinculos?->n . '|' . $firmaVinculos?->u
            . '|' . Producto::query()->whereNotNull('dropi_sku')->count());

        return Cache::remember($clave, now()->addHours(6), fn () => self::armarMapa($foto['productos'] ?? []));
    }

    /** @param  array<int, array>  $productos  productos de la foto del catálogo */
    public static function armarMapa(array $productos): array
    {
        $rutas = [];
        $llaves = [];
        foreach ($productos as $p) {
            if (empty($p['foto'])) {
                continue;
            }
            $rutas[(int) $p['id']] = (string) $p['foto'];
            foreach ($p['llaves'] ?? [] as $ll) {
                $llaves[(string) $ll['llave']] = (int) $p['id'];
            }
        }

        // Producto del ERP → producto de Dropi: el que se creó desde ese (dropi_sku);
        //   si no, el de Dropi con más variaciones vinculadas a él (un pack «X 2»
        //   es otro producto en Dropi, con otra foto, y suele tener menos).
        $porProducto = [];
        $votos = [];
        DropiVinculoProducto::query()->with('variante:id,producto_id')->get(['sku_dropi', 'variante_id', 'producto_id'])
            ->each(function (DropiVinculoProducto $v) use ($llaves, &$votos) {
                $erp = $v->variante?->producto_id ?? $v->producto_id;
                $dropi = $llaves[$v->sku_dropi] ?? null;
                if ($erp && $dropi) {
                    $votos[$erp][$dropi] = ($votos[$erp][$dropi] ?? 0) + 1;
                }
            });
        foreach ($votos as $erp => $porDropi) {
            arsort($porDropi);
            $porProducto[$erp] = (int) array_key_first($porDropi);
        }
        Producto::query()->whereNotNull('dropi_sku')->get(['id', 'dropi_sku'])
            ->each(function (Producto $p) use ($rutas, &$porProducto) {
                if (ctype_digit((string) $p->dropi_sku) && isset($rutas[(int) $p->dropi_sku])) {
                    $porProducto[$p->id] = (int) $p->dropi_sku;
                }
            });

        return ['rutas' => $rutas, 'llaves' => $llaves, 'productos' => $porProducto];
    }

    /** La URL de la foto de un producto de Dropi, o null si Dropi no tiene foto de él. */
    public function urlDeDropi(?int $dropiId): ?string
    {
        return $dropiId && isset($this->mapa()['rutas'][$dropiId]) ? route('dropi.foto', $dropiId) : null;
    }

    /** La foto de un producto del ERP. */
    public function urlDeProducto(?int $productoId): ?string
    {
        return $productoId ? $this->urlDeDropi($this->mapa()['productos'][$productoId] ?? null) : null;
    }

    /**
     * La foto de una línea de pedido: la del producto de Dropi que compró la
     * clienta (su llave; un pack trae la suya) y, si no, la del producto del ERP.
     */
    public function urlDeItem(DropiPedidoItem $item): ?string
    {
        $mapa = $this->mapa();
        $dropi = $mapa['llaves'][(string) $item->sku_dropi] ?? null;

        return $this->urlDeDropi($dropi)
            ?? $this->urlDeProducto($item->variante?->producto_id ?? $item->producto_id);
    }

    /**
     * El JPG reducido (lado mayor 500 px) de un producto de Dropi en disco,
     * bajándolo la primera vez. Null si Dropi no tiene foto o no la entregó.
     */
    public function archivo(int $dropiId): ?string
    {
        $ruta = $this->mapa()['rutas'][$dropiId] ?? null;

        return $ruta ? $this->bajar($ruta)[0] : null;
    }

    /**
     * Baja la foto del CDN una sola vez y guarda dos copias en JPG: la chica
     * (PDF y pantallas) y la grande (ZIP del catálogo).
     *
     * @return array{0: ?string, 1: ?string}  rutas absolutas [chica, grande]
     */
    public function bajar(?string $ruta): array
    {
        if (! $ruta) {
            return [null, null];
        }
        $disco = Storage::disk('local');
        $clave = substr(sha1($ruta), 0, 16);
        $chica = self::DIR . "/{$clave}-pdf.jpg";
        $grande = self::DIR . "/{$clave}-zip-" . CatalogoParaClientes::LADO_ZIP . '.jpg';

        // La grande de antes (`-zip.jpg`, 1600 px hasta el 6-dic-2026) se reduce
        // aquí mismo, sin volver a bajarla de Dropi, y se borra.
        $vieja = self::DIR . "/{$clave}-zip.jpg";
        if ($disco->exists($chica) && ! $disco->exists($grande) && $disco->exists($vieja)) {
            $img = @imagecreatefromstring((string) $disco->get($vieja));
            if ($img) {
                $disco->put($grande, self::jpg($img, CatalogoParaClientes::LADO_ZIP, CatalogoParaClientes::CALIDAD_ZIP));
                imagedestroy($img);
                $disco->delete($vieja);
            }
        }

        if (! $disco->exists($chica) || ! $disco->exists($grande)) {
            $falla = "dropi:foto:falla:{$clave}";
            if (Cache::has($falla)) {
                return [null, null];
            }
            $resp = rescue(fn () => Http::timeout(20)->retry(2, 1000, throw: false)->get(CatalogoParaClientes::urlCdn($ruta)), null, false);
            $bytes = $resp?->successful() ? $resp->body() : null;
            $img = $bytes ? @imagecreatefromstring($bytes) : false;
            if (! $img) {
                Cache::put($falla, true, now()->addMinutes(self::MINUTOS_SIN_REINTENTO));

                return [null, null];
            }
            $disco->makeDirectory(self::DIR);
            $disco->put($chica, self::jpg($img, CatalogoParaClientes::LADO_PDF, 80));
            $disco->put($grande, self::jpg($img, CatalogoParaClientes::LADO_ZIP, CatalogoParaClientes::CALIDAD_ZIP));
            imagedestroy($img);
        }

        return [$disco->path($chica), $disco->path($grande)];
    }

    /** La imagen reducida (nunca agrandada) a JPG, sobre fondo blanco (los PNG traen transparencia). */
    private static function jpg(\GdImage $img, int $lado, int $calidad): string
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $escala = min(1, $lado / max($w, $h));
        $nw = max(1, (int) round($w * $escala));
        $nh = max(1, (int) round($h * $escala));

        $lienzo = imagecreatetruecolor($nw, $nh);
        imagefill($lienzo, 0, 0, imagecolorallocate($lienzo, 255, 255, 255));
        imagecopyresampled($lienzo, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);

        ob_start();
        imagejpeg($lienzo, null, $calidad);
        $jpg = (string) ob_get_clean();
        imagedestroy($lienzo);

        return $jpg;
    }
}
