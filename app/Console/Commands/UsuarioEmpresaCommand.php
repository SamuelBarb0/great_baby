<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use Illuminate\Console\Command;

/**
 * Qué empresa ve un usuario (1-dic-2026): `todas`, `great_baby` o `dropi`.
 * Sin empresa, se listan los usuarios que hoy están restringidos.
 */
class UsuarioEmpresaCommand extends Command
{
    protected $signature = 'usuarios:empresa {email? : correo del usuario} {empresa? : todas, great_baby o dropi}';

    protected $description = 'Define qué empresa ve un usuario en informes y paneles (vacío = todas).';

    public function handle(): int
    {
        $email = $this->argument('email');
        if (! $email) {
            $filas = User::whereNotNull('linea_negocio')->orderBy('name')->get(['name', 'email', 'linea_negocio'])
                ->map(fn ($u) => [$u->name, $u->email, LineaNegocio::tryFrom($u->linea_negocio)?->label() ?? $u->linea_negocio])->all();
            $filas ? $this->table(['Usuario', 'Correo', 'Ve sólo'], $filas) : $this->info('Todos los usuarios ven todas las empresas.');

            return self::SUCCESS;
        }

        $user = User::where('email', $email)->first();
        if (! $user) {
            $this->error("No hay ningún usuario con el correo {$email}.");

            return self::FAILURE;
        }
        $empresa = (string) $this->argument('empresa');
        $linea = LineaNegocio::tryFrom($empresa);
        if ($empresa !== 'todas' && ! $linea) {
            $this->error('La empresa es «todas», «great_baby» o «dropi».');

            return self::FAILURE;
        }

        $user->forceFill(['linea_negocio' => $linea?->value])->save();
        $this->info("{$user->name} ahora ve: ".($linea ? "sólo {$linea->label()}" : 'todas las empresas').'.');
        if (\App\Auth\Permisos::esRoot($user)) {
            $this->warn('Ojo: es usuario raíz y el raíz siempre ve todas las empresas.');
        }

        return self::SUCCESS;
    }
}
