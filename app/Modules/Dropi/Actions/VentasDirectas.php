<?php

namespace App\Modules\Dropi\Actions;

use App\Models\User;
use App\Modules\Cartera\Actions\CrearFacturaManual;
use App\Modules\Cartera\Actions\SiguienteConsecutivoFactura;
use App\Modules\Cartera\Models\FacturaVenta;
use App\Modules\Cartera\Models\MovimientoContable;
use App\Modules\Cartera\Models\NotaCredito;
use App\Modules\Cartera\Models\PagoVenta;
use App\Modules\Contabilidad\Enums\DestinoFiscal;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Dropi\Enums\CategoriaUbicacion;
use App\Modules\Dropi\Models\InventarioMovimiento;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use App\Modules\Dropi\Models\VentaDirecta;
use App\Modules\Dropi\Services\CatalogoDropi;
use App\Modules\Dropi\Support\CuentasDropi;
use App\Modules\Inventario\Support\BodegaDeSalida;
use App\Modules\Inventario\Support\CostoPromedio;
use App\Support\PasoNoPermitido;
use Illuminate\Support\Facades\DB;

/**
 * Ventas directas del e-commerce (Lahida, reunión del 30-nov-2026): la
 * cotización, el pedido y la factura de los clientes que no compran por Dropi,
 * desde el panel de Dropi.
 *
 *   guardar()  — crea o corrige la cotización o el pedido (precios con IVA, como Dropi).
 *   aceptar()  — la cotización pasa a pedido.
 *   crearPedido() — «Nuevo pedido» (3-dic-2026): nace como pedido, sin cotización
 *                ni «Aceptar», que era un paso de más para la bodega.
 *   agregarPorCodigo() — suma a los renglones el producto escaneado con la pistola.
 *   facturar() — en UNA transacción: la factura (CrearFacturaManual, línea
 *                Dropi, con su destino fiscal) y la salida del inventario con
 *                su costo promedio y el asiento de costo de ventas con las
 *                cuentas de Dropi. O sale todo o no sale nada: ni factura sin
 *                salida ni salida sin factura.
 *   anular()   — una cotización o un pedido que no se va a facturar.
 *
 * Domicilio y otros servicios (audio del 11-dic-2026: «a veces cobran el
 * domicilio» y la factura tiene que dar lo mismo que la consignación). Un
 * producto SIN control de stock (servicio) se factura como cualquier línea pero
 * no pide inventario ni sale del kardex ni carga costo de ventas. «Agregar
 * domicilio» agrega el servicio DOMICILIO; el concepto («Domicilio Cra 27») es
 * opcional y, si se escribe, es el que sale en la factura.
 *   anularFactura() — una venta ya facturada: nota crédito, la mercancía de
 *                vuelta al inventario y el reverso del costo de ventas.
 *
 * No toca el flujo B2B de Great Baby (cartera, rutas, vendedores, comisiones).
 */
final class VentasDirectas
{
    public const REFERENCIA = 'dropi_venta_directa';

    /** El servicio de «Agregar domicilio» (Samuel, 11-dic-2026: «Solo DOMICILIO»). */
    public const REF_DOMICILIO = 'DOMICILIO';

    public static function domicilio(): ?Producto
    {
        return Producto::where('referencia', self::REF_DOMICILIO)->where('activo', true)->first();
    }

    /** Lo que se escoge cuando el color no está en la lista: no sale en la factura. */
    public const SIN_ESPECIFICAR = 'Otro / sin especificar';

    /**
     * Los colores que tiene en Dropi un producto que el ERP maneja sin variantes
     * (video de bodega, 15-dic-2026: la pistola suma las dos abejas en un renglón
     * y no deja decir cuál es la negra). Vacío si no tiene o si va por variantes.
     * Se lee del catálogo una vez por petición: el formulario lo pide por renglón.
     *
     * @return list<string>
     */
    public static function variacionesDropi(?Producto $p): array
    {
        if (! $p || $p->desglose_stock) {
            return [];
        }

        return once(fn () => app(CatalogoDropi::class)->variacionesPorProducto())[$p->id] ?? [];
    }

    /** Un servicio (domicilio, empaque…): se factura sin tocar el inventario. */
    public static function sinInventario(?Producto $p): bool
    {
        return $p !== null && $p->stock_control === false;
    }

