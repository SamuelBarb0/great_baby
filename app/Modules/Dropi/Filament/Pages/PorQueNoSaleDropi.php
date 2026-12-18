<?php

namespace App\Modules\Dropi\Filament\Pages;

use App\Auth\Permisos;
use App\Modules\Dropi\Actions\CrearProductosNuevosDropi;
use App\Modules\Dropi\Filament\Resources\DropiDevolucionResource;
use App\Modules\Dropi\Filament\Resources\DropiPedidoResource;
use App\Modules\Dropi\Filament\Support\ComprasDropi;
use App\Modules\Dropi\Services\CatalogoDropi;
use App\Modules\Dropi\Services\PorQueNoSale;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Livewire\Attributes\Url;

/**
 * «¿Por qué no sale?» (14-dic-2026): el equipo le preguntaba a Samuel por qué
 * una referencia no aparecía o un pedido no salía, y la respuesta estaba en el
 * ERP repartida en ocho pantallas. Aquí se escribe la referencia, la guía o la
 * orden y sale qué pasa, en palabras, con el botón de la pantalla que lo arregla.
 *
 * El diagnóstico (PorQueNoSale) sólo lee. Lo único que se hace desde aquí es
 * crear la ficha de algo que ya está en Dropi, con el mismo permiso que en
 * «Vincular con el ERP».
 */
