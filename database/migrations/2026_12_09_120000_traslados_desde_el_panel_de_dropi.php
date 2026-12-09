<?php

use App\Auth\Permisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * La casilla «Traslados entre racks y bodegas» del panel de Dropi (9-dic-2026).
 *
 * Sin tabla nueva: el traslado usa `traslados_inventario` tal como está. Sólo
 * se siembra el permiso, igual que las otras secciones nuevas, para que
 * aparezca en la pantalla de Roles. Nace para root; a Ara y al encargado de
 * la bodega grande se les marca ahí.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Permission::where('name', 'like', 'ver.%')->exists()) {
            return;
        }
        $nombre = Permisos::permiso('dropi_traslados');
        Permission::firstOrCreate(['name' => $nombre, 'guard_name' => 'web']);
        Role::whereIn('name', ['Aracely', 'Gerencia'])->where('guard_name', 'web')->get()
            ->each(fn (Role $r) => $r->givePermissionTo($nombre));
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (Schema::hasTable('permissions')) {
            Permission::where('name', Permisos::permiso('dropi_traslados'))->delete();
        }
    }
};
