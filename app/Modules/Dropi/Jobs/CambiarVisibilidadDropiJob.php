<?php

namespace App\Modules\Dropi\Jobs;

use App\Modules\Dropi\Clients\DropiWebClient;
use App\Modules\Dropi\Services\CatalogoDropi;
use App\Modules\Dropi\Services\OcultosDropi;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * «Ocultar los sin stock» y «Mostrar los que ocultó el ERP» de «Mis productos
 * en Dropi» (reunión 9-dic-2026, punto 4), en segundo plano.
 *
 * Cada producto son tres llamadas a Dropi (leer, guardar, releer) y Dropi
 * corta con 429 si van seguidas, así que va de a pocos: un lote corto por
 * corrida y el resto en un trabajo nuevo. El worker de la cola `default` lo
 * levanta el cron cada minuto con `--max-time=55`; un trabajo de varios
 * minutos dejaría al cron sin correr (ver routes/console.php). Si Dropi pide
 * esperar, el resto se vuelve a encolar 30 s después.
 *
 * El avance queda en la caché (`ESTADO`) y la pantalla lo muestra.
 */
class CambiarVisibilidadDropiJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const ESTADO = 'dropi:visibilidad:estado';

    /** Productos por corrida: ~3 llamadas y una pausa cada uno, bajo el minuto. */
    public const LOTE = 8;

    public const PAUSA_S = 2;

    public const ESPERA_SI_LIMITA_S = 30;

    public int $tries = 1;

    public int $timeout = 120;

    /**
     * @param  array<int, string>  $productos  id de Dropi → nombre, los que faltan
     */
    public function __construct(
        public array $productos,
        public bool $ocultar,
        public ?int $userId,
    ) {}

    /**
     * Arranca un cambio en bloque. Devuelve false si ya hay uno en curso.
     *
     * @param  array<int, string>  $productos  id de Dropi → nombre
     */
    public static function iniciar(array $productos, bool $ocultar, ?int $userId): bool
    {
        if (self::enCurso()) {
            return false;
        }
        Cache::put(self::ESTADO, [
            'estado' => 'trabajando',
            'accion' => $ocultar ? 'ocultar' : 'mostrar',
            'total' => count($productos),
            'hechos' => 0,
            'cambiados' => 0,
            'con_stock' => [],
            'errores' => [],
            'desde' => now()->toIso8601String(),
            'tocado_at' => now()->toIso8601String(),
        ], now()->addDay());
        self::dispatch($productos, $ocultar, $userId);

        return true;
    }

    /** Hay uno trabajando y se movió hace menos de 15 minutos (si no, se dio por caído). */
    public static function enCurso(): bool
    {
        $e = Cache::get(self::ESTADO);

        return ($e['estado'] ?? null) === 'trabajando'
            && now()->diffInMinutes(\Illuminate\Support\Carbon::parse($e['tocado_at'] ?? $e['desde']), true) < 15;
    }

    public function handle(DropiWebClient $dropi, OcultosDropi $ocultos): void
    {
        $pendientes = $this->productos;
        $lote = array_slice($pendientes, 0, self::LOTE, true);
        $estado = Cache::get(self::ESTADO) ?? [];

        foreach ($lote as $id => $nombre) {
            try {
                $r = $dropi->cambiarPrivado((int) $id, $this->ocultar, soloSinStock: $this->ocultar);
            } catch (\Throwable $e) {
                if (str_contains($e->getMessage(), 'Too Many Attempts') || str_contains($e->getMessage(), 'HTTP 429')) {
                    // Dropi pide esperar: este y los que faltan, en un rato.
                    $this->guardar($estado);
                    self::dispatch($pendientes, $this->ocultar, $this->userId)->delay(now()->addSeconds(self::ESPERA_SI_LIMITA_S));

                    return;
                }
                Log::error('dropi.visibilidad.fallo', ['producto' => $id, 'msg' => $e->getMessage()]);
                $estado['errores'][] = $nombre . ': ' . mb_substr($e->getMessage(), 0, 200);
                $r = null;
            }

            if ($r === 'cambiado' || $r === 'igual') {
                // Lo que ya estaba privado lo dejó así Ara: no entra a la lista
                //   del ERP, así no se muestra solo cuando le llegue stock.
                if (! $this->ocultar) {
                    $ocultos->quitar([(int) $id]);
                } elseif ($r === 'cambiado') {
                    $ocultos->agregar([(int) $id], $this->userId);
                }
                CatalogoDropi::anotarPrivado([(int) $id], $this->ocultar);
            }
            if ($r === 'cambiado') {
                $estado['cambiados'] = ($estado['cambiados'] ?? 0) + 1;
            } elseif ($r === 'con_stock') {
                $estado['con_stock'][] = $nombre;
            }
            $estado['hechos'] = ($estado['hechos'] ?? 0) + 1;
            unset($pendientes[$id]);
            $this->guardar($estado);

            if ($pendientes) {
                Sleep::for(self::PAUSA_S)->seconds();
            }
        }

        if ($pendientes) {
            self::dispatch($pendientes, $this->ocultar, $this->userId);

            return;
        }
        $estado['estado'] = 'listo';
        $estado['terminado_at'] = now()->toIso8601String();
        $this->guardar($estado);
    }

    private function guardar(array $estado): void
    {
        $estado['tocado_at'] = now()->toIso8601String();
        Cache::put(self::ESTADO, $estado, now()->addDay());
    }
}
