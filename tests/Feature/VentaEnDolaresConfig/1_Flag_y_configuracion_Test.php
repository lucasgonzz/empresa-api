<?php

namespace Tests\Feature\VentaEnDolaresConfig;

use App\Http\Controllers\CommonLaravel\AuthController;
use App\Http\Controllers\Helpers\UserHelper;
use App\Models\User;

/**
 * Misión venta-en-dolares (14/12/2026) — CA1 y CA2: la columna `users.vende_en_dolares`, cómo la lee
 * `UserHelper::hasExtencion('ventas_en_dolares')` y cómo la guarda `PUT api/user/{id}`.
 *
 * Lo que se protege:
 *   - El flag del dueño manda sobre la extensión (1 sin extensión = true; 0 con extensión = false) y
 *     NULL («todavía no migrado») se lee como la extensión de siempre. Un empleado lee el del dueño.
 *   - El usuario que recibe la SPA trae `vende_en_dolares` (en el dueño y en `owner` del empleado).
 *   - Sólo el dueño lo guarda; un empleado, un PUT sin la clave o con null no lo cambian.
 *   - Apagarlo NO borra ninguna fila de article_price_type_monedas.
 *
 * @group venta-en-dolares-config
 */
class Flag_y_configuracion_Test extends VentaEnDolaresBase
{
    /**
     * CA1: la matriz de lectura: 1 sin extensión, 0 con extensión, NULL con extensión, NULL sin.
     *
     * @test
     */
    public function el_flag_manda_sobre_la_extension_y_null_lee_la_extension()
    {
        $prendido_sin_extension = $this->dueno_nuevo('prendido');
        $apagado_con_extension  = $this->con_ventas_en_dolares($this->dueno_nuevo('apagado'));
        $null_con_extension     = $this->con_ventas_en_dolares($this->dueno_nuevo('null-con'));
        $null_sin_extension     = $this->dueno_nuevo('null-sin');

        $prendido_sin_extension = $this->fijar_flag($prendido_sin_extension->id, 1);
        $apagado_con_extension  = $this->fijar_flag($apagado_con_extension->id, 0);

        $this->assertTrue(UserHelper::hasExtencion('ventas_en_dolares', $prendido_sin_extension), 'Flag 1 sin la extensión tiene que dar true.');
        $this->assertFalse(UserHelper::hasExtencion('ventas_en_dolares', $apagado_con_extension), 'Flag 0 con la extensión tiene que dar false: manda lo que eligió el dueño.');
        $this->assertTrue(UserHelper::hasExtencion('ventas_en_dolares', $null_con_extension), 'NULL con la extensión se lee como la extensión (todavía no migrado).');
        $this->assertFalse(UserHelper::hasExtencion('ventas_en_dolares', $null_sin_extension), 'NULL sin la extensión da false.');

        // El intercept es sólo de este slug: los demás siguen leyendo la fila de la extensión.
        $this->assertFalse(UserHelper::hasExtencion('costo_en_dolares', $prendido_sin_extension), 'El flag no puede prender otras extensiones.');
    }

    /**
     * CA1: un empleado lee el flag del dueño (aunque se le pase el empleado y no el dueño).
     *
     * @test
     */
    public function el_empleado_lee_el_flag_del_dueno()
    {
        $dueno    = $this->fijar_flag($this->dueno_nuevo('con-empleado')->id, 1);
        $empleado = $this->empleado_de($dueno);

        $this->assertTrue(UserHelper::hasExtencion('ventas_en_dolares', User::find($empleado->id)), 'El empleado de un dueño que vende en dólares lo tiene que ver prendido.');

        $this->fijar_flag($dueno->id, 0);

        $this->assertFalse(UserHelper::hasExtencion('ventas_en_dolares', User::find($empleado->id)), 'Apagado por el dueño, también para su empleado.');
    }

    /**
     * CA1: lo que recibe la SPA al arrancar: `vende_en_dolares` en el dueño y adentro de `owner` en el
     * empleado (set_employee_props), con 0/1/null.
     *
     * @test
     */
    public function el_usuario_viaja_con_el_flag()
    {
        $dueno = $this->fijar_flag($this->dueno_nuevo('viaja')->id, 1);

        $this->actingAs($dueno, 'web');

        $respuesta = $this->getJson('api/user');
        $respuesta->assertStatus(200);

        $this->assertSame(1, $respuesta->json('user.vende_en_dolares'), 'GET api/user del dueño tiene que traer vende_en_dolares.');

        $empleado = $this->empleado_de($dueno);

        $con_props = (new AuthController())->set_employee_props(User::find($empleado->id))->toArray();

        $this->assertSame(1, $con_props['owner']['vende_en_dolares'], 'El empleado recibe el flag del dueño adentro de `owner`.');

        // NULL (cuenta todavía no migrada) llega como null o sin la clave: para la SPA es lo mismo, lo lee como la extensión.
        $this->fijar_flag($dueno->id, null);

        $con_props = (new AuthController())->set_employee_props(User::find($empleado->id))->toArray();

        $this->assertNull(isset($con_props['owner']['vende_en_dolares']) ? $con_props['owner']['vende_en_dolares'] : null);
    }

