<?php

namespace Tests\Feature\PuntoFiscalPorMedioDePago;

use App\Models\Address;
use App\Models\BusinessUnit;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 5 — ticket #221 (misión soporte-t221-m63): un punto fiscal POR SUCURSAL en cada medio de pago.
 *
 * Contrato: `current_acount_payment_methods.branch_afip_information_ids` es un JSON nullable con un mapa
 * `{ "<id de sucursal>": <id de afip_information> }`. Sin valor (o al borrar todo) es null.
 *
 *  - Payload sin la clave: las asignaciones guardadas se conservan.
 *  - El modelo legado `afip_information_id` (punto global del medio) sigue persistiendo igual.
 *  - Store y update son atómicos: un mapeo inválido da 422 y no se guarda NADA (ni nombre, ni tipo, ni el punto global).
 *  - Sucursal y punto tienen que ser del dueño; un punto con sucursal propia (`address_id`) sólo sirve para esa
 *    sucursal; un punto global (`address_id` null) sirve para cualquiera; si sucursal y punto tienen unidad de
 *    negocio distinta es inválido.
 *  - Lo ya guardado que no se edita (punto o sucursal borrados después) no bloquea guardar el resto.
 *  - Escribir el mapeo exige dueño o administrador (`MostradorHelper::puede_ver`, la regla vigente de la
 *    configuración); un empleado sin acceso de administrador sigue pudiendo editar el medio sin tocar el mapeo.
 *
 * Antes de implementar fallan por la columna inexistente o porque la API todavía ignora/permite la clave.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 * @group sales
 * @group punto_fiscal_por_medio_de_pago
 */
class Puntos_por_sucursal_del_medio_Test extends PuntoFiscalPorMedioDePagoTestCase
{
    /** Sucursales del comercio. */
    protected $sucursal_a = null;
    protected $sucursal_b = null;

    /** Punto global (sin sucursal), punto de la sucursal A y punto de la sucursal B. */
    protected $punto_global = null;
    protected $punto_de_a   = null;
    protected $punto_de_b   = null;

    /**
     * Crea dos sucursales y tres puntos de venta del comercio antes de cada test.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $dueno_id = $this->comercio()->id;

        $this->sucursal_a = Address::create(['street' => 'zz Sucursal A', 'user_id' => $dueno_id]);
        $this->sucursal_b = Address::create(['street' => 'zz Sucursal B', 'user_id' => $dueno_id]);

        $this->punto_global = $this->crear_punto_de_venta($dueno_id, 10);
        $this->punto_de_a   = $this->crear_punto_de_venta($dueno_id, 11);
        $this->punto_de_b   = $this->crear_punto_de_venta($dueno_id, 12);

        DB::table('afip_information')->where('id', $this->punto_de_a->id)->update(['address_id' => $this->sucursal_a->id]);
        DB::table('afip_information')->where('id', $this->punto_de_b->id)->update(['address_id' => $this->sucursal_b->id]);
    }

    /**
     * Mapeo guardado de un medio, leído por query y decodificado (null si no hay).
     *
     * @param  int  $metodo_id
     * @return array|null  [id de sucursal => id de punto] con enteros.
     */
    protected function mapeo_del_medio($metodo_id)
    {
        $crudo = DB::table('current_acount_payment_methods')->where('id', $metodo_id)->value('branch_afip_information_ids');

        if (is_null($crudo)) {
            return null;
        }

        $mapeo = [];

        foreach (json_decode($crudo, true) as $sucursal_id => $punto_id) {
            $mapeo[(int) $sucursal_id] = (int) $punto_id;
        }

        return $mapeo;
    }

    /**
     * Escribe el mapeo directo en la base (fixture de los tests de "ya guardado").
     *
     * @param  int         $metodo_id
     * @param  array|null  $mapeo
     * @return void
     */
    protected function guardar_mapeo($metodo_id, $mapeo)
    {
        DB::table('current_acount_payment_methods')
            ->where('id', $metodo_id)
            ->update(['branch_afip_information_ids' => is_null($mapeo) ? null : json_encode($mapeo)]);
    }

    /**
     * Cuerpo base de un PUT del medio con el nombre y el tipo actuales, más los extras.
     *
     * @param  \App\Models\CurrentAcountPaymentMethod  $medio
     * @param  array                                    $extras
     * @return array
     */
    protected function cuerpo($medio, array $extras = [])
    {
        return array_merge([
            'name'                       => $medio->name,
            'c_a_payment_method_type_id' => $medio->c_a_payment_method_type_id,
        ], $extras);
    }

