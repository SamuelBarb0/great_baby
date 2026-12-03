<?php

/**
 * Lanzamientos completos (3-dic-2026, «Requerimientos Marketing V5», punto 5).
 *
 *  - Cada tarjeta tiene prioridad, unidad de negocio y áreas que intervienen,
 *    y el cambio queda en su historial.
 *  - Se le adjuntan archivos o enlaces.
 *  - Se liga con referencias de producto y con las solicitudes de su contenedor
 *    (no con las de otro).
 *  - El contenedor muestra su avance según los pasos de checklist.
 *  - La vista de pendientes junta lo vencido, bloqueado y por aprobar.
 */

use App\Models\NotificacionErp;
use App\Models\User;
use App\Modules\Compras\Enums\EstadoImportacion;
use App\Modules\Compras\Models\Importacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Marketing\Models\Lanzamiento;
use App\Modules\Marketing\Models\LanzamientoTarjeta;
use App\Modules\Marketing\Models\LanzamientoVinculo;
use App\Modules\Solicitudes\Models\Solicitud;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->aracely = User::factory()->create(['name' => 'Aracely']);
    $this->aracely->assignRole(Role::firstOrCreate(['name' => 'Aracely', 'guard_name' => 'web']));
    $this->anny = User::factory()->create(['name' => 'Anny']);
    $this->anny->assignRole(Role::firstOrCreate(['name' => 'Marketing', 'guard_name' => 'web']));
    $this->jorge = User::factory()->create(['name' => 'Jorge']);
    $this->jorge->assignRole(Role::firstOrCreate(['name' => 'AdminBodega', 'guard_name' => 'web']));

    $nuevo = fn (string $c) => Importacion::create([
        'numero' => Importacion::siguienteNumero(), 'contenedor' => $c,
        'moneda_origen' => 'USD', 'estado' => EstadoImportacion::EnTransito,
    ]);
    $this->imp = $nuevo('MSCU1234567');
    $this->otro = $nuevo('MSCU7654321');
    $this->lanzamiento = Lanzamiento::where('importacion_id', $this->imp->id)->firstOrFail();
    $this->tarjeta = fn (string $clave) => LanzamientoTarjeta::where('lanzamiento_id', $this->lanzamiento->id)->where('clave', $clave)->firstOrFail();
    $this->url = fn (LanzamientoTarjeta $t, string $accion) => "/app/marketing/lanzamientos/tarjeta/{$t->id}/{$accion}";
});

it('guarda prioridad, unidad y áreas que intervienen, y lo deja en el historial', function () {
    $t = ($this->tarjeta)('produccion');

    $this->actingAs($this->anny)->put("/app/marketing/lanzamientos/tarjeta/{$t->id}", [
        'prioridad' => 'urgente', 'unidad' => 'ecommerce', 'intervienen' => ['bodega', 'compras'],
    ])->assertSessionHas('success');

    $t->refresh();
    expect($t->prioridad)->toBe('urgente')
        ->and($t->unidad)->toBe('ecommerce')
        ->and($t->intervienen)->toBe(['compras', 'bodega'])
        ->and($t->comentarios()->where('tipo', 'edicion')->value('cuerpo'))->toContain('Urgente')->toContain('Bodega');

    // Bodega no edita una tarjeta de Marketing.
    $this->actingAs($this->jorge)->put("/app/marketing/lanzamientos/tarjeta/{$t->id}", ['prioridad' => 'normal'])->assertForbidden();
    expect($t->fresh()->prioridad)->toBe('urgente');

    $this->actingAs($this->anny)->get("/app/marketing/lanzamientos/{$this->lanzamiento->id}")->assertInertia(fn (Assert $p) => $p
        ->where('tarjetas.6.clave', 'produccion')
        ->where('tarjetas.6.unidad_label', 'E-commerce / Dropi')
        ->where('tarjetas.6.intervienen_label', 'Compras, Bodega'));
});

it('adjunta archivos y enlaces a la tarjeta y avisa al responsable', function () {
    Storage::fake('local');
    $t = ($this->tarjeta)('produccion');
    $t->update(['responsable_id' => $this->anny->id]);

    $this->actingAs($this->aracely)->post(($this->url)($t, 'adjunto'), [
        'archivos' => [UploadedFile::fake()->create('guion.pdf', 120, 'application/pdf')],
        'enlace' => 'https://drive.google.com/fotos',
    ])->assertSessionHas('success');

    expect($t->adjuntos()->count())->toBe(2)
        ->and(NotificacionErp::where('user_id', $this->anny->id)->where('titulo', 'like', 'Archivos en%')->exists())->toBeTrue();
    $archivo = $t->adjuntos()->whereNull('enlace')->sole();
    Storage::disk('local')->assertExists($archivo->path);
    $this->actingAs($this->anny)->get("/app/marketing/lanzamientos/adjunto/{$archivo->id}")->assertOk();

    // Sin archivo ni enlace no guarda nada.
    $this->actingAs($this->anny)->post(($this->url)($t, 'adjunto'), [])->assertSessionHasErrors();
});

