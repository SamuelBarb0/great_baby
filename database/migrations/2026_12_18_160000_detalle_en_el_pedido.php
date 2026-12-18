<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Detalle al empacar (nota de voz de bodega, 18-dic-2026): un producto que se
 * manda de más, sin cobrarlo, y que sí tiene que salir del inventario.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dropi_pedido_items', function (Blueprint $t) {
            $t->boolean('es_detalle')->default(false)->after('es_combo');
        });
    }

    public function down(): void
    {
        Schema::table('dropi_pedido_items', fn (Blueprint $t) => $t->dropColumn('es_detalle'));
    }
};
