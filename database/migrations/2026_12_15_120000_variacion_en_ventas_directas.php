<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El color de un producto que el ERP maneja sin variantes (video de bodega,
 * 15-dic-2026: la abeja 5907B es negra o roja en Dropi y la venta directa no
 * dejaba decir cuál). Es sólo el dato para la factura: el inventario sigue
 * descontando del total del producto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dropi_venta_directa_items', function (Blueprint $t) {
            $t->string('variacion', 120)->nullable()->after('variante_id');
        });
    }

    public function down(): void
    {
        Schema::table('dropi_venta_directa_items', function (Blueprint $t) {
            $t->dropColumn('variacion');
        });
    }
};
