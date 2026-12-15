<?php

namespace App\Modules\Dropi\Filament\Pages;

use App\Auth\Permisos;
use App\Models\User;
use App\Modules\Dropi\Enums\CategoriaUbicacion;
use App\Modules\Dropi\Filament\Support\PaginaTablaDropi;
use App\Modules\Dropi\Models\DropiSalidaPendiente;
use App\Modules\Dropi\Services\SalidaInventarioDropi;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * «Salió sin descontar» (15-dic-2026): lo que se fue en un paquete sin bajar del
 * inventario porque el ERP no tenía saldo. 675 celulares salieron así mientras
 * las 1.460 unidades estaban recibidas en una bodega que no es de venta.
 *
 * Una persona decide por producto: descontarlo, o cerrarlo porque un conteo
 * posterior ya lo tuvo en cuenta. Nada se descuenta solo.
 */
class SalioSinDescontarDropi extends PaginaTablaDropi
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static ?string $navigationLabel = 'Salió sin descontar';

    protected static string|\UnitEnum|null $navigationGroup = 'Productos';

    protected static ?int $navigationSort = 6;

    protected static ?string $title = 'Salió sin descontar';

    protected static ?string $slug = 'salio-sin-descontar';

    protected ?string $subheading = 'Paquetes que salieron cuando el ERP no tenía saldo de ese producto: esas unidades todavía no bajan del inventario.';

    /** @var array<string, Collection> saldo por bodega de cada producto, una sola consulta por fila */
    private array $saldos = [];

    protected static function rutaEnErp(): string
    {
        return '/app/inventario/traslados';
    }

    /** Quien mueve el inventario de Dropi: el mismo permiso de «Traslados». */
    protected static function puedeVer(User $u): bool
    {
        return Permisos::puede($u, 'dropi_traslados');
    }

    public static function unidades(): int
    {
        return (int) DropiSalidaPendiente::abiertas()->sum('cantidad');
    }

    public static function getNavigationBadge(): ?string
    {
        return ($n = self::unidades()) > 0 ? number_format($n, 0, ',', '.') : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => DropiSalidaPendiente::query()
                ->fromSub(
                    // Una fila por color o, sin colores, por producto.
                    DB::table('dropi_salidas_pendientes')->whereNull('resuelta_at')
                        ->selectRaw('MIN(id) AS id, variante_id, MAX(producto_id) AS producto_id, SUM(cantidad) AS cantidad,
                            COUNT(DISTINCT pedido_id) AS pedidos, MIN(salio_at) AS salio_at, MAX(salio_at) AS hasta')
                        ->groupByRaw('variante_id, CASE WHEN variante_id IS NULL THEN producto_id END'),
                    'dropi_salidas_pendientes',
                )
                ->with(['producto:id,referencia,nombre', 'variante:id,producto_id,color_nombre', 'variante.producto:id,referencia,nombre']))
            ->columns([
                TextColumn::make('referencia')->label('Producto')->weight('bold')->wrap()
                    ->state(fn (DropiSalidaPendiente $record) => self::nombre($record))
                    ->description(fn (DropiSalidaPendiente $record) => ($record->variante?->producto ?? $record->producto)?->nombre),
                TextColumn::make('cantidad')->label('Unidades')->numeric()->sortable()->alignEnd(),
                TextColumn::make('pedidos')->label('Pedidos')->numeric()->alignEnd(),
                TextColumn::make('salio_at')->label('Salieron')->timezone('America/Bogota')
                    ->state(fn (DropiSalidaPendiente $record) => $record->salio_at)
                    ->date('d/m/Y')->sortable()
                    ->description(fn (DropiSalidaPendiente $record) => 'hasta el '.\Illuminate\Support\Carbon::parse($record->hasta)->timezone('America/Bogota')->format('d/m/Y')),
                TextColumn::make('motivo')->label('Qué falta')->wrap()
                    ->state(fn (DropiSalidaPendiente $record) => $this->motivo($record)),
            ])
            ->defaultSort('cantidad', 'desc')
            ->recordActions([
                Action::make('guias')->label('Ver guías')->icon('heroicon-o-queue-list')->color('gray')
                    ->modalHeading(fn (DropiSalidaPendiente $record) => 'Guías de '.self::nombre($record))
                    ->modalContent(fn (DropiSalidaPendiente $record) => view('dropi.pages.partials.guias-sin-descontar', [
                        'filas' => DropiSalidaPendiente::abiertas()->delSujeto($record->variante_id, $record->producto_id)
                            ->with('pedido:id,guia,dropi_orden_id,cliente_nombre,estado')->orderByDesc('salio_at')->limit(200)->get(),
                        'total' => (int) $record->pedidos,
                    ]))
                    ->modalSubmitAction(false)->modalCancelActionLabel('Cerrar'),
                Action::make('descontar')->label('Descontar')->icon('heroicon-o-minus-circle')->color('warning')
                    ->visible(fn (DropiSalidaPendiente $record) => $this->enVenta($record) > 0)
                    ->requiresConfirmation()
                    ->modalHeading(fn (DropiSalidaPendiente $record) => 'Descontar '.self::nombre($record))
                    ->modalDescription(fn (DropiSalidaPendiente $record) => 'Bajan '.min($this->enVenta($record), (int) $record->cantidad)
                        ." de {$record->cantidad} unidades. Hoy el ERP dice que hay {$this->enVenta($record)} en venta. "
                        .'Si ya contaste este producto después de que salieron, NO lo descuentes: usa «Ya está contado».')
                    ->modalSubmitActionLabel('Sí, descontar')
                    ->action(function (DropiSalidaPendiente $record) {
                        $n = DB::transaction(fn () => app(SalidaInventarioDropi::class)
                            ->descontarPendientes($record->variante_id, $record->producto_id, (int) auth()->id()));
                        $this->saldos = [];
                        $n > 0
                            ? Notification::make()->title("Bajaron {$n} unidades de ".self::nombre($record))->success()->send()
                            : Notification::make()->title('No se descontó nada')->body('Ya no hay saldo en las bodegas de venta.')->warning()->send();
                    }),
                Action::make('contado')->label('Ya está contado')->icon('heroicon-o-clipboard-document-check')->color('gray')
                    ->requiresConfirmation()
                    ->modalHeading(fn (DropiSalidaPendiente $record) => 'Cerrar '.self::nombre($record).' sin descontar')
                    ->modalDescription(fn (DropiSalidaPendiente $record) => "Sale de esta lista y el inventario no cambia. Úsalo sólo si contaste en bodega después de que salieron estas {$record->cantidad} unidades y el saldo del ERP ya quedó como el conteo.")
                    ->modalSubmitActionLabel('Sí, ya está contado')
                    ->action(function (DropiSalidaPendiente $record) {
                        $n = DB::transaction(function () use ($record) {
                            $filas = DropiSalidaPendiente::abiertas()->delSujeto($record->variante_id, $record->producto_id)->lockForUpdate()->get();
                            $filas->each(fn (DropiSalidaPendiente $p) => $p->resolver(DropiSalidaPendiente::CONTADA, (int) auth()->id()));

                            return (int) $filas->sum('cantidad');
                        });
                        Notification::make()->title("{$n} unidades cerradas sin descontar")->success()->send();
                    }),
            ])
            ->emptyStateIcon('heroicon-o-check-circle')
            ->emptyStateHeading('Todo lo que salió está descontado')
            ->emptyStateDescription('Cuando un paquete salga sin saldo en el ERP, sus unidades aparecen aquí.');
    }

    private static function nombre(DropiSalidaPendiente $r): string
    {
        $ref = ($r->variante?->producto ?? $r->producto)?->referencia ?? 'Producto borrado';

        return $r->variante?->color_nombre ? "{$ref} · {$r->variante->color_nombre}" : $ref;
    }

    /** Dónde está hoy el saldo: es lo que dice por qué no bajó. */
    private function motivo(DropiSalidaPendiente $r): string
    {
        if (($venta = $this->enVenta($r)) > 0) {
            return $venta >= $r->cantidad
                ? "Ya hay saldo: {$venta} en venta. Se puede descontar."
                : "Hay {$venta} en venta: alcanza para una parte.";
        }
        $otras = $this->saldos($r)->where('categoria', '<>', CategoriaUbicacion::Venta->value);
        if ($otras->isNotEmpty()) {
            return 'Está en '.$otras->map(fn ($u) => "«{$u->nombre}» ({$u->saldo})")->implode(', ')
                .', que no es de venta. Trasládalo a un rack de venta y vuelve aquí.';
        }

        return 'El ERP no tiene ninguna unidad: falta recibir la compra o cargar el conteo.';
    }

    private function enVenta(DropiSalidaPendiente $r): int
    {
        // La sede de la que sacaría el descuento, no la suma de todas.
        return (int) $this->saldos($r)->where('categoria', CategoriaUbicacion::Venta->value)->groupBy('sede')->map->sum('saldo')->max();
    }

    private function saldos(DropiSalidaPendiente $r): Collection
    {
        return $this->saldos["{$r->variante_id}|{$r->producto_id}"] ??= DB::table('inventario_movimientos as m')
            ->join('inventario_ubicaciones as u', 'u.id', '=', 'm.ubicacion_id')
            ->whereNull('m.deleted_at')->where('u.activa', true)->where('u.codigo', 'not like', 'SIIGO-%')
            ->when($r->variante_id, fn ($q) => $q->where('m.variante_id', $r->variante_id),
                fn ($q) => $q->where('m.producto_id', $r->producto_id)->whereNull('m.variante_id'))
            ->groupBy('u.id', 'u.nombre', 'u.categoria', 'u.bodega_id')
            ->havingRaw('SUM(m.cantidad) > 0')
            ->get([DB::raw('COALESCE(u.bodega_id, u.id) AS sede'), 'u.nombre', 'u.categoria', DB::raw('CAST(SUM(m.cantidad) AS SIGNED) AS saldo')]);
    }
}
