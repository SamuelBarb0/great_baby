<?php

namespace App\Modules\Dropi\Filament\Pages;

use App\Models\User;
use App\Modules\Contabilidad\Actions\CerrarPeriodo;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Contabilidad\Models\CierreContable;
use App\Modules\Dropi\Filament\Support\PaginaTablaDropi;
use App\Support\PasoNoPermitido;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * «Cierre contable» de Dropi (Lahida, reunión del 30-nov-2026): se escoge el
 * mes, el semestre o el año, se revisa lo que no cuadra (en rojo, lo que no
 * deja cerrar; en amarillo, lo que hay que aceptar) y un clic cierra. Ver
 * Contabilidad\Actions\CerrarPeriodo.
 */
class CierreContableDropi extends PaginaTablaDropi
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-lock-closed';

    protected static ?string $navigationLabel = 'Cierre contable';

    protected static string|\UnitEnum|null $navigationGroup = 'Contabilidad';

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'Cierre contable · Dropi';

    protected static ?string $slug = 'contabilidad-cierre-dropi';

    protected static function rutaEnErp(): string
    {
        return '/app/contabilidad/estado-resultados';
    }

    protected static function puedeVer(User $u): bool
    {
        return $u->esContable();
    }

    /** Los periodos que se pueden escoger, del más reciente al más viejo. */
    public static function opcionesPeriodo(string $tipo): array
    {
        $hoy = Carbon::now('America/Bogota');

        return match ($tipo) {
            'semestre' => collect(range(0, 5))->mapWithKeys(function ($i) use ($hoy) {
                $d = $hoy->copy()->startOfMonth()->subMonthsNoOverflow($i * 6);
                $s = $d->month <= 6 ? 1 : 2;

                return ["{$d->year}-S{$s}" => ($s === 1 ? '1.er' : '2.º')." semestre {$d->year}"];
            })->all(),
            'anio' => collect(range(0, 3))->mapWithKeys(fn ($i) => [(string) ($hoy->year - $i) => 'Año '.($hoy->year - $i).' (enero a diciembre)'])->all(),
            default => collect(range(0, 17))->mapWithKeys(function ($i) use ($hoy) {
                $d = $hoy->copy()->startOfMonth()->subMonthsNoOverflow($i)->locale('es');

                return [$d->format('Y-m') => ucfirst($d->translatedFormat('F Y'))];
            })->all(),
        };
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('revisarCierre')->label('Cerrar un periodo')->icon('heroicon-o-lock-closed')
                ->modalHeading('Cierre contable de Dropi')
                ->modalDescription('Lleva a cero las cuentas de ingresos, costos y gastos del periodo y deja la utilidad o la pérdida. Antes de cerrar se revisa lo que no cuadra.')
                ->modalSubmitActionLabel('Revisar')
                ->schema([
                    Select::make('tipo')->label('Cerrar por')->required()->live()
                        ->options(['mes' => 'Mes', 'semestre' => 'Semestre', 'anio' => 'Año (acumulado)'])
                        ->default('mes')
                        ->afterStateUpdated(fn ($set, $state) => $set('periodo', array_key_first(self::opcionesPeriodo((string) $state)))),
                    Select::make('periodo')->label('Periodo')->required()
                        ->options(fn (Get $get) => self::opcionesPeriodo((string) ($get('tipo') ?: 'mes')))
                        ->default(Carbon::now('America/Bogota')->startOfMonth()->subMonthNoOverflow()->format('Y-m')),
                ])
                ->action(function (array $data) {
                    [$tipo, $desde, $hasta] = CerrarPeriodo::periodo($data['tipo'], $data['periodo']);
                    $token = (string) Str::uuid();
                    Cache::put("cierre-contable:{$token}", CerrarPeriodo::revisar(LineaNegocio::Dropi, $desde, $hasta) + [
                        'tipo' => $tipo, 'nombre' => CierreContable::nombrePeriodo($tipo, $desde, $hasta), 'user_id' => auth()->id(),
                    ], now()->addMinutes(30));
                    $this->replaceMountedAction('confirmarCierre', ['token' => $token]);
                }),
            ...parent::getHeaderActions(),
        ];
    }

    /** La revisión: el asiento que se haría, lo rojo y lo amarillo, y «Cerrar periodo». */
    public function confirmarCierreAction(): Action
    {
        $revision = function (array $arguments): ?array {
            $r = Cache::get('cierre-contable:'.($arguments['token'] ?? ''));

            return $r && (int) $r['user_id'] === (int) auth()->id() ? $r : null;
        };

        return Action::make('confirmarCierre')
            ->modalHeading(fn (array $arguments) => 'Revisar el cierre · '.($revision($arguments)['nombre'] ?? ''))
            ->modalWidth('6xl')
            ->modalContent(fn (array $arguments) => view('dropi.pages.partials.cierre-previa', ['r' => $revision($arguments)]))
            ->schema(fn (array $arguments) => ($r = $revision($arguments)) && ! $r['bloqueos'] && $r['avisos'] ? [
                Checkbox::make('avisos_revisados')->label('Revisé los avisos en amarillo y quiero cerrar igual')->accepted()
                    ->validationMessages(['accepted' => 'Marque que revisó los avisos para poder cerrar.']),
            ] : [])
            ->modalSubmitActionLabel('Cerrar periodo')
            ->modalSubmitAction(fn (Action $action, array $arguments) => ($r = $revision($arguments)) && ! $r['bloqueos'] ? $action : false)
            ->modalCancelActionLabel('Cerrar ventana')
            ->action(function (array $data, array $arguments) use ($revision) {
                $r = $revision($arguments);
                if (! $r) {
                    Notification::make()->title('La revisión ya no está: vuelva a revisar el periodo.')->danger()->send();

                    return;
                }
                try {
                    $c = CerrarPeriodo::cerrar(LineaNegocio::Dropi, $r['tipo'], $r['desde'], $r['hasta'], auth()->user(), (bool) ($data['avisos_revisados'] ?? false));
                } catch (PasoNoPermitido $e) {
                    Notification::make()->title('No se cerró')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }
                Cache::forget('cierre-contable:'.$arguments['token']);
                Notification::make()->title("{$c->periodo()} cerrado")
                    ->body(((float) $c->resultado >= 0 ? 'Utilidad' : 'Pérdida').' de $'.number_format(abs((float) $c->resultado), 0, ',', '.')
                        .'. Si algo quedó mal, «Anular» reabre el periodo.')
                    ->success()->persistent()->send();
            });
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => CierreContable::query()->where('linea_negocio', LineaNegocio::Dropi->value)->with('autor:id,name'))
            ->columns([
                TextColumn::make('id')->label('#'),
                TextColumn::make('periodo')->label('Periodo')->state(fn (CierreContable $record) => $record->periodo())
                    ->description(fn (CierreContable $record) => $record->desde->format('d/m/Y').' a '.$record->hasta->format('d/m/Y')),
                TextColumn::make('ingresos')->money('COP')->alignEnd(),
                TextColumn::make('costos')->money('COP')->alignEnd(),
                TextColumn::make('gastos')->money('COP')->alignEnd(),
                TextColumn::make('resultado')->label('Utilidad / pérdida')->money('COP')->alignEnd()->weight('bold')
                    ->color(fn ($state) => (float) $state >= 0 ? 'success' : 'danger'),
                TextColumn::make('autor.name')->label('Cerró')
                    ->description(fn (CierreContable $record) => $record->created_at?->timezone('America/Bogota')->format('d/m/Y g:i a')),
                TextColumn::make('estado')->badge()
                    ->state(fn (CierreContable $record) => $record->anulado_at ? 'Anulado' : 'Vigente')
                    ->color(fn ($state) => $state === 'Anulado' ? 'danger' : 'success')
                    ->tooltip(fn (CierreContable $record) => $record->motivo_anulacion),
            ])
            ->defaultSort('desde', 'desc')
            ->recordActions([
                Action::make('anular')->label('Anular')->icon('heroicon-o-lock-open')->color('danger')
                    ->visible(fn (CierreContable $record) => ! $record->anulado_at)
                    ->modalDescription('El asiento de cierre sale del balance y el periodo vuelve a quedar abierto. Se puede cerrar otra vez.')
                    ->schema([Textarea::make('motivo')->label('¿Por qué se anula?')->required()->minLength(10)->maxLength(500)])
                    ->action(function (CierreContable $record, array $data) {
                        try {
                            CerrarPeriodo::anular($record, auth()->user(), $data['motivo']);
                        } catch (PasoNoPermitido $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }
                        Notification::make()->title("Cierre de {$record->periodo()} anulado · el periodo quedó abierto")->success()->send();
                    }),
            ])
            ->emptyStateHeading('Todavía no se ha cerrado ningún periodo de Dropi');
    }
}
