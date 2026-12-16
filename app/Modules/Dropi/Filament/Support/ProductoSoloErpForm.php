<?php

namespace App\Modules\Dropi\Filament\Support;

use App\Auth\Permisos;
use App\Modules\Dropi\Actions\CrearProductoSoloErp;
use App\Modules\Dropi\Models\Producto;
use App\Support\PasoNoPermitido;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Exceptions\Halt;

/** La ventana corta de «Producto nuevo (sólo ERP)»: la misma en «Nueva OC» y en «Buscar producto». */
class ProductoSoloErpForm
{
    public const TITULO = 'Producto nuevo (sólo ERP)';

    public static function puede(): bool
    {
        return Permisos::puedeAccion(auth()->user(), 'productos', 'crear');
    }

    /** Lo crea; si no se puede, lo dice y deja la ventana abierta con lo escrito. */
    public static function crear(array $datos): Producto
    {
        try {
            return CrearProductoSoloErp::run($datos);
        } catch (PasoNoPermitido $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            throw new Halt;
        }
    }

    /** @return list<\Filament\Schemas\Components\Component> */
    public static function campos(): array
    {
        $parecidos = fn (Get $get) => CrearProductoSoloErp::parecidos((string) $get('nombre'));

        return [
            TextInput::make('nombre')->label('Nombre')->required()->maxLength(200)->autofocus()
                ->live(onBlur: true)
                // Otro nombre, otros parecidos: lo confirmado antes ya no vale.
                ->afterStateUpdated(fn (Set $set) => $set('es_nuevo', false)),
            TextEntry::make('parecidos')->label('Ya hay productos parecidos')->color('warning')->listWithLineBreaks()->bulleted()
                ->state($parecidos)
                ->visible(fn (Get $get) => $parecidos($get) !== []),
            Checkbox::make('es_nuevo')->label('No es ninguno de estos: crear uno nuevo')
                ->accepted()->validationMessages(['accepted' => 'Si es uno de los de arriba, cierre esta ventana y escójalo. Si no, marque esta casilla.'])
                ->visible(fn (Get $get) => $parecidos($get) !== []),
            TextInput::make('referencia')->label('Referencia (opcional)')->maxLength(100)
                ->placeholder('Vacía: el ERP pone una')
                ->rules([fn () => function (string $attribute, $value, \Closure $fail) {
                    if ($error = CrearProductoSoloErp::errorReferencia((string) $value)) {
                        $fail($error);
                    }
                }]),
            TagsInput::make('colores')->label('Colores (opcional)')->placeholder('Escriba un color y Enter')
                ->helperText('Sólo si el inventario se lleva por color.'),
            Toggle::make('lleva_iva')->label('¿Lleva IVA al venderlo?')->default(false),
            CampoPesos::make('precio_venta')->label('Precio de venta con IVA (opcional)')
                ->helperText('Si lo pone, sale solo al facturar.'),
        ];
    }
}
