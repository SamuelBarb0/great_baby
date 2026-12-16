<?php

namespace App\Modules\Dropi\Jobs;

use App\Modules\Compras\Models\RecepcionCompra;
use App\Modules\Dropi\Actions\CambiarVarianteRecibida;
use App\Modules\Dropi\Actions\EjecutarOperacionDropi;
use App\Modules\Dropi\Clients\DropiWebClient;
use App\Modules\Dropi\Models\DropiCargaOperacion as Op;
use App\Modules\Dropi\Models\DropiCargaProducto as Carga;
use App\Modules\Dropi\Models\DropiVinculoProducto;
use App\Modules\Dropi\Models\ProductoVariante;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * La parte de Dropi de «Cambiar variante»: baja un color y sube el otro. Queda
 * una carga DC- ligada a la recepción, con el antes y el después, que se ve en
 * la orden de compra («Stock en Dropi»). Lo que no se pudo hacer solo queda
 * «omitido» ahí mismo, con lo que hay que hacer a mano.
 */
class CambiarVarianteEnDropiJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 180;

    /** Dropi corta con «Too Many Attempts»: se le da aire antes de volver. */
    public array $backoff = [60, 300];

    public function __construct(
        public int $movimientoId,
        public int $recepcionId,
        public int $origenId,
        public int $destinoId,
        public int $cantidad,
        public ?int $userId,
    ) {}

    public function handle(DropiWebClient $dropi, EjecutarOperacionDropi $ejecutar): void
    {
        if (! (bool) setting('dropi.stock_al_recibir', true)) {
            return;
        }
        $origen = ProductoVariante::with('producto')->findOrFail($this->origenId);
        $destino = ProductoVariante::findOrFail($this->destinoId);
        $producto = $origen->producto;

        if (! $producto->dropi_sku) {
            $this->constancia([], Op::OMITIDO, 'No está en Dropi: no hay nada que corregir allá.');

            return;
        }
        // Lo recibido no subió: la corrección sola dejaría a Dropi con un color de menos y otro de más.
        $recibido = Op::whereHas('carga', fn ($q) => $q->where('recepcion_id', $this->recepcionId)->where('origen', 'recepcion'))
            ->where('ref_excel', $producto->referencia)->value('estado');
        if (in_array($recibido, [Op::REVISAR, Op::LISTO, Op::ERROR], true)) {
            $this->constancia([], Op::OMITIDO, 'Lo recibido de este producto no alcanzó a subir a Dropi: suba allá el stock ya con la variante correcta.');

            return;
        }

        // Si Dropi no contesta, el error sale y la cola reintenta: todavía no se ha movido nada.
        $vivo = $dropi->producto((int) $producto->dropi_sku);
        $lineas = [];
        foreach ([[$origen, -$this->cantidad], [$destino, $this->cantidad]] as [$variante, $cantidad]) {
            $id = self::variacion($vivo, $variante);
            if (! $id) {
                $this->constancia([], Op::OMITIDO, 'En Dropi no se encontró «'.CambiarVarianteRecibida::nombre($variante).'»: cambie allá '
                    .$this->cantidad.' de '.CambiarVarianteRecibida::nombre($origen).' a '.CambiarVarianteRecibida::nombre($destino).' a mano.');

                return;
            }
            $lineas[] = ['variation_id' => $id, 'etiqueta' => CambiarVarianteRecibida::nombre($variante), 'cantidad' => $cantidad];
        }

        // Una vez por cambio: si el trabajo se repite no mueve dos veces.
        if (! Cache::add("dropi.cambio-variante.{$this->movimientoId}", true, now()->addDays(7))) {
            return;
        }
        $op = $this->constancia($lineas, Op::LISTO, null);
        $ejecutar->handle($op);
        $op->carga->forceFill(['estado' => Carga::TERMINADO, 'terminado_at' => now()])->save();
    }

    public function failed(\Throwable $e): void
    {
        $this->constancia([], Op::OMITIDO, mb_substr("No se pudo corregir en Dropi: cambie allá {$this->cantidad} de "
            .CambiarVarianteRecibida::nombre(ProductoVariante::find($this->origenId)).' a '
            .CambiarVarianteRecibida::nombre(ProductoVariante::find($this->destinoId)).' a mano. '.$e->getMessage(), 0, 480));
    }

    /** La variación de Dropi de una variante: por su vínculo (suelta, no en pack) y si no, por el nombre. */
    private static function variacion(array $vivo, ProductoVariante $variante): ?int
    {
        $vivas = collect($vivo['variations'] ?? []);
        $vinculos = DropiVinculoProducto::where('variante_id', $variante->id)->where('unidades', 1)->pluck('sku_dropi');
        $porVinculo = $vivas->filter(fn ($v) => $vinculos->contains('DV-'.$v['id']));
        if ($porVinculo->count() === 1) {
            return (int) $porVinculo->first()['id'];
        }
        $norm = fn (?string $s) => mb_strtoupper(trim(\Illuminate\Support\Str::ascii((string) $s)));
        $porNombre = ($porVinculo->isNotEmpty() ? $porVinculo : $vivas)->filter(fn ($v) => $norm($variante->color_nombre) !== ''
            && $norm($v['attribute_values'][0]['value'] ?? '') === $norm($variante->color_nombre));

        return $porNombre->count() === 1 ? (int) $porNombre->first()['id'] : null;
    }

    private function constancia(array $lineas, string $estado, ?string $motivo): Op
    {
        $rec = RecepcionCompra::findOrFail($this->recepcionId);
        $origen = ProductoVariante::with('producto')->findOrFail($this->origenId);
        $cambio = CambiarVarianteRecibida::nombre($origen).' → '.CambiarVarianteRecibida::nombre(ProductoVariante::find($this->destinoId));

        return DB::transaction(fn () => Carga::create([
            'numero' => Carga::siguienteNumero(), 'origen' => 'variante', 'recepcion_id' => $rec->id, 'modo' => 'sumar',
            'concepto' => mb_substr("Cambio de variante · {$rec->numero}", 0, 120),
            'bodega_dropi_id' => (int) config('dropi.web.bodega_id'), 'defaults_crear' => null,
            'estado' => $estado === Op::LISTO ? Carga::PROCESANDO : Carga::TERMINADO,
            'terminado_at' => $estado === Op::LISTO ? null : now(),
            'user_id' => $this->userId, 'confirmado_at' => now(),
        ])->operaciones()->create([
            'fila' => 1, 'ref_excel' => $origen->producto->referencia, 'nombre_excel' => $origen->producto->nombre,
            'variaciones_excel' => mb_substr("{$this->cantidad} {$cambio}", 0, 250), 'cantidad_excel' => $this->cantidad, 'candidato' => null,
            'tipo' => Op::ACTUALIZAR, 'estado' => $estado, 'motivo' => $motivo, 'detalle' => ['lineas' => $lineas],
            'dropi_producto_id' => $origen->producto->dropi_sku ? (int) $origen->producto->dropi_sku : null,
        ]));
    }
}
