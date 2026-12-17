<?php

namespace App\Modules\Dropi\Services;

use App\Modules\Dropi\Actions\SincronizarDropiWeb;
use App\Modules\Dropi\Enums\CategoriaUbicacion;
use App\Modules\Dropi\Enums\EstadoPedidoDropi as E;
use App\Modules\Dropi\Models\DropiCorte;
use App\Modules\Dropi\Models\DropiLoteImpresion;
use App\Modules\Dropi\Models\DropiManifiesto;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Models\DropiPedidoItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lo que Dropi todavía muestra sin despachar, con la causa y a quién le toca
 * (audios de la bodega, 15-dic-2026: hay indemnizaciones de Dropi y nadie veía
 * cada día lo que quedó de días anteriores ni si era de bodega o del sistema).
 *
 * Sólo lee. Parte de lo que Dropi dice (la huella del sync), no del estado del
 * ERP: un paquete empacado que la transportadora no recogió sigue contando.
 */
class GuiasSinDespachar
{
    public const SIN_GUIA = 'sin_guia';

    public const SIN_CORTE = 'sin_corte';

    public const SIN_SALDO = 'sin_saldo';

    public const SIN_EMPACAR = 'sin_empacar';

    public const SIN_MANIFIESTO = 'sin_manifiesto';

    public const SIN_RECIBIR = 'sin_recibir';

    /**
     * Entraron al ERP después de generado el último corte (bodega, 17-dic-2026: 276 de
     * 357 eran pedidos de ayer tarde que sólo esperaban el corte de hoy, y parecían
     * atrasados). Se cuentan aparte; si el corte sale y quedan por fuera, pasan a SIN_GUIA.
     */
    public const ESPERA_CORTE = 'espera_corte';

    /** clave => [qué pasó, a quién le toca, qué hace] */
    public const CAUSAS = [
        self::SIN_GUIA => ['Todavía sin guía', 'Quien genera el corte', 'Generar la guía o cancelar el pedido en Dropi.'],
        self::SIN_CORTE => ['Con guía y fuera de los cortes', 'Quien genera el corte', 'Meterla a un corte e imprimirla: así no le llega a bodega.'],
        self::SIN_SALDO => ['No alcanza el saldo en el ERP', 'Compras e inventario', 'Contar, recibir la compra o cambiar el producto.'],
        self::SIN_EMPACAR => ['Hay saldo y no se ha empacado', 'Bodega', 'Buscar el producto y empacarla. Si no está en el rack, avisar a inventario.'],
        self::SIN_MANIFIESTO => ['Empacada y sin manifiesto', 'Bodega', 'Buscar el paquete y entregarlo a la transportadora.'],
        self::SIN_RECIBIR => ['En manifiesto, sin recibir', 'Logística', 'Preguntarle a la transportadora si la tiene.'],
        self::ESPERA_CORTE => ['Esperan el próximo corte', 'Quien genera el corte', 'Entraron después del último corte y salen con el próximo. No están atrasadas.'],
    ];

    /**
     * La vuelta «pendientes» recorre en menos de una hora todo lo que Dropi tiene
     * por empacar: lo que lleva este rato sin aparecer allá ya cambió de estado
     * (rechazado, entregado). Se cuenta desde la última lectura buena, no desde
     * ahora: si el sync se cae, la lista no se vacía.
     */
    private const HORAS_SIN_VERSE = 2;

    /** Los manifiestos se buscan hasta aquí: un paquete más viejo ya se reclama aparte. */
    private const DIAS_MANIFIESTO = 45;

    /** «Hasta el corte»: vacío = los de días anteriores; TODOS = también los de hoy; o el id de un corte. */
    public const TODOS = 'todos';

