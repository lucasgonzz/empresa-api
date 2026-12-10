<?php

namespace Tests\Feature\FacturarATerceros;

use App\Models\BillingThirdParty;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión facturar-a-terceros (CA3, parte ABM) — los terceros de facturación de un cliente.
 *
 * ─── Qué se pide ──────────────────────────────────────────────────────────────────────────────
 *
 * «Esos datos tienen que quedar asociados a ese cliente, para que si vuelve a facturar una venta de ese
 * cliente [...] pueda elegir de una lista de terceros». Contrato del plan §2.4 y §2.6:
 *
 *  - `GET  api/client/{client_id}/billing-third-parties` → 200 `{models: [...]}` sin borrados, el último usado
 *    primero (`last_used_at` DESC, los nunca usados al final, después `id` DESC).
 *  - `POST api/client/{client_id}/billing-third-parties` → 201 `{model}`; 422 `{message}`.
 *  - `PUT  api/billing-third-parties/{id}` → 200 `{model}`; 422; 404 si es ajeno o está borrado.
 *  - `DELETE api/billing-third-parties/{id}` → 200 `{deleted: true}`; borrado lógico; 404 si es ajeno.
 *  - El cliente de otro comercio, inexistente o con id no entero responde 404 `{message: 'No encontrado.'}`.
 *  - Duplicado: mismo cliente + mismo `doc_number` entre los no borrados → 422. El mismo documento para otro
 *    cliente es válido.
 *
 * Los mensajes de validación son literales (los fija el plan §2.6) y se comparan con `assertSame`.
 *
 * Mientras no exista nada de esto los tests fallan por ruta inexistente (404 donde se espera 201), tabla o
 * clase inexistente.
 *
 * @group facturar-a-terceros
 */
class Terceros_Del_Cliente_Abm_Test extends EmpresaTestCase
{
    use FacturarATercerosEscenarios;

    /**
     * Prepara el transporte simulado (estos tests no facturan, pero comparten el escenario).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->fat_preparar();
    }

    /**
     * Limpia lo que creó el test antes del rollback.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->fat_limpiar();

        parent::tearDown();
    }

    /**
     * Cliente de OTRO comercio: el mismo modelo, con otro `user_id`. Sirve para probar el aislamiento por dueño.
     *
     * @return \App\Models\Client
     */
    protected function cliente_de_otro_comercio()
    {
        return $this->fat_crear_cliente(['name' => 'Cliente de otro comercio', 'user_id' => $this->fat_otro_comercio_id()]);
    }

    /**
     * Asierta un 422 con el texto literal del plan.
     *
     * @param  \Illuminate\Testing\TestResponse $respuesta
     * @param  string $mensaje
     * @return void
     */
    protected function assertRechazo($respuesta, $mensaje)
    {
        $this->assertSame(422, $respuesta->getStatusCode(), 'Cuerpo: '.$respuesta->getContent());
        $this->assertSame($mensaje, $respuesta->json('message'));
    }

    /**
     * CA3 — El alta válida devuelve 201 con el modelo completo: documento como entero/cadena, condición IVA
     * expandida y los ids de dueño, cliente y usuario que lo cargó. Todavía sin uso (`last_used_at` null).
     *
     * @test
     */
    public function test_alta_valida_devuelve_201_con_el_modelo()
    {
        $juan = $this->fat_crear_juan();

        $respuesta = $this->postJson('api/client/'.$juan->id.'/billing-third-parties', $this->fat_datos_empresa_x());

        $this->assertSame(201, $respuesta->getStatusCode(), 'Cuerpo: '.$respuesta->getContent());

        $modelo = $respuesta->json('model');

        $this->assertGreaterThan(0, (int) $modelo['id']);
        $this->assertSame($this->fat_user_id(), (int) $modelo['user_id']);
        $this->assertSame($juan->id, (int) $modelo['client_id']);
        $this->assertSame(80, $modelo['doc_type'], 'doc_type sale como entero.');
        $this->assertSame($this->fat_cuit_empresa_x(), $modelo['doc_number'], 'doc_number sale como cadena de dígitos.');
        $this->assertSame('Empresa X SA', $modelo['name']);
        $this->assertSame($this->fat_condicion('Responsable inscripto')->id, (int) $modelo['iva_condition_id']);
        $this->assertSame('Responsable inscripto', $modelo['iva_condition']['name'], 'La condición IVA viene expandida (scopeWithAll).');
        $this->assertSame('Av. Siempre Viva 742, Rosario', $modelo['address']);
        $this->assertSame('facturacion@empresax.test', $modelo['email']);
        $this->assertNull($modelo['last_used_at'], 'Un tercero recién cargado todavía no se usó.');
        $this->assertSame($this->fat_user_id(), (int) $modelo['created_by_user_id']);
        $this->assertNull($modelo['deleted_at']);
    }

