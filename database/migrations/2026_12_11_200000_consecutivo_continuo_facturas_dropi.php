<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Las facturas de Dropi pasan a un consecutivo continuo (DRP-000009…). El
 * contador nuevo arranca en las que ya hay con DRP-, para seguir la cuenta sin
 * repetir ni saltar: en prod eran 8 (DRP-261211-0001 a 0008), que conservan su
 * número. Si el contador ya existía, no se baja.
 */
return new class extends Migration
{
    public function up(): void
    {
        $yaHay = DB::table('facturas_venta')->where('numero', 'like', 'DRP-%')->count();
        $fila = DB::table('facturas_consecutivos')->where('prefijo', 'DRP-')->first();

        if ($fila) {
            if ((int) $fila->ultimo < $yaHay) {
                DB::table('facturas_consecutivos')->where('prefijo', 'DRP-')
                    ->update(['ultimo' => $yaHay, 'updated_at' => now()]);
            }

            return;
        }

        DB::table('facturas_consecutivos')->insert([
            'prefijo' => 'DRP-', 'ultimo' => $yaHay, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // El contador no se borra: ya pudo numerar facturas y volver a 0 las repetiría.
    }
};
