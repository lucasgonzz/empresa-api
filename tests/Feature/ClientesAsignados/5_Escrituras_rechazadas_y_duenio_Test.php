<?php

namespace Tests\Feature\ClientesAsignados;

use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 5 — CA8 y CA11: con la opción PRENDIDA el permiso limitado es de SOLO LECTURA (toda escritura de clientes
 * y de cuenta corriente da 403 sin tocar la base, incluso sobre sus clientes asignados), el flujo de venta
 * (alta de clientes desde Vender) sigue, y el dueño, el empleado con «Acceso de administrador» y el que sólo tiene
 * «Ver clientes» mantienen su comportamiento (ven todo y cobran).
 *
 * Antes de implementar fallan por la columna inexistente y, una vez creada, porque nada de esto chequea el permiso
 * (las escrituras responderían 2xx).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group clientes_asignados
 */
class Escrituras_rechazadas_y_duenio_Test extends ClientesAsignadosTestCase
{
    /**
     * Las escrituras del PLAN §2.4 que el limitado no puede hacer.
     *
     * @return array
     */
    public function escrituras()
    {
        return [
            'editar cliente'                   => ['cliente_put'],
            'cambiar teléfono'                 => ['cliente_telefono'],
            'eliminar cliente'                 => ['cliente_delete'],
            'importar clientes'                => ['cliente_import'],
            'exportar clientes (api)'          => ['cliente_export'],
            'registrar un cobro'               => ['pago'],
            'nota de crédito'                  => ['nota_credito'],
            'nota de débito'                   => ['nota_debito'],
            'saldo inicial'                    => ['saldo_inicial'],
            'eliminar un movimiento'           => ['borrar_movimiento'],
            'chequear saldos'                  => ['check_saldos'],
            'límite de crédito'                => ['limite_de_credito'],
            'actualización masiva de clientes' => ['update_generico_client'],
            'actualización masiva de movimientos' => ['update_generico_current_acount'],
            'actualización masiva de cuentas'  => ['update_generico_credit_account'],
            'borrado masivo de clientes'       => ['delete_generico_client'],
            'borrado masivo de movimientos'    => ['delete_generico_current_acount'],
            'borrado masivo de cuentas'        => ['delete_generico_credit_account'],
            'sumar número de WhatsApp'         => ['whatsapp_post'],
            'alta de tercero de facturación'   => ['terceros_post'],
            'edición de tercero de facturación' => ['terceros_put'],
            'baja de tercero de facturación'   => ['terceros_delete'],
            'plan de pago'                     => ['plan_de_pago_post'],
            'baja de cuota de plan de pago'    => ['cuota_delete'],
        ];
    }

