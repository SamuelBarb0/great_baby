<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cierre contable por periodo y empresa (Lahida, reunión del 30-nov-2026: «en
 * e-commerce, en Dropi, se va a cerrar mensual», con un clic, por mes o
 * acumulado).
 *
 * Un cierre = un asiento que lleva a cero las cuentas de resultado (4, 5, 6 y
 * 7) del periodo y deja la diferencia en utilidad o pérdida del ejercicio. Sus
 * líneas apuntan acá por `origen_type`/`origen_id`. Anularlo las saca del
 * balance (borrado suave), igual que un asiento manual.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cierres_contables', function (Blueprint $t) {
            $t->id();
            $t->string('linea_negocio', 20);
            // mes · semestre · anio
            $t->string('tipo', 12);
            $t->date('desde');
            $t->date('hasta');
            $t->decimal('ingresos', 16, 2)->default(0);
            $t->decimal('costos', 16, 2)->default(0);
            $t->decimal('gastos', 16, 2)->default(0);
            // Positivo = utilidad, negativo = pérdida.
            $t->decimal('resultado', 16, 2)->default(0);
            // Los avisos que se aceptaron al cerrar: quedan para la auditoría.
            $t->json('avisos')->nullable();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('anulado_at')->nullable();
            $t->foreignId('anulado_por')->nullable()->constrained('users')->nullOnDelete();
            $t->string('motivo_anulacion', 500)->nullable();
            $t->timestamps();

            $t->index(['linea_negocio', 'desde', 'hasta']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cierres_contables');
    }
};
