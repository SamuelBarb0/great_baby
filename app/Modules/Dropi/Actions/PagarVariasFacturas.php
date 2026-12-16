<?php

namespace App\Modules\Dropi\Actions;

use App\Models\User;
use App\Modules\Cartera\Enums\ClasificacionDiferencia;
use App\Modules\Cartera\Enums\EstadoFactura;
use App\Modules\Cartera\Models\FacturaVenta;
use App\Modules\Cartera\Models\PagoVenta;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Dropi\Models\VentaDirecta;
use App\Support\PasoNoPermitido;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Un solo pago del cliente para varias facturas de venta directa, con un
 * descuento sobre el total (bodega, 14 y 16-dic-2026).
 *
 * Las facturas quedan saldadas: lo que entra es lo que deben menos el
 * descuento. Cada una guarda su parte del pago y del descuento —así el saldo,
 * el asiento y el recibo siguen siendo por factura— y `lote` dice cuáles se
 * pagaron juntas. El descuento se reparte según lo que debe cada una.
 */
final class PagarVariasFacturas
{
    /** Las facturas de venta directa que se deben. */
    public static function porPagar(?int $contactoId = null): Builder
    {
        return FacturaVenta::query()->where('linea_negocio', LineaNegocio::Dropi->value)
            ->whereIn('id', VentaDirecta::query()->whereNotNull('factura_venta_id')->select('factura_venta_id'))
            ->whereIn('estado', [EstadoFactura::Pendiente->value, EstadoFactura::Abonada->value, EstadoFactura::Vencida->value])
            ->where('saldo', '>', 0.01)
            ->when($contactoId, fn ($q) => $q->where('contacto_id', $contactoId))
            ->orderBy('fecha_emision')->orderBy('id');
    }

    /** El descuento en pesos: un porcentaje de lo que se debe o el valor que se escribió. */
    public static function descuento(float $debe, string $tipo, float $valor): float
    {
        return match ($tipo) {
            'porcentaje' => round($debe * $valor / 100),
            'pesos' => round($valor, 2),
            default => 0.0,
        };
    }

    /**
     * Cuánto del descuento le toca a cada factura, en proporción a su saldo y
     * sin perder centavos: la suma siempre da el descuento completo.
     *
     * @param  array<int, float>  $saldos
     * @return array<int, float>
     */
    public static function repartir(array $saldos, float $descuento): array
    {
        $total = array_sum($saldos);
        $partes = [];
        $acumulado = $dado = 0.0;
        foreach ($saldos as $id => $saldo) {
            $acumulado += $saldo;
            $hasta = $total > 0 ? round($descuento * $acumulado / $total, 2) : 0.0;
            $partes[$id] = round($hasta - $dado, 2);
            $dado = $hasta;
        }

        return $partes;
    }

    /**
     * @param  list<int>  $facturaIds
     * @param  float  $debe  lo que la pantalla mostró que debían: si cambió, no se registra nada
     * @return Collection<int, PagoVenta>
     */
    public static function run(array $facturaIds, float $debe, string $tipo, float $valor, string $fecha, string $medio, ?string $referencia, User $quien, ?string $comprobante = null): Collection
    {
        $facturaIds = array_values(array_unique(array_map('intval', $facturaIds)));
        if (! $facturaIds) {
            throw new PasoNoPermitido('Marque las facturas que se están pagando.');
        }
        if ($fecha > now('America/Bogota')->toDateString()) {
            throw new PasoNoPermitido('No se puede registrar un pago con fecha futura.');
        }
        if ($valor < 0 || ($tipo === 'porcentaje' && $valor >= 100)) {
            throw new PasoNoPermitido('Revise el descuento: tiene que ser menor que lo que se debe.');
        }

        return DB::transaction(function () use ($facturaIds, $debe, $tipo, $valor, $fecha, $medio, $referencia, $quien, $comprobante) {
            $facturas = self::porPagar()->whereKey($facturaIds)->lockForUpdate()->get();
            if ($facturas->count() !== count($facturaIds)) {
                throw new PasoNoPermitido('Alguna de esas facturas ya se pagó o se anuló. Cierre la ventana y vuelva a escogerlas.');
            }
            if ($facturas->pluck('contacto_id')->unique()->count() !== 1) {
                throw new PasoNoPermitido('Todas las facturas de un pago tienen que ser del mismo cliente.');
            }
            $saldos = $facturas->mapWithKeys(fn (FacturaVenta $f) => [$f->id => (float) $f->saldo])->all();
            $total = round(array_sum($saldos), 2);
            if (abs($total - $debe) > 0.01) {
                throw new PasoNoPermitido('El saldo de esas facturas cambió mientras estaba la ventana abierta. Ciérrela y vuelva a escogerlas.');
            }
            $descuento = self::descuento($total, $tipo, $valor);
            $partes = self::repartir($saldos, $descuento);
            if (collect($partes)->contains(fn ($d, $id) => $saldos[$id] - $d < 0.01)) {
                throw new PasoNoPermitido('El descuento tiene que ser menor que lo que se debe.');
            }

            $lote = null;
            $pagos = new Collection;
            foreach ($facturas as $f) {
                $parte = $partes[$f->id];
                $pago = new PagoVenta([
                    'factura_id' => $f->id, 'contacto_id' => $f->contacto_id, 'fecha' => $fecha,
                    'monto_recibido' => round($saldos[$f->id] - $parte, 2), 'monto_aplicado' => $saldos[$f->id], 'diferencia' => $parte,
                    'clasificacion_diferencia' => $parte > 0 ? ClasificacionDiferencia::DescuentoProntoPago : null,
                    'medio_pago' => $medio, 'referencia' => filled($referencia) ? mb_substr(trim($referencia), 0, 60) : null,
                    'registrado_por' => $quien->id, 'adjuntos' => filled($comprobante) ? [$comprobante] : null,
                    'notas' => $facturas->count() > 1 || $descuento > 0 ? mb_substr(($facturas->count() > 1 ? 'Un solo pago para '.$facturas->pluck('numero')->implode(', ') : 'Pago con descuento')
                        .($descuento > 0 ? '. Descuento de $'.number_format($descuento, 0, ',', '.').' sobre $'.number_format($total, 0, ',', '.')
                            .($tipo === 'porcentaje' ? ' ('.rtrim(rtrim(number_format($valor, 2, ',', ''), '0'), ',').' %)' : '') : '').'.', 0, 2000) : null,
                ]);
                // El lote lleva el número del primer pago: único sin otro consecutivo.
                $pago->lote = $lote;
                $pago->save();
                if ($facturas->count() > 1 && $lote === null) {
                    $lote = 'PJ-'.str_pad((string) $pago->id, 6, '0', STR_PAD_LEFT);
                    $pago->forceFill(['lote' => $lote])->save();
                }
                $pagos->push($pago);
            }

            return $pagos;
        });
    }
}
