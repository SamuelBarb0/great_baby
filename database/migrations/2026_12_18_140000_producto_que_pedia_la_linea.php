<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deshacer un cambio hecho al empacar (bodega, 18-dic-2026, guía 064109596428:
 * escanearon un Patito, quedó en lugar del ojitos rosado y no había cómo
 * volver). La línea recuerda lo que pedía antes del primer cambio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dropi_pedido_items', function (Blueprint $t) {
            $t->unsignedBigInteger('pedia_variante_id')->nullable()->after('producto_id');
            $t->unsignedBigInteger('pedia_producto_id')->nullable()->after('pedia_variante_id');
        });
    }

    public function down(): void
    {
        Schema::table('dropi_pedido_items', fn (Blueprint $t) => $t->dropColumn(['pedia_variante_id', 'pedia_producto_id']));
    }
};
