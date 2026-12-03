<?php

/**
 * Solicitudes entre áreas (3-dic-2026, «Requerimientos Marketing V5», 3 y 4,
 * pruebas de aceptación 04 a 08).
 *
 *  - Un área le pide a otra; la solicitud llega a la bandeja de esa área.
 *  - Registrar un contenedor crea sola la solicitud de información a Compras.
 *  - Sólo el área que atiende cambia el estado; los estados de bloqueo piden
 *    motivo y finalizar pide la respuesta.
 *  - Lo que Compras registra por referencia aparece en la ficha de Marketing.
 *  - Una solicitud que implica trabajo genera una tarea sin volver a escribir.
 */

use App\Models\NotificacionErp;
use App\Models\User;
use App\Modules\Compras\Enums\EstadoImportacion;
use App\Modules\Compras\Models\Importacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Solicitudes\Models\ProductoCaracteristica;
use App\Modules\Solicitudes\Models\Solicitud;
use App\Modules\Tareas\Models\Tarea;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $rol = fn (string $n) => Role::firstOrCreate(['name' => $n, 'guard_name' => 'web']);
    $this->director = User::factory()->create(['name' => 'Director']);
    $this->director->assignRole($rol('Director de Marketing'));
    $this->leandro = User::factory()->create(['name' => 'Leandro']);
    $this->leandro->assignRole($rol('Marketing'));
    $this->compras = User::factory()->create(['name' => 'Compras']);
    $this->compras->assignRole($rol('Compras'));
    $this->bodega = User::factory()->create(['name' => 'Bodega']);
    $this->bodega->assignRole($rol('AdminBodega'));

    $this->pedir = fn (array $extra = []) => $this->actingAs($this->leandro)->post('/app/solicitudes', [
        'asunto' => 'Fichas técnicas de las sillas',
        'descripcion' => 'Las de 3 posiciones.',
        'area_solicitante' => 'marketing',
        'area_responsable' => 'compras',
        'prioridad' => 'alta',
        'unidad' => 'ecommerce',
        'fecha_requerida' => now()->addDays(2)->toDateString(),
        ...$extra,
    ]);
    $this->contenedor = fn () => Importacion::create([
        'numero' => Importacion::siguienteNumero(), 'contenedor' => 'MSCU1112223',
        'moneda_origen' => 'USD', 'estado' => EstadoImportacion::EnTransito,
    ]);
});

it('04 · Marketing le pide a Compras y la solicitud llega a la bandeja de Compras con número y aviso', function () {
    ($this->pedir)()->assertSessionHas('success');

    $s = Solicitud::sole();
    expect($s->numero)->toBe('SOL-0001')
        ->and($s->estado)->toBe('pendiente')
        ->and($s->creado_por)->toBe($this->leandro->id);

    $this->actingAs($this->compras)->get('/app/solicitudes')->assertInertia(fn (Assert $p) => $p
        ->component('Solicitudes/Index')
        ->where('vista', 'bandeja')
        ->has('datos.filas', 1)
        ->where('datos.filas.0.asunto', 'Fichas técnicas de las sillas')
        ->where('datos.filas.0.de', 'Marketing'));
    // A Bodega no le llega, y quien pidió la ve en «Las que pedimos».
    $this->actingAs($this->bodega)->get('/app/solicitudes')->assertInertia(fn (Assert $p) => $p->has('datos.filas', 0));
    $this->actingAs($this->leandro)->get('/app/solicitudes?vista=enviadas')->assertInertia(fn (Assert $p) => $p->has('datos.filas', 1));

    expect(NotificacionErp::where('user_id', $this->compras->id)->value('url'))->toBe("/app/solicitudes?abierta={$s->id}");
});

it('no se puede pedir en nombre de otra área ni ver solicitudes ajenas', function () {
    ($this->pedir)(['area_solicitante' => 'bodega'])->assertSessionHas('error');
    expect(Solicitud::count())->toBe(0);

    ($this->pedir)()->assertSessionHas('success');
    $s = Solicitud::sole();
    $this->actingAs($this->bodega)->get("/app/solicitudes?abierta={$s->id}")->assertInertia(fn (Assert $p) => $p->where('abierta', null));
});

it('05 · registrar un contenedor crea la solicitud de información para Compras, relacionada con el contenedor', function () {
    $this->actingAs($this->compras);
    $imp = ($this->contenedor)();

    $s = Solicitud::sole();
    expect($s->area_solicitante)->toBe('marketing')
        ->and($s->area_responsable)->toBe('compras')
        ->and($s->relacionado_tipo)->toBe('contenedor')
        ->and($s->relacionado_id)->toBe($imp->id)
        ->and($s->asunto)->toContain('MSCU1112223')
        ->and($s->descripcion)->toContain('Elementos especiales');
});

