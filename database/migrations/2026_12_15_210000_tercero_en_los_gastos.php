<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cada cuenta por pagar lleva su tercero con identificación (video del
 * 15-dic-2026, 3:35 p. m.): con sólo el nombre escrito a mano, cinco deudas en
 * la misma cuenta se veían como un solo total y no se sabía a quién pagarle.
 *
 *   · `proveedor_id` a quién se le compró.
 *   · `acreedor_id`  quién lo pagó por nosotros; si está, la deuda es con él.
 *
 * Los textos `proveedor` y `acreedor` se quedan: es lo que lee /app.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gastos_operativos', function (Blueprint $table) {
            $table->foreignId('proveedor_id')->nullable()->after('proveedor')->constrained('contactos')->nullOnDelete();
            $table->foreignId('acreedor_id')->nullable()->after('acreedor')->constrained('contactos')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('gastos_operativos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('proveedor_id');
            $table->dropConstrainedForeignId('acreedor_id');
        });
    }
};
