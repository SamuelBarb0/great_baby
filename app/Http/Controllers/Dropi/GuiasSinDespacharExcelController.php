<?php

namespace App\Http\Controllers\Dropi;

use App\Http\Controllers\Controller;
use App\Modules\Dropi\Filament\Pages\GuiasSinDespacharDropi;
use App\Modules\Dropi\Services\GuiasSinDespachar;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Response;

/** «Guías sin despachar» en Excel, con los mismos filtros de la pantalla. */
class GuiasSinDespacharExcelController extends Controller
{
    public function __invoke(Request $request, GuiasSinDespachar $servicio): Response
    {
        abort_unless(GuiasSinDespacharDropi::canAccess(), 403);
        $filas = GuiasSinDespacharDropi::filtrar($servicio->filas($hasta = (string) $request->query('hasta', '')),
            (string) $request->query('causa', ''), (string) $request->query('mes', ''), (string) $request->query('buscar', ''));

        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet()->setTitle('Sin despachar');
        $hoja->setCellValue('A1', 'Guías sin despachar · '.now()->format('d/m/Y g:i a').' · '.GuiasSinDespachar::nombreHasta($hasta));
        $hoja->fromArray(['Días', 'Desde', 'Guía', 'Orden', 'Transportadora', 'Productos', 'Qué pasó', 'Le toca a', 'Qué hacer', 'Detalle', 'Corte'], null, 'A3');
        foreach ($filas as $n => $f) {
            [$que, $quien, $hacer] = GuiasSinDespachar::CAUSAS[$f['causa']];
            $r = 4 + $n;
            $hoja->setCellValue("A{$r}", $f['dias']);
            // Como texto: Excel le quita el 0 a las guías, y un nombre que empiece por «=» no es una fórmula.
            foreach (['B' => $f['desde']->format('d/m/Y'), 'C' => $f['guia'], 'D' => $f['orden'], 'E' => $f['transportadora'], 'F' => $f['productos'],
                'G' => $que, 'H' => $quien, 'I' => $hacer, 'J' => $f['detalle'], 'K' => $f['corte']] as $col => $v) {
                $hoja->setCellValueExplicit("{$col}{$r}", $v, DataType::TYPE_STRING);
            }
        }
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $hoja->getStyle('A3:K3')->getFont()->setBold(true);
        foreach (['A' => 7, 'B' => 12, 'C' => 18, 'D' => 13, 'E' => 18, 'F' => 50, 'G' => 32, 'H' => 22, 'I' => 48, 'J' => 48, 'K' => 22] as $col => $ancho) {
            $hoja->getColumnDimension($col)->setWidth($ancho);
        }
        $hoja->freezePane('A4');
        $hoja->setAutoFilter('A3:K'.max(3, 3 + $filas->count()));

        return response()->streamDownload(fn () => (new Xlsx($libro))->save('php://output'), 'guias-sin-despachar-'.now()->format('Y-m-d').'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
