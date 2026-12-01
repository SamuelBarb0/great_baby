<?php

namespace App\Modules\Contabilidad\Services;

use App\Models\User;
use App\Modules\Contabilidad\Actions\AsientosManuales;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Contabilidad\Models\AsientoManual;
use App\Modules\Contabilidad\Models\PlanCuenta;
use App\Support\PasoNoPermitido;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Saldos iniciales desde Excel (Lahida, reunión del 30-nov-2026: «poner todo
 * en cero… y subir los saldos iniciales», para el miércoles 2-dic).
 *
 * El Excel trae una fila por saldo —cuenta, tercero, débito o crédito y un
 * detalle— y sale UN asiento manual de apertura por la vía de siempre
 * (AsientosManuales::crear): queda en el libro al confirmarlo, se puede anular
 * con su motivo y, al aprobarlo, viaja a SIIGO. Sin el tope de 50 líneas de la
 * pantalla manual, porque una apertura trae un renglón por proveedor y cliente.
 *
 * Antes de crear nada, `leer()` dice qué está mal (lo que impide crear) y qué
 * conviene revisar (lo que se crea igual).
 */
class SaldosIniciales
{
    /** Así empieza la glosa: es lo que marca el asiento como apertura. */
    public const GLOSA = 'Saldos iniciales';

    private const MAX_FILAS = 3000;

    /**
     * @return array{lineas: list<array{fila:int, cuenta_puc:string, cuenta_nombre:?string, tercero_documento:?string, tercero_nombre:?string, debe:float, haber:float, descripcion:string}>,
     *     errores: list<string>, avisos: list<string>, total_debe: float, total_haber: float, diferencia: float}
     */
    public function leer(string $ruta, LineaNegocio $linea = LineaNegocio::Dropi): array
    {
        $out = ['lineas' => [], 'errores' => [], 'avisos' => [], 'total_debe' => 0.0, 'total_haber' => 0.0, 'diferencia' => 0.0];

        try {
            $filas = IOFactory::load($ruta)->getActiveSheet()->toArray(null, true, false, false);
        } catch (\Throwable $e) {
            $out['errores'][] = 'No pude abrir el archivo: '.$e->getMessage();

            return $out;
        }

        [$enc, $cols] = self::encabezado($filas);
        if ($enc === null) {
            $out['errores'][] = 'No encontré el encabezado: el Excel necesita las columnas CUENTA, DEBITO y CREDITO (y opcionalmente TERCERO y DETALLE). Descargue la plantilla.';

            return $out;
        }

        $cuentas = PlanCuenta::query()->get(['codigo', 'nombre', 'permite_movimiento', 'activa'])->keyBy('codigo');

        foreach ($filas as $i => $f) {
            if ($i <= $enc) {
                continue;
            }
            $n = $i + 1;
            $cuenta = self::texto($f[$cols['cuenta']] ?? null);
            $tercero = isset($cols['tercero']) ? self::texto($f[$cols['tercero']] ?? null) : '';
            $detalle = isset($cols['detalle']) ? self::texto($f[$cols['detalle']] ?? null) : '';
            $debeCrudo = $f[$cols['debe']] ?? null;
            $haberCrudo = $f[$cols['haber']] ?? null;

            if ($cuenta === '' && self::vacio($debeCrudo) && self::vacio($haberCrudo) && $tercero === '') {
                continue;
            }
            if (count($out['lineas']) >= self::MAX_FILAS) {
                $out['errores'][] = 'El archivo trae más de '.self::MAX_FILAS.' filas: pártalo en varios.';
                break;
            }

            $debe = self::valor($debeCrudo);
            $haber = self::valor($haberCrudo);
            $problemas = [];
            if ($cuenta === '') {
                $problemas[] = 'falta la cuenta';
            } elseif (! $cuentas->has($cuenta)) {
                $problemas[] = "la cuenta {$cuenta} no existe en el plan de cuentas";
            } elseif (! $cuentas[$cuenta]->permite_movimiento) {
                $problemas[] = "la cuenta {$cuenta} es de grupo (no admite movimiento): use la auxiliar que cuelga de ella";
            } elseif (! $cuentas[$cuenta]->activa) {
                $problemas[] = "la cuenta {$cuenta} está inactiva";
            }
            if ($debe === null || $haber === null) {
                $problemas[] = 'el débito o el crédito no es un número';
            } elseif ($debe < 0 || $haber < 0) {
                $problemas[] = 'el débito y el crédito van en positivo (cada uno en su columna)';
            } elseif ($debe > 0 && $haber > 0) {
                $problemas[] = 'tiene débito y crédito a la vez: va en una sola columna';
            } elseif ($debe == 0 && $haber == 0) {
                $problemas[] = 'no tiene valor';
            }
            if ($problemas) {
                $out['errores'][] = "Fila {$n}: ".implode('; ', $problemas).'.';

                continue;
            }

            $terceroNombre = null;
            if ($tercero !== '') {
                $id = AsientosManuales::contactoPorDocumento($tercero);
                $terceroNombre = $id ? \App\Models\Contacto::whereKey($id)->value('nombre_completo') : null;
                if (! $id) {
                    $out['avisos'][] = "Fila {$n}: el tercero {$tercero} no está creado; el saldo entra sin tercero en el libro (créelo antes si quiere verlo por tercero).";
                }
            }
            if (str_starts_with($cuenta, '1435')) {
                $out['avisos'][] = "Fila {$n}: la cuenta {$cuenta} es inventario. El inventario de Dropi ya está cargado y valorizado: revise que no lo esté sumando dos veces.";
            }

            $out['lineas'][] = [
                'fila' => $n,
                'cuenta_puc' => $cuenta,
                'cuenta_nombre' => $cuentas[$cuenta]->nombre ?? null,
                'tercero_documento' => $tercero !== '' ? mb_substr($tercero, 0, 30) : null,
                'tercero_nombre' => $terceroNombre,
                'debe' => round((float) $debe, 2),
                'haber' => round((float) $haber, 2),
                'descripcion' => mb_substr($detalle !== '' ? $detalle : 'Saldo inicial · '.($cuentas[$cuenta]->nombre ?? $cuenta), 0, 300),
            ];
            $out['total_debe'] += round((float) $debe, 2);
            $out['total_haber'] += round((float) $haber, 2);
        }

        $out['total_debe'] = round($out['total_debe'], 2);
        $out['total_haber'] = round($out['total_haber'], 2);
        $out['diferencia'] = round($out['total_debe'] - $out['total_haber'], 2);

        if (! $out['lineas'] && ! $out['errores']) {
            $out['errores'][] = 'El archivo no trae saldos debajo del encabezado.';
        }
        if (abs($out['diferencia']) >= 0.01) {
            $out['errores'][] = 'No cuadra: débitos $'.number_format($out['total_debe'], 2, ',', '.')
                .' y créditos $'.number_format($out['total_haber'], 2, ',', '.')
                .' (diferencia $'.number_format(abs($out['diferencia']), 2, ',', '.').').';
        }
        if ($previo = self::aperturaVigente($linea)) {
            $out['errores'][] = "Ya hay un asiento de saldos iniciales de {$linea->label()}: el #{$previo->id} del {$previo->fecha->format('d/m/Y')}. Anúlelo primero si lo quiere reemplazar.";
        }

        return $out;
    }

