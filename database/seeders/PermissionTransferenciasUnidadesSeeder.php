<?php

namespace Database\Seeders;

use App\Models\PermissionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra los permisos de empleado de las transferencias entre unidades en bases de produccion que ya existen (mision
 * transferencias-entre-unidades, c2): `unidades_transferencias.index` (ver), `.enviar` (pedir, borrar un pedido y enviar) y
 * `.recibir` (recibir, rechazar y resolver faltantes).
 *
 * Existe ademas de las entradas en `PermisosCatalogoHelper` (que usa `PermissionSeeder` en bases nuevas) porque usa
 * `firstOrCreate` y se corre suelto sin duplicar filas: `php artisan db:seed --class=PermissionTransferenciasUnidadesSeeder`.
 */
class PermissionTransferenciasUnidadesSeeder extends Seeder
{
    /**
     * Crea los permisos si faltan, con el nombre y el grupo del catalogo.
     *
     * @return void
     */
    public function run()
    {
        $permisos = [
            'unidades_transferencias.index'   => 'Ver las transferencias entre unidades',
            'unidades_transferencias.enviar'  => 'Transferencias entre unidades: pedir, borrar un pedido y enviar mercadería',
            'unidades_transferencias.recibir' => 'Transferencias entre unidades: recibir, rechazar y resolver faltantes',
        ];

        foreach ($permisos as $slug => $nombre) {
            PermissionEmpresa::firstOrCreate(['slug' => $slug], ['name' => $nombre, 'model_name' => 'Unidades de negocio']);
        }
    }
}
