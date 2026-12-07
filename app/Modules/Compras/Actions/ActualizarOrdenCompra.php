<?php

namespace App\Modules\Compras\Actions;

use App\Modules\Compras\Enums\EstadoOrdenCompra;
use App\Modules\Compras\Models\OrdenCompra;
use App\Modules\Compras\Services\PreliquidarOrden;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

/**
 * Editar una orden de compra mientras es borrador (7-dic-2026: «pon un botón
 * de editar en los borradores»). Cambia el encabezado y vuelve a armar las
 * líneas con las mismas reglas de CrearOrdenCompra; el número, quién la creó y
 * la fecha de emisión se quedan. Aprobada ya compromete plata con el
 * proveedor: ahí no se edita.
 */
class ActualizarOrdenCompra
{
    use AsAction;

    public function handle(OrdenCompra $orden, array $data): OrdenCompra
    {
        return DB::transaction(function () use ($orden, $data) {
            $orden = OrdenCompra::lockForUpdate()->findOrFail($orden->id);
            if ($orden->estado !== EstadoOrdenCompra::Borrador) {
                throw new RuntimeException("La OC {$orden->numero} ya no es borrador: sólo se editan los borradores.");
            }

            $esImportacion = ($data['tipo'] ?? 'nacional') === 'importacion';
            $modelo = $data['modelo_compra'] ?? PreliquidarOrden::TRADING;

            $orden->fill([
                'proveedor_id' => $data['proveedor_id'],
                'bodega_id' => $data['bodega_id'] ?? null,
                'tipo' => $data['tipo'] ?? 'nacional',
                'modelo_compra' => $esImportacion ? $modelo : null,
                'moneda' => $data['moneda'] ?? 'COP',
                'tasa_cambio' => $data['tasa_cambio'] ?? 1,
                'fecha_esperada' => $data['fecha_esperada'] ?? null,
                'observaciones' => $data['observaciones'] ?? null,
                'parametros_preliquidacion' => $esImportacion
                    ? PreliquidarOrden::normalizar($data['parametros_preliquidacion'] ?? $orden->parametros_preliquidacion ?? PreliquidarOrden::parametrosIniciales($modelo, $data['moneda'] ?? 'CNY'))
                    : null,
            ])->save();

            $orden->items()->delete();
            CrearOrdenCompra::crearLineas($orden, $data);

            RecalcularTotalesOC::make()->handle($orden->setRelation('items', $orden->items()->get()));

            return $orden->fresh(['items', 'proveedor']);
        });
    }
}
