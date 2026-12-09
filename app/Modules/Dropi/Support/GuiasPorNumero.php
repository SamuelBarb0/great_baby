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
            $quien = "{$p->guia} ({$p->cliente_nombre})";
            if (! $p->tieneGuiaReal() || ! $p->stickerUrl()) {
                $avisos[] = "{$quien}: no tiene sticker en Dropi, no sale en el PDF.";

                continue;
            }
            $con_sticker[] = $p->id;
            if (in_array($p->estado, self::YA_SALIO, true)) {
                $avisos[] = "{$quien}: ya salió de bodega ({$p->estado->label()}). Confirma en Dropi antes de reimprimir.";
            } elseif (in_array($p->estado, self::CANCELADO, true)) {
                $avisos[] = "{$quien}: está {$p->estado->label()}.";
            } elseif ($p->estado === EstadoPedidoDropi::GestionadoEnDropi) {
                $avisos[] = "{$quien}: es del flujo anterior (antes del 7-dic). Confirma en Dropi que no haya salido.";
            }
        }

        return compact('pedidos', 'con_sticker', 'no_encontrados', 'avisos', 'de_mas');
    }
}
