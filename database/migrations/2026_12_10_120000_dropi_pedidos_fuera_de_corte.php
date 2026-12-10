<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pedido despachado sin corte que ya se resolvió por fuera del ERP (10-dic-2026):
 * los de noviembre que se manejaron sólo en Dropi y el que salió sin pasar por
 * la estación. Marcado, deja de contar en el aviso de Cortes y el botón «Meter
 * sin corte» ya no lo arrastra a un corte de hoy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dropi_pedidos', function (Blueprint $table) {
            $table->timestamp('fuera_de_corte_at')->nullable()->after('corte_id');
            $table->string('fuera_de_corte_nota', 255)->nullable()->after('fuera_de_corte_at');
        });
    }

    public function down(): void
    {
        Schema::table('dropi_pedidos', function (Blueprint $table) {
            $table->dropColumn(['fuera_de_corte_at', 'fuera_de_corte_nota']);
        });
    }
};
