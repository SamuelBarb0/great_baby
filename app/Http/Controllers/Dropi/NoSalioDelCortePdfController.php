<?php

namespace App\Http\Controllers\Dropi;

use App\Http\Controllers\Controller;
use App\Modules\Dropi\Filament\Pages\EstacionEmpaque;
use App\Modules\Dropi\Support\NoSalioDelCorte;
use Barryvdh\DomPDF\Facade\Pdf;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Response;

/**
 * «Lo que no salió del corte» en PDF o Excel, para pasárselo a Aracely (1-dic-2026).
 * El corte 0 es «Todos los cortes — lo pendiente» y `?producto=` es el filtro de
 * la pantalla (17-dic-2026).
 */
class NoSalioDelCortePdfController extends Controller
{
    /** Lo mismo que se ve en la pantalla: el corte (o todos) y el producto escogido. */
    private function datos(int $corte, NoSalioDelCorte $servicio): array
    {
        abort_unless(EstacionEmpaque::canAccess(), 403);
        $ns = $servicio->delCorte($corte);
        abort_unless($ns['corte'] || $corte === NoSalioDelCorte::TODOS, 404);

        return NoSalioDelCorte::filtrar($ns, request()->string('producto')->toString() ?: null);
    }

    private function archivo(array $ns, string $extension): string
    {
        return $ns['corte']
            ? 'no-salio-'.$ns['corte']->fecha->format('Y-m-d').'-corte-'.$ns['corte']->numero.$extension
            : 'no-salio-pendiente-'.now('America/Bogota')->format('Y-m-d').$extension;
    }

    public function pdf(int $corte, NoSalioDelCorte $servicio): Response
    {
        $ns = $this->datos($corte, $servicio);

        return Pdf::loadView('dropi.pdf.no-salio-del-corte', ['ns' => $ns])
            ->setPaper('letter', 'landscape')
            ->stream($this->archivo($ns, '.pdf'));
    }

    public function excel(int $corte, NoSalioDelCorte $servicio): Response
    {
        $ns = $this->datos($corte, $servicio);
        $todos = $ns['corte'] === null;
        $titulo = 'Lo que no salió · '.($ns['corte']?->etiqueta() ?? 'Todos los cortes — lo pendiente')
            .($ns['producto'] !== null ? ' · Sólo: '.$ns['productos'][$ns['producto']] : '');

        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet()->setTitle('No salió');
        $hoja->fromArray([[$titulo], [],
            ['Guía', 'Orden', 'Transportadora', 'Cliente', 'Ciudad', 'Productos', 'Por qué no salió', 'Estado en Dropi', ...($todos ? ['Corte'] : [])]]);
        $hoja->fromArray($ns['filas']->map(fn ($f) => [$f['guia'] ?? '', $f['orden'], $f['transportadora'] ?? '', $f['cliente'], $f['ciudad'], $f['productos'], $f['motivo'] . (($f['dropi_dice'] ?? null) ? " — Dropi dice: «{$f['dropi_dice']}»" : ''), $f['estado_dropi'] ?? '', ...($todos ? [$f['corte'] ?? ''] : [])])->all(), null, 'A4');
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $hoja->getStyle('A3:I3')->getFont()->setBold(true);
        foreach (['A' => 16, 'B' => 12, 'C' => 18, 'D' => 28, 'E' => 18, 'F' => 55, 'G' => 34, 'H' => 18, 'I' => 24] as $col => $ancho) {
            $hoja->getColumnDimension($col)->setWidth($ancho);
        }
        // Las guías como texto: si no, Excel les quita el 0 de adelante.
        $hoja->getStyle('A4:B'.(3 + $ns['filas']->count()))->getNumberFormat()->setFormatCode('@');
        foreach ($ns['filas']->values() as $i => $f) {
            $hoja->setCellValueExplicit('A'.(4 + $i), (string) ($f['guia'] ?? ''), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        }

        return response()->streamDownload(fn () => (new Xlsx($libro))->save('php://output'),
            $this->archivo($ns, '.xlsx'),
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
