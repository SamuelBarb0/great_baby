<?php

/**
 * Tareas del equipo (3-dic-2026, «Requerimientos Marketing V5», punto 2 y
 * pruebas de aceptación 01 a 03).
 *
 *  - El director asigna; la tarea aparece en «Mis tareas» del responsable.
 *  - El colaborador registra lo que hizo por su cuenta y queda como actividad.
 *  - Actualizar una tarea cambia la misma fila: no la duplica.
 *  - Retener exige motivo y qué se necesita; aprobar y devolver son del director.
 *  - Cada cambio queda con usuario, fecha y hora.
 */

use App\Models\NotificacionErp;
use App\Models\User;
use App\Modules\Compras\Enums\EstadoImportacion;
use App\Modules\Compras\Models\Importacion;
use App\Modules\Tareas\Models\Tarea;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $rol = fn (string $n) => Role::firstOrCreate(['name' => $n, 'guard_name' => 'web']);
    $this->director = User::factory()->create(['name' => 'Director']);
    $this->director->assignRole($rol('Director de Marketing'));
    $this->leandro = User::factory()->create(['name' => 'Leandro']);
    $this->leandro->assignRole($rol('Marketing'));
    $this->anny = User::factory()->create(['name' => 'Anny']);
    $this->anny->assignRole($rol('Marketing'));
    $this->vendedor = User::factory()->create();
    $this->vendedor->assignRole($rol('Vendedor'));

    $this->asignar = fn (array $extra = []) => $this->actingAs($this->director)->post('/app/tareas', [
        'titulo' => 'Fotos del coche 3 en 1',
        'detalle' => 'Fondo blanco y 3 ambientadas.',
        'responsable_id' => $this->leandro->id,
        'unidad' => 'ecommerce',
        'prioridad' => 'alta',
        'fecha' => now()->addDays(3)->toDateString(),
        ...$extra,
    ]);
    $this->mover = fn (User $u, Tarea $t, string $estado, array $extra = []) => $this->actingAs($u)
        ->post("/app/tareas/{$t->id}/mover", ['estado' => $estado, ...$extra]);
});

it('01 · el director asigna una tarea y aparece en Mis tareas del responsable con fecha y estado', function () {
    ($this->asignar)()->assertSessionHas('success');

    $t = Tarea::sole();
    expect($t->tipo)->toBe('tarea')
        ->and($t->responsable_id)->toBe($this->leandro->id)
        ->and($t->creado_por)->toBe($this->director->id)
        ->and($t->estado)->toBe('por_hacer')
        ->and($t->prioridad)->toBe('alta');

    $this->actingAs($this->leandro)->get('/app/tareas')->assertInertia(fn (Assert $p) => $p
        ->component('Tareas/Index')
        ->where('vista', 'mias')
        ->has('datos.tareas', 1)
        ->where('datos.tareas.0.titulo', 'Fotos del coche 3 en 1')
        ->where('datos.tareas.0.estado_label', 'Por hacer')
        ->where('datos.tareas.0.asignada_por', 'Director')
        ->where('datos.tareas.0.fecha', now()->addDays(3)->toDateString()));

    // Le llega el aviso, con el enlace que abre la tarea.
    expect(NotificacionErp::where('user_id', $this->leandro->id)->where('tipo', 'tarea')->value('url'))->toBe("/app/tareas?abierta={$t->id}");
});

it('sólo quien dirige asigna tareas, y sólo a gente del equipo', function () {
    $this->actingAs($this->leandro)->post('/app/tareas', [
        'titulo' => 'X', 'responsable_id' => $this->anny->id, 'unidad' => 'transversal', 'prioridad' => 'normal', 'fecha' => now()->toDateString(),
    ])->assertSessionHas('error');

    ($this->asignar)(['responsable_id' => $this->vendedor->id])->assertSessionHas('error');
    expect(Tarea::count())->toBe(0);

    $this->actingAs($this->vendedor)->get('/app/tareas')->assertForbidden();
});