    /**
     * CA2: el dueño prende y apaga desde Configuración (PUT del modelo entero) y la respuesta lo trae.
     *
     * @test
     */
    public function el_dueno_prende_y_apaga_desde_la_configuracion()
    {
        $dueno = $this->dueno_nuevo('configura');
        $this->actingAs($dueno, 'web');

        $this->exigir_columna();

        foreach ([1, 0, 1] as $valor) {

            $respuesta = $this->putJson('api/user/' . $dueno->id, $this->payload_de_usuario($dueno, ['vende_en_dolares' => $valor]));

            $respuesta->assertStatus(200);

            $this->assertSame($valor, $this->flag_de($dueno->id), 'El PUT del dueño con vende_en_dolares = ' . $valor . ' tiene que persistirlo.');
            $this->assertSame($valor, $respuesta->json('model.vende_en_dolares'), 'La respuesta trae el usuario con la configuración nueva.');
        }
    }

    /**
     * CA2: un empleado administrador que postea el modelo entero con `vende_en_dolares: 0` no le
     * cambia nada al dueño ni escribe en su propia fila; un PUT sin la clave o con null tampoco.
     *
     * @test
     */
    public function un_empleado_o_un_put_sin_la_clave_no_lo_cambia()
    {
        $dueno = $this->fijar_flag($this->dueno_nuevo('guardas')->id, 1);

        // Empleado administrador: ModelForm postea el modelo entero, con la columna propia de su fila.
        $empleado = $this->empleado_de($dueno);
        $this->actingAs($empleado, 'web');

        foreach ([0, 1] as $valor) {

            $this->putJson('api/user/' . $empleado->id, $this->payload_de_usuario($empleado, ['vende_en_dolares' => $valor]))->assertStatus(200);

            $this->assertSame(1, $this->flag_de($dueno->id), 'Un empleado no puede cambiarle al dueño si vende en dólares (probó ' . $valor . ').');
            $this->assertNull($this->flag_de($empleado->id), 'Tampoco se escribe en la fila del empleado, que nadie lee.');
        }

        // El dueño: sin la clave (request viejo) y con null no le borran la elección.
        $this->actingAs(User::find($dueno->id), 'web');

        $sin_la_clave = $this->payload_de_usuario($dueno);
        unset($sin_la_clave['vende_en_dolares']);

        $this->putJson('api/user/' . $dueno->id, $sin_la_clave)->assertStatus(200);
        $this->assertSame(1, $this->flag_de($dueno->id), 'Un PUT sin la clave no puede apagar la opción.');

        $this->putJson('api/user/' . $dueno->id, $this->payload_de_usuario($dueno, ['vende_en_dolares' => null]))->assertStatus(200);
        $this->assertSame(1, $this->flag_de($dueno->id), 'Un PUT con null no puede apagar la opción.');
    }

    /**
     * CA2: apagar 1→0 es sólo cambiar el flag: ninguna fila de article_price_type_monedas se borra
     * (cuenta antes = después) y los precios en pesos no se mueven.
     *
     * @test
     */
    public function apagar_no_borra_filas_por_moneda()
    {
        $this->armar_cuenta('simple');
        $this->prender_por_api();

        $filas_antes = $this->cantidad_de_filas_por_moneda($this->articulo->id);
        $foto_antes  = $this->foto_de_precios();

        $this->assertGreaterThan(0, $filas_antes, 'Prender tiene que haber sembrado las filas por moneda (D4).');

        $this->actingAs(User::find($this->dueno->id), 'web');

        $this->putJson('api/user/' . $this->dueno->id, $this->payload_de_usuario($this->dueno, ['vende_en_dolares' => 0]))->assertStatus(200);

        $this->assertSame(0, $this->flag_de($this->dueno->id));
        $this->assertSame($filas_antes, $this->cantidad_de_filas_por_moneda($this->articulo->id), 'Apagar no puede borrar filas por moneda: al volver a prender se recuperan.');
        $this->assertMismaFoto($foto_antes, $this->foto_de_precios(), 'Apagar:');
    }
}
