<?php

namespace Tests\Feature\Compras;

use App\Http\Controllers\Helpers\UserProfileChangeDescriptionHelper;
use App\Models\CurrentAcount;
use App\Models\ProviderOrder;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Misión `total-facturas-por-defecto` (CA1 a CA6): la preferencia del negocio
 * `users.provider_order_total_from_afip_tickets_default`, que decide con qué valor arranca
 * «Total de las facturas» en una compra nueva.
 *
 * Qué fija:
 *   - CA1: apagada en todo usuario existente y nuevo.
 *   - CA2: la cambia sólo el dueño; un empleado que guarda su formulario no se la apaga, y un request
 *     sin la clave no la toca.
 *   - CA3: el cambio queda en el registro de cambios del perfil.
 *   - CA4: el empleado recibe el valor del dueño en `GET api/user` (`user.owner`).
 *   - CA5: en el alta, un 0/1 explícito le gana a la preferencia.
 *   - CA6: el alta SIN la clave (asistente de WhatsApp y MCP) NO aplica la preferencia, porque esa
 *     compra se arma con artículos y sin facturas y quedaría en total $0 y deuda $0.
 *
 * Los casos de CA5 y CA6 son guardas: prenden la preferencia por el endpoint real (`PUT api/user`),
 * así que pasan antes y después de implementar, y se ponen en rojo si alguien hace que el servidor
 * pise lo que manda el request.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 * @group compras
 */
class Total_De_Facturas_Por_Defecto_Test extends ComprasTestCase
{
    /** Columna de la preferencia en `users`. */
    const COLUMNA = 'provider_order_total_from_afip_tickets_default';

    /** Bandera de cada compra en `provider_orders`. */
    const BANDERA = 'total_from_provider_order_afip_tickets';

    /** Etiqueta con la que tiene que quedar en el registro de cambios. */
    const ETIQUETA = 'Compras nuevas con "Total de las facturas" activado';

    /** Tolerancia de las comparaciones de plata (las columnas son decimal(x,2)). */
    const DELTA = 0.01;

    /** @var array<int,int> Compras creadas por el test, para la limpieza. */
    protected $compras_creadas = [];

    /** @var array<int,int> Usuarios creados por el test (empleados), para la limpieza. */
    protected $usuarios_creados = [];

    /**
     * Borra las compras (con sus movimientos de cuenta corriente) y los usuarios que creó el test, y
     * deja la preferencia del dueño apagada.
     *
     * El `hasColumn` es sólo para la limpieza: antes de la migración no hay nada que apagar, y sin
     * ese guard el tearDown taparía el resultado real de cada test.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        foreach ($this->compras_creadas as $compra_id) {
            CurrentAcount::where('provider_order_id', $compra_id)->delete();
            ProviderOrder::where('id', $compra_id)->delete();
        }

        $this->compras_creadas = [];

        User::whereIn('id', $this->usuarios_creados)->delete();

        $this->usuarios_creados = [];

        if (Schema::hasColumn('users', self::COLUMNA)) {
            DB::table('users')->where('id', $this->dueno()->id)->update([self::COLUMNA => 0]);
        }

        parent::tearDown();
    }

    /**
     * El dueño del fixture, releído de la base.
     *
     * @return \App\Models\User
     */
    protected function dueno()
    {
        return User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
    }

    /**
     * Lee la preferencia por query, sin pasar por el cast del modelo (si la columna no existe, el
     * test falla acá con "columna inexistente").
     *
     * @param  int  $user_id
     * @return int
     */
    protected function valor_de_la_preferencia($user_id)
    {
        return (int) DB::table('users')->where('id', $user_id)->value(self::COLUMNA);
    }

    /**
     * Payload que postea el formulario de configuración: el modelo entero más los cambios. La clave
     * de la preferencia sólo viaja si está en $cambios.
     *
     * @param  \App\Models\User     $user
     * @param  array<string,mixed>  $cambios
     * @return array<string,mixed>
     */
    protected function payload_formulario($user, $cambios = [])
    {
        $payload = User::find($user->id)->toArray();

        unset($payload[self::COLUMNA]);

        return array_merge($payload, $cambios);
    }

