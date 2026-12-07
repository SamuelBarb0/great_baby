<?php

namespace App\Modules\Dropi\Filament\Resources\DropiDevolucionResource\Pages;

use App\Modules\Dropi\Actions\RegistrarDevolucion as RegistrarDevolucionAction;
use App\Modules\Dropi\Enums\DestinoDevolucion;
use App\Modules\Dropi\Filament\Resources\DropiDevolucionResource;
use App\Modules\Dropi\Models\DropiDevolucion;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Inventario\Support\CostoPromedio;
use Filament\Resources\Pages\Page;

/**
 * Recepción de devoluciones con pistola (3-dic-2026). En producción había 924
 * guías en «Devolución en camino» y ninguna devolución registrada: la guía la
 * buscaba un campo que reaccionaba al salir de él, el Enter de la pistola
 * intentaba registrar sin pedido y, al registrar, la pantalla se iba a la lista.
 *
 * Ahora es de corrido, sin soltar la pistola:
 *   guía + Enter → abre el pedido y el cursor pasa a los productos;
 *   productos + Enter → cuando están todos, el cursor queda en «Registrar»;
 *   Enter → registra, suena y la pantalla queda lista para la siguiente guía.
 */
class RegistrarDevolucion extends Page
{
    protected static string $resource = DropiDevolucionResource::class;

    protected static ?string $title = 'Registrar devolución';

    protected string $view = 'dropi.pages.registrar-devolucion';

    public string $guia = '';

    public ?DropiPedido $pedido = null;

    /** Por qué la guía leída no se puede recibir (no existe, no salió, ya está). */
    public ?string $aviso = null;

    /** 5.4 · lo escaneado al recibir: clave `v:{id}` / `p:{id}` => unidades. */
    public array $recibidos = [];

    public string $lectura = '';

    public ?string $ultimaLectura = null;

    public string $destino = DestinoDevolucion::Reingreso->value;

    public string $notas = '';

    /** Lo normal es que vuelva bien: los otros destinos se abren a pedido. */
    public bool $cambiarDestino = false;

    /** Resumen de la última registrada, para confirmar sin salir de la pantalla. */
    public ?array $ultimaRegistrada = null;

    public function mount(): void
    {
        // El escáner de cámara manda acá con `?guia=` cuando propone la devolución.
        $guia = (string) request()->query('guia', '');
        if (trim($guia) !== '') {
            $this->guia = $guia;
            $this->buscarGuia();
        }
    }

    public static function canAccess(array $parameters = []): bool
    {
        // Registrar es crear: la casilla «Crear» de Devoluciones Dropi manda,
        //   igual que el botón que lleva a esta pantalla.
        return DropiDevolucionResource::canCreate();
    }

    public function buscarGuia(): void
    {
        $codigo = strtoupper(trim($this->guia));
        $this->reiniciarPedido();
        if ($codigo === '') {
            return;
        }

        // Como la Estación de Empaque: la guía o el número de orden de Dropi.
        $pedido = DropiPedido::with(['items.variante.producto', 'items.producto'])
            ->where(fn ($q) => $q->where('guia', $codigo)->orWhere('dropi_orden_id', $codigo))
            ->first();

        if (! $pedido) {
            // El rótulo de devolución de Interrapidísimo trae dos códigos (7-dic-2026):
            //   arriba su «Guía de devolución» (3000…, 13 dígitos), que Dropi no
            //   conoce, y abajo la «Guía del envío devuelto», que es la del pedido.
            $this->rechazar(preg_match('/^3000\d{9}$/', $codigo)
                ? "{$codigo} es la GUÍA DE DEVOLUCIÓN de Interrapidísimo. Escanea el código de abajo: GUÍA DEL ENVÍO DEVUELTO (empieza por 2400…)."
                : "Guía {$codigo} no encontrada.");

            return;
        }
        if ($pedido->devolucion) {
            $this->rechazar("La guía {$pedido->guia} ya tiene una devolución registrada.");

            return;
        }
        if (! RegistrarDevolucionAction::salioDeBodega($pedido)) {
            $this->rechazar("La guía {$pedido->guia} no ha salido de bodega (está {$pedido->estado->label()}).");

            return;
        }

        $this->pedido = $pedido;
        $this->guia = $pedido->guia;
        $this->recibidos = array_map(fn () => 0, RegistrarDevolucionAction::esperados($pedido));
        $this->sonar('ok');
        $this->enfocar($this->recibidos ? 'producto' : 'registrar');
    }