    /**
     * @param  array{contacto_id:int, fecha?:?string, valida_hasta?:?string, observaciones?:?string,
     *     destino_fiscal?:?string, motivo_destino?:?string,
     *     items: list<array{producto_id:int, variante_id?:?int, variacion?:?string, descripcion?:?string, cantidad:float, precio_unit:float, descuento_pct?:?float}>}  $datos
     */
    public static function guardar(array $datos, User $quien, ?VentaDirecta $venta = null): VentaDirecta
    {
        if ($venta && ! in_array($venta->estado, [VentaDirecta::COTIZACION, VentaDirecta::PEDIDO], true)) {
            throw new PasoNoPermitido('Sólo se corrige una cotización o un pedido: este documento ya está '.mb_strtolower($venta->etiquetaEstado()).'.');
        }
        $items = array_values(array_filter($datos['items'] ?? [], fn ($i) => (float) ($i['cantidad'] ?? 0) > 0 && ! empty($i['producto_id'])));
        if (! $items) {
            throw new PasoNoPermitido('Agregue al menos un producto con cantidad.');
        }
        foreach ($items as $i) {
            $p = Producto::find((int) $i['producto_id']);
            if (! $p) {
                throw new PasoNoPermitido('Un producto de la cotización ya no existe.');
            }
            if ($p->desglose_stock && empty($i['variante_id'])) {
                throw new PasoNoPermitido("{$p->referencia} se maneja por variantes: escoja cuál (color, talla).");
            }
            if (! empty($i['variante_id']) && (int) ProductoVariante::whereKey((int) $i['variante_id'])->value('producto_id') !== $p->id) {
                throw new PasoNoPermitido("La variante escogida no es de {$p->referencia}.");
            }
            if (trim((string) ($i['variacion'] ?? '')) === '' && self::variacionesDropi($p)) {
                throw new PasoNoPermitido("Escoja el color o diseño de {$p->referencia} · {$p->nombre}.");
            }
            if ((float) ($i['precio_unit'] ?? 0) <= 0) {
                throw new PasoNoPermitido(self::sinInventario($p)
                    ? 'Escriba el valor de «'.(trim((string) ($i['descripcion'] ?? '')) ?: $p->nombre).'».'
                    : "{$p->referencia} no tiene precio.");
            }
        }
        $destino = DestinoFiscal::tryFrom((string) ($datos['destino_fiscal'] ?? '')) ?? DestinoFiscal::porDefecto();
        if ($destino !== DestinoFiscal::Siigo && trim((string) ($datos['motivo_destino'] ?? '')) === '') {
            throw new PasoNoPermitido('Para que la venta no vaya a lo fiscal hay que escribir por qué.');
        }

        return DB::transaction(function () use ($datos, $quien, $venta, $items, $destino) {
            $venta ??= new VentaDirecta(['numero' => self::siguienteNumero(), 'estado' => VentaDirecta::COTIZACION, 'user_id' => $quien->id]);
            $venta->fill([
                'contacto_id' => (int) $datos['contacto_id'],
                'fecha' => $datos['fecha'] ?? now('America/Bogota')->toDateString(),
                'valida_hasta' => $datos['valida_hasta'] ?? null,
                'observaciones' => $datos['observaciones'] ?? null,
                'destino_fiscal' => $destino,
                'motivo_destino' => $destino === DestinoFiscal::Siigo ? null : trim((string) $datos['motivo_destino']),
            ])->save();

            $venta->items()->delete();
            foreach ($items as $i) {
                $p = Producto::find((int) $i['producto_id']);
                $v = ! empty($i['variante_id']) ? ProductoVariante::find((int) $i['variante_id']) : null;
                // Un producto con variantes ya dice su color con la variante.
                $variacion = $p->desglose_stock ? '' : mb_substr(trim((string) ($i['variacion'] ?? '')), 0, 120);
                $detalle = $v
                    ? collect([$v->color_nombre, $v->diseno_nombre, $v->talla])->filter()->implode(' · ')
                    : ($variacion === self::SIN_ESPECIFICAR ? '' : $variacion);
                $venta->items()->create([
                    'producto_id' => $p->id,
                    'variante_id' => $v?->id,
                    'variacion' => $variacion ?: null,
                    'descripcion' => mb_substr(trim((string) ($i['descripcion'] ?? '')) ?: trim($p->nombre.($detalle !== '' ? ' · '.$detalle : '')), 0, 255),
                    'cantidad' => round((float) $i['cantidad'], 3),
                    'precio_unit' => round((float) $i['precio_unit'], 2),
                    'descuento_pct' => min(100, max(0, (float) ($i['descuento_pct'] ?? 0))),
                ]);
            }
            $venta->update(['total' => round($venta->items()->get()->sum(fn ($it) => $it->total()), 2)]);

            return $venta->refresh();
        });
    }

