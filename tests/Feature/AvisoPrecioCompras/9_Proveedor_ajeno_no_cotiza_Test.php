<?php

namespace Tests\Feature\AvisoPrecioCompras;

use App\Models\Provider;
use App\Models\User;

/**
 * Aviso de precio en compras - ronda 3: un proveedor de OTRO comercio no puede influir en el resultado.
 *
 * La cotizacion del dolar del proveedor solo vale si el proveedor es del dueño: con el `provider_id` de otro
 * comercio (o un articulo propio apuntando a un proveedor ajeno) se usa el dolar del dueño.
 *
 * 🔴 Rojo esperado ANTES de arreglar: `Provider::find($provider_id)` no se cruza con el dueño.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Proveedor_ajeno_no_cotiza_Test extends AvisoPrecioComprasTestCase
{
    /**
     * Crea un proveedor de otro dueño con dolar propio de 1234.
     *
     * @return \App\Models\Provider
     */
    protected function proveedor_ajeno_con_dolar()
    {
        $otro_dueno = User::create([
            'name'     => 'Otro dueño proveedor ajeno',
            'email'    => uniqid('otro_prov_') . '@test.local',
            'password' => bcrypt(uniqid()),
        ]);

        return Provider::create([
            'name'    => 'Proveedor ajeno aviso',
            'user_id' => $otro_dueno->id,
            'dolar'   => 1234,
        ]);
    }

    /**
     * Costo nuevo en dolares con el provider_id de otro comercio: se cotiza con el dolar del dueño (1000).
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_proveedor_de_la_compra_ajeno_no_pone_su_dolar()
    {
        $ajeno = $this->proveedor_ajeno_con_dolar();

        $articulo = $this->crear_articulo('Insumo proveedor ajeno compra', 1000);

        $respuesta = $this->pedir_avisos([$this->renglon($articulo, 1, 1)], ['provider_id' => $ajeno->id]);

        $respuesta->assertStatus(200);

        $fila = $this->fila($respuesta, $articulo->id);

        $this->assertEqualsWithDelta(1000, (float) $fila['costo_nuevo'], 0.01, 'Se cotiza con el dolar del dueño, no con el 1234 del proveedor ajeno.');
        $this->assertEqualsWithDelta(0.00, (float) $fila['variacion_porcentaje'], 0.001);
    }

    /**
     * Un articulo propio cuyo provider_id apunta a un proveedor ajeno: el costo actual en dolares tampoco
     * usa el dolar ajeno.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_proveedor_ajeno_del_articulo_no_pone_su_dolar()
    {
        $ajeno = $this->proveedor_ajeno_con_dolar();

        $articulo = $this->crear_articulo('Insumo proveedor ajeno articulo', 10, ['cost_in_dollars' => 1, 'provider_id' => $ajeno->id]);

        $fila = $this->aviso_de($articulo, 10000);

        $this->assertEqualsWithDelta(10000, (float) $fila['costo_actual'], 0.01, '10 USD a 1000 del dueño, no a 1234.');
        $this->assertEqualsWithDelta(0.00, (float) $fila['variacion_porcentaje'], 0.001);
    }
}
