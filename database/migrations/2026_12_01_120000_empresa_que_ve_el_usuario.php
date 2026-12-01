<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La empresa que ve cada usuario (Lahida, reunión del 30-nov-2026: «el
 * gerente de Great Baby solo debe ver lo de Great Baby»). Vacío = todas, que
 * es como estaban todos hasta hoy: nadie pierde acceso al desplegar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('linea_negocio', 20)->nullable()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('linea_negocio');
        });
    }
};