    /** «Nuevo pedido»: se guarda y queda como pedido en el mismo paso. */
    public static function crearPedido(array $datos, User $quien): VentaDirecta
    {
        return DB::transaction(fn () => self::aceptar(self::guardar($datos, $quien)));
    }

    /**
     * El buscador de «Producto» (video de bodega, 10-dic-2026: con la caja vacía
     * no salía nada y «Bicicleta azul» no encontraba nada). Sin texto, los
     * productos activos por nombre; con texto, cada palabra tiene que estar en la
     * referencia, el nombre o el color, diseño o código de barras de una variante.
     * En la referencia no cuentan guiones, espacios ni puntos (10-dic-2026: «xt606»
     * no encontraba el XT-606).
     *
     * @return array<int, string>
     */
    public static function buscarProductos(string $texto = '', int $limite = 50): array
    {
        $palabras = array_values(array_filter(preg_split('/\s+/', trim($texto)) ?: [], fn ($w) => $w !== ''));

        $q = Producto::query()->where('activo', true);
        foreach ($palabras as $w) {
            $like = '%'.addcslashes($w, '%_\\').'%';
            $pegada = str_replace(['-', '.', ' '], '', $w);
            $likePegada = '%'.addcslashes($pegada, '%_\\').'%';
            $q->where(fn ($q) => $q->where('referencia', 'like', $like)->orWhere('nombre', 'like', $like)
                ->when($pegada !== '', fn ($q) => $q->orWhereRaw("REPLACE(REPLACE(REPLACE(referencia, '-', ''), '.', ''), ' ', '') LIKE ?", [$likePegada]))
                // Por las otras referencias también (16-dic-2026): «XT-601» es la bicicleta
                //   con canasto, y quien no la encontraba volvía a crearla.
                ->orWhereHas('referenciasAlternas', fn ($r) => $r->where('referencia', 'like', $like)
                    ->when($pegada !== '', fn ($r) => $r->orWhereRaw("REPLACE(REPLACE(REPLACE(referencia, '-', ''), '.', ''), ' ', '') LIKE ?", [$likePegada])))
                ->orWhereHas('variantes', fn ($v) => $v->where('color_nombre', 'like', $like)
                    ->orWhere('diseno_nombre', 'like', $like)->orWhere('codigo_barras', 'like', $like)));
        }

        return $q->orderBy('nombre')->limit($limite)->get()
            ->mapWithKeys(fn (Producto $p) => [$p->id => "{$p->referencia} · {$p->nombre}"])->all();
    }

    /**
     * La pistola en «Nuevo pedido»: el código (barras de la variante, referencia
     * del agregado o código corto de la etiqueta, como en la Estación de Empaque)
     * suma una unidad si el producto ya está en el pedido o agrega el renglón con
     * el precio de Dropi. Los renglones vacíos se quitan.
     *
     * Si el color se escoge a mano (ver `variacionesDropi()`), suma al renglón que
     * todavía no lo tiene; con todos escogidos abre otro, para el color siguiente.
     *
     * @param  array<string, array<string, mixed>>  $items  los renglones del formulario
     * @return array{items: array<string, array<string, mixed>>, ok: bool, mensaje: string}
     */
    public static function agregarPorCodigo(array $items, string $codigo): array
    {
        $codigo = strtoupper(trim($codigo));
        if ($codigo === '') {
            return ['items' => $items, 'ok' => false, 'mensaje' => ''];
        }

        [$variante, $agregado] = ProcesarEscaneoEmpaque::productoDelCodigo($codigo);
        $producto = $variante?->producto ?? $agregado;
        if (! $producto) {
            return ['items' => $items, 'ok' => false, 'mensaje' => "✖ {$codigo} no es de ningún producto."];
        }

        $nombre = $producto->referencia.' · '.$producto->nombre
            .($variante ? ' · '.collect([$variante->color_nombre, $variante->diseno_nombre, $variante->talla])->filter()->implode(' · ') : '');
        $items = array_filter($items, fn ($i) => ! empty($i['producto_id']));
        $pideColor = ! $variante && self::variacionesDropi($producto) !== [];
        $aviso = $pideColor ? ' · escoja el color abajo' : '';

        foreach ($items as $k => $i) {
            if ((int) $i['producto_id'] === $producto->id && (int) ($i['variante_id'] ?? 0) === (int) ($variante?->id ?? 0)
                && ! ($pideColor && trim((string) ($i['variacion'] ?? '')) !== '')) {
                $items[$k]['cantidad'] = (float) ($i['cantidad'] ?? 0) + 1;

                return ['items' => $items, 'ok' => true, 'mensaje' => "✓ {$nombre} · ahora {$items[$k]['cantidad']}{$aviso}"];
            }
        }

        $precio = $variante?->precio_dropi ?: $producto->precio_dropi;
        $items[(string) \Illuminate\Support\Str::uuid()] = [
            'producto_id' => $producto->id,
            'variante_id' => $variante?->id,
            'variacion' => null,
            'cantidad' => 1,
            'precio_unit' => $precio ? (float) $precio : null,
            'descuento_pct' => 0,
        ];

        return ['items' => $items, 'ok' => true, 'mensaje' => "✓ {$nombre}".($precio ? '' : ' · ponga el precio').$aviso];
    }

