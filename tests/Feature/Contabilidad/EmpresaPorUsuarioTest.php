<?php

/**
 * La empresa que ve cada usuario (Lahida, reunión del 30-nov-2026: «el gerente
 * de Great Baby solo debe ver lo de Great Baby»). Vacío = todas.
 */

use App\Auth\Permisos;
use App\Models\User;
use App\Modules\Cartera\Models\MovimientoContable;
use App\Modules\Contabilidad\Enums\DestinoFiscal;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Contabilidad\Models\AsientoManual;
use App\Modules\Contabilidad\Support\FiltroEjes;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Illuminate\Support\Facades\Queue::fake();
    $this->seed(Database\Seeders\PermisosSeeder::class);
    $this->rolGerente = Role::firstOrCreate(['name' => 'Gerente', 'guard_name' => 'web']);
    $this->rolGerente->syncPermissions(collect(Permisos::MATRIZ)->filter(fn ($roles) => in_array('Gerente', $roles, true))
        ->keys()->flatMap(fn ($s) => Permisos::permisosDe($s))->all());
    $this->gerente = User::factory()->create(['name' => 'Gerente GB']);
    $this->gerente->assignRole($this->rolGerente);

    foreach ([[LineaNegocio::GreatBaby, 500000], [LineaNegocio::Dropi, 70000]] as $i => [$linea, $valor]) {
        MovimientoContable::registrarAsientoAtomico(array_map(fn ($l) => [
            'fecha' => now('America/Bogota')->toDateString(), 'cuenta_puc' => $l[0], 'debe' => $l[1], 'haber' => $l[2],
            'descripcion' => 'venta', 'origen_type' => 'App\\Prueba', 'origen_id' => $i + 1,
            'linea_negocio' => $linea, 'destino_fiscal' => DestinoFiscal::Siigo,
        ], [['130505', $valor, 0], ['413501', 0, $valor]]));
    }
});

function epuRequest(User $u, array $q = []): Request
{
    $r = Request::create('/x', 'GET', $q);
    $r->setUserResolver(fn () => $u);

    return $r;
}

it('sin empresa marcada todo sigue igual: elige la línea que quiera', function () {
    expect($this->gerente->lineaRestringida())->toBeNull()
        ->and(FiltroEjes::deRequest(epuRequest($this->gerente, ['linea' => 'dropi']))->linea)->toBe('dropi')
        ->and(FiltroEjes::deRequest(epuRequest($this->gerente, ['linea' => 'todas']))->linea)->toBe('todas')
        ->and(Permisos::puedeAccederPanel($this->gerente))->toBeTrue();
});

it('quien sólo ve Great Baby ve Great Baby aunque pida otra cosa, y no entra al panel de Dropi', function () {
    $this->gerente->forceFill(['linea_negocio' => 'great_baby'])->save();

    expect($this->gerente->lineaRestringida())->toBe(LineaNegocio::GreatBaby)
        ->and(FiltroEjes::deRequest(epuRequest($this->gerente, ['linea' => 'dropi']))->linea)->toBe('great_baby')
        ->and(FiltroEjes::deRequest(epuRequest($this->gerente, ['linea' => 'todas']))->linea)->toBe('great_baby')
        ->and(Permisos::puedeAccederPanel($this->gerente))->toBeFalse();

    $this->actingAs($this->gerente);
    $props = $this->get('/app/contabilidad/estado-resultados?linea=todas')->assertOk()->viewData('page')['props'];
    expect($props['filtros']['linea'])->toBe('great_baby')
        ->and($props['ingresos']['total'])->toBe(500000.0)
        ->and($props['opcionesEjes']['restringida'])->toBe('great_baby')
        ->and($props['opcionesEjes']['lineas'])->toHaveCount(1);

    $balance = $this->get('/app/contabilidad/balance-general?linea=dropi')->viewData('page')['props'];
    expect($balance['activo']['total'])->toBe(500000.0);

    $this->get('/admin')->assertForbidden();
});

it('quien sólo ve Dropi ve Dropi en los informes del ERP', function () {
    $this->gerente->forceFill(['linea_negocio' => 'dropi'])->save();
    $this->actingAs($this->gerente);

    $props = $this->get('/app/contabilidad/estado-resultados')->viewData('page')['props'];
    expect($props['ingresos']['total'])->toBe(70000.0)
        ->and(Permisos::puedeAccederPanel($this->gerente))->toBeTrue();
});

it('los asientos manuales del ERP también se filtran por la empresa del usuario', function () {
    $contador = Role::firstOrCreate(['name' => 'Contador', 'guard_name' => 'web']);
    $contador->syncPermissions(collect(Permisos::MATRIZ)->filter(fn ($roles) => in_array('Contador', $roles, true))
        ->keys()->flatMap(fn ($s) => Permisos::permisosDe($s))->all());
    $this->gerente->assignRole($contador);
    foreach ([LineaNegocio::GreatBaby, LineaNegocio::Dropi] as $linea) {
        AsientoManual::create(['fecha' => now()->toDateString(), 'glosa' => "Asiento de {$linea->label()}", 'linea_negocio' => $linea,
            'valor_total' => 1, 'estado' => 'cuadrado', 'user_id' => $this->gerente->id]);
    }
    $this->gerente->forceFill(['linea_negocio' => 'great_baby'])->save();
    $this->actingAs($this->gerente);

    $asientos = $this->get('/app/contabilidad/asientos-manuales?linea=dropi')->viewData('page')['props']['asientos']['data'];
    expect($asientos)->toHaveCount(1)->and($asientos[0]['glosa'])->toBe('Asiento de Great Baby');
});

it('el comando define y lista la empresa de cada usuario; el raíz siempre ve todas', function () {
    $this->artisan('usuarios:empresa', ['email' => $this->gerente->email, 'empresa' => 'great_baby'])->assertSuccessful();
    expect($this->gerente->refresh()->linea_negocio)->toBe('great_baby');
    $this->artisan('usuarios:empresa')->expectsOutputToContain('Gerente GB')->assertSuccessful();
    $this->artisan('usuarios:empresa', ['email' => $this->gerente->email, 'empresa' => 'otra'])->assertFailed();
    $this->artisan('usuarios:empresa', ['email' => $this->gerente->email, 'empresa' => 'todas'])->assertSuccessful();
    expect($this->gerente->refresh()->linea_negocio)->toBeNull();

    $root = User::factory()->create();
    $root->forceFill(['linea_negocio' => 'great_baby'])->save();
    if (Permisos::esRoot($root)) {
        expect($root->lineaRestringida())->toBeNull();
    } else {
        expect($root->lineaRestringida())->toBe(LineaNegocio::GreatBaby);
    }
});