class PorQueNoSaleDropi extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-question-mark-circle';

    protected static ?string $navigationLabel = '¿Por qué no sale?';

    protected static string|\UnitEnum|null $navigationGroup = 'Operación';

    protected static ?int $navigationSort = 0;

    protected static ?string $title = '¿Por qué no sale?';

    protected static ?string $slug = 'por-que-no-sale';

    protected string $view = 'dropi.pages.por-que-no-sale';

    #[Url]
    public string $buscar = '';

    /** Quien trabaja con pedidos o con productos: los mismos que hoy preguntan. */
    public static function canAccess(): bool
    {
        $u = auth()->user();

        return self::vePedidos() || Permisos::puede($u, 'dropi_productos')
            || Permisos::puede($u, 'dropi_mis_productos') || Permisos::puede($u, 'productos');
    }

    private static function vePedidos(): bool
    {
        return Permisos::puede(auth()->user(), 'dropi_pedidos') || Permisos::puede(auth()->user(), 'estacion_empaque');
    }

    /** @return list<array> los casos de PorQueNoSale, con su botón ya resuelto */
    public function getCasosProperty(): array
    {
        return array_map(function (array $caso) {
            // El nombre del cliente es de quien maneja los pedidos.
            if ($caso['tipo'] === 'pedido' && ! self::vePedidos()) {
                $caso['detalle'] = '';
            }
            $caso['hallazgos'] = array_map(fn (array $h) => ['boton' => $this->boton($h['boton'], $h['datos'])] + $h, $caso['hallazgos']);

            return $caso;
        }, app(PorQueNoSale::class)->explicar($this->buscar));
    }

    public function explicar(string $buscar): void
    {
        $this->buscar = $buscar;
    }

    /**
     * A dónde lleva cada arreglo. Sin permiso no hay botón: sale quién lo hace.
     *
     * @return array{texto: string, url?: string, explicar?: string, accion?: string, datos?: array, puede: bool}|null
     */
    private function boton(?string $clave, array $datos): ?array
    {
        $u = auth()->user();
        $enlace = fn (string $texto, bool $puede, \Closure $url) => ['texto' => $texto, 'puede' => $puede] + ($puede ? ['url' => $url()] : []);

        return match ($clave) {
            null => null,
            'explicar' => ['texto' => $datos['texto'], 'explicar' => $datos['buscar'], 'puede' => true],
            'crear_ficha' => ['texto' => 'Crear la ficha', 'accion' => 'crearFicha', 'datos' => $datos, 'puede' => self::puedeCrearFicha()],
            'leer_dropi' => ['texto' => 'Leer lo más nuevo de Dropi', 'accion' => 'leerDropi', 'datos' => [], 'puede' => true],
            'pedidos' => $enlace('Ir a Pedidos Dropi', DropiPedidoResource::canViewAny(), fn () => DropiPedidoResource::getUrl()),
            'pedido' => $enlace('Abrir el pedido', DropiPedidoResource::canViewAny(), fn () => DropiPedidoResource::getUrl('view', ['record' => $datos['id']])),
            'empaque' => $enlace('Ir a la Estación de Empaque', EstacionEmpaque::canAccess(), fn () => EstacionEmpaque::urlDelPedido($datos['id'])),
            'devolucion' => $enlace('Registrar la devolución', DropiDevolucionResource::canCreate(), fn () => DropiDevolucionResource::getUrl('registrar', ['guia' => $datos['guia']])),
            'vincular' => $enlace('Vincular con el ERP', ProductosDeDropi::canAccess(), fn () => ProductosDeDropi::getUrl(['filtro' => 'todos', 'buscar' => $datos['buscar']])),
            'mis_productos' => $enlace($datos['texto'] ?? 'Ir a Mis productos en Dropi', MisProductosDropi::canAccess(), fn () => MisProductosDropi::getUrl(['buscar' => $datos['buscar']])),
            'oc' => $enlace('Hacer la orden de compra', NuevaOrdenCompraDropi::canAccess(), fn () => NuevaOrdenCompraDropi::getUrl()),
            'ver_oc' => $enlace('Abrir la orden', VerOrdenCompraDropi::canAccess(), fn () => VerOrdenCompraDropi::getUrl(['orden' => $datos['orden']])),
            'recibir' => $enlace('Recibir la mercancía', ComprasDropi::puedeRecibir($u), fn () => RegistrarRecepcionDropi::getUrl(['orden' => $datos['orden']])),
            'traslado' => $enlace('Hacer un traslado', TrasladosDropi::canAccess(), fn () => TrasladosDropi::getUrl()),
            'kardex' => $enlace('Ver el kardex', KardexDropi::canAccess(), fn () => KardexDropi::getUrl(['producto' => $datos['id']])),
            'carga' => $enlace('Cargar productos y stock', Permisos::puede($u, 'dropi_productos'), fn () => url('/app/dropi/carga-productos')),
            'ficha' => $enlace('Abrir la ficha', Permisos::puede($u, 'productos'), fn () => url('/app/catalogo/productos').'?'.http_build_query(['q' => $datos['buscar']])),
        };
    }

    private static function puedeCrearFicha(): bool
    {
        return Permisos::puedeAccion(auth()->user(), 'dropi_vincular_productos', 'editar');
    }

    /** El arreglo de GB-019 y BICI-001, ahora a un clic de quien lo necesita. */
    public function crearFichaAction(): Action
    {
        return Action::make('crearFicha')
            ->label('Crear la ficha')
            ->size('sm')
            ->visible(fn () => self::puedeCrearFicha())
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments) => 'Crear «'.($arguments['nombre'] ?? '').'» en el ERP')
            ->modalDescription('Queda la ficha con todos los colores que tiene en Dropi, en cero. El inventario entra con la orden de compra.')
            ->modalSubmitActionLabel('Crear la ficha')
            ->modalCancelActionLabel('Cancelar')
            ->action(function (array $arguments) {
                abort_unless(self::puedeCrearFicha(), 403);
                $id = (int) ($arguments['dropi_id'] ?? 0);
                try {
                    if (! app(CatalogoDropi::class)->pedirFicha($id) && ! $this->estaEnVenta($id)) {
                        throw new \DomainException('Dropi ya no muestra este producto. Míralo allá antes de crearlo.');
                    }
                    $r = app(CrearProductosNuevosDropi::class)->crearUno($id);
                } catch (\DomainException $e) {
                    Notification::make()->title('No se creó')->body($e->getMessage())->warning()->persistent()->send();

                    return;
                }
                Notification::make()->title("«{$r['nombre']}» ya está en el ERP")
                    ->body("Referencia {$r['referencia']}. Ya sale en la orden de compra.")->success()->send();
                $this->buscar = $r['referencia'];
            });
    }

    /** Lo que tiene stock viene en la lectura de la bodega, esté o no en el índice. */
    private function estaEnVenta(int $dropiId): bool
    {
        return collect(app(CatalogoDropi::class)->foto()['productos'] ?? [])->contains('id', $dropiId);
    }

    /** Lo creado en Dropi hace un momento: una sola página, la de los más recientes. */
    public function leerDropiAction(): Action
    {
        return Action::make('leerDropi')
            ->label('Leer lo más nuevo de Dropi')
            ->size('sm')
            ->icon('heroicon-o-arrow-path')
            ->action(function () {
                try {
                    app(CatalogoDropi::class)->leerRecientes();
                } catch (\Throwable $e) {
                    report($e);
                    Notification::make()->title('Dropi no respondió')->body('Espera un minuto y vuelve a intentarlo.')->warning()->send();

                    return;
                }
                $casos = app(PorQueNoSale::class)->explicar($this->buscar);
                ($casos[0]['tipo'] ?? 'nada') === 'nada'
                    ? Notification::make()->title('Tampoco está entre lo más nuevo de Dropi')->body('Revisa cómo está escrita la referencia allá.')->warning()->send()
                    : Notification::make()->title('Apareció en Dropi')->success()->send();
            });
    }
}