    /** El asiento de apertura de esa línea que sigue vivo (no anulado), si hay. */
    public static function aperturaVigente(LineaNegocio $linea): ?AsientoManual
    {
        return AsientoManual::query()
            ->where('linea_negocio', $linea->value)
            ->where('glosa', 'like', self::GLOSA.'%')
            ->whereNull('anulado_at')
            ->latest('id')
            ->first();
    }

    /**
     * Crea el asiento de apertura con lo que `leer()` dejó. Vuelve a revisar
     * que no haya otro, por si alguien lo creó mientras se revisaba.
     *
     * @param  list<array>  $lineas
     */
    public function crear(array $lineas, string $fecha, User $quien, LineaNegocio $linea = LineaNegocio::Dropi, ?string $archivo = null): AsientoManual
    {
        if ($previo = self::aperturaVigente($linea)) {
            throw new PasoNoPermitido("Ya hay un asiento de saldos iniciales de {$linea->label()} (#{$previo->id}). Anúlelo primero si lo quiere reemplazar.");
        }
        if (count($lineas) < 2) {
            throw new PasoNoPermitido('Un asiento necesita al menos dos líneas.');
        }

        $glosa = self::GLOSA.' de '.$linea->label().' al '.\Illuminate\Support\Carbon::parse($fecha)->format('d/m/Y')
            .($archivo ? " · archivo {$archivo}" : '');

        return AsientosManuales::crear([
            'fecha' => $fecha,
            'glosa' => mb_substr($glosa, 0, 500),
            'lineas' => array_map(fn ($l) => [
                'cuenta_puc' => $l['cuenta_puc'],
                'tercero_documento' => $l['tercero_documento'],
                'debe' => $l['debe'],
                'haber' => $l['haber'],
                'descripcion' => $l['descripcion'],
            ], $lineas),
        ], $quien, $linea);
    }

