<?php

/**
 * Informe mensual de Marketing en PDF (3-dic-2026, «Requerimientos Marketing
 * V5», punto 6).
 *
 *  - Un informe por mes; al abrirlo trae del ERP los pedidos y las ventas.
 *  - Costo por resultado sólo con inversión y resultados; totales por unidad;
 *    conversaciones y compras nunca se suman.
 *  - Lo que falta dice «no suministrado»; la variación sólo si los dos meses
 *    tienen el dato.
 *  - Nunca atribuye las ventas a Meta Ads.
 *  - Los textos se corrigen antes del PDF, que sale con sus 16 páginas.
 */

use App\Models\User;
use App\Modules\Dropi\Enums\EstadoCorte;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Marketing\Models\InformeMarketing;
use App\Modules\Marketing\Services\InformeMensual;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->anny = User::factory()->create(['name' => 'Anny']);
    $this->anny->assignRole(Role::firstOrCreate(['name' => 'Marketing', 'guard_name' => 'web']));
    $this->servicio = app(InformeMensual::class);
    $this->abrir = function (string $periodo) {
        $this->actingAs($this->anny)->post('/app/marketing/informes', ['periodo' => $periodo]);

        return InformeMarketing::where('periodo', $periodo)->sole();
    };
    $this->campana = fn (InformeMarketing $i, array $d) => $this->actingAs($this->anny)->post("/app/marketing/informes/{$i->id}/campanas", [
        'unidad' => 'mayoristas', 'tipo_resultado' => 'conversaciones', 'ctr_tipo' => 'ctr', ...$d,
    ]);
});

it('abre un informe por mes y trae del ERP los pedidos de Dropi, sin los cancelados', function () {
    $corte = DropiCorte::create(['fecha' => '2026-11-10', 'numero' => 1, 'estado' => EstadoCorte::Abierto]);
    $pedido = function (int $orden, string $fecha, string $estado = 'entregado') use ($corte) {
        $p = DropiPedido::create(['corte_id' => $corte->id, 'guia' => (string) $orden, 'dropi_orden_id' => $orden, 'cliente_nombre' => 'Ana', 'monto_esperado_proveedor' => 1000]);
        $p->forceFill(['estado' => $estado, 'dropi_creado_at' => $fecha])->save();
    };
    $pedido(1, '2026-11-03 10:00');
    $pedido(2, '2026-11-28 18:00');
    $pedido(3, '2026-11-15 09:00', 'cancelado_dropi');
    $pedido(4, '2026-10-30 09:00');

    $i = ($this->abrir)('2026-11');
    expect($i->resultados['erp']['dropi']['pedidos'])->toBe(2)
        ->and($i->periodoLabel())->toBe('Noviembre 2026');

    // Abrir de nuevo el mismo mes no crea otro.
    ($this->abrir)('2026-11');
    expect(InformeMarketing::count())->toBe(1);

    $this->actingAs($this->anny)->get("/app/marketing/informes/{$i->id}")->assertInertia(fn (Assert $p) => $p
        ->component('Marketing/Informes/Editor')
        ->where('calculo.resultados.dropi.pedidos.valor', 2)
        ->where('calculo.resultados.dropi.pedidos.origen', 'erp'));
});

it('calcula el costo por resultado y los totales por unidad sin sumar resultados distintos', function () {
    $i = ($this->abrir)('2026-11');
    ($this->campana)($i, ['nombre' => 'Mayoristas WhatsApp', 'resultados' => 100, 'inversion' => 500000])->assertSessionHas('success');
    ($this->campana)($i, ['nombre' => 'Catálogo', 'tipo_resultado' => 'compras', 'resultados' => 10, 'inversion' => 300000, 'costo_resultado' => 31000]);
    ($this->campana)($i, ['nombre' => 'Dropi ventas', 'unidad' => 'ecommerce', 'tipo_resultado' => 'compras', 'resultados' => 20]);

    $c = $this->servicio->calcular($i->fresh());
    $porNombre = collect($c['pautas']['campanas'])->keyBy('nombre');

    expect($porNombre['Mayoristas WhatsApp']['costo_resultado'])->toBe(5000.0)
        ->and($porNombre['Mayoristas WhatsApp']['costo_calculado'])->toBeTrue()
        ->and($porNombre['Catálogo']['costo_resultado'])->toBe(31000.0)
        ->and($porNombre['Catálogo']['costo_calculado'])->toBeFalse()
        // Sin inversión no hay costo por resultado.
        ->and($porNombre['Dropi ventas']['costo_resultado'])->toBeNull()
        ->and($c['pautas']['por_unidad']['mayoristas']['inversion'])->toBe(800000.0)
        ->and($c['pautas']['por_unidad']['mayoristas']['resultados_por_tipo'])->toBe(['Conversaciones' => 100, 'Compras' => 10])
        ->and($c['pautas']['por_unidad']['ecommerce']['inversion'])->toBeNull()
        ->and($c['pautas']['inversion_total'])->toBe(800000.0)
        ->and($c['pautas']['inversion_incompleta'])->toBeTrue();

    $textos = $this->servicio->textos($i->fresh());
    expect($textos['inversion']['texto'])->toContain('$ 800.000')->toContain('falta la inversión de alguna campaña')
        // La principal de Mayoristas es la de mayor inversión.
        ->and($textos['campana_mayoristas']['texto'])->toContain('Mayoristas WhatsApp')->toContain('100 conversaciones')
        ->and($textos['campana_dropi']['texto'])->toContain('inversión no suministrado');
});