    /**
     * Mapeo válido: punto de cada sucursal y un punto global para la otra.
     *
     * @test
     */
    public function test_guarda_un_mapeo_valido_y_lo_devuelve()
    {
        $medio = CurrentAcountPaymentMethod::find(self::METODO_CREDITO);

        $respuesta = $this->putJson('api/current-acount-payment-method/'.$medio->id, $this->cuerpo($medio, [
            'branch_afip_information_ids' => [
                $this->sucursal_a->id => $this->punto_de_a->id,
                $this->sucursal_b->id => $this->punto_global->id,
            ],
        ]))->assertStatus(200);

        $this->assertSame(
            [$this->sucursal_a->id => $this->punto_de_a->id, $this->sucursal_b->id => $this->punto_global->id],
            $this->mapeo_del_medio($medio->id)
        );

        $devuelto = $respuesta->json('model.branch_afip_information_ids');

        $this->assertSame($this->punto_de_a->id, (int) $devuelto[(string) $this->sucursal_a->id], 'La respuesta del update trae el mapeo.');
    }

    /**
     * El index muestra el mapeo, y null en las filas que nunca lo tuvieron.
     *
     * @test
     */
    public function test_el_index_muestra_el_mapeo_y_null_en_las_filas_sin_valor()
    {
        $this->guardar_mapeo(self::METODO_CREDITO, [$this->sucursal_a->id => $this->punto_de_a->id]);
        $this->guardar_mapeo(self::METODO_TRANSFERENCIA, null);

        $modelos = collect($this->getJson('api/current-acount-payment-method')->assertStatus(200)->json('models'))->keyBy('id');

        $this->assertSame(
            $this->punto_de_a->id,
            (int) $modelos[self::METODO_CREDITO]['branch_afip_information_ids'][(string) $this->sucursal_a->id]
        );
        $this->assertArrayHasKey('branch_afip_information_ids', $modelos[self::METODO_TRANSFERENCIA]);
        $this->assertNull($modelos[self::METODO_TRANSFERENCIA]['branch_afip_information_ids']);
    }

    /**
     * Sin la clave en el payload (SPA vieja) las asignaciones se conservan.
     *
     * @test
     */
    public function test_el_payload_sin_la_clave_conserva_las_asignaciones()
    {
        $medio = CurrentAcountPaymentMethod::find(self::METODO_CREDITO);
        $this->guardar_mapeo($medio->id, [$this->sucursal_a->id => $this->punto_de_a->id]);

        $this->putJson('api/current-acount-payment-method/'.$medio->id, $this->cuerpo($medio, ['name' => 'zz Crédito renombrado']))
            ->assertStatus(200);

        $this->assertSame([$this->sucursal_a->id => $this->punto_de_a->id], $this->mapeo_del_medio($medio->id));
    }

    /**
     * null, objeto vacío y arreglo vacío borran todo y quedan en null.
     *
     * @test
     */
    public function test_null_o_vacio_borra_todos_los_mapeos()
    {
        $medio = CurrentAcountPaymentMethod::find(self::METODO_CREDITO);

        foreach ([null, [], new \stdClass()] as $vacio) {
            $this->guardar_mapeo($medio->id, [$this->sucursal_a->id => $this->punto_de_a->id]);

            $this->putJson('api/current-acount-payment-method/'.$medio->id, $this->cuerpo($medio, ['branch_afip_information_ids' => $vacio]))
                ->assertStatus(200);

            $this->assertNull($this->mapeo_del_medio($medio->id), 'Borrar todos deja null, no "{}" ni "[]".');
        }
    }

    /**
     * El modelo legado sigue persistiendo el punto global junto con el mapeo.
     *
     * @test
     */
    public function test_el_punto_global_legado_persiste_junto_al_mapeo()
    {
        $medio = CurrentAcountPaymentMethod::find(self::METODO_CREDITO);

        $this->putJson('api/current-acount-payment-method/'.$medio->id, $this->cuerpo($medio, [
            'afip_information_id'         => $this->punto_global->id,
            'branch_afip_information_ids' => [$this->sucursal_a->id => $this->punto_de_a->id],
        ]))->assertStatus(200);

        $this->assertSame($this->punto_global->id, $this->punto_del_medio($medio->id));
        $this->assertSame([$this->sucursal_a->id => $this->punto_de_a->id], $this->mapeo_del_medio($medio->id));
    }