    /**
     * El dueño guarda su formulario con la preferencia en $valor, por el endpoint real.
     *
     * @param  int  $valor 0 o 1.
     * @return void
     */
    protected function el_dueno_guarda_la_preferencia($valor)
    {
        $dueno = $this->dueno();

        $this->actingAs($dueno, 'web');

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno, [
            self::COLUMNA => $valor,
        ]))->assertStatus(200);
    }

    /**
     * Crea un empleado administrador del comercio del fixture y lo deja logueado.
     *
     * @return \App\Models\User
     */
    protected function empleado_logueado()
    {
        $empleado = User::create([
            'name'         => 'zz Empleado del total de facturas',
            'email'        => 'zz-empleado-total-facturas@example.test',
            'password'     => bcrypt('secreto-de-prueba'),
            'owner_id'     => $this->dueno()->id,
            'admin_access' => 1,
        ]);

        $this->usuarios_creados[] = $empleado->id;

        // El guard sanctum y la sesión conservan al dueño del request anterior: sin esto, el
        // "empleado" seguiría actuando como dueño.
        $this->app['auth']->forgetGuards();
        $this->app['session']->flush();

        $this->actingAs($empleado, 'web');

        return $empleado;
    }

    /**
     * Alta de compra por el endpoint real: proveedor sin bonificaciones, modo manual sin facturas,
     * sin tocar precios ni stock, un artículo de 1000 (el escenario de Total_Con_Iva_Sin_La_Clave).
     *
     * @param  int|null  $bandera Valor de «Total de las facturas»; null = la clave no viaja.
     * @return \App\Models\ProviderOrder
     */
    protected function crear_compra($bandera)
    {
        $payload = $this->payload_compra([
            'provider_id'             => $this->proveedor(TestingFerreteriaSeeder::PROVIDER_OTRO)->id,
            'modo_facturacion'        => 'manual',
            'update_prices'           => 0,
            'update_stock'            => 0,
            'generate_current_acount' => 0,
            'articles'                => [
                $this->item('Marco para cama', 1000, 1),
            ],
        ]);

        if (is_null($bandera)) {
            unset($payload[self::BANDERA]);
        } else {
            $payload[self::BANDERA] = $bandera;
        }

        $response = $this->postJson('api/provider-order', $payload);

        $response->assertStatus(201);

        $compra_id = $response->json('model.id');

        $this->compras_creadas[] = $compra_id;

        return ProviderOrder::find($compra_id);
    }

    /**
     * CA1 — después de migrar, nadie tiene la preferencia prendida, y un usuario nuevo nace en 0.
     *
     * @test
     */
    public function test_apagada_por_defecto()
    {
        $prendidos = DB::table('users')->where(self::COLUMNA, '!=', 0)->count();

        $this->assertSame(0, $prendidos, 'Después de migrar, ningún usuario puede tener la preferencia prendida.');

        $nuevo = User::create([
            'name'     => 'zz Usuario nuevo del total de facturas',
            'email'    => 'zz-nuevo-total-facturas@example.test',
            'password' => bcrypt('secreto-de-prueba'),
        ]);

        $this->usuarios_creados[] = $nuevo->id;

        $this->assertSame(0, $this->valor_de_la_preferencia($nuevo->id), 'Un usuario nuevo nace con la preferencia apagada.');
    }

    /**
     * CA2 — el dueño la prende y la apaga desde el formulario (PUT api/user/{id}).
     *
     * @test
     */
    public function test_el_dueno_la_prende_y_la_apaga()
    {
        $this->el_dueno_guarda_la_preferencia(1);

        $this->assertSame(1, $this->valor_de_la_preferencia($this->dueno()->id), 'El dueño la prende.');

        $this->el_dueno_guarda_la_preferencia(0);

        $this->assertSame(0, $this->valor_de_la_preferencia($this->dueno()->id), 'El dueño la apaga.');
    }

    /**
     * CA2 — un empleado que guarda SU formulario (con la clave en 0, porque su columna propia vale
     * 0) no le apaga la preferencia al dueño.
     *
     * @test
     */
    public function test_el_empleado_no_la_apaga()
    {
        $dueno = $this->dueno();

        $this->el_dueno_guarda_la_preferencia(1);

        $this->assertSame(1, $this->valor_de_la_preferencia($dueno->id), 'Punto de partida: prendida.');

        $empleado = $this->empleado_logueado();

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario($empleado, [
            self::COLUMNA => 0,
        ]))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_preferencia($dueno->id), 'La preferencia del dueño sigue prendida.');
        $this->assertSame(0, $this->valor_de_la_preferencia($empleado->id), 'La fila del empleado no se toca.');
    }

    /**
     * CA2 — un PUT del dueño sin la clave (SPA vieja u otro formulario) no la cambia.
     *
     * @test
     */
    public function test_sin_la_clave_no_cambia()
    {
        $dueno = $this->dueno();

        $this->el_dueno_guarda_la_preferencia(1);

        $this->assertSame(1, $this->valor_de_la_preferencia($dueno->id), 'Punto de partida: prendida.');

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_preferencia($dueno->id), 'Sin la clave en el request queda como estaba.');
    }

    /**
     * CA3 — el cambio queda descripto en el registro de cambios del perfil, como no/sí.
     *
     * @test
     */
    public function test_queda_en_el_registro_de_cambios()
    {
        $dueno = $this->dueno();

        $dueno->{self::COLUMNA} = 0;

        $antes = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($dueno);

        $dueno->{self::COLUMNA} = 1;

        $despues = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($dueno);

        $lineas = UserProfileChangeDescriptionHelper::build_change_descriptions($antes, $despues, null, null);

        $encontrada = null;

        foreach ($lineas as $linea) {
            if (strpos($linea, self::ETIQUETA) !== false) {
                $encontrada = $linea;
            }
        }

        $this->assertNotNull($encontrada, 'El cambio de la preferencia tiene que figurar en el registro de cambios. Líneas: '.json_encode($lineas));
        $this->assertStringContainsString('de no a sí', $encontrada, 'Es un campo booleano: se muestra como no/sí.');
    }

    /**
     * CA4 — el empleado recibe el valor del dueño en `GET api/user` (la SPA lo lee de `user.owner`).
     *
     * @test
     */
    public function test_el_empleado_recibe_el_valor_del_dueno()
    {
        $this->el_dueno_guarda_la_preferencia(1);

        $this->empleado_logueado();

        $response = $this->getJson('api/user');

        $response->assertStatus(200);

        $this->assertSame(
            true,
            $response->json('user.owner.'.self::COLUMNA),
            'user.owner.'.self::COLUMNA.' tiene que viajar en true para el empleado.'
        );
    }

    /**
     * [preferencia del dueño, bandera que manda el request, total esperado]
     *
     * El total es la otra punta de la bandera: con ella prendida y sin facturas da 0; apagada, el
     * artículo de 1000 (modo manual: sin facturas no se le suma IVA).
     *
     * @return array<string,array<int,int>>
     */
    public function valores_explicitos()
    {
        return [
            'preferencia prendida, el request manda 0' => [1, 0, 1000],
            'preferencia apagada, el request manda 1'  => [0, 1, 0],
        ];
    }

    /**
     * CA5 — un 0/1 explícito en el alta le gana a la preferencia.
     *
     * @dataProvider valores_explicitos
     * @test
     *
     * @param  int  $preferencia
     * @param  int  $enviado
     * @param  int  $total_esperado
     */
    public function test_un_valor_explicito_se_respeta($preferencia, $enviado, $total_esperado)
    {
        $this->el_dueno_guarda_la_preferencia($preferencia);

        $compra = $this->crear_compra($enviado);

        $this->assertSame($enviado, (int) $compra->{self::BANDERA}, 'La compra nace con lo que mandó el request.');

        $this->assertEqualsWithDelta($total_esperado, (float) $compra->total, self::DELTA, 'Total de la compra.');
    }

    /**
     * CA6 — el alta SIN la clave (acción de pantalla del asistente y del MCP) no aplica la
     * preferencia: la compra se arma con artículos y no puede quedar en $0.
     *
     * @test
     */
    public function test_el_alta_sin_la_clave_no_aplica_la_preferencia()
    {
        $this->el_dueno_guarda_la_preferencia(1);

        $compra = $this->crear_compra(null);

        $this->assertFalse((bool) $compra->{self::BANDERA}, 'Sin la clave la bandera queda apagada (0 o null).');

        $this->assertEqualsWithDelta(1000, (float) $compra->total, self::DELTA, 'El total sale de los artículos.');
    }

    /**
     * CA6 — prender la preferencia no cambia ninguna compra ya guardada.
     *
     * @test
     */
    public function test_las_compras_existentes_no_cambian()
    {
        $compra = $this->crear_compra(0);

        $con_bandera = ProviderOrder::where(self::BANDERA, 1)->count();

        $this->el_dueno_guarda_la_preferencia(1);

        $this->assertSame($con_bandera, ProviderOrder::where(self::BANDERA, 1)->count(), 'Ninguna compra se prende sola.');

        $this->assertSame(0, (int) $compra->fresh()->{self::BANDERA}, 'La compra ya guardada sigue como estaba.');
    }
}
