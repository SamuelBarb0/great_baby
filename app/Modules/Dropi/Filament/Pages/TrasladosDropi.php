<?php

namespace App\Modules\Dropi\Filament\Pages;

use App\Auth\Permisos;
use App\Models\User;
use App\Modules\Dropi\Filament\Support\PaginaTablaDropi;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Services\TrasladosDropi as Servicio;
use App\Modules\Inventario\Enums\EstadoTraslado;
use App\Modules\Inventario\Models\Traslado;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * «Traslados» del panel de Dropi (reunión con Laida y Ara, 9-dic-2026).
 *
 * Mover mercancía de un rack a otro, o traerla del espacio de Ara en la
 * bodega grande. Lo que sale de una bodega con encargado queda esperando su
 * aprobación; el resto se hace de una. Las reglas viven en el servicio
 * `TrasladosDropi` y en `EjecutarTraslado`: esta pantalla sólo las muestra.
 */
class TrasladosDropi extends PaginaTablaDropi
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static ?string $navigationLabel = 'Traslados';

    protected static string|\UnitEnum|null $navigationGroup = 'Productos';

    protected static ?int $navigationSort = 5;

    protected static ?string $title = 'Traslados entre racks y bodegas';

    protected static ?string $slug = 'traslados-dropi';

    protected static function rutaEnErp(): string
    {
        return '/app/inventario/traslados';
    }

    protected static function puedeVer(User $u): bool
    {
        return Permisos::puede($u, 'dropi_traslados');
    }

    /** «R3-S2-N1 · Bodega 1 → Rack 3 · Sección 2 · Nivel 1», para escoger origen y destino. */
    public static function opcionesUbicacion(): array
    {
        return InventarioUbicacion::query()->with('bodega:id,nombre')->where('activa', true)
            ->where('codigo', 'not like', 'SIIGO-%')
            ->orderByRaw('COALESCE(bodega_id, id), bodega_id IS NOT NULL, codigo')
            ->get()
            ->mapWithKeys(fn (InventarioUbicacion $u) => [$u->id => self::etiquetaUbicacion($u)])
            ->all();
    }

    public static function etiquetaUbicacion(?InventarioUbicacion $u): string
    {
        if (! $u) {
            return '—';
        }
        $venta = $u->disponible_para_venta ? '' : ' (no vendible)';

        return "{$u->codigo} · {$u->rutaCompleta()}{$venta}";
    }

    /**
     * Lo que hay en el origen y coincide con lo escrito: «p-12» o «v-34» → «REF · nombre · color (saldo 25)».
     *
     * Sólo lo que tiene saldo ahí: trasladar lo que no está sólo da un error al final.
     */
    public static function buscarEnOrigen(?int $origenId, string $busqueda): array
    {
        if (! $origenId) {
            return [];
        }
        $b = '%'.trim($busqueda).'%';

        // DB::table y no el modelo: el modelo agrega su `deleted_at` con el
        //   nombre de la tabla y no con el alias `m`.
        return DB::table('inventario_movimientos as m')
            ->join('productos as p', 'p.id', '=', 'm.producto_id')
            ->leftJoin('producto_variantes as v', 'v.id', '=', 'm.variante_id')
            ->where('m.ubicacion_id', $origenId)->whereNull('m.deleted_at')
            ->where(fn ($q) => $q->where('p.nombre', 'like', $b)->orWhere('p.referencia', 'like', $b)
                ->orWhere('v.color_nombre', 'like', $b)->orWhere('v.codigo_barras', 'like', $b))
            ->groupBy('m.producto_id', 'm.variante_id', 'p.referencia', 'p.nombre', 'v.color_nombre')
            ->havingRaw('SUM(m.cantidad) > 0')
            ->orderBy('p.referencia')->limit(40)
            ->get([DB::raw('m.producto_id'), DB::raw('m.variante_id'), 'p.referencia', 'p.nombre', DB::raw('v.color_nombre as color'), DB::raw('SUM(m.cantidad) as saldo')])
            ->mapWithKeys(fn ($r) => [
                ($r->variante_id ? "v-{$r->variante_id}" : "p-{$r->producto_id}") => trim("{$r->referencia} · {$r->nombre}".($r->color ? " · {$r->color}" : '')).' (hay '.(int) $r->saldo.')',
            ])->all();
    }

    public static function etiquetaSujeto(?string $sujeto): ?string
    {
        [$tipo, $id] = array_pad(explode('-', (string) $sujeto, 2), 2, null);
        if ($tipo === 'v') {
            $v = \App\Modules\Dropi\Models\ProductoVariante::with('producto:id,referencia,nombre')->find($id);

            return $v ? "{$v->producto?->referencia} · {$v->producto?->nombre} · {$v->color_nombre}" : null;
        }
        $p = \App\Modules\Dropi\Models\Producto::find($id);

        return $p ? "{$p->referencia} · {$p->nombre}" : null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('nuevo')->label('Nuevo traslado')->icon('heroicon-o-plus')
                ->modalWidth('4xl')
                ->modalDescription('De un rack a otro de la misma bodega se mueve de una. Lo que sale de una bodega con encargado (por ejemplo la de don Jorge) espera su aprobación antes de salir.')
                ->schema([
                    Select::make('origen_id')->label('Sale de')->options(fn () => self::opcionesUbicacion())
                        ->searchable()->required()->live(),
                    Select::make('destino_id')->label('Llega a')->options(fn () => self::opcionesUbicacion())
                        ->searchable()->required()->different('origen_id')
                        ->validationMessages(['different' => 'El destino tiene que ser otro lugar.']),
                    Repeater::make('items')->label('Productos')->required()->minItems(1)->maxItems(50)
                        ->schema([
                            Select::make('sujeto')->label('Producto')->required()->searchable()
                                ->helperText('Sólo aparece lo que hay en «Sale de».')
                                ->getSearchResultsUsing(fn (string $search, Get $get) => self::buscarEnOrigen((int) $get('../../origen_id') ?: null, $search))
                                ->getOptionLabelUsing(fn ($value) => self::etiquetaSujeto($value))
                                ->columnSpan(3),
                            TextInput::make('cantidad')->label('Cantidad')->required()->integer()->minValue(1)->maxValue(999999),
                        ])
                        ->columns(4)->defaultItems(1)->addActionLabel('Agregar producto'),
                    Textarea::make('observaciones')->label('Observaciones')->maxLength(500),
                ])
                ->action(function (array $data) {
                    try {
                        $t = app(Servicio::class)->crear((int) $data['origen_id'], (int) $data['destino_id'],
                            array_values($data['items'] ?? []), $data['observaciones'] ?? null, auth()->user());
                    } catch (\InvalidArgumentException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
                        Notification::make()->title('No se hizo el traslado')->body($e->getMessage())->danger()->persistent()->send();

                        return;
                    }
                    Notification::make()->title("Traslado {$t->numero}")->body(self::queSigue($t))->success()->send();
                }),
        ];
    }

    /** Lo que le pasó al traslado, en una frase. */
    public static function queSigue(Traslado $t): string
    {
        return match ($t->estado) {
            EstadoTraslado::Borrador => 'Espera la aprobación del encargado de '.($t->origen?->nombre ?? 'la bodega').'.',
            EstadoTraslado::EnTransito => 'Salió y va en camino: «Recibir» cuando llegue.',
            EstadoTraslado::Recibido => 'Movido: ya está en '.($t->destino?->codigo ?? 'el destino').'.',
            EstadoTraslado::Anulado => 'Anulado.',
        };
    }

    public function table(Table $table): Table
    {
        $avisar = fn (\Throwable $e) => Notification::make()->title('No se pudo')->body($e->getMessage())->danger()->persistent()->send();

        return $table
            ->query(fn () => Traslado::query()->where('motivo', Traslado::MOTIVO_DROPI)
                ->with(['origen.bodega', 'destino.bodega', 'items.producto:id,referencia,nombre', 'items.variante:id,color_nombre', 'solicitante:id,name', 'aprobador:id,name']))
            ->columns([
                TextColumn::make('numero')->label('Traslado')->searchable()->sortable(),
                TextColumn::make('created_at')->label('Fecha')->dateTime('Y-m-d H:i')->sortable(),
                TextColumn::make('origen.codigo')->label('Sale de')->description(fn (Traslado $record) => $record->origen?->bodega?->nombre ?? $record->origen?->nombre),
                TextColumn::make('destino.codigo')->label('Llega a')->description(fn (Traslado $record) => $record->destino?->bodega?->nombre ?? $record->destino?->nombre),
                TextColumn::make('productos')->label('Productos')->wrap()
                    ->state(fn (Traslado $record) => $record->items->map(fn ($i) => (int) $i->cantidad_solicitada.' × '.($i->producto?->referencia ?? '?').($i->variante?->color_nombre ? ' '.$i->variante->color_nombre : ''))->implode(', ')),
                TextColumn::make('solicitante.name')->label('Pidió'),
                TextColumn::make('estado')->badge()
                    ->formatStateUsing(fn (Traslado $record) => $record->estado === EstadoTraslado::Borrador && $record->requiereAprobacionDelOrigen() ? 'Por aprobar' : $record->estado->label())
                    ->color(fn (Traslado $record) => $record->estado === EstadoTraslado::Borrador && $record->requiereAprobacionDelOrigen() ? 'warning' : $record->estado->color())
                    ->description(fn (Traslado $record) => $record->aprobador ? "Aprobó {$record->aprobador->name}" : null),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('estado')->options([
                    'por_aprobar' => 'Por aprobar',
                    ...collect(EstadoTraslado::cases())->mapWithKeys(fn (EstadoTraslado $e) => [$e->value => $e->label()])->all(),
                ])->query(function (Builder $q, array $data) {
                    $v = $data['value'] ?? null;
                    if ($v === 'por_aprobar') {
                        $q->where('estado', EstadoTraslado::Borrador->value)->whereNull('aprobado_at');
                    } elseif ($v) {
                        $q->where('estado', $v);
                    }
                }),
            ])
            ->recordActions([
                Action::make('aprobar')->label('Aprobar')->icon('heroicon-o-check-badge')->color('success')
                    ->visible(fn (Traslado $record) => Servicio::puedeAprobar($record, auth()->user()))
                    ->requiresConfirmation()
                    ->modalDescription('Al aprobar, la mercancía sale de su bodega hacia el destino.')
                    ->action(function (Traslado $record) use ($avisar) {
                        try {
                            $t = app(Servicio::class)->aprobar($record, auth()->user());
                        } catch (\InvalidArgumentException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
                            $avisar($e);

                            return;
                        }
                        Notification::make()->title("Traslado {$t->numero} aprobado")->body(self::queSigue($t))->success()->send();
                    }),
                Action::make('recibir')->label('Recibir')->icon('heroicon-o-inbox-arrow-down')->color('primary')
                    ->visible(fn (Traslado $record) => $record->estado === EstadoTraslado::EnTransito)
                    ->requiresConfirmation()
                    ->modalDescription('Confirme que la mercancía llegó completa al destino.')
                    ->action(function (Traslado $record) use ($avisar) {
                        try {
                            $t = app(Servicio::class)->recibir($record);
                        } catch (\InvalidArgumentException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
                            $avisar($e);

                            return;
                        }
                        Notification::make()->title("Traslado {$t->numero} recibido")->success()->send();
                    }),
                Action::make('anular')
                    ->label(fn (Traslado $record) => $record->estado === EstadoTraslado::Borrador ? 'Rechazar / anular' : 'Anular')
                    ->icon('heroicon-o-x-circle')->color('danger')
                    ->visible(fn (Traslado $record) => $record->estado !== EstadoTraslado::Anulado)
                    ->modalDescription('Si ya se había movido, la mercancía vuelve a donde estaba.')
                    ->schema([Textarea::make('motivo')->label('¿Por qué?')->required()->minLength(5)->maxLength(500)])
                    ->action(function (Traslado $record, array $data) use ($avisar) {
                        try {
                            $t = app(Servicio::class)->anular($record, (string) $data['motivo']);
                        } catch (\InvalidArgumentException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
                            $avisar($e);

                            return;
                        }
                        Notification::make()->title("Traslado {$t->numero} anulado")->success()->send();
                    }),
            ])
            ->emptyStateHeading('Todavía no hay traslados')
            ->emptyStateDescription('«Nuevo traslado» mueve mercancía de un rack a otro o la trae de otra bodega.');
    }
}