    /** Su salida ya se reversó en el kardex: se recibe sin reingresar (ver RegistrarDevolucion). */
    public function sinSalidaEnKardex(): bool
    {
        return $this->pedido !== null && ! RegistrarDevolucionAction::tieneSalidaEnKardex($this->pedido)
            && ! RegistrarDevolucionAction::nuncaDesconto($this->pedido);
    }

    /** Salió antes del arranque en cero: lo que llegue se suma al inventario. */
    public function antesDelArranque(): bool
    {
        return $this->pedido !== null && ! RegistrarDevolucionAction::tieneSalidaEnKardex($this->pedido)
            && RegistrarDevolucionAction::nuncaDesconto($this->pedido);
    }

    /**
     * Renglones a re-escanear: referencia, esperadas y códigos que acepta.
     *
     * @return array<string, array{referencia:string, nombre:string, esperadas:int, codigos:list<string>}>
     */
    public function porEscanear(): array
    {
        if (! $this->pedido) return [];
        $esperados = RegistrarDevolucionAction::esperados($this->pedido);
        $refs = RegistrarDevolucionAction::referencias($this->pedido);
        $out = [];
        foreach ($this->pedido->items as $i) {
            if (! $i->variante_id && ! $i->producto_id) continue;
            $clave = CostoPromedio::clave($i->variante_id, $i->producto_id);
            $codigo = $i->variante_id ? $i->variante?->codigo_barras : ($i->producto?->referencia);
            $producto = $i->variante?->producto ?? $i->producto;
            $out[$clave] ??= [
                'referencia' => $refs[$clave],
                // Nombre y variante: «AND2512-79/154» solo no le dice nada a quien abre la caja.
                'nombre' => trim(($producto?->nombre ?? '') . ' ' . trim(($i->variante?->color_nombre ?? '') . ' ' . ($i->variante?->talla ?? ''))),
                'esperadas' => $esperados[$clave],
                'codigos' => [],
            ];
            if ($codigo) $out[$clave]['codigos'][] = strtoupper(trim($codigo));
        }

        return $out;
    }

    public function escanear(): void
    {
        $codigo = strtoupper(trim($this->lectura));
        $this->lectura = '';
        if ($codigo === '' || ! $this->pedido) return;

        foreach ($this->porEscanear() as $clave => $r) {
            if (! in_array($codigo, $r['codigos'], true)) continue;
            if (($this->recibidos[$clave] ?? 0) >= $r['esperadas']) {
                $this->ultimaLectura = "⚠ {$r['referencia']}: ya están las {$r['esperadas']} que se despacharon";
                $this->sonar('warn');

                return;
            }
            $this->recibidos[$clave] = ($this->recibidos[$clave] ?? 0) + 1;
            $this->ultimaLectura = "✓ {$r['referencia']} ({$this->recibidos[$clave]}/{$r['esperadas']})";
            $this->sonar('ok');
            if ($this->completo()) {
                $this->enfocar('registrar');
            }

            return;
        }
        $this->ultimaLectura = "✖ {$codigo} no es de este pedido";
        $this->sonar('error');
    }

