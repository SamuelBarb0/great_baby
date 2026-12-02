<?php

namespace App\Modules\Dropi\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Catálogo en PDF para la gente que no es dropshipper (2-dic-2026, Samuel:
 * «un PDF con el precio sugerido, y si puedes descargar la foto de los
 * productos sería genial»).
 *
 * Sale de lo mismo que ven los dropshippers en Dropi —la foto del catálogo que
 * deja «Actualizar desde Dropi»—: nombre, precio sugerido, stock y la foto
 * principal, que vive en el CDN de Dropi (el ERP no guarda fotos). No depende
 * de los vínculos ERP↔Dropi.
 *
 * Deja dos archivos en storage: el PDF (fotos pequeñas, para mandar por
 * WhatsApp) y un ZIP con las fotos grandes, para hacer videos y publicaciones.
 * Las fotos se bajan una sola vez: el nombre del archivo lleva la ruta del CDN,
 * así que si Dropi cambia la foto se baja la nueva.
 */
class CatalogoParaClientes
{
    public const DIR = 'dropi/catalogo-clientes';

    public const PDF = self::DIR . '/catalogo.pdf';

    public const ZIP = self::DIR . '/fotos.zip';

    /** Qué entró y qué no en el último catálogo armado. */
    public const RESUMEN = self::DIR . '/resumen.json';

    /** Si la foto de Dropi tiene más de esto, se vuelve a leer antes de armar. */
    public const HORAS_FOTO_VIGENTE = 24;

    /**
     * Un sugerido de 10 o de 1 peso es un dato de relleno en Dropi (visto el
     * 2-dic-2026: «Limpiador oral» a $10, un coche a $1): no sale en el catálogo.
     */
    public const SUGERIDO_MINIMO = 1000;

    /** Variaciones que se nombran en la tarjeta; las demás van como «+N más». */
    public const VARIACIONES_VISIBLES = 6;

    /** Lado mayor de la foto en el PDF y en el ZIP, en píxeles. */
    public const LADO_PDF = 500;

    public const LADO_ZIP = 1600;

    public function __construct(protected CatalogoDropi $catalogo) {}

    /**
     * Arma el PDF y el ZIP. Si la foto del catálogo es vieja o no trae las fotos
     * de los productos (las leídas antes del 2-dic-2026), primero la actualiza.
     *
     * @return array{armado_at: string, leido_at: string, productos: int, con_foto: int, fuera: array}
     */
    public function armar(): array
    {
        $foto = $this->catalogo->foto();
        if (self::hayQueReleer($foto)) {
            $this->catalogo->actualizar();
            $foto = $this->catalogo->foto();
        }
        if (! $foto) {
            throw new \RuntimeException('No hay catálogo de Dropi leído: use «Actualizar desde Dropi» en Vincular productos.');
        }

        ['entran' => $entran, 'fuera' => $fuera] = self::seleccionar($foto['productos'] ?? []);

        foreach ($entran as &$p) {
            [$p['foto_pdf'], $p['foto_zip']] = $this->bajarFoto($p['foto']);
            $p['foto_url'] = $p['foto'] ? self::urlCdn($p['foto']) : null;
        }
        unset($p);

        $disco = Storage::disk('local');
        $disco->makeDirectory(self::DIR);
        $armado = now();

        $pdf = Pdf::loadView('dropi.pdf.catalogo-clientes', [
            'productos' => $entran,
            'generado' => $armado,
        ])->setPaper('letter');
        $disco->put(self::PDF, $pdf->output());

        $this->armarZip($entran);

        $resumen = [
            'armado_at' => $armado->toIso8601String(),
            'leido_at' => (string) ($foto['leido_at'] ?? ''),
            'productos' => count($entran),
            'con_foto' => count(array_filter($entran, fn ($p) => $p['foto_zip'] !== null)),
            'fuera' => $fuera,
        ];
        $disco->put(self::RESUMEN, json_encode($resumen, JSON_UNESCAPED_UNICODE));

        return $resumen;
    }

