<?php

namespace App\Modules\Dropi\Filament\Support;

use App\Auth\Permisos;
use App\Modules\Dropi\Services\CatalogoDropi;
use App\Modules\Dropi\Services\CombosDropi;
use App\Modules\Dropi\Support\DestinosVinculo;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;

/**
 * «Armar combo» en «Mis productos en Dropi» (5-dic-2026, Lahida): qué piezas
 * del ERP lleva un combo de Dropi y cuántas de cada una, por color de Dropi o
 * las mismas para todos. Al guardar, los pedidos que aún no se alistan se
 * parten en sus piezas (PartirComboEnPiezas). Sin piezas deja de ser combo.
 */
class ArmarComboAccion
{
    public const NOMBRE = 'armarCombo';

    public static function make(): Action
    {
        return Action::make(self::NOMBRE)
            ->label('Armar combo')
            ->icon('heroicon-o-puzzle-piece')
            ->modalHeading(fn (array $arguments) => 'Armar combo · ' . (self::producto($arguments)['nombre'] ?? ''))
            ->modalDescription('Las piezas son productos del ERP, los que se compran y se venden sueltos. Un pedido del combo pide escanear cada pieza y descuenta cada una del inventario; el stock del combo es el de la pieza que menos hay.')
            ->modalSubmitActionLabel('Guardar combo')
            ->modalWidth('3xl')
            ->visible(fn () => Permisos::puede(auth()->user(), 'dropi_productos'))
            ->fillForm(fn (array $arguments) => self::estado(self::producto($arguments)))
            ->schema(fn (array $arguments) => self::campos(self::producto($arguments)))
            ->action(function (array $data, array $arguments) {
                $p = self::producto($arguments);
                abort_unless($p, 404, 'Ese producto ya no está en la lectura de Dropi.');
                $variaciones = $p['variaciones'];
                $varios = count($variaciones) > 1;

                $lineas = 0;
                $liberados = 0;
                try {
                    foreach ($variaciones as $i => $v) {
                        $piezas = (! $varios || ($data['mismas'] ?? true)) ? ($data['todas'] ?? []) : ($data["var_{$i}"] ?? []);
                        $r = app(CombosDropi::class)->guardarReceta($v['llave'], array_values($piezas), auth()->id());
                        $lineas += $r['lineas'];
                        $liberados += $r['pedidos_liberados'];
                    }
                } catch (\DomainException $e) {
                    Notification::make()->title('No se guardó el combo')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Combo guardado')
                    ->body("{$lineas} línea(s) de pedidos sin alistar quedaron en piezas · {$liberados} pedido(s) salieron de «pendiente por inventario».")
                    ->success()->send();
            });
    }

    /** El producto de la última lectura de Dropi (argumento `producto` = id de Dropi). */
    private static function producto(array $arguments): ?array
    {
        $id = (int) ($arguments['producto'] ?? 0);

        return collect(app(CatalogoDropi::class)->misProductos()['productos'])->firstWhere('id', $id);
    }

    private static function estado(?array $p): array
    {
        if (! $p) {
            return [];
        }
        $recetas = array_map(fn ($v) => array_map(fn ($r) => ['destino' => $r['destino'], 'cantidad' => $r['cantidad']], $v['combo'] ?? []), $p['variaciones']);
        $distintas = array_map('serialize', $recetas);
        $mismas = count(array_unique($distintas)) <= 1;

        $estado = ['mismas' => $mismas, 'todas' => $recetas[0] ?? []];
        foreach ($recetas as $i => $r) {
            $estado["var_{$i}"] = $r;
        }

        return $estado;
    }

    private static function campos(?array $p): array
    {
        if (! $p) {
            return [];
        }
        $varios = count($p['variaciones']) > 1;

        $piezas = fn (string $nombre, string $titulo) => Repeater::make($nombre)
            ->label($titulo)
            ->schema([
                Select::make('destino')
                    ->label('Pieza del ERP')
                    ->placeholder('Busca por nombre, referencia o código de barras')
                    ->searchable()
                    ->required()
                    ->getSearchResultsUsing(fn (string $search) => DestinosVinculo::buscar($search))
                    ->getOptionLabelUsing(fn ($value) => DestinosVinculo::etiqueta((string) $value))
                    ->columnSpan(4),
                TextInput::make('cantidad')->label('Cuántas')->numeric()->integer()->minValue(1)->maxValue(99)->default(1)->required(),
            ])
            ->columns(5)
            ->defaultItems(0)
            ->addActionLabel('Agregar pieza');

        if (! $varios) {
            return [$piezas('todas', 'Piezas del combo (sin piezas deja de ser combo)')];
        }

        $campos = [
            Toggle::make('mismas')->label('Todos los colores llevan las mismas piezas')->live(),
            $piezas('todas', 'Piezas de todos los colores')->visible(fn (Get $get) => (bool) $get('mismas')),
        ];
        foreach ($p['variaciones'] as $i => $v) {
            $campos[] = $piezas("var_{$i}", 'Color «' . ($v['variacion'] ?? $v['llave']) . '»')
                ->visible(fn (Get $get) => ! $get('mismas'));
        }

        return $campos;
    }
}
