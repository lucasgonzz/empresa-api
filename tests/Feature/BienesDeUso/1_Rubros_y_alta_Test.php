<?php

namespace Tests\Feature\BienesDeUso;

use Illuminate\Support\Facades\DB;

/**
 * Bienes de uso (d2), CA1 y CA2 - rubros por defecto (idempotentes), ABM de rubros, alta de un bien con su cuota
 * mensual y las seis validaciones con el texto exacto y sin guardar nada.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Rubros_y_alta_Test extends BienesDeUsoTestCase
{
    /** Rubros que siembra el primer GET (plan §2.1-15): nombre => vida util sugerida en meses. */
    const RUBROS_POR_DEFECTO = [
        'Inmuebles (edificios)'  => 600,
        'Rodados'                => 60,
        'Maquinarias y equipos'  => 120,
        'Muebles y útiles'       => 120,
        'Instalaciones'          => 120,
        'Equipos de computación' => 36,
    ];

    /**
     * Rubros del dueño del fixture como [nombre => vida sugerida] segun el endpoint.
     *
     * @return array
     */
    protected function rubros_por_endpoint()
    {
        $respuesta = $this->getJson('api/fixed-assets/categories');

        $respuesta->assertStatus(200);

        $rubros = [];

        foreach ($respuesta->json('models') as $rubro) {
            $rubros[$rubro['name']] = (int) $rubro['default_useful_life_months'];
        }

        return $rubros;
    }

    /**
     * CA1: el primer GET de un dueño sin rubros siembra los seis de siempre con su vida sugerida; un segundo GET
     * sigue en seis (no duplica) y la base tiene seis filas del dueño.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_rubros_por_defecto_idempotentes()
    {
        $this->dar_extension_bienes();

        $duenio = $this->usuario()->id;

        $this->assertSame(0, DB::table('fixed_asset_categories')->where('user_id', $duenio)->count(), 'Precondicion: el dueño no tiene rubros.');

        $primero = $this->rubros_por_endpoint();

        $this->assertEquals(self::RUBROS_POR_DEFECTO, $primero, 'El primer GET devuelve los seis rubros por defecto con su vida sugerida.');

        $segundo = $this->rubros_por_endpoint();

        $this->assertCount(6, $segundo, 'Un segundo GET sigue en seis rubros.');
        $this->assertSame(6, DB::table('fixed_asset_categories')->where('user_id', $duenio)->count(), 'La siembra es idempotente en la base.');
    }

    /**
     * CA1: alta y edicion de un rubro; borrar uno con bienes cargados es 422 con el texto exacto y no lo borra;
     * borrar uno sin bienes es 200 y desaparece.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_abm_de_rubros()
    {
        $this->dar_extension_bienes();

        $this->rubros_por_endpoint();

        /* Alta. */
        $alta = $this->postJson('api/fixed-assets/categories', ['name' => 'Herramientas', 'default_useful_life_months' => 48]);

        $alta->assertStatus(201);

        $rubro_id = (int) $alta->json('model.id');

        $fila = DB::table('fixed_asset_categories')->where('id', $rubro_id)->first();

        $this->assertNotNull($fila, 'El alta guarda el rubro.');
        $this->assertEquals($this->usuario()->id, (int) $fila->user_id);
        $this->assertSame('Herramientas', $fila->name);
        $this->assertSame(48, (int) $fila->default_useful_life_months);

        /* Edicion. */
        $this->putJson('api/fixed-assets/categories/'.$rubro_id, ['name' => 'Herramientas y moldes', 'default_useful_life_months' => 36])->assertStatus(200);

        $fila = DB::table('fixed_asset_categories')->where('id', $rubro_id)->first();

        $this->assertSame('Herramientas y moldes', $fila->name);
        $this->assertSame(36, (int) $fila->default_useful_life_months);

        /* Con un bien cargado no se puede borrar. */
        $this->crear_bien(['fixed_asset_category_id' => $rubro_id]);

        $bloqueado = $this->deleteJson('api/fixed-assets/categories/'.$rubro_id);

        $bloqueado->assertStatus(422);
        $this->assertSame('El rubro tiene bienes cargados: no se puede borrar.', $bloqueado->json('message'));
        $this->assertSame(1, DB::table('fixed_asset_categories')->where('id', $rubro_id)->count(), 'El 422 no borra el rubro.');

        /* Sin bienes se borra. */
        $libre = (int) $this->postJson('api/fixed-assets/categories', ['name' => 'Rubro sin uso', 'default_useful_life_months' => 12])->assertStatus(201)->json('model.id');

        $this->deleteJson('api/fixed-assets/categories/'.$libre)->assertStatus(200);

        $this->assertSame(0, DB::table('fixed_asset_categories')->where('id', $libre)->count(), 'El rubro sin bienes desaparece.');
    }

    /**
     * Un dueño no ve ni toca los rubros de otro: el listado de uno no trae los del otro y editar o borrar un rubro
     * ajeno no lo cambia.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_los_rubros_son_de_cada_duenio()
    {
        $this->dar_extension_bienes();

        $ajeno = $this->otro_duenio_con_rubro();

        $propios = $this->rubros_por_endpoint();

        $this->assertArrayNotHasKey('Rubro ajeno', $propios, 'El listado no trae rubros de otro dueño.');

        $this->putJson('api/fixed-assets/categories/'.$ajeno['rubro_id'], ['name' => 'Pisado', 'default_useful_life_months' => 1]);
        $this->deleteJson('api/fixed-assets/categories/'.$ajeno['rubro_id']);

        $fila = DB::table('fixed_asset_categories')->where('id', $ajeno['rubro_id'])->first();

        $this->assertNotNull($fila, 'El rubro ajeno sigue existiendo.');
        $this->assertSame('Rubro ajeno', $fila->name, 'El rubro ajeno no se edita.');
    }

    /**
     * CA2: el alta valida del escenario base devuelve 201 con el modelo y la cuota mensual de 20.000, y guarda la
     * fila con todos sus datos.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_alta_valida()
    {
        $this->dar_extension_bienes();

        $rubro = $this->rubro_id('Maquinarias y equipos');

        $respuesta = $this->postJson('api/fixed-assets', $this->datos_de_bien(['identification' => 'FZ-0001', 'notes' => 'Camara 2']));

        $respuesta->assertStatus(201);

        $this->assertEqualsWithDelta(20000, (float) $respuesta->json('model.monthly_amount'), self::DELTA, 'La cuota mensual es 1.200.000 / 60.');
        $this->assertSame('Freezer horizontal', $respuesta->json('model.name'));

        $fila = DB::table('fixed_assets')->where('id', (int) $respuesta->json('model.id'))->first();

        $this->assertNotNull($fila, 'El alta guarda el bien.');
        $this->assertEquals($this->usuario()->id, (int) $fila->user_id);
        $this->assertSame($rubro, (int) $fila->fixed_asset_category_id);
        $this->assertSame('Freezer horizontal', $fila->name);
        $this->assertSame('FZ-0001', $fila->identification);
        $this->assertSame('2027-01-01', $this->dia($fila->acquired_at));
        $this->assertEqualsWithDelta(1200000, (float) $fila->origin_value, self::DELTA);
        $this->assertSame(60, (int) $fila->useful_life_months);
        $this->assertEqualsWithDelta(0, (float) $fila->residual_value, self::DELTA);
        $this->assertSame('linear', $fila->method, 'El metodo por defecto es lineal.');
        $this->assertNull($fila->disposed_at, 'Un bien nuevo no esta dado de baja.');
        $this->assertSame('Camara 2', $fila->notes);

        $this->assertSame(0, DB::table('fixed_asset_depreciations')->where('user_id', $this->usuario()->id)->count(), 'El alta no crea cuotas: las crea el comando.');
    }

    /**
     * Casos de validacion del alta: [descripcion, cambios al cuerpo base, texto exacto del 422].
     *
     * @return array
     */
    public function casos_de_validacion()
    {
        return [
            'sin nombre'               => [['name' => ''], 'Poné el nombre del bien.'],
            'nombre en blanco'         => [['name' => '   '], 'Poné el nombre del bien.'],
            'sin rubro'                => [['fixed_asset_category_id' => null], 'Elegí el rubro.'],
            'sin fecha de alta'        => [['acquired_at' => null], 'Poné la fecha de alta.'],
            'origen en cero'           => [['origin_value' => 0], 'El valor de origen tiene que ser mayor a cero.'],
            'origen negativo'          => [['origin_value' => -500], 'El valor de origen tiene que ser mayor a cero.'],
            'vida de cero meses'       => [['useful_life_months' => 0], 'La vida útil tiene que ser de al menos 1 mes.'],
            'vida con decimales'       => [['useful_life_months' => 12.5], 'La vida útil tiene que ser de al menos 1 mes.'],
            'residual negativo'        => [['residual_value' => -1], 'El valor residual tiene que ser menor al valor de origen.'],
            'residual igual al origen' => [['residual_value' => 1200000], 'El valor residual tiene que ser menor al valor de origen.'],
            'residual mayor al origen' => [['residual_value' => 1500000], 'El valor residual tiene que ser menor al valor de origen.'],
        ];
    }

    /**
     * CA2: cada dato invalido es 422 con el texto exacto y no guarda nada.
     *
     * @dataProvider casos_de_validacion
     * @group bienes-de-uso
     * @test
     *
     * @param array $cambios
     * @param string $mensaje
     * @return void
     */
    public function test_validaciones_con_texto_exacto($cambios, $mensaje)
    {
        $this->dar_extension_bienes();

        $cuerpo = $this->datos_de_bien($cambios);

        $antes = $this->foto_de_bienes();

        $respuesta = $this->postJson('api/fixed-assets', $cuerpo);

        $respuesta->assertStatus(422);
        $this->assertSame($mensaje, $respuesta->json('message'));
        $this->assertEquals($antes, $this->foto_de_bienes(), 'El 422 no guarda nada.');
    }

    /**
     * CA2: un rubro de OTRO dueño tambien es "Elegí el rubro." y no guarda nada.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_rubro_de_otro_duenio_es_invalido()
    {
        $this->dar_extension_bienes();

        $ajeno = $this->otro_duenio_con_rubro();

        $antes = $this->foto_de_bienes();

        $respuesta = $this->postJson('api/fixed-assets', $this->datos_de_bien(['fixed_asset_category_id' => $ajeno['rubro_id']]));

        $respuesta->assertStatus(422);
        $this->assertSame('Elegí el rubro.', $respuesta->json('message'));
        $this->assertEquals($antes, $this->foto_de_bienes(), 'El 422 no guarda nada.');
    }

    /**
     * CA2: con varios datos invalidos a la vez el mensaje es el del primero en el orden del formulario (nombre,
     * rubro, fecha, origen, vida, residual): el mismo orden que usa la SPA.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_con_varios_errores_gana_el_primero_del_formulario()
    {
        $this->dar_extension_bienes();

        $respuesta = $this->postJson('api/fixed-assets', $this->datos_de_bien([
            'origin_value'       => 0,
            'useful_life_months' => 0,
            'residual_value'     => -5,
            'acquired_at'        => null,
        ]));

        $respuesta->assertStatus(422);
        $this->assertSame('Poné la fecha de alta.', $respuesta->json('message'));
    }
}
