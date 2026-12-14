<?php

namespace Tests\Feature\VentaEnDolaresConfig;

use App\Http\Controllers\Helpers\DemoSetupHelper;
use App\Http\Controllers\Helpers\PruebaHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;

/**
 * Misión venta-en-dolares + alta-cliente-sin-prueba (develop 9396150c0): el setup de PRUEBA.
 *
 * Si el alta de la landing responde `ventas_en_dolares: true`, el setup de prueba agrega la extensión
 * `ventas_en_dolares` (decisión de develop, no se toca). Como `users.vende_en_dolares` manda sobre la
 * extensión y `create_demo_user()` lo dejaba fijo en 0, esa prueba quedaba con la extensión pero «sin
 * vender en dólares». Tiene que quedar como cuenta legada (flag en 1 y extensión): vende en dólares.
 * Con la respuesta en false, o sin ella, queda en pesos (0, sin extensión). La demo de un lead, siempre 0.
 *
 * `run()` empieza con `migrate:fresh`: se ejercitan por reflexión los mismos pasos (crear el dueño, armar la
 * lista de extensiones y sincronizarlas), como `5_Altas_Test`.
 *
 * @group venta-en-dolares-config
 */
class Prueba_con_ventas_en_dolares_Test extends VentaEnDolaresBase
{
    protected function setUp(): void
    {
        parent::setUp();

        // El setup de prueba se reconoce por el objeto `prueba` del payload o por FOR_USER=prueba.
        config(['app.FOR_USER' => 'prueba']);
        PruebaHelper::olvidar_cache();
    }

    protected function tearDown(): void
    {
        PruebaHelper::olvidar_cache();
        parent::tearDown();
    }

    /**
     * Crea el dueño de un setup con esos datos y le sincroniza las extensiones que arma el setup.
     *
     * @param  array  $data  Payload del demo setup.
     * @return \App\Models\User  El dueño releído.
     */
    protected function crear_dueno_del_setup(array $data)
    {
        config(['app.USER_ID' => (int) DB::table('users')->max('id') + 1000]);

        $crear = new ReflectionMethod(DemoSetupHelper::class, 'create_demo_user');
        $crear->setAccessible(true);
        $base = new ReflectionMethod(DemoSetupHelper::class, 'base_extencions');
        $base->setAccessible(true);
        $reglas = new ReflectionMethod(DemoSetupHelper::class, 'apply_flag_rules');
        $reglas->setAccessible(true);

        $user = $crear->invoke(null, $data);

        $extensiones = $base->invoke(null);
        $seeders = [];
        $reglas->invokeArgs(null, [$data, &$extensiones, &$seeders]);

        $user->extencions()->sync(ExtencionEmpresa::whereIn('slug', $extensiones)->pluck('id'));

        return User::find($user->id);
    }

    /**
     * La prueba que dijo «vendo en dólares» queda vendiendo en dólares, con la extensión (cuenta legada).
     *
     * @test
     */
    public function la_prueba_que_dijo_vendo_en_dolares_queda_vendiendo_en_dolares()
    {
        $user = $this->crear_dueno_del_setup(['prueba' => ['dias' => 7], 'ventas_en_dolares' => true]);

        $this->assertSame(1, $this->flag_de($user->id), 'users.vende_en_dolares tiene que quedar en 1.');
        $this->assertTrue(UserHelper::vende_en_dolares($user), 'vende_en_dolares() tiene que ser true.');
        $this->assertTrue(UserHelper::hasExtencion('ventas_en_dolares', $user), 'La extensión sigue puesta (decisión de develop).');
    }

    /**
     * La prueba que dijo que no (o que no contestó) queda en pesos y sin la extensión.
     *
     * @test
     */
    public function la_prueba_que_no_dijo_vendo_en_dolares_queda_en_pesos()
    {
        foreach ([['ventas_en_dolares' => false], []] as $respuesta) {

            $user = $this->crear_dueno_del_setup(array_merge(['prueba' => ['dias' => 7]], $respuesta));

            $this->assertSame(0, $this->flag_de($user->id));
            $this->assertFalse(UserHelper::vende_en_dolares($user));
            $this->assertFalse(UserHelper::hasExtencion('ventas_en_dolares', $user));
        }
    }

    /**
     * La demo de un lead (sin `prueba`, FOR_USER=demo) nunca vende en dólares, aunque el payload lo traiga.
     *
     * @test
     */
    public function la_demo_de_un_lead_queda_en_pesos_aunque_el_payload_diga_dolares()
    {
        config(['app.FOR_USER' => 'demo']);
        PruebaHelper::olvidar_cache();

        $user = $this->crear_dueno_del_setup(['ventas_en_dolares' => true]);

        $this->assertSame(0, $this->flag_de($user->id));
        $this->assertFalse(UserHelper::vende_en_dolares($user));
        $this->assertFalse(UserHelper::hasExtencion('ventas_en_dolares', $user));
    }
}
