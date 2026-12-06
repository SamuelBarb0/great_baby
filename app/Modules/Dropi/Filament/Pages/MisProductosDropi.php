<?php

namespace App\Modules\Dropi\Filament\Pages;

use App\Auth\Permisos;
use App\Modules\Dropi\Clients\DropiWebClient;
use App\Modules\Dropi\Filament\Concerns\ConCatalogoClientes;
use App\Modules\Dropi\Filament\Support\ArmarComboAccion;
use App\Modules\Dropi\Services\CatalogoDropi;
use App\Modules\Dropi\Services\CombosDropi;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\HtmlString;

/**
 * «Mis productos en Dropi»: el catálogo propio tal como está en Dropi (precios,
 * stock, variaciones; sin fotos: Great Baby no puede subir las suyas a Dropi) y si cada uno ya está vinculado al ERP.
 *
 * Sólo lee la foto que deja «Leer de Dropi» (en «Vincular con el ERP»): no
 * llama a Dropi al abrirse, así que carga al instante.
 */
class MisProductosDropi extends Page
{
    use ConCatalogoClientes;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-squares-2x2';

    protected static ?string $navigationLabel = 'Mis productos en Dropi';

    protected static string|\UnitEnum|null $navigationGroup = 'Productos';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'Mis productos en Dropi';

    protected static ?string $slug = 'mis-productos-dropi';

    protected string $view = 'dropi.pages.mis-productos-dropi';

    public string $buscar = '';

    /** todos | con_stock | sin_stock | variables | sin_vincular */
    public string $filtro = 'todos';

    public const POR_PAGINA = 48;

    public int $mostrar = self::POR_PAGINA;

    public const FILTROS = [
        'todos' => 'Todos',
        'con_stock' => 'Con stock',
        'sin_stock' => 'Sin stock',
        'variables' => 'Con variaciones',
        'sin_vincular' => 'Sin vincular al ERP',
    ];

    /** Formulario de Dropi para crear un producto (la API oficial no crea productos). */
    public const URL_CREAR_EN_DROPI = 'https://app.dropi.co/dashboard/products/add';

    /**
     * «Crear producto en Dropi» arriba de la página. Es un enlace: el script de
     * AdminPanelProvider lo abre en una ventana al lado del panel.
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('crearEnDropi')
                ->label('Crear producto en Dropi')
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->url(self::URL_CREAR_EN_DROPI, shouldOpenInNewTab: true)
                ->visible(fn (): bool => (bool) (\App\Auth\MenuApp::permisos(auth()->user())['dropi'] ?? false)),
            // Antes abría la «Carga masiva» de Dropi (plantilla de Excel), que no
            // aplica los cambios: ahora la carga del ERP, que sí, y los verifica.
            Action::make('cargaMasivaEnDropi')
                ->label('Cargar productos y stock (Excel)')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->tooltip('Sube el Excel de inventario: vista previa, crea los productos que faltan y carga el stock en Dropi, verificando cada fila.')
                ->url('/app/dropi/carga-productos')
                ->visible(fn (): bool => \App\Auth\Permisos::puede(auth()->user(), 'dropi_productos')),
            // Catálogo para la gente que no es dropshipper (2-dic-2026): PDF con el
            //   precio sugerido y un ZIP con las fotos, armados en segundo plano.
            $this->armarCatalogoClientesAccion(),
            $this->stockCombosAccion(),
        ];
    }

    /**
     * «Stock de combos a Dropi» (5-dic-2026): cada combo armado con piezas queda
     * en Dropi con lo que alcanzan sus piezas en el ERP (la que menos hay manda),
     * restando lo que piden los pedidos sin empacar. Muestra antes qué cambia.
     */
    protected function stockCombosAccion(): Action
    {
        return Action::make('stockCombos')
            ->label('Stock de combos a Dropi')
            ->icon('heroicon-o-puzzle-piece')
            ->color('gray')
            ->visible(fn (): bool => Permisos::puede(auth()->user(), 'dropi_productos'))
            ->modalHeading('Stock de combos a Dropi')
            ->modalDescription('Cada combo queda con lo que alcanzan sus piezas en el ERP: la pieza que menos hay manda (500, 300 y 200 dan 200 combos), menos lo que piden los pedidos sin empacar. «En Dropi» es de la última lectura; al confirmar se relee el stock vivo y se manda la diferencia.')
            ->modalSubmitActionLabel('Actualizar en Dropi')
            ->modalContent(fn () => new HtmlString(self::tablaStockCombos(app(CombosDropi::class)->plan($this->catalogo))))
            ->action(function () {
                $r = app(CombosDropi::class)->aplicarEnDropi($this->catalogo, app(DropiWebClient::class));
                $n = Notification::make()
                    ->title($r['movidos'] ? "Stock de combos actualizado: {$r['movidos']} variación(es) en {$r['productos']} producto(s)" : 'Los combos ya tenían ese stock en Dropi')
                    ->body($r['errores'] ? 'No se pudo: ' . implode(' · ', $r['errores']) : 'Se verá en la próxima lectura de Dropi.');
                ($r['errores'] ? $n->warning() : $n->success())->send();
            });
    }

