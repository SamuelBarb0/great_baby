<?php

namespace App\Console\Commands;

use App\Modules\Dropi\Enums\CategoriaUbicacion;
use App\Modules\Dropi\Models\InventarioUbicacion;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Crea una bodega (sede) y sus racks, o le agrega racks a una que ya existe.
 *
 * La pantalla de ubicaciones crea de a una fila y sólo para root; los 435
 * racks de la bodega principal salieron de un seeder. Esto es lo mismo para
 * una bodega nueva, como el espacio de Ara en la bodega grande (reunión del
 * 9-dic-2026): `inventario:crear-bodega DROPI-ALM "Bodegaje Dropi" --racks=4
 * --responsable=19`.
 *
 * Se puede correr dos veces: lo que ya existe (por su código) no se duplica.
 * Con --ensayo sólo muestra lo que haría.
 */
class CrearBodegaConRacksCommand extends Command
{
    protected $signature = 'inventario:crear-bodega
        {codigo : Código de la bodega, p. ej. DROPI-ALM}
        {nombre : Nombre que se ve en las pantallas}
        {--categoria=almacenaje : venta, almacenaje, cuarentena, reserva_proveedor…}
        {--responsable= : Id del usuario encargado (aprueba lo que sale de ahí)}
        {--racks=0 : Cuántos racks crear dentro (CODIGO-R1, CODIGO-R2…)}
        {--ensayo : Muestra lo que haría, sin escribir}';

    protected $description = 'Crea una bodega con sus racks (o agrega racks a una existente), con su categoría y su encargado.';

    public function handle(): int
    {
        $codigo = mb_strtoupper(trim((string) $this->argument('codigo')));
        $nombre = trim((string) $this->argument('nombre'));
        $categoria = CategoriaUbicacion::tryFrom((string) $this->option('categoria'));
        $racks = (int) $this->option('racks');
        $responsableId = $this->option('responsable') !== null ? (int) $this->option('responsable') : null;
        $ensayo = (bool) $this->option('ensayo');

        if ($codigo === '' || $nombre === '' || ! $categoria || $racks < 0 || $racks > 200) {
            $this->error('Revise el código, el nombre, la categoría ('.implode(', ', array_column(CategoriaUbicacion::cases(), 'value')).') y los racks (0 a 200).');

            return self::FAILURE;
        }
        $responsable = $responsableId ? User::find($responsableId) : null;
        if ($responsableId && ! $responsable) {
            $this->error("No existe el usuario {$responsableId}.");

            return self::FAILURE;
        }

        $sede = InventarioUbicacion::where('codigo', $codigo)->first();
        if ($sede && $sede->bodega_id) {
            $this->error("{$codigo} ya existe y es un rack de otra bodega, no una bodega.");

            return self::FAILURE;
        }
        $nuevos = collect(range(1, $racks ?: 1))->take($racks)
            ->map(fn ($n) => "{$codigo}-R{$n}")
            ->reject(fn ($c) => InventarioUbicacion::where('codigo', $c)->exists())
            ->values();

        $this->line(($sede ? "Bodega {$codigo} ya existe (id {$sede->id})" : "Bodega nueva {$codigo} «{$nombre}»")
            ." · {$categoria->label()}".($responsable ? " · encargado {$responsable->name}" : ''));
        $this->line('Racks nuevos: '.($nuevos->isEmpty() ? 'ninguno' : $nuevos->implode(', ')));
        if ($ensayo) {
            $this->warn('Ensayo: no se escribió nada.');

            return self::SUCCESS;
        }

        DB::transaction(function () use (&$sede, $codigo, $nombre, $categoria, $responsableId, $nuevos) {
            $sede ??= InventarioUbicacion::create([
                'codigo' => $codigo, 'nombre' => $nombre, 'categoria' => $categoria, 'activa' => true,
                'responsable_user_id' => $responsableId,
            ]);
            if ($responsableId && (int) $sede->responsable_user_id !== $responsableId) {
                $sede->forceFill(['responsable_user_id' => $responsableId])->save();
            }
            foreach ($nuevos as $rack) {
                $n = substr($rack, strlen($codigo) + 2);
                InventarioUbicacion::create([
                    'bodega_id' => $sede->id, 'codigo' => $rack, 'nombre' => "{$sede->nombre} · Rack {$n}",
                    'pasillo' => $n, 'categoria' => $categoria, 'activa' => true,
                ]);
            }
        });

        $this->info("Listo: {$codigo} (id {$sede->id}) con ".InventarioUbicacion::where('bodega_id', $sede->id)->count().' racks.');

        return self::SUCCESS;
    }
}
