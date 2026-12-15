<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un gasto que pagó otro (Great Baby paga los de Dropi) es una deuda con ése,
 * no con quien vendió (audios del 15-dic-2026).
 *
 *   · `acreedor`     a quién hay que devolverle la plata; vacío = el gasto lo
 *                    paga la empresa directamente.
 *   · `cuenta_banco` de qué banco salió el pago; vacía = el banco por defecto.
 *   · `pagado_el`    cuándo se pagó. Una deuda se paga semanas después del
 *                    gasto: con la fecha del gasto, el libro la mostraría
 *                    pagada el mismo día que nació.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gastos_operativos', function (Blueprint $table) {
            $table->string('acreedor', 200)->nullable()->after('proveedor')->index();
            $table->string('cuenta_banco', 10)->nullable()->after('caja_id');
            $table->date('pagado_el')->nullable()->after('cuenta_banco');
        });
    }

    public function down(): void
    {
        Schema::table('gastos_operativos', function (Blueprint $table) {
            $table->dropIndex(['acreedor']);
            $table->dropColumn(['acreedor', 'cuenta_banco', 'pagado_el']);
        });
    }
};
