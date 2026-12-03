<?php

use App\Auth\Permisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Solicitudes entre áreas y lo que Compras informa por referencia (3-dic-2026,
 * «Requerimientos Marketing V5», puntos 3 y 4).
 *
 *  - solicitudes: lo que un área le pide a otra, con número, estado, respuesta
 *    y, si aplica, el contenedor, producto, lanzamiento o tarea relacionado.
 *    Un contenedor puede tener todas las que haga falta.
 *  - solicitud_comentarios / solicitud_adjuntos: historial y soportes.
 *  - producto_caracteristicas: lo que Compras registra de una referencia
 *    (características, elementos especiales, variantes, observaciones) para
 *    que Marketing lo vea en la ficha del producto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('solicitudes', function (Blueprint $t) {
            $t->id();
            $t->string('numero', 20)->unique();
            $t->string('asunto', 160);
            $t->text('descripcion')->nullable();
            $t->string('area_solicitante', 25);
            $t->string('area_responsable', 25);
            $t->foreignId('responsable_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $t->date('fecha_requerida')->nullable();
            $t->string('prioridad', 10)->default('normal');
            $t->string('unidad', 20)->default('transversal');
            $t->string('estado', 20)->default('pendiente')->comment('pendiente | aceptada | en_proceso | requiere_info | finalizada | rechazada | retenida');
            $t->text('motivo')->nullable()->comment('Qué falta, por qué se rechaza o qué la retiene.');
            $t->text('respuesta')->nullable();
            $t->string('relacionado_tipo', 20)->nullable()->comment('contenedor | producto | lanzamiento | tarea');
            $t->unsignedBigInteger('relacionado_id')->nullable();
            $t->foreignId('tarea_id')->nullable()->constrained('tareas')->nullOnDelete();
            $t->timestamp('finalizada_en')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['area_responsable', 'estado']);
            $t->index(['relacionado_tipo', 'relacionado_id']);
        });

        Schema::create('solicitud_comentarios', function (Blueprint $t) {
            $t->id();
            $t->foreignId('solicitud_id')->constrained('solicitudes')->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('tipo', 15)->default('comentario')->comment('comentario | estado | asignacion | adjunto | caracteristica | tarea');
            $t->text('cuerpo');
            $t->timestamps();
        });

        Schema::create('solicitud_adjuntos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('solicitud_id')->constrained('solicitudes')->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('nombre', 255);
            $t->string('path', 500)->nullable();
            $t->string('mime', 120)->nullable();
            $t->unsignedBigInteger('tamano')->nullable();
            $t->string('enlace', 1000)->nullable();
            $t->timestamps();
        });

        Schema::create('producto_caracteristicas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            $t->foreignId('importacion_id')->nullable()->constrained('compras_importaciones')->nullOnDelete();
            $t->foreignId('solicitud_id')->nullable()->constrained('solicitudes')->nullOnDelete();
            $t->string('categoria', 25)->comment('caracteristicas | elementos_especiales | variantes | observaciones');
            $t->text('texto');
            $t->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index('producto_id');
        });

        if (Schema::hasTable('permissions') && Permission::where('name', 'like', 'ver.%')->exists()) {
            $nombre = Permisos::permiso('solicitudes');
            Permission::firstOrCreate(['name' => $nombre, 'guard_name' => 'web']);
            Role::whereIn('name', [...Permisos::MATRIZ['solicitudes'], 'Aracely', 'Gerencia'])->where('guard_name', 'web')->get()
                ->each(fn (Role $r) => $r->givePermissionTo($nombre));
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('producto_caracteristicas');
        Schema::dropIfExists('solicitud_adjuntos');
        Schema::dropIfExists('solicitud_comentarios');
        Schema::dropIfExists('solicitudes');
        Permission::where('name', Permisos::permiso('solicitudes'))->delete();
    }
};
