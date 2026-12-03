<?php

namespace App\Modules\Marketing\Observers;

use App\Modules\Compras\Models\Importacion;
use App\Modules\Marketing\Services\TableroLanzamiento;

/**
 * «Cuando Compras confirma un nuevo contenedor, se crean las siguientes
 * tarjetas» (TABLERO GREAT BABY.pdf): cada importación nueva nace con su
 * tablero de lanzamiento y con la solicitud de información a Compras.
 */
class ImportacionObserver
{
    public function __construct(private TableroLanzamiento $tablero) {}

    public function created(Importacion $importacion): void
    {
        $this->tablero->crearPara($importacion, auth()->user());
        // «Se genera una solicitud de información para Compras» (Requerimientos
        // Marketing V5, 4.2): el listado y las características de las referencias.
        app(\App\Modules\Solicitudes\Services\GestionSolicitudes::class)->desdeContenedor($importacion, auth()->user());
    }

    public function updated(Importacion $importacion): void
    {
        if ($importacion->wasChanged('eta')) {
            $this->tablero->alDiaConCompras($importacion);
        }
    }
}
