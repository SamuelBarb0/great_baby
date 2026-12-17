<?php

namespace App\Modules\Dropi\Actions;

use App\Models\Contacto;
use App\Models\User;
use App\Modules\Cartera\Enums\EstadoFactura;
use App\Modules\Cartera\Models\FacturaVenta;
use App\Modules\Cartera\Models\PagoVenta;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Support\PasoNoPermitido;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * El saldo a favor de un cliente de ventas directas (bodega, 17-dic-2026: una
 * clienta pagó la factura y en la misma transferencia el flete de otro pedido).
 *
 * No tiene tabla propia: sale de los pagos. Lo que entró de más en cada uno
 * (recibido − aplicado) suma, y cada pago con medio `saldo_favor` resta. Así no
 * puede descuadrarse de la 28050501, que se mueve con esos mismos pagos.
 */
final class SaldoAFavor
{
    /** Cuánto tiene a favor el cliente en la línea Dropi. */
    public static function de(?int $contactoId): float
    {
        if (! $contactoId) {
            return 0.0;
        }

        return round((float) self::pagos($contactoId)->selectRaw(
            'COALESCE(SUM(CASE WHEN medio_pago = ? THEN -monto_aplicado
                WHEN monto_recibido > monto_aplicado THEN monto_recibido - monto_aplicado ELSE 0 END), 0) as saldo',
            [PagoVenta::SALDO_FAVOR]
        )->value('saldo'), 2);
    }

    /** Lo que Dropi paga de más por la wallet no es de un cliente: se queda fuera. */
    private static function pagos(int $contactoId): Builder
    {
        return PagoVenta::query()->where('contacto_id', $contactoId)->where('medio_pago', '!=', 'wallet_dropi')
            ->whereHas('factura', fn ($q) => $q->where('linea_negocio', LineaNegocio::Dropi->value));
    }

    /** «Consumidor Final» es de muchas personas: el saldo de una lo usaría otra. */
    public static function esDeVarios(?Contacto $c): bool
    {
        return $c === null || $c->numero_documento === FacturarPedidoDropi::DOC_CONSUMIDOR_FINAL
            || str_contains(mb_strtolower($c->nombre_completo.' '.$c->razon_social), 'consumidor final');
    }

    /**
     * Paga la factura con lo que el cliente tiene a favor, hasta donde alcance.
     * No entra plata: baja el anticipo (28050501) y la cartera.
     */
    public static function usar(int $facturaId, string $fecha, User $quien): PagoVenta
    {
        return DB::transaction(function () use ($facturaId, $fecha, $quien) {
            $factura = FacturaVenta::whereKey($facturaId)
                ->where('linea_negocio', LineaNegocio::Dropi->value)
                ->lockForUpdate()->firstOrFail();
            // Dos facturas del mismo cliente a la vez no pueden gastar el mismo saldo.
            Contacto::whereKey($factura->contacto_id)->lockForUpdate()->first();

            if ($factura->estado === EstadoFactura::Anulada) {
                throw new PasoNoPermitido('Esa factura está anulada: no se le pueden aplicar pagos.');
            }
            $monto = round(min(self::de($factura->contacto_id), (float) $factura->saldo), 2);
            if ($monto <= 0.01) {
                throw new PasoNoPermitido('El cliente ya no tiene saldo a favor o la factura ya está pagada. Cierre la ventana y vuelva a abrirla.');
            }

            return PagoVenta::create([
                'factura_id' => $factura->id,
                'contacto_id' => $factura->contacto_id,
                'fecha' => $fecha,
                'monto_recibido' => 0,
                'monto_aplicado' => $monto,
                'diferencia' => 0,
                'medio_pago' => PagoVenta::SALDO_FAVOR,
                'registrado_por' => $quien->id,
                'notas' => 'Pagado con el saldo a favor del cliente.',
            ]);
        });
    }
}
