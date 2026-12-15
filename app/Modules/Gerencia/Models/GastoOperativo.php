<?php

namespace App\Modules\Gerencia\Models;

use App\Models\Contacto;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class GastoOperativo extends Model
{
    use SoftDeletes;
    protected $table = 'gastos_operativos';
    protected $fillable = [
        'numero', 'fecha', 'categoria', 'descripcion', 'monto',
        'proveedor', 'factura_ref', 'metodo_pago', 'tipo',
        'solicita_id', 'aprueba_id', 'estado', 'notas', 'adjuntos',
        // Los dos ejes y la cuenta de gasto: las columnas existian desde la
        // migracion de octubre pero el modelo no las veia, asi que ningun
        // flujo podia llenarlas.
        'linea_negocio', 'destino_fiscal', 'motivo_destino', 'cuenta_puc',
        // De qué caja salió la plata, cuando se paga en efectivo. Sin esto el
        // gasto no deja rastro de cuál cajón se vació y el arqueo del día no
        // tiene con qué explicar los billetes que faltan.
        'caja_id',
        // Quién lo pagó por nosotros (se le debe), de qué banco salió y cuándo.
        'acreedor', 'cuenta_banco', 'pagado_el',
        // En qué cuenta queda la deuda hasta que se paga; vacía = la de la regla.
        'cuenta_por_pagar',
        // Las fichas de Terceros de a quién se le compró y de quién lo pagó.
        'proveedor_id', 'acreedor_id',
    ];
    protected $casts = [
        'fecha' => 'date',
        'pagado_el' => 'date',
        'monto' => 'decimal:2',
        'adjuntos' => 'array',
        // Sin el cast vuelven como string y cualquier `->label()` revienta.
        'linea_negocio' => \App\Modules\Contabilidad\Enums\LineaNegocio::class,
        'destino_fiscal' => \App\Modules\Contabilidad\Enums\DestinoFiscal::class,
    ];
    public function solicita(): BelongsTo { return $this->belongsTo(User::class, 'solicita_id'); }
    public function aprueba(): BelongsTo { return $this->belongsTo(User::class, 'aprueba_id'); }
    // Con las eliminadas: una deuda no pierde su tercero porque borren la ficha.
    public function terceroProveedor(): BelongsTo { return $this->belongsTo(Contacto::class, 'proveedor_id')->withTrashed(); }
    public function terceroAcreedor(): BelongsTo { return $this->belongsTo(Contacto::class, 'acreedor_id')->withTrashed(); }

    /** La ficha de a quién se le debe: quien lo pagó por nosotros o, si nadie, quien lo vendió. */
    public function tercero(): ?Contacto
    {
        return filled($this->acreedor) ? $this->terceroAcreedor : $this->terceroProveedor;
    }
}
