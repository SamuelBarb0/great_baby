<?php

namespace App\Modules\Dropi\Services;

use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Modules\Inventario\Services\ValorizacionInventario;

/**
 * Informe de precios (reunión con Laida, 9-dic-2026, punto 14): todo lo que
 * tiene stock en el ERP con su precio de Dropi (el del catálogo para los
 * dropshippers, no el costo) y el sugerido, agrupado por categoría.
 *
 * Los precios son los de la ficha, por unidad del ERP (SincronizarPreciosDropi);
 * una variante sin precio propio usa el de su producto. El costo es el promedio
 * ponderado de sus entradas (el de la valorización) y, si no tiene entradas con
 * costo, el de la ficha.
 *
 * @phpstan-type Fila array{referencia: string, descripcion: string, stock: float, costo: float, precio_dropi: ?float, sugerido: ?float, margen_pct: ?float, ganancia_dropshipper: ?float, estado: string}
 */
class InformePreciosDropi
{
    public const SIN_PRECIO = 'sin_precio';

    public const BAJO_COSTO = 'bajo_costo';

    public const OK = 'ok';

    public const SIN_CATEGORIA = ValorizacionInventario::SIN_CATEGORIA;

    public function __construct(protected ValorizacionInventario $valorizacion) {}

    /**
     * `precios_at` es el último CAMBIO de precio (la sincronización solo lo
     * mueve si cambia); `leido_at`, la última lectura del catálogo de Dropi.
     *
     * @return array{grupos: list<array{categoria: string, filas: list<Fila>}>, productos: int, sin_precio: int, bajo_costo: int, precios_at: ?string, leido_at: ?string}
     */
    public function generar(): array
    {
        $saldos = array_filter($this->valorizacion->saldos(), fn ($s) => $s > 0);
        $costos = $this->valorizacion->costosPromedio();

        $vIds = $pIds = [];
        foreach (array_keys($saldos) as $llave) {
            [$t, $id] = explode(':', $llave);
            $t === 'v' ? $vIds[] = (int) $id : $pIds[] = (int) $id;
        }
        $variantes = ProductoVariante::with('producto.categoriaMaestra')->whereIn('id', $vIds)->get()->keyBy('id');
        $productos = Producto::with('categoriaMaestra')->whereIn('id', $pIds)->get()->keyBy('id');

        $grupos = [];
        $sinPrecio = $bajoCosto = 0;
        $preciosAt = null;
        foreach ($saldos as $llave => $stock) {
            [$t, $id] = explode(':', $llave);
            $v = $t === 'v' ? $variantes->get((int) $id) : null;
            $p = $v?->producto ?? ($t === 'p' ? $productos->get((int) $id) : null);
            if (! $p) {
                continue;
            }
            $precio = self::monto($v?->precio_dropi) ?? self::monto($p->precio_dropi);
            $sugerido = self::monto($v?->precio_sugerido_dropi) ?? self::monto($p->precio_sugerido_dropi);
            $costo = (float) ($costos[$llave] ?? 0) ?: (float) ($p->precio_proveedor ?? 0);

            $estado = match (true) {
                $precio === null => self::SIN_PRECIO,
                $costo > 0 && $precio < $costo => self::BAJO_COSTO,
                default => self::OK,
            };
            $estado === self::SIN_PRECIO && $sinPrecio++;
            $estado === self::BAJO_COSTO && $bajoCosto++;
            if ($p->precios_dropi_at && (! $preciosAt || $p->precios_dropi_at->gt($preciosAt))) {
                $preciosAt = $p->precios_dropi_at;
            }

            $color = trim(implode(' ', array_filter([$v?->color_nombre, $v?->talla])));
            $categoria = trim((string) ($p->categoriaMaestra?->nombre ?: $p->categoria)) ?: self::SIN_CATEGORIA;
            $grupos[$categoria][] = [
                'referencia' => (string) ($v?->codigo_barras ?: $p->referencia),
                'descripcion' => $p->nombre.($color !== '' ? " · {$color}" : ''),
                'stock' => (float) $stock,
                'costo' => round($costo, 2),
                'precio_dropi' => $precio,
                'sugerido' => $sugerido,
                'margen_pct' => $precio !== null && $costo > 0 ? round(($precio - $costo) / $costo * 100, 1) : null,
                'ganancia_dropshipper' => $precio !== null && $sugerido !== null ? round($sugerido - $precio, 2) : null,
                'estado' => $estado,
            ];
        }

        uksort($grupos, fn ($a, $b) => [$a === self::SIN_CATEGORIA, $a] <=> [$b === self::SIN_CATEGORIA, $b]);
        $salida = [];
        foreach ($grupos as $categoria => $filas) {
            usort($filas, fn ($a, $b) => strcasecmp($a['descripcion'], $b['descripcion']));
            $salida[] = ['categoria' => $categoria, 'filas' => $filas];
        }

        return [
            'grupos' => $salida,
            'productos' => array_sum(array_map(fn ($g) => count($g['filas']), $salida)),
            'sin_precio' => $sinPrecio,
            'bajo_costo' => $bajoCosto,
            'precios_at' => $preciosAt?->timezone('America/Bogota')->format('Y-m-d H:i'),
            'leido_at' => self::leidoAt(),
        ];
    }

