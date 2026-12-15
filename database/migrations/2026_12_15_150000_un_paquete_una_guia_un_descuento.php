<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un paquete, una guía y un descuento (bodega, 15-dic-2026).
 *
 * - `dropi_guia_impresiones`: cada vez que sale una guía por la impresora de la
 *   estación. Antes no quedaba rastro y no se sabía si una guía ya había salido.
 * - `dropi_salidas_pendientes`: las unidades que salieron en un paquete sin bajar
 *   del inventario porque el ERP no tenía saldo. Los 675 celulares de la primera
 *   quincena salieron así y nadie se enteró.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dropi_guia_impresiones', function (Blueprint $t) {
            $t->id();
            $t->foreignId('pedido_id')->constrained('dropi_pedidos')->cascadeOnDelete();
            $t->string('guia', 60)->nullable();
            $t->string('origen', 20);
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['pedido_id', 'origen']);
        });

        Schema::create('dropi_salidas_pendientes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('pedido_id')->constrained('dropi_pedidos')->cascadeOnDelete();
            $t->foreignId('variante_id')->nullable()->constrained('producto_variantes')->nullOnDelete();
            $t->foreignId('producto_id')->nullable()->constrained('productos')->nullOnDelete();
            $t->unsignedInteger('cantidad');
            $t->timestamp('salio_at')->nullable();
            $t->timestamp('resuelta_at')->nullable();
            $t->foreignId('resuelta_por')->nullable()->constrained('users')->nullOnDelete();
            $t->string('resolucion', 20)->nullable();
            $t->timestamps();
            $t->index(['resuelta_at', 'variante_id', 'producto_id'], 'salidas_pend_sujeto_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dropi_salidas_pendientes');
        Schema::dropIfExists('dropi_guia_impresiones');
    }
};
