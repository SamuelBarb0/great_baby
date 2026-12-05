<?php

namespace App\Modules\Dropi\Services;

use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Lee el Excel de inventario del cliente para cargarlo a Dropi:
 * PRODUCTO («REF NOMBRE» en una celda), CANT y VARIACIONES («8 ROJO- 9 AZUL»
 * o «NO HAY VARIABLE»). Busca el encabezado en las primeras filas, así que
 * aguanta títulos arriba y columnas extra (COSTO, PRECIO DROPI…).
 */
class LeerExcelProductosDropi
{
    /**
     * @return array<int, array{fila:int, ref:string, nombre:string, cantidad:float, variaciones:?string}>
     */
    public function leer(string $ruta): array
    {
        $filas = IOFactory::load($ruta)->getActiveSheet()->toArray(null, true, false, false);

        // La plantilla del ERP (4-dic-2026) se reconoce por REFERENCIA + NOMBRE.
        [$encPlantilla, $colsPlantilla] = $this->encabezadoPlantilla($filas);
        if ($encPlantilla !== null) {
            return $this->leerPlantilla($filas, $encPlantilla, $colsPlantilla);
        }

        [$encabezado, $cols] = $this->encabezado($filas);
        if ($encabezado === null) {
            throw new \InvalidArgumentException('No encontré el encabezado: el Excel necesita las columnas PRODUCTO y CANT (y opcionalmente VARIACIONES).');
        }

        $out = [];
        foreach ($filas as $i => $fila) {
            if ($i <= $encabezado) {
                continue;
            }
            $producto = trim((string) ($fila[$cols['producto']] ?? ''));
            $cantidad = $fila[$cols['cantidad']] ?? null;
            if ($producto === '' || ! is_numeric($cantidad)) {
                continue;
            }
            [$ref, $nombre] = preg_match('/^(\S+)\s+(.*)$/u', $producto, $m) ? [$m[1], trim($m[2])] : [$producto, ''];
            $out[] = [
                'fila' => $i + 1,
                'ref' => $ref,
                'nombre' => $nombre,
                'cantidad' => (float) $cantidad,
                'variaciones' => isset($cols['variaciones']) ? (trim((string) ($fila[$cols['variaciones']] ?? '')) ?: null) : null,
                // Costo unitario (columna COSTO, no «COSTO TOTAL»): valoriza el
                // ingreso al inventario del ERP. Vacío o ilegible = sin costo.
                'costo' => isset($cols['costo']) ? self::costo($fila[$cols['costo']] ?? null) : null,
            ];
        }

        if (! $out) {
            throw new \InvalidArgumentException('El Excel no trae filas con producto y cantidad debajo del encabezado.');
        }

        return $out;
    }

    /**
     * Columnas de la plantilla «crear y cargar productos en Dropi» (4-dic-2026),
     * al estilo de la carga masiva de Dropi: una fila por producto, o una por
     * variación (color o talla) con la misma REFERENCIA. Las obligatorias son
     * REFERENCIA, NOMBRE y CANT; lo demás, si falta, lo pide la vista previa o
     * lo toma de los datos de la carga.
     */
    public const PLANTILLA = [
        'REFERENCIA', 'NOMBRE', 'DESCRIPCION', 'VARIACION', 'CANT',
        'PRECIO PROVEEDOR', 'PRECIO SUGERIDO', 'COSTO',
        'PESO KG', 'LARGO CM', 'ANCHO CM', 'ALTO CM', 'CATEGORIA', 'RACK',
    ];

    /** Encabezado de la plantilla => clave interna. */
    private const CLAVES_PLANTILLA = [
        'REFERENCIA' => 'ref', 'NOMBRE' => 'nombre', 'DESCRIPCION' => 'descripcion', 'VARIACION' => 'variacion',
        'CANT' => 'cantidad', 'CANTIDAD' => 'cantidad', 'PRECIO PROVEEDOR' => 'precio', 'PRECIO SUGERIDO' => 'sugerido',
        'COSTO' => 'costo', 'PESO KG' => 'peso', 'PESO' => 'peso', 'LARGO CM' => 'largo', 'LARGO' => 'largo',
        'ANCHO CM' => 'ancho', 'ANCHO' => 'ancho', 'ALTO CM' => 'alto', 'ALTO' => 'alto', 'CATEGORIA' => 'categoria',
        'RACK' => 'rack', 'UBICACION' => 'rack',
    ];

    /** @return array{0: ?int, 1: array<string, int>} */
    private function encabezadoPlantilla(array $filas): array
    {
        foreach (array_slice($filas, 0, 15, true) as $i => $fila) {
            $cols = [];
            foreach ($fila as $c => $valor) {
                $t = self::sinTildes(mb_strtoupper(trim((string) $valor)));
                $t = trim(preg_replace('/\s+/', ' ', str_replace(['(', ')'], ' ', $t)));
                if (isset(self::CLAVES_PLANTILLA[$t]) && ! isset($cols[self::CLAVES_PLANTILLA[$t]])) {
                    $cols[self::CLAVES_PLANTILLA[$t]] = $c;
                }
            }
            if (isset($cols['ref'], $cols['nombre'], $cols['cantidad'])) {
                return [$i, $cols];
            }
        }

        return [null, []];
    }