    /**
     * El store acepta el mapeo y lo devuelve.
     *
     * @test
     */
    public function test_el_store_guarda_el_mapeo()
    {
        $tipo_id = CurrentAcountPaymentMethod::find(self::METODO_CREDITO)->c_a_payment_method_type_id;

        $respuesta = $this->postJson('api/current-acount-payment-method', [
            'name'                        => 'zz Medio nuevo con mapeo',
            'c_a_payment_method_type_id'  => $tipo_id,
            'branch_afip_information_ids' => [$this->sucursal_b->id => $this->punto_de_b->id],
        ])->assertStatus(201);

        $this->assertSame([$this->sucursal_b->id => $this->punto_de_b->id], $this->mapeo_del_medio($respuesta->json('model.id')));
        $this->assertSame($this->punto_de_b->id, (int) $respuesta->json('model.branch_afip_information_ids.'.$this->sucursal_b->id));
    }

    /**
     * Mapeos inválidos del update: 422 y NO se guarda nada (ni el nombre, ni el punto global, ni el mapeo previo).
     *
     * @test
     */
    public function test_un_mapeo_invalido_en_el_update_da_422_y_no_guarda_nada()
    {
        $medio      = CurrentAcountPaymentMethod::find(self::METODO_CREDITO);
        $otro_punto = $this->crear_punto_de_otro_dueno();
        $otro_user  = User::find($otro_punto->user_id);
        $ajena      = Address::create(['street' => 'zz Sucursal ajena', 'user_id' => $otro_user->id]);

        $invalidos = [
            'punto de otro dueño'        => [$this->sucursal_a->id => $otro_punto->id],
            'sucursal de otro dueño'     => [$ajena->id => $this->punto_global->id],
            'sucursal inexistente'       => [999999999 => $this->punto_global->id],
            'punto inexistente'          => [$this->sucursal_a->id => 999999999],
            'punto de otra sucursal'     => [$this->sucursal_a->id => $this->punto_de_b->id],
            'clave que no es un id'      => ['abc' => $this->punto_global->id],
            'valor que no es un id'      => [$this->sucursal_a->id => 'abc'],
        ];

        foreach ($invalidos as $caso => $mapeo) {
            $this->guardar_mapeo($medio->id, [$this->sucursal_b->id => $this->punto_de_b->id]);
            $this->asignar_punto_al_medio($medio->id, null);
            $nombre_antes = (string) DB::table('current_acount_payment_methods')->where('id', $medio->id)->value('name');

            $this->putJson('api/current-acount-payment-method/'.$medio->id, $this->cuerpo($medio, [
                'name'                        => 'zz No debe guardarse',
                'afip_information_id'         => $this->punto_global->id,
                'branch_afip_information_ids' => $mapeo,
            ]))->assertStatus(422);

            $this->assertSame($nombre_antes, (string) DB::table('current_acount_payment_methods')->where('id', $medio->id)->value('name'), $caso.': el nombre no cambia.');
            $this->assertNull($this->punto_del_medio($medio->id), $caso.': el punto global no cambia.');
            $this->assertSame([$this->sucursal_b->id => $this->punto_de_b->id], $this->mapeo_del_medio($medio->id), $caso.': el mapeo previo no cambia.');
        }
    }

    /**
     * Un mapeo inválido en el store no crea el medio.
     *
     * @test
     */
    public function test_un_mapeo_invalido_en_el_store_no_crea_el_medio()
    {
        $tipo_id = CurrentAcountPaymentMethod::find(self::METODO_CREDITO)->c_a_payment_method_type_id;
        $otro    = $this->crear_punto_de_otro_dueno();
        $antes   = DB::table('current_acount_payment_methods')->count();

        $this->postJson('api/current-acount-payment-method', [
            'name'                        => 'zz Medio que no se crea',
            'c_a_payment_method_type_id'  => $tipo_id,
            'branch_afip_information_ids' => [$this->sucursal_a->id => $otro->id],
        ])->assertStatus(422);

        $this->assertSame($antes, DB::table('current_acount_payment_methods')->count());
    }

