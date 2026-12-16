<?php

namespace App\Modules\Dropi\Filament\Pages;

use App\Models\Contacto;
use App\Models\User;
use App\Modules\Contabilidad\Actions\Gastos;
use App\Modules\Contabilidad\Enums\DestinoFiscal;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Contabilidad\Models\Caja;
use App\Modules\Contabilidad\Models\PlanCuenta;
use App\Modules\Contabilidad\Support\CatalogoGastos;
use App\Modules\Dropi\Actions\RegistrarTerceroDropi;
use App\Modules\Dropi\Filament\Support\CampoPesos;
use App\Modules\Dropi\Filament\Support\InformePorPagar;
use App\Modules\Dropi\Filament\Support\PaginaTablaDropi;
use App\Modules\Gerencia\Models\GastoOperativo;
use BackedEnum;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * «Gastos» de la línea Dropi: pedirlos, aprobarlos (se causan en el libro),
 * pagarlos (de caja o banco) y reclasificarlos. Mismas acciones que /app
 * (Contabilidad\Actions\Gastos); todo lo que nace acá es de Dropi.
 *
 * Lo que paga Great Baby (u otro) por Dropi queda como deuda con él, con su
 * voucher y diciendo si se declara (audios del 15-dic-2026). Cada gasto lleva su
 * tercero con identificación, y la deuda queda en el libro con él.
 */