    /** El resumen del último catálogo armado, o null si nunca se ha armado. */
    public function resumen(): ?array
    {
        $disco = Storage::disk('local');
        if (! $disco->exists(self::RESUMEN) || ! $disco->exists(self::PDF)) {
            return null;
        }

        return json_decode($disco->get(self::RESUMEN), true) ?: null;
    }

    public static function hayQueReleer(?array $foto): bool
    {
        if (! $foto || empty($foto['productos'])) {
            return true;
        }
        // Leída antes de que el catálogo guardara la foto de cada producto.
        if (! array_key_exists('foto', $foto['productos'][0])) {
            return true;
        }
        $leido = isset($foto['leido_at']) ? Carbon::parse($foto['leido_at']) : null;

        return ! $leido || $leido->lt(now()->subHours(self::HORAS_FOTO_VIGENTE));
    }

    /**
     * Qué productos entran y con qué precio. Entra lo que tiene stock y un
     * sugerido válido; de un producto con variaciones sólo cuentan las que
     * tienen stock y sugerido válido.
     *
     * @param  array<int, array>  $productos  productos de la foto del catálogo (CatalogoDropi::resumir)
     * @return array{entran: array<int, array>, fuera: array<int, array{nombre: string, sku: ?string, motivo: string}>}
     */
    public static function seleccionar(array $productos): array
    {
        $entran = [];
        $fuera = [];
        foreach ($productos as $p) {
            $llaves = $p['llaves'] ?? [];
            $conStock = array_values(array_filter($llaves, fn ($ll) => (int) ($ll['stock'] ?? 0) > 0));
            $validas = array_values(array_filter($conStock, fn ($ll) => self::sugeridoValido($ll)));

            if ($conStock === []) {
                $fuera[] = ['nombre' => (string) $p['nombre'], 'sku' => $p['sku'] ?? null, 'motivo' => 'Sin stock en Dropi'];

                continue;
            }
            if ($validas === []) {
                $fuera[] = ['nombre' => (string) $p['nombre'], 'sku' => $p['sku'] ?? null, 'motivo' => 'Sin precio sugerido en Dropi (o menor que el precio al dropshipper)'];

                continue;
            }

            $sugeridos = array_map(fn ($ll) => (float) $ll['precio_sugerido'], $validas);
            $variaciones = array_values(array_unique(array_filter(array_map(fn ($ll) => trim((string) ($ll['variacion'] ?? '')), $validas))));

            $entran[] = [
                'id' => (int) $p['id'],
                'nombre' => self::nombreBonito((string) $p['nombre']),
                // Dropi tiene SKU de relleno («-0»): ese no se imprime.
                'sku' => ($p['sku_valido'] ?? false) ? $p['sku'] : null,
                'categoria' => $p['categorias'][0] ?? null,
                'foto' => $p['foto'] ?? null,
                'sugerido_min' => min($sugeridos),
                'sugerido_max' => max($sugeridos),
                'variaciones' => array_slice($variaciones, 0, self::VARIACIONES_VISIBLES),
                'variaciones_mas' => max(0, count($variaciones) - self::VARIACIONES_VISIBLES),
            ];
        }

        // Por categoría y nombre: lo parecido queda junto en el papel.
        usort($entran, fn ($a, $b) => [Str::ascii((string) $a['categoria']), Str::ascii($a['nombre'])] <=> [Str::ascii((string) $b['categoria']), Str::ascii($b['nombre'])]);
        usort($fuera, fn ($a, $b) => strcasecmp($a['nombre'], $b['nombre']));

        return ['entran' => $entran, 'fuera' => $fuera];
    }

    public static function sugeridoValido(array $llave): bool
    {
        $sugerido = (float) ($llave['precio_sugerido'] ?? 0);
        $precio = (float) ($llave['precio'] ?? 0);

        return $sugerido >= self::SUGERIDO_MINIMO && $sugerido >= $precio;
    }