    /**
     * De la más vieja a la más nueva.
     *
     * Por defecto sin los cortes de hoy (bodega, 16-dic-2026): una orden de ayer que
     * entró al corte de hoy no está atrasada, y 229 de 302 eran de ésas. Lo que no
     * está en ningún corte sale siempre que sea de días anteriores.
     *
     * @return Collection<int, array{id:int, guia:string, orden:string, transportadora:string, productos:string,
     *     desde:\Illuminate\Support\Carbon, dias:int, corte:string, causa:string, detalle:string}>
     */
    public function filas(string $hasta = ''): Collection
    {
        $hoy = now()->startOfDay();
        $tope = ctype_digit($hasta) ? DropiCorte::find((int) $hasta) : null;
        $leido = SincronizarDropiWeb::estado()['ultima'];
        $pedidos = DropiPedido::query()
            ->whereIn('estado', [E::Pending, E::PendienteInventario, E::Alistando, E::Empacado, E::GestionadoEnDropi])
            ->whereHas('huella', fn ($h) => $h->whereIn('estatus_dropi', SincronizarDropiWeb::ESTADOS_POR_EMPACAR)
                ->when($leido, fn ($h) => $h->where('visto_at', '>=', $leido->copy()->subHours(self::HORAS_SIN_VERSE))))
            ->with(['huella', 'corte', 'items.vinculo', 'items.variante'])
            ->get()
            ->map(fn (DropiPedido $p) => [$p, $this->desde($p)])
            ->filter(fn ($x) => $x[1] !== null && ($hasta === self::TODOS || $this->entra($x[0]->corte, $x[1], $tope, $hoy)))
            ->sortBy(fn ($x) => [$x[1]->getTimestamp(), $x[0]->id])
            ->values();

        $saldos = $this->saldos($pedidos->flatMap(fn ($x) => $x[0]->items));
        $empacados = DB::table('dropi_estados_bitacora')->where('estado_hasta', E::Empacado->value)
            ->whereIn('pedido_id', $pedidos->filter(fn ($x) => $x[0]->estado === E::Empacado)->map(fn ($x) => $x[0]->id))
            ->groupBy('pedido_id')->selectRaw('pedido_id, MAX(created_at) AS at')->pluck('at', 'pedido_id');
        $manifiestos = $this->guiasEnManifiesto();
        $ultimoCorte = DropiLoteImpresion::query()->whereNotNull('corte_id')->latest('created_at')->value('created_at');

        return $pedidos->map(function ($x) use ($saldos, $empacados, $manifiestos, $hoy, $ultimoCorte) {
            [$p, $desde] = $x;
            [$causa, $detalle] = $this->causa($p, $saldos, $empacados[$p->id] ?? null, $manifiestos, $ultimoCorte);

            return [
                'id' => $p->id,
                'guia' => $p->tieneGuiaReal() ? (string) $p->guia : '',
                'orden' => (string) $p->dropi_orden_id,
                'transportadora' => (string) $p->transportadora,
                'productos' => $p->items->map(fn (DropiPedidoItem $i) => trim("{$i->cantidad} {$i->producto_nombre}".(($v = $i->nombreVariante()) ? " · {$v}" : '')))->implode(' + '),
                'desde' => $desde,
                'dias' => (int) $desde->copy()->startOfDay()->diffInDays($hoy, absolute: true),
                'corte' => (string) $p->corte?->etiqueta(),
                'causa' => $causa,
                'detalle' => $detalle,
            ];
        });
    }

    private function entra(?DropiCorte $corte, Carbon $desde, ?DropiCorte $tope, Carbon $hoy): bool
    {
        if ($corte && $tope) {
            return [$corte->fecha->toDateString(), (int) $corte->numero] <= [$tope->fecha->toDateString(), (int) $tope->numero];
        }

        return $desde->lt($hoy) && (! $corte || $corte->fecha->lt($hoy));
    }

    /** @return array<int, string> los últimos cortes, del más nuevo al más viejo: id => etiqueta */
    public static function cortes(): array
    {
        return DropiCorte::query()->orderByDesc('fecha')->orderByDesc('numero')->limit(30)->get()
            ->mapWithKeys(fn (DropiCorte $c) => [$c->id => $c->etiqueta()])->all();
    }

    /** Lo escogido, en palabras; una opción que no existe es la de siempre. */
    public static function nombreHasta(string $hasta): string
    {
        return match (true) {
            $hasta === self::TODOS => 'Todos los cortes, también los de hoy',
            ctype_digit($hasta) && ($c = DropiCorte::find((int) $hasta)) !== null => 'Hasta '.$c->etiqueta(),
            default => 'Sin los cortes de hoy',
        };
    }

    /** Desde cuándo está esperando: cuando salió la guía; si no tiene, cuando se creó la orden. */
    private function desde(DropiPedido $p): ?\Illuminate\Support\Carbon
    {
        return ($p->tieneGuiaReal() ? $p->guia_impresa_at : null) ?? $p->dropi_creado_at ?? $p->created_at;
    }