it('dice «no suministrado» lo que falta y compara con el mes anterior sólo con datos de los dos meses', function () {
    $oct = ($this->abrir)('2026-10');
    $this->actingAs($this->anny)->put("/app/marketing/informes/{$oct->id}/metricas", ['metricas' => ['instagram' => ['visualizaciones_total' => 1000]]]);
    $nov = ($this->abrir)('2026-11');
    $this->actingAs($this->anny)->put("/app/marketing/informes/{$nov->id}/metricas", ['metricas' => [
        'instagram' => ['visualizaciones_organicas' => 900, 'visualizaciones_pagadas' => 600, 'interacciones' => 320],
        'facebook' => ['seguidores_nuevos' => 15],
    ]])->assertSessionHas('success');

    $t = $this->servicio->textos($nov->fresh());
    expect($t['visualizaciones']['texto'])
        ->toContain('Instagram: 1.500 visualizaciones (900 orgánicas y 600 pagadas) (aumentó 50,0 % frente a octubre 2026)')
        ->toContain('Facebook: visualizaciones no suministrado')
        // Con una sola plataforma no se inventa el total.
        ->and($t['interacciones']['texto'])->toContain('Total de interacciones no suministrado')->toContain('Instagram: 320')
        ->and($t['seguidores']['texto'])->toContain('Facebook: 15 seguidores nuevos; variación neta no suministrado');
});

it('separa Mayoristas y Dropi y nunca atribuye las ventas a Meta Ads', function () {
    $i = ($this->abrir)('2026-11');
    ($this->campana)($i, ['nombre' => 'Mayoristas', 'resultados' => 50, 'inversion' => 200000]);
    $this->actingAs($this->anny)->put("/app/marketing/informes/{$i->id}/resultados", [
        'mayoristas' => ['ventas' => 2000000, 'observaciones' => 'Llegó el contenedor de coches.'],
        'dropi' => ['pedidos' => 40],
    ])->assertSessionHas('success');

    $c = $this->servicio->calcular($i->fresh());
    expect($c['resultados']['mayoristas']['ventas'])->toBe(['valor' => 2000000.0, 'origen' => 'corregido'])
        ->and($c['resultados']['dropi']['pedidos']['valor'])->toBe(40.0)
        ->and($c['resultados']['dropi']['inversion'])->toBeNull();

    $t = $this->servicio->textos($i->fresh());
    expect($t['resultados_mayoristas']['texto'])
        ->toContain('$ 200.000')->toContain('$ 2.000.000')
        ->toContain('No hay información de atribución')
        ->toContain('Llegó el contenedor de coches.')
        ->and($t['resultados_dropi']['texto'])->toContain('Inversión en campañas de E-commerce / Dropi: no suministrado')->toContain('Pedidos: 40')
        ->and(mb_strtolower($t['resultados_mayoristas']['texto'].$t['resultados_dropi']['texto']))->not->toContain('gracias a');
});

it('guarda los textos corregidos, no guarda los que quedan iguales y restablece', function () {
    $i = ($this->abrir)('2026-11');
    $propuesto = $this->servicio->textos($i)['publicaciones']['texto'];

    $this->actingAs($this->anny)->put("/app/marketing/informes/{$i->id}/textos", ['textos' => [
        'publicaciones' => 'Mes de lanzamientos: contenidos de los coches nuevos.',
        'reels' => $this->servicio->textos($i)['reels']['texto'],
    ]])->assertSessionHas('success');
    expect($i->fresh()->textos)->toBe(['publicaciones' => 'Mes de lanzamientos: contenidos de los coches nuevos.'])
        ->and($this->servicio->textos($i->fresh())['publicaciones']['editado'])->toBeTrue();

    $this->actingAs($this->anny)->put("/app/marketing/informes/{$i->id}/textos", ['restablecer' => 'publicaciones']);
    expect($i->fresh()->textos)->toBeNull()
        ->and($this->servicio->textos($i->fresh())['publicaciones']['texto'])->toBe($propuesto);
});

it('guarda publicaciones del mes con su imagen y saca el PDF con 16 páginas', function () {
    Storage::fake('local');
    $i = ($this->abrir)('2026-11');

    $this->actingAs($this->anny)->post("/app/marketing/informes/{$i->id}/publicaciones", [
        'fecha' => '2026-12-02', 'tipo' => 'reel',
    ])->assertSessionHasErrors('fecha');
    $this->actingAs($this->anny)->post("/app/marketing/informes/{$i->id}/publicaciones", [
        'fecha' => '2026-11-12', 'tipo' => 'reel', 'descripcion' => 'Coche 3 en 1', 'destacada' => 1,
        'imagen' => UploadedFile::fake()->image('reel.jpg', 600, 600),
    ])->assertSessionHas('success');
    $p = $i->publicaciones()->sole();
    Storage::disk('local')->assertExists($p->imagen);
    ($this->campana)($i, ['nombre' => 'Mayoristas', 'resultados' => 50, 'inversion' => 200000, 'creativo' => UploadedFile::fake()->image('c.png', 400, 400)]);

    $r = $this->actingAs($this->anny)->get("/app/marketing/informes/{$i->id}/pdf");
    $r->assertOk();
    expect($r->headers->get('content-type'))->toContain('pdf')
        ->and(preg_match_all('#/Type\s*/Page[^s]#', $r->getContent()))->toBe(16)
        ->and($i->fresh()->generado_en)->not->toBeNull();
});

it('sólo Marketing y los roots entran', function () {
    $vendedor = User::factory()->create();
    $vendedor->assignRole(Role::firstOrCreate(['name' => 'Vendedor', 'guard_name' => 'web']));
    $this->actingAs($vendedor)->get('/app/marketing/informes')->assertForbidden();
    $this->actingAs($this->anny)->get('/app/marketing/informes')->assertOk();
});
