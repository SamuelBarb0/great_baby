<?php

use App\Auth\Permisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Tareas del equipo (3-dic-2026, «Requerimientos Marketing V5», punto 2).
 *
 * El tablero de Trello de Leandro pasa al ERP:
 *
 *  - tareas: las que asigna el director («tarea») y lo que cada quien anota que
 *    hizo sin que se lo asignaran («actividad»). Un solo registro por tarea: al
 *    actualizar el avance se cambia la fila, no se crea otra.
 *  - tarea_comentarios: los comentarios y el rastro de cada cambio (quién, qué y
 *    cuándo), que es el historial que pide el documento.
 *  - tarea_adjuntos: archivos y enlaces de apoyo o de evidencia.
 *
 * Permisos: «tareas» (el equipo de Marketing) y «tareas_equipo» (quien asigna,
 * aprueba y mira a todo el equipo: el rol nuevo «Director de Marketing»).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tareas', function (Blueprint $t) {
            $t->id();
            $t->string('tipo', 12)->comment('tarea | actividad');
            $t->string('titulo', 160);
            $t->text('detalle')->nullable();
            $t->foreignId('responsable_id')->constrained('users');
            $t->foreignId('creado_por')->constrained('users');
            $t->string('unidad', 20)->comment('mayoristas | ecommerce | transversal');
            $t->string('area', 20)->nullable()->comment('Sólo actividades: contenido | campanas | productos | lanzamientos | diseno | otro');
            $t->string('prioridad', 10)->default('normal')->comment('normal | alta | urgente');
            $t->string('estado', 25)->comment('Tarea: por_hacer | en_proceso | pendiente_aprobacion | bloqueado | finalizado. Actividad: realizada | en_proceso | pendiente_continuar');
            $t->date('fecha')->nullable()->comment('Tarea: fecha de entrega. Actividad: el día en que se hizo.');
            $t->boolean('requiere_aprobacion')->default(false);
            $t->text('bloqueo_motivo')->nullable();
            $t->text('bloqueo_necesita')->nullable();
            $t->string('relacionado_tipo', 20)->nullable()->comment('producto | contenedor | lanzamiento | post | solicitud');
            $t->unsignedBigInteger('relacionado_id')->nullable();
            $t->foreignId('aprobada_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('aprobada_en')->nullable();
            $t->timestamp('finalizada_en')->nullable();
            $t->date('aviso_vencimiento_en')->nullable()->comment('Último día en que se avisó que vence, para no repetirlo.');
            $t->timestamps();
            $t->softDeletes();
            $t->index(['responsable_id', 'tipo', 'estado']);
            $t->index(['relacionado_tipo', 'relacionado_id']);
            $t->index('fecha');
        });

        Schema::create('tarea_comentarios', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tarea_id')->constrained('tareas')->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('tipo', 15)->default('comentario')->comment('comentario | estado | edicion | asignacion | bloqueo | aprobacion | devolucion | adjunto');
            $t->text('cuerpo');
            $t->timestamps();
        });

        Schema::create('tarea_adjuntos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tarea_id')->constrained('tareas')->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('nombre', 255);
            $t->string('path', 500)->nullable();
            $t->string('mime', 120)->nullable();
            $t->unsignedBigInteger('tamano')->nullable();
            $t->string('enlace', 1000)->nullable();
            $t->timestamps();
        });

        // El rol del director existe aunque nadie lo tenga todavía: el admin se
        // lo pone a la persona desde Roles.
        if (Schema::hasTable('roles')) {
            Role::firstOrCreate(['name' => 'Director de Marketing', 'guard_name' => 'web']);
        }

        // Como con «Tablero de lanzamiento»: sólo si los permisos ya se
        // sembraron; si no, decide la matriz en código (Permisos::puede).
        if (Schema::hasTable('permissions') && Permission::where('name', 'like', 'ver.%')->exists()) {
            foreach (['tareas', 'tareas_equipo', 'marketing', 'marketing_parrilla', 'marketing_material', 'marketing_lanzamientos'] as $seccion) {
                // Sólo «ver»: es la puerta, y estas secciones no distinguen
                // crear, editar ni eliminar (Permisos::ACCIONES_QUE_SE_CUMPLEN).
                $nombre = Permisos::permiso($seccion);
                Permission::firstOrCreate(['name' => $nombre, 'guard_name' => 'web']);
                // A los roles que ya existían sólo se les da lo nuevo: lo de
                // Marketing ya lo tienen como el admin lo dejó.
                $quienes = in_array($seccion, ['tareas', 'tareas_equipo'], true)
                    ? [...Permisos::MATRIZ[$seccion], 'Aracely', 'Gerencia']
                    : ['Director de Marketing'];
                Role::whereIn('name', $quienes)->where('guard_name', 'web')->get()
                    ->each(fn (Role $r) => $r->givePermissionTo($nombre));
            }
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tarea_adjuntos');
        Schema::dropIfExists('tarea_comentarios');
        Schema::dropIfExists('tareas');
        Permission::whereIn('name', [Permisos::permiso('tareas'), Permisos::permiso('tareas_equipo')])->delete();
        Role::where('name', 'Director de Marketing')->delete();
    }
};
