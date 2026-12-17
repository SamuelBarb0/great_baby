<?php

namespace App\Modules\Dropi\Filament\Pages;

use App\Auth\Permisos;
use App\Modules\Cartera\Models\FacturaVenta;
use App\Modules\Cartera\Models\PagoVenta;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Dropi\Actions\SaldoAFavor;
use App\Modules\Dropi\Actions\VentasDirectas;
use App\Support\PasoNoPermitido;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;
use Filament\Pages\Page;
use Livewire\Attributes\Url;

/**
 * Una factura de Dropi, dentro del panel de Dropi (23-nov-2026).
 *
 * El libro, los pagos recibidos, la wallet y el cruce de pedidos abrían la
 * factura en el ERP (/app/facturas/{id}) y la clienta terminaba en el ERP
 * principal. Muestra datos, líneas, pagos y el PDF de SIIGO.
 * Sólo abre facturas de la línea Dropi.
 *
 * 11-dic-2026 (audio de la señora Lahida): «Imprimir factura» con el PDF del
 * ERP —el de SIIGO sólo existe cuando la factura llegó a SIIGO— y «Registrar
 * pago» para la factura que ya pagaron y sigue con saldo. Ventas directas usa
 * las mismas dos acciones.
 */
class VerFacturaDropi extends Page
{
    protected static ?string $slug = 'factura-dropi';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'dropi.pages.ver-factura-dropi';

    #[Url]
    public ?int $factura = null;

    public static function canAccess(): bool
    {
        $u = auth()->user();

        return $u !== null && (Permisos::puede($u, 'dropi_wallet') || Permisos::puede($u, 'dropi_reportes') || Permisos::puede($u, 'facturas'));
    }

    /** La URL de la factura dentro de Dropi, o null si no hay factura. */
    public static function urlDe(?int $facturaId): ?string
    {
        return $facturaId ? static::getUrl(['factura' => $facturaId]) : null;
    }

    public function mount(): void
    {
        abort_unless($this->factura, 404);
        $this->getFactura();
    }

    public function getFactura(): FacturaVenta
    {
        return FacturaVenta::query()
            ->whereKey((int) $this->factura)
            ->where('linea_negocio', LineaNegocio::Dropi->value)
            ->with(['contacto:id,nombre_completo,numero_documento,tipo_documento', 'items', 'pagos'])
            ->firstOrFail();
    }

    public function getTitle(): string
    {
        return 'Factura '.$this->getFactura()->numero;
    }

    protected function getHeaderActions(): array
    {
        $f = $this->getFactura();

        return [
            self::accionImprimir(fn () => $f->id),
            self::accionRegistrarPago(fn () => $f->id),
            Action::make('pdf')->label('PDF de SIIGO')->icon('heroicon-o-document-arrow-down')->color('gray')
                ->visible(fn () => (bool) $f->siigo_id)
                ->url(route('app.facturas.siigo.pdf', $f->id, false), shouldOpenInNewTab: true),
        ];
    }

    /** Quién registra pagos desde Dropi: quien factura las ventas directas o quien tiene «pagos». */
    public static function puedeRegistrarPago(): bool
    {
        $u = auth()->user();

        return $u !== null && (Permisos::puedeAccion($u, 'facturas', 'crear') || Permisos::puede($u, 'pagos'));
    }

    /** ¿Puede este usuario bajar el PDF del ERP de esta factura desde Dropi? Ver FacturaPdfController. */
    public static function puedeImprimir(FacturaVenta $f): bool
    {
        return $f->linea_negocio === LineaNegocio::Dropi && static::canAccess();
    }

    /** «Imprimir factura»: el PDF del ERP en otra pestaña. $facturaId(?Model $record): ?int. */
    public static function accionImprimir(\Closure $facturaId, string $nombre = 'imprimir'): Action
    {
        return Action::make($nombre)->label('Imprimir factura')->icon('heroicon-o-printer')->color('gray')
            ->visible(fn (?Model $record = null) => (bool) $facturaId($record))
            ->url(fn (?Model $record = null) => ($id = $facturaId($record)) ? route('cartera.factura.pdf', $id, false) : null, shouldOpenInNewTab: true);
    }