    /**
     * CA3 — El documento se guarda sólo con dígitos aunque llegue con guiones o espacios, y el domicilio y el
     * email son opcionales.
     *
     * @test
     */
    public function test_alta_normaliza_el_documento_y_acepta_domicilio_y_email_vacios()
    {
        $juan = $this->fat_crear_juan();

        $respuesta = $this->postJson('api/client/'.$juan->id.'/billing-third-parties', $this->fat_datos_empresa_x([
            'doc_number' => '30-71234567-1',
            'address'    => null,
            'email'      => null,
        ]));

        $this->assertSame(201, $respuesta->getStatusCode(), 'Cuerpo: '.$respuesta->getContent());
        $this->assertSame($this->fat_cuit_empresa_x(), $respuesta->json('model.doc_number'));
        $this->assertNull($respuesta->json('model.address'));
        $this->assertNull($respuesta->json('model.email'));
    }

    /**
     * CA3 — Un CUIL (tipo 86) con dígito verificador válido se acepta: la regla de 11 dígitos con verificador
     * vale para CUIT y CUIL.
     *
     * @test
     */
    public function test_alta_con_cuil_valido_devuelve_201()
    {
        $juan = $this->fat_crear_juan();

        $respuesta = $this->postJson('api/client/'.$juan->id.'/billing-third-parties', $this->fat_datos_empresa_x([
            'doc_type'   => 86,
            'doc_number' => '20175018841',
            'name'       => 'Persona con CUIL',
        ]));

        $this->assertSame(201, $respuesta->getStatusCode(), 'Cuerpo: '.$respuesta->getContent());
        $this->assertSame(86, $respuesta->json('model.doc_type'));
    }

    /**
     * CA3 — Un DNI de 7 u 8 dígitos se acepta (tipo 96).
     *
     * @test
     */
    public function test_alta_con_dni_de_8_digitos_devuelve_201()
    {
        $juan = $this->fat_crear_juan();

        $respuesta = $this->postJson('api/client/'.$juan->id.'/billing-third-parties', $this->fat_datos_empresa_x([
            'doc_type'         => 96,
            'doc_number'       => '27333444',
            'name'             => 'Maria Gomez',
            'iva_condition_id' => $this->fat_condicion('Consumidor final')->id,
        ]));

        $this->assertSame(201, $respuesta->getStatusCode(), 'Cuerpo: '.$respuesta->getContent());
        $this->assertSame(96, $respuesta->json('model.doc_type'));
        $this->assertSame('27333444', $respuesta->json('model.doc_number'));
    }

    /**
     * CA3 — CUIT con el dígito verificador mal: 422 con el texto del plan, y no se guarda nada.
     *
     * @test
     */
    public function test_cuit_con_digito_verificador_invalido_da_422()
    {
        $juan = $this->fat_crear_juan();

        $respuesta = $this->postJson('api/client/'.$juan->id.'/billing-third-parties', $this->fat_datos_empresa_x([
            'doc_number' => $this->fat_cuit_invalido(),
        ]));

        $this->assertRechazo($respuesta, 'El CUIT o CUIL tiene que tener 11 números y un dígito verificador válido.');
        $this->assertSame(0, DB::table('billing_third_parties')->where('client_id', $juan->id)->count());
    }

    /**
     * CA3 — CUIT con menos de 11 dígitos: el mismo 422.
     *
     * @test
     */
    public function test_cuit_corto_da_422()
    {
        $juan = $this->fat_crear_juan();

        $respuesta = $this->postJson('api/client/'.$juan->id.'/billing-third-parties', $this->fat_datos_empresa_x([
            'doc_number' => '3071234567',
        ]));

        $this->assertRechazo($respuesta, 'El CUIT o CUIL tiene que tener 11 números y un dígito verificador válido.');
    }

