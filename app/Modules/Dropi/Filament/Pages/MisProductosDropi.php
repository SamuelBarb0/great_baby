<?php

namespace App\Modules\Dropi\Filament\Pages;

use App\Auth\Permisos;
use App\Modules\Dropi\Clients\DropiWebClient;
use App\Modules\Dropi\Filament\Concerns\ConCatalogoClientes;
use App\Modules\Dropi\Filament\Support\ArmarComboAccion;
use App\Modules\Dropi\Jobs\CambiarVisibilidadDropiJob;
use App\Modules\Dropi\Services\CatalogoDropi;
use App\Modules\Dropi\Services\CombosDropi;
use App\Modules\Dropi\Services\ConsignacionDropi;
use App\Modules\Dropi\Services\OcultosDropi;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Url;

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

    #[Url]
    public string $buscar = '';

    /** todos | con_stock | sin_stock | ocultos | consignacion | variables | sin_vincular */
    public string $filtro = 'todos';

    public const POR_PAGINA = 48;

    public int $mostrar = self::POR_PAGINA;

    public const FILTROS = [
        'todos' => 'Todos',
        'con_stock' => 'Con stock',
        'sin_stock' => 'Sin stock',
        'ocultos' => 'Ocultos en Dropi',
        'consignacion' => 'Por consignación',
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
            $this->ocultarSinStockAccion(),
            $this->mostrarOcultosAccion(),
            $this->porPedirConsignacionAccion(),
        ];
    }

    /**
     * «Qué pedir a la distribuidora» (reunión 9-dic, punto 5): los productos por
     * consignación con pedidos esperando inventario y cuánto falta en el ERP.
     */
    protected function porPedirConsignacionAccion(): Action
    {
        return Action::make('porPedirConsignacion')
            ->label('Qué pedir a la distribuidora')
            ->icon('heroicon-o-truck')
            ->color('gray')
            ->visible(fn (): bool => Permisos::puede(auth()->user(), 'dropi_productos'))
            ->modalHeading('Qué pedir a la distribuidora')
            ->modalDescription('Productos por consignación con pedidos esperando inventario. Sin la OC recibida esos pedidos no se dejan empacar; al recibirla se liberan solos.')
            ->modalContent(fn () => new HtmlString(self::tablaPorPedir(app(ConsignacionDropi::class)->porPedir())))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Cerrar');
    }

    /** @param  list<array<string, mixed>>  $filas */
    private static function tablaPorPedir(array $filas): string
    {
        if ($filas === []) {
            return '<p style="color:#9ca3af;">No hay pedidos de productos por consignación esperando inventario.</p>';
        }
        $e = fn ($s) => e((string) $s);
        $html = '<table style="width:100%;font-size:.85rem;border-collapse:collapse;"><thead><tr style="text-align:left;border-bottom:1px solid rgba(148,163,184,.4);">'
            . '<th style="padding:.3rem;">Producto</th><th style="padding:.3rem;">Color</th><th style="padding:.3rem;text-align:right;">Pedidos</th>'
            . '<th style="padding:.3rem;text-align:right;">Piden</th><th style="padding:.3rem;text-align:right;">En el ERP</th><th style="padding:.3rem;text-align:right;">Faltan</th><th style="padding:.3rem;text-align:right;">En consignación</th></tr></thead><tbody>';
        foreach ($filas as $f) {
            $html .= '<tr style="border-bottom:1px solid rgba(148,163,184,.15);' . ($f['faltan'] > 0 ? 'font-weight:700;' : 'opacity:.7;') . '">'
                . '<td style="padding:.3rem;">' . $e($f['nombre']) . ' <span style="color:#9ca3af;font-weight:400;">' . $e($f['referencia']) . '</span></td>'
                . '<td style="padding:.3rem;">' . $e($f['color'] ?? '—') . '</td>'
                . '<td style="padding:.3rem;text-align:right;">' . (int) $f['pedidos'] . '</td>'
                . '<td style="padding:.3rem;text-align:right;">' . (int) $f['piden'] . '</td>'
                . '<td style="padding:.3rem;text-align:right;">' . (int) $f['en_erp'] . '</td>'
                . '<td style="padding:.3rem;text-align:right;">' . (int) $f['faltan'] . '</td>'
                . '<td style="padding:.3rem;text-align:right;">' . (int) ($f['en_consignacion'] ?? 0) . '</td></tr>';
        }

        return $html . '</tbody></table>';
    }

    /**
     * «Por consignación» de cada tarjeta (argumento `producto` = id de Dropi):
     * marca o desmarca los productos del ERP con que está vinculado.
     */
    public function marcarConsignacionAction(): Action
    {
        $producto = fn (array $arguments): ?array => collect($this->catalogo['productos'])->firstWhere('id', (int) ($arguments['producto'] ?? 0));

        return Action::make('marcarConsignacion')
            ->visible(fn (): bool => Permisos::puede(auth()->user(), 'dropi_productos'))
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments) => (($producto($arguments)['consignacion'] ?? false) ? 'Quitar «por consignación» · ' : 'Marcar por consignación · ') . ($producto($arguments)['nombre'] ?? ''))
            ->modalDescription(fn (array $arguments) => ($producto($arguments)['consignacion'] ?? false)
                ? 'Vuelve a ser un producto normal: al recibir una compra se suma a Dropi, y su pedido se empaca como los demás.'
                : 'Su stock en Dropi lo pones tú a mano. Un pedido sin stock en el ERP no se deja empacar hasta recibir la OC, y al recibirla no se le suma a Dropi lo que ya pusiste.')
            ->action(function (array $arguments) use ($producto) {
                $p = $producto($arguments);
                abort_unless($p, 404, 'Ese producto ya no está en la lectura de Dropi.');
                $ids = array_values(array_unique(array_filter(array_column($p['variaciones'], 'producto_erp'))));
                if ($ids === []) {
                    Notification::make()->title('Primero vincúlalo con el ERP')->body('La marca va en el producto del ERP con que está vinculado.')->warning()->send();

                    return;
                }
                $marcar = ! $p['consignacion'];
                \App\Modules\Dropi\Models\Producto::whereIn('id', $ids)->get()->each->update(['consignacion' => $marcar]);
                Notification::make()->title(($marcar ? 'Por consignación: ' : 'Ya no es por consignación: ') . $p['nombre'])->success()->send();
            });
    }

    /**
     * «Saldo en consignación» de una tarjeta (audio de Ara, 11-dic-2026): cuántas
     * unidades de cada color tiene la distribuidora. Para lo que Ara ya había
     * puesto a mano en Dropi antes del libro, o para corregirlo. No toca Dropi.
     */
    public function saldoConsignacionAction(): Action
    {
        $producto = fn (array $arguments): ?array => collect($this->catalogo['productos'])->firstWhere('id', (int) ($arguments['producto'] ?? 0));
        $campo = fn (string $llave) => 'saldo_'.str_replace(':', '_', $llave);

        return Action::make('saldoConsignacion')
            ->visible(fn (): bool => Permisos::puede(auth()->user(), 'dropi_productos'))
            ->modalHeading(fn (array $arguments) => 'Saldo en consignación · '.($producto($arguments)['nombre'] ?? ''))
            ->modalDescription('Las unidades que tiene la distribuidora y ya están en Dropi. Escribe cuántas hay hoy de cada una: queda anotado con el motivo y no se cambia nada en Dropi. Cuando llegue su OC, lo recibido sale de aquí.')
            ->schema(function (array $arguments) use ($producto, $campo) {
                $campos = [];
                foreach (self::llavesErp($producto($arguments) ?? ['variaciones' => []]) as $llave => $etiqueta) {
                    $campos[] = \Filament\Forms\Components\TextInput::make($campo($llave))->label($etiqueta)
                        ->numeric()->integer()->minValue(0)->required()
                        ->default(ConsignacionDropi::saldo($llave));
                }
                $campos[] = \Filament\Forms\Components\TextInput::make('nota')->label('Motivo')->required()->minLength(5)->maxLength(200)
                    ->default('Saldo que ya estaba en Dropi');

                return $campos;
            })
            ->modalSubmitActionLabel('Guardar saldo')
            ->action(function (array $arguments, array $data) use ($producto, $campo) {
                $p = $producto($arguments);
                abort_unless($p, 404, 'Ese producto ya no está en la lectura de Dropi.');
                $cambios = 0;
                foreach (array_keys(self::llavesErp($p)) as $llave) {
                    $cambios += abs(ConsignacionDropi::fijarSaldo($llave, (int) ($data[$campo($llave)] ?? 0), (string) $data['nota'], auth()->id()));
                }
                Notification::make()->title($cambios ? 'Saldo en consignación guardado' : 'El saldo ya estaba así')->success()->send();
            });
    }

    /**
     * Las llaves del ERP de un producto de Dropi, con el nombre para mostrar
     * (el color de la variación o el nombre del producto).
     *
     * @return array<string, string>
     */
    public static function llavesErp(array $p): array
    {
        // Varias variaciones de Dropi en una misma ficha sin colores (el caracol:
        //   café y verde en Dropi, uno solo en el ERP) llevan el nombre del producto.
        $porLlave = [];
        foreach ($p['variaciones'] as $v) {
            if (! empty($v['llave_erp'])) {
                $porLlave[$v['llave_erp']][] = trim((string) ($v['variacion'] ?? ''));
            }
        }
        $llaves = [];
        foreach ($porLlave as $llave => $nombres) {
            $llaves[$llave] = (count($nombres) === 1 && $nombres[0] !== '') ? $nombres[0] : (string) ($p['nombre'] ?? 'Producto');
        }

        return $llaves;
    }

    /**
     * Lo de consignación de una tarjeta: unidades en la bodega del ERP y saldo
     * con la distribuidora. Null si no es por consignación ni tiene saldo.
     *
     * @param  array<string, int>  $saldos  ConsignacionDropi::saldos()
     * @return array{bodega: int, consignacion: int}|null
     */
    public static function consignacionDe(array $p, array $saldos): ?array
    {
        $llaves = array_keys(self::llavesErp($p));
        $saldo = array_sum(array_map(fn ($l) => $saldos[$l] ?? 0, $llaves));
        if (! ($p['consignacion'] ?? false) && $saldo === 0) {
            return null;
        }
        $resolver = app(\App\Modules\Dropi\Actions\ResolverEstadoInicial::class);

        return [
            'bodega' => array_sum(array_map(fn ($l) => max(0, $resolver->stockDeLlave($l)), $llaves)),
            'consignacion' => $saldo,
        ];
    }

    /** @return array<string, int> */
    public function getSaldosConsignacionProperty(): array
    {
        return ConsignacionDropi::saldos();
    }

    /**
     * Ocultar y mostrar en Dropi (reunión con Laida y Ara, 9-dic-2026, punto 4):
     * lo que no tiene stock no se borra, porque es el catálogo, pero Ara decide
     * si los dropshippers lo ven. Oculto = privado en Dropi.
     */
    protected function ocultarSinStockAccion(): Action
    {
        return Action::make('ocultarSinStock')
            ->label('Ocultar los sin stock')
            ->icon('heroicon-o-eye-slash')
            ->color('gray')
            ->visible(fn (): bool => Permisos::puede(auth()->user(), 'dropi_productos'))
            ->disabled(fn (): bool => CambiarVisibilidadDropiJob::enCurso())
            ->modalHeading('Ocultar en Dropi los productos sin stock')
            ->modalDescription(fn () => 'Quedan privados en Dropi: los dropshippers dejan de verlos en el catálogo y no se borra nada. Antes de ocultar cada uno se relee su stock en Dropi y, si ya tiene, se deja visible. Cuando le entre mercancía por el ERP se vuelve a mostrar solo. Son ' . count($this->candidatos(true)) . ' producto(s).')
            ->modalSubmitActionLabel('Ocultar en Dropi')
            ->modalContent(fn () => new HtmlString(self::listaNombres($this->candidatos(true))))
            ->action(fn () => $this->iniciarCambio($this->candidatos(true), true));
    }

    /** Solo lo que ocultó el ERP: lo que Ara dejó privado a propósito no se toca. */
    protected function mostrarOcultosAccion(): Action
    {
        return Action::make('mostrarOcultos')
            ->label('Mostrar los que ocultó el ERP')
            ->icon('heroicon-o-eye')
            ->color('gray')
            ->visible(fn (): bool => Permisos::puede(auth()->user(), 'dropi_productos'))
            ->disabled(fn (): bool => CambiarVisibilidadDropiJob::enCurso())
            ->modalHeading('Mostrar en Dropi lo que ocultó el ERP')
            ->modalDescription(fn () => 'Vuelven al catálogo de Dropi, aunque sigan sin stock. Los que estaban privados antes de usar «Ocultar» no se tocan. Son ' . count($this->candidatos(false)) . ' producto(s).')
            ->modalSubmitActionLabel('Mostrar en Dropi')
            ->modalContent(fn () => new HtmlString(self::listaNombres($this->candidatos(false))))
            ->action(fn () => $this->iniciarCambio($this->candidatos(false), false));
    }

    /**
     * Ocultar: visibles en Dropi y sin stock. Mostrar: los que ocultó el ERP y
     * siguen ocultos.
     *
     * @return array<int, string> id de Dropi → nombre
     */
    public function candidatos(bool $ocultar): array
    {
        $ocultosPorErp = array_flip(app(OcultosDropi::class)->ids());
        $lista = array_filter($this->catalogo['productos'], fn (array $p) => $ocultar
            ? ! $p['privado'] && $p['stock'] <= 0
            : $p['privado'] && isset($ocultosPorErp[(int) $p['id']]));

        return array_column($lista, 'nombre', 'id');
    }

    /** @param  array<int, string>  $productos */
    private function iniciarCambio(array $productos, bool $ocultar): void
    {
        if ($productos === []) {
            Notification::make()->title('No hay productos para ' . ($ocultar ? 'ocultar' : 'mostrar'))->info()->send();

            return;
        }
        if (! CambiarVisibilidadDropiJob::iniciar($productos, $ocultar, auth()->id())) {
            Notification::make()->title('Ya hay un cambio en curso')->body('Espera a que termine; el avance sale arriba de los productos.')->warning()->send();

            return;
        }
        Notification::make()
            ->title(($ocultar ? 'Ocultando' : 'Mostrando') . ' ' . count($productos) . ' producto(s) en Dropi')
            ->body('Va de a pocos para que Dropi no lo frene: unos ' . max(1, (int) ceil(count($productos) * 6 / 60)) . ' minuto(s). El avance sale arriba de los productos.')
            ->success()->send();
    }

    /** @param  array<int, string>  $productos */
    private static function listaNombres(array $productos): string
    {
        if ($productos === []) {
            return '<p style="color:#9ca3af;">No hay ninguno.</p>';
        }
        $items = implode('', array_map(fn ($n) => '<li>' . e($n) . '</li>', $productos));

        return '<details><summary style="cursor:pointer;font-size:.85rem;">Ver cuáles</summary><ul style="margin:.4rem 0 0 1rem;font-size:.8rem;list-style:disc;max-height:16rem;overflow:auto;">' . $items . '</ul></details>';
    }

    /**
     * «Ocultar en Dropi» / «Mostrar en Dropi» de cada tarjeta (argumento
     * `producto` = id de Dropi). Es inmediato: un producto son tres llamadas.
     */
    public function cambiarVisibilidadAction(): Action
    {
        $producto = fn (array $arguments): ?array => collect($this->catalogo['productos'])->firstWhere('id', (int) ($arguments['producto'] ?? 0));

        return Action::make('cambiarVisibilidad')
            ->visible(fn (): bool => Permisos::puede(auth()->user(), 'dropi_productos'))
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments) => (($producto($arguments)['privado'] ?? false) ? 'Mostrar en Dropi · ' : 'Ocultar en Dropi · ') . ($producto($arguments)['nombre'] ?? ''))
            ->modalDescription(fn (array $arguments) => ($producto($arguments)['privado'] ?? false)
                ? 'Vuelve al catálogo de Dropi y los dropshippers lo pueden ver y pedir.'
                : 'Queda privado en Dropi: sale del catálogo de los dropshippers y no se borra. Se vuelve a mostrar con este mismo botón o solo cuando le entre mercancía por el ERP.')
            ->modalSubmitActionLabel(fn (array $arguments) => ($producto($arguments)['privado'] ?? false) ? 'Mostrar' : 'Ocultar')
            ->action(function (array $arguments) use ($producto) {
                $p = $producto($arguments);
                abort_unless($p, 404, 'Ese producto ya no está en la lectura de Dropi.');
                $ocultar = ! $p['privado'];
                try {
                    $r = app(DropiWebClient::class)->cambiarPrivado((int) $p['id'], $ocultar);
                } catch (\Throwable $e) {
                    report($e);
                    Notification::make()->title('Dropi no hizo el cambio')->body($e->getMessage())->danger()->send();

                    return;
                }
                // Se vuelve a mostrar solo al llegarle stock lo que se ocultó por
                //   no tener; lo que Ara esconde con stock lo decidió ella.
                if (! $ocultar) {
                    app(OcultosDropi::class)->quitar([(int) $p['id']]);
                } elseif ($r === 'cambiado' && $p['stock'] <= 0) {
                    app(OcultosDropi::class)->agregar([(int) $p['id']], auth()->id());
                }
                CatalogoDropi::anotarPrivado([(int) $p['id']], $ocultar);
                Notification::make()
                    ->title(($ocultar ? 'Oculto en Dropi: ' : 'Visible en Dropi: ') . $p['nombre'])
                    ->body($r === 'igual' ? 'Ya estaba así en Dropi.' : null)
                    ->success()->send();
            });
    }

    /** Avance del último «Ocultar los sin stock» / «Mostrar los que ocultó el ERP». */
    public function getVisibilidadProperty(): ?array
    {
        return \Illuminate\Support\Facades\Cache::get(CambiarVisibilidadDropiJob::ESTADO);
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
                'ocultos' => (bool) $p['privado'],
                'consignacion' => (bool) ($p['consignacion'] ?? false),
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
