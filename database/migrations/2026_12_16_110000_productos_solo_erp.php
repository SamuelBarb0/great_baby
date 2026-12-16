<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Productos «Sólo ERP» (audio del 16-dic-2026): se compran y se facturan por
 * bodega, pero no se venden por Dropi. Con la marca no salen entre los que
 * faltan por crear allá.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $t) {
            $t->boolean('solo_erp')->default(false)->after('consignacion');
        });
    }

    public function down(): void
    {
        Schema::table('productos', fn (Blueprint $t) => $t->dropColumn('solo_erp'));
    }
};
