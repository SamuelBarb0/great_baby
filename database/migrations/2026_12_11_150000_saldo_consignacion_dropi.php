<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saldo en consignación (audio de Ara, 11-dic-2026: «tengo 6 acá y 200 en
 * consignación, ¿cómo hago para que no se revuelvan?»).
 *
 * La carga a Dropi se puede marcar «de consignación»: lo que sube a Dropi se
 * anota en un libro, por producto o variante, y al recibir la OC de la
 * distribuidora se descuenta de ahí. Lo que llegue por encima del saldo es
 * compra propia y sí se suma a Dropi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dropi_cargas_productos', function (Blueprint $table) {
            $table->boolean('consignacion')->default(false)->after('modo');
        });

        Schema::create('dropi_consignacion_movimientos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('producto_id')->constrained('productos');
            $table->foreignId('variante_id')->nullable()->constrained('producto_variantes');
            // + sube a Dropi como consignación · − llegó de la distribuidora o se corrigió.
            $table->integer('cantidad');
            $table->string('origen', 20)->comment('carga | recepcion | ajuste');
            $table->foreignId('carga_operacion_id')->nullable()->constrained('dropi_carga_operaciones');
            $table->foreignId('recepcion_id')->nullable()->constrained('compras_recepciones');
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->string('nota', 255)->nullable();
            $table->timestamps();

            $table->index(['producto_id', 'variante_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dropi_consignacion_movimientos');
        Schema::table('dropi_cargas_productos', function (Blueprint $table) {
            $table->dropColumn('consignacion');
        });
    }
};
