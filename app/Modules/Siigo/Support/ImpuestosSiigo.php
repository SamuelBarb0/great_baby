<?php

namespace App\Modules\Siigo\Support;

use App\Modules\Siigo\Models\SiigoCatalogo;
use Illuminate\Support\Collection;

/**
 * Empareja un impuesto del ERP con el de SIIGO por TIPO y tarifa.
 *
 * Mirar sólo el porcentaje juntaba impuestos distintos: en la cuenta real el
 * IVA del 5 % quedó apuntando a «ReteICA 5» y la retención del 2,5 % a
 * «ReteICA 2,5» (17-dic-2026), y la sincronización de cada madrugada lo volvía
 * a dañar.
 */
class ImpuestosSiigo
{
    private const TIPOS = [
        'iva' => 'iva',
        'retencion_fuente' => 'retefuente',
        'retencion_ica' => 'reteica',
        'retencion_iva' => 'reteiva',
        'impoconsumo' => 'impoconsumo',
    ];

    /** @return Collection<int,array{id:int,tipo:string,tarifa:?float}> */
    public static function catalogo(): Collection
    {
        return SiigoCatalogo::where('tipo', 'taxes')->get(['codigo', 'payload'])->map(function ($c) {
            $tarifa = $c->payload['percentage'] ?? $c->payload['rate'] ?? null;

            return [
                'id' => (int) $c->codigo,
                'tipo' => mb_strtolower(trim((string) ($c->payload['type'] ?? ''))),
                'tarifa' => $tarifa === null ? null : (float) $tarifa,
            ];
        });
    }

    /**
     * Id de SIIGO que le corresponde a un impuesto del ERP.
     *
     * Si el que ya tiene es del tipo correcto se respeta (pudo elegirlo una
     * persona); si es de otro tipo, o ya no existe allá, se quita: mandar otro
     * impuesto es peor que frenar con el motivo.
     */
    public static function idPara(string $tipo, float $tarifa, ?int $actual = null, ?Collection $catalogo = null): ?int
    {
        $catalogo ??= self::catalogo();
        $tipoSiigo = self::TIPOS[$tipo] ?? null;
        if ($tipoSiigo === null || $catalogo->isEmpty()) {
            return $actual;
        }

        // El ERP guarda el ICA en porcentaje (0,6) y SIIGO por mil (6).
        $buscada = $tipo === 'retencion_ica' ? $tarifa * 10 : $tarifa;
        $delTipo = $catalogo->where('tipo', $tipoSiigo);
        $exactos = $delTipo->filter(fn ($t) => $t['tarifa'] !== null && abs($t['tarifa'] - $buscada) < 0.001);

        if ($actual && ($exactos->isEmpty() ? $delTipo : $exactos)->contains('id', $actual)) {
            return $actual;
        }

        return $exactos->first()['id'] ?? null;
    }
}
