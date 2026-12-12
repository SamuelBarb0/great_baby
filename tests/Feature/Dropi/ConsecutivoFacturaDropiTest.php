<?php

/**
 * 11-dic-2026: «las facturaciones no me están saliendo con numeración… es muy
 * importante la numeración interna de nosotros». El número de Dropi llevaba la
 * fecha y volvía a 0001 cada día; ahora es un consecutivo continuo que sigue
 * desde las facturas que ya había.
 */

use App\Modules\Cartera\Support\NumeroFactura;
use Illuminate\Support\Facades\DB;

it('el consecutivo de Dropi es continuo: no lleva fecha ni vuelve a 1 al otro día', function () {
    $this->travelTo(now()->setDate(2026, 12, 11)->setTime(19, 0));
    $a = NumeroFactura::dropi();
    $b = NumeroFactura::dropi();
    $this->travelTo(now()->addDay());
    $c = NumeroFactura::dropi();

    expect([$a, $b, $c])->toBe(['DRP-000001', 'DRP-000002', 'DRP-000003']);
});

it('la migración arranca el contador en las facturas DRP que ya había, sin bajarlo si ya iba más adelante', function () {
    $migracion = require database_path('migrations/2026_12_11_200000_consecutivo_continuo_facturas_dropi.php');
    DB::table('facturas_consecutivos')->where('prefijo', 'DRP-')->delete();

    // Las 8 de prod: DRP-261211-0001 … 0008.
    $cliente = App\Models\Contacto::create(['numero_documento' => '222222222', 'nombre_completo' => 'Consumidor final', 'es_cliente' => true]);
    foreach (range(1, 8) as $n) {
        App\Modules\Cartera\Models\FacturaVenta::createQuietly([
            'numero' => sprintf('DRP-261211-%04d', $n), 'contacto_id' => $cliente->id, 'estado' => 'pendiente',
            'fecha_emision' => '2026-12-11', 'fecha_vencimiento' => '2027-01-10',
            'subtotal' => 1000, 'impuestos' => 0, 'total' => 1000, 'saldo' => 1000, 'linea_negocio' => 'dropi',
        ]);
    }
    $migracion->up();
    expect(NumeroFactura::dropi())->toBe('DRP-000009');

    // Correrla otra vez no devuelve el contador.
    $migracion->up();
    expect(NumeroFactura::dropi())->toBe('DRP-000010');
});
