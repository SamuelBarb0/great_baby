<?php

use App\Modules\Dropi\Jobs\LeerCatalogoDropiJob;
use Illuminate\Console\Scheduling\Schedule;

function eventoCatalogo(): ?Illuminate\Console\Scheduling\Event
{
    return collect(app(Schedule::class)->events())
        ->first(fn ($e) => $e->description === LeerCatalogoDropiJob::class);
}

it('el catálogo de Dropi se lee solo cada 10 minutos', function () {
    $evento = eventoCatalogo();

    expect($evento)->not->toBeNull()
        ->and($evento->expression)->toBe('*/10 * * * *');
});

it('el catálogo sólo se lee solo cuando el sync de Dropi está prendido', function () {
    config(['dropi.web.sync_activo' => true]);
    expect(eventoCatalogo()->filtersPass(app()))->toBeTrue();

    config(['dropi.web.sync_activo' => false]);
    expect(eventoCatalogo()->filtersPass(app()))->toBeFalse();
});
