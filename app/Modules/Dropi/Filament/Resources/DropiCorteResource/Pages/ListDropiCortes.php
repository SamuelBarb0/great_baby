<?php

namespace App\Modules\Dropi\Filament\Resources\DropiCorteResource\Pages;

use App\Modules\Dropi\Filament\Resources\DropiCorteResource;
use Filament\Resources\Pages\ListRecords;

/**
 * Sólo los cortes. Lo despachado sin corte ya no se avisa aquí (18-dic-2026): la
 * remisión y la factura salen al despachar (FacturarAlDespachar), no al cerrar, y
 * lo que sí pide algo está en GuiasSinDespachar y en SalioSinDescontarDropi.
 */
class ListDropiCortes extends ListRecords
{
    protected static string $resource = DropiCorteResource::class;
}
