<?php

namespace Tests\Feature\PuntoFiscalPorMedioDePago;

use App\Models\CurrentAcountPaymentMethod;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 4 — regresion: un medio de pago cuyo punto de venta fue borrado se sigue pudiendo editar.
 *
 * AfipInformationController@destroy borra el punto y no limpia
 * `current_acount_payment_methods.afip_information_id`; el formulario del SPA manda el modelo
 * entero (con ese id viejo). Reenviar el MISMO valor que el medio ya tiene guardado no es un
 * cambio y no se valida; sólo se valida (y puede dar 422) un valor que cambia.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 * @group sales
 * @group punto_fiscal_por_medio_de_pago
 */
class Punto_de_venta_borrado_Test extends PuntoFiscalPorMedioDePagoTestCase
{
    /** Id del punto de venta que se asignó al medio y después se borró. */
    protected $punto_borrado_id = null;

    /** Medio de pago bajo prueba. */
    protected $medio = null;

    /**
     * Asigna un punto al medio y lo borra, dejando la columna apuntando a un punto inexistente.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $punto = $this->crear_punto_de_venta($this->comercio()->id, 5);
        $this->punto_borrado_id = $punto->id;
        $this->medio = CurrentAcountPaymentMethod::find(self::METODO_CREDITO);

        $this->asignar_punto_al_medio($this->medio->id, $punto->id);
        $punto->delete();
    }

    /**
     * Nombre actual del medio, leido por query.
     *
     * @return string
     */
    protected function nombre_actual()
    {
        return (string) DB::table('current_acount_payment_methods')->where('id', $this->medio->id)->value('name');
    }

    /**
     * PUT de renombrado con el afip_information_id indicado.
     *
     * @param  mixed  $afip_information_id
     * @return \Illuminate\Testing\TestResponse
     */
    protected function renombrar($afip_information_id)
    {
        return $this->putJson('api/current-acount-payment-method/'.$this->medio->id, [
            'name'                       => 'zz Renombrado',
            'c_a_payment_method_type_id' => $this->medio->c_a_payment_method_type_id,
            'afip_information_id'        => $afip_information_id,
        ]);
    }

    /**
     * (1) Mismo id viejo reenviado: 200, se renombra y la columna queda intacta.
     *
     * @test
     */
    public function test_mismo_id_de_punto_borrado_no_se_valida()
    {
        $this->renombrar($this->punto_borrado_id)->assertStatus(200);

        $this->assertSame('zz Renombrado', $this->nombre_actual());
        $this->assertSame($this->punto_borrado_id, $this->punto_del_medio($this->medio->id));
    }

    /**
     * (2) null sobre un punto borrado: 200 y la columna queda null.
     *
     * @test
     */
    public function test_null_limpia_un_punto_borrado()
    {
        $this->renombrar(null)->assertStatus(200);

        $this->assertSame('zz Renombrado', $this->nombre_actual());
        $this->assertNull($this->punto_del_medio($this->medio->id));
    }

    /**
     * (3) Un id distinto e inexistente: 422 y no cambia nada.
     *
     * @test
     */
    public function test_id_distinto_inexistente_da_422_y_no_cambia_nada()
    {
        $nombre_antes = $this->nombre_actual();

        $this->renombrar($this->punto_borrado_id + 100000)
            ->assertStatus(422)
            ->assertJson(['message' => self::MENSAJE_PUNTO_AJENO]);

        $this->assertSame($nombre_antes, $this->nombre_actual());
        $this->assertSame($this->punto_borrado_id, $this->punto_del_medio($this->medio->id));
    }

    /**
     * (4) Un punto válido distinto: 200 y la columna cambia.
     *
     * @test
     */
    public function test_punto_valido_distinto_cambia_la_columna()
    {
        $nuevo = $this->crear_punto_de_venta($this->comercio()->id, 6);

        $this->renombrar($nuevo->id)->assertStatus(200);

        $this->assertSame('zz Renombrado', $this->nombre_actual());
        $this->assertSame($nuevo->id, $this->punto_del_medio($this->medio->id));
    }
}