    /** @return array{0: string, 1: string} */
    private function causa(DropiPedido $p, Collection $saldos, ?string $empacadoAt, array $manifiestos, ?Carbon $ultimoCorte): array
    {
        if ($p->estado === E::GestionadoEnDropi) {
            return [self::SIN_CORTE, 'Es de antes del arranque del ERP: revísala en Dropi.'];
        }
        if ($p->estado === E::Empacado) {
            $cuando = $empacadoAt ? 'Empacada el '.\Illuminate\Support\Carbon::parse($empacadoAt)->format('d/m').'. ' : '';
            $m = $manifiestos[strtoupper((string) $p->guia)] ?? null;

            return $m ? [self::SIN_RECIBIR, "{$cuando}Manifiesto del {$m}."] : [self::SIN_MANIFIESTO, trim($cuando)];
        }

        // El saldo se reparte de la guía más vieja a la más nueva: con 1 lagarto y
        //   cuatro pedidos, sólo el primero «tiene saldo».
        $faltan = [];
        $pide = [];
        foreach ($p->items as $i) {
            $llave = self::llave($i);
            if ($llave === null) {
                $faltan[] = "{$i->producto_nombre}: sin vincular con el ERP";

                continue;
            }
            // El mismo producto en dos renglones se suma.
            $pide[$llave] = ['n' => ($pide[$llave]['n'] ?? 0) + $i->unidadesErp(), 'nombre' => $i->producto_nombre];
        }
        foreach ($pide as $llave => $x) {
            $hay = max(0, (int) ($saldos[$llave] ?? 0));
            if ($hay < $x['n']) {
                $faltan[] = "{$x['nombre']}: necesita {$x['n']}, ".($hay > 0 ? "quedan {$hay}" : 'no queda saldo');
            }
        }
        if (! $faltan) {
            foreach ($pide as $llave => $x) {
                $saldos[$llave] = (int) $saldos[$llave] - $x['n'];
            }
        }
        $detalle = implode(' · ', $faltan);

        return match (true) {
            $this->esperaCorte($p, $ultimoCorte) => [self::ESPERA_CORTE, $detalle],
            ! $p->tieneGuiaReal() => [self::SIN_GUIA, $detalle],
            $p->corte_id === null && ! $p->tieneGuiaImpresa() => [self::SIN_CORTE, $detalle],
            $faltan !== [] => [self::SIN_SALDO, $detalle],
            default => [self::SIN_EMPACAR, $p->estado === E::Alistando ? 'Se abrió en la estación y no se terminó.' : ''],
        };
    }

    /** Pendiente en Dropi, sin corte y llegó al ERP cuando el último ya se había generado. */
    private function esperaCorte(DropiPedido $p, ?Carbon $ultimoCorte): bool
    {
        return $ultimoCorte !== null && $p->corte_id === null && $p->fuera_de_corte_at === null && ! $p->tieneGuiaReal()
            && $p->huella?->estatus_dropi === 'PENDIENTE' && $p->created_at->gt($ultimoCorte);
    }

    private static function llave(DropiPedidoItem $i): ?string
    {
        return $i->variante_id ? "v{$i->variante_id}" : ($i->producto_id ? "p{$i->producto_id}" : null);
    }

    /** Saldo en venta de cada color o producto sin colores: de lo único que descuenta el empaque. */
    private function saldos(Collection $items): Collection
    {
        $variantes = $items->pluck('variante_id')->filter()->unique()->values();
        $productos = $items->whereNull('variante_id')->pluck('producto_id')->filter()->unique()->values();

        return DB::table('inventario_movimientos as m')
            ->join('inventario_ubicaciones as u', 'u.id', '=', 'm.ubicacion_id')
            ->whereNull('m.deleted_at')->where('u.activa', true)->where('u.codigo', 'not like', 'SIIGO-%')
            ->where('u.categoria', CategoriaUbicacion::Venta->value)
            ->where(fn ($q) => $q->whereIn('m.variante_id', $variantes)
                ->orWhere(fn ($q) => $q->whereNull('m.variante_id')->whereIn('m.producto_id', $productos)))
            ->groupByRaw('m.variante_id, CASE WHEN m.variante_id IS NULL THEN m.producto_id END')
            ->selectRaw('m.variante_id, MAX(m.producto_id) AS producto_id, SUM(m.cantidad) AS saldo')
            ->get()
            ->mapWithKeys(fn ($r) => [$r->variante_id ? "v{$r->variante_id}" : "p{$r->producto_id}" => (int) $r->saldo]);
    }

    /** @return array<string, string> guía => fecha del último manifiesto en que va */
    private function guiasEnManifiesto(): array
    {
        $out = [];
        DropiManifiesto::query()->where('dropi_creado_at', '>=', now()->subDays(self::DIAS_MANIFIESTO))
            ->orderBy('dropi_creado_at')->get(['id', 'guias', 'dropi_creado_at'])
            ->each(function (DropiManifiesto $m) use (&$out) {
                foreach ($m->guias ?? [] as $g) {
                    if (filled($g['guia'] ?? null)) {
                        $out[strtoupper((string) $g['guia'])] = $m->dropi_creado_at->format('d/m');
                    }
                }
            });

        return $out;
    }
}