    /**
     * CA3 — DNI de 6 dígitos: 422 con el texto del DNI.
     *
     * @test
     */
    public function test_dni_de_seis_digitos_da_422()
    {
        $juan = $this->fat_crear_juan();

        $respuesta = $this->postJson('api/client/'.$juan->id.'/billing-third-parties', $this->fat_datos_empresa_x([
            'doc_type'   => 96,
            'doc_number' => '123456',
        ]));

        $this->assertRechazo($respuesta, 'El DNI tiene que tener 7 u 8 números.');
    }

    /**
     * CA3 — Tipo de documento fuera de CUIT/CUIL/DNI (por ejemplo 99) o ausente: 422.
     *
     * @test
     */
    public function test_tipo_de_documento_invalido_da_422()
    {
        $juan = $this->fat_crear_juan();

        $con_99 = $this->postJson('api/client/'.$juan->id.'/billing-third-parties', $this->fat_datos_empresa_x(['doc_type' => 99]));
        $this->assertRechazo($con_99, 'Elegí el tipo de documento (CUIT, CUIL o DNI).');

        $datos = $this->fat_datos_empresa_x();
        unset($datos['doc_type']);
        $sin_tipo = $this->postJson('api/client/'.$juan->id.'/billing-third-parties', $datos);
        $this->assertRechazo($sin_tipo, 'Elegí el tipo de documento (CUIT, CUIL o DNI).');
    }

    /**
     * CA3 — Razón social vacía o en blanco: 422.
     *
     * @test
     */
    public function test_razon_social_vacia_da_422()
    {
        $juan = $this->fat_crear_juan();

        foreach (['', '   ', null] as $nombre) {
            $respuesta = $this->postJson('api/client/'.$juan->id.'/billing-third-parties', $this->fat_datos_empresa_x(['name' => $nombre]));
            $this->assertRechazo($respuesta, 'Completá la razón social o el nombre.');
        }
    }

    /**
     * CA3 — Sin condición frente al IVA: 422.
     *
     * @test
     */
    public function test_sin_condicion_iva_da_422()
    {
        $juan = $this->fat_crear_juan();

        $respuesta = $this->postJson('api/client/'.$juan->id.'/billing-third-parties', $this->fat_datos_empresa_x(['iva_condition_id' => null]));

        $this->assertRechazo($respuesta, 'Elegí la condición frente al IVA.');
    }

    /**
     * CA3 — Email con formato inválido: 422. (Vacío o ausente es válido: es opcional.)
     *
     * @test
     */
    public function test_email_invalido_da_422()
    {
        $juan = $this->fat_crear_juan();

        $respuesta = $this->postJson('api/client/'.$juan->id.'/billing-third-parties', $this->fat_datos_empresa_x(['email' => 'esto-no-es-un-mail']));

        $this->assertRechazo($respuesta, 'El email no es válido.');
    }

    /**
     * CA3 — Duplicado: el mismo documento para el mismo cliente (entre los no borrados) da 422 con el texto
     * del plan; el mismo documento para OTRO cliente del comercio es válido (201).
     *
     * @test
     */
    public function test_duplicado_del_mismo_cliente_da_422_y_en_otro_cliente_es_valido()
    {
        $juan = $this->fat_crear_juan();
        $otro = $this->fat_crear_cliente(['name' => 'Otro cliente del mismo comercio']);

        $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x());

        $repetido = $this->postJson('api/client/'.$juan->id.'/billing-third-parties', $this->fat_datos_empresa_x(['name' => 'Empresa X repetida']));
        $this->assertRechazo($repetido, 'Ese documento ya está en la lista de terceros de este cliente. Elegilo de la lista.');

