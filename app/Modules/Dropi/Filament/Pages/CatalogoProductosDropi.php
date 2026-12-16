<?php

namespace App\Modules\Dropi\Filament\Pages;

use App\Auth\Permisos;
use App\Modules\Dropi\Filament\Concerns\ConCatalogoClientes;
use App\Modules\Dropi\Filament\Support\ProductoSoloErpForm;
use App\Modules\Dropi\Models\Producto;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * «Buscar producto» (27-nov-2026, antes «Catálogo de productos»): el lugar donde
 * cualquiera encuentra un producto —por nombre del ERP, referencia, código de
 * barras o nombre en Dropi— y saca sus etiquetas. Lo de Dropi que todavía no está
 * vinculado sale arriba, con cómo vincularlo.
 *
 * «Catálogo de productos» DENTRO del panel de Dropi (23-nov-2026).
 *
 * El menú llevaba al catálogo del ERP (/app/catalogo/productos) y la clienta
 * terminaba en el ERP principal: «que no se me vaya al ERP». Acá es sólo de
 * consulta (referencia, nombre, costo, stock); el producto se sigue creando y
 * editando donde siempre.
 */
class CatalogoProductosDropi extends Page implements HasTable
{
    use ConCatalogoClientes, InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-book-open';

    protected static ?string $navigationLabel = 'Buscar producto';

    protected static string|\UnitEnum|null $navigationGroup = 'Productos';

    protected static ?int $navigationSort = 0;

    protected static ?string $title = 'Buscar producto';

    protected static ?string $slug = 'catalogo-productos';

    protected string $view = 'dropi.pages.tabla-dropi';

    /** El catálogo para clientes también aquí (2-dic-2026, Samuel: «donde aparece Catálogo de productos»). */
    protected function getHeaderActions(): array
    {
        return [
            // Lo que se vende por bodega y no por Dropi (audio del 16-dic-2026).
            \Filament\Actions\Action::make('nuevoSoloErp')
                ->label('Producto nuevo (sólo ERP)')
                ->icon('heroicon-o-plus')
                ->visible(fn () => ProductoSoloErpForm::puede())
                ->modalHeading(ProductoSoloErpForm::TITULO)
                ->modalDescription('Para lo que se vende por bodega y no por Dropi. Nace sin stock: entra al recibir la compra.')
                ->modalSubmitActionLabel('Crear producto')
                ->schema(ProductoSoloErpForm::campos())
                ->action(function (array $data) {
                    $p = ProductoSoloErpForm::crear($data);
                    \Filament\Notifications\Notification::make()->success()->title("«{$p->nombre}» creado")
                        ->body("Referencia {$p->referencia}. El stock entra con la orden de compra.")->send();
                }),
            $this->armarCatalogoClientesAccion(),
            // Reunión con Laida, 9-dic, punto 14: todo el inventario con su precio de Dropi y el sugerido.
            \Filament\Actions\Action::make('informePrecios')
                ->label('Informe de precios (Excel)')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(function () {
                    $servicio = app(\App\Modules\Dropi\Services\InformePreciosDropi::class);

                    return response()->download($servicio->excel($servicio->generar()), 'informe-precios-'.now('America/Bogota')->format('Y-m-d').'.xlsx')
                        ->deleteFileAfterSend();
                }),
        ];
    }

    public static function canAccess(): bool
    {
        return Permisos::puede(auth()->user(), 'productos') || Permisos::puede(auth()->user(), 'dropi_productos');
    }

