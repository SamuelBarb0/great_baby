<?php

namespace App\Modules\Dropi\Filament\Support;

use App\Modules\Dropi\Filament\Pages\CuentasPorPagarDropi;
use App\Modules\Dropi\Filament\Pages\GastosDropi;
use App\Modules\Dropi\Services\PorPagarDropi;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * «Informe por pagar»: facturas y gastos que debe Dropi, en Excel. Una hoja
 * agrupada por tercero con sus edades y otra documento por documento. Sale
 * desde «Gastos» y desde «Cuentas por pagar».
 */
final class InformePorPagar
{
    private const PESOS = '$ #,##0.00';

    public static function accion(): Action
    {
        return Action::make('informePorPagar')->label('Informe por pagar')->icon('heroicon-o-document-arrow-down')->color('gray')
            // Junta las dos pantallas: lo baja quien puede ver ambas.
            ->visible(fn () => GastosDropi::canAccess() && CuentasPorPagarDropi::canAccess())
            ->modalHeading('Informe de cuentas por pagar')
            ->modalDescription('Las facturas de compra y los gastos aprobados que Dropi no ha pagado, agrupados por tercero y por edades, y uno por uno.')
            ->modalSubmitActionLabel('Bajar Excel')
            ->schema([
                Select::make('tercero')->label('A quién se le debe')->searchable()->placeholder('Todos')
                    ->options(fn () => app(PorPagarDropi::class)->terceros()),
                Grid::make(2)->schema([
                    DatePicker::make('desde')->label('Desde (opcional)'),
                    DatePicker::make('hasta')->label('Hasta (opcional)'),
                ]),
            ])
            ->action(function (array $data) {
                $filas = app(PorPagarDropi::class)->documentos($data['tercero'] ?? null, $data['desde'] ?? null, $data['hasta'] ?? null);
                if ($filas->isEmpty()) {
                    Notification::make()->title('No se debe nada con ese filtro')->warning()->send();

                    return null;
                }
                $libro = self::libro($filas, $data['desde'] ?? null, $data['hasta'] ?? null);

                return response()->streamDownload(fn () => (new Xlsx($libro))->save('php://output'),
                    'por-pagar-dropi-'.now('America/Bogota')->format('Y-m-d').'.xlsx',
                    ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
            });
    }

    public static function libro(Collection $filas, ?string $desde = null, ?string $hasta = null): Spreadsheet
    {
        $titulo = 'Cuentas por pagar · Dropi · '.now('America/Bogota')->format('d/m/Y g:i a');
        $rango = collect(['desde' => $desde, 'hasta' => $hasta])->filter()
            ->map(fn ($f, $palabra) => $palabra.' '.Carbon::parse($f)->format('d/m/Y'))->implode(' ');
        $nota = ($rango !== '' ? "Documentos {$rango}. " : '').'Incluye facturas de compra y gastos aprobados sin pagar. Los gastos no tienen plazo: vencen el mismo día.';

        $libro = new Spreadsheet;
        self::resumen($libro->getActiveSheet()->setTitle('Por tercero'), $filas, $titulo, $nota);
        self::detalle($libro->createSheet()->setTitle('Uno por uno'), $filas, $titulo, $nota);
        $libro->setActiveSheetIndex(0);

        return $libro;
    }

    private static function resumen(Worksheet $hoja, Collection $filas, string $titulo, string $nota): void
    {
        self::encabezar($hoja, ['Tercero', 'Documento', 'Facturas', 'Gastos', 'Total que se debe', ...PorPagarDropi::EDADES], $titulo, $nota,
            [38, 18, 18, 18, 20, 18, 18, 18, 18, 18]);
        $r = 4;
        foreach ($filas->groupBy('clave') as $docs) {
            $hoja->setCellValueExplicit("A{$r}", $docs[0]['tercero'], DataType::TYPE_STRING);
            $hoja->setCellValueExplicit("B{$r}", $docs[0]['documento'], DataType::TYPE_STRING);
            $hoja->setCellValue("C{$r}", round($docs->where('tipo', '!=', 'Gasto')->sum('saldo'), 2));
            $hoja->setCellValue("D{$r}", round($docs->where('tipo', 'Gasto')->sum('saldo'), 2));
            $hoja->setCellValue("E{$r}", "=C{$r}+D{$r}");
            foreach (PorPagarDropi::EDADES as $n => $edad) {
                $hoja->setCellValue(chr(ord('F') + $n).$r, round($docs->where('edad', $edad)->sum('saldo'), 2));
            }
            $r++;
        }
        self::totalizar($hoja, $r, range('C', 'J'), 'J');
    }

    private static function detalle(Worksheet $hoja, Collection $filas, string $titulo, string $nota): void
    {
        self::encabezar($hoja, ['Tercero', 'Documento', 'Tipo', 'Número', 'Factura o recibo', 'Concepto', 'A quién se le compró', 'Cuenta del gasto',
            'Fecha', 'Vence', 'Días vencido', 'Edad', 'Valor', 'Abonado', 'Saldo'], $titulo, $nota,
            [30, 16, 18, 18, 24, 36, 30, 16, 12, 12, 13, 16, 18, 18, 18]);
        $r = 4;
        foreach ($filas as $f) {
            // Como texto: Excel le quita los ceros a un documento, y un concepto que empiece por «=» no es una fórmula.
            foreach (['tercero', 'documento', 'tipo', 'numero', 'factura', 'concepto', 'vendio', 'cuenta'] as $n => $campo) {
                $hoja->setCellValueExplicit(chr(ord('A') + $n).$r, $f[$campo], DataType::TYPE_STRING);
            }
            foreach (['I' => 'fecha', 'J' => 'vence'] as $col => $campo) {
                if ($f[$campo] !== '') {
                    $hoja->setCellValue("{$col}{$r}", Date::stringToExcel($f[$campo]));
                }
            }
            $hoja->setCellValue("K{$r}", max(0, $f['dias']));
            $hoja->setCellValueExplicit("L{$r}", $f['edad'], DataType::TYPE_STRING);
            $hoja->setCellValue("M{$r}", $f['valor']);
            $hoja->setCellValue("N{$r}", $f['abonado']);
            $hoja->setCellValue("O{$r}", "=M{$r}-N{$r}");
            $r++;
        }
        $hoja->getStyle("I4:J{$r}")->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        $hoja->setAutoFilter('A3:O'.($r - 1));
        self::totalizar($hoja, $r, ['M', 'N', 'O'], 'O');
    }

    private static function encabezar(Worksheet $hoja, array $columnas, string $titulo, string $nota, array $anchos): void
    {
        $hoja->setCellValue('A1', $titulo)->setCellValue('A2', $nota);
        $hoja->fromArray($columnas, null, 'A3');
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $hoja->getStyle('A2')->getFont()->setItalic(true);
        $hoja->getStyle('A3:'.chr(ord('A') + count($columnas) - 1).'3')->getFont()->setBold(true);
        foreach ($anchos as $n => $ancho) {
            $hoja->getColumnDimension(chr(ord('A') + $n))->setWidth($ancho);
        }
        $hoja->freezePane('A4');
    }

    private static function totalizar(Worksheet $hoja, int $fila, array $columnas, string $ultima): void
    {
        $hoja->setCellValue("A{$fila}", 'Total');
        foreach ($columnas as $c) {
            $hoja->setCellValue("{$c}{$fila}", "=SUM({$c}4:{$c}".($fila - 1).')');
            $hoja->getStyle("{$c}4:{$c}{$fila}")->getNumberFormat()->setFormatCode(self::PESOS);
        }
        $hoja->getStyle("A{$fila}:{$ultima}{$fila}")->getFont()->setBold(true);
    }
}