    /**
     * Sucursal y punto de distinta unidad de negocio son incompatibles; de la misma unidad (o con un lado sin
     * unidad), compatibles. El punto global sigue siendo válido cuando no choca la unidad.
     *
     * @test
     */
    public function test_compatibilidad_de_unidad_de_negocio()
    {
        $medio  = CurrentAcountPaymentMethod::find(self::METODO_CREDITO);
        $dueno  = $this->comercio()->id;
        $unidad_1 = BusinessUnit::create(['user_id' => $dueno, 'name' => 'zz Unidad 1', 'color' => '#111111']);
        $unidad_2 = BusinessUnit::create(['user_id' => $dueno, 'name' => 'zz Unidad 2', 'color' => '#222222']);

        DB::table('addresses')->where('id', $this->sucursal_a->id)->update(['business_unit_id' => $unidad_1->id]);
        DB::table('afip_information')->where('id', $this->punto_global->id)->update(['business_unit_id' => $unidad_2->id]);

        $this->putJson('api/current-acount-payment-method/'.$medio->id, $this->cuerpo($medio, [
            'branch_afip_information_ids' => [$this->sucursal_a->id => $this->punto_global->id],
        ]))->assertStatus(422);

        $this->assertNull($this->mapeo_del_medio($medio->id));

        DB::table('afip_information')->where('id', $this->punto_global->id)->update(['business_unit_id' => $unidad_1->id]);

        $this->putJson('api/current-acount-payment-method/'.$medio->id, $this->cuerpo($medio, [
            'branch_afip_information_ids' => [$this->sucursal_a->id => $this->punto_global->id],
        ]))->assertStatus(200);

        $this->assertSame([$this->sucursal_a->id => $this->punto_global->id], $this->mapeo_del_medio($medio->id));
    }

    /**
     * Una referencia ya guardada que después se borró (punto o sucursal) no bloquea editar el resto, siempre que
     * el payload la reenvíe igual. Una referencia borrada que se CAMBIA por otra inválida sí se rechaza.
     *
     * @test
     */
    public function test_las_referencias_borradas_ya_guardadas_no_bloquean_si_no_se_editan()
    {
        $medio = CurrentAcountPaymentMethod::find(self::METODO_CREDITO);

        $this->guardar_mapeo($medio->id, [
            $this->sucursal_a->id => $this->punto_de_a->id,
            $this->sucursal_b->id => $this->punto_de_b->id,
        ]);

        DB::table('afip_information')->where('id', $this->punto_de_b->id)->delete();
        DB::table('addresses')->where('id', $this->sucursal_a->id)->delete();

        // Reenvía lo guardado (punto y sucursal borrados) y agrega una sucursal nueva válida.
        $sucursal_c = Address::create(['street' => 'zz Sucursal C', 'user_id' => $this->comercio()->id]);

        $this->putJson('api/current-acount-payment-method/'.$medio->id, $this->cuerpo($medio, [
            'name'                        => 'zz Crédito editado',
            'branch_afip_information_ids' => [
                $this->sucursal_a->id => $this->punto_de_a->id,
                $this->sucursal_b->id => $this->punto_de_b->id,
                $sucursal_c->id       => $this->punto_global->id,
            ],
        ]))->assertStatus(200);

        $this->assertSame([
            $this->sucursal_a->id => $this->punto_de_a->id,
            $this->sucursal_b->id => $this->punto_de_b->id,
            $sucursal_c->id       => $this->punto_global->id,
        ], $this->mapeo_del_medio($medio->id));

        // Cambiar la sucursal B (con punto borrado) a otro punto inexistente sí es un cambio inválido.
        $this->putJson('api/current-acount-payment-method/'.$medio->id, $this->cuerpo($medio, [
            'branch_afip_information_ids' => [$this->sucursal_b->id => 999999999],
        ]))->assertStatus(422);
    }

