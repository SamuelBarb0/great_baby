<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Productos por consignación (reunión con Laida y Ara, 9-dic-2026, punto 5):
 * la distribuidora los despacha según lo que pidan, Ara les pone stock en
 * Dropi a mano para que se pauten (solo visual) y no se registra compra. Con la
 * marca, su pedido no se empaca sin stock en el ERP y la recepción de la OC no
 * le suma a Dropi lo que Ara ya había puesto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->boolean('consignacion')->default(false)->after('activo');
        });
    }

    public function down(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->dropColumn('consignacion');
        });
    }
};