class GastosDropi extends PaginaTablaDropi
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-receipt-percent';

    protected static ?string $navigationLabel = 'Gastos';

    protected static string|\UnitEnum|null $navigationGroup = 'Contabilidad';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Gastos · Dropi';

    protected static ?string $slug = 'contabilidad-gastos-dropi';

    public const METODOS = ['transferencia' => 'Transferencia', 'efectivo' => 'Efectivo', 'tarjeta' => 'Tarjeta', 'nequi' => 'Nequi', 'daviplata' => 'Daviplata'];

    /** Opción de «Cómo se paga» que no es un medio de pago: lo pagó otro y se le debe. */
    private const POR_PAGAR = 'por_pagar';

    protected static function rutaEnErp(): string
    {
        return '/app/gastos';
    }

    protected static function puedeVer(User $u): bool
    {
        // En /app quien no es contable sólo ve los suyos; acá es la vista contable.
        return $u->esContable();
    }

    /** El voucher lo abre quien ve esta pantalla, y sólo si el gasto es de Dropi. */
    public static function puedeVerSoporte(GastoOperativo $g): bool
    {
        return $g->linea_negocio === LineaNegocio::Dropi && static::canAccess();
    }

    /** Cuántas deudas se muestran con nombre arriba; las demás se suman en una. */
    private const DEUDAS_ARRIBA = 6;

    /** Lo aprobado sin pagar: cuánto se le debe a cada tercero, de mayor a menor. */
    public function resumen(): array
    {
        $deudas = static::ejesDropi()->aplicar(GastoOperativo::query()->where('estado', 'aprobado'))
            ->with(['terceroProveedor', 'terceroAcreedor'])->get(['id', 'monto', 'proveedor_id', 'acreedor_id', 'acreedor'])
            // Por ficha y no por nombre: dos terceros se pueden llamar igual.
            ->groupBy(fn (GastoOperativo $g) => ($t = $g->tercero()) ? self::nombreDeTercero($t) : (string) $g->acreedor)
            ->map(fn ($gastos) => (float) $gastos->sum('monto'))->sortDesc();
        $conNombre = $deudas->except([''])->take(self::DEUDAS_ARRIBA);
        $porAprobar = (float) static::ejesDropi()->aplicar(GastoOperativo::query()->where('estado', 'pendiente'))->sum('monto');
        $cop = fn (float $v) => '$ '.number_format($v, 0, ',', '.');

        return [
            ['label' => 'Por aprobar', 'valor' => $cop($porAprobar)],
            ...$conNombre->map(fn ($total, $nombre) => ['label' => "Se le debe a {$nombre}", 'valor' => $cop($total)])->values()->all(),
            ['label' => 'Otros gastos por pagar', 'valor' => $cop($deudas->sum() - $conNombre->sum())],
        ];
    }

    /** Foto o PDF del voucher, recibo o factura, en el disco privado (ruta gastos.soporte). */
    private static function campoSoportes(string $label): FileUpload
    {
        return FileUpload::make('soportes')->label($label)
            ->multiple()->maxFiles(5)
            ->disk('local')->directory('soportes-gastos')->visibility('private')
            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'application/pdf'])
            ->maxSize(10240)
            ->helperText('Foto o PDF, hasta 10 MB cada uno.');
    }

    /** Las cuentas de banco del plan que reciben movimiento. */
    private static function bancos(): array
    {
        return PlanCuenta::query()->where('permite_movimiento', true)->where('activa', true)
            ->where(fn ($q) => $q->where('codigo', 'like', '1110%')->orWhere('codigo', 'like', '1120%')
                ->orWhere('codigo', (string) setting('contable.cta_bancos_default')))
            ->where('nombre', 'not like', 'D. fiscal%')
            ->orderBy('codigo')->get()
            ->mapWithKeys(fn ($c) => [$c->codigo => "{$c->codigo} · {$c->nombre}"])->all();
    }

    /** Las cuentas por pagar del plan (proveedores y cuentas por pagar) que reciben movimiento. */
    private static function cuentasPorPagar(): array
    {
        return PlanCuenta::query()->where('permite_movimiento', true)->where('activa', true)
            ->where(fn ($q) => $q->where('codigo', 'like', '22%')->orWhere('codigo', 'like', '23%'))
            ->where('nombre', 'not like', 'D. fiscal%')
            ->orderBy('codigo')->get()
            ->mapWithKeys(fn ($c) => [$c->codigo => "{$c->codigo} · {$c->nombre}"])->all();
    }

    /** La última que usaron en Dropi; la primera vez, la de la regla o «Costos y gastos por pagar · Otros». */
    private static function cuentaPorPagarSugerida(): ?string
    {
        $ultima = static::ejesDropi()->aplicar(GastoOperativo::query()->whereNotNull('cuenta_por_pagar'))->latest('id')->value('cuenta_por_pagar');
        $opciones = self::cuentasPorPagar();

        return collect([$ultima, (string) setting('contable.cta_gastos_por_pagar'), '23359501'])
            ->first(fn ($c) => filled($c) && isset($opciones[$c]));
    }

    private static function campoCuentaPorPagar(): Select
    {
        return Select::make('cuenta_por_pagar')->label('Cuenta de la deuda')->searchable()
            ->options(fn () => self::cuentasPorPagar())
            ->helperText('Donde queda lo que se debe hasta que se pague. Si no está seguro, pregúntele a contabilidad.');
    }

    /** «Nombre · documento»: así se reconoce a quién es, aunque haya dos con el mismo nombre. */
    private static function nombreDeTercero(Contacto $c): string
    {
        return trim($c->nombreDisplay().' · '.$c->numero_documento, ' ·');
    }

    /** Un tercero por nombre o documento, que se puede crear ahí mismo (una ficha por documento). */
    private static function campoTercero(string $campo, string $label): Select
    {
        return Select::make($campo)->label($label)->searchable()
            ->getSearchResultsUsing(fn (string $search) => VentasDirectasDropi::buscarClientes($search))
            ->getOptionLabelUsing(fn ($value) => ($c = Contacto::withTrashed()->find($value)) ? self::nombreDeTercero($c) : $value)
            ->createOptionForm([
                TextInput::make('nombre')->label('Nombre o razón social')->required()->maxLength(180),
                Grid::make(2)->schema([
                    Select::make('tipo_documento')->label('Tipo de documento')->required()->default('CC')
                        ->options(['CC' => 'CC', 'NIT' => 'NIT', 'CE' => 'CE', 'PP' => 'Pasaporte']),
                    TextInput::make('numero_documento')->label('Número de documento')->required()->maxLength(30),
                    TextInput::make('telefono')->label('Teléfono')->tel()->maxLength(30),
                    TextInput::make('email')->label('Correo')->email()->maxLength(120),
                ]),
            ])
            ->createOptionModalHeading('Tercero nuevo')
            ->createOptionAction(fn (Action $action) => $action->modalSubmitActionLabel('Crear tercero')->modalCancelActionLabel('Cancelar'))
            ->createOptionUsing(fn (array $data) => RegistrarTerceroDropi::run($data + ['es_proveedor' => true])['contacto']->id)
            ->helperText('Búsquelo por nombre, cédula o NIT. ¿No aparece? Créelo con el «+».');
    }

    /** Quien pagó el último gasto que pagó otro: casi siempre es el mismo. */
    private static function acreedorSugerido(): ?int
    {
        return static::ejesDropi()->aplicar(GastoOperativo::query()->whereNotNull('acreedor_id'))->latest('id')->value('acreedor_id');
    }

    private static function enEfectivo(GastoOperativo $g, Get $get): bool
    {
        return ($get('metodo_pago') ?? $g->metodo_pago) === 'efectivo';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('nuevo')->label('Nuevo gasto')->icon('heroicon-o-plus')
                ->modalWidth('2xl')
                ->schema([
                    DatePicker::make('fecha')->required()->default(now('America/Bogota')->toDateString()),
                    Select::make('categoria')->label('Tipo de gasto')->required()
                        ->options(fn () => collect(CatalogoGastos::todos())->map(fn ($t) => $t['etiqueta'])->all()),
                    TextInput::make('descripcion')->label('Descripción')->required()->maxLength(200),
                    CampoPesos::make('monto')->required(),
                    self::campoTercero('proveedor_id', 'A quién se le compró')->required(),
                    Select::make('declara')->label('¿Se declara ante la DIAN?')->required()->live()
                        ->options(['si' => 'Sí, hay factura para declarar', 'no' => 'No, queda interno']),
                    TextInput::make('factura_ref')->maxLength(100)
                        ->label(fn (Get $get) => $get('declara') === 'si' ? 'Número de la factura del proveedor' : 'Número del recibo (opcional)')
                        ->required(fn (Get $get) => $get('declara') === 'si'),
                    TextInput::make('motivo_destino')->label('Por qué no se declara')->maxLength(300)
                        ->default('Sin factura del proveedor')
                        ->visible(fn (Get $get) => $get('declara') === 'no')->required(),
                    Select::make('metodo_pago')->label('Cómo se paga')->required()->live()->default('transferencia')
                        ->options([self::POR_PAGAR => 'Lo pagó Great Baby u otro (se le queda debiendo)'] + self::METODOS),
                    self::campoTercero('acreedor_id', '¿Quién lo pagó? A él se le queda debiendo')
                        ->default(fn () => self::acreedorSugerido())
                        ->visible(fn (Get $get) => $get('metodo_pago') === self::POR_PAGAR)->required(),
                    self::campoCuentaPorPagar()->required()->default(fn () => self::cuentaPorPagarSugerida()),
                    self::campoSoportes('Voucher, recibo o factura (opcional)'),
                    Select::make('tipo')->required()->options(['gasto' => 'Gasto', 'reembolso' => 'Reembolso'])->default('gasto'),
                    Textarea::make('notas')->maxLength(500),
                ])
                ->action(function (array $data) {
                    $debe = $data['metodo_pago'] === self::POR_PAGAR;
                    $g = Gastos::crear([
                        ...Arr::except($data, ['soportes']),
                        'declara' => $data['declara'] === 'si',
                        // Con qué se le devuelve a quien lo pagó se dice al pagarle.
                        'metodo_pago' => $debe ? 'transferencia' : $data['metodo_pago'],
                        'acreedor_id' => $debe ? (int) $data['acreedor_id'] : null,
                        'adjuntos' => array_values($data['soportes'] ?? []) ?: null,
                    ], auth()->user(), LineaNegocio::Dropi);
                    Notification::make()->title("Solicitud {$g->numero} creada")
                        ->body($g->acreedor
                            ? "Al aprobarlo queda como deuda con {$g->acreedor}."
                            : "Al aprobarlo queda como deuda con {$g->proveedor}.")->success()->send();
                }),
            // Los de la tabla, con sus filtros, su búsqueda y su orden (16-dic-2026).
            Action::make('imprimir')->label('Imprimir')->icon('heroicon-o-printer')->color('gray')
                ->action(function () {
                    $gastos = $this->getFilteredSortedTableQuery()->limit(self::MAX_IMPRIMIR + 1)->get();
                    if ($gastos->isEmpty() || $gastos->count() > self::MAX_IMPRIMIR) {
                        Notification::make()->title($gastos->isEmpty() ? 'No hay gastos con ese filtro' : 'Son demasiados gastos para un solo PDF')
                            ->body($gastos->isEmpty() ? null : 'Escoja un rango de fechas en los filtros: caben hasta '.self::MAX_IMPRIMIR.'.')
                            ->warning()->send();

                        return null;
                    }
                    $pdf = Pdf::loadView('dropi.pdf.gastos', ['gastos' => $gastos, 'filtros' => $this->filtrosEscritos()])->setPaper('letter', 'landscape')->output();

                    return response()->streamDownload(fn () => print ($pdf), 'gastos-dropi-'.now('America/Bogota')->format('Y-m-d').'.pdf', ['Content-Type' => 'application/pdf']);
                }),
            InformePorPagar::accion(),
            ...parent::getHeaderActions(),
        ];
    }

    /** Hasta cuántos gastos caben en un PDF sin que el servidor se quede sin memoria. */
    private const MAX_IMPRIMIR = 500;

    /** Los filtros puestos, en palabras, para que la hoja diga qué muestra. */
    private function filtrosEscritos(): array
    {
        $fecha = fn (string $f) => \Illuminate\Support\Carbon::parse($f)->format('d/m/Y');
        $rango = $this->getTableFilterState('fecha') ?? [];

        return array_values(array_filter([
            filled($rango['desde'] ?? null) ? 'Desde '.$fecha($rango['desde']) : null,
            filled($rango['hasta'] ?? null) ? 'Hasta '.$fecha($rango['hasta']) : null,
            filled($e = $this->getTableFilterState('estado')['value'] ?? null) ? 'Estado: '.ucfirst($e) : null,
            filled($a = $this->getTableFilterState('acreedor')['value'] ?? null) ? "Lo pagó: {$a}" : null,
            ($this->getTableFilterState('por_pagar')['isActive'] ?? false) ? 'Sólo lo que se debe' : null,
            filled($b = $this->getTableSearch()) ? "Búsqueda: «{$b}»" : null,
        ]));
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => static::ejesDropi()->aplicar(GastoOperativo::query()->with(['solicita:id,name', 'terceroProveedor', 'terceroAcreedor'])))
            ->columns([
                TextColumn::make('numero')->label('Gasto')->searchable()->sortable(),
                TextColumn::make('fecha')->date('Y-m-d')->sortable(),
                TextColumn::make('categoria')->label('Tipo')->searchable()
                    ->formatStateUsing(fn ($state) => CatalogoGastos::todos()[$state]['etiqueta'] ?? $state),
                TextColumn::make('descripcion')->label('Descripción')->searchable()->wrap(),
                TextColumn::make('proveedor')->label('A quién se le compró')->placeholder('—')->searchable()->toggleable()
                    ->description(fn (GastoOperativo $record) => $record->terceroProveedor?->numero_documento),
                TextColumn::make('acreedor')->label('Lo pagó')->placeholder('—')->searchable()->toggleable()
                    ->description(fn (GastoOperativo $record) => $record->terceroAcreedor?->numero_documento),
                TextColumn::make('destino_fiscal')->label('¿Se declara?')->badge()->toggleable()
                    ->formatStateUsing(fn ($state) => $state === DestinoFiscal::Siigo ? 'Sí' : 'No')
                    ->color(fn ($state) => $state === DestinoFiscal::Siigo ? 'success' : 'gray')
                    ->tooltip(fn (GastoOperativo $record) => $record->motivo_destino),
                TextColumn::make('cuenta_puc')->label('Cuenta')->toggleable(),
                TextColumn::make('cuenta_por_pagar')->label('Cuenta de la deuda')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('solicita.name')->label('Pidió')->toggleable(),
                TextColumn::make('monto')->money('COP')->alignEnd()->sortable()
                    ->summarize(Sum::make()->money('COP')->label('Total')),
                TextColumn::make('estado')->badge()->formatStateUsing(fn ($state) => ucfirst((string) $state))
                    ->color(fn ($state) => match ($state) {
                        'pendiente' => 'warning', 'rechazado' => 'danger', 'pagado' => 'success', default => 'gray',
                    }),
            ])
            ->defaultSort('fecha', 'desc')
            ->filters([
                SelectFilter::make('estado')->options(['pendiente' => 'Pendiente', 'aprobado' => 'Aprobado', 'pagado' => 'Pagado', 'rechazado' => 'Rechazado']),
                SelectFilter::make('acreedor')->label('Lo pagó')
                    ->options(fn () => Gastos::acreedores()->mapWithKeys(fn ($a) => [$a => $a])->all()),
                Filter::make('fecha')
                    ->schema([DatePicker::make('desde')->label('Desde'), DatePicker::make('hasta')->label('Hasta')])
                    ->query(fn ($query, array $data) => $query
                        ->when($data['desde'] ?? null, fn ($q, $f) => $q->whereDate('fecha', '>=', $f))
                        ->when($data['hasta'] ?? null, fn ($q, $f) => $q->whereDate('fecha', '<=', $f)))
                    ->indicateUsing(fn (array $data) => array_filter([
                        filled($data['desde'] ?? null) ? 'Desde '.\Illuminate\Support\Carbon::parse($data['desde'])->format('d/m/Y') : null,
                        filled($data['hasta'] ?? null) ? 'Hasta '.\Illuminate\Support\Carbon::parse($data['hasta'])->format('d/m/Y') : null,
                    ])),
                Filter::make('por_pagar')->label('Sólo lo que se debe')->toggle()
                    ->query(fn ($query) => $query->where('estado', 'aprobado')),
            ])
            ->recordActions([
                Action::make('aprobar')->label('Aprobar')->icon('heroicon-o-check')->color('success')
                    ->visible(fn (GastoOperativo $record) => $record->estado === 'pendiente' && Gastos::puedeAprobar(auth()->user()))
                    ->requiresConfirmation()
                    ->modalDescription('Al aprobar se causa en el libro: la obligación ya existe aunque no se haya pagado.')
                    ->action(function (GastoOperativo $record) {
                        Gastos::aprobar($record, auth()->user());
                        Notification::make()->title("Gasto {$record->numero} aprobado y causado en el libro")->success()->send();
                    }),
                Action::make('rechazar')->label('Rechazar')->icon('heroicon-o-x-mark')->color('danger')
                    ->visible(fn (GastoOperativo $record) => $record->estado === 'pendiente' && Gastos::puedeAprobar(auth()->user()))
                    ->schema([Textarea::make('motivo')->label('¿Por qué se rechaza?')->required()->minLength(10)->maxLength(500)])
                    ->action(function (GastoOperativo $record, array $data) {
                        Gastos::rechazar($record, auth()->user(), $data['motivo']);
                        Notification::make()->title('Gasto rechazado')->success()->send();
                    }),
                Action::make('pagar')->label('Pagar')->icon('heroicon-o-banknotes')->color('primary')
                    ->visible(fn (GastoOperativo $record) => $record->estado === 'aprobado' && (bool) auth()->user()?->esContable())
                    ->modalHeading(fn (GastoOperativo $record) => $record->acreedor
                        ? "Pagarle a {$record->acreedor} el gasto {$record->numero}"
                        : ($record->proveedor ? "Pagarle a {$record->proveedor} el gasto {$record->numero}" : "Pagar el gasto {$record->numero}"))
                    ->modalDescription(fn (GastoOperativo $record) => '$'.number_format((float) $record->monto, 0, ',', '.')
                        .' · '.$record->descripcion.'. Cancela la deuda en el libro.')
                    ->schema(fn (GastoOperativo $record) => [
                        // El medio sólo se pregunta si lo pagó otro: en los demás ya se dijo al registrarlo.
                        Select::make('metodo_pago')->label('Cómo se le paga')->required()->live()->options(self::METODOS)
                            ->default($record->metodo_pago)->visible(filled($record->acreedor)),
                        Select::make('cuenta_banco')->label('De qué banco sale')->required()->searchable()->options(fn () => self::bancos())
                            ->default($record->acreedor ? null : (string) setting('contable.cta_bancos_default'))
                            ->visible(fn (Get $get) => ! self::enEfectivo($record, $get)),
                        DatePicker::make('fecha_pago')->label('Fecha del pago')->required()
                            ->default(now('America/Bogota')->toDateString())
                            ->maxDate(now('America/Bogota')->toDateString())
                            ->visible(fn (Get $get) => ! self::enEfectivo($record, $get)),
                        Select::make('caja_id')->label('De qué caja sale')->required()
                            ->helperText('Así cuadra el arqueo de hoy.')
                            ->visible(fn (Get $get) => self::enEfectivo($record, $get))
                            ->options(fn () => Caja::activas()->whereIn('tipo', ['menor', 'general'])->orderBy('codigo')->get()
                                ->mapWithKeys(fn ($c) => [$c->id => "{$c->codigo} · {$c->nombre}"])->all()),
                        self::campoSoportes('Voucher del pago (opcional)'),
                    ])
                    ->action(function (GastoOperativo $record, array $data) {
                        Gastos::pagar($record, auth()->user(), isset($data['caja_id']) ? (int) $data['caja_id'] : null,
                            $data['metodo_pago'] ?? null, $data['cuenta_banco'] ?? null,
                            $data['fecha_pago'] ?? now('America/Bogota')->toDateString());
                        Gastos::adjuntar($record, $data['soportes'] ?? []);
                        Notification::make()->title("Gasto {$record->numero} pagado y registrado en el libro")->success()->send();
                    }),
                Action::make('imprimirGasto')->label('Imprimir')->icon('heroicon-o-printer')->color('gray')
                    ->url(fn (GastoOperativo $record) => route('dropi.gasto.pdf', $record, false), shouldOpenInNewTab: true),
                Action::make('soportes')->icon('heroicon-o-paper-clip')->color('gray')
                    ->label(fn (GastoOperativo $record) => ($n = count($record->adjuntos ?? [])) ? "Voucher ({$n})" : 'Subir voucher')
                    ->modalHeading(fn (GastoOperativo $record) => "Soportes del gasto {$record->numero}")
                    ->modalContent(fn (GastoOperativo $record) => view('dropi.partials.soportes-gasto', ['gasto' => $record]))
                    ->schema([self::campoSoportes('Agregar voucher, recibo o factura')->required()])
                    ->modalSubmitActionLabel('Guardar')
                    ->action(function (GastoOperativo $record, array $data) {
                        Gastos::adjuntar($record, $data['soportes']);
                        Notification::make()->title("Soporte guardado en {$record->numero}")->success()->send();
                    }),
                Action::make('reclasificar')->label('Reclasificar')->icon('heroicon-o-adjustments-horizontal')->color('gray')
                    ->visible(fn (GastoOperativo $record) => (bool) auth()->user()?->esContable() && $record->estado !== 'rechazado')
                    ->fillForm(fn (GastoOperativo $record) => [
                        'cuenta_puc' => $record->cuenta_puc,
                        'cuenta_por_pagar' => $record->cuenta_por_pagar,
                        'proveedor_id' => $record->proveedor_id,
                        'acreedor_id' => $record->acreedor_id,
                        'destino' => ($record->destino_fiscal ?? DestinoFiscal::Siigo)->value,
                        'motivo' => $record->motivo_destino,
                    ])
                    ->schema(fn (GastoOperativo $record) => [
                        self::campoTercero('proveedor_id', 'A quién se le compró')->required(filled($record->proveedor_id)),
                        self::campoTercero('acreedor_id', '¿Quién lo pagó? A él se le debe')
                            ->visible(filled($record->acreedor))->required(filled($record->acreedor_id)),
                        Select::make('cuenta_puc')->label('Cuenta del gasto')->searchable()
                            ->getSearchResultsUsing(fn (string $search) => PlanCuenta::query()
                                ->where('permite_movimiento', true)->where('activa', true)
                                ->where(fn ($q) => $q->where('codigo', 'like', "{$search}%")->orWhere('nombre', 'like', "%{$search}%"))
                                ->orderBy('codigo')->limit(30)->get()
                                ->mapWithKeys(fn ($c) => [$c->codigo => "{$c->codigo} · {$c->nombre}"])->all())
                            ->getOptionLabelUsing(fn ($value) => ($c = PlanCuenta::where('codigo', $value)->first()) ? "{$c->codigo} · {$c->nombre}" : $value),
                        self::campoCuentaPorPagar(),
                        Select::make('destino')->label('¿Se declara?')->required()->live()
                            ->options([DestinoFiscal::Siigo->value => 'Sí, va a SIIGO', DestinoFiscal::Interno->value => 'No, es interno']),
                        Textarea::make('motivo')->label('Por qué no se declara')->maxLength(300)
                            ->required(fn (Get $get) => $get('destino') === DestinoFiscal::Interno->value)
                            ->visible(fn (Get $get) => $get('destino') === DestinoFiscal::Interno->value),
                    ])
                    ->action(function (GastoOperativo $record, array $data) {
                        try {
                            // La línea no cambia: desde este panel el gasto sigue siendo de Dropi.
                            Gastos::reclasificar($record, $data['cuenta_puc'] ?? null, DestinoFiscal::from($data['destino']), $data['motivo'] ?? null,
                                cuentaPorPagar: $data['cuenta_por_pagar'] ?? null,
                                proveedorId: filled($data['proveedor_id'] ?? null) ? (int) $data['proveedor_id'] : null,
                                acreedorId: filled($data['acreedor_id'] ?? null) ? (int) $data['acreedor_id'] : null);
                        } catch (ValidationException $e) {
                            Notification::make()->title(collect($e->errors())->flatten()->first())->danger()->send();

                            return;
                        }
                        Notification::make()->title("Gasto {$record->numero} reclasificado y asiento rehecho")->success()->send();
                    }),
            ])
            ->emptyStateHeading('No hay gastos de Dropi');
    }
}