    /**
     * Un empleado sin acceso de administrador no puede escribir el mapeo (403, sin cambios) pero sí editar el
     * medio sin la clave. El dueño sí puede.
     *
     * @test
     */
    public function test_escribir_el_mapeo_exige_dueno_o_administrador()
    {
        $medio = CurrentAcountPaymentMethod::find(self::METODO_CREDITO);
        $this->guardar_mapeo($medio->id, [$this->sucursal_a->id => $this->punto_de_a->id]);

        $empleado = User::create([
            'name'         => 'zz Empleado sin admin',
            'email'        => 'zz-empleado-t221@example.test',
            'password'     => bcrypt('secreto-de-prueba'),
            'owner_id'     => $this->comercio()->id,
            'admin_access' => 0,
        ]);

        $this->actingAs($empleado, 'web');

        $this->putJson('api/current-acount-payment-method/'.$medio->id, $this->cuerpo($medio, [
            'branch_afip_information_ids' => [$this->sucursal_b->id => $this->punto_de_b->id],
        ]))->assertStatus(403);

        $this->assertSame([$this->sucursal_a->id => $this->punto_de_a->id], $this->mapeo_del_medio($medio->id));

        $this->putJson('api/current-acount-payment-method/'.$medio->id, $this->cuerpo($medio))->assertStatus(200);

        $this->assertSame([$this->sucursal_a->id => $this->punto_de_a->id], $this->mapeo_del_medio($medio->id));

        DB::table('users')->where('id', $empleado->id)->update(['admin_access' => 1]);
        $this->actingAs(User::find($empleado->id), 'web');

        $this->putJson('api/current-acount-payment-method/'.$medio->id, $this->cuerpo($medio, [
            'branch_afip_information_ids' => [$this->sucursal_b->id => $this->punto_de_b->id],
        ]))->assertStatus(200);

        $this->assertSame([$this->sucursal_b->id => $this->punto_de_b->id], $this->mapeo_del_medio($medio->id));
    }

    /**
     * El ABM reenvía el modelo entero: un empleado sin administrador que manda el mismo mapa guardado (incluido
     * null, [] y claves en otro orden o como texto) no recibe 403; agregar, quitar o reemplazar sigue dando 403.
     *
     * @test
     */
    public function test_el_empleado_puede_reenviar_el_mismo_mapeo_pero_no_modificarlo()
    {
        $medio = CurrentAcountPaymentMethod::find(self::METODO_CREDITO);
        $a     = $this->sucursal_a->id;
        $b     = $this->sucursal_b->id;

        $empleado = User::create([
            'name'         => 'zz Empleado reenvia',
            'email'        => 'zz-empleado-reenvia-t221@example.test',
            'password'     => bcrypt('secreto-de-prueba'),
            'owner_id'     => $this->comercio()->id,
            'admin_access' => 0,
        ]);

        $this->actingAs($empleado, 'web');
        $url = 'api/current-acount-payment-method/'.$medio->id;

        // Sin mapa guardado (null): reenviar null o [] es no-op; asignar algo es 403.
        $this->putJson($url, $this->cuerpo($medio, ['branch_afip_information_ids' => null]))->assertStatus(200);
        $this->putJson($url, $this->cuerpo($medio, ['branch_afip_information_ids' => []]))->assertStatus(200);
        $this->assertNull($this->mapeo_del_medio($medio->id));
        $this->putJson($url, $this->cuerpo($medio, ['branch_afip_information_ids' => [$a => $this->punto_de_a->id]]))->assertStatus(403);
        $this->assertNull($this->mapeo_del_medio($medio->id));

        // Con mapa guardado: el mismo mapa (orden distinto, texto numérico) es no-op.
        $this->guardar_mapeo($medio->id, [$a => $this->punto_de_a->id, $b => $this->punto_de_b->id]);
        $mismo = [$b => (string) $this->punto_de_b->id, (string) $a => $this->punto_de_a->id];
        $this->putJson($url, $this->cuerpo($medio, ['branch_afip_information_ids' => $mismo]))->assertStatus(200);
        $this->assertSame([$a => $this->punto_de_a->id, $b => $this->punto_de_b->id], $this->mapeo_del_medio($medio->id));

        // Quitar, reemplazar, agregar o borrar todo: 403 y nada cambia.
        foreach ([
            [$a => $this->punto_de_a->id],
            [$a => $this->punto_de_a->id, $b => $this->punto_global->id],
            [$a => $this->punto_de_a->id, $b => $this->punto_de_b->id, 999999 => $this->punto_global->id],
            null,
            [],
        ] as $distinto) {
            $this->putJson($url, $this->cuerpo($medio, ['branch_afip_information_ids' => $distinto]))->assertStatus(403);
        }

        $this->assertSame([$a => $this->punto_de_a->id, $b => $this->punto_de_b->id], $this->mapeo_del_medio($medio->id));
    }
}
