<?php

namespace App\Modules\Dropi\Support;

use App\Modules\Dropi\Models\DropiPedido;
use Illuminate\Support\Facades\DB;

/**
 * Rastro de cada guía que sale por la impresora (15-dic-2026). Antes el ERP sólo
 * guardaba el lote del corte: cuando aparecieron cinco paquetes repetidos no hubo
 * cómo saber cuántas veces se había impreso su guía ni quién.
 *
 * Se compara con la guía que tiene hoy el pedido: si la guía se anuló y Dropi dio
 * otra, la nueva no cuenta como impresa.
 */
class ImpresionesDeGuia
{
    /** Salió sola en la estación al cerrar el empaque. */
    public const ESTACION = 'estacion';

    /** Alguien la pidió con un botón de la estación. */
    public const REIMPRESION = 'reimpresion';

    /** Se abrió con otras en un solo PDF («Imprimir N guías»). */
    public const LISTA = 'lista';

    /** @param  list<int>  $pedidoIds */
    public static function registrar(array $pedidoIds, string $origen, ?int $userId): void
    {
        $ahora = now();
        $filas = DropiPedido::withTrashed()->whereIn('id', $pedidoIds)->get(['id', 'guia'])->map(fn ($p) => [
            'pedido_id' => $p->id, 'guia' => $p->guia, 'origen' => $origen, 'user_id' => $userId,
            'created_at' => $ahora, 'updated_at' => $ahora,
        ])->all();

        if ($filas) {
            DB::table('dropi_guia_impresiones')->insert($filas);
        }
    }

    /** ¿Ya salió esta guía por la impresora de la estación? */
    public static function enEstacion(DropiPedido $pedido): bool
    {
        return self::de($pedido)->whereIn('i.origen', [self::ESTACION, self::REIMPRESION])->exists();
    }

    /** «hoy a las 12:15 p. m. por Aracely», o null si no ha salido. */
    public static function ultima(DropiPedido $pedido): ?string
    {
        $i = self::de($pedido)->leftJoin('users as u', 'u.id', '=', 'i.user_id')
            ->orderByDesc('i.id')->first(['i.created_at', 'u.name']);
        if (! $i) {
            return null;
        }
        $cuando = \Illuminate\Support\Carbon::parse($i->created_at)->timezone('America/Bogota');

        return ($cuando->isSameDay(now('America/Bogota')) ? 'hoy' : 'el '.$cuando->format('d/m'))
            .' a las '.$cuando->format('g:i a').($i->name ? " por {$i->name}" : '');
    }

    private static function de(DropiPedido $pedido): \Illuminate\Database\Query\Builder
    {
        return DB::table('dropi_guia_impresiones as i')->where('i.pedido_id', $pedido->id)->where('i.guia', $pedido->guia);
    }
}