it('06 · sólo el área que atiende cambia el estado; requiere información pide motivo y finalizar pide respuesta', function () {
    ($this->pedir)();
    $s = Solicitud::sole();

    // Quien pidió no la mueve.
    $this->actingAs($this->leandro)->post("/app/solicitudes/{$s->id}/mover", ['estado' => 'aceptada'])->assertSessionHas('error');

    $this->actingAs($this->compras)->post("/app/solicitudes/{$s->id}/mover", ['estado' => 'aceptada'])->assertSessionHas('success');
    expect($s->fresh()->responsable_id)->toBe($this->compras->id);

    $this->actingAs($this->compras)->post("/app/solicitudes/{$s->id}/mover", ['estado' => 'requiere_info'])->assertSessionHas('error');
    $this->actingAs($this->compras)->post("/app/solicitudes/{$s->id}/mover", ['estado' => 'requiere_info', 'motivo' => '¿Cuál de las dos referencias?'])->assertSessionHas('success');
    expect($s->fresh()->motivo)->toBe('¿Cuál de las dos referencias?');

    $this->actingAs($this->compras)->post("/app/solicitudes/{$s->id}/mover", ['estado' => 'finalizada'])->assertSessionHas('error');
    $this->actingAs($this->compras)->post("/app/solicitudes/{$s->id}/mover", ['estado' => 'finalizada', 'respuesta' => 'Adjunté las dos fichas.'])->assertSessionHas('success');

    $s->refresh();
    expect($s->estado)->toBe('finalizada')->and($s->finalizada_en)->not->toBeNull()->and($s->motivo)->toBeNull();
    // Cada cambio queda con autor, y quien pidió se entera.
    expect($s->comentarios()->where('tipo', 'estado')->whereNotNull('user_id')->count())->toBe(4)
        ->and(NotificacionErp::where('user_id', $this->leandro->id)->count())->toBeGreaterThanOrEqual(3);
});

it('07 · lo que Compras registra por referencia aparece en la ficha del producto para Marketing', function () {
    $this->actingAs($this->compras);
    $imp = ($this->contenedor)();
    $s = Solicitud::sole();
    $producto = Producto::sinKardexAutomatico(fn () => Producto::create(['referencia' => 'SIL3', 'nombre' => 'Silla 3 posiciones', 'precio_proveedor' => 10, 'activo' => true, 'desglose_stock' => false]));

    // Marketing no registra características: las informa el área que atiende.
    $this->actingAs($this->leandro)->post("/app/solicitudes/{$s->id}/caracteristica", [
        'producto_id' => $producto->id, 'categoria' => 'caracteristicas', 'texto' => 'X',
    ])->assertSessionHas('error');

    $this->actingAs($this->compras)->post("/app/solicitudes/{$s->id}/caracteristica", [
        'producto_id' => $producto->id, 'categoria' => 'elementos_especiales', 'texto' => 'Luces y sonidos, 3 pilas AA.',
    ])->assertSessionHas('success');

    $c = ProductoCaracteristica::sole();
    expect($c->importacion_id)->toBe($imp->id)->and($c->solicitud_id)->toBe($s->id);

    $this->actingAs($this->leandro)->get("/app/marketing/producto/{$producto->id}/ficha")->assertInertia(fn (Assert $p) => $p
        ->component('Marketing/Ficha')
        ->has('caracteristicas', 1)
        ->where('caracteristicas.0.texto', 'Luces y sonidos, 3 pilas AA.')
        ->where('caracteristicas.0.contenedor', $imp->numero));
    expect(NotificacionErp::where('user_id', $this->leandro->id)->where('url', "/app/marketing/producto/{$producto->id}/ficha")->exists())->toBeTrue();
});

it('08 · el director crea una tarea desde la solicitud, relacionada y sin volver a escribir', function () {
    ($this->pedir)(['area_solicitante' => 'marketing', 'area_responsable' => 'marketing']);
    $s = Solicitud::sole();

    // Sólo quien dirige asigna tareas.
    $this->actingAs($this->leandro)->post("/app/solicitudes/{$s->id}/tarea", [
        'responsable_id' => $this->leandro->id, 'fecha' => now()->addDays(2)->toDateString(),
    ])->assertSessionHas('error');

    $this->actingAs($this->director)->post("/app/solicitudes/{$s->id}/tarea", [
        'responsable_id' => $this->leandro->id, 'fecha' => now()->addDays(2)->toDateString(),
    ])->assertSessionHas('success');

    $t = Tarea::sole();
    expect($t->titulo)->toBe('Fichas técnicas de las sillas')
        ->and($t->relacionado_tipo)->toBe('solicitud')
        ->and($t->relacionado_id)->toBe($s->id)
        ->and($s->fresh()->tarea_id)->toBe($t->id);

    // Una sola tarea por solicitud.
    $this->actingAs($this->director)->post("/app/solicitudes/{$s->id}/tarea", [
        'responsable_id' => $this->leandro->id, 'fecha' => now()->addDays(2)->toDateString(),
    ])->assertSessionHas('error');
    expect(Tarea::count())->toBe(1);
});

it('quien no tiene el permiso no entra', function () {
    $sin = User::factory()->create();
    $this->actingAs($sin)->get('/app/solicitudes')->assertForbidden();
});
