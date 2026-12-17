<?php

namespace App\Modules\Dropi\Filament\Pages;

use App\Modules\Compras\Actions\RegistrarRecepcion;
use App\Modules\Compras\Enums\EstadoOrdenCompra;
use App\Modules\Compras\Models\OrdenCompra;
use App\Modules\Dropi\Filament\Support\ComprasDropi;
use App\Modules\Dropi\Models\ProductoVariante;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;

/**
 * «Registrar recepción» de una OC de Dropi: lo que llegó, línea por línea.
 * Confirma con la misma acción que /app (RegistrarRecepcion → RecibirMercancia),
 * así sube el inventario, queda la deuda con el proveedor y sale el asiento.
 */
class RegistrarRecepcionDropi extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $slug = 'compras-recibir-dropi';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'dropi.pages.registrar-recepcion-dropi';

    #[Url]
    public ?int $orden = null;

    public ?array $data = [];

    public const CLASIFICACIONES = [
        'apto' => 'Apto (a la venta)',
        'averia' => 'Avería',
        'cuarentena' => 'Cuarentena',
        'revision' => 'En revisión',
        'faltante' => 'Faltante (no llegó)',
    ];

    public static function canAccess(): bool
    {
        return ComprasDropi::puedeRecibir(auth()->user());
    }

    public function getTitle(): string
    {
        return 'Registrar recepción · ' . $this->getOrden()->numero;
    }

    public function getOrden(): OrdenCompra
    {
        return ComprasDropi::orden((int) $this->orden)->load(['items.variante', 'proveedor:id,nombre_completo,razon_social']);
    }

    public function mount(): void
    {
        abort_unless($this->orden, 404);
        $o = $this->getOrden();
        abort_unless(in_array($o->estado, [EstadoOrdenCompra::Aprobada, EstadoOrdenCompra::Parcial, EstadoOrdenCompra::Enviada], true), 422,
            'Esta orden no está lista para recibir: tiene que estar aprobada.');

        $this->form->fill([
            'items' => $o->items
                ->map(function ($i) use ($o) {
                    // El rack donde ya está esa referencia sale escogido (11-dic-2026).
                    $rack = $o->bodega_id ? ComprasDropi::rackActual($i->variante_id, $i->producto_id, (int) $o->bodega_id) : null;

                    return [
                        'orden_item_id' => $i->id,
                        // Con su variante (11-dic-2026): tres líneas «CARRO GOKART
                        //   ELECTRICO» no decían qué color era cada una.
                        'descripcion' => $i->variante
                            ? $i->descripcion . ' · ' . NuevaOrdenCompraDropi::nombreVariante($i->variante)
                            : $i->descripcion,
                        'producto_sin_color' => ! $i->variante_id && ! $o->esImportacion() && ComprasDropi::exigeVariante($i->producto_id) ? $i->producto_id : null,
                        'pendiente' => max(0, (float) $i->cantidad - (float) $i->cantidad_recibida),
                        'cantidad_recibida' => max(0, (float) $i->cantidad - (float) $i->cantidad_recibida),
                        'clasificacion' => 'apto',
                        'ubicacion_id' => $rack['id'] ?? null,
                        'rack_hoy' => $rack === null ? 'Aún no tiene rack: sin escoger entra a la bodega en general.'
                            : ($rack['saldo'] > 0 ? "Hoy está en {$rack['codigo']} ({$rack['saldo']} u)." : "Estaba en {$rack['codigo']} (hoy sin unidades)."),
                    ];
                })
                ->filter(fn ($i) => $i['pendiente'] > 0)
                ->values()->all(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Documentos del proveedor')->schema([
                TextInput::make('factura_proveedor')->label('Factura del proveedor')->maxLength(100)
                    ->helperText('El número de la factura que entregó el proveedor. Si no entregó, déjela vacía: la compra igual lleva su número interno FC. Sin factura la deuda no aparece en Cuentas por pagar.'),
                TextInput::make('remision_proveedor')->label('Remisión')->maxLength(100),
                TextInput::make('transportista')->maxLength(100),
                Textarea::make('observaciones')->maxLength(1000)->columnSpanFull(),
            ])->columns(3),

            Section::make('Lo que llegó')->schema([
                Repeater::make('items')->label('')
                    ->schema([
                        Hidden::make('orden_item_id'),
                        TextInput::make('descripcion')->label('Producto')->disabled()->dehydrated(false)->columnSpan(3),
                        Hidden::make('producto_sin_color'),
                        // Una orden vieja pudo quedar sin color: se dice aquí, o la
                        //   mercancía entra sin variante y no se puede vender (14-dic-2026).
                        Select::make('variante_id')->label('Variante que llegó')
                            ->options(fn (Get $get) => ProductoVariante::where('producto_id', (int) $get('producto_sin_color'))->get()
                                ->mapWithKeys(fn (ProductoVariante $v) => [$v->id => NuevaOrdenCompraDropi::nombreVariante($v)])->all())
                            ->visible(fn (Get $get) => filled($get('producto_sin_color')))
                            ->required(fn (Get $get) => (float) $get('cantidad_recibida') > 0)
                            ->validationMessages(['required' => 'Escoja cuál variante llegó.'])
                            ->helperText('La orden no dice el color.')
                            ->columnSpan(3),
                        TextInput::make('pendiente')->label('Pendiente')->disabled()->dehydrated(false),
                        TextInput::make('cantidad_recibida')->label('Llegó')->numeric()->required()->minValue(0),
                        Select::make('clasificacion')->label('Estado')->options(self::CLASIFICACIONES)->default('apto')->required()->live(),
                        Hidden::make('rack_hoy')->dehydrated(false),
                        Select::make('ubicacion_id')->label('Rack')
                            ->options(fn () => ($b = (int) $this->getOrden()->bodega_id) ? ComprasDropi::racksDe($b) : [])
                            ->searchable()->placeholder('Bodega en general')
                            ->helperText(fn (Get $get) => $get('rack_hoy'))
                            // 11-dic-2026: el rack que no está en la lista se crea aquí,
                            //   queda en la bodega de la orden y sirve para cualquier producto.
                            ->createOptionForm([
                                TextInput::make('codigo')->label('Código del rack')
                                    ->placeholder('R16-S1-N1-D')->required()->maxLength(40)
                                    ->helperText('Queda guardado en la bodega de la orden y sale en la lista para todos los productos.')
                                    ->rule(fn () => function (string $attribute, $value, \Closure $fail) {
                                        $codigo = ComprasDropi::codigoRack((string) $value);
                                        $otra = \App\Modules\Dropi\Models\InventarioUbicacion::query()
                                            ->where('codigo', $codigo)
                                            ->where(fn ($q) => $q->whereNull('bodega_id')
                                                ->orWhere('bodega_id', '!=', (int) $this->getOrden()->bodega_id))
                                            ->value('nombre');
                                        if ($otra !== null) {
                                            $fail("El código {$codigo} ya es de otra ubicación ({$otra}).");
                                        }
                                    }),
                            ])
                            ->createOptionModalHeading('Rack nuevo')
                            ->createOptionAction(fn (Action $action) => $action->modalSubmitActionLabel('Crear rack')->modalCancelActionLabel('Cancelar')
                                ->visible(fn () => (int) $this->getOrden()->bodega_id > 0))
                            ->createOptionUsing(fn (array $data) => ComprasDropi::crearRack(
                                (int) $this->getOrden()->bodega_id, (string) $data['codigo'], auth()->user(), $this->getOrden()->numero,
                            )->id)
                            // Lo que no llega apto va a la zona no vendible, no a un rack.
                            ->visible(fn (Get $get) => $get('clasificacion') === 'apto')
                            ->columnSpan(2),
                        TextInput::make('lote')->maxLength(80),
                        TextInput::make('motivo_clasificacion')->label('Motivo')->maxLength(180)
                            ->required(fn (Get $get) => ! in_array($get('clasificacion'), ['apto', null], true))
                            ->visible(fn (Get $get) => $get('clasificacion') !== 'apto')
                            ->columnSpan(2),
                    ])
                    ->columns(6)
                    ->addable(false)
                    ->reorderable(false)
                    ->itemLabel(fn (array $state): ?string => $state['descripcion'] ?? null),
            ]),
        ])->statePath('data');
    }

    /** La variante que se dijo al recibir queda en la línea de la orden, de donde la toma el kardex. */
    private function ponerVariantes(array $items): void
    {
        foreach ($items as $i) {
            if (empty($i['variante_id']) || (float) ($i['cantidad_recibida'] ?? 0) <= 0) {
                continue;
            }
            $linea = $this->getOrden()->items->firstWhere('id', (int) $i['orden_item_id']);
            if (! $linea || $linea->variante_id) {
                continue;
            }
            if (! ProductoVariante::whereKey($i['variante_id'])->where('producto_id', $linea->producto_id)->exists()) {
                throw new \InvalidArgumentException("La variante escogida no es de {$linea->descripcion}.");
            }
            $linea->update(['variante_id' => (int) $i['variante_id']]);
        }
    }

    public function confirmar(): void
    {
        $datos = $this->form->getState();
        $racks = ComprasDropi::racksDe((int) $this->getOrden()->bodega_id);
        $items = collect($datos['items'] ?? [])
            ->filter(fn ($i) => (float) ($i['cantidad_recibida'] ?? 0) > 0)
            ->map(fn ($i) => [
                'orden_item_id' => (int) $i['orden_item_id'],
                'cantidad_recibida' => (float) $i['cantidad_recibida'],
                'lote' => $i['lote'] ?? null,
                'clasificacion' => $i['clasificacion'] ?? 'apto',
                'motivo_clasificacion' => $i['motivo_clasificacion'] ?? null,
                // Sólo los racks de la bodega de la orden; lo demás es «la bodega en general».
                'ubicacion_id' => ($r = (int) ($i['ubicacion_id'] ?? 0)) > 0 && array_key_exists($r, $racks) ? $r : null,
            ])->values()->all();

        if ($items === []) {
            Notification::make()->title('No hay nada que recibir')->body('Escriba cuánto llegó en al menos un producto.')->warning()->send();

            return;
        }

        try {
            $rc = DB::transaction(function () use ($datos, $items) {
                $this->ponerVariantes($datos['items'] ?? []);

                return RegistrarRecepcion::run([
                    'orden_id' => (int) $this->orden,
                    'factura_proveedor' => $datos['factura_proveedor'] ?? null,
                    'remision_proveedor' => $datos['remision_proveedor'] ?? null,
                    'transportista' => $datos['transportista'] ?? null,
                    'observaciones' => $datos['observaciones'] ?? null,
                    'items' => $items,
                ]);
            });
        } catch (\InvalidArgumentException $e) {
            Notification::make()->title('No se pudo recibir')->body($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title("Recepción {$rc->numero} confirmada")
            ->body('El inventario ya subió.')->success()->send();
        $this->redirect(VerOrdenCompraDropi::getUrl(['orden' => $this->orden]));
    }
}
