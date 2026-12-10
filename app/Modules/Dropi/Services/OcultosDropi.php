<?php

namespace App\Modules\Dropi\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Los productos de Dropi que el ERP ocultó por no tener stock (reunión con
 * Laida y Ara, 9-dic-2026, punto 4: «no eliminarlos», son el catálogo; poder
 * esconderlos y volverlos a mostrar).
 *
 * Ocultar es ponerlo PRIVADO en Dropi: sale del catálogo que ven los
 * dropshippers y no se borra. Archivar no se puede (la subcuenta del ERP no
 * tiene permiso, probado el 10-dic). Esta lista separa lo que ocultó el ERP de
 * lo que Ara dejó privado a propósito (con stock privado para alguien): solo lo
 * de la lista se vuelve a mostrar solo al llegarle stock, o con «Mostrar los
 * que ocultó el ERP».
 */
class OcultosDropi
{
    public const ARCHIVO = 'dropi/ocultos-sin-stock.json';

    /** @return array<int, array{por: ?int, at: string}> id de Dropi → quién y cuándo */
    public function todos(): array
    {
        if (! Storage::disk('local')->exists(self::ARCHIVO)) {
            return [];
        }
        $datos = json_decode((string) Storage::disk('local')->get(self::ARCHIVO), true);

        return is_array($datos) ? array_combine(array_map('intval', array_keys($datos)), array_values($datos)) : [];
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_keys($this->todos());
    }

    public function contiene(int $id): bool
    {
        return isset($this->todos()[$id]);
    }

    /** @param  list<int>  $ids */
    public function agregar(array $ids, ?int $userId): void
    {
        $this->editar(function (array $lista) use ($ids, $userId) {
            foreach ($ids as $id) {
                $lista[(int) $id] = ['por' => $userId, 'at' => now()->toIso8601String()];
            }

            return $lista;
        });
    }

    /** @param  list<int>  $ids */
    public function quitar(array $ids): void
    {
        $this->editar(fn (array $lista) => array_diff_key($lista, array_flip(array_map('intval', $ids))));
    }

    /** Leer, cambiar y guardar sin pisar a otro proceso que esté haciendo lo mismo. */
    private function editar(callable $cambio): void
    {
        Cache::lock('dropi:ocultos-sin-stock', 10)->block(8, function () use ($cambio) {
            Storage::disk('local')->put(self::ARCHIVO, json_encode($cambio($this->todos()), JSON_UNESCAPED_UNICODE));
        });
    }
}
