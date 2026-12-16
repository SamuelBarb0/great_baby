<?php

namespace App\Http\Controllers\Dropi;

use App\Http\Controllers\Controller;
use App\Modules\Dropi\Filament\Pages\GastosDropi;
use App\Modules\Gerencia\Models\GastoOperativo;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/** Un gasto de Dropi en una hoja para imprimir y firmar, con las fotos de sus soportes (16-dic-2026). */
class GastoPdfController extends Controller
{
    /** Ancho al que se reduce cada foto: alcanza para leer el recibo impreso. */
    private const ANCHO = 1000;

    public function __invoke(GastoOperativo $gasto): Response
    {
        abort_unless(GastosDropi::puedeVerSoporte($gasto), 403);
        $gasto->load(['solicita:id,name', 'aprueba:id,name', 'terceroProveedor', 'terceroAcreedor']);

        $fotos = [];
        $aparte = 0;
        foreach ($gasto->adjuntos ?? [] as $ruta) {
            ($foto = $this->foto($ruta)) ? $fotos[] = $foto : $aparte++;
        }

        return Pdf::loadView('dropi.pdf.gasto', ['g' => $gasto, 'fotos' => $fotos, 'aparte' => $aparte])
            ->setPaper('letter')->stream("gasto-{$gasto->numero}.pdf");
    }

    /** La foto lista para el PDF; null si es un PDF, un formato que no se puede pintar o ya no está. */
    private function foto(mixed $ruta): ?string
    {
        $disco = Storage::disk('local');
        if (! is_string($ruta) || ! in_array(strtolower(pathinfo($ruta, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp'], true) || ! $disco->exists($ruta)) {
            return null;
        }
        $bytes = $disco->get($ruta);
        // Una foto enorme llenaría la memoria al abrirla: se queda como «aparte».
        $medidas = @getimagesizefromstring($bytes);
        if (! $medidas || $medidas[0] * $medidas[1] > 30_000_000) {
            return null;
        }
        $imagen = @imagecreatefromstring($bytes);
        if (! $imagen) {
            return null;
        }
        // Las del celular vienen acostadas y dicen en el EXIF cómo girarlas.
        if ($medidas[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $giro = [3 => 180, 6 => 270, 8 => 90][@exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes))['Orientation'] ?? 1] ?? 0;
            $imagen = $giro ? imagerotate($imagen, $giro, 0) : $imagen;
        }
        $ancho = min(self::ANCHO, imagesx($imagen));
        $alto = max(1, (int) round(imagesy($imagen) * $ancho / imagesx($imagen)));
        // Sobre blanco: un PNG transparente saldría negro en JPG.
        $lienzo = imagecreatetruecolor($ancho, $alto);
        imagefill($lienzo, 0, 0, imagecolorallocate($lienzo, 255, 255, 255));
        imagecopyresampled($lienzo, $imagen, 0, 0, 0, 0, $ancho, $alto, imagesx($imagen), imagesy($imagen));
        ob_start();
        imagejpeg($lienzo, null, 80);

        return 'data:image/jpeg;base64,'.base64_encode((string) ob_get_clean());
    }
}
