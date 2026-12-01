<?php

namespace App\Modules\Dropi\Actions;

use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiEstadoBitacora;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\EmpaqueRegistro;
use Illuminate\Support\Facades\DB;

/**
 * La guía de un pedido se anuló en Dropi (1-dic-2026, la señora Lahida: «hay
 * guías que toca cancelar porque la transportadora no la recibe»). Antes el
 * pedido seguía «impreso» en la cola de empaque con un sticker que ya no
 * sirve, y alguien podía empacarlo y despacharlo con la guía anulada.
 *
 * Aquí el pedido sale de la estación: vuelve a la guía provisional (su número
 * de orden), deja de contar como impreso, pierde su lugar en la pila y su
 * sticker, y se suelta si alguien lo tenía abierto. Si ya estaba empacado,
 * vuelve a «Alistando» y el inventario regresa solo (RevertirEgresoAlDesempacar).
 * Sigue en su corte, y «Lo que no salió del corte» dice qué hacer.
 *
 * Lo llaman «Actualizar estatus → Anular guía» y el sync, cuando Dropi ya no
 * le trae la guía real que tenía.
 */
class AnularGuiaEnErp
{
    /** Lo que la bitácora guarda para reconocer la anulación (NoSalioDelCorte). */
    public const MARCA = 'guia_anulada';

    /** Todavía en la bodega: lo despachado o cancelado no se toca. */
    private const EN_BODEGA = [
        EstadoPedidoDropi::Pending, EstadoPedidoDropi::PendienteInventario,
        EstadoPedidoDropi::Alistando, EstadoPedidoDropi::Empacado,
    ];

    /** @return bool  false si no había nada que anular (sin guía real o ya salió). */
    public static function aplicar(DropiPedido $pedido, string $origen, ?int $userId = null): bool
    {
        $pedido->refresh();
        if (! $pedido->tieneGuiaReal() || ! in_array($pedido->estado, self::EN_BODEGA, true)) {
            return false;
        }
        $vieja = (string) $pedido->guia;
        $estabaEmpacado = $pedido->estado === EstadoPedidoDropi::Empacado;

        DB::transaction(function () use ($pedido, $origen, $userId, $vieja, $estabaEmpacado) {
            // Quien lo tenía abierto en la estación lo suelta.
            foreach (EmpaqueRegistro::where('pedido_id', $pedido->id)->where('estado', 'en_curso')->pluck('operario_id') as $operario) {
                EmpaqueRegistro::soltar($pedido->id, (int) $operario);
            }

            // Empacado con una guía que ya no sirve: vuelve a alistar (el inventario regresa).
            if ($estabaEmpacado) {
                $pedido->transicionar(EstadoPedidoDropi::Alistando, 'sistema', $userId, [self::MARCA => $vieja, 'origen' => $origen]);
            }

            $pedido->forceFill([
                'guia' => (string) $pedido->dropi_orden_id,
                'guia_impresa_at' => null,
                'guia_impresa_por' => null,
                'orden_empaque' => null,
                'sticker_path' => null,
            ])->save();
            DB::table('dropi_web_huellas')->where('dropi_orden_id', $pedido->dropi_orden_id)->update(['guia_descargada' => false]);

            if (! $estabaEmpacado) {
                DropiEstadoBitacora::create([
                    'pedido_id' => $pedido->id,
                    'estado_desde' => $pedido->estado?->value,
                    'estado_hasta' => $pedido->estado?->value,
                    'fuente' => 'sistema',
                    'payload' => [self::MARCA => $vieja, 'origen' => $origen],
                    'user_id' => $userId,
                ]);
            }
        });

        return true;
    }

    /**
     * Los pedidos (de esta lista) cuya guía se anuló, con la guía que tenían y si
     * estaban empacados.
     *
     * @param  list<int>  $pedidoIds
     * @return array<int, array{guia: string, empacado: bool}>
     */
    public static function anulados(array $pedidoIds): array
    {
        if (! $pedidoIds) {
            return [];
        }

        return DropiEstadoBitacora::query()->whereIn('pedido_id', $pedidoIds)
            ->where('payload', 'like', '%' . self::MARCA . '%')
            ->orderBy('id')->get(['pedido_id', 'estado_desde', 'payload'])
            ->mapWithKeys(fn ($b) => [$b->pedido_id => [
                'guia' => (string) (($b->payload ?? [])[self::MARCA] ?? ''),
                'empacado' => $b->estado_desde === EstadoPedidoDropi::Empacado->value,
            ]])->all();
    }
}