    /**
     * Sin pistola (etiqueta que no lee, producto sin código): un clic marca
     * recibidas todas las unidades de ese producto, y otro clic las quita.
     * Sin clave, marca el pedido entero («Llegó todo»).
     */
    public function marcarRecibido(?string $clave = null): void
    {
        $renglones = $this->porEscanear();
        if ($clave === null) {
            foreach ($renglones as $k => $r) {
                $this->recibidos[$k] = $r['esperadas'];
            }
        } elseif (isset($renglones[$clave])) {
            $max = $renglones[$clave]['esperadas'];
            $this->recibidos[$clave] = ($this->recibidos[$clave] ?? 0) >= $max ? 0 : $max;
        } else {
            return;
        }

        $this->ultimaLectura = null;
        $this->enfocar($this->completo() ? 'registrar' : 'producto');
    }

    public function completo(): bool
    {
        $esperadas = array_sum(array_column($this->porEscanear(), 'esperadas'));

        return $esperadas > 0 && array_sum($this->recibidos) === $esperadas;
    }

    public function registrar(): void
    {
        if (! $this->pedido) {
            $this->enfocar('guia');

            return;
        }
        $destino = DestinoDevolucion::tryFrom($this->destino);
        if (! $destino) {
            $this->rechazar('Elige el destino del inventario.', limpiar: false);

            return;
        }
        // Re-audit DR-β UX (UX-C4) · «no llegó» es material: exige explicar cómo se detectó.
        if ($destino === DestinoDevolucion::NoLlegoFisicamente && mb_strlen(trim($this->notas)) < 10) {
            $this->rechazar('Para «NO llegó físicamente» escribe en las notas cómo se detectó (mínimo 10 letras).', limpiar: false);

            return;
        }

        try {
            $r = RegistrarDevolucionAction::run(
                guia: $this->pedido->guia,
                destino: $destino,
                userId: (int) auth()->id(),
                notas: trim($this->notas) ?: null,
                recibidos: $this->recibidos,
            );
        } catch (\Throwable $e) {
            $this->rechazar($e->getMessage(), limpiar: false);

            return;
        }

        $faltan = array_sum($r['faltantes']);
        $this->ultimaRegistrada = [
            'guia' => $this->pedido->guia,
            'cliente' => $this->pedido->cliente_nombre,
            'recibidas' => (int) $r['devolucion']->unidades_recibidas,
            'esperadas' => (int) $r['devolucion']->unidades_esperadas,
            'destino' => $destino->label(),
            'faltan' => $faltan,
            'sin_salida' => (bool) $r['sin_salida'],
        ];
        $this->guia = '';
        $this->reiniciarPedido();
        $this->destino = DestinoDevolucion::Reingreso->value;
        $this->cambiarDestino = false;
        $this->notas = '';
        $this->sonar($faltan || $r['sin_salida'] ? 'warn' : 'ok');
        $this->enfocar('guia');
    }

    /** Devoluciones registradas hoy (hora de Bogotá), para llevar la cuenta. */
    public function registradasHoy(): int
    {
        return DropiDevolucion::where('recibido_at', '>=', now()->startOfDay())->count();
    }

    /** Guías que Dropi marcó como devolución y la bodega aún no recibe. */
    public function vienenDeVuelta(): int
    {
        return DropiPedido::where('estado', \App\Modules\Dropi\Enums\EstadoPedidoDropi::DevolucionEnCamino)
            ->whereDoesntHave('devolucion')
            ->count();
    }

    private function reiniciarPedido(): void
    {
        $this->pedido = null;
        $this->aviso = null;
        $this->recibidos = [];
        $this->lectura = '';
        $this->ultimaLectura = null;
    }

    private function rechazar(string $mensaje, bool $limpiar = true): void
    {
        $this->aviso = $mensaje;
        $this->sonar('error');
        if ($limpiar) {
            $this->guia = '';
            $this->enfocar('guia');
        }
    }

    private function sonar(string $tipo): void
    {
        $this->dispatch('devolucion-sonido', tipo: $tipo);
    }

    private function enfocar(string $campo): void
    {
        $this->dispatch('devolucion-enfocar', campo: $campo);
    }
}
