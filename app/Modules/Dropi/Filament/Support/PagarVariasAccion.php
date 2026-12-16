<?php

namespace App\Modules\Dropi\Filament\Support;

use App\Models\Contacto;
use App\Modules\Cartera\Models\MetodoPago;
use App\Modules\Dropi\Actions\PagarVariasFacturas;
use App\Modules\Dropi\Filament\Pages\VerFacturaDropi;
use App\Support\PasoNoPermitido;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\HtmlString;

/** «Pagar varias facturas»: un solo pago del cliente, con descuento sobre el total. */
final class PagarVariasAccion
{
    public static function accion(): Action
    {
        return Action::make('pagarVarias')->label('Pagar varias facturas')->icon('heroicon-o-banknotes')->color('success')
            ->visible(fn () => VerFacturaDropi::puedeRegistrarPago())
            ->modalHeading('Un pago para varias facturas')
            ->modalDescription('Marque lo que el cliente está pagando. Todas quedan saldadas y el descuento se reparte según lo que debe cada una.')
            ->modalWidth('2xl')->modalSubmitActionLabel('Registrar pago')
            ->fillForm(fn () => ['fecha' => now('America/Bogota')->toDateString(), 'medio' => 'transferencia', 'tipo_descuento' => 'ninguno'])
            ->schema([
                Select::make('contacto_id')->label('Cliente')->required()->searchable()->live()
                    ->options(fn () => Contacto::whereIn('id', PagarVariasFacturas::porPagar()->reorder()->select('contacto_id'))->orderBy('nombre_completo')->get()
                        ->mapWithKeys(fn (Contacto $c) => [$c->id => trim(($c->razon_social ?: $c->nombre_completo).' · '.$c->numero_documento, ' ·')])->all())
                    ->helperText('Salen los que deben facturas de venta directa.')
                    ->afterStateUpdated(function (Set $set) {
                        $set('facturas', []);
                        $set('debe', null);
                    }),
                // Lo que se vio en pantalla: si alguien abona mientras tanto, no se registra otro valor.
                Hidden::make('debe'),
                CheckboxList::make('facturas')->label('Facturas que paga')->required()->live()->bulkToggleable()
                    ->options(fn (Get $get) => $get('contacto_id')
                        ? PagarVariasFacturas::porPagar((int) $get('contacto_id'))->get()->mapWithKeys(fn ($f) => [
                            $f->id => "{$f->numero} · ".$f->fecha_emision->format('d/m/Y').' · debe '.self::cop((float) $f->saldo),
                        ])->all() : [])
                    ->afterStateUpdated(fn (Get $get, Set $set) => $set('debe', self::debe((int) $get('contacto_id'), (array) $get('facturas'))))
                    ->visible(fn (Get $get) => filled($get('contacto_id'))),
                Grid::make(2)->schema([
                    Select::make('tipo_descuento')->label('Descuento')->required()->live()->selectablePlaceholder(false)
                        ->options(['ninguno' => 'Sin descuento', 'porcentaje' => 'En porcentaje', 'pesos' => 'En pesos'])
                        ->afterStateUpdated(function (Set $set) {
                            $set('porcentaje', null);
                            $set('pesos', null);
                        }),
                    TextInput::make('porcentaje')->label('Porcentaje')->suffix('%')->numeric()->required()->minValue(0.01)->maxValue(99)
                        ->live(debounce: 400)->visible(fn (Get $get) => $get('tipo_descuento') === 'porcentaje'),
                    CampoPesos::make('pesos')->label('Valor del descuento')->required()
                        ->live(debounce: 400)->visible(fn (Get $get) => $get('tipo_descuento') === 'pesos'),
                ]),
                Text::make(fn (Get $get) => self::cuenta($get))->visible(fn (Get $get) => filled($get('facturas'))),
                Grid::make(2)->schema([
                    DatePicker::make('fecha')->label('Fecha del pago')->required()
                        // El calendario manda la fecha con hora: contra «hoy» a secas, hoy salía como futura.
                        ->maxDate(now('America/Bogota')->endOfDay())->native(false),
                    Select::make('medio')->label('Medio de pago')->required()
                        ->options(fn () => MetodoPago::where('activo', true)->orderBy('orden')->orderBy('nombre')->pluck('nombre', 'codigo')->all()
                            ?: ['transferencia' => 'Transferencia', 'efectivo' => 'Efectivo']),
                ]),
                TextInput::make('referencia')->label('Referencia (opcional)')->maxLength(60)->placeholder('Ej.: número de la transferencia'),
                VerFacturaDropi::campoComprobante()->label('Comprobante de la transferencia (opcional)'),
            ])
            ->action(function (array $data) {
                try {
                    $pagos = PagarVariasFacturas::run($data['facturas'], (float) $data['debe'], $data['tipo_descuento'],
                        (float) ($data['porcentaje'] ?? $data['pesos'] ?? 0), substr((string) $data['fecha'], 0, 10), (string) $data['medio'],
                        $data['referencia'] ?? null, auth()->user(), $data['comprobante'] ?? null);
                } catch (PasoNoPermitido $e) {
                    Notification::make()->title('No se registró el pago')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }
                $n = $pagos->count();
                $descuento = (float) $pagos->sum('diferencia');
                Notification::make()->title($n === 1 ? 'Factura pagada' : "{$n} facturas pagadas")
                    ->body('Entraron '.self::cop((float) $pagos->sum('monto_recibido')).($descuento > 0 ? ', con '.self::cop($descuento).' de descuento' : '').'.')
                    ->success()->persistent()->send();
            });
    }

    private static function debe(int $contactoId, array $facturas): float
    {
        return round((float) PagarVariasFacturas::porPagar($contactoId)->whereKey($facturas)->sum('saldo'), 2);
    }

    /** «Debe − descuento = entra», a la vista antes de registrar. */
    private static function cuenta(Get $get): HtmlString
    {
        $debe = self::debe((int) $get('contacto_id'), (array) $get('facturas'));
        $tipo = (string) $get('tipo_descuento');
        $valor = $tipo === 'pesos' ? CampoPesos::aNumero($get('pesos')) : (float) $get('porcentaje');
        $descuento = PagarVariasFacturas::descuento($debe, $tipo, (float) $valor);

        return new HtmlString('Debe <strong>'.self::cop($debe).'</strong>'
            .($descuento > 0 ? ' − descuento <strong>'.self::cop($descuento).'</strong>' : '')
            .($descuento < $debe ? ' = tiene que entrar <strong>'.self::cop($debe - $descuento).'</strong>' : ' · el descuento no puede ser todo lo que debe'));
    }

    private static function cop(float $v): string
    {
        return '$ '.number_format($v, fmod($v, 1) ? 2 : 0, ',', '.');
    }
}
