<?php

namespace App\Modules\Dropi\Support;

use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Dropi\Services\ImprimirGuiasDropi;
use Illuminate\Support\Collection;

/**
 * Bajar guías por su número, también de pedidos viejos (Samuel, 9-dic-2026: la
 * guía 240067110835, «Gestionado en Dropi» desde el arranque, no tiene corte y
 * no salía en «Lo que no salió del corte», que sólo mira pedidos con corte).
 *
 * Se pegan o se escanean números de guía o de orden de Dropi; cada uno trae su
 * pedido sin importar el estado ni el corte. Sólo lee: el PDF lo arma
 * GuiasVariasController, que no cambia estado, cola ni «impresa».
 *
 * Avisa lo que conviene mirar antes de reimprimir: lo que ya salió de bodega
 * (el 8269 se despachó a mano el 4-dic) y lo del flujo anterior.
 */
class GuiasPorNumero
{
    /** Ya salió de bodega: reimprimir su guía puede mandar el pedido dos veces. */
    private const YA_SALIO = [
        EstadoPedidoDropi::Despachado,
        EstadoPedidoDropi::Entregado,
        EstadoPedidoDropi::Pagado,
        EstadoPedidoDropi::DevolucionEnCamino,
        EstadoPedidoDropi::Devuelto,
    ];

    private const CANCELADO = [
        EstadoPedidoDropi::CanceladoDropi,
        EstadoPedidoDropi::CanceladoGb,
    ];

    /**
     * Los números de un texto: separados por espacios, saltos de línea, comas o
     * punto y coma, en mayúscula (el sync guarda la guía así) y sin repetir.
     *
     * @return list<string>
     */
    public static function numeros(string $texto): array
    {
        $partes = preg_split('/[\s,;]+/u', mb_strtoupper(trim($texto))) ?: [];

        return array_values(array_unique(array_filter($partes, fn ($n) => $n !== '')));
    }

    /**
     * @return array{
     *   pedidos: Collection<int, DropiPedido>,
     *   con_sticker: list<int>,
     *   no_encontrados: list<string>,
     *   avisos: list<string>,
     *   de_mas: int,
     * }
     */
    public static function buscar(string $texto): array
    {
        $numeros = self::numeros($texto);
        $de_mas = max(0, count($numeros) - ImprimirGuiasDropi::MAX_VARIAS);
        $numeros = array_slice($numeros, 0, ImprimirGuiasDropi::MAX_VARIAS);

        $pedidos = $numeros === [] ? collect() : DropiPedido::query()
            ->where(fn ($q) => $q->whereIn('guia', $numeros)->orWhereIn('dropi_orden_id', $numeros))
            ->orderBy('id')->get();

        $encontrados = $pedidos->flatMap(fn (DropiPedido $p) => [(string) $p->guia, (string) $p->dropi_orden_id])
            ->map(fn ($n) => mb_strtoupper($n))->all();
        $no_encontrados = array_values(array_filter($numeros, fn ($n) => ! in_array($n, $encontrados, true)));

        $avisos = [];
        $con_sticker = [];
        foreach ($pedidos as $p) {
            if (self::tieneSticker($p)) {
                $con_sticker[] = $p->id;
            }
            if ($aviso = self::aviso($p)) {
                $avisos[] = "{$p->guia} ({$p->cliente_nombre}): {$aviso}";
            }
        }

        return compact('pedidos', 'con_sticker', 'no_encontrados', 'avisos', 'de_mas');
    }

    /**
     * Lo escaneado, número por número y en el orden en que entró, para verlo
     * mientras se escanea (9-dic-2026, Samuel: «que se pueda usar el escáner»).
     *
     * @return list<array{numero: string, estado: 'ok'|'aviso'|'no', texto: string}>
     */
    public static function filas(string $texto): array
    {
        $numeros = array_slice(self::numeros($texto), 0, ImprimirGuiasDropi::MAX_VARIAS);
        if ($numeros === []) {
            return [];
        }
        $pedidos = DropiPedido::query()
            ->where(fn ($q) => $q->whereIn('guia', $numeros)->orWhereIn('dropi_orden_id', $numeros))
            ->orderBy('id')->get();

        return array_map(function (string $n) use ($pedidos) {
            $p = $pedidos->first(fn (DropiPedido $p) => mb_strtoupper((string) $p->guia) === $n || mb_strtoupper((string) $p->dropi_orden_id) === $n);
            if (! $p) {
                return ['numero' => $n, 'estado' => 'no', 'texto' => 'No está en el ERP'];
            }
            $quien = trim("{$p->cliente_nombre} · {$p->transportadora}", ' ·');
            $aviso = self::aviso($p);

            return ['numero' => $n, 'estado' => $aviso ? 'aviso' : 'ok', 'texto' => $aviso ? "{$quien} · {$aviso}" : $quien];
        }, $numeros);
    }

    private static function tieneSticker(DropiPedido $p): bool
    {
        return $p->tieneGuiaReal() && (bool) $p->stickerUrl();
    }

    /** Lo que conviene mirar antes de reimprimir, o null si no hay nada. */
    private static function aviso(DropiPedido $p): ?string
    {
        return match (true) {
            ! self::tieneSticker($p) => 'no tiene sticker en Dropi, no sale en el PDF.',
            in_array($p->estado, self::YA_SALIO, true) => "ya salió de bodega ({$p->estado->label()}). Confirma en Dropi antes de reimprimir.",
            in_array($p->estado, self::CANCELADO, true) => "está {$p->estado->label()}.",
            $p->estado === EstadoPedidoDropi::GestionadoEnDropi => 'es del flujo anterior (antes del 7-dic). Confirma en Dropi que no haya salido.',
            default => null,
        };
    }
}
