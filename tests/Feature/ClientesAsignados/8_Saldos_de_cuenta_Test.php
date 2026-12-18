<?php

namespace Tests\Feature\ClientesAsignados;

use App\Models\ExtencionEmpresa;

/**
 * Archivo 8 — CA9 (ampliación): `GET api/business-units/credit-account/{id}/saldos` (saldo de una cuenta corriente
 * repartido por unidad de negocio) también expone el saldo de un cliente, así que con la opción PRENDIDA el
 * empleado limitado recibe 404 si la cuenta no es de un cliente asignado. Dueño, otros empleados y la opción
 * apagada no cambian.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group clientes_asignados
 */
class Saldos_de_cuenta_Test extends ClientesAsignadosTestCase
{
    /**
     * Le da la extensión `multiempresa` (que exige la ruta) al dueño del fixture y limpia el gate en memoria.
     *
     * @return void
     */
    protected function dar_extension_multiempresa()
    {
        $extension = ExtencionEmpresa::where('slug', 'multiempresa')->first();

        if (is_null($extension)) {
            $extension = ExtencionEmpresa::forceCreate(['slug' => 'multiempresa', 'name' => 'Unidades de negocio (multiempresa)']);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extension->id]);

        $clase = '\\App\\Http\\Controllers\\Helpers\\business_units\\MultiempresaGate';

        if (class_exists($clase)) {
            $clase::forget();
        }
    }

    /**
     * Pide los saldos por unidad de la cuenta en pesos de un cliente, con la persona actual.
     *
     * @param  \App\Models\Client  $cliente
     * @return \Illuminate\Testing\TestResponse
     */
    protected function saldos_de($cliente)
    {
        return $this->getJson('api/business-units/credit-account/'.$this->cuenta_de($cliente)->id.'/saldos');
    }

    /**
     * Prendida la opción, V1 lee la cuenta de A1 (asignado) y recibe 404 en la de B1, U1 y X1.
     *
     * @test
     */
    public function test_el_limitado_solo_lee_los_saldos_por_unidad_de_sus_clientes()
    {
        $this->dar_extension_multiempresa();
        $this->prender_opcion(true);

        $this->como('v1');

        $this->saldos_de($this->cliente_a1)->assertStatus(200);

        foreach ([$this->cliente_b1, $this->cliente_u1, $this->cliente_x1] as $ajeno) {
            $this->saldos_de($ajeno)->assertStatus(404);
        }
    }

    /**
     * El dueño, el administrador y quien sólo tiene «Ver clientes» siguen leyendo cualquier cuenta del comercio; y con
     * la opción apagada V1 también.
     *
     * @test
     */
    public function test_sin_limitar_todos_leen_como_hoy()
    {
        $this->dar_extension_multiempresa();
        $this->prender_opcion(true);

        foreach ([$this->dueno, 'va', 'vc'] as $persona) {
            $this->como($persona);
            $this->saldos_de($this->cliente_b1)->assertStatus(200);
        }

        $this->prender_opcion(false);
        $this->como('v1');
        $this->saldos_de($this->cliente_b1)->assertStatus(200);
    }
}
