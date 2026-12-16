<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Un pago de la clienta que cubre varias facturas: cada factura guarda su parte y `lote` las junta. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pagos_venta', function (Blueprint $t) {
            $t->string('lote', 20)->nullable()->after('contacto_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('pagos_venta', fn (Blueprint $t) => $t->dropColumn('lote'));
    }
};
