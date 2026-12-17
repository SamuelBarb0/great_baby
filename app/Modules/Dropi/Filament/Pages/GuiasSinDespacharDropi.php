<?php

namespace App\Modules\Dropi\Filament\Pages;

use App\Auth\Permisos;
use App\Modules\Dropi\Actions\SincronizarDropiWeb;
use App\Modules\Dropi\Services\GuiasSinDespachar;
use BackedEnum;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;

/** «Guías sin despachar» (15-dic-2026): qué quedó de días anteriores, por qué y a quién le toca. */
class GuiasSinDespacharDropi extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clock';

    protected static ?string $navigationLabel = 'Guías sin despachar';

    protected static string|\UnitEnum|null $navigationGroup = 'Operación';

    protected static ?int $navigationSort = 0;

    protected static ?string $title = 'Guías sin despachar';

    protected static ?string $slug = 'guias-sin-despachar';

    protected ?string $subheading = 'Lo que Dropi todavía muestra sin despachar, desde lo más viejo, con la causa y a quién le toca.';

    protected string $view = 'dropi.pages.guias-sin-despachar';

    /** Cuántas se pintan; el PDF y el Excel las llevan todas. */
    public const MAX_EN_PANTALLA = 300;

    #[Url]
    public string $causa = '';

    /** «2026-12», o vacío = todos. */
    #[Url]
    public string $mes = '';

    #[Url]
    public string $buscar = '';

    /** «Hasta el corte»: ver GuiasSinDespachar::filas. */
    #[Url]
    public string $hasta = '';

    public static function canAccess(): bool
    {
        return Permisos::puede(auth()->user(), 'dropi_pedidos') || Permisos::puede(auth()->user(), 'estacion_empaque');
    }

    public function verCausa(string $causa): void
    {
        $this->causa = $this->causa === $causa ? '' : $causa;
    }

    /** @return array{porCausa: Collection, total: int, filas: Collection, meses: Collection, leido: ?\Illuminate\Support\Carbon} */
    protected function getViewData(): array
    {
        // Viene de la URL: una causa que no existe es como no filtrar.
        $this->causa = isset(GuiasSinDespachar::CAUSAS[$this->causa]) ? $this->causa : '';
        $todas = app(GuiasSinDespachar::class)->filas($this->hasta);
        $base = self::filtrar($todas, null, $this->mes, $this->buscar);
        $atrasadas = self::filtrar($base, '', '', $this->buscar);

        return [
            'porCausa' => $base->groupBy('causa')->map(fn ($g) => ['n' => $g->count(), 'dias' => (int) $g->max('dias')]),
            'total' => $atrasadas->count(),
            'filas' => $this->causa === '' ? $atrasadas : self::filtrar($base, $this->causa),
            'meses' => $todas->map(fn ($f) => $f['desde']->format('Y-m'))->unique()->sortDesc()->values(),
            'cortes' => GuiasSinDespachar::cortes(),
            'leido' => SincronizarDropiWeb::estado()['ultima'],
        ];
    }

    /**
     * Sin causa quedan por fuera las que esperan el próximo corte: no están atrasadas.
     * Al buscar sí salen, para que una orden no parezca perdida. Con null salen todas.
     */
    public static function filtrar(Collection $filas, ?string $causa = '', string $mes = '', string $buscar = ''): Collection
    {
        $t = mb_strtolower(trim($buscar));

        return $filas
            ->when($causa === '' && $t === '', fn ($c) => $c->where('causa', '!=', GuiasSinDespachar::ESPERA_CORTE))
            ->when(filled($causa), fn ($c) => $c->where('causa', $causa))
            ->when($mes !== '', fn ($c) => $c->filter(fn ($f) => $f['desde']->format('Y-m') === $mes))
            ->when($t !== '', fn ($c) => $c->filter(fn ($f) => str_contains(mb_strtolower("{$f['guia']} {$f['orden']} {$f['transportadora']} {$f['productos']}"), $t)))
            ->values();
    }
}