    /**
     * El informe en un .xlsx temporal: por categoría, con un resumen arriba; en
     * rojo lo que se vende por debajo del costo y en amarillo lo que no tiene precio.
     */
    public function excel(array $informe): string
    {
        $libro = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $hoja = $libro->getActiveSheet();
        $hoja->setTitle('Precios');
        $solido = \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID;

        $hoja->setCellValue('A1', 'Informe de precios · inventario con stock');
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $hoja->setCellValue('A2', 'Generado '.now('America/Bogota')->format('Y-m-d H:i').' · catálogo de Dropi leído '.($informe['leido_at'] ?? '—').' · último cambio de precio '.($informe['precios_at'] ?? '—').' · precios por unidad del ERP');
        $hoja->setCellValue('A3', "{$informe['productos']} referencias con stock · {$informe['sin_precio']} sin precio de Dropi · {$informe['bajo_costo']} con precio de Dropi por debajo del costo");
        $hoja->getStyle('A3')->getFont()->setBold(true);

        $f = 5;
        $hoja->fromArray(['Referencia', 'Descripción', 'Stock', 'Costo promedio', 'Precio Dropi', 'Sugerido', 'Margen sobre costo', 'Ganancia dropshipper', 'Observación'], null, "A{$f}");
        $hoja->getStyle("A{$f}:I{$f}")->getFont()->setBold(true);
        $hoja->getStyle("A{$f}:I{$f}")->getFill()->setFillType($solido)->getStartColor()->setRGB('E5E7EB');
        $f++;
        foreach ($informe['grupos'] as $g) {
            $hoja->setCellValue("A{$f}", $g['categoria']);
            $hoja->getStyle("A{$f}")->getFont()->setBold(true);
            $hoja->getStyle("A{$f}:I{$f}")->getFill()->setFillType($solido)->getStartColor()->setRGB('F3F4F6');
            $f++;
            foreach ($g['filas'] as $r) {
                $hoja->setCellValueExplicit("A{$f}", $r['referencia'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $hoja->setCellValue("B{$f}", $r['descripcion']);
                $hoja->setCellValue("C{$f}", $r['stock']);
                $hoja->setCellValue("D{$f}", $r['costo'] > 0 ? $r['costo'] : null);
                $hoja->setCellValue("E{$f}", $r['precio_dropi']);
                $hoja->setCellValue("F{$f}", $r['sugerido']);
                $hoja->setCellValue("G{$f}", $r['margen_pct'] !== null ? $r['margen_pct'] / 100 : null);
                $hoja->setCellValue("H{$f}", $r['ganancia_dropshipper']);
                $obs = match ($r['estado']) {
                    self::SIN_PRECIO => 'Sin precio de Dropi',
                    self::BAJO_COSTO => 'Precio de Dropi por debajo del costo',
                    default => null,
                };
                $hoja->setCellValue("I{$f}", $obs);
                if ($obs) {
                    $hoja->getStyle("A{$f}:I{$f}")->getFill()->setFillType($solido)->getStartColor()
                        ->setRGB($r['estado'] === self::BAJO_COSTO ? 'FECACA' : 'FEF08A');
                }
                $f++;
            }
            $f++;
        }

        $hoja->getStyle("C6:C{$f}")->getNumberFormat()->setFormatCode('#,##0');
        $hoja->getStyle("D6:F{$f}")->getNumberFormat()->setFormatCode('"$"#,##0');
        $hoja->getStyle("G6:G{$f}")->getNumberFormat()->setFormatCode('0.0%');
        $hoja->getStyle("H6:H{$f}")->getNumberFormat()->setFormatCode('"$"#,##0');
        foreach (['A' => 20, 'B' => 55, 'C' => 10, 'D' => 16, 'E' => 16, 'F' => 16, 'G' => 18, 'H' => 20, 'I' => 36] as $c => $w) {
            $hoja->getColumnDimension($c)->setWidth($w);
        }
        $hoja->freezePane('A6');

        $ruta = tempnam(sys_get_temp_dir(), 'pre').'.xlsx';
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($libro))->save($ruta);

        return $ruta;
    }

    /** Cuándo se leyó por última vez el catálogo de Dropi (la foto de cada hora). */
    private static function leidoAt(): ?string
    {
        try {
            $leido = app(CatalogoDropi::class)->foto()['leido_at'] ?? null;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        return $leido ? \Illuminate\Support\Carbon::parse($leido)->timezone('America/Bogota')->format('Y-m-d H:i') : null;
    }

    /** Un precio en cero o vacío no es un precio. */
    private static function monto(mixed $v): ?float
    {
        return $v !== null && (float) $v > 0 ? round((float) $v, 2) : null;
    }
}
