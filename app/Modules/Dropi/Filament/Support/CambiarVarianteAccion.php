<?php

namespace App\Modules\Dropi\Filament\Support;

use App\Modules\Compras\Models\RecepcionCompra;
use App\Modules\Compras\Models\RecepcionCompraItem;
use App\Modules\Dropi\Actions\CambiarVarianteRecibida;
use App\Support\PasoNoPermitido;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/** El botón «Cambiar variante», para «Recepciones» (una fila) y para la orden de compra (todas las suyas). */
final class CambiarVarianteAccion
{
    /** @param Closure(?RecepcionCompra): iterable<RecepcionCompra> $recepciones */
    public static function accion(Closure $recepciones): Action
    {
        // Sólo las líneas de esas recepciones: el id que llega del formulario no abre otra.
        $lineas = fn (?RecepcionCompra $r): array => collect($recepciones($r))->where('estado', 'confirmada')
            ->reduce(fn (array $todas, RecepcionCompra $rc) => $todas + CambiarVarianteRecibida::lineas($rc), []);
        $fila = fn (mixed $id): ?RecepcionCompraItem => $id ? RecepcionCompraItem::with('recepcion')->find($id) : null;

        return Action::make('cambiarVariante')->label('Cambiar variante')->icon('heroicon-o-arrows-right-left')->color('gray')
            ->visible(fn (?RecepcionCompra $record = null) => ComprasDropi::puedeRecibir(auth()->user())
                && collect($recepciones($record))->contains('estado', 'confirmada'))
            ->modalHeading('Cambiar variante de lo recibido')
            ->modalDescription('Para lo que llegó o se facturó con el color que no era. Las unidades pasan al color correcto en el mismo rack y con el mismo costo, y también se corrigen en Dropi.')
            ->modalSubmitActionLabel('Cambiar')
            ->schema([
                Select::make('linea')->label('Qué quedó mal')->required()->live()
                    ->options(fn (?RecepcionCompra $record = null) => $lineas($record))
                    ->placeholder('Escoja el producto')
                    ->helperText(fn (?RecepcionCompra $record = null) => $lineas($record) ? null
                        : 'Nada de lo recibido lleva colores en el ERP: si es un color de Dropi, se corrige allá.')
                    ->afterStateUpdated(function (Set $set, mixed $state) use ($fila) {
                        $set('variante_id', null);
                        $set('cantidad', CambiarVarianteRecibida::disponibles($fila($state)) ?: null);
                    }),
                Select::make('variante_id')->label('Variante correcta')->required()->searchable()
                    ->options(fn (Get $get) => CambiarVarianteRecibida::destinos($fila($get('linea'))))
                    ->visible(fn (Get $get) => filled($get('linea'))),
                TextInput::make('cantidad')->label('Cuántas')->integer()->required()->minValue(1)
                    ->maxValue(fn (Get $get) => CambiarVarianteRecibida::disponibles($fila($get('linea'))))
                    ->helperText(fn (Get $get) => 'En bodega se pueden cambiar '.CambiarVarianteRecibida::disponibles($fila($get('linea'))).'.')
                    ->visible(fn (Get $get) => filled($get('linea'))),
                TextInput::make('motivo')->label('Por qué')->required()->maxLength(120)
                    ->datalist(['Llegó de otro color', 'El proveedor lo facturó mal', 'Vino sin color'])
                    ->visible(fn (Get $get) => filled($get('linea'))),
            ])
            ->action(function (array $data, ?RecepcionCompra $record = null) use ($lineas) {
                abort_unless(isset($lineas($record)[$data['linea']]), 404);
                try {
                    $f = CambiarVarianteRecibida::run((int) $data['linea'], (int) $data['variante_id'], (int) $data['cantidad'], (string) $data['motivo'], auth()->user());
                } catch (PasoNoPermitido $e) {
                    Notification::make()->title('No se cambió')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }
                Notification::make()->title("{$data['cantidad']} pasaron a ".CambiarVarianteRecibida::nombre($f->variante))
                    
                    ->body($f->producto?->dropi_sku
                        ? 'Dropi se corrige solo en un par de minutos. Se ve en la orden de compra, en «Stock en Dropi».'
                        : 'Ese producto no está en Dropi: allá no hay nada que corregir.')->success()->send();
            });
    }
}