it('02 · el colaborador registra una actividad y el director la ve como actividad suya', function () {
    $this->actingAs($this->anny)->post('/app/tareas/actividad', [
        'titulo' => 'Edité 3 reels del contenedor',
        'unidad' => 'mayoristas',
        'area' => 'contenido',
        'estado' => 'realizada',
    ])->assertSessionHas('success');

    $a = Tarea::sole();
    expect($a->tipo)->toBe('actividad')
        ->and($a->responsable_id)->toBe($this->anny->id)
        ->and($a->creado_por)->toBe($this->anny->id)
        ->and($a->fecha->toDateString())->toBe(now()->toDateString());

    $this->actingAs($this->director)->get('/app/tareas?vista=equipo')->assertInertia(fn (Assert $p) => $p
        ->where('vista', 'equipo')
        ->where('datos.personas', fn ($personas) => collect($personas)->firstWhere('id', $this->anny->id)['conteo']['actividades_semana'] === 1
            && collect($personas)->firstWhere('id', $this->anny->id)['actividades'][0]['tipo'] === 'actividad'));

    // Una actividad no entra en «Mis tareas».
    $this->actingAs($this->anny)->get('/app/tareas')->assertInertia(fn (Assert $p) => $p->has('datos.tareas', 0));
});

it('una actividad no puede ser futura ni, para el colaborador, de más de una semana atrás', function () {
    $base = ['titulo' => 'X', 'unidad' => 'transversal', 'area' => 'otro', 'estado' => 'realizada'];
    $this->actingAs($this->anny)->post('/app/tareas/actividad', [...$base, 'fecha' => now()->addDay()->toDateString()])->assertSessionHas('error');
    $this->actingAs($this->anny)->post('/app/tareas/actividad', [...$base, 'fecha' => now()->subDays(10)->toDateString()])->assertSessionHas('error');
    $this->actingAs($this->director)->post('/app/tareas/actividad', [...$base, 'fecha' => now()->subDays(10)->toDateString()])->assertSessionHas('success');

    expect(Tarea::count())->toBe(1);
});

it('03 · actualizar la tarea cambia la misma fila y deja el rastro, sin duplicarla', function () {
    ($this->asignar)();
    $t = Tarea::sole();

    ($this->mover)($this->leandro, $t, 'en_proceso')->assertSessionHas('success');
    $this->actingAs($this->leandro)->post("/app/tareas/{$t->id}/comentario", ['cuerpo' => 'Faltan 2 ambientadas'])->assertRedirect();
    $this->actingAs($this->director)->put("/app/tareas/{$t->id}", ['fecha' => now()->addDays(5)->toDateString(), 'prioridad' => 'urgente'])
        ->assertSessionHas('success');

    expect(Tarea::count())->toBe(1);
    $t->refresh();
    expect($t->estado)->toBe('en_proceso')->and($t->prioridad)->toBe('urgente');

    $rastro = $t->comentarios()->reorder('id')->get();
    expect($rastro->pluck('tipo')->all())->toBe(['asignacion', 'estado', 'comentario', 'edicion'])
        ->and($rastro[1]->user_id)->toBe($this->leandro->id)
        ->and($rastro[1]->cuerpo)->toContain('Por hacer')->toContain('En proceso')
        ->and($rastro[3]->cuerpo)->toContain('Prioridad: Alta → Urgente')
        ->and($rastro[3]->created_at)->not->toBeNull();

    // El comentario del responsable le avisa a quien asignó.
    expect(NotificacionErp::where('user_id', $this->director->id)->where('titulo', 'like', 'Comentario en%')->exists())->toBeTrue();
});

it('el colaborador no cambia fecha ni prioridad, ni mueve tareas de otro', function () {
    ($this->asignar)();
    $t = Tarea::sole();

    $this->actingAs($this->leandro)->put("/app/tareas/{$t->id}", ['prioridad' => 'normal'])->assertSessionHas('error');
    ($this->mover)($this->anny, $t, 'en_proceso')->assertSessionHas('error');

    expect($t->fresh()->prioridad)->toBe('alta')->and($t->fresh()->estado)->toBe('por_hacer');
});

