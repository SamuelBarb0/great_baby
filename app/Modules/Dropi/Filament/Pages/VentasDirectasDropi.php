<?php

namespace App\Modules\Dropi\Filament\Pages;

use App\Auth\Permisos;
use App\Models\Contacto;
use App\Models\User;
use App\Modules\Contabilidad\Enums\DestinoFiscal;
use App\Modules\Dropi\Actions\VentasDirectas;
use App\Modules\Dropi\Filament\Support\PagarVariasAccion;
use App\Modules\Dropi\Filament\Support\PaginaTablaDropi;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Modules\Dropi\Models\VentaDirecta;
use App\Support\PasoNoPermitido;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/**
 * «Ventas directas» del e-commerce (Lahida, reunión del 30-nov-2026): los
 * clientes que no compran por Dropi. Cotización → «Aceptar» (pedido) →
 * «Facturar y despachar». Ver Dropi\Actions\VentasDirectas.
 */
class VentasDirectasDropi extends PaginaTablaDropi
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-currency-dollar';

    protected static ?string $navigationLabel = 'Ventas directas';

    // En «Productos» (Lahida, 3-dic-2026): es vender producto, junto a buscar e inventario.
    protected static string|\UnitEnum|null $navigationGroup = 'Productos';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Ventas directas · fuera de Dropi';

    protected static ?string $slug = 'ventas-directas';

    protected static function rutaEnErp(): string
    {
        return '/app/cartera/facturas';
    }

    protected static function puedeVer(User $u): bool
    {
        return Permisos::puede($u, 'facturas');
    }

    private static function puedeFacturar(): bool
    {
        return Permisos::puedeAccion(auth()->user(), 'facturas', 'crear');
    }

    /** El formulario del pedido (nuevo o corregido); $cotizacion muestra la vigencia. */
    private static function formulario(bool $cotizacion = false): array
    {
        return [
            Grid::make(3)->schema([
                Select::make('contacto_id')->label('Cliente')->required()->searchable()->columnSpan(2)
                    // Filament pasa el texto por NOMBRE: tiene que llamarse $search
                    //   (con $s fallaba cada búsqueda, video de bodega del 10-dic).
                    ->getSearchResultsUsing(fn (string $search) => self::buscarClientes($search))
                    ->getOptionLabelUsing(fn ($value) => ($c = Contacto::find($value)) ? trim(($c->razon_social ?: $c->nombre_completo).' · '.$c->numero_documento, ' ·') : $value)
                    // Lahida, 3-dic-2026: el cliente se crea aquí mismo, sin ir a
                    //   Terceros. Una ficha por documento: si ya existe, se usa esa.
                    ->createOptionForm([
                        TextInput::make('nombre')->label('Nombre o razón social')->required()->maxLength(180),
                        Grid::make(2)->schema([
                            Select::make('tipo_documento')->label('Tipo de documento')->required()->default('CC')
                                ->options(['CC' => 'CC', 'NIT' => 'NIT', 'CE' => 'CE', 'PP' => 'Pasaporte']),
                            TextInput::make('numero_documento')->label('Número de documento')->required()->maxLength(30),
                            TextInput::make('telefono')->label('Teléfono')->tel()->maxLength(30),
                            TextInput::make('email')->label('Correo')->email()->maxLength(120),
                            TextInput::make('ciudad')->maxLength(80),
                            TextInput::make('direccion')->label('Dirección')->maxLength(180),
                        ]),
                    ])
                    ->createOptionModalHeading('Cliente nuevo')
                    ->createOptionAction(fn (Action $action) => $action->modalSubmitActionLabel('Crear cliente')->modalCancelActionLabel('Cancelar'))
                    ->createOptionUsing(fn (array $data) => \App\Modules\Dropi\Actions\RegistrarTerceroDropi::run($data + ['es_cliente' => true])['contacto']->id)
                    ->helperText('¿No aparece? Créelo con el «+» de este campo.'),
                DatePicker::make('fecha')->required()->default(now('America/Bogota')->toDateString()),
            ]),
            // La pistola (3-dic-2026): cada lectura suma el producto al pedido. El
            //   Enter del lector no envía el formulario: saca el foco (eso guarda
            //   la lectura) y lo devuelve al campo para la siguiente.
            TextInput::make('escanear')->label('Escanear producto')->dehydrated(false)->autofocus()
                ->placeholder('Escanee con la pistola y se agrega abajo')
                ->prefixIcon('heroicon-o-qr-code')
                // `autofocus()` no alcanza dentro del modal (el modal enfoca otra cosa al abrir).
                ->extraInputAttributes(['autocomplete' => 'off', 'data-pistola' => '', 'x-init' => 'let n = 0; const f = () => { if ($el.offsetParent && document.activeElement !== $el) $el.focus(); if (document.activeElement !== $el && ++n < 20) setTimeout(f, 100) }; setTimeout(f, 100)', 'x-on:keydown.enter.prevent' => '$el.blur(); setTimeout(() => $el.focus(), 450)'])
                ->live(onBlur: true)
                ->helperText(fn (Get $get) => $get('escaneo_msg') ?: 'O agregue los productos a mano con «Agregar producto».')
                ->afterStateUpdated(function (?string $state, Get $get, Set $set) {
                    if (trim((string) $state) === '') {
                        return;
                    }
                    $r = VentasDirectas::agregarPorCodigo((array) $get('items'), (string) $state);
                    $set('items', $r['items']);
                    $set('escaneo_msg', $r['mensaje']);
                    $set('escanear', '');
                }),
            \Filament\Forms\Components\Hidden::make('escaneo_msg')->dehydrated(false),
            Repeater::make('items')->label('Productos')->required()->minItems(1)->maxItems(100)->defaultItems(1)
                ->addActionLabel('Agregar producto')->columns(12)
                ->schema([
                    Select::make('producto_id')->label('Producto')->required()->searchable()->live()->columnSpan(5)
                        // Al abrir ya muestra productos; al escribir, busca palabra por palabra.
                        ->options(fn () => VentasDirectas::buscarProductos())
                        ->getSearchResultsUsing(fn (string $search) => VentasDirectas::buscarProductos($search, 30))
                        ->getOptionLabelUsing(fn ($value) => ($p = Producto::find($value)) ? "{$p->referencia} · {$p->nombre}" : $value)
                        // El precio sugerido es el que se le cobra al dropshipper en Dropi.
                        ->afterStateUpdated(function (Set $set, $state) {
                            $p = $state ? Producto::find($state) : null;
                            $set('variante_id', null);
                            $set('variacion', null);
                            $set('precio_unit', $p?->precio_dropi ? (float) $p->precio_dropi : null);
                        }),
                    Select::make('variante_id')->label('Variante')->columnSpan(3)
                        ->options(fn (Get $get) => ($p = Producto::find($get('producto_id'))) && $p->desglose_stock
                            ? $p->variantes()->get()->mapWithKeys(fn (ProductoVariante $v) => [$v->id => collect([$v->color_nombre, $v->diseno_nombre, $v->talla])->filter()->implode(' · ') ?: ($v->codigo_barras ?: "#{$v->id}")])->all()
                            : [])
                        ->visible(fn (Get $get) => (bool) Producto::whereKey($get('producto_id'))->value('desglose_stock'))
                        ->required(fn (Get $get) => (bool) Producto::whereKey($get('producto_id'))->value('desglose_stock'))
                        ->live()
                        ->afterStateUpdated(function (Set $set, $state) {
                            $v = $state ? ProductoVariante::find($state) : null;
                            if ($v?->precio_dropi) {
                                $set('precio_unit', (float) $v->precio_dropi);
                            }
                        }),
                    // El ERP lo maneja sin variantes pero en Dropi tiene colores (la
                    //   abeja, 15-dic-2026): se escoge aquí y sale en la factura.
                    Select::make('variacion')->label('Color o diseño')->columnSpan(3)
                        ->options(function (Get $get) {
                            $lista = VentasDirectas::variacionesDropi(Producto::find($get('producto_id')));
                            // El que ya tenía el pedido sigue saliendo aunque Dropi lo haya quitado.
                            $lista = array_values(array_unique(array_filter([...$lista, VentasDirectas::SIN_ESPECIFICAR, $get('variacion')])));

                            return array_combine($lista, $lista);
                        })
                        ->visible(fn (Get $get) => filled($get('variacion')) || VentasDirectas::variacionesDropi(Producto::find($get('producto_id'))) !== [])
                        // Escogido el color, el cursor vuelve a la pistola: si no, la
                        //   lectura siguiente caería en esta lista.
                        ->extraInputAttributes(['x-on:change' => "setTimeout(() => document.querySelector('[data-pistola]')?.focus(), 450)"])
                        ->required()->live(),
                    // Un servicio (domicilio): si se escribe algo aquí, es lo que sale en la factura.
                    TextInput::make('descripcion')->label('Concepto (opcional)')->placeholder('Ej.: Domicilio Cra 27')->maxLength(255)->columnSpan(3)
                        ->visible(fn (Get $get) => VentasDirectas::sinInventario(Producto::find($get('producto_id')))),
                    TextInput::make('cantidad')->numeric()->required()->minValue(1)->default(1)->columnSpan(1),
                    TextInput::make('precio_unit')->label('Precio (con IVA)')->numeric()->required()->minValue(1)->prefix('$')->columnSpan(2),
                    TextInput::make('descuento_pct')->label('Desc. %')->numeric()->minValue(0)->maxValue(100)->default(0)->columnSpan(1),
                ]),
            // Audio del 11-dic-2026: el domicilio que cobran tiene que ir en la
            // factura para que cuadre con la consignación.
            Actions::make([
                Action::make('agregarDomicilio')->label('Agregar domicilio')->icon('heroicon-o-truck')->color('gray')->link()
                    ->action(function (Get $get, Set $set) {
                        $items = array_filter((array) $get('items'), fn ($i) => ! empty($i['producto_id']));
                        $items[(string) \Illuminate\Support\Str::uuid()] = [
                            'producto_id' => VentasDirectas::domicilio()?->id,
                            'variante_id' => null, 'descripcion' => '', 'cantidad' => 1, 'precio_unit' => null, 'descuento_pct' => 0,
                        ];
                        $set('items', $items);
                    }),
            ])->visible(fn () => VentasDirectas::domicilio() !== null),
            Grid::make(3)->schema([
                Select::make('destino_fiscal')->label('¿Va a SIIGO?')->required()->live()
                    ->options(collect(DestinoFiscal::cases())->mapWithKeys(fn ($d) => [$d->value => $d->label()])->all())
                    ->default(DestinoFiscal::porDefecto()->value),
                TextInput::make('motivo_destino')->label('Por qué no va a lo fiscal')->columnSpan(2)
                    ->visible(fn (Get $get) => $get('destino_fiscal') && $get('destino_fiscal') !== DestinoFiscal::Siigo->value)
                    ->required(fn (Get $get) => $get('destino_fiscal') && $get('destino_fiscal') !== DestinoFiscal::Siigo->value),
                DatePicker::make('valida_hasta')->label('Cotización válida hasta')->visible($cotizacion),
                Textarea::make('observaciones')->columnSpan(2)->maxLength(1000),
            ]),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            // «Nuevo pedido» (3-dic-2026): antes era «Nueva cotización» y había que
            //   «Aceptar» antes de facturar; el pedido nace listo para facturar.
            Action::make('nueva')->label('Nuevo pedido')->icon('heroicon-o-plus')->modalWidth('7xl')
                ->modalHeading('Nuevo pedido')->modalSubmitActionLabel('Guardar pedido')->modalCancelActionLabel('Cancelar')
                ->visible(fn () => self::puedeFacturar())
                ->schema(self::formulario())
                ->action(function (array $data) {
                    try {
                        $v = VentasDirectas::crearPedido($data, auth()->user());
                    } catch (PasoNoPermitido $e) {
                        Notification::make()->title('No se guardó')->body($e->getMessage())->danger()->send();

                        return;
                    }
                    Notification::make()->title("Pedido {$v->numero} guardado")
                        ->body('Por $'.number_format((float) $v->total, 0, ',', '.').'. Cuando esté listo, «Facturar y despachar».')
                        ->success()->send();
                }),
            PagarVariasAccion::accion(),
            ...parent::getHeaderActions(),
        ];
    }

    public function table(Table $table): Table
    {
        $avisar = fn (PasoNoPermitido $e) => Notification::make()->title($e->getMessage())->danger()->persistent()->send();

        return $table
            ->query(fn () => VentaDirecta::query()->with(['cliente:id,nombre_completo,razon_social', 'factura:id,numero'])->withCount('items'))
            ->columns([
                // La factura debajo del número de la venta (11-dic-2026): en la
                //   última columna quedaba tapada por los botones de la fila.
                TextColumn::make('numero')->label('Número')->weight('bold')
                    ->description(fn (VentaDirecta $record) => $record->factura ? "Factura {$record->factura->numero}" : null)
                    ->searchable(query: fn ($query, string $search) => $query->where(fn ($q) => $q
                        ->where('numero', 'like', "%{$search}%")
                        ->orWhereHas('factura', fn ($f) => $f->where('numero', 'like', "%{$search}%")))),
                TextColumn::make('fecha')->date('d/m/Y')->sortable(),
                TextColumn::make('cliente.nombre_completo')->label('Cliente')->searchable()
                    ->formatStateUsing(fn ($state, VentaDirecta $record) => $record->cliente?->razon_social ?: $state),
                TextColumn::make('items_count')->label('Productos')->alignEnd(),
                TextColumn::make('total')->money('COP')->alignEnd(),
                TextColumn::make('estado')->badge()->formatStateUsing(fn ($state, VentaDirecta $record) => $record->etiquetaEstado())
                    ->color(fn ($state) => match ($state) {
                        VentaDirecta::COTIZACION => 'gray', VentaDirecta::PEDIDO => 'warning',
                        VentaDirecta::FACTURADA => 'success', default => 'danger',
                    }),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('estado')->options([VentaDirecta::COTIZACION => 'Cotización', VentaDirecta::PEDIDO => 'Pedido',
                    VentaDirecta::FACTURADA => 'Facturada', VentaDirecta::ANULADA => 'Anulada']),
            ])
            ->recordActions([
                Action::make('pdf')->label('PDF')->icon('heroicon-o-document-arrow-down')->color('gray')
                    ->visible(fn (VentaDirecta $record) => in_array($record->estado, [VentaDirecta::COTIZACION, VentaDirecta::PEDIDO], true))
                    ->url(fn (VentaDirecta $record) => route('dropi.venta-directa.pdf', $record), shouldOpenInNewTab: true),
                Action::make('editar')->label('Corregir')->icon('heroicon-o-pencil-square')->color('gray')->modalWidth('7xl')
                    ->modalSubmitActionLabel('Guardar')->modalCancelActionLabel('Cancelar')
                    ->visible(fn (VentaDirecta $record) => in_array($record->estado, [VentaDirecta::COTIZACION, VentaDirecta::PEDIDO], true) && self::puedeFacturar())
                    ->fillForm(fn (VentaDirecta $record) => [
                        'contacto_id' => $record->contacto_id, 'fecha' => $record->fecha->toDateString(),
                        'valida_hasta' => $record->valida_hasta?->toDateString(), 'observaciones' => $record->observaciones,
                        'destino_fiscal' => $record->destino_fiscal?->value, 'motivo_destino' => $record->motivo_destino,
                        'items' => $record->items->map(fn ($it) => [
                            'producto_id' => $it->producto_id, 'variante_id' => $it->variante_id, 'variacion' => $it->variacion, 'descripcion' => $it->descripcion, 'cantidad' => (float) $it->cantidad,
                            'precio_unit' => (float) $it->precio_unit, 'descuento_pct' => (float) $it->descuento_pct,
                        ])->all(),
                    ])
                    ->schema(fn (VentaDirecta $record) => self::formulario($record->estado === VentaDirecta::COTIZACION))
                    ->action(function (VentaDirecta $record, array $data) use ($avisar) {
                        try {
                            VentasDirectas::guardar($data, auth()->user(), $record);
                        } catch (PasoNoPermitido $e) {
                            $avisar($e);

                            return;
                        }
                        Notification::make()->title("{$record->numero} corregido")->success()->send();
                    }),
                Action::make('aceptar')->label('Aceptar')->icon('heroicon-o-check')->color('warning')
                    ->visible(fn (VentaDirecta $record) => $record->estado === VentaDirecta::COTIZACION && self::puedeFacturar())
                    ->requiresConfirmation()->modalDescription('El cliente aceptó: la cotización pasa a pedido.')
                    ->action(function (VentaDirecta $record) use ($avisar) {
                        try {
                            VentasDirectas::aceptar($record);
                        } catch (PasoNoPermitido $e) {
                            $avisar($e);

                            return;
                        }
                        Notification::make()->title("{$record->numero} ahora es pedido")->success()->send();
                    }),
                Action::make('facturar')->label('Facturar y despachar')->icon('heroicon-o-document-check')->color('success')
                    ->visible(fn (VentaDirecta $record) => $record->estado === VentaDirecta::PEDIDO && self::puedeFacturar())
                    ->requiresConfirmation()
                    ->modalDescription(fn (VentaDirecta $record) => 'Se emite la factura por $'.number_format((float) $record->total, 0, ',', '.')
                        .' y la mercancía sale del inventario con su costo. Si hay que echarla atrás: «Anular factura».')
                    ->action(function (VentaDirecta $record) use ($avisar) {
                        try {
                            $v = VentasDirectas::facturar($record, auth()->user());
                        } catch (PasoNoPermitido|\InvalidArgumentException $e) {
                            $avisar(new PasoNoPermitido($e->getMessage()));

                            return;
                        }
                        Notification::make()->title("Factura {$v->factura?->numero} emitida")
                            ->body("{$v->numero} quedó facturada y la mercancía salió del inventario.")->success()->persistent()->send();
                    }),
                Action::make('verFactura')->label('Ver factura')->icon('heroicon-o-arrow-top-right-on-square')->color('gray')
                    ->visible(fn (VentaDirecta $record) => (bool) $record->factura_venta_id)
                    ->url(fn (VentaDirecta $record) => VerFacturaDropi::urlDe($record->factura_venta_id), shouldOpenInNewTab: true),
                // Audio de la señora Lahida, 11-dic-2026: imprimir la factura para
                //   el cliente y registrar el pago sin salir de Ventas directas.
                VerFacturaDropi::accionImprimir(fn (?\Illuminate\Database\Eloquent\Model $record) => $record?->factura_venta_id),
                VerFacturaDropi::accionRegistrarPago(fn (?\Illuminate\Database\Eloquent\Model $record) => $record?->factura_venta_id),
                Action::make('anular')->label('Anular')->icon('heroicon-o-x-circle')->color('danger')
                    ->visible(fn (VentaDirecta $record) => in_array($record->estado, [VentaDirecta::COTIZACION, VentaDirecta::PEDIDO], true) && self::puedeFacturar())
                    ->requiresConfirmation()
                    ->action(function (VentaDirecta $record) use ($avisar) {
                        try {
                            VentasDirectas::anular($record);
                        } catch (PasoNoPermitido $e) {
                            $avisar($e);

                            return;
                        }
                        Notification::make()->title("{$record->numero} anulada")->success()->send();
                    }),
                Action::make('anularFactura')->label('Anular factura')->icon('heroicon-o-x-circle')->color('danger')
                    ->visible(fn (VentaDirecta $record) => $record->estado === VentaDirecta::FACTURADA && self::puedeFacturar())
                    ->modalHeading(fn (VentaDirecta $record) => "Anular la factura de {$record->numero}")
                    ->modalDescription(fn (VentaDirecta $record) => 'Se hace la nota crédito de la factura '.($record->factura?->numero ?? '')
                        .', los productos vuelven al inventario con su costo y la venta queda anulada. No se puede deshacer.')
                    ->schema([
                        Textarea::make('motivo')->label('Motivo')->required()->minLength(10)->maxLength(400)
                            ->placeholder('Ej.: se facturó por error / el cliente no se llevó la mercancía'),
                    ])
                    ->modalSubmitActionLabel('Anular factura')
                    ->action(function (VentaDirecta $record, array $data) use ($avisar) {
                        try {
                            $nc = VentasDirectas::anularFactura($record, (string) $data['motivo'], auth()->user());
                        } catch (PasoNoPermitido $e) {
                            $avisar($e);

                            return;
                        }
                        Notification::make()->title("{$record->numero} anulada")
                            ->body("Nota crédito {$nc->numeroCompleto()} hecha y los productos volvieron al inventario.")->success()->persistent()->send();
                    }),
            ])
            ->emptyStateHeading('Todavía no hay ventas directas')
            ->emptyStateDescription('Para los clientes que no compran por Dropi: «Nuevo pedido».');
    }

    /**
     * Clientes para el campo «Cliente». Solo los activos (Lahida, 11-dic-2026:
     * facturaban con un «Consumidor Final» de prueba; los que sobran se
     * desactivan en Terceros y dejan de salir aquí).
     *
     * @return array<int, string>
     */
    public static function buscarClientes(string $search): array
    {
        return Contacto::query()
            ->where('activo', true)
            ->where(fn ($q) => $q->where('nombre_completo', 'like', "%{$search}%")->orWhere('razon_social', 'like', "%{$search}%")->orWhere('numero_documento', 'like', "{$search}%"))
            ->limit(30)->get()->mapWithKeys(fn ($c) => [$c->id => trim(($c->razon_social ?: $c->nombre_completo).' · '.$c->numero_documento, ' ·')])->all();
    }
}