    /** La vista compartida de tablas pinta tarjetas si hay resumen. */
    public function resumen(): array
    {
        return [];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => Producto::query()->with(['categoriaMaestra:id,nombre', 'imagenes', 'referenciasAlternas']))
            ->columns([
                // La foto, de Dropi si el ERP no tiene una (3-dic-2026, FotosDropi).
                \Filament\Tables\Columns\ViewColumn::make('foto')->label('')->view('dropi.columns.foto-producto'),
                TextColumn::make('referencia')->label('Referencia')->searchable()->sortable()->weight('bold')->copyable()
                    ->description(fn (Producto $record) => $record->referenciasAlternas->isNotEmpty()
                        ? 'También: ' . $record->referenciasAlternas->pluck('referencia')->implode(', ') : null),
                // También por el nombre que tiene en Dropi (27-nov-2026: en bodega buscaban
                //   «abejita» y en el ERP se llama «ABEJA BAILARINA»). Debajo, ese nombre.
                TextColumn::make('nombre')->label('Nombre')->limit(45)->tooltip(fn (Producto $record) => $record->nombre)
                    ->searchable(query: fn (Builder $query, string $search) => $query->where(fn (Builder $q) => $q
                        ->where('nombre', 'like', "%{$search}%")
                        ->orWhereIn('id', self::idsPorNombreEnDropi($search))
                        ->orWhereIn('id', self::idsPorCatalogoDropi($search))
                        ->orWhereIn('id', self::idsPorCodigo($search))
                        ->orWhereIn('id', self::idsPorOtraReferencia($search))))
                    ->description(fn (Producto $record) => $this->nombreEnDropi($record)),
                TextColumn::make('categoriaMaestra.nombre')->label('Categoría')->badge()->toggleable(),
                // 29-nov-2026 (Samuel): aquí sólo los precios que trae Dropi. El
                //   costo no viene de Dropi; sigue en la ficha del producto.
                // Por unidad del ERP, desde la foto del catálogo (SincronizarPreciosDropi).
                TextColumn::make('precio_dropi')->label('Precio dropshipper')->money('COP')->alignEnd()->sortable()->placeholder('—'),
                TextColumn::make('precio_sugerido_dropi')->label('Sugerido')->money('COP')->alignEnd()->sortable()->placeholder('—')->toggleable(),
                TextColumn::make('stock')->label('Stock')->alignEnd()
                    ->state(fn (Producto $record) => $record->stockEn()),
                TextColumn::make('dropi_sku')->label('En Dropi')->toggleable()
                    ->placeholder(fn (Producto $record) => $record->solo_erp ? 'Sólo ERP' : '—'),
            ])
            ->filters([
                TernaryFilter::make('activo')->label('Activos')->default(true),
                TernaryFilter::make('en_dropi')->label('Vinculado con Dropi')
                    ->queries(
                        true: fn ($q) => $q->whereNotNull('dropi_sku'),
                        false: fn ($q) => $q->whereNull('dropi_sku'),
                    ),
                TernaryFilter::make('solo_erp')->label('Sólo ERP'),
            ])
            // Producto creado en el ERP → también en Dropi, y quedan conectados.
            ->recordActions([
                // Escoger cuáles etiquetas y cuántas de cada una (reunión con la señora Lahida, 24-nov-2026).
                \App\Modules\Dropi\Filament\Support\ImprimirEtiquetasAccion::make()->label('Etiquetas'),
                // Otras referencias con que se conoce el producto (5-dic-2026: «como en el
                //   sistema anterior», varias referencias para un mismo producto).
                \Filament\Actions\Action::make('referencias')->label('Referencias')->icon('heroicon-o-tag')
                    ->visible(fn () => Permisos::puede(auth()->user(), 'dropi_productos'))
                    ->modalHeading(fn (Producto $record) => "Referencias de {$record->nombre}")
                    ->modalDescription(fn (Producto $record) => "La principal es {$record->referencia}. Con cualquiera de estas también se encuentra el producto, se lee con la pistola al empacar y suma en el Excel de carga.")
                    ->fillForm(fn (Producto $record) => ['referencias' => $record->referenciasAlternas()->orderBy('id')->get()
                        ->map(fn ($r) => ['id' => $r->id, 'referencia' => $r->referencia, 'motivo' => $r->motivo])->all()])
                    ->schema([
                        \Filament\Forms\Components\Repeater::make('referencias')->label('Otras referencias')
                            ->schema([
                                \Filament\Forms\Components\Hidden::make('id'),
                                \Filament\Forms\Components\TextInput::make('referencia')->label('Referencia')->required()->maxLength(100)->distinct()
                                    ->rules([fn (Producto $record) => function (string $attribute, $value, \Closure $fail) use ($record) {
                                        if ($error = self::errorOtraReferencia((string) $value, $record)) {
                                            $fail($error);
                                        }
                                    }]),
                                \Filament\Forms\Components\TextInput::make('motivo')->label('De dónde sale')->maxLength(200)->placeholder('Ej: la del sistema anterior, la del proveedor'),
                            ])
                            ->columns(2)->defaultItems(0)->addActionLabel('Agregar otra referencia'),
                    ])
                    ->action(function (Producto $record, array $data) {
                        self::guardarOtrasReferencias($record, $data['referencias'] ?? [], auth()->id());
                        \Filament\Notifications\Notification::make()->success()->title('Referencias guardadas')->send();
                    }),
                \Filament\Actions\Action::make('soloErp')
                    ->label(fn (Producto $record) => $record->solo_erp ? 'Quitar «Sólo ERP»' : 'Marcar «Sólo ERP»')->icon('heroicon-o-building-storefront')->color('gray')
                    ->visible(fn (Producto $record) => ! $record->dropi_sku && Permisos::puede(auth()->user(), 'dropi_productos'))
                    ->requiresConfirmation()
                    ->modalDescription(fn (Producto $record) => $record->solo_erp
                        ? 'Vuelve a salir entre los que faltan por crear en Dropi. No se crea allá solo.'
                        : 'Se sigue comprando y facturando igual, y deja de salir entre los que faltan por crear en Dropi.')
                    ->action(fn (Producto $record) => $record->update(['solo_erp' => ! $record->solo_erp])),
                \Filament\Actions\Action::make('crearEnDropi')->label('Crear en Dropi')->icon('heroicon-o-arrow-up-tray')
                    ->visible(fn (Producto $record) => ! $record->dropi_sku && ! $record->solo_erp && Permisos::puede(auth()->user(), 'dropi_productos'))
                    ->requiresConfirmation()
                    ->modalDescription('Abre la carga a Dropi con el nombre y la referencia de este producto. Ahí se completan precio, categoría y medidas; al crearse en Dropi queda conectado con esta ficha.')
                    ->action(function (Producto $record, $livewire) {
                        $resp = app(\App\Http\Controllers\App\DropiCargaProductosController::class)->desdeErp($record);
                        $livewire->redirect($resp->getTargetUrl());
                    }),
            ])
            ->defaultSort('referencia')
            ->searchPlaceholder('Nombre, referencia, código de barras o nombre en Dropi')
            // Lo de Dropi sin vincular que coincide con la búsqueda, arriba de la tabla.
            ->header(fn () => ($b = trim((string) $this->getTableSearch())) !== ''
                ? view('dropi.pages.partials.buscar-sin-vincular', [
                    'buscar' => $b,
                    'coincidencias' => self::sinVincularEnDropi($b),
                    'puedeVincular' => ProductosDeDropi::canAccess(),
                ])
                : null)
            ->emptyStateHeading(fn () => ($b = trim((string) $this->getTableSearch())) !== '' ? "No encontramos «{$b}» en el ERP" : 'No hay productos')
            ->emptyStateDescription(fn () => trim((string) $this->getTableSearch()) !== ''
                ? 'Prueba con la referencia, el código de barras o parte del nombre. Si es de Dropi y no está vinculado, sale arriba.'
                : null);
    }

    /**
     * Productos del ERP vinculados a algo del catálogo de Dropi con ese nombre,
     * SKU o código: por el id de Dropi del producto o por las llaves de sus
     * variaciones.
     *
     * Busca en la última lectura y en el índice (7-dic-2026): la lectura sólo
     * trae lo que tiene stock en Dropi, y lo que está en cero también se busca
     * por su SKU de Dropi (ver CatalogoDropi::INDICE).
     *
     * @return list<int>
     */
    public static function idsPorCatalogoDropi(string $search): array
    {
        $t = mb_strtolower(trim($search));
        if (mb_strlen($t) < 3) {
            return [];
        }
        $catalogo = app(\App\Modules\Dropi\Services\CatalogoDropi::class);
        // Mismo producto en las dos: manda la lectura. El índice guarda las llaves como texto.
        $productos = collect($catalogo->indice())
            ->map(fn ($p) => $p + ['llaves' => []])
            ->keyBy('id')
            ->replace(collect($catalogo->foto()['productos'] ?? [])
                ->map(fn ($p) => ['llaves' => array_column($p['llaves'] ?? [], 'llave')] + $p)
                ->keyBy('id'));
        $coinciden = $productos
            ->filter(fn ($p) => str_contains(mb_strtolower($p['nombre'] . ' ' . ($p['sku'] ?? '') . ' ' . $p['id']), $t));
        if ($coinciden->isEmpty()) {
            return [];
        }
        $llaves = $coinciden->flatMap(fn ($p) => $p['llaves'])->all();

        return Producto::query()->whereIn('dropi_sku', $coinciden->pluck('id')->map(fn ($id) => (string) $id))->pluck('id')
            ->merge(DB::table('dropi_vinculos_producto as v')->leftJoin('producto_variantes as pv', 'pv.id', '=', 'v.variante_id')
                ->whereIn('v.sku_dropi', $llaves)->selectRaw('COALESCE(v.producto_id, pv.producto_id) as id')->pluck('id'))
            ->filter()->unique()->values()->all();
    }

    /**
     * Por el código de barras de una variante o el código corto de la etiqueta
     * (27-nov-2026: «que se pueda pistolear para encontrarlo»).
     *
     * @return list<int>
     */
    public static function idsPorCodigo(string $search): array
    {
        $codigo = strtoupper(trim($search));
        $ids = \App\Modules\Dropi\Models\ProductoVariante::where('codigo_barras', $codigo)->pluck('producto_id');
        if ($corto = \App\Support\CodigoCortoEtiqueta::leer($codigo)) {
            $ids->push($corto['tipo'] === 'producto'
                ? $corto['id']
                : \App\Modules\Dropi\Models\ProductoVariante::whereKey($corto['id'])->value('producto_id'));
        }

        return $ids->filter()->unique()->values()->all();
    }

    /** Por qué una referencia no puede ser otra referencia de este producto, o null si puede. */
    public static function errorOtraReferencia(string $referencia, Producto $producto): ?string
    {
        $referencia = trim($referencia);
        if ($referencia === '') {
            return null;
        }
        if (mb_strtolower($referencia) === mb_strtolower((string) $producto->referencia)) {
            return 'Esa ya es la referencia principal de este producto.';
        }
        $dueno = Producto::buscarPorReferencia($referencia);

        return $dueno && $dueno->id !== $producto->id
            ? "«{$referencia}» ya es del producto {$dueno->nombre} ({$dueno->referencia})."
            : null;
    }

    /**
     * Deja al producto con exactamente estas otras referencias: borra las que se
     * quitaron, corrige las que cambiaron y crea las nuevas.
     *
     * @param  list<array{id?: int|string|null, referencia: string, motivo?: ?string}>  $filas
     */
    public static function guardarOtrasReferencias(Producto $producto, array $filas, ?int $userId): void
    {
        DB::transaction(function () use ($producto, $filas, $userId) {
            $quedan = collect($filas)->pluck('id')->filter()->map(fn ($id) => (int) $id);
            // Primero se borran: así una referencia puede pasar de una fila a otra.
            $producto->referenciasAlternas()->whereNotIn('id', $quedan)->get()->each->delete();

            foreach ($filas as $f) {
                $datos = ['referencia' => trim((string) $f['referencia']), 'motivo' => ($f['motivo'] ?? null) ?: null];
                $existente = ! empty($f['id']) ? $producto->referenciasAlternas()->whereKey((int) $f['id'])->first() : null;
                $existente
                    ? $existente->update($datos)
                    : $producto->referenciasAlternas()->create($datos + ['creado_por' => $userId]);
            }
        });
    }

    /**
     * Por las otras referencias del producto (5-dic-2026: «como en el sistema
     * anterior», un producto con hasta 3 referencias; ver ProductoReferencia).
     */
    public static function idsPorOtraReferencia(string $search): \Illuminate\Database\Query\Builder
    {
        return \Illuminate\Support\Facades\DB::table('producto_referencias')
            ->select('producto_id')
            ->where('referencia', 'like', '%' . trim($search) . '%');
    }

    /**
     * Lo del catálogo de Dropi que coincide con la búsqueda y todavía no está (del
     * todo) vinculado: el ERP no lo encuentra porque no sabe qué es.
     *
     * @return list<array{nombre:string, codigo:string, vinculo:string, faltan:int, total:int}>
     */
    public static function sinVincularEnDropi(string $search): array
    {
        $t = mb_strtolower(trim($search));
        if (mb_strlen($t) < 3) {
            return [];
        }

        return collect(app(\App\Modules\Dropi\Services\CatalogoDropi::class)->misProductos()['productos'] ?? [])
            ->filter(fn ($p) => $p['vinculo'] !== 'si' && str_contains(mb_strtolower($p['nombre'] . ' ' . ($p['sku'] ?? '') . ' ' . $p['id']), $t))
            ->take(5)
            ->map(fn ($p) => [
                'nombre' => (string) $p['nombre'],
                'codigo' => (string) ($p['variaciones'][0]['llave'] ?? $p['id']),
                'vinculo' => $p['vinculo'],
                'faltan' => collect($p['variaciones'])->where('vinculado', false)->count(),
                'total' => count($p['variaciones']),
            ])->values()->all();
    }

    /** Las etiquetas armadas, a la vista con «Imprimir» (ver ImprimirEtiquetasAccion). */
    public function verEtiquetasAction(): \Filament\Actions\Action
    {
        return \App\Modules\Dropi\Filament\Support\ImprimirEtiquetasAccion::vistaPrevia();
    }

    /** @var array<int, string>|null producto del ERP => sus nombres en Dropi */
    private ?array $nombresEnDropi = null;

    /**
     * Los productos del ERP vinculados a algo de Dropi con ese nombre: directo
     * (producto agregado) o por una de sus variantes.
     *
     * @return \Illuminate\Database\Query\Builder ids de productos
     */
    public static function idsPorNombreEnDropi(string $search): \Illuminate\Database\Query\Builder
    {
        return DB::table('dropi_vinculos_producto as v')
            ->leftJoin('producto_variantes as pv', 'pv.id', '=', 'v.variante_id')
            ->where('v.producto_nombre', 'like', "%{$search}%")
            ->selectRaw('COALESCE(v.producto_id, pv.producto_id)');
    }

    /** «En Dropi: …» cuando el nombre allá no es el mismo del ERP. */
    public function nombreEnDropi(Producto $p): ?string
    {
        $this->nombresEnDropi ??= DB::table('dropi_vinculos_producto as v')
            ->leftJoin('producto_variantes as pv', 'pv.id', '=', 'v.variante_id')
            ->whereNotNull('v.producto_nombre')
            ->selectRaw('COALESCE(v.producto_id, pv.producto_id) as producto, v.producto_nombre as nombre')
            ->get()
            ->groupBy('producto')
            ->map(fn ($g) => $g->pluck('nombre')->unique()->implode(' · '))
            ->all();

        $nombre = $this->nombresEnDropi[$p->id] ?? null;

        return $nombre && mb_strtolower(trim($nombre)) !== mb_strtolower(trim((string) $p->nombre)) ? 'En Dropi: ' . $nombre : null;
    }
}