        $en_otro_cliente = $this->postJson('api/client/'.$otro->id.'/billing-third-parties', $this->fat_datos_empresa_x());
        $this->assertSame(201, $en_otro_cliente->getStatusCode(), 'Cuerpo: '.$en_otro_cliente->getContent());
    }

    /**
     * CA3 — Un tercero borrado libera su documento: se puede volver a cargar el mismo CUIT y el borrado no
     * cuenta como duplicado.
     *
     * @test
     */
    public function test_el_documento_de_un_tercero_borrado_se_puede_volver_a_cargar()
    {
        $juan = $this->fat_crear_juan();
        $id = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x());

        $this->deleteJson('api/billing-third-parties/'.$id)->assertStatus(200);

        $de_nuevo = $this->postJson('api/client/'.$juan->id.'/billing-third-parties', $this->fat_datos_empresa_x());

        $this->assertSame(201, $de_nuevo->getStatusCode(), 'Cuerpo: '.$de_nuevo->getContent());
        $this->assertNotSame($id, (int) $de_nuevo->json('model.id'));
    }

    /**
     * CA3 — El GET lista los terceros del cliente con su condición IVA expandida, y sólo los de ese cliente.
     *
     * @test
     */
    public function test_el_listado_trae_solo_los_terceros_del_cliente()
    {
        $juan = $this->fat_crear_juan();
        $otro = $this->fat_crear_cliente(['name' => 'Otro cliente del mismo comercio']);

        $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x());
        $this->fat_crear_tercero($otro->id, $this->fat_datos_empresa_y());

        $respuesta = $this->getJson('api/client/'.$juan->id.'/billing-third-parties');

        $respuesta->assertStatus(200);
        $this->assertCount(1, $respuesta->json('models'));
        $this->assertSame('Empresa X SA', $respuesta->json('models.0.name'));
        $this->assertSame('Responsable inscripto', $respuesta->json('models.0.iva_condition.name'));
    }

    /**
     * CA3 — Orden de la lista: el último usado primero (`last_used_at` DESC), los nunca usados al final y,
     * entre empates, el de id mayor primero. Se simula el uso escribiendo `last_used_at` a mano.
     *
     * @test
     */
    public function test_el_listado_ordena_por_ultimo_uso()
    {
        $juan = $this->fat_crear_juan();

        $viejo = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x(['name' => 'Usado hace tiempo']));
        $nunca = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_y(['name' => 'Nunca usado']));
        $reciente = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x([
            'doc_number' => '20175018841',
            'name'       => 'Usado ayer',
        ]));
        $otro_nunca = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x([
            'doc_type'         => 96,
            'doc_number'       => '27333444',
            'name'             => 'Otro nunca usado',
            'iva_condition_id' => $this->fat_condicion('Consumidor final')->id,
        ]));

        DB::table('billing_third_parties')->where('id', $viejo)->update(['last_used_at' => '2026-01-01 10:00:00']);
        DB::table('billing_third_parties')->where('id', $reciente)->update(['last_used_at' => '2026-06-01 10:00:00']);

        $ids = array_map('intval', array_column($this->getJson('api/client/'.$juan->id.'/billing-third-parties')->assertStatus(200)->json('models'), 'id'));

        $this->assertSame([$reciente, $viejo, $otro_nunca, $nunca], $ids, 'Usado más reciente, usado viejo, y los nunca usados con el id mayor primero.');
    }

    /**
     * CA3 — Cliente de otro comercio, inexistente o con id que no es entero: 404 `No encontrado.` en el GET y
     * en el POST, y no se guarda nada.
     *
     * @test
     */
    public function test_cliente_ajeno_o_inexistente_da_404_en_get_y_post()
    {
        $ajeno = $this->cliente_de_otro_comercio();

        foreach ([$ajeno->id, 99999999, 'abc'] as $client_id) {

            $lectura = $this->getJson('api/client/'.$client_id.'/billing-third-parties');
            $this->assertSame(404, $lectura->getStatusCode(), 'GET con cliente '.$client_id);
            $this->assertSame('No encontrado.', $lectura->json('message'));

            $alta = $this->postJson('api/client/'.$client_id.'/billing-third-parties', $this->fat_datos_empresa_x());
            $this->assertSame(404, $alta->getStatusCode(), 'POST con cliente '.$client_id);
            $this->assertSame('No encontrado.', $alta->json('message'));
        }

        $this->assertSame(0, DB::table('billing_third_parties')->count());
    }

    /**
     * CA3 — Un cliente borrado (soft delete) también es 404, aunque ya tuviera terceros cargados. Se da de alta un
     * tercero ANTES de borrar al cliente: así el test no puede pasar «por casualidad» con la ruta inexistente.
     *
     * @test
     */
    public function test_cliente_borrado_da_404()
    {
        $juan = $this->fat_crear_juan();
        $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x());
        $juan->delete();

        $this->getJson('api/client/'.$juan->id.'/billing-third-parties')->assertStatus(404);
        $this->postJson('api/client/'.$juan->id.'/billing-third-parties', $this->fat_datos_empresa_y())->assertStatus(404);
    }

    /**
     * CA3 — PUT edita el tercero (200 + modelo) y no cuenta como duplicado contra sí mismo; PUT con el
     * documento de OTRO tercero del mismo cliente da el 422 de duplicado; PUT con datos inválidos da el 422
     * de la validación.
     *
     * @test
     */
    public function test_put_edita_y_valida_igual_que_el_alta()
    {
        $juan = $this->fat_crear_juan();
        $id_x = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x());
        $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_y());

        $edicion = $this->putJson('api/billing-third-parties/'.$id_x, $this->fat_datos_empresa_x([
            'name'    => 'Empresa X SA (nueva)',
            'address' => 'Otro domicilio 1, Rosario',
        ]));

        $this->assertSame(200, $edicion->getStatusCode(), 'Cuerpo: '.$edicion->getContent());
        $this->assertSame('Empresa X SA (nueva)', $edicion->json('model.name'));
        $this->assertSame('Otro domicilio 1, Rosario', $edicion->json('model.address'));
        $this->assertSame($id_x, (int) $edicion->json('model.id'));

        $duplicado = $this->putJson('api/billing-third-parties/'.$id_x, $this->fat_datos_empresa_x(['doc_number' => $this->fat_cuit_empresa_y()]));
        $this->assertRechazo($duplicado, 'Ese documento ya está en la lista de terceros de este cliente. Elegilo de la lista.');

        $invalido = $this->putJson('api/billing-third-parties/'.$id_x, $this->fat_datos_empresa_x(['name' => '']));
        $this->assertRechazo($invalido, 'Completá la razón social o el nombre.');

        $this->assertSame('Empresa X SA (nueva)', $this->fat_fila_de_tercero($id_x)->name, 'Los rechazos no tocan la fila.');
    }

    /**
     * CA3 — PUT y DELETE sobre un tercero ajeno (de otro comercio), inexistente o ya borrado: 404.
     *
     * @test
     */
    public function test_put_y_delete_de_un_tercero_ajeno_o_borrado_dan_404()
    {
        $ajeno = $this->cliente_de_otro_comercio();

        $id_ajeno = (int) DB::table('billing_third_parties')->insertGetId([
            'user_id'          => $ajeno->user_id,
            'client_id'        => $ajeno->id,
            'doc_type'         => 80,
            'doc_number'       => $this->fat_cuit_empresa_x(),
            'name'             => 'Tercero de otro comercio',
            'iva_condition_id' => $this->fat_condicion('Responsable inscripto')->id,
            'created_at'       => date('Y-m-d H:i:s'),
            'updated_at'       => date('Y-m-d H:i:s'),
        ]);

        $juan = $this->fat_crear_juan();
        $id_borrado = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x());
        $this->deleteJson('api/billing-third-parties/'.$id_borrado)->assertStatus(200);

        foreach ([$id_ajeno, 99999999, $id_borrado] as $id) {
            $this->putJson('api/billing-third-parties/'.$id, $this->fat_datos_empresa_x())->assertStatus(404);
            $this->deleteJson('api/billing-third-parties/'.$id)->assertStatus(404);
        }

        $this->assertSame('Tercero de otro comercio', $this->fat_fila_de_tercero($id_ajeno)->name, 'El de otro comercio no se tocó.');
        $this->assertNull($this->fat_fila_de_tercero($id_ajeno)->deleted_at);
    }

    /**
     * CA3 — DELETE es un borrado lógico: responde 200 `{deleted: true}`, la fila queda con `deleted_at`, el
     * modelo la ve con `withTrashed()` y el GET ya no la lista.
     *
     * @test
     */
    public function test_delete_es_logico_y_el_tercero_borrado_no_se_lista()
    {
        $juan = $this->fat_crear_juan();
        $id = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x());

        $borrado = $this->deleteJson('api/billing-third-parties/'.$id);

        $borrado->assertStatus(200);
        $this->assertTrue($borrado->json('deleted'));

        $this->assertNotNull($this->fat_fila_de_tercero($id)->deleted_at, 'La fila sigue en la tabla, con deleted_at.');
        $this->assertNotNull(BillingThirdParty::withTrashed()->find($id), 'El modelo usa SoftDeletes.');
        $this->assertNull(BillingThirdParty::find($id), 'Sin withTrashed() el borrado no se ve.');
        $this->assertCount(0, $this->getJson('api/client/'.$juan->id.'/billing-third-parties')->assertStatus(200)->json('models'));
    }
}
