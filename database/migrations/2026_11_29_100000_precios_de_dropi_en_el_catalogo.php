<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los precios de Dropi viven en el ERP (Samuel, 29-nov-2026).
 *
 * Hasta hoy el catálogo de Dropi sólo se miraba: el precio al dropshipper y el
 * sugerido estaban en la foto del catálogo pero en ningún campo del producto.
 * Ahora se guardan en el producto y en la variante, POR UNIDAD DEL ERP (un pack
 * «X 2 CAJAS» de $30.000 deja $15.000), porque son también el costo con el que
 * se valoriza el inventario de Dropi que no tiene costo de compra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $t) {
            $t->decimal('precio_dropi', 14, 2)->nullable()->after('precio_proveedor')
                ->comment('Precio al dropshipper en Dropi, por unidad del ERP');
            $t->decimal('precio_sugerido_dropi', 14, 2)->nullable()->after('precio_dropi')
                ->comment('Precio sugerido al cliente final en Dropi, por unidad del ERP');
            $t->timestamp('precios_dropi_at')->nullable()->after('precio_sugerido_dropi');
        });

        Schema::table('producto_variantes', function (Blueprint $t) {
            $t->decimal('precio_dropi', 14, 2)->nullable();
            $t->decimal('precio_sugerido_dropi', 14, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('producto_variantes', function (Blueprint $t) {
            $t->dropColumn(['precio_dropi', 'precio_sugerido_dropi']);
        });
        Schema::table('productos', function (Blueprint $t) {
            $t->dropColumn(['precio_dropi', 'precio_sugerido_dropi', 'precios_dropi_at']);
        });
    }
};