    public static function aceptar(VentaDirecta $venta): VentaDirecta
    {
        if ($venta->estado !== VentaDirecta::COTIZACION) {
            throw new PasoNoPermitido('Sólo una cotización se convierte en pedido.');
        }
        $venta->update(['estado' => VentaDirecta::PEDIDO, 'aceptada_at' => now()]);

        return $venta;
    }

    public static function anular(VentaDirecta $venta): VentaDirecta
    {
        if (! in_array($venta->estado, [VentaDirecta::COTIZACION, VentaDirecta::PEDIDO], true)) {
            throw new PasoNoPermitido('Una venta facturada no se anula aquí: use «Anular factura».');
        }
        $venta->update(['estado' => VentaDirecta::ANULADA]);

        return $venta;
    }

    /**
     * Anula una venta ya facturada (Lahida, 11-dic-2026: «¿por dónde cancelo
     * esas facturas?»). Antes la única salida era la nota crédito del ERP, que
     * baja la plata pero deja la mercancía fuera del inventario y la venta en
     * «Facturada».
     *
     * En UNA transacción, lo contrario de facturar():
     *   · la nota crédito por lo que le queda a la factura (el observer de la
     *     NC hace su asiento, le baja el saldo y la manda a SIIGO);
     *   · las unidades vuelven a la ubicación de la que salieron, con el mismo
     *     costo;
     *   · el asiento contrario del costo de ventas;
     *   · la venta queda «Anulada».
     */
    /**
     * El pago de una factura de Dropi desde el panel de Dropi (audio de la
     * señora Lahida, 11-dic-2026: «ya me lo pagaron y aparece con saldo»).
     *
     * Hace lo mismo que «Registrar pago» de /app/pagos: crea el PagoVenta y
     * su observer escribe el recibo de caja, el asiento y baja el saldo. Lo
     * recibido es lo aplicado (sin diferencias que clasificar). Un pago por
     * más del saldo se rechaza, salvo que se confirme que lo demás queda a
     * favor del cliente ($dejarAFavor; ver SaldoAFavor).
     *
     * $comprobante: ruta en el disco «local» (privado) de la foto o el PDF de
     * la transferencia; va a `pagos_venta.adjuntos` (lista de rutas).
     */
    public static function registrarPago(int $facturaId, float $monto, string $fecha, string $medio, ?string $referencia, User $quien, ?string $comprobante = null, bool $dejarAFavor = false): \App\Modules\Cartera\Models\PagoVenta
    {
        $monto = round($monto, 2);
        if ($monto <= 0) {
            throw new PasoNoPermitido('El monto del pago tiene que ser mayor que cero.');
        }
        if ($fecha > now()->toDateString()) {
            throw new PasoNoPermitido('No se puede registrar un pago con fecha futura.');
        }

        return DB::transaction(function () use ($facturaId, $monto, $fecha, $medio, $referencia, $quien, $comprobante, $dejarAFavor) {
            $factura = FacturaVenta::whereKey($facturaId)
                ->where('linea_negocio', LineaNegocio::Dropi->value)
                ->lockForUpdate()->firstOrFail();
            if ($factura->estado === \App\Modules\Cartera\Enums\EstadoFactura::Anulada) {
                throw new PasoNoPermitido('Esa factura está anulada: no se le pueden aplicar pagos.');
            }
            $saldo = (float) $factura->saldo;
            if ($saldo <= 0.01) {
                throw new PasoNoPermitido("La factura {$factura->numero} ya está pagada.");
            }
            $aFavor = $monto > $saldo + 0.01 ? round($monto - $saldo, 2) : 0.0;
            if ($aFavor > 0 && ! $dejarAFavor) {
                throw new PasoNoPermitido('El pago es de $'.number_format($monto, 0, ',', '.').' y la factura debe $'
                    .number_format($saldo, 0, ',', '.').': baje el monto o marque que lo demás queda a favor del cliente.');
            }
            if ($aFavor > 0 && SaldoAFavor::esDeVarios($factura->contacto)) {
                throw new PasoNoPermitido('La factura está a nombre de «'.($factura->contacto?->nombre_completo ?? 'nadie').'», que usan varios clientes: el saldo a favor de uno lo gastaría otro. '
                    .'Facture a nombre de la persona que pagó, o registre sólo lo que debe esta factura.');
            }

            return \App\Modules\Cartera\Models\PagoVenta::create([
                'factura_id' => $factura->id,
                'contacto_id' => $factura->contacto_id,
                'fecha' => $fecha,
                'monto_recibido' => $monto,
                'monto_aplicado' => round($monto - $aFavor, 2),
                // Negativa = sobrepago (ver la migración de pagos_venta).
                'diferencia' => 0 - $aFavor,
                'clasificacion_diferencia' => $aFavor > 0 ? \App\Modules\Cartera\Enums\ClasificacionDiferencia::SobrePago : null,
                'medio_pago' => $medio,
                'referencia' => filled($referencia) ? trim($referencia) : null,
                'registrado_por' => $quien->id,
                'adjuntos' => filled($comprobante) ? [$comprobante] : null,
            ]);
        });
    }

