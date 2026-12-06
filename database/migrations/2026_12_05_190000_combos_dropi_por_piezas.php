<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Combos de Dropi armados con piezas del ERP (5-dic-2026, Lahida): Great Baby
 * compra y vende cada pieza suelta (casco, rodillera, tapete); el combo sólo
 * existe en Dropi. La receta dice qué piezas lleva cada llave de Dropi y el
 * pedido guarda la línea del combo (sólo para el sync) y debajo sus piezas,
 * que son las que se recogen, se escanean y salen del inventario.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dropi_combo_piezas', function (Blueprint $table) {
            $table->id();
            $table->string('sku_dropi', 60)->comment('Llave de Dropi del combo (DV-<variación> o DP-<producto>)');
            $table->foreignId('producto_id')->constrained('productos');
            $table->foreignId('variante_id')->nullable()->constrained('producto_variantes');
            $table->unsignedSmallInteger('cantidad')->default(1)->comment('Cuántas de esta pieza lleva un combo');
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('sku_dropi');
        });

        Schema::table('dropi_pedido_items', function (Blueprint $table) {
            $table->boolean('es_combo')->default(false)->after('sku_dropi')
                ->comment('Línea de un combo tal como la manda Dropi: no se recoge ni sale del inventario, lo hacen sus piezas');
            $table->unsignedBigInteger('combo_de_id')->nullable()->after('es_combo')
                ->comment('Pieza de un combo: id de la línea del combo');
            $table->index('combo_de_id');
        });
    }

    public function down(): void
    {
        Schema::table('dropi_pedido_items', function (Blueprint $table) {
            $table->dropIndex(['combo_de_id']);
            $table->dropColumn(['es_combo', 'combo_de_id']);
        });
        Schema::dropIfExists('dropi_combo_piezas');
    }
};
