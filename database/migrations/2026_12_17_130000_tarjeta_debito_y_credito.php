<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «Tarjeta» se separa en débito y crédito: en SIIGO son dos tipos de pago
 * distintos y contabilidad los quiere aparte (17-dic-2026).
 *
 * La «Tarjeta» de antes queda apagada, no borrada: puede tener pagos viejos.
 * El tipo de pago de SIIGO se elige en Cartera → Métodos de pago, porque los
 * ids son de cada cuenta.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('metodos_pago')) {
            return;
        }
        $vieja = DB::table('metodos_pago')->where('codigo', 'tarjeta')->first();
        if (! $vieja) {
            return; // instalación nueva: la siembra crea las dos
        }

        foreach (['tarjeta_debito' => 'Tarjeta débito', 'tarjeta_credito' => 'Tarjeta crédito'] as $codigo => $nombre) {
            if (DB::table('metodos_pago')->where('codigo', $codigo)->exists()) {
                continue;
            }
            DB::table('metodos_pago')->insert([
                'codigo' => $codigo,
                'nombre' => $nombre,
                'tipo' => 'tarjeta',
                'requiere_referencia' => $vieja->requiere_referencia,
                'requiere_banco' => $vieja->requiere_banco,
                'requiere_comprobante' => $vieja->requiere_comprobante,
                'cuenta_puc' => $vieja->cuenta_puc,
                'activo' => $vieja->activo,
                'orden' => $vieja->orden,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        DB::table('metodos_pago')->where('id', $vieja->id)->update(['activo' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Las nuevas no se borran: pueden tener pagos. Sólo vuelve la de antes.
        DB::table('metodos_pago')->whereIn('codigo', ['tarjeta_debito', 'tarjeta_credito'])->update(['activo' => false]);
        DB::table('metodos_pago')->where('codigo', 'tarjeta')->update(['activo' => true]);
    }
};