    /**
     * Las filas de la plantilla, juntadas por REFERENCIA: la cantidad es la suma y
     * las variaciones se escriben como en el Excel de inventario («8 ROJO- 9
     * AZUL»), así el cruce con Dropi y la vista previa son los mismos. Lo propio
     * de la plantilla (precios, medidas, categoría) va en `datos`.
     *
     * @return array<int, array>
     */
    private function leerPlantilla(array $filas, int $encabezado, array $cols): array
    {
        $celda = fn (array $fila, string $k) => isset($cols[$k]) ? trim((string) ($fila[$cols[$k]] ?? '')) : '';
        $numero = fn (array $fila, string $k) => isset($cols[$k]) ? self::costo($fila[$cols[$k]] ?? null) : null;

        $grupos = [];
        foreach ($filas as $i => $fila) {
            if ($i <= $encabezado) {
                continue;
            }
            $ref = $celda($fila, 'ref');
            $cantidad = $fila[$cols['cantidad']] ?? null;
            if ($ref === '' || ! is_numeric($cantidad)) {
                continue;
            }
            $clave = mb_strtoupper($ref);
            $g = $grupos[$clave] ?? [
                'fila' => $i + 1, 'ref' => $ref, 'nombre' => '', 'cantidad' => 0.0, 'partes' => [], 'costo' => null,
                'datos' => ['descripcion' => '', 'precio' => null, 'sugerido' => null, 'peso' => null, 'largo' => null, 'ancho' => null, 'alto' => null, 'categoria' => null],
            ];
            // De cada dato vale el primero que venga lleno: en un producto con
            //   colores basta escribirlo en su primera fila.
            $g['nombre'] = $g['nombre'] !== '' ? $g['nombre'] : $celda($fila, 'nombre');
            $g['costo'] ??= $numero($fila, 'costo');
            $g['datos']['descripcion'] = $g['datos']['descripcion'] !== '' ? $g['datos']['descripcion'] : $celda($fila, 'descripcion');
            foreach (['precio', 'sugerido', 'peso', 'largo', 'ancho', 'alto'] as $k) {
                $g['datos'][$k] ??= $numero($fila, $k);
            }
            $g['datos']['categoria'] ??= ($celda($fila, 'categoria') ?: null);
            $g['cantidad'] += (float) $cantidad;
            // RACK (5-dic-2026): dónde queda guardado en la bodega. Va por fila,
            //   porque cada color puede estar en un rack distinto; lo que no
            //   trae rack entra a la bodega, como antes.
            if (($rack = self::codigoRack($celda($fila, 'rack'))) !== '') {
                $g['racks'][$rack] = ($g['racks'][$rack] ?? 0) + (float) $cantidad;
            }
            if (($variacion = $celda($fila, 'variacion')) !== '') {
                $g['partes'][] = ((float) $cantidad == (int) $cantidad ? (int) $cantidad : (float) $cantidad) . ' ' . mb_strtoupper($variacion);
            }
            $grupos[$clave] = $g;
        }

        if (! $grupos) {
            throw new \InvalidArgumentException('La plantilla no trae filas con REFERENCIA y CANT debajo del encabezado.');
        }

        return array_values(array_map(fn ($g) => [
            'fila' => $g['fila'],
            'ref' => $g['ref'],
            'nombre' => $g['nombre'],
            'cantidad' => $g['cantidad'],
            'variaciones' => $g['partes'] ? implode('- ', $g['partes']) : null,
            'costo' => $g['costo'],
            'datos' => $g['datos'],
            'racks' => $g['racks'] ?? [],
        ], $grupos));
    }

    /** «r12 - s1 - n1» → «R12-S1-N1»: así se escribe el código en el ERP. */
    public static function codigoRack(string $s): string
    {
        return preg_replace('/\s*-\s*/', '-', preg_replace('/\s+/', ' ', mb_strtoupper(trim($s))));
    }

    /**
     * Las posiciones de rack del ERP (las ubicaciones activas que cuelgan de una
     * bodega), agrupadas por código como lo deja codigoRack().
     *
     * @return \Illuminate\Support\Collection<string, \Illuminate\Support\Collection<int, \App\Modules\Dropi\Models\InventarioUbicacion>>
     */
    public static function posicionesErp(): \Illuminate\Support\Collection
    {
        return \App\Modules\Dropi\Models\InventarioUbicacion::query()
            ->whereNotNull('bodega_id')
            ->where(fn ($q) => $q->where('activa', true)->orWhereNull('activa'))
            ->orderBy('codigo')
            ->get(['id', 'codigo', 'bodega_id'])
            ->groupBy(fn ($u) => self::codigoRack((string) $u->codigo));
    }

    private static function sinTildes(string $s): string
    {
        return strtr($s, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N']);
    }

    private static function costo(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return $v > 0 ? round((float) $v, 4) : null;
        }

        return $v === null ? null : \App\Modules\Inventario\Actions\RegistrarCargaInventario::parsearCosto((string) $v);
    }

    /** @return array{0: ?int, 1: array<string, int>} */
    private function encabezado(array $filas): array
    {
        foreach (array_slice($filas, 0, 15, true) as $i => $fila) {
            $cols = [];
            foreach ($fila as $c => $valor) {
                $t = mb_strtoupper(trim((string) $valor));
                if ($t === 'PRODUCTO' || str_starts_with($t, 'PRODUCTO ')) {
                    $cols['producto'] = $c;
                } elseif (in_array($t, ['CANT', 'CANTIDAD', 'STOCK', 'EXISTENCIA'], true)) {
                    $cols['cantidad'] = $c;
                } elseif (str_starts_with($t, 'VARIACION')) {
                    $cols['variaciones'] = $c;
                } elseif (! isset($cols['costo']) && \App\Modules\Inventario\Actions\RegistrarCargaInventario::esEncabezadoCosto($t)) {
                    $cols['costo'] = $c;
                }
            }
            if (isset($cols['producto'], $cols['cantidad'])) {
                return [$i, $cols];
            }
        }

        return [null, []];
    }
}
