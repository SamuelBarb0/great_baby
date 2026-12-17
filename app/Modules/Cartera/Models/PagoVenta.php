<?php

namespace App\Modules\Cartera\Models;

use App\Models\Contacto;
use App\Models\User;
use App\Modules\Cartera\Enums\ClasificacionDiferencia;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

class PagoVenta extends Model implements AuditableContract
{
    use Auditable, SoftDeletes;

    protected $table = 'pagos_venta';

    /**
     * El cliente paga con lo que había dejado de más en otro pago. No entró
     * plata: `monto_recibido` es 0 y sólo hay `monto_aplicado`.
     */
    public const SALDO_FAVOR = 'saldo_favor';

    // Los hooks created/deleted/restored viven en PagoVentaObserver
    // (registrado en AppServiceProvider). Se movió fuera de booted() porque
    // el trait OwenIt\Auditing\Auditable intercepta algunos eventos.

    /**
     * Un borrado en masa también tiene que pasar por el observer.
     *
     * `where(...)->delete()` no instancia modelos y por tanto no dispara
     * `deleted`: el pago queda borrado y su asiento vivo. Ver PagoVentaBuilder.
     */
    /**
     * Verdadero mientras este pago se está borrando de a uno.
     *
     * Lo pone `PagoVentaBuilder::borrarDeAUno()` y lo lee el builder que este
     * modelo construya a continuación. Es lo que corta la recursión: sin esto,
     * `$pago->forceDelete()` vuelve a entrar al builder, que vuelve a cargar la
     * fila, que vuelve a llamar al modelo… hasta agotar la memoria.
     */
    public bool $borrandoDeAUno = false;

    public function newEloquentBuilder($query): PagoVentaBuilder
    {
        $builder = new PagoVentaBuilder($query);

        return $this->borrandoDeAUno ? $builder->marcarBorradoDirecto() : $builder;
    }

    // Re-audit DATOS #10 · $fillable coherente con FacturaVenta/MovimientoContable
    // ($guarded=['id']) + saving guard sobre factura_id post-creación (evita
    // re-apuntar un pago a otra factura después de contabilizar).
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(function (self $p) {
            // factura_id inmutable post-creación — cambiar el destino de un pago
            // dejaría el asiento contable con la ref vieja y descuadraría.
            if ($p->getOriginal('factura_id') && $p->isDirty('factura_id')) {
                throw new \RuntimeException(
                    "PagoVenta #{$p->id}: no se puede cambiar factura_id post-creación (rompe asiento contable)."
                );
            }
        });
    }

    protected $casts = [
        'fecha' => 'date',
        'monto_recibido' => 'decimal:2',
        'monto_aplicado' => 'decimal:2',
        'diferencia' => 'decimal:2',
        'clasificacion_diferencia' => ClasificacionDiferencia::class,
        'adjuntos' => 'array',
    ];

    public function factura(): BelongsTo
    {
        return $this->belongsTo(FacturaVenta::class, 'factura_id');
    }

    /*
     * Los dos ejes de un pago son los de SU FACTURA. No son columnas acá a
     * proposito: un pago con destino propio permitiria un pago «fiscal» de una
     * factura interna, que no significa nada y deja la CxC fiscal en negativo
     * —se abonaria en el libro fiscal una deuda que ahi nunca se cargo—.
     *
     * Con estos accesores el estampado de `MovimientoContable` los encuentra
     * solo, sin que cada sitio que asienta un pago tenga que acordarse.
     */

    public function getLineaNegocioAttribute(): ?\App\Modules\Contabilidad\Enums\LineaNegocio
    {
        return $this->factura?->linea_negocio;
    }

    public function getDestinoFiscalAttribute(): ?\App\Modules\Contabilidad\Enums\DestinoFiscal
    {
        return $this->factura?->destino_fiscal;
    }

    public function esSaldoAFavor(): bool
    {
        return $this->medio_pago === self::SALDO_FAVOR;
    }

    /** Lo que entró de más y quedó a favor del cliente. */
    public function quedoAFavor(): float
    {
        return max(0.0, round((float) $this->monto_recibido - (float) $this->monto_aplicado, 2));
    }

    /** Lo que se perdonó: la factura bajó más de lo que entró. */
    public function descuento(): float
    {
        return $this->esSaldoAFavor() ? 0.0 : max(0.0, round((float) $this->monto_aplicado - (float) $this->monto_recibido, 2));
    }

    public function nombreMedio(): string
    {
        return match ($this->medio_pago) {
            'wallet_dropi' => 'Wallet Dropi',
            self::SALDO_FAVOR => 'Saldo a favor',
            'tarjeta_debito' => 'Tarjeta débito',
            'tarjeta_credito' => 'Tarjeta crédito',
            default => ucfirst((string) $this->medio_pago),
        };
    }

    public function contacto(): BelongsTo
    {
        return $this->belongsTo(Contacto::class);
    }

    public function registrador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }
}
