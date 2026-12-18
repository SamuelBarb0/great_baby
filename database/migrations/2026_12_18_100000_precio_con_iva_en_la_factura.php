<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El precio de la línea CON IVA, tal como lo paga el cliente (la señora Lahida,
 * 18-dic-2026: «los productos ya incluyen el IVA»).
 *
 * `precio_unit` es la base con dos decimales: multiplicarla por la cantidad y
 * sumarle el IVA corría el total unos centavos. Con este dato la base sale del
 * total, y SIIGO lo recibe en `taxed_price`. Vacío = la línea se facturó con el
 * precio sin IVA, como siempre.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('factura_venta_items', function (Blueprint $t) {
            $t->decimal('precio_con_iva', 14, 2)->nullable()->after('precio_unit');
        });
    }

    public function down(): void
    {
        Schema::table('factura_venta_items', fn (Blueprint $t) => $t->dropColumn('precio_con_iva'));
    }
};
