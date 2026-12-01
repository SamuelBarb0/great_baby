<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ventas directas del e-commerce (Lahida, reunión del 30-nov-2026: «En Dropi
 * me falta es factura de venta»): los clientes que no compran por Dropi —Don
 * Jorge, los empleados, el catálogo propio— con su cotización, su pedido y su
 * factura, dentro del panel de Dropi y sin tocar el flujo B2B de Great Baby.
 *
 * Una fila es la misma venta de principio a fin: nace cotización, se acepta
 * (pedido) y al facturarla sale del inventario con su costo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dropi_ventas_directas', function (Blueprint $t) {
            $t->id();
            $t->string('numero', 20)->unique();
            // cotizacion · pedido · facturada · anulada
            $t->string('estado', 12)->default('cotizacion');
            $t->foreignId('contacto_id')->constrained('contactos');
            $t->date('fecha');
            $t->date('valida_hasta')->nullable();
            $t->text('observaciones')->nullable();
            $t->string('destino_fiscal', 12)->default('siigo');
            $t->string('motivo_destino', 300)->nullable();
            $t->decimal('total', 14, 2)->default(0);
            $t->foreignId('factura_venta_id')->nullable()->constrained('facturas_venta')->nullOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('aceptada_at')->nullable();
            $t->timestamp('facturada_at')->nullable();
            $t->timestamps();

            $t->index(['estado', 'fecha']);
        });

        Schema::create('dropi_venta_directa_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('venta_id')->constrained('dropi_ventas_directas')->cascadeOnDelete();
            $t->foreignId('producto_id')->constrained('productos');
            $t->foreignId('variante_id')->nullable()->constrained('producto_variantes');
            $t->string('descripcion', 255);
            $t->decimal('cantidad', 12, 3);
            // Con IVA incluido, como el precio al dropshipper de Dropi.
            $t->decimal('precio_unit', 14, 2);
            $t->decimal('descuento_pct', 5, 2)->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dropi_venta_directa_items');
        Schema::dropIfExists('dropi_ventas_directas');
    }
};