it('retener exige motivo y qué se necesita; al retomarla se limpia y queda en el historial', function () {
    ($this->asignar)();
    $t = Tarea::sole();
    ($this->mover)($this->leandro, $t, 'en_proceso');

    ($this->mover)($this->leandro, $t, 'bloqueado', ['motivo' => 'No hay muestra'])->assertSessionHas('error');
    expect($t->fresh()->estado)->toBe('en_proceso');

    ($this->mover)($this->leandro, $t, 'bloqueado', ['motivo' => 'No hay muestra', 'necesita' => 'Que bodega la entregue'])->assertSessionHas('success');
    expect($t->fresh()->bloqueo_necesita)->toBe('Que bodega la entregue')
        ->and(NotificacionErp::where('user_id', $this->director->id)->where('titulo', 'like', 'Tarea retenida%')->exists())->toBeTrue();

    ($this->mover)($this->leandro, $t, 'en_proceso')->assertSessionHas('success');
    expect($t->fresh()->bloqueo_motivo)->toBeNull()
        ->and($t->comentarios()->where('tipo', 'bloqueo')->value('cuerpo'))->toContain('No hay muestra');
});

it('con aprobación: el responsable la envía, el director aprueba o la devuelve con observaciones', function () {
    ($this->asignar)(['requiere_aprobacion' => true]);
    $t = Tarea::sole();
    ($this->mover)($this->leandro, $t, 'en_proceso');

    ($this->mover)($this->leandro, $t, 'finalizado')->assertSessionHas('error');
    ($this->mover)($this->leandro, $t, 'pendiente_aprobacion')->assertSessionHas('success');
    expect(NotificacionErp::where('user_id', $this->director->id)->where('titulo', 'like', 'Para aprobar%')->exists())->toBeTrue();

    // Mientras espera no se mueve, y el responsable no se aprueba a sí mismo.
    ($this->mover)($this->leandro, $t, 'en_proceso')->assertSessionHas('error');
    $this->actingAs($this->leandro)->post("/app/tareas/{$t->id}/aprobar")->assertSessionHas('error');

    $this->actingAs($this->director)->post("/app/tareas/{$t->id}/devolver", ['observaciones' => 'Falta el logo'])->assertSessionHas('success');
    expect($t->fresh()->estado)->toBe('en_proceso')
        ->and(NotificacionErp::where('user_id', $this->leandro->id)->where('titulo', 'like', 'Ajustes pedidos%')->value('mensaje'))->toContain('Falta el logo');

    ($this->mover)($this->leandro, $t, 'pendiente_aprobacion');
    $this->actingAs($this->director)->post("/app/tareas/{$t->id}/aprobar")->assertSessionHas('success');
    $t->refresh();
    expect($t->estado)->toBe('finalizado')->and($t->aprobada_por)->toBe($this->director->id)->and($t->finalizada_en)->not->toBeNull();

    // Finalizada, sólo el director la reabre, y conserva su historial.
    ($this->mover)($this->leandro, $t, 'en_proceso')->assertSessionHas('error');
    ($this->mover)($this->director, $t, 'en_proceso')->assertSessionHas('success');
    expect($t->fresh()->estado)->toBe('en_proceso')->and($t->comentarios()->where('tipo', 'aprobacion')->exists())->toBeTrue();
});

it('reasignar avisa a la nueva persona y deja escrito quién la tenía', function () {
    ($this->asignar)();
    $t = Tarea::sole();

    $this->actingAs($this->director)->put("/app/tareas/{$t->id}", ['responsable_id' => $this->anny->id])->assertSessionHas('success');

    expect($t->fresh()->responsable_id)->toBe($this->anny->id)
        ->and($t->comentarios()->where('tipo', 'asignacion')->latest('id')->value('cuerpo'))->toContain('Anny')
        ->and(NotificacionErp::where('user_id', $this->anny->id)->where('titulo', 'like', 'Le asignaron%')->exists())->toBeTrue();
});

