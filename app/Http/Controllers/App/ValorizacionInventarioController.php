<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Modules\Inventario\Models\CargaInventario;
use App\Modules\Inventario\Services\ValorizacionInventario;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Excel de valorización de inventario por categoría (reunión con Laida,
 * 9-dic-2026, punto 8): el de una carga (el inventario inicial, para los
 * saldos iniciales de Ana) y el de hoy a costo promedio.
 */
class ValorizacionInventarioController extends Controller
{
    private const PESOS = '"$"#,##0.00';

    public function carga(Request $request, CargaInventario $carga, ValorizacionInventario $servicio): BinaryFileResponse
    {
        $this->autorizar($request);

        return $this->descargar($servicio->deCarga($carga), "valorizacion-{$carga->numero}.xlsx");
    }

    public function hoy(Request $request, ValorizacionInventario $servicio): BinaryFileResponse
    {
        $this->autorizar($request);

        return $this->descargar($servicio->deHoy(), 'valorizacion-inventario-'.now('America/Bogota')->format('Y-m-d').'.xlsx');
    }

    private function autorizar(Request $request): void
    {
        $u = $request->user();
        abort_unless($u?->esEquipoBodega() || $u?->esContable(), 403);
    }

    /** @param  array<string, mixed>  $informe */
    private function descargar(array $informe, string $nombre): BinaryFileResponse
    {
        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet();
        $hoja->setTitle('Valorización');

        $hoja->setCellValue('A1', 'Valorización de inventario por categoría');
        $hoja->setCellValue('A2', $informe['titulo']);
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $f = 4;
        $hoja->fromArray(['Referencia', 'Descripción', 'Cantidad', 'Costo unitario', 'Total'], null, "A{$f}");
        $hoja->getStyle("A{$f}:E{$f}")->getFont()->setBold(true);
        $hoja->getStyle("A{$f}:E{$f}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E5E7EB');
        $f++;

        foreach ($informe['grupos'] as $g) {
            $hoja->setCellValue("A{$f}", $g['categoria']);
            $hoja->getStyle("A{$f}")->getFont()->setBold(true);
            $hoja->getStyle("A{$f}:E{$f}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F3F4F6');
            $f++;
            foreach ($g['filas'] as $r) {
                // La referencia como texto: un código de barras largo no se vuelve 7,7E+12.
                $hoja->setCellValueExplicit("A{$f}", $r['referencia'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $hoja->setCellValue("B{$f}", $r['descripcion']);
                $hoja->setCellValue("C{$f}", $r['cantidad']);
                $hoja->setCellValue("D{$f}", $r['costo']);
                $hoja->setCellValue("E{$f}", $r['total']);
                $f++;
            }
            $hoja->setCellValue("B{$f}", "Subtotal {$g['categoria']}");
            $hoja->setCellValue("C{$f}", $g['cantidad']);
            $hoja->setCellValue("E{$f}", $g['total']);
            $hoja->getStyle("B{$f}:E{$f}")->getFont()->setBold(true);
            $f += 2;
        }

        $hoja->setCellValue("B{$f}", 'TOTAL GENERAL');
        $hoja->setCellValue("C{$f}", $informe['cantidad']);
        $hoja->setCellValue("E{$f}", $informe['total']);
        $hoja->getStyle("B{$f}:E{$f}")->getFont()->setBold(true)->setSize(12);
        $f++;
        if ($informe['sin_costo'] > 0) {
            $hoja->setCellValue("B{$f}", "{$informe['sin_costo']} referencia(s) sin costo: suman unidades pero no valor.");
            $f++;
        }
        if ($informe['negativos'] > 0) {
            $hoja->setCellValue("B{$f}", "{$informe['negativos']} referencia(s) con saldo negativo en el ERP no se valorizan.");
        }

        $hoja->getStyle("C5:C{$f}")->getNumberFormat()->setFormatCode('#,##0');
        $hoja->getStyle("D5:E{$f}")->getNumberFormat()->setFormatCode(self::PESOS);
        $hoja->getColumnDimension('A')->setWidth(20);
        $hoja->getColumnDimension('B')->setWidth(55);
        foreach (['C', 'D', 'E'] as $c) {
            $hoja->getColumnDimension($c)->setWidth(18);
        }
        $hoja->freezePane('A5');

        $ruta = tempnam(sys_get_temp_dir(), 'val').'.xlsx';
        (new Xlsx($libro))->save($ruta);

        return response()->download($ruta, $nombre)->deleteFileAfterSend();
    }
}