    /** La plantilla con el encabezado y dos filas de ejemplo. */
    public static function escribirPlantilla(string $destino): void
    {
        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet()->setTitle('Saldos iniciales');
        $hoja->fromArray([
            ['CUENTA', 'TERCERO', 'DEBITO', 'CREDITO', 'DETALLE'],
            ['11100501', '', 1500000, '', 'Saldo de la billetera de Dropi al corte'],
            ['22050501', '900123456', '', 1500000, 'Factura 123 pendiente con el proveedor'],
        ]);
        $hoja->getStyle('A1:E1')->getFont()->setBold(true);
        $hoja->getStyle('C:D')->getNumberFormat()->setFormatCode('#,##0.00');
        foreach (['A' => 14, 'B' => 16, 'C' => 16, 'D' => 16, 'E' => 50] as $col => $ancho) {
            $hoja->getColumnDimension($col)->setWidth($ancho);
        }
        $hoja->getComment('A1')->getText()->createTextRun('Código de la cuenta AUXILIAR del PUC (la que admite movimiento), p. ej. 11100501.');
        $hoja->getComment('B1')->getText()->createTextRun('NIT o cédula del tercero, con o sin dígito de verificación. Vacío si la cuenta no lleva tercero.');
        $hoja->getComment('C1')->getText()->createTextRun('Débito O crédito en cada fila, nunca los dos. Todo el archivo tiene que cuadrar.');
        (new Xlsx($libro))->save($destino);
    }

    /** @return array{0: ?int, 1: array<string, int>} */
    private static function encabezado(array $filas): array
    {
        foreach (array_slice($filas, 0, 15, true) as $i => $fila) {
            $cols = [];
            foreach ($fila as $c => $valor) {
                $t = self::normal((string) $valor);
                if (in_array($t, ['CUENTA', 'CODIGO', 'CODIGO CUENTA', 'CUENTA PUC', 'PUC'], true)) {
                    $cols['cuenta'] ??= $c;
                } elseif (in_array($t, ['TERCERO', 'NIT', 'NIT TERCERO', 'DOCUMENTO', 'CEDULA', 'IDENTIFICACION'], true)) {
                    $cols['tercero'] ??= $c;
                } elseif (in_array($t, ['DEBITO', 'DEBE', 'DEBITOS'], true)) {
                    $cols['debe'] ??= $c;
                } elseif (in_array($t, ['CREDITO', 'HABER', 'CREDITOS'], true)) {
                    $cols['haber'] ??= $c;
                } elseif (in_array($t, ['DETALLE', 'DESCRIPCION', 'CONCEPTO', 'OBSERVACION'], true)) {
                    $cols['detalle'] ??= $c;
                }
            }
            if (isset($cols['cuenta'], $cols['debe'], $cols['haber'])) {
                return [$i, $cols];
            }
        }

        return [null, []];
    }

    private static function normal(string $s): string
    {
        $s = mb_strtoupper(trim($s));

        return strtr($s, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']);
    }

    /** Texto de una celda; un número entero (11100501.0) sin decimales. */
    private static function texto(mixed $v): string
    {
        if (is_float($v) && floor($v) === $v) {
            return number_format($v, 0, '', '');
        }

        return trim((string) $v);
    }

    private static function vacio(mixed $v): bool
    {
        return $v === null || trim((string) $v) === '';
    }

    /**
     * Un valor de dinero como lo escribe la gente: 1500000, «1.500.000»,
     * «$ 1.500.000,50» o «1,500,000.50». Vacío = 0; ilegible = null.
     */
    public static function valor(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        $s = str_replace(['$', ' ', "\u{00A0}"], '', trim((string) $v));
        if ($s === '') {
            return 0.0;
        }
        $coma = strrpos($s, ',');
        $punto = strrpos($s, '.');
        if ($coma !== false && $punto !== false) {
            $s = $coma > $punto
                ? str_replace(',', '.', str_replace('.', '', $s))
                : str_replace(',', '', $s);
        } elseif ($coma !== false) {
            $s = preg_match('/^-?\d{1,3}(,\d{3})+$/', $s) ? str_replace(',', '', $s) : str_replace(',', '.', $s);
        } elseif ($punto !== false && preg_match('/^-?\d{1,3}(\.\d{3})+$/', $s)) {
            $s = str_replace('.', '', $s);
        }

        return is_numeric($s) ? (float) $s : null;
    }
}
