<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * En qué cuenta queda la deuda de un gasto mientras se paga: la escoge quien
 * lo registra (Samuel, 15-dic-2026). Vacía = la de la regla
 * `contable.cta_gastos_por_pagar`, como los gastos anteriores y los de /app.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gastos_operativos', function (Blueprint $table) {
            $table->string('cuenta_por_pagar', 10)->nullable()->after('cuenta_puc');
        });
    }

    public function down(): void
    {
        Schema::table('gastos_operativos', function (Blueprint $table) {
            $table->dropColumn('cuenta_por_pagar');
        });
    }
};
