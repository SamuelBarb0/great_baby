<?php

namespace App\Http\Controllers\Dropi;

use App\Http\Controllers\Controller;
use App\Modules\Dropi\Services\FotosDropi;
use Symfony\Component\HttpFoundation\Response;

/**
 * La foto de un producto de Dropi servida desde el ERP, reducida (3-dic-2026):
 * la ven el empaque, «Buscar producto» y «Mis productos en Dropi». Ver FotosDropi.
 */
class FotoProductoController extends Controller
{
    public function __invoke(int $dropiId, FotosDropi $fotos): Response
    {
        $archivo = $fotos->archivo($dropiId);
        abort_unless($archivo && is_file($archivo), 404);

        return response()->file($archivo, [
            'Content-Type' => 'image/jpeg',
            // Una foto de Dropi rara vez cambia; si cambia, cambia su ruta y el archivo.
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
