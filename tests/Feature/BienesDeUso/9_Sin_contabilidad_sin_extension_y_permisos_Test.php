<?php

namespace Tests\Feature\BienesDeUso;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

/**
 * Bienes de uso (d2), CA13 a CA15 - funciona sin contabilidad (sin escribir una fila contable), no existe para quien
 * no tiene la extension (endpoints 403, comando sin cuotas ajenas, ni agendado), y los permisos de empleado
 * `bienes_uso.index` / `bienes_uso.editar`.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Sin_contabilidad_sin_extension_y_permisos_Test extends BienesDeUsoTestCase
{
    /** Mensaje del 403 de un empleado sin `bienes_uso.index`. */
    const MENSAJE_SIN_PERMISO = 'No tenés permiso para ver los bienes de uso';

    /**
     * Cantidad de filas contables que hay hoy (los eventos de la bandeja y los asientos).
     *
     * @return array
     */
    protected function foto_contable()
    {
        return [
            'eventos'  => DB::table('accounting_events')->count(),
            'asientos' => DB::table('journal_entries')->count(),
            'lineas'   => DB::table('journal_entry_lines')->count(),
        ];
    }

    /**
     * Reconstruye el programador de tareas con el estado actual de las extensiones y devuelve los eventos.
     *
     * @return array  Eventos programados.
     */
    protected function eventos_programados()
    {
        $kernel = app(\Illuminate\Contracts\Console\Kernel::class);

        $metodo = new \ReflectionMethod($kernel, 'defineConsoleSchedule');
        $metodo->setAccessible(true);
        $metodo->invoke($kernel);

        return app(Schedule::class)->events();
    }

    /**
     * CA13: un dueño con bienes de uso y SIN contabilidad hace alta, comando (12 cuotas, 240.000) y listado al
     * 31/12/2027 (valor residual 960.000) con los numeros de siempre, y no queda ni una fila nueva en
     * `accounting_events`, `journal_entries` ni `journal_entry_lines`.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_sin_contabilidad_comando_y_listado()
    {
        $this->quitar_extension_contabilidad();
        $this->dar_extension_bienes();
        $this->mover_reloj('2028-01-01');

        $antes = $this->foto_contable();

        $bien = $this->crear_bien();

        $this->assertSame(0, $this->amortizar());
        $this->procesar();

        $this->assertCount(12, $this->cuotas_de($bien['id']));
        $this->assertEqualsWithDelta(240000, $this->suma_de_cuotas($bien['id']), self::DELTA);

        $lista = $this->getJson('api/fixed-assets?date=2027-12-31')->assertStatus(200)->json();

        $renglon = null;

        foreach ($lista['models'] as $fila) {

            if ((int) $fila['id'] === (int) $bien['id']) {
                $renglon = $fila;
            }
        }

        $this->assertNotNull($renglon);
        $this->assertEqualsWithDelta(960000, (float) $renglon['book_value'], self::DELTA, 'Valor residual al 31/12/2027.');

        $this->assertEquals($antes, $this->foto_contable(), 'Sin contabilidad no se escribe ninguna fila contable.');
    }

    /**
     * CA13: la baja de un bien sin contabilidad usa los mismos numeros (vista previa -80.000) y tampoco escribe filas
     * contables.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_sin_contabilidad_baja()
    {
        $this->quitar_extension_contabilidad();
        $this->dar_extension_bienes();
        $this->mover_reloj('2027-07-15');

        $bien = $this->crear_bien();

        $this->amortizar();

        $this->assertCount(6, $this->cuotas_de($bien['id']));

        $antes = $this->foto_contable();

        $preview = $this->getJson('api/fixed-assets/'.$bien['id'].'/disposal-preview?date=2027-07-15&type=sale&price=1000000')->assertStatus(200);

        $this->assertEqualsWithDelta(-80000, (float) $preview->json('result'), self::DELTA);

        $this->postJson('api/fixed-assets/'.$bien['id'].'/dispose', ['date' => '2027-07-15', 'type' => 'sale', 'price' => 1000000])->assertStatus(200);

        $this->procesar();

        $this->assertSame('2027-07-15', $this->dia(DB::table('fixed_assets')->where('id', $bien['id'])->value('disposed_at')));
        $this->assertEquals($antes, $this->foto_contable(), 'Sin contabilidad la baja no escribe ninguna fila contable.');
    }

    /**
     * CA14: sin la extension todos los endpoints `fixed-assets*` contestan 403 (con ids que existen, para que el 403
     * no se confunda con un 404).
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_403_sin_extension()
    {
        $this->dar_extension_bienes();

        $bien = $this->crear_bien();
        $rubro = $bien['fixed_asset_category_id'];

        $this->quitar_extension_bienes();

        $endpoints = [
            ['GET',    'fixed-assets?date=2027-12-31'],
            ['POST',   'fixed-assets'],
            ['GET',    'fixed-assets/'.$bien['id']],
            ['PUT',    'fixed-assets/'.$bien['id']],
            ['DELETE', 'fixed-assets/'.$bien['id']],
            ['GET',    'fixed-assets/'.$bien['id'].'/disposal-preview?date=2027-07-15&type=write_off'],
            ['POST',   'fixed-assets/'.$bien['id'].'/dispose'],
            ['POST',   'fixed-assets/'.$bien['id'].'/undo-disposal'],
            ['POST',   'fixed-assets/depreciate'],
            ['GET',    'fixed-assets/settings'],
            ['PUT',    'fixed-assets/settings'],
            ['GET',    'fixed-assets/categories'],
            ['POST',   'fixed-assets/categories'],
            ['PUT',    'fixed-assets/categories/'.$rubro],
            ['DELETE', 'fixed-assets/categories/'.$rubro],
        ];

        foreach ($endpoints as $endpoint) {

            $respuesta = $this->json($endpoint[0], 'api/'.$endpoint[1], []);

            $this->assertSame(403, $respuesta->getStatusCode(), $endpoint[0].' '.$endpoint[1].' sin la extension tiene que dar 403.');
        }

        $this->assertSame(1, DB::table('fixed_assets')->where('id', $bien['id'])->count(), 'Los 403 no tocan nada.');
    }

    /**
     * CA14: el comando amortiza solo a los dueños con la extension: con un dueño A con extension y un dueño B sin
     * ella (con un bien cargado a mano en la base), A tiene sus cuotas y B ninguna, con o sin `--user_id`.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_comando_solo_con_extension()
    {
        $this->dar_extension_bienes();
        $this->mover_reloj('2027-02-01');

        $bien_a = $this->crear_bien();

        $ajeno = $this->otro_duenio_con_rubro();

        $this->olvidar_el_gate_de_bienes();

        DB::table('fixed_assets')->insert([
            'user_id'                 => $ajeno['user']->id,
            'fixed_asset_category_id' => $ajeno['rubro_id'],
            'name'                    => 'Bien del dueño B',
            'acquired_at'             => '2027-01-01',
            'origin_value'            => 1200000,
            'useful_life_months'      => 60,
            'residual_value'          => 0,
            'method'                  => 'linear',
            'created_at'              => \Carbon\Carbon::now(),
            'updated_at'              => \Carbon\Carbon::now(),
        ]);

        $this->assertSame(0, $this->amortizar());

        $this->assertCount(1, $this->cuotas_de($bien_a['id']), 'El dueño con la extension se amortiza.');
        $this->assertStringContainsString('owner='.$this->usuario()->id.' ', $this->salida_del_comando);
        $this->assertStringNotContainsString('owner='.$ajeno['user']->id.' ', $this->salida_del_comando, 'El dueño sin la extension no figura.');

        $this->amortizar(null, $ajeno['user']->id);

        $this->assertEquals(
            ['bienes' => 1, 'cuotas' => 0, 'corridas' => 0],
            $this->foto_de_bienes($ajeno['user']->id),
            'Ni con --user_id se le crean cuotas o corridas al dueño sin la extension.'
        );
    }

    /**
     * CA14: sin la extension el comando no esta agendado; con ella se agenda el 1 de cada mes a las 04:40.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_schedule()
    {

        $this->quitar_extension_bienes();

        $comandos = [];

        foreach ($this->eventos_programados() as $evento) {
            $comandos[] = (string) $evento->command;
        }

        $this->assertNotEmpty($comandos, 'Precondicion: el programador tiene tareas.');

        foreach ($comandos as $comando) {
            $this->assertStringNotContainsString('bienes-uso:', $comando, 'Sin la extension no se agenda ningun comando de bienes de uso.');
        }

        $this->dar_extension_bienes();

        $expresion = null;

        foreach ($this->eventos_programados() as $evento) {

            if (strpos((string) $evento->command, 'bienes-uso:amortizar') !== false) {
                $expresion = $evento->expression;
            }
        }

        $this->assertNotNull($expresion, 'Con la extension el comando esta agendado.');
        $this->assertSame('40 4 1 * *', $expresion, 'El 1 de cada mes a las 04:40.');
    }

    /**
     * CA15: un empleado sin `bienes_uso.index` recibe 403 con el mensaje exacto en el listado; con solo `index` lee
     * (listado, detalle, rubros, configuracion) pero toda escritura es 403 y no cambia nada; con `index` y `editar`
     * escribe.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_permisos()
    {
        $this->dar_extension_bienes();
        $this->mover_reloj('2027-02-15');

        $bien = $this->crear_bien();
        $rubro = (int) $bien['fixed_asset_category_id'];

        $foto = $this->foto_de_bienes();

        /* Sin ningun permiso. */
        $this->actuar_como($this->crear_empleado([]));

        $sin_permiso = $this->getJson('api/fixed-assets?date=2027-01-31');

        $sin_permiso->assertStatus(403);
        $this->assertSame(self::MENSAJE_SIN_PERMISO, $sin_permiso->json('message'));
        $this->getJson('api/fixed-assets/'.$bien['id'])->assertStatus(403);
        $this->getJson('api/fixed-assets/categories')->assertStatus(403);

        /* Solo lectura. */
        $this->volver_al_duenio();
        $this->actuar_como($this->crear_empleado(['bienes_uso.index']));

        $this->getJson('api/fixed-assets?date=2027-01-31')->assertStatus(200);
        $this->getJson('api/fixed-assets/'.$bien['id'])->assertStatus(200);
        $this->getJson('api/fixed-assets/categories')->assertStatus(200);
        $this->getJson('api/fixed-assets/settings')->assertStatus(200);
        $this->getJson('api/fixed-assets/'.$bien['id'].'/disposal-preview?date=2027-02-15&type=write_off')->assertStatus(200);

        $escrituras = [
            ['POST',   'fixed-assets',                                  $this->datos_de_bien(['name' => 'Intruso'])],
            ['PUT',    'fixed-assets/'.$bien['id'],                      $this->datos_de_bien(['name' => 'Pisado'])],
            ['DELETE', 'fixed-assets/'.$bien['id'],                      []],
            ['POST',   'fixed-assets/'.$bien['id'].'/dispose',           ['date' => '2027-02-15', 'type' => 'write_off']],
            ['POST',   'fixed-assets/'.$bien['id'].'/undo-disposal',     []],
            ['POST',   'fixed-assets/depreciate',                       ['period' => '2027-01']],
            ['PUT',    'fixed-assets/settings',                         ['frequency' => 'annual']],
            ['POST',   'fixed-assets/categories',                       ['name' => 'Intruso', 'default_useful_life_months' => 12]],
            ['PUT',    'fixed-assets/categories/'.$rubro,                ['name' => 'Pisado', 'default_useful_life_months' => 12]],
            ['DELETE', 'fixed-assets/categories/'.$rubro,                []],
        ];

        foreach ($escrituras as $escritura) {

            $respuesta = $this->json($escritura[0], 'api/'.$escritura[1], $escritura[2]);

            $this->assertSame(403, $respuesta->getStatusCode(), $escritura[0].' '.$escritura[1].' sin `editar` tiene que dar 403.');
        }

        $this->volver_al_duenio();

        $this->assertEquals($foto, $this->foto_de_bienes(), 'Los 403 no escribieron nada.');
        $this->assertSame('Freezer horizontal', DB::table('fixed_assets')->where('id', $bien['id'])->value('name'));
        $this->assertSame(1, DB::table('fixed_asset_categories')->where('id', $rubro)->count());
        $this->assertSame('monthly', $this->getJson('api/fixed-assets/settings')->json('model.frequency'));

        /* Con editar. */
        $this->actuar_como($this->crear_empleado(['bienes_uso.index', 'bienes_uso.editar']));

        $alta = $this->postJson('api/fixed-assets', $this->datos_de_bien(['name' => 'Cargado por el empleado']));

        $alta->assertStatus(201);
        $this->postJson('api/fixed-assets/depreciate', ['period' => '2027-01'])->assertStatus(200);

        $this->volver_al_duenio();

        $this->assertSame(2, DB::table('fixed_assets')->where('user_id', $this->usuario()->id)->count(), 'El empleado con `editar` carga bienes para el dueño.');
        $this->assertGreaterThan(0, DB::table('fixed_asset_depreciations')->where('user_id', $this->usuario()->id)->count(), 'Y amortiza.');
    }
}