    /**
     * Ejecuta la escritura sobre A1 (cliente asignado a S1) con la persona actual.
     *
     * @param  string  $clave
     * @return \Illuminate\Testing\TestResponse
     */
    protected function escribir($clave)
    {
        $a1 = $this->cliente_a1;
        $cuenta = $this->cuenta_de($a1);
        $movimiento = CurrentAcount::where('credit_account_id', $cuenta->id)->orderBy('id', 'DESC')->first();
        $base_de_la_cuenta = ['credit_account_id' => $cuenta->id, 'model_name' => 'client', 'model_id' => $a1->id];

        switch ($clave) {
            case 'cliente_put':
                return $this->putJson('api/client/'.$a1->id, array_merge($a1->fresh()->toArray(), ['name' => 'zz Nombre cambiado']));
            case 'cliente_telefono':
                return $this->patchJson('api/client/'.$a1->id.'/phone', ['phone' => '1155550000']);
            case 'cliente_delete':
                return $this->deleteJson('api/client/'.$a1->id);
            case 'cliente_import':
                return $this->postJson('api/client/excel/import', []);
            case 'cliente_export':
                return $this->get('api/client/excel/export');
            case 'pago':
                return $this->cobrar($a1, 50);
            case 'nota_credito':
                return $this->postJson('api/current-acount/nota-credito', array_merge($base_de_la_cuenta, ['description' => 'zz', 'form' => ['nota_credito' => 10]]));
            case 'nota_debito':
                return $this->postJson('api/current-acount/nota-debito', array_merge($base_de_la_cuenta, ['description' => 'zz', 'debe' => 10]));
            case 'saldo_inicial':
                return $this->postJson('api/current-acount/saldo-inicial', array_merge($base_de_la_cuenta, ['is_for_debe' => true, 'saldo_inicial' => 10]));
            case 'borrar_movimiento':
                return $this->deleteJson('api/current-acount/current_acount/'.$movimiento->id);
            case 'check_saldos':
                return $this->getJson('api/check-saldos/'.$cuenta->id);
            case 'limite_de_credito':
                return $this->postJson('api/credit-account/limite-credito', ['model_name' => 'client', 'model_id' => $a1->id, 'moneda_id' => 1, 'limite_credito' => 5000]);
            case 'update_generico_client':
                return $this->putJson('api/update/client', ['models_id' => [$a1->id], 'update_form' => [['key' => 'name', 'value' => 'zz masivo']]]);
            case 'update_generico_current_acount':
                return $this->putJson('api/update/current_acount', ['models_id' => [$movimiento->id], 'update_form' => [['key' => 'detalle', 'value' => 'zz masivo']]]);
            case 'update_generico_credit_account':
                return $this->putJson('api/update/credit_account', ['models_id' => [$cuenta->id], 'update_form' => [['key' => 'limite_credito', 'value' => 1]]]);
            case 'delete_generico_client':
                return $this->putJson('api/delete/client', ['models_id' => [$a1->id]]);
            case 'delete_generico_current_acount':
                return $this->putJson('api/delete/current_acount', ['models_id' => [$movimiento->id]]);
            case 'delete_generico_credit_account':
                return $this->putJson('api/delete/credit_account', ['models_id' => [$cuenta->id]]);
            case 'whatsapp_post':
                return $this->postJson('api/client/'.$a1->id.'/whatsapp-numbers', ['phone' => '+54 9 11 5555 0001']);
            case 'terceros_post':
                return $this->postJson('api/client/'.$a1->id.'/billing-third-parties', ['doc_type' => 96, 'doc_number' => '30999888', 'name' => 'zz Tercero nuevo', 'iva_condition_id' => 1]);
            case 'terceros_put':
                return $this->putJson('api/billing-third-parties/'.$this->tercero_de_a1()->id, ['doc_type' => 96, 'doc_number' => '30111222', 'name' => 'zz Tercero editado', 'iva_condition_id' => 1]);
            case 'terceros_delete':
                return $this->deleteJson('api/billing-third-parties/'.$this->tercero_de_a1()->id);
            case 'plan_de_pago_post':
                return $this->postJson('api/payment-plan', ['client_id' => $a1->id, 'sale_id' => null, 'cuotas' => []]);
            case 'cuota_delete':
                return $this->deleteJson('api/payment-plan-cuota/999999999');
        }

        $this->fail('Escritura desconocida: '.$clave);
    }

