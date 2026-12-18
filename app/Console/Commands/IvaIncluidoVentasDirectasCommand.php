<?php

namespace App\Console\Commands;

use App\Modules\Cartera\Actions\RegistrarAsientoContable;
use App\Modules\Cartera\Actions\RegistrarAsientoNota;
use App\Modules\Cartera\Models\FacturaVenta;
use App\Modules\Cartera\Models\MovimientoContable;
use App\Modules\Cartera\Models\NotaCredito;
use App\Modules\Cartera\Support\IvaIncluido;
use App\Modules\Catalogo\Models\Impuesto;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\VentaDirecta;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Pone el IVA a los productos que no tienen impuesto y separa el de las ventas
 * directas ya facturadas, que quedaron con IVA $0 aunque el precio lo incluía
 * (la señora Lahida, 18-dic-2026).
 *
 * Nadie paga ni debe un peso distinto: el total de cada factura no cambia, sólo
 * se parte en base e IVA y se rehacen su asiento y el de su nota crédito. Una
 * factura que no dé exactamente el mismo total, o que ya viajó a SIIGO, no se
 * toca. Sin --aplicar sólo muestra.
 */
class IvaIncluidoVentasDirectasCommand extends Command
{
    protected $signature = 'ventas:iva-incluido
        {--excluir= : Referencias que no llevan IVA, separadas por coma}
        {--aplicar : Escribe los cambios; sin esto sólo los muestra}';

    protected $description = 'Pone el IVA 19 % a los productos sin impuesto y lo separa en las ventas directas ya facturadas';

