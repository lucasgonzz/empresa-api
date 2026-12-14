<?php

namespace Tests\Feature\VentaEnDolaresConfig;

use App\Http\Controllers\Helpers\DemoSetupHelper;
use App\Http\Controllers\Helpers\UserSetupHelper;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;

/**
 * Misión venta-en-dolares (14/12/2026) — CA8: un negocio NUEVO nace apagado (vende sólo en pesos) y
 * sin la extensión `ventas_en_dolares`; sólo si el formulario de implementación del admin tilda
 * «ventas en dólares» nace con la opción prendida (D6). La demo nace apagada.
 *
 * `run()` de los setups empieza con un `migrate:fresh` (no se puede correr en la suite), así que se
 * prueban los pasos por reflexión, con un dueño propio, igual que
 * `ListasSiempre\Setup_crea_precio_final_Test`.
 *
 * @group venta-en-dolares-config
 */
class Altas_Test extends VentaEnDolaresBase
{
    /**
     * Llama a un método estático privado de un helper de setup.
     *
     * @param  string  $clase
     * @param  string  $metodo
     * @param  array   $argumentos  (por referencia donde el método lo pide)
     * @return mixed
     */
    protected function invocar_privado($clase, $metodo, array $argumentos)
    {
        $reflection = new ReflectionMethod($clase, $metodo);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs(null, $argumentos);
    }

    /**
     * Un id de usuario libre (el alta de un cliente real crea el dueño con el id que manda el admin).
     *
     * @return int
     */
    protected function id_libre()
    {
        return (int) DB::table('users')->max('id') + 1000;
    }

    /**
     * Crea el dueño por `UserSetupHelper::create_user()` con los datos dados y lo devuelve releído.
     *
     * @param  array  $data
     * @return \App\Models\User
     */
    protected function crear_dueno_por_setup(array $data)
    {
        $data = array_merge([
            'user_id'      => $this->id_libre(),
            'company_name' => 'zz Comercio setup venta-en-dolares',
            'user_name'    => 'zz Dueño setup',
            'email'        => 'zz-setup-vd-' . uniqid() . '@test.local',
        ], $data);

        $creado = $this->invocar_privado(UserSetupHelper::class, 'create_user', [$data]);

        return User::find($creado->id);
    }

    /**
     * Las extensiones que el setup asigna para los datos dados.
     *
     * @param  string  $clase
     * @param  array   $data
     * @return string[]
     */
    protected function extensiones_del_setup($clase, array $data)
    {
        $extencions = [];
        $seeders    = [];

        $this->invocar_privado($clase, 'apply_flag_rules', [$data, &$extencions, &$seeders]);

        return $extencions;
    }

    /**
     * CA8: el alta de un cliente sin la casilla «ventas en dólares» deja `vende_en_dolares = 0`
     * (explícito: NULL significaría «todavía no migrado» y se leería como la extensión) y no asigna la
     * extensión.
     *
     * @test
     */
    public function setup_nace_apagado_y_sin_extension()
    {
        $dueno = $this->crear_dueno_por_setup([]);

        $this->assertSame(0, $this->flag_de($dueno->id), 'Un negocio nuevo vende sólo en pesos: vende_en_dolares = 0, no NULL.');

        $this->assertNotContains(
            'ventas_en_dolares',
            $this->extensiones_del_setup(UserSetupHelper::class, ['costos_en_dolares' => 1]),
            'El setup ya no asigna la extensión: la configuración es el flag.'
        );
    }

    /**
     * CA8: con la casilla «ventas en dólares» tildada en el formulario del admin, el negocio nace con
     * la opción prendida (1) y tampoco recibe la extensión.
     *
     * @test
     */
    public function setup_con_la_casilla_nace_prendido()
    {
        $dueno = $this->crear_dueno_por_setup(['ventas_en_dolares' => 1]);

        $this->assertSame(1, $this->flag_de($dueno->id), 'La casilla «ventas en dólares» del formulario prende la opción.');

        $this->assertNotContains(
            'ventas_en_dolares',
            $this->extensiones_del_setup(UserSetupHelper::class, ['ventas_en_dolares' => 1]),
            'Aunque la casilla esté tildada, el setup no asigna la extensión (es el motor legado).'
        );
    }

    /**
     * CA8: la demo nace apagada (0 explícito) y sin la extensión, tenga o no la casilla.
     *
     * @test
     */
    public function demo_nace_apagado()
    {
        config(['app.USER_ID' => $this->id_libre()]);

        $creado = $this->invocar_privado(DemoSetupHelper::class, 'create_demo_user', [[
            'name'         => 'zz Demo venta-en-dolares',
            'company_name' => 'zz Demo setup venta-en-dolares',
            'email'        => 'zz-demo-vd-' . uniqid() . '@test.local',
        ]]);

        $this->assertSame(0, $this->flag_de($creado->id), 'La demo nace apagada: vende_en_dolares = 0.');

        $this->assertNotContains(
            'ventas_en_dolares',
            $this->extensiones_del_setup(DemoSetupHelper::class, ['ventas_en_dolares' => 1]),
            'La demo no asigna la extensión.'
        );
    }
}
