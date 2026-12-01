<?php

namespace App\Http\Controllers\Dropi;

use App\Http\Controllers\Controller;
use App\Modules\Dropi\Filament\Pages\EstacionEmpaque;
use App\Modules\Dropi\Support\NoSalioDelCorte;
use Barryvdh\DomPDF\Facade\Pdf;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Response;

/** «Lo que no salió del corte» en PDF o Excel, para pasárselo a Aracely (1-dic-2026). */
class NoSalioDelCortePdfController extends Controller
{
    public function pdf(int $corte, NoSalioDelCorte $servicio): Response
    {
        abort_unless(EstacionEmpaque::canAccess(), 403);
        $ns = $servicio->delCorte($corte);
        abort_unless($ns['corte'], 404);

        return Pdf::loadView('dropi.pdf.no-salio-del-corte', ['ns' => $ns])
            ->setPaper('letter', 'landscape')
            ->stream('no-salio-'.$ns['corte']->fecha->format('Y-m-d').'-corte-'.$ns['corte']->numero.'.pdf');
    }

    public function excel(int $corte, NoSalioDelCorte $servicio): Response
    {
        abort_unless(EstacionEmpaque::canAccess(), 403);
        $ns = $servicio->delCorte($corte);
        abort_unless($ns['corte'], 404);

        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet()->setTitle('No salió');
        $hoja->fromArray([['Lo que no salió · '.$ns['corte']->etiqueta()], [],
            ['Guía', 'Orden', 'Transportadora', 'Cliente', 'Ciudad', 'Productos', 'Por qué no salió', 'Estado en Dropi']]);
        $hoja->fromArray($ns['filas']->map(fn ($f) => [$f['guia'] ?? '', $f['orden'], $f['transportadora'] ?? '', $f['cliente'], $f['ciudad'], $f['productos'], $f['motivo'] . (($f['dropi_dice'] ?? null) ? " — Dropi dice: «{$f['dropi_dice']}»" : ''), $f['estado_dropi'] ?? ''])->all(), null, 'A4');
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $hoja->getStyle('A3:G3')->getFont()->setBold(true);
        foreach (['A' => 16, 'B' => 12, 'C' => 28, 'D' => 16, 'E' => 55, 'F' => 30, 'G' => 18] as $col => $ancho) {
            $hoja->getColumnDimension($col)->setWidth($ancho);
        }
        // Las guías como texto: si no, Excel les quita el 0 de adelante.
        $hoja->getStyle('A4:B'.(3 + $ns['filas']->count()))->getNumberFormat()->setFormatCode('@');
        foreach ($ns['filas']->values() as $i => $f) {
            $hoja->setCellValueExplicit('A'.(4 + $i), (string) ($f['guia'] ?? ''), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        }

        return response()->streamDownload(fn () => (new Xlsx($libro))->save('php://output'),
            'no-salio-'.$ns['corte']->fecha->format('Y-m-d').'-corte-'.$ns['corte']->numero.'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