    /**
     * «Registrar pago»: monto (por defecto el saldo), fecha, medio y referencia.
     * $facturaId(?Model $record): ?int — en una tabla recibe la fila; arriba de la página, null.
     */
    public static function accionRegistrarPago(\Closure $facturaId, string $nombre = 'registrarPago'): Action
    {
        $factura = fn (?Model $record) => ($id = $facturaId($record)) ? FacturaVenta::find($id) : null;
        $cop = fn (float $v) => '$'.number_format($v, 0, ',', '.');
        $aFavor = fn (?Model $record) => SaldoAFavor::de($factura($record)?->contacto_id);
        // Lo que falta por pagar después de gastar el saldo a favor, si se marcó.
        $falta = fn (?Model $record, bool $usar) => max(0.0, round((float) ($factura($record)?->saldo ?? 0) - ($usar ? $aFavor($record) : 0), 2));
        $sobra = fn (?Model $record, Get $get) => round((float) $get('monto') - $falta($record, (bool) $get('usar_favor')), 2);

        return Action::make($nombre)->label('Registrar pago')->icon('heroicon-o-banknotes')->color('success')
            ->visible(function (?Model $record = null) use ($factura) {
                $f = $factura($record);

                return $f !== null && (float) $f->saldo > 0.01 && self::puedeRegistrarPago()
                    && $f->estado !== \App\Modules\Cartera\Enums\EstadoFactura::Anulada;
            })
            ->modalHeading(fn (?Model $record = null) => 'Registrar pago · factura '.($factura($record)?->numero ?? ''))
            ->modalDescription(fn (?Model $record = null) => 'Debe $'.number_format((float) ($factura($record)?->saldo ?? 0), 0, ',', '.')
                .'. El pago baja el saldo y queda su recibo de caja con el asiento.')
            ->fillForm(fn (?Model $record = null) => ['monto' => (float) ($factura($record)?->saldo ?? 0), 'fecha' => now()->toDateString(), 'medio' => 'transferencia'])
            ->schema([
                // 17-dic-2026: lo que el cliente dejó de más en otro pago.
                Toggle::make('usar_favor')->live()
                    ->label(fn (?Model $record = null) => 'Usar su saldo a favor: '.$cop($aFavor($record)))
                    ->visible(fn (?Model $record = null) => $aFavor($record) > 0.01)
                    ->helperText(fn (Get $get, ?Model $record = null) => $get('usar_favor')
                        ? 'Se descuentan '.$cop(min($aFavor($record), (float) ($factura($record)?->saldo ?? 0))).' y falta por pagar '.$cop($falta($record, true)).'.' : null)
                    ->afterStateUpdated(fn (Set $set, $state, ?Model $record = null) => $set('monto', $falta($record, (bool) $state))),
                TextInput::make('monto')->label('Monto pagado')->numeric()->prefix('$')->required()->live(onBlur: true)
                    ->minValue(fn (Get $get) => $get('usar_favor') ? 0 : 1)
                    ->helperText('Lo que de verdad entró. Si es más de lo que debe, puede quedar a favor del cliente.'),
                Checkbox::make('dejar_favor')->accepted()
                    ->label(fn (Get $get, ?Model $record = null) => 'Dejar '.$cop($sobra($record, $get)).' a favor de '.($factura($record)?->contacto?->nombre_completo ?? 'el cliente'))
                    ->helperText('La factura queda pagada y lo demás se puede usar en otra factura del mismo cliente.')
                    ->validationMessages(['accepted' => 'Marque que lo demás queda a favor del cliente, o baje el monto.'])
                    ->visible(fn (Get $get, ?Model $record = null) => $sobra($record, $get) > 0.01),
                DatePicker::make('fecha')->label('Fecha del pago')->required()->maxDate(now())->native(false),
                Select::make('medio')->label('Medio de pago')->required()
                    ->options(fn () => \App\Modules\Cartera\Models\MetodoPago::where('activo', true)->orderBy('orden')->orderBy('nombre')->pluck('nombre', 'codigo')->all()
                        ?: ['transferencia' => 'Transferencia', 'efectivo' => 'Efectivo']),
                TextInput::make('referencia')->label('Referencia (opcional)')->maxLength(120)
                    ->placeholder('Ej.: número de la transferencia'),
                self::campoComprobante()->label('Comprobante de la transferencia (opcional)'),
            ])
            ->modalSubmitActionLabel('Registrar pago')
            ->action(function (array $data, ?Model $record = null) use ($factura, $cop) {
                $f = $factura($record);
                try {
                    VentasDirectas::cobrar((int) $f?->id, (float) $data['monto'], (bool) ($data['usar_favor'] ?? false), (bool) ($data['dejar_favor'] ?? false), (string) $data['fecha'],
                        (string) $data['medio'], $data['referencia'] ?? null, auth()->user(), $data['comprobante'] ?? null);
                } catch (PasoNoPermitido $e) {
                    Notification::make()->title('No se registró el pago')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }
                $f->refresh();
                Notification::make()->title("Pago registrado en {$f->numero}")
                    ->body('Saldo ahora: '.$cop((float) $f->saldo).'.'.(($queda = SaldoAFavor::de($f->contacto_id)) > 0.01 ? ' El cliente tiene '.$cop($queda).' a favor.' : ''))->success()->send();
            });
    }

    /** Foto o PDF de la transferencia, en el disco privado; se ve con la ruta cartera.pago.comprobante. */
    public static function campoComprobante(): FileUpload
    {
        return FileUpload::make('comprobante')
            ->disk('local')->directory('comprobantes-pago')->visibility('private')
            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'application/pdf'])
            ->maxSize(10240)
            ->helperText('Foto o PDF, hasta 10 MB.');
    }

    /** «Subir comprobante» en cada pago de la sección «Pagos» (el que se registró sin la foto). */
    public function subirComprobanteAction(): Action
    {
        return Action::make('subirComprobante')->label('Subir comprobante')->icon('heroicon-o-paper-clip')
            ->link()->size('sm')
            ->visible(fn () => self::puedeRegistrarPago())
            ->modalHeading('Subir comprobante del pago')
            ->schema([self::campoComprobante()->label('Comprobante')->required()])
            ->modalSubmitActionLabel('Guardar comprobante')
            ->action(function (array $data, array $arguments) {
                $pagoId = (int) ($arguments['pago'] ?? 0);
                // Sólo pagos de la factura abierta.
                abort_unless($this->getFactura()->pagos->contains('id', $pagoId), 404);
                try {
                    VentasDirectas::adjuntarComprobante($pagoId, (string) ($data['comprobante'] ?? ''));
                } catch (PasoNoPermitido $e) {
                    Notification::make()->title('No se guardó el comprobante')->body($e->getMessage())->danger()->send();

                    return;
                }
                Notification::make()->title('Comprobante guardado')->success()->send();
            });
    }

    /** ¿Puede este usuario abrir los comprobantes de este pago? Ver PagoComprobanteController. */
    public static function puedeVerComprobante(PagoVenta $pago): bool
    {
        return $pago->factura?->linea_negocio === LineaNegocio::Dropi && static::canAccess();
    }
}
