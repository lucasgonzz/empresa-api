<?php

namespace Tests\Feature\ClientesAsignados;

use App\Http\Controllers\Helpers\asistente_ia\PermisosIaHelper;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 7 — CA13 y CA14: lo que la SPA se entera por la sesión (`GET api/user`) y lo que el asistente de WhatsApp
 * le permite al empleado limitado.
 *
 * Con la opción prendida, el payload del empleado limitado trae `assigned_clients_scope: true`, `client.index` (para
 * que vea la vista Clientes aunque no lo tenga guardado) y no trae los permisos de edición, eliminación,
 * importación/exportación ni planes de pago; la base de permisos no cambia. Para el dueño, el administrador y el que
 * sólo tiene «Ver clientes» el payload es el de hoy. El asistente no le da acceso general a clientes al limitado.
 *
 * Antes de implementar fallan por la columna inexistente y, una vez creada, por la clave y los permisos efectivos
 * que todavía no existen.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group clientes_asignados
 */
class Sesion_y_asistente_Test extends ClientesAsignadosTestCase
{
    /**
     * Los slugs de permisos de un empleado guardados en la base, ordenados.
     *
     * @param  \App\Models\User  $empleado
     * @return array
     */
    protected function permisos_guardados($empleado)
    {
        $slugs = DB::table('permission_empresa_user')
                    ->join('permission_empresas', 'permission_empresas.id', '=', 'permission_empresa_user.permission_empresa_id')
                    ->where('permission_empresa_user.user_id', $empleado->id)
                    ->pluck('permission_empresas.slug')
                    ->toArray();

        sort($slugs);

        return $slugs;
    }

    /**
     * Los slugs de permisos del payload de `GET api/user` de la persona actual, ordenados.
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @return array
     */
    protected function permisos_del_payload($respuesta)
    {
        $slugs = array_column($respuesta->json('user.permissions'), 'slug');

        sort($slugs);

        return $slugs;
    }

    /**
     * CA13 — payload efectivo del limitado: `assigned_clients_scope: true`; `client.index` aunque no lo tenga
     * guardado; `client.store` conservado; sin `client.update`, `client.delete`, `client.excel.*` ni
     * `payment_plan.*`; y la base (`permission_empresa_user`) no cambia.
     *
     * @test
     */
    public function test_payload_efectivo_del_limitado()
    {
        $this->prender_opcion(true);

        foreach (['v1', 'vg'] as $clave) {
            $empleado = $this->empleado($clave);
            $guardados = $this->permisos_guardados($empleado);

            $this->como($clave);

            $respuesta = $this->getJson('api/user')->assertStatus(200);

            $this->assertTrue($respuesta->json('user.assigned_clients_scope'), $clave.': la clave nueva viaja en true.');

            $efectivos = $this->permisos_del_payload($respuesta);

            $this->assertContains('client.index', $efectivos, $clave.': ve la vista Clientes.');
            $this->assertSame(1, count(array_keys($efectivos, 'client.index', true)), $clave.': «Ver clientes» no se repite.');
            $this->assertContains('client.store', $efectivos, $clave.': conserva crear clientes (alta desde Vender).');
            $this->assertContains(self::SLUG_LIMITADO, $efectivos, $clave.': conserva el permiso limitado.');

            foreach (['client.update', 'client.delete', 'client.excel.import', 'client.excel.export', 'payment_plan.store', 'payment_plan.update'] as $slug) {
                $this->assertNotContains($slug, $efectivos, $clave.': el payload no trae '.$slug.'.');
            }

            // Lo efectivo es sólo del payload: lo guardado del empleado no cambia.
            $this->assertSame($guardados, $this->permisos_guardados($empleado), $clave.': los permisos guardados no cambian.');
        }

        // V1 no tenía «Ver clientes» guardado: tampoco queda guardado después de entrar.
        $this->assertNotContains('client.index', $this->permisos_guardados($this->empleado('v1')));
    }

    /**
     * CA13 — el payload NO cambia para el dueño, el administrador (VA) y el que sólo tiene «Ver clientes» (VC): sin la
     * clave nueva y con los permisos guardados.
     *
     * @test
     */
    public function test_payload_sin_cambios_para_los_demas()
    {
        $this->prender_opcion(true);

        foreach ([$this->dueno, 'va', 'vc'] as $persona) {
            $usuario = $this->como($persona);

            $respuesta = $this->getJson('api/user')->assertStatus(200);

            $this->assertArrayNotHasKey('assigned_clients_scope', $respuesta->json('user'), 'El payload de '.$usuario->name.' no trae la clave nueva.');
            $this->assertSame($this->permisos_guardados($usuario), $this->permisos_del_payload($respuesta), 'Los permisos de '.$usuario->name.' son los guardados.');
        }

        // VA conserva todo lo que tenía guardado, incluida la edición de clientes que el limitado pierde.
        $this->como('va');

        $respuesta = $this->getJson('api/user')->assertStatus(200);

        $this->assertContains(self::SLUG_LIMITADO, $this->permisos_del_payload($respuesta));
    }

    /**
     * CA14 — el asistente de WhatsApp: con la opción prendida el limitado (V1 y VG) NO tiene `client.index` (ni los
     * de edición, importación, exportación o planes de pago) para el asistente, así que no consulta ni cobra clientes
     * por ahí; VG con la opción apagada sí lo tiene; el resto de sus permisos no cambia; VA y el dueño siguen igual.
     *
     * @test
     */
    public function test_asistente_sin_clientes_para_el_limitado()
    {
        $persona = function ($clave) {
            return User::with('permissions')->find($this->empleado($clave)->id);
        };

        // Un permiso ajeno a clientes para comprobar que no se toca.
        $this->empleado('vg')->permissions()->attach($this->permiso('provider.index')->id);

        $this->assertTrue(PermisosIaHelper::puede($persona('vg'), 'client.index'), 'Apagada, VG consulta clientes por el asistente como hoy.');
        $this->assertTrue(PermisosIaHelper::puede($persona('v1'), 'client.update'), 'Apagada, V1 conserva lo que tenía guardado.');

        $this->prender_opcion(true);

        foreach (['v1', 'vg'] as $clave) {
            foreach (['client.index', 'client.update', 'client.delete', 'client.excel.import', 'client.excel.export', 'payment_plan.store', 'payment_plan.update'] as $slug) {
                $this->assertFalse(PermisosIaHelper::puede($persona($clave), $slug), $clave.' no puede '.$slug.' por el asistente con la opción prendida.');
            }
        }

        $this->assertTrue(PermisosIaHelper::puede($persona('vg'), 'provider.index'), 'Los permisos ajenos a clientes no cambian.');
        $this->assertTrue(PermisosIaHelper::puede($persona('va'), 'client.index'), 'El administrador sigue pudiendo.');
        $this->assertTrue(PermisosIaHelper::puede($persona('vc'), 'client.index'), 'Quien sólo tiene «Ver clientes» sigue pudiendo.');
    }
}
