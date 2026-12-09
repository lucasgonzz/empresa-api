<?php

namespace Tests\Feature\BienesDeUso;

/**
 * Bienes de uso (d2), CA5 - listado con valor residual contable a una fecha: amortizacion acumulada teorica hasta el
 * mes de la fecha, valor de libro, lo registrado y el aviso de "pendiente de registrar".
 *
 * Numeros del plan maestro §7: bien de $1.200.000, vida 60 meses, residual 0, alta 1/1/2027 -> al 31/12/2027 el
 * valor residual contable es 960.000.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Listado_a_una_fecha_Test extends BienesDeUsoTestCase
{
    /**
     * Renglon de un bien en la respuesta del listado.
     *
     * @param array $respuesta  JSON del listado.
     * @param int $id
     * @return array|null
     */
    protected function renglon_de_bien($respuesta, $id)
    {
        foreach ($respuesta['models'] as $renglon) {

            if ((int) $renglon['id'] === (int) $id) {
                return $renglon;
            }
        }

        return null;
    }

    /**
     * Pide el listado a una fecha.
     *
     * @param string $fecha  'Y-m-d'.
     * @param string $query  Resto de la query.
     * @return array
     */
    protected function listado_al($fecha, $query = '')
    {
        $respuesta = $this->getJson('api/fixed-assets?date='.$fecha.$query);

        $respuesta->assertStatus(200);

        return $respuesta->json();
    }

    /**
     * CA5: con las 12 cuotas de 2027, el listado al 31/12/2027 da amortizacion acumulada 240.000, valor residual
     * contable 960.000, cuota mensual 20.000 y nada pendiente.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_valor_residual_al_31_12()
    {
        $this->dar_extension_bienes();
        $this->mover_reloj('2028-01-01');

        $bien = $this->crear_bien();

        $this->amortizar();

        $renglon = $this->renglon_de_bien($this->listado_al('2027-12-31'), $bien['id']);

        $this->assertNotNull($renglon, 'El bien sale en el listado.');
        $this->assertEqualsWithDelta(20000, (float) $renglon['monthly_amount'], self::DELTA);
        $this->assertEqualsWithDelta(1200000, (float) $renglon['origin_value'], self::DELTA);
        $this->assertEqualsWithDelta(240000, (float) $renglon['accumulated'], self::DELTA);
        $this->assertEqualsWithDelta(960000, (float) $renglon['book_value'], self::DELTA, 'Valor residual contable al 31/12/2027.');
        $this->assertEqualsWithDelta(240000, (float) $renglon['registered_accumulated'], self::DELTA);
        $this->assertSame('2027-12', $renglon['registered_until']);
        $this->assertFalse((bool) $renglon['pending'], 'Todo registrado: nada pendiente.');
    }

    /**
     * CA5: a mitad de año (30/06/2027) el acumulado es 120.000 y el valor 1.080.000; un bien con alta posterior a la
     * fecha no aparece; los totales son la suma de los renglones que si aparecen.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_a_mitad_de_anio()
    {
        $this->dar_extension_bienes();
        $this->mover_reloj('2028-01-01');

        $freezer = $this->crear_bien();
        $camioneta = $this->crear_bien([
            'name'                    => 'Camioneta reparto',
            'fixed_asset_category_id' => $this->rubro_id('Rodados'),
            'acquired_at'             => '2027-04-15',
            'origin_value'            => 600000,
        ]);
        $futuro = $this->crear_bien(['name' => 'Camara nueva', 'acquired_at' => '2028-02-01']);

        $this->amortizar();

        $lista = $this->listado_al('2027-06-30');

        $renglon_freezer = $this->renglon_de_bien($lista, $freezer['id']);
        $renglon_camioneta = $this->renglon_de_bien($lista, $camioneta['id']);

        $this->assertNotNull($renglon_freezer);
        $this->assertEqualsWithDelta(120000, (float) $renglon_freezer['accumulated'], self::DELTA);
        $this->assertEqualsWithDelta(1080000, (float) $renglon_freezer['book_value'], self::DELTA);

        $this->assertNotNull($renglon_camioneta);
        $this->assertEqualsWithDelta(30000, (float) $renglon_camioneta['accumulated'], self::DELTA, 'Abril, mayo y junio: tres cuotas de 10.000.');
        $this->assertEqualsWithDelta(570000, (float) $renglon_camioneta['book_value'], self::DELTA);

        $this->assertNull($this->renglon_de_bien($lista, $futuro['id']), 'Un bien con alta posterior a la fecha no aparece.');

        $origen = 0;
        $acumulado = 0;
        $libro = 0;

        foreach ($lista['models'] as $renglon) {
            $origen += (float) $renglon['origin_value'];
            $acumulado += (float) $renglon['accumulated'];
            $libro += (float) $renglon['book_value'];
        }

        $this->assertEqualsWithDelta($origen, (float) $lista['totals']['origin_value'], self::DELTA, 'Total de valor de origen = suma de los renglones.');
        $this->assertEqualsWithDelta($acumulado, (float) $lista['totals']['accumulated'], self::DELTA, 'Total amortizado = suma de los renglones.');
        $this->assertEqualsWithDelta($libro, (float) $lista['totals']['book_value'], self::DELTA, 'Total de valor de libro = suma de los renglones.');
        $this->assertEqualsWithDelta(1800000, (float) $lista['totals']['origin_value'], self::DELTA, 'Freezer + camioneta.');
        $this->assertEqualsWithDelta(150000, (float) $lista['totals']['accumulated'], self::DELTA);
        $this->assertEqualsWithDelta(1650000, (float) $lista['totals']['book_value'], self::DELTA);
    }

    /**
     * CA5: hoy 15/12/2027 sin correr diciembre: al 31/12/2027 el valor residual ya es 960.000 (teorico) pero hay
     * pendiente de registrar, con lo registrado hasta 2027-11.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_pendiente_de_registrar()
    {
        $this->dar_extension_bienes();
        $this->mover_reloj('2027-12-15');

        $bien = $this->crear_bien();

        $this->amortizar();

        $this->assertSame('2027-11', $this->periodos_de($bien['id'])[10], 'El comando de mitad de diciembre llega hasta noviembre.');

        $renglon = $this->renglon_de_bien($this->listado_al('2027-12-31'), $bien['id']);

        $this->assertEqualsWithDelta(240000, (float) $renglon['accumulated'], self::DELTA, 'Amortizacion teorica hasta diciembre inclusive.');
        $this->assertEqualsWithDelta(960000, (float) $renglon['book_value'], self::DELTA);
        $this->assertEqualsWithDelta(220000, (float) $renglon['registered_accumulated'], self::DELTA, 'Registrado: once cuotas.');
        $this->assertSame('2027-11', $renglon['registered_until']);
        $this->assertTrue((bool) $renglon['pending'], 'Hay amortizacion sin registrar.');
    }

    /**
     * El listado trae solo los bienes del dueño y respeta el filtro por rubro.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_filtro_por_rubro_y_aislamiento_entre_duenios()
    {
        $this->dar_extension_bienes();
        $this->mover_reloj('2027-02-01');

        $freezer = $this->crear_bien();
        $camioneta = $this->crear_bien(['name' => 'Camioneta', 'fixed_asset_category_id' => $this->rubro_id('Rodados'), 'origin_value' => 2400000]);

        $ajeno = $this->otro_duenio_con_rubro();

        \Illuminate\Support\Facades\DB::table('fixed_assets')->insert([
            'user_id'                  => $ajeno['user']->id,
            'fixed_asset_category_id'  => $ajeno['rubro_id'],
            'name'                     => 'Bien de otro dueño',
            'acquired_at'              => '2027-01-01',
            'origin_value'             => 999999,
            'useful_life_months'       => 12,
            'residual_value'           => 0,
            'method'                   => 'linear',
            'created_at'               => \Carbon\Carbon::now(),
            'updated_at'               => \Carbon\Carbon::now(),
        ]);

        $todos = $this->listado_al('2027-01-31');

        $nombres = [];

        foreach ($todos['models'] as $renglon) {
            $nombres[] = $renglon['name'];
        }

        $this->assertContains('Freezer horizontal', $nombres);
        $this->assertContains('Camioneta', $nombres);
        $this->assertNotContains('Bien de otro dueño', $nombres, 'No se mezclan los bienes de otro dueño.');

        $solo_rodados = $this->listado_al('2027-01-31', '&category_id='.$this->rubro_id('Rodados'));

        $this->assertNotNull($this->renglon_de_bien($solo_rodados, $camioneta['id']));
        $this->assertNull($this->renglon_de_bien($solo_rodados, $freezer['id']), 'El filtro por rubro deja afuera al freezer.');
    }
}