    /**
     * Un tercero de facturación de A1 sembrado por query (lo necesitan las pruebas de edición y baja).
     *
     * @return object  Fila con `id`.
     */
    protected function tercero_de_a1()
    {
        $existente = DB::table('billing_third_parties')->where('client_id', $this->cliente_a1->id)->first();

        if ($existente) {
            return $existente;
        }

        $id = DB::table('billing_third_parties')->insertGetId([
            'client_id'        => $this->cliente_a1->id,
            'user_id'          => $this->dueno->id,
            'created_by_user_id' => $this->dueno->id,
            'doc_type'         => 96,
            'doc_number'       => '30111222',
            'name'             => 'zz Tercero sembrado',
            'iva_condition_id' => 1,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        return DB::table('billing_third_parties')->where('id', $id)->first();
    }

    /**
     * Foto de lo que una escritura podría tocar sobre A1: cantidades, saldo, ficha, límite y pivots.
     *
     * @return array
     */
    protected function foto_de_la_base()
    {
        $cuenta = CreditAccount::find($this->cuenta_de($this->cliente_a1)->id);

        $cliente = Client::find($this->cliente_a1->id);
        $datos = $cliente ? $cliente->makeHidden(['updated_at'])->toArray() : null;

        return [
            'clientes'              => Client::count(),
            'cliente'               => $datos,
            'cuentas'               => CreditAccount::count(),
            'saldo'                 => round((float) $cuenta->saldo, 2),
            'limite'                => $cuenta->limite_credito,
            'movimientos'           => CurrentAcount::count(),
            'detalles'              => CurrentAcount::where('credit_account_id', $cuenta->id)->orderBy('id')->pluck('detalle')->toArray(),
            'whatsapp'              => DB::table('client_whatsapp_numbers')->count(),
            'terceros'              => DB::table('billing_third_parties')->where('deleted_at', null)->count(),
            'planes'                => DB::table('payment_plans')->count(),
            'cuotas'                => DB::table('payment_plan_cuotas')->count(),
            'pagado_por'            => DB::table('pagado_por')->count(),
            'movimientos_de_caja'   => DB::table('movimiento_cajas')->count(),
        ];
    }

    /**
     * CA11 — con la opción prendida, V1 y VG reciben 403 con el mensaje pedido en cada escritura sobre A1 (su cliente
     * asignado) y la base no cambia.
     *
     * @test
     * @dataProvider escrituras
     * @param string $clave
     */
    public function test_escrituras_del_limitado_dan_403_sin_tocar_la_base($clave)
    {
        $this->prender_opcion(true);

        // El tercero de A1 se siembra antes de la foto (lo usan sus pruebas de edición y baja).
        $this->tercero_de_a1();

        foreach (['v1', 'vg'] as $persona) {
            $this->como($persona);

            $antes = $this->foto_de_la_base();

            $respuesta = $this->escribir($clave);

            $this->assertSame(403, $respuesta->getStatusCode(), $persona.' en «'.$clave.'» tiene que recibir 403 y recibió '.$respuesta->getStatusCode().': '.substr((string) $respuesta->getContent(), 0, 200));
            $this->assertSame(self::MENSAJE_SOLO_LECTURA, $respuesta->json('message'), 'Mensaje del 403 de '.$persona.' en «'.$clave.'».');
            $this->assertEquals($antes, $this->foto_de_la_base(), 'La escritura rechazada de '.$persona.' en «'.$clave.'» no puede tocar la base.');
        }
    }

    /**
     * CA11 — el flujo de venta no cambia: el limitado sigue dando de alta clientes desde Vender (`POST client` y
     * `search/save-if-not-exist/client`), y el cliente nuevo (sin vendedor) no aparece en su lista.
     *
     * @test
     */
    public function test_alta_de_cliente_desde_vender_sigue()
    {
        $this->prender_opcion(true);

        $this->como('v1');

        $respuesta = $this->postJson('api/client', ['name' => 'zz Cliente nuevo desde Vender', 'pasar_ventas_a_la_cuenta_corriente_sin_esperar_a_facturar' => 0])->assertStatus(201);

        $nuevo = (int) $respuesta->json('model.id');

        $this->assertGreaterThan(0, $nuevo);
        $this->assertSame(1, Client::where('id', $nuevo)->where('user_id', $this->dueno->id)->count(), 'El cliente se creó en el comercio.');

        $respuesta = $this->postJson('api/search/save-if-not-exist/client/name/'.rawurlencode('zz Otro cliente de Vender'), []);

        $this->assertContains($respuesta->getStatusCode(), [200, 201], 'Guardar el cliente al vender no se bloquea: '.$respuesta->getContent());
        $this->assertSame(1, Client::where('user_id', $this->dueno->id)->where('name', 'zz Otro cliente de Vender')->count());

        // Sin vendedor asignado: V1 no lo ve en Clientes hasta que el dueño se lo asigne en la ficha.
        $this->assertNotContains($nuevo, $this->listados_de_clientes()['index']);
        $this->assertSame($this->ids_de_clientes([$this->cliente_a1, $this->cliente_a2]), $this->listados_de_clientes()['index']);
    }

    /**
     * CA8 — con la opción prendida el dueño ve todos los clientes del comercio y sigue cobrando: 200 sobre A1 deja
     * el saldo en 500.
     *
     * @test
     */
    public function test_el_dueno_ve_todo_y_cobra()
    {
        $this->prender_opcion(true);

        $this->como($this->dueno);

        $listados = $this->listados_de_clientes();

        foreach ($listados as $camino => $ids) {
            $this->assertSame(
                $this->ids_de_clientes([$this->cliente_a1, $this->cliente_a2, $this->cliente_b1, $this->cliente_u1]),
                $this->del_fixture($ids),
                'El dueño ve A1, A2, B1 y U1 por '.$camino.' (nunca X1).'
            );
        }

        $this->cobrar($this->cliente_a1, 200)->assertStatus(201);

        $this->assertEqualsWithDelta(500, $this->saldo_de($this->cliente_a1), self::DELTA, 'El dueño cobró: 700 - 200.');
    }

    /**
     * CA8 — VA («Acceso de administrador» + el permiso limitado) NO queda limitado: ve lo mismo que el dueño y puede
     * cobrar; VC (sólo «Ver clientes») ve todo como hoy.
     *
     * @test
     */
    public function test_admin_y_ver_clientes_sin_cambios()
    {
        $this->prender_opcion(true);

        $this->como($this->dueno);
        $del_dueno = $this->listados_de_clientes();

        $this->como('va');

        $this->assertSame($del_dueno, $this->listados_de_clientes(), 'VA ve lo mismo que el dueño.');

        $this->cobrar($this->cliente_a1, 100)->assertStatus(201);
        $this->assertEqualsWithDelta(600, $this->saldo_de($this->cliente_a1), self::DELTA, 'VA cobra como siempre.');

        $this->como('vc');

        $this->assertSame($del_dueno, $this->listados_de_clientes(), 'VC (sólo «Ver clientes») ve todo como hoy.');

        $this->cobrar($this->cliente_b1, 50)->assertStatus(201);
        $this->assertEqualsWithDelta(350, $this->saldo_de($this->cliente_b1), self::DELTA, 'VC cobra como siempre.');

        $this->getJson('api/client/'.$this->cliente_b1->id)->assertStatus(200);
    }
}
