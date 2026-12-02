<?php

namespace App\Modules\Dropi\Jobs;

use App\Modules\Dropi\Services\CatalogoParaClientes;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Arma el catálogo PDF para clientes y el ZIP de fotos en segundo plano: la
 * primera vez baja ~300 fotos del CDN de Dropi, y si la foto del catálogo es
 * vieja la vuelve a leer (minutos, por las esperas que pide Dropi).
 * Único: dos clics seguidos no arman dos catálogos.
 */
class ArmarCatalogoClientesJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const ESTADO = 'dropi:catalogo-clientes:estado';

    public int $tries = 1;

    public int $timeout = 1800;

    public int $uniqueFor = 1800;

    public function handle(CatalogoParaClientes $catalogo): void
    {
        Cache::put(self::ESTADO, ['estado' => 'armando', 'desde' => now()->toIso8601String()], 1800);
        // DomPDF con ~300 fotos pide más memoria que una petición normal.
        @ini_set('memory_limit', '1024M');

        try {
            $r = $catalogo->armar();
            Cache::put(self::ESTADO, ['estado' => 'listo', 'productos' => $r['productos']], 3600);
        } catch (\Throwable $e) {
            // Error, no warning: en prod LOG_LEVEL=error.
            Log::error('dropi.catalogo-clientes.fallo', ['msg' => $e->getMessage()]);
            Cache::put(self::ESTADO, ['estado' => 'error', 'mensaje' => $e->getMessage()], 3600);
        }
    }
}