    public function handle(): int
    {
        $iva = Impuesto::where('tipo', 'iva')->where('activo', true)->where('porcentaje', 19)->first();
        if (! $iva) {
            $this->error('No está configurado el IVA del 19 % en los impuestos.');

            return self::FAILURE;
        }

        $excluidas = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('excluir')))));
        $existen = Producto::withTrashed()->whereIn('referencia', $excluidas)->pluck('id', 'referencia');
        if ($malas = array_diff($excluidas, $existen->keys()->map(fn ($r) => (string) $r)->all())) {
            $this->error('No existen estas referencias: '.implode(', ', $malas));

            return self::FAILURE;
        }
        $sinIva = $existen->values()->all();
        $aplicar = (bool) $this->option('aplicar');

        // Por consulta directa: el observer encolaría un envío a SIIGO por producto.
        $productos = fn () => DB::table('productos')->whereNull('deleted_at')->whereNull('impuesto_id')->whereNotIn('id', $sinIva);
        $this->info('Productos que quedan con IVA 19 %: '.$productos()->count());

        $filas = [];
        $saltadas = [];
        $cambios = [];
        $facturas = FacturaVenta::with(['items.producto.impuesto', 'items.variante.producto.impuesto'])
            ->whereIn('id', VentaDirecta::whereNotNull('factura_venta_id')->select('factura_venta_id'))
            ->orderBy('id')->get();

        foreach ($facturas as $f) {
            if ($f->siigo_id || $f->emitida_at) {
                $saltadas[] = "{$f->numero}: ya está en SIIGO";

                continue;
            }
            // Sin el precio con IVA, o facturada en 0 % cuando al producto aún no se le ponía el suyo.
            $pct = fn ($i) => (float) $i->impuesto_pct > 0 && $i->precio_con_iva !== null
                ? (float) $i->impuesto_pct
                : $this->porcentaje($i->producto ?? $i->variante?->producto, $sinIva);
            if ($f->items->every(fn ($i) => $i->precio_con_iva !== null && (float) $i->impuesto_pct === $pct($i))) {
                continue; // ya nació, o ya quedó, con el IVA separado
            }
            if ((float) $f->retenciones > 0) {
                $saltadas[] = "{$f->numero}: tiene retenciones, hay que recalcularlas aparte";

                continue;
            }

            $partes = [];
            foreach ($f->items as $i) {
                $conIva = $i->precio_con_iva !== null
                    ? (float) $i->precio_con_iva
                    : round((float) $i->precio_unit * (1 + (float) $i->impuesto_pct / 100), 2);
                $partes[$i->id] = IvaIncluido::partir($conIva, (float) $i->cantidad, $pct($i), (float) $i->descuento_pct)
                    + ['precio_con_iva' => $conIva, 'impuesto_pct' => $pct($i)];
            }
            $suma = fn (string $k) => round(array_sum(array_column($partes, $k)), 2);
            if (abs($suma('total') - (float) $f->total) > 0.004) {
                $saltadas[] = "{$f->numero}: daría \${$suma('total')} y es de \${$f->total}";

                continue;
            }

            $cambios[$f->id] = ['partes' => $partes, 'subtotal' => $suma('bruto'), 'descuento' => $suma('descuento'), 'impuestos' => $suma('iva')];
            $filas[] = [$f->numero, $this->pesos($f->total), $this->pesos($f->impuestos), $this->pesos($suma('neto')), $this->pesos($suma('iva')),
                $f->estado->value, $f->notasCredito()->exists() ? 'sí' : ''];
        }

        $this->table(['Factura', 'Total', 'IVA hoy', 'Base nueva', 'IVA nuevo', 'Estado', 'Nota crédito'], $filas);
        $this->info('Facturas por corregir: '.count($cambios).' · IVA que se separa: '.$this->pesos(array_sum(array_column($cambios, 'impuestos'))));
        foreach ($saltadas as $s) {
            $this->warn("No se toca {$s}");
        }

        if (! $aplicar) {
            $this->line('No se escribió nada. Con --aplicar se guardan los cambios.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($iva, $productos, $cambios) {
            $productos()->update(['impuesto_id' => $iva->id, 'tax_included' => true, 'updated_at' => now()]);
            foreach ($cambios as $id => $c) {
                $this->corregir($id, $c);
            }
        });
        $this->info('Listo: cambios guardados.');

        return self::SUCCESS;
    }

    /** @param array{partes:array<int,array<string,float>>,subtotal:float,descuento:float,impuestos:float} $c */
    private function corregir(int $id, array $c): void
    {
        $f = FacturaVenta::with('items')->lockForUpdate()->findOrFail($id);
        [$saldo, $estado] = [$f->saldo, $f->estado];

        foreach ($f->items as $i) {
            $p = $c['partes'][$i->id];
            $i->forceFill(['precio_unit' => $p['precio_unit'], 'precio_con_iva' => $p['precio_con_iva'],
                'impuesto_pct' => $p['impuesto_pct'], 'subtotal' => $p['neto']])->save();
        }
        $f->forceFill(['subtotal' => $c['subtotal'], 'descuento' => $c['descuento'], 'impuestos' => $c['impuestos']])->save();

        // El asiento queda a nombre de quien facturó, no de quien corre esto.
        $f->facturado_por_user_id ? Auth::onceUsingId($f->facturado_por_user_id) : Auth::forgetUser();
        (new RegistrarAsientoContable)->factura($f->fresh());
        foreach (NotaCredito::where('factura_id', $f->id)->whereNotIn('estado', ['rechazada', 'anulada'])->get() as $nc) {
            MovimientoContable::where('origen_type', NotaCredito::class)->where('origen_id', $nc->id)->forceDelete();
            app(RegistrarAsientoNota::class)->credito($nc);
        }

        $f->refresh();
        if ((float) $f->saldo !== (float) $saldo || $f->estado !== $estado) {
            throw new \RuntimeException("{$f->numero}: cambió el saldo o el estado; no se guardó nada.");
        }
    }

    /** @param array<int,int> $sinIva */
    private function porcentaje(?Producto $producto, array $sinIva): float
    {
        return match (true) {
            in_array($producto?->id, $sinIva, true) => 0.0,
            $producto?->impuesto !== null => (float) $producto->impuesto->porcentaje,
            default => 19.0,
        };
    }

    private function pesos(float|string $v): string
    {
        return '$'.number_format((float) $v, 2, ',', '.');
    }
}