    /**
     * Lo que hace «Registrar pago»: primero gasta el saldo a favor, si se
     * pidió, y después registra lo que entró. O queda todo o no queda nada.
     */
    public static function cobrar(int $facturaId, float $monto, bool $usarAFavor, bool $dejarAFavor, string $fecha, string $medio, ?string $referencia, User $quien, ?string $comprobante = null): void
    {
        if ($fecha > now()->toDateString()) {
            throw new PasoNoPermitido('No se puede registrar un pago con fecha futura.');
        }
        DB::transaction(function () use ($facturaId, $monto, $usarAFavor, $dejarAFavor, $fecha, $medio, $referencia, $quien, $comprobante) {
            if ($usarAFavor) {
                SaldoAFavor::usar($facturaId, $fecha, $quien);
            }
            // Con saldo a favor puede no entrar nada más.
            if (! $usarAFavor || round($monto, 2) > 0) {
                self::registrarPago($facturaId, $monto, $fecha, $medio, $referencia, $quien, $comprobante, $dejarAFavor);
            }
        });
    }

    /**
     * Sube el comprobante a un pago ya registrado de una factura de Dropi
     * (el que se guardó sin la foto de la transferencia). Se suma a los que
     * tenga: no reemplaza ninguno. `adjuntos` no es campo contable, así que
     * el observer no rehace el asiento.
     */
    public static function adjuntarComprobante(int $pagoId, string $comprobante): \App\Modules\Cartera\Models\PagoVenta
    {
        if (blank($comprobante)) {
            throw new PasoNoPermitido('Escoja el archivo del comprobante.');
        }

        return DB::transaction(function () use ($pagoId, $comprobante) {
            $pago = \App\Modules\Cartera\Models\PagoVenta::whereKey($pagoId)
                ->whereHas('factura', fn ($q) => $q->where('linea_negocio', LineaNegocio::Dropi->value))
                ->lockForUpdate()->firstOrFail();
            $pago->adjuntos = array_values([...($pago->adjuntos ?? []), $comprobante]);
            $pago->save();

            return $pago;
        });
    }