it('relaciona la tarea con un contenedor y la muestra con su nombre', function () {
    $imp = Importacion::create([
        'numero' => Importacion::siguienteNumero(), 'contenedor' => 'MSCU7654321',
        'moneda_origen' => 'USD', 'estado' => EstadoImportacion::EnTransito,
    ]);
    ($this->asignar)(['relacionado_tipo' => 'contenedor', 'relacionado_id' => $imp->id])->assertSessionHas('success');

    $this->actingAs($this->leandro)->get('/app/tareas')->assertInertia(fn (Assert $p) => $p
        ->where('datos.tareas.0.relacionado.etiqueta', fn ($e) => str_contains($e, 'MSCU7654321')));

    $this->actingAs($this->leandro)->getJson('/app/tareas/relacionables?tipo=contenedor&q=7654')
        ->assertOk()->assertJsonPath('0.id', $imp->id);

    ($this->asignar)(['relacionado_tipo' => 'contenedor', 'relacionado_id' => 999999])->assertSessionHas('error');
});

it('adjunta archivos y enlaces, y sólo quien ve la tarea los abre', function () {
    Storage::fake('local');
    ($this->asignar)();
    $t = Tarea::sole();

    $this->actingAs($this->leandro)->post("/app/tareas/{$t->id}/adjunto", [
        'archivos' => [UploadedFile::fake()->create('brief.pdf', 120, 'application/pdf')],
        'enlace' => 'https://drive.google.com/x',
    ])->assertSessionHas('success');

    expect($t->adjuntos()->count())->toBe(2);
    $archivo = $t->adjuntos()->whereNotNull('path')->sole();
    Storage::disk('local')->assertExists($archivo->path);

    $this->actingAs($this->director)->get("/app/tareas/adjunto/{$archivo->id}")->assertOk();
    $this->actingAs($this->anny)->get("/app/tareas/adjunto/{$archivo->id}")->assertForbidden();
});

it('cada quien ve sólo su historial; el director filtra por persona y tipo', function () {
    ($this->asignar)();
    ($this->asignar)(['titulo' => 'Copy para Dropi', 'responsable_id' => $this->anny->id]);
    $this->actingAs($this->anny)->post('/app/tareas/actividad', ['titulo' => 'Diseño banner', 'unidad' => 'mayoristas', 'area' => 'diseno', 'estado' => 'realizada']);

    $this->actingAs($this->leandro)->get('/app/tareas?vista=historial')->assertInertia(fn (Assert $p) => $p
        ->has('datos.filas', 1)->where('datos.filas.0.titulo', 'Fotos del coche 3 en 1'));

    $this->actingAs($this->director)->get("/app/tareas?vista=historial&persona={$this->anny->id}&tipo=actividad")->assertInertia(fn (Assert $p) => $p
        ->has('datos.filas', 1)->where('datos.filas.0.titulo', 'Diseño banner'));

    // La vista del equipo es del director.
    $this->actingAs($this->leandro)->get('/app/tareas?vista=equipo')->assertInertia(fn (Assert $p) => $p->where('vista', 'mias'));
    // La ventana de una tarea ajena no se abre.
    $deAnny = Tarea::where('titulo', 'Copy para Dropi')->sole();
    $this->actingAs($this->leandro)->get("/app/tareas?abierta={$deAnny->id}")->assertInertia(fn (Assert $p) => $p->where('abierta', null));
});

it('avisa una sola vez al día de lo que vence mañana o ya se venció', function () {
    ($this->asignar)(['fecha' => now()->addDay()->toDateString()]);
    ($this->asignar)(['titulo' => 'Vencida', 'fecha' => now()->subDays(2)->toDateString()]);
    ($this->asignar)(['titulo' => 'Lejana', 'fecha' => now()->addDays(10)->toDateString()]);
    NotificacionErp::query()->delete();

    $this->artisan('tareas:avisar-vencimientos')->assertSuccessful();
    $this->artisan('tareas:avisar-vencimientos')->assertSuccessful();

    $avisos = NotificacionErp::where('user_id', $this->leandro->id)->pluck('titulo');
    expect($avisos)->toHaveCount(2)
        ->and($avisos->first(fn ($x) => str_starts_with($x, 'Tarea vencida')))->toContain('Vencida');
});

it('Marketing entra por Tareas', function () {
    expect($this->leandro->fresh()->rutaInicial())->toBe('/app/tareas');
});
