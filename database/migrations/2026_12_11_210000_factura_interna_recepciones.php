<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Número interno de factura de compra (11-dic-2026, «es muy importante la
 * numeración interna de nosotros»): FC-000001, FC-000002… continuo, uno por
 * recepción, haya o no factura del proveedor.
 *
 * Va en su propia columna y no en `factura_proveedor`: cuentas por pagar sólo
 * cuenta las recepciones con factura del proveedor, y llenarla sola habría
 * convertido en deuda lo que todavía no se ha facturado.
 *
 * Las recepciones que ya había reciben su FC en el orden en que se crearon, y
 * el contador queda en la última para que las nuevas sigan sin saltos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compras_recepciones', function (Blueprint $t) {
            $t->string('factura_interna', 30)->nullable()->unique()->after('factura_proveedor')
                ->comment('Consecutivo interno de compra FC-000001, continuo');
        });

        $n = 0;
        DB::table('compras_recepciones')->whereNull('deleted_at')->orderBy('id')->pluck('id')
            ->each(function ($id) use (&$n) {
                $n++;
                DB::table('compras_recepciones')->where('id', $id)
                    ->update(['factura_interna' => sprintf('FC-%06d', $n)]);
            });

        $fila = DB::table('facturas_consecutivos')->where('prefijo', 'FC-')->first();
        if ($fila) {
            DB::table('facturas_consecutivos')->where('prefijo', 'FC-')
                ->update(['ultimo' => max((int) $fila->ultimo, $n), 'updated_at' => now()]);
        } else {
            DB::table('facturas_consecutivos')->insert([
                'prefijo' => 'FC-', 'ultimo' => $n, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('compras_recepciones', function (Blueprint $t) {
            $t->dropUnique(['factura_interna']);
            $t->dropColumn('factura_interna');
        });
        // El contador «FC-» se queda: si se vuelve a subir, sigue donde iba.
    }
};
