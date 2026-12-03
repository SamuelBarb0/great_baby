<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Completar Lanzamientos (3-dic-2026, «Requerimientos Marketing V5», punto 5).
 *
 * A cada tarjeta le faltaban la prioridad, la unidad de negocio y las áreas
 * que intervienen; además se le pueden adjuntar archivos o enlaces y ligar
 * con los productos y las solicitudes del contenedor. No se borra nada: las
 * tarjetas que ya existen quedan «Normal» y «Transversal».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_lanzamiento_tarjetas', function (Blueprint $t) {
            $t->string('prioridad', 10)->default('normal')->after('requiere_aprobacion')->comment('normal | alta | urgente');
            $t->string('unidad', 20)->default('transversal')->after('prioridad')->comment('mayoristas | ecommerce | transversal');
            $t->json('intervienen')->nullable()->after('unidad')->comment('Áreas que apoyan la tarjeta (claves de Solicitud::AREAS).');
        });

        Schema::create('marketing_lanzamiento_adjuntos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tarjeta_id')->constrained('marketing_lanzamiento_tarjetas')->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('nombre', 255);
            $t->string('path', 500)->nullable();
            $t->string('mime', 120)->nullable();
            $t->unsignedBigInteger('tamano')->nullable();
            $t->string('enlace', 1000)->nullable();
            $t->timestamps();
        });

        Schema::create('marketing_lanzamiento_vinculos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tarjeta_id')->constrained('marketing_lanzamiento_tarjetas')->cascadeOnDelete();
            $t->string('tipo', 15)->comment('producto | solicitud');
            $t->unsignedBigInteger('vinculo_id');
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['tarjeta_id', 'tipo', 'vinculo_id']);
            $t->index(['tipo', 'vinculo_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_lanzamiento_vinculos');
        Schema::dropIfExists('marketing_lanzamiento_adjuntos');
        Schema::table('marketing_lanzamiento_tarjetas', function (Blueprint $t) {
            $t->dropColumn(['prioridad', 'unidad', 'intervienen']);
        });
    }
};
