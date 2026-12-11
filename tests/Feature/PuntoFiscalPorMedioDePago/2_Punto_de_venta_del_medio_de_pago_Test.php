<?php

namespace Tests\Feature\PuntoFiscalPorMedioDePago;

use App\Models\CurrentAcountPaymentMethod;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 2 — CA3: el punto de venta fiscal asignado a un medio de pago
 * (`current_acount_payment_methods.afip_information_id`).
 *
 * El catalogo de medios es global (sin `user_id`), asi que la validacion compara el punto contra
 * los de `afip_information` del dueño logueado: un punto de otro dueño o inexistente da 422 con un
 * mensaje exacto y NO guarda nada (ni el nombre ni el tipo). `null`, `0` y `''` limpian. Si el
 * request no trae la clave (SPA vieja) la columna no se toca.
 *
 * Antes de implementar, los tests fallan por la columna inexistente (`Unknown column
 * 'afip_information_id'`) o porque la API todavia no valida (200/201 en vez de 422).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 * @group sales
 * @group punto_fiscal_por_medio_de_pago
 */
class Punto_de_venta_del_medio_de_pago_Test extends PuntoFiscalPorMedioDePagoTestCase
{
    /** Punto de venta del comercio del fixture (se crea en setUp). */
    protected $punto_propio = null;

    /**
     * Crea el punto de venta propio del comercio antes de cada test.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->punto_propio = $this->crear_punto_de_venta($this->comercio()->id, 3);
    }

    /**
     * Nombre actual del medio de pago, leido por query.
     *
     * @param  int  $metodo_id
     * @return string
     */
    protected function nombre_del_medio($metodo_id)
    {
        return (string) DB::table('current_acount_payment_methods')->where('id', $metodo_id)->value('name');
    }

    /**
     * CA3 — PUT con un punto del dueño: 200 y la columna queda en ese id.
     *
     * @test
     */
    public function test_asigna_un_punto_del_negocio()
    {
        $medio = CurrentAcountPaymentMethod::find(self::METODO_CREDITO);

        $this->putJson('api/current-acount-payment-method/'.$medio->id, [
            'name'                       => $medio->name,
            'c_a_payment_method_type_id' => $medio->c_a_payment_method_type_id,
            'afip_information_id'        => $this->punto_propio->id,
        ])->assertStatus(200);

        $this->assertSame($this->punto_propio->id, $this->punto_del_medio($medio->id), 'La columna queda con el punto elegido.');
    }

    /**
     * CA3 — `null`, `0` y `''` limpian la asignacion (queda null).
     *
     * @test
     */
    public function test_null_cero_y_vacio_limpian()
    {
        $medio = CurrentAcountPaymentMethod::find(self::METODO_CREDITO);

        foreach ([null, 0, '', '0'] as $valor_vacio) {
            $this->asignar_punto_al_medio($medio->id, $this->punto_propio->id);

            $this->putJson('api/current-acount-payment-method/'.$medio->id, [
                'name'                       => $medio->name,
                'c_a_payment_method_type_id' => $medio->c_a_payment_method_type_id,
                'afip_information_id'        => $valor_vacio,
            ])->assertStatus(200);

            $this->assertNull($this->punto_del_medio($medio->id), 'El valor '.json_encode($valor_vacio).' limpia la asignacion.');
        }
    }

    /**
     * CA3 — sin la clave en el request la asignacion no cambia (y el nombre si se actualiza).
     *
     * @test
     */
    public function test_sin_la_clave_no_toca()
    {
        $medio = CurrentAcountPaymentMethod::find(self::METODO_CREDITO);

        $this->asignar_punto_al_medio($medio->id, $this->punto_propio->id);

        $this->putJson('api/current-acount-payment-method/'.$medio->id, [
            'name'                       => 'zz Credito renombrado',
            'c_a_payment_method_type_id' => $medio->c_a_payment_method_type_id,
        ])->assertStatus(200);

        $this->assertSame($this->punto_propio->id, $this->punto_del_medio($medio->id), 'Sin la clave la columna queda como estaba.');
        $this->assertSame('zz Credito renombrado', $this->nombre_del_medio($medio->id), 'El nombre si se actualiza.');
    }