    public static function anularFactura(VentaDirecta $venta, string $motivo, User $quien): NotaCredito
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 10) {
            throw new PasoNoPermitido('Escriba el motivo de la anulación (al menos 10 letras): va en la nota crédito.');
        }

        return DB::transaction(function () use ($venta, $motivo, $quien) {
            $venta = VentaDirecta::whereKey($venta->id)->lockForUpdate()->firstOrFail();
            if ($venta->estado !== VentaDirecta::FACTURADA || ! $venta->factura_venta_id) {
                throw new PasoNoPermitido('Sólo se anula una venta facturada: esta está '.mb_strtolower($venta->etiquetaEstado()).'.');
            }
            $factura = FacturaVenta::whereKey($venta->factura_venta_id)->lockForUpdate()->firstOrFail();

            // ---- La nota crédito, por lo que no tenga ya otra NC ----
            $previas = (float) NotaCredito::where('factura_id', $factura->id)->whereNotIn('estado', ['anulada', 'rechazada'])->sum('valor');
            $valor = round((float) $factura->total - $previas, 2);
            if ($valor <= 0) {
                throw new PasoNoPermitido("La factura {$factura->numero} ya tiene notas crédito por todo su valor.");
            }
            $prefijo = strtoupper(trim((setting('empresa.prefijo_nc_dian') ?: 'NC').'-'));
            $rangoNc = (int) setting('empresa.rango_hasta_nc', 0) ?: null;
            $numeroCompleto = SiguienteConsecutivoFactura::run($prefijo, 4, $rangoNc);
            $nc = NotaCredito::create([
                'prefijo' => rtrim($prefijo, '-'),
                'numero' => (int) preg_replace('/\D/', '', substr($numeroCompleto, strlen($prefijo))),
                'factura_id' => $factura->id,
                'motivo' => "Anulación venta directa {$venta->numero}: {$motivo}",
                'valor' => $valor,
                'estado' => 'borrador',
            ]);

            // ---- Las unidades vuelven a donde salieron, con su costo ----
            $salidas = InventarioMovimiento::query()
                ->where('referencia_tipo', self::REFERENCIA)->where('referencia_id', $venta->id)
                ->selectRaw('variante_id, producto_id, ubicacion_id, -SUM(cantidad) as unidades, -SUM(cantidad * COALESCE(costo_unit, 0)) as valor')
                ->groupBy('variante_id', 'producto_id', 'ubicacion_id')
                ->havingRaw('SUM(cantidad) < 0')
                ->get();

            $porProducto = [];
            foreach ($salidas as $s) {
                $unidades = (int) $s->unidades;
                $costo = round((float) $s->valor / $unidades, 2);
                InventarioMovimiento::create([
                    'variante_id' => $s->variante_id,
                    'producto_id' => $s->producto_id,
                    'ubicacion_id' => $s->ubicacion_id,
                    'tipo' => 'ingreso',
                    'cantidad' => $unidades,
                    'costo_unit' => $costo > 0 ? $costo : null,
                    'referencia_tipo' => self::REFERENCIA,
                    'referencia_id' => $venta->id,
                    'user_id' => $quien->id,
                    'notas' => "Anulación venta directa {$venta->numero} · {$nc->numeroCompleto()}",
                ]);
                if ((float) $s->valor > 0) {
                    $porProducto[(int) $s->producto_id] = ($porProducto[(int) $s->producto_id] ?? 0) + (float) $s->valor;
                }
            }

            // ---- El asiento contrario del costo de ventas ----
            $lineas = [];
            $fecha = now('America/Bogota')->toDateString();
            foreach ($porProducto as $productoId => $valorCosto) {
                $producto = Producto::find($productoId);
                $base = ['fecha' => $fecha, 'origen_type' => VentaDirecta::class, 'origen_id' => $venta->id,
                    'linea_negocio' => LineaNegocio::Dropi, 'user_id' => $quien->id];
                $ref = $producto?->referencia ?? '';
                $lineas[] = $base + ['cuenta_puc' => CuentasDropi::inventario($producto), 'debe' => round($valorCosto, 2), 'haber' => 0,
                    'descripcion' => "Reingreso inventario {$ref} · anulación venta directa {$venta->numero}"];
                $lineas[] = $base + ['cuenta_puc' => CuentasDropi::costo($producto), 'debe' => 0, 'haber' => round($valorCosto, 2),
                    'descripcion' => "Reverso costo de venta {$ref} · anulación venta directa {$venta->numero}"];
            }
            if ($lineas) {
                MovimientoContable::registrarAsientoAtomico($lineas);
            }

            // Lo que se pagó con saldo a favor vuelve a quedar a favor del cliente.
            PagoVenta::where('factura_id', $factura->id)->where('medio_pago', PagoVenta::SALDO_FAVOR)->delete();

            $venta->update(['estado' => VentaDirecta::ANULADA]);

            return $nc;
        });
    }

    /**
     * Factura el pedido y lo saca del inventario con su costo.
     *
     * Sale de las bodegas de venta (la de más saldo), primero de sus estantes,
     * igual que el empaque de Dropi. Sin saldo suficiente no factura nada.
     */
    public static function facturar(VentaDirecta $venta, User $quien): VentaDirecta
    {
        if ($venta->estado !== VentaDirecta::PEDIDO) {
            throw new PasoNoPermitido($venta->estado === VentaDirecta::COTIZACION
                ? 'Primero hay que aceptar la cotización (pasarla a pedido).'
                : 'Esta venta ya está '.mb_strtolower($venta->etiquetaEstado()).'.');
        }

        return DB::transaction(function () use ($venta, $quien) {
            $venta = VentaDirecta::whereKey($venta->id)->lockForUpdate()->firstOrFail();
            if ($venta->estado !== VentaDirecta::PEDIDO) {
                throw new PasoNoPermitido('Esta venta ya cambió de estado: recargue la página.');
            }
            $venta->load('items.producto.impuesto', 'items.variante');

            // ---- De dónde sale cada sujeto y si alcanza ----
            // Los servicios (domicilio) no salen de ninguna bodega.
            $porSujeto = [];
            foreach ($venta->items as $it) {
                if (self::sinInventario($it->producto)) {
                    continue;
                }
                $clave = CostoPromedio::clave($it->variante_id, $it->variante_id ? null : $it->producto_id);
                $porSujeto[$clave] ??= ['variante_id' => $it->variante_id, 'producto_id' => $it->variante_id ? null : $it->producto_id, 'cantidad' => 0, 'item' => $it];
                $porSujeto[$clave]['cantidad'] += (int) ceil((float) $it->cantidad);
            }
            $sujetos = array_map(fn ($s) => ['variante_id' => $s['variante_id'], 'producto_id' => $s['producto_id']], array_values($porSujeto));
            $bodegas = $sujetos ? BodegaDeSalida::resolver($sujetos, null, [CategoriaUbicacion::Venta->value]) : [];

            $faltan = [];
            foreach ($porSujeto as $clave => $s) {
                $saldo = isset($bodegas[$clave]) ? self::saldo($s, InventarioUbicacion::laSedeYSusPosiciones($bodegas[$clave])) : 0;
                if ($saldo < $s['cantidad']) {
                    $faltan[] = "{$s['item']->descripcion}: pide {$s['cantidad']}, hay ".max(0, $saldo);
                }
            }
            if ($faltan) {
                throw new PasoNoPermitido('No alcanza el inventario: '.implode(' · ', $faltan).'.');
            }

            // ---- La factura ----
            $factura = CrearFacturaManual::run([
                'contacto_id' => $venta->contacto_id,
                'fecha_emision' => now('America/Bogota')->toDateString(),
                'linea_negocio' => LineaNegocio::Dropi->value,
                'destino_fiscal' => $venta->destino_fiscal?->value,
                'motivo_destino' => $venta->motivo_destino,
                'observaciones' => trim("Venta directa {$venta->numero}. ".($venta->observaciones ?? '')),
                'items' => $venta->items->map(function ($it) {
                    $iva = (float) ($it->producto?->impuesto?->porcentaje ?? 0);

                    return [
                        'producto_id' => $it->producto_id,
                        'descripcion' => $it->descripcion,
                        'cantidad' => (float) $it->cantidad,
                        // El precio va con IVA (como en Dropi): la factura lleva la base.
                        'precio_unit' => round((float) $it->precio_unit / (1 + $iva / 100), 2),
                        'descuento_pct' => (float) $it->descuento_pct,
                        'impuesto_pct' => $iva,
                    ];
                })->all(),
            ], $quien->id);

            // ---- La salida del inventario y su costo ----
            $asiento = [];
            foreach ($porSujeto as $clave => $s) {
                $sede = $bodegas[$clave];
                $ubicaciones = InventarioUbicacion::laSedeYSusPosiciones($sede);
                $costo = (float) (CostoPromedio::porUbicaciones([['variante_id' => $s['variante_id'], 'producto_id' => $s['producto_id']]], $ubicaciones)[$clave] ?? 0);
                foreach (self::repartir($s, $ubicaciones, $sede) as $ubi => $cuanto) {
                    InventarioMovimiento::create([
                        'variante_id' => $s['variante_id'],
                        'producto_id' => $s['item']->producto_id,
                        'ubicacion_id' => $ubi,
                        'tipo' => 'egreso',
                        'cantidad' => -$cuanto,
                        'costo_unit' => $costo > 0 ? $costo : null,
                        'referencia_tipo' => self::REFERENCIA,
                        'referencia_id' => $venta->id,
                        'user_id' => $quien->id,
                        'notas' => "Venta directa {$venta->numero} · factura {$factura->numero}",
                    ]);
                }
                if ($costo > 0) {
                    $asiento[] = ['producto' => $s['item']->producto, 'valor' => round($costo * $s['cantidad'], 2)];
                }
            }

            $lineas = [];
            $fecha = now('America/Bogota')->toDateString();
            foreach ($asiento as $a) {
                $base = ['fecha' => $fecha, 'origen_type' => VentaDirecta::class, 'origen_id' => $venta->id,
                    'linea_negocio' => LineaNegocio::Dropi, 'user_id' => $quien->id];
                $ref = $a['producto']?->referencia ?? '';
                $lineas[] = $base + ['cuenta_puc' => CuentasDropi::costo($a['producto']), 'debe' => $a['valor'], 'haber' => 0,
                    'descripcion' => "Costo de venta {$ref} · venta directa {$venta->numero}"];
                $lineas[] = $base + ['cuenta_puc' => CuentasDropi::inventario($a['producto']), 'debe' => 0, 'haber' => $a['valor'],
                    'descripcion' => "Salida inventario {$ref} · venta directa {$venta->numero}"];
            }
            MovimientoContable::registrarAsientoAtomico($lineas);

            $venta->update(['estado' => VentaDirecta::FACTURADA, 'factura_venta_id' => $factura->id, 'facturada_at' => now()]);

            return $venta->refresh();
        });
    }

    private static function saldo(array $s, array $ubicaciones): int
    {
        $q = InventarioMovimiento::query()->whereIn('ubicacion_id', $ubicaciones);
        $s['variante_id'] ? $q->where('variante_id', $s['variante_id']) : $q->where('producto_id', $s['producto_id'])->whereNull('variante_id');

        return (int) $q->lockForUpdate()->get(['cantidad'])->sum('cantidad');
    }

    /**
     * Cuánto sale de cada ubicación: primero los estantes con más saldo y la
     * sede de última (la misma regla del empaque de Dropi y del despacho B2B).
     *
     * @return array<int, int>
     */
    private static function repartir(array $s, array $ubicaciones, int $sede): array
    {
        $q = InventarioMovimiento::query()->whereIn('ubicacion_id', $ubicaciones);
        $s['variante_id'] ? $q->where('variante_id', $s['variante_id']) : $q->where('producto_id', $s['producto_id'])->whereNull('variante_id');
        $saldos = $q->groupBy('ubicacion_id')->selectRaw('ubicacion_id, SUM(cantidad) AS saldo')->pluck('saldo', 'ubicacion_id');

        $orden = collect($ubicaciones)->filter(fn ($u) => $u !== $sede && (int) ($saldos[$u] ?? 0) > 0)
            ->sortByDesc(fn ($u) => (int) $saldos[$u])->push($sede)->values();
        $reparto = [];
        $falta = $s['cantidad'];
        foreach ($orden as $u) {
            if ($falta <= 0) {
                break;
            }
            $toma = $u === $sede ? $falta : min($falta, (int) ($saldos[$u] ?? 0));
            if ($toma > 0) {
                $reparto[$u] = ($reparto[$u] ?? 0) + $toma;
                $falta -= $toma;
            }
        }

        return $reparto;
    }

    private static function siguienteNumero(): string
    {
        $anio = now('America/Bogota')->year;
        $ultimo = VentaDirecta::where('numero', 'like', "VD-{$anio}-%")->lockForUpdate()->orderByDesc('numero')->value('numero');
        $n = $ultimo ? ((int) substr($ultimo, -6)) + 1 : 1;

        return sprintf('VD-%d-%06d', $anio, $n);
    }
}