    /** @param  list<array<string, mixed>>  $filas */
    private static function tablaStockCombos(array $filas): string
    {
        if ($filas === []) {
            return '<p style="color:#9ca3af;">Todavía no hay combos armados. Usa «Armar combo» en la tarjeta del combo.</p>';
        }
        $e = fn ($s) => e((string) $s);
        $html = '<table style="width:100%;font-size:.85rem;border-collapse:collapse;"><thead><tr style="text-align:left;border-bottom:1px solid rgba(148,163,184,.4);">'
            . '<th style="padding:.3rem;">Combo</th><th style="padding:.3rem;">Color</th><th style="padding:.3rem;text-align:right;">En Dropi</th><th style="padding:.3rem;text-align:right;">Con las piezas</th></tr></thead><tbody>';
        foreach ($filas as $f) {
            $cambia = (int) $f['en_dropi'] !== (int) $f['calculado'];
            $html .= '<tr style="border-bottom:1px solid rgba(148,163,184,.15);' . ($cambia ? 'font-weight:700;' : 'opacity:.7;') . '">'
                . '<td style="padding:.3rem;">' . $e($f['nombre']) . '</td>'
                . '<td style="padding:.3rem;">' . $e($f['variacion'] ?? '—') . '</td>'
                . '<td style="padding:.3rem;text-align:right;">' . (int) $f['en_dropi'] . '</td>'
                . '<td style="padding:.3rem;text-align:right;">' . (int) $f['calculado'] . ($cambia ? ' ←' : '') . '</td></tr>';
        }

        return $html . '</tbody></table>';
    }

    /** «Armar combo» de la tarjeta (argumento `producto` = id de Dropi). */
    public function armarComboAction(): Action
    {
        return ArmarComboAccion::make();
    }

    /**
     * Formulario de edición de Dropi para un producto. Es la misma ruta a la que
     * manda su propia lista de productos (`/dashboard/products/edit?id=`, leído
     * del bundle de app.dropi.co el 7-nov); la API oficial no edita productos.
     */
    public static function urlEditarEnDropi(int $id): string
    {
        return 'https://app.dropi.co/dashboard/products/edit?id=' . $id;
    }

    /** El selector de etiquetas, para el producto del ERP con que está vinculado (`producto`). */
    public function imprimirEtiquetasAction(): Action
    {
        return \App\Modules\Dropi\Filament\Support\ImprimirEtiquetasAccion::make();
    }

    /** Las etiquetas armadas, a la vista con «Imprimir» (ver ImprimirEtiquetasAccion). */
    public function verEtiquetasAction(): \Filament\Actions\Action
    {
        return \App\Modules\Dropi\Filament\Support\ImprimirEtiquetasAccion::vistaPrevia();
    }

    /**
     * El producto del ERP con que está vinculado uno de Dropi, si es uno solo.
     * Si sus variaciones apuntan a varios, el botón imprime como antes: una
     * etiqueta por variación vinculada.
     */
    public static function productoErp(array $p): ?int
    {
        $ids = array_values(array_unique(array_filter(array_column($p['variaciones'], 'producto_erp'))));

        return count($ids) === 1 ? (int) $ids[0] : null;
    }

    public static function canAccess(): bool
    {
        // Antes era `esAracely()`: un rol de Dropi creado en Roles no podía
        //   ver su propio catálogo. La casilla manda.
        return Permisos::puede(auth()->user(), 'dropi_mis_productos');
    }

    public function updatedBuscar(): void
    {
        $this->mostrar = self::POR_PAGINA;
    }

    public function updatedFiltro(): void
    {
        $this->mostrar = self::POR_PAGINA;
    }

    public function verMas(): void
    {
        $this->mostrar += self::POR_PAGINA;
    }

    public function getCatalogoProperty(): array
    {
        return app(CatalogoDropi::class)->misProductos();
    }

    public function getProductosProperty(): array
    {
        $t = mb_strtolower(trim($this->buscar));

        return array_values(array_filter($this->catalogo['productos'], function (array $p) use ($t) {
            $pasa = match ($this->filtro) {
                'con_stock' => $p['stock'] > 0,
                'sin_stock' => $p['stock'] <= 0,
                'variables' => count($p['variaciones']) > 1 || $p['tipo'] === 'VARIABLE',
                'sin_vincular' => $p['vinculo'] !== 'si',
                default => true,
            };
            if (! $pasa) {
                return false;
            }
            if ($t === '') {
                return true;
            }

            return str_contains(mb_strtolower($p['nombre'] . ' ' . $p['sku'] . ' ' . $p['id'] . ' ' . implode(' ', $p['categorias'])), $t)
                || collect($p['variaciones'])->contains(fn ($v) => str_contains(mb_strtolower((string) $v['variacion']), $t));
        }));
    }
}