    /**
     * CA3 — un punto de OTRO dueño o inexistente da 422 con el mensaje exacto y no cambia nada
     * (ni la asignacion ni el nombre).
     *
     * @test
     */
    public function test_punto_ajeno_o_inexistente_da_422_y_no_guarda()
    {
        $medio = CurrentAcountPaymentMethod::find(self::METODO_CREDITO);

        $nombre_original = $this->nombre_del_medio($medio->id);

        $ajeno = $this->crear_punto_de_otro_dueno();

        $this->asignar_punto_al_medio($medio->id, $this->punto_propio->id);

        foreach ([$ajeno->id, 99999999, 'abc'] as $invalido) {
            $this->putJson('api/current-acount-payment-method/'.$medio->id, [
                'name'                       => 'zz Nombre que no tiene que guardarse',
                'c_a_payment_method_type_id' => $medio->c_a_payment_method_type_id,
                'afip_information_id'        => $invalido,
            ])
                ->assertStatus(422)
                ->assertJson(['message' => self::MENSAJE_PUNTO_AJENO]);

            $this->assertSame($this->punto_propio->id, $this->punto_del_medio($medio->id), 'La asignacion previa queda intacta con '.json_encode($invalido).'.');
            $this->assertSame($nombre_original, $this->nombre_del_medio($medio->id), 'El nombre tampoco se guarda con '.json_encode($invalido).'.');
        }
    }

    /**
     * CA3 — POST valida igual: un punto valido se guarda; uno ajeno da 422 y no crea la fila.
     *
     * @test
     */
    public function test_store_valida_igual()
    {
        $ajeno = $this->crear_punto_de_otro_dueno();

        $cantidad_antes = DB::table('current_acount_payment_methods')->count();

        $this->postJson('api/current-acount-payment-method', [
            'name'                       => 'zz Medio con punto ajeno',
            'c_a_payment_method_type_id' => null,
            'afip_information_id'        => $ajeno->id,
        ])
            ->assertStatus(422)
            ->assertJson(['message' => self::MENSAJE_PUNTO_AJENO]);

        $this->assertSame($cantidad_antes, DB::table('current_acount_payment_methods')->count(), 'Con un punto ajeno no se crea la fila.');

        $respuesta = $this->postJson('api/current-acount-payment-method', [
            'name'                       => 'zz Medio con punto propio',
            'c_a_payment_method_type_id' => null,
            'afip_information_id'        => $this->punto_propio->id,
        ])->assertStatus(201);

        $cuerpo = json_decode($respuesta->getContent(), true);

        $this->assertSame($this->punto_propio->id, $this->punto_del_medio($cuerpo['model']['id']), 'El alta guarda el punto propio.');

        $sin_clave = $this->postJson('api/current-acount-payment-method', [
            'name'                       => 'zz Medio sin punto',
            'c_a_payment_method_type_id' => null,
        ])->assertStatus(201);

        $cuerpo_sin_clave = json_decode($sin_clave->getContent(), true);

        $this->assertNull($this->punto_del_medio($cuerpo_sin_clave['model']['id']), 'Sin la clave el alta deja null.');
    }

    /**
     * CA3 — GET api/current-acount-payment-method devuelve `afip_information_id` en cada modelo.
     *
     * @test
     */
    public function test_index_devuelve_la_columna()
    {
        $this->asignar_punto_al_medio(self::METODO_CREDITO, $this->punto_propio->id);

        $respuesta = $this->getJson('api/current-acount-payment-method')->assertStatus(200);

        $modelos = json_decode($respuesta->getContent(), true)['models'];

        $this->assertNotEmpty($modelos, 'El catalogo de medios no puede venir vacio.');

        $credito = null;

        foreach ($modelos as $modelo) {
            $this->assertArrayHasKey('afip_information_id', $modelo, 'Cada medio trae la clave afip_information_id.');

            if ((int) $modelo['id'] === self::METODO_CREDITO) {
                $credito = $modelo;
            }
        }

        $this->assertNotNull($credito, 'Falta el medio Credito en el listado.');
        $this->assertSame($this->punto_propio->id, (int) $credito['afip_information_id'], 'El medio asignado devuelve su punto.');
    }
}