it('liga referencias y solicitudes de su contenedor, no las de otro', function () {
    $t = ($this->tarjeta)('seleccion');
    $producto = Producto::sinKardexAutomatico(fn () => Producto::create(['referencia' => 'SIL3', 'nombre' => 'Silla 3 posiciones', 'precio_proveedor' => 10, 'activo' => true, 'desglose_stock' => false]));
    $propia = Solicitud::where('relacionado_tipo', 'contenedor')->where('relacionado_id', $this->imp->id)->sole();
    $ajena = Solicitud::where('relacionado_tipo', 'contenedor')->where('relacionado_id', $this->otro->id)->sole();

    $this->actingAs($this->aracely)->post(($this->url)($t, 'vinculo'), ['tipo' => 'producto', 'vinculo_id' => $producto->id])->assertSessionHas('success');
    $this->actingAs($this->aracely)->post(($this->url)($t, 'vinculo'), ['tipo' => 'solicitud', 'vinculo_id' => $propia->id])->assertSessionHas('success');
    $this->actingAs($this->aracely)->post(($this->url)($t, 'vinculo'), ['tipo' => 'solicitud', 'vinculo_id' => $ajena->id])->assertSessionHas('error');
    $this->actingAs($this->aracely)->post(($this->url)($t, 'vinculo'), ['tipo' => 'producto', 'vinculo_id' => $producto->id])->assertSessionHas('error');
    expect($t->vinculos()->count())->toBe(2);

    // El buscador sólo ofrece las solicitudes de este contenedor.
    $this->actingAs($this->aracely)->getJson(($this->url)($t, 'vinculables').'?tipo=solicitud')
        ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $propia->id);

    $this->actingAs($this->aracely)->get("/app/marketing/lanzamientos/{$this->lanzamiento->id}")->assertInertia(fn (Assert $p) => $p
        ->where('tarjetas.1.vinculos.0.etiqueta', 'SIL3 · Silla 3 posiciones')
        ->where('tarjetas.1.vinculos.1.estado', 'Pendiente de respuesta'));

    $v = LanzamientoVinculo::where('tipo', 'producto')->sole();
    $this->actingAs($this->aracely)->delete("/app/marketing/lanzamientos/vinculo/{$v->id}");
    expect($t->vinculos()->count())->toBe(1)
        ->and($t->comentarios()->where('tipo', 'vinculo')->count())->toBe(3);
});

it('el avance del contenedor sale de los pasos de checklist hechos', function () {
    $t = ($this->tarjeta)('recepcion');
    $total = $this->lanzamiento->tarjetas()->withCount('items')->get()->sum('items_count');
    foreach ($t->items as $i) {
        $this->actingAs($this->aracely)->post("/app/marketing/lanzamientos/item/{$i->id}", ['hecho' => true]);
    }
    $esperado = (int) floor($t->items->count() * 100 / $total);

    $this->actingAs($this->aracely)->get("/app/marketing/lanzamientos/{$this->lanzamiento->id}")->assertInertia(fn (Assert $p) => $p
        ->where('lanzamiento.avance.hechos', $t->items->count())
        ->where('lanzamiento.avance.total', $total)
        ->where('lanzamiento.avance.porcentaje', $esperado));
    $this->actingAs($this->aracely)->get('/app/marketing/lanzamientos')->assertInertia(fn (Assert $p) => $p
        ->where('contenedores.1.lanzamiento.avance.porcentaje', $esperado));
});

it('pendientes junta lo vencido, bloqueado y por aprobar de los lanzamientos vigentes', function () {
    ($this->tarjeta)('produccion')->update(['vence_en' => now()->subDay()->toDateString()]);
    ($this->tarjeta)('muestras')->update(['lista' => 'bloqueado', 'bloqueo_motivo' => 'Sin muestras']);
    ($this->tarjeta)('validacion')->update(['lista' => 'pendiente_aprobacion']);
    ($this->tarjeta)('dropi')->update(['vence_en' => now()->addDays(2)->toDateString()]);
    ($this->tarjeta)('seguimiento')->update(['vence_en' => now()->addDays(10)->toDateString()]);
    // Un lanzamiento terminado no pide atención.
    $terminado = Lanzamiento::where('importacion_id', $this->otro->id)->sole();
    $terminado->tarjetas()->where('clave', 'brief')->update(['lista' => 'bloqueado']);
    $terminado->update(['finalizado_en' => now()]);

    $this->actingAs($this->anny)->get('/app/marketing/lanzamientos')->assertInertia(fn (Assert $p) => $p
        ->has('pendientes', 4)
        ->where('pendientes.0.motivo', 'vencida')
        ->where('pendientes.1.motivo', 'bloqueada')
        ->where('pendientes.1.bloqueo', 'Sin muestras')
        ->where('pendientes.2.motivo', 'por_aprobar')
        ->where('pendientes.3.motivo', 'por_vencer')
        ->where('pendientes.0.url', fn ($u) => str_contains($u, '?tarjeta=')));
});