    /** «COCHE MALETA PARA BEBES» → «Coche maleta para bebes»; lo que ya viene escrito normal se deja. */
    public static function nombreBonito(string $nombre): string
    {
        $nombre = trim(preg_replace('/\s+/u', ' ', $nombre));
        if ($nombre !== '' && mb_strtoupper($nombre) === $nombre) {
            $nombre = mb_strtolower($nombre);
        }

        return mb_strtoupper(mb_substr($nombre, 0, 1)) . mb_substr($nombre, 1);
    }

    public static function urlCdn(string $ruta): string
    {
        return rtrim((string) config('dropi.web.stickers_url'), '/') . '/' . ltrim($ruta, '/');
    }

    /** «Coche maleta gris», «GB-014» → «coche-maleta-gris-GB-014.jpg». */
    public static function nombreEnZip(array $p): string
    {
        $base = Str::limit(Str::slug($p['nombre']), 80, '');
        // La referencia tal cual (mayúsculas incluidas), sólo sin caracteres raros.
        $ref = trim(preg_replace('/[^A-Za-z0-9]+/', '-', Str::ascii((string) ($p['sku'] ?: $p['id']))), '-');

        return trim($base . '-' . $ref, '-') . '.jpg';
    }

    /**
     * Baja la foto del CDN una sola vez y guarda dos copias en JPG: la del PDF
     * y la del ZIP. Si Dropi no la entrega, el producto sale sin foto.
     *
     * @return array{0: ?string, 1: ?string}  rutas absolutas [pdf, zip]
     */
    private function bajarFoto(?string $ruta): array
    {
        if (! $ruta) {
            return [null, null];
        }
        $disco = Storage::disk('local');
        $clave = substr(sha1($ruta), 0, 16);
        $chica = self::DIR . "/fotos/{$clave}-pdf.jpg";
        $grande = self::DIR . "/fotos/{$clave}-zip.jpg";

        if (! $disco->exists($chica) || ! $disco->exists($grande)) {
            $resp = rescue(fn () => Http::timeout(30)->retry(2, 2000, throw: false)->get(self::urlCdn($ruta)), null, false);
            $bytes = $resp?->successful() ? $resp->body() : null;
            $img = $bytes ? @imagecreatefromstring($bytes) : false;
            if (! $img) {
                return [null, null];
            }
            $disco->makeDirectory(self::DIR . '/fotos');
            $disco->put($chica, self::jpg($img, self::LADO_PDF, 80));
            $disco->put($grande, self::jpg($img, self::LADO_ZIP, 88));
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

    /** Las fotos grandes con nombre legible; si dos productos se llaman igual, el segundo lleva «-2». */
    private function armarZip(array $productos): void
    {
        $disco = Storage::disk('local');
        $tmp = $disco->path(self::DIR . '/fotos-armando.zip');
        @unlink($tmp);

        $zip = new \ZipArchive;
        if ($zip->open($tmp, \ZipArchive::CREATE) !== true) {
            throw new \RuntimeException('No se pudo crear el ZIP de fotos.');
        }
        $usados = [];
        foreach ($productos as $p) {
            if (! $p['foto_zip']) {
                continue;
            }
            $nombre = self::nombreEnZip($p);
            $n = ($usados[$nombre] ?? 0) + 1;
            $usados[$nombre] = $n;
            if ($n > 1) {
                $nombre = preg_replace('/\.jpg$/', "-{$n}.jpg", $nombre);
            }
            // Ya es JPG comprimido: guardarlo sin volver a comprimir.
            $zip->addFile($p['foto_zip'], $nombre);
            $zip->setCompressionName($nombre, \ZipArchive::CM_STORE);
        }
        $zip->close();

        // Si no hubo ninguna foto, ZipArchive no escribe el archivo.
        if (! file_exists($tmp)) {
            $vacio = new \ZipArchive;
            $vacio->open($tmp, \ZipArchive::CREATE);
            $vacio->addFromString('LEEME.txt', 'Ningún producto del catálogo tiene foto en Dropi.');
            $vacio->close();
        }
        rename($tmp, $disco->path(self::ZIP));
    }
}
