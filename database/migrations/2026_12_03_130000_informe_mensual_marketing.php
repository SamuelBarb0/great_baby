<?php

use App\Auth\Permisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Informe mensual de Marketing en PDF (3-dic-2026, «Requerimientos Marketing
 * V5», punto 6).
 *
 *  - marketing_informes: uno por mes, con las métricas de redes, los
 *    resultados comerciales (lo que trae el ERP y lo que Marketing corrige) y
 *    los textos de cada sección tal como quedarán en el PDF.
 *  - marketing_informe_publicaciones: lo publicado en el mes, con su imagen.
 *  - marketing_informe_campanas: las campañas de Meta Ads, con su creativo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_informes', function (Blueprint $t) {
            $t->id();
            $t->char('periodo', 7)->unique()->comment('YYYY-MM');
            $t->json('metricas')->nullable()->comment('Redes: visualizaciones, interacciones, seguidores y alcance por plataforma.');
            $t->json('resultados')->nullable()->comment('Mayoristas y Dropi: cifras del ERP, correcciones y observaciones.');
            $t->json('textos')->nullable()->comment('Texto de cada sección del PDF, editado por Marketing.');
            $t->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('actualizado_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('generado_en')->nullable();
            $t->timestamps();
        });

        Schema::create('marketing_informe_publicaciones', function (Blueprint $t) {
            $t->id();
            $t->foreignId('informe_id')->constrained('marketing_informes')->cascadeOnDelete();
            $t->date('fecha');
            $t->string('tipo', 15)->comment('reel | carrusel | publicacion');
            $t->string('descripcion', 500)->nullable();
            $t->string('imagen', 500)->nullable();
            $t->boolean('destacada')->default(false);
            $t->foreignId('post_id')->nullable()->comment('Si vino de la Parrilla de contenido.');
            $t->timestamps();
            $t->index(['informe_id', 'fecha']);
        });

        Schema::create('marketing_informe_campanas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('informe_id')->constrained('marketing_informes')->cascadeOnDelete();
            $t->string('nombre', 200);
            $t->string('unidad', 20)->comment('mayoristas | ecommerce');
            $t->string('tipo_resultado', 25)->comment('conversaciones | compras | clientes_potenciales | otro');
            $t->string('resultado_otro', 60)->nullable();
            $t->unsignedInteger('resultados')->nullable();
            $t->decimal('costo_resultado', 14, 2)->nullable()->comment('El que informa Meta; si falta se calcula.');
            $t->decimal('inversion', 14, 2)->nullable();
            $t->unsignedBigInteger('impresiones')->nullable();
            $t->unsignedBigInteger('alcance')->nullable();
            $t->decimal('ctr', 6, 2)->nullable();
            $t->string('ctr_tipo', 10)->default('ctr')->comment('ctr | ctr_unico');
            $t->string('creativo', 500)->nullable();
            $t->string('creativo_enlace', 1000)->nullable()->comment('Si el creativo es un video.');
            $t->boolean('destacada')->default(false)->comment('La que va en «Campaña Mayoristas / Dropi».');
            $t->timestamps();
        });

        if (Schema::hasTable('permissions') && Permission::where('name', 'like', 'ver.%')->exists()) {
            $nombre = Permisos::permiso('marketing_informe');
            Permission::firstOrCreate(['name' => $nombre, 'guard_name' => 'web']);
            Role::whereIn('name', [...Permisos::MATRIZ['marketing_informe'], 'Aracely', 'Gerencia'])->where('guard_name', 'web')->get()
                ->each(fn (Role $r) => $r->givePermissionTo($nombre));
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_informe_campanas');
        Schema::dropIfExists('marketing_informe_publicaciones');
        Schema::dropIfExists('marketing_informes');
        Permission::where('name', Permisos::permiso('marketing_informe'))->delete();
    }
};
