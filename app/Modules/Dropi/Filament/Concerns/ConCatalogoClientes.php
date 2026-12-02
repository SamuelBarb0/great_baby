<?php

namespace App\Modules\Dropi\Filament\Concerns;

use App\Modules\Dropi\Filament\Pages\CatalogoProductosDropi;
use App\Modules\Dropi\Filament\Pages\MisProductosDropi;
use App\Modules\Dropi\Jobs\ArmarCatalogoClientesJob;
use App\Modules\Dropi\Services\CatalogoParaClientes;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;

/**
 * El catálogo para clientes (2-dic-2026) en las pantallas de productos del
 * panel: el botón que lo manda a armar y el estado que pinta
 * `dropi.partials.catalogo-clientes` arriba de la página.
 */
trait ConCatalogoClientes
{
    /** Quién lo arma y lo descarga: el que entra a «Buscar producto» o a «Mis productos en Dropi». */
    public static function puedeCatalogoClientes(): bool
    {
        return MisProductosDropi::canAccess() || CatalogoProductosDropi::canAccess();
    }

    protected function armarCatalogoClientesAccion(): Action
    {
        return Action::make('armarCatalogoClientes')
            ->label('Catálogo para clientes (PDF)')
            ->icon('heroicon-o-book-open')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading('Armar el catálogo para clientes')
            ->modalDescription('Arma un PDF con foto, nombre, referencia y precio sugerido de cada producto con stock en Dropi, y un ZIP con las fotos grandes. Tarda unos minutos; queda listo arriba de esta página.')
            ->modalSubmitActionLabel('Armar')
            ->disabled(fn (): bool => in_array($this->catalogoClientes['estado']['estado'] ?? null, ['en_cola', 'armando'], true))
            ->action(function () {
                Cache::put(ArmarCatalogoClientesJob::ESTADO, ['estado' => 'en_cola', 'desde' => now()->toIso8601String()], 1800);
                ArmarCatalogoClientesJob::dispatch();
                Notification::make()->title('Armando el catálogo')->body('En unos minutos queda listo para descargar arriba de esta página.')->success()->send();
            });
    }

    /** Estado del catálogo para clientes: si se está armando y el último que quedó listo. */
    public function getCatalogoClientesProperty(): array
    {
        return [
            'estado' => Cache::get(ArmarCatalogoClientesJob::ESTADO),
            'resumen' => app(CatalogoParaClientes::class)->resumen(),
        ];
    }
}
