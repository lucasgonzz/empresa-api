<?php

namespace Tests\Feature\Puntos;

use App\Models\SistemaDePuntos;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Archivo 23 — CA1: la CONFIGURACIÓN del filtro por medio de pago en el ABM de programas.
 *
 * El filtro viene apagado por defecto, en programas nuevos y en los que ya existían. Con el filtro
 * prendido el programa guarda una lista de medios elegidos y, por cada uno, una tasa propia
 * (`pivot.puntos_por_tramo`, en puntos por tramo absolutos) o ninguna ("la tasa del programa").
 *
 * Dos reglas de compatibilidad hacia atrás pesan tanto como el guardado:
 *
 *   - Las claves nuevas son OPCIONALES. La SPA vieja postea el modelo entero SIN ellas, y un PUT
 *     sin las claves no puede apagar el filtro ni borrar los medios (ausente = conservá).
 *   - Una clave PRESENTE manda: un array vacío reemplaza la lista, y apagar el filtro no borra ni
 *     los medios ni la fecha `filtro_medio_de_pago_desde` (no-null = "este programa usó alguna
 *     vez el filtro", que es el gate barato de toda lectura de reglas).
 *
 * El servidor valida la configuración aunque la SPA también lo haga: decide plata y lo puede
 * llamar cualquier cliente del endpoint (razón fuerte documentada en el PLAN §2.1).
 */
class Configuracion_por_medio_de_pago_Test extends PuntosPorMedioDePagoTestCase
{
    /**
     * Un programa creado por el ABM sin ninguna de las claves nuevas arranca con el filtro
     * apagado, sin fecha de uso y sin medios.
     *
     * @group puntos
     * @test
     */
    public function test_un_programa_nuevo_arranca_con_el_filtro_apagado_y_sin_medios()
    {
        $this->dar_extencion();

        // Sin `$filtrar` ni `$medios`: es el cuerpo de la SPA anterior.
        $sistema = $this->crear_programa_por_el_abm();

        $fila = $this->fila_del_programa($sistema->id);

        $this->assertArrayHasKey(
            'filtrar_por_medio_de_pago',
            $fila,
            'La tabla sistemas_de_puntos no tiene la columna filtrar_por_medio_de_pago.'
        );
        $this->assertArrayHasKey(
            'filtro_medio_de_pago_desde',
            $fila,
            'La tabla sistemas_de_puntos no tiene la columna filtro_medio_de_pago_desde.'
        );
        $this->assertEquals(0, (int) $fila['filtrar_por_medio_de_pago'], 'El filtro tiene que venir apagado por defecto.');
        $this->assertNull($fila['filtro_medio_de_pago_desde'], 'Un programa que nunca prendió el filtro no tiene fecha de uso.');
        $this->assertSame([], $this->medios_guardados($sistema->id), 'Un programa nuevo no tiene medios elegidos.');

        // Y lo mismo se ve por la lectura del ABM, que es lo que consume la SPA.
        $lectura = json_decode($this->getJson('api/sistema-de-puntos/'.$sistema->id)->assertStatus(200)->getContent(), true);

        $this->assertArrayHasKey('filtrar_por_medio_de_pago', $lectura['model']);
        $this->assertEquals(0, (int) $lectura['model']['filtrar_por_medio_de_pago']);
        $this->assertNull($lectura['model']['filtro_medio_de_pago_desde']);
        $this->assertArrayHasKey('current_acount_payment_methods', $lectura['model']);
        $this->assertSame([], $lectura['model']['current_acount_payment_methods']);
    }

    /**
     * Con el filtro prendido y dos medios (uno con tasa propia y otro con la del programa), la
     * respuesta del alta, la base y la lectura posterior cuentan lo mismo.
     *
     * @group puntos
     * @test
     */
    public function test_guarda_el_filtro_y_los_medios_con_su_tasa_propia_o_la_general()
    {
        $this->dar_extencion();

        $efectivo      = $this->medio(self::EFECTIVO);
        $transferencia = $this->medio(self::TRANSFERENCIA);

        $response = $this->postJson('api/sistema-de-puntos', $this->cuerpo_del_programa(1, [
            [self::EFECTIVO, 2],
            [self::TRANSFERENCIA, null],
        ]));

        $response->assertStatus(201);

        $model = json_decode($response->getContent(), true)['model'];

        $this->assertArrayHasKey('filtrar_por_medio_de_pago', $model, 'El alta no devolvió el filtro: falta la columna nueva.');
        $this->assertEquals(1, (int) $model['filtrar_por_medio_de_pago']);
        $this->assertNotNull(
            $model['filtro_medio_de_pago_desde'],
            'Al prender el filtro el servidor escribe la fecha desde la que rige.'
        );

        // La respuesta trae los dos medios con su pivot: 2.00 para Efectivo, null para la tasa del programa.
        $this->assertArrayHasKey('current_acount_payment_methods', $model);
        $this->assertCount(2, $model['current_acount_payment_methods']);

        $por_id = [];

        foreach ($model['current_acount_payment_methods'] as $medio) {
            $por_id[(int) $medio['id']] = $medio;
        }

        $this->assertArrayHasKey($efectivo->id, $por_id);
        $this->assertArrayHasKey($transferencia->id, $por_id);
        $this->assertEqualsWithDelta(2, (float) $por_id[$efectivo->id]['pivot']['puntos_por_tramo'], self::DELTA);
        $this->assertNull($por_id[$transferencia->id]['pivot']['puntos_por_tramo'], 'Cadena vacía = la tasa del programa = null.');

        // La fecha es la de ahora (el reloj de este test no está movido).
        $this->assertEqualsWithDelta(
            0,
            Carbon::now()->diffInSeconds(Carbon::parse($model['filtro_medio_de_pago_desde'])),
            120,
            'filtro_medio_de_pago_desde tiene que ser el momento en que se prendió el filtro.'
        );

        // Lo que quedó en la base.
        $this->assertEquals(1, (int) $this->fila_del_programa($model['id'])['filtrar_por_medio_de_pago']);
        $this->assertEquals(
            [$efectivo->id => 2.0, $transferencia->id => null],
            $this->medios_guardados($model['id'])
        );

        // Y la lectura posterior (show) devuelve lo mismo.
        $lectura = json_decode($this->getJson('api/sistema-de-puntos/'.$model['id'])->assertStatus(200)->getContent(), true);

        $this->assertCount(2, $lectura['model']['current_acount_payment_methods']);
    }

    /**
     * La SPA vieja postea el modelo SIN las claves nuevas: un PUT así no apaga el filtro ni borra
     * los medios, ni mueve la fecha desde la que rige.
     *
     * @group puntos
     * @test
     */
    public function test_un_put_sin_las_claves_nuevas_conserva_filtro_y_medios()
    {
        $this->dar_extencion();

        $sistema = $this->programa_de_masquito();

        $antes_fila   = $this->fila_del_programa($sistema->id);
        $antes_medios = $this->medios_guardados($sistema->id);

        $this->assertCount(3, $antes_medios, 'El escenario no arrancó con los tres medios de Masquito.');

        // Cuerpo de la SPA anterior: edita un dato ajeno al filtro (el nombre) y nada más.
        $this->editar_programa_por_el_abm($sistema, null, null, ['nombre' => 'Renombrado por la SPA vieja'])
             ->assertStatus(200);

        $despues_fila = $this->fila_del_programa($sistema->id);

        $this->assertEquals('Renombrado por la SPA vieja', $despues_fila['nombre'], 'El PUT no se aplicó: el test no mide lo que dice medir.');
        $this->assertEquals(1, (int) $despues_fila['filtrar_por_medio_de_pago'], 'Un PUT sin la clave no puede apagar el filtro.');
        $this->assertEquals(
            $antes_fila['filtro_medio_de_pago_desde'],
            $despues_fila['filtro_medio_de_pago_desde'],
            'Un PUT sin la clave no puede mover la fecha desde la que rige el filtro.'
        );
        $this->assertEquals($antes_medios, $this->medios_guardados($sistema->id), 'Un PUT sin la clave no puede tocar los medios.');
    }

    /**
     * Apagar el filtro es sólo eso: los medios elegidos y la fecha `desde` se conservan, así que
     * volver a prenderlo recupera la configuración. Y prenderlo de nuevo reescribe la fecha.
     *
     * @group puntos
     * @test
     */
    public function test_apagar_el_filtro_conserva_los_medios_y_la_fecha_desde()
    {
        $this->dar_extencion();

        $sistema = $this->programa_de_masquito();

        $antes_fila   = $this->fila_del_programa($sistema->id);
        $antes_medios = $this->medios_guardados($sistema->id);

        $this->assertNotNull($antes_fila['filtro_medio_de_pago_desde']);

        // Apagar: sólo la clave del filtro, sin mandar la lista de medios.
        $this->editar_programa_por_el_abm($sistema, 0)->assertStatus(200);

        $apagado = $this->fila_del_programa($sistema->id);

        $this->assertEquals(0, (int) $apagado['filtrar_por_medio_de_pago']);
        $this->assertEquals(
            $antes_fila['filtro_medio_de_pago_desde'],
            $apagado['filtro_medio_de_pago_desde'],
            'Apagar el filtro no borra la fecha: no-null significa "este programa usó el filtro alguna vez".'
        );
        $this->assertEquals($antes_medios, $this->medios_guardados($sistema->id), 'Apagar el filtro no borra los medios elegidos.');

        // Una hora después se vuelve a prender: la fecha se reescribe con el momento de esa vez.
        Carbon::setTestNow(Carbon::now()->addHour());

        $this->editar_programa_por_el_abm($sistema, 1)->assertStatus(200);

        $prendido = $this->fila_del_programa($sistema->id);

        $this->assertEquals(1, (int) $prendido['filtrar_por_medio_de_pago']);
        $this->assertTrue(
            Carbon::parse($prendido['filtro_medio_de_pago_desde'])->gt(Carbon::parse($antes_fila['filtro_medio_de_pago_desde'])->addMinutes(30)),
            'Cada vez que el filtro pasa de apagado a prendido se escribe now() en filtro_medio_de_pago_desde.'
        );
        $this->assertEquals($antes_medios, $this->medios_guardados($sistema->id));
    }

    /**
     * Las especificaciones de configuración inválida (PLAN §2.1): un id que no existe, un id
     * repetido, una fila sin id y tasas ≤ 0 o no numéricas.
     *
     * Cada caso es una lista de filas `[nombre|null, id|null, tasa]`: el nombre se resuelve contra
     * el catálogo dentro del test (un provider no tiene base), y con `nombre` en null se usa el
     * `id` literal (o ninguno).
     *
     * @return array
     */
    public function configuraciones_invalidas()
    {
        return [
            'medio inexistente' => [[
                [null, 999999999, 2],
            ]],
            'medio repetido' => [[
                [self::EFECTIVO, null, 2],
                [self::EFECTIVO, null, 3],
            ]],
            'fila sin id' => [[
                [null, null, 2],
            ]],
            'tasa cero' => [[
                [self::EFECTIVO, null, 0],
            ]],
            'tasa negativa' => [[
                [self::EFECTIVO, null, -1],
            ]],
            'tasa no numerica' => [[
                [self::EFECTIVO, null, 'abc'],
            ]],
        ];
    }

    /**
     * Cualquier configuración inválida se rechaza con 422 `medios_de_pago_invalidos` y SIN escribir
     * nada: ni la fila del programa ni el pivot cambian, y un alta inválida no crea el programa.
     *
     * @dataProvider configuraciones_invalidas
     * @group puntos
     * @test
     *
     * @param  array  $filas  Lista de [nombre|null, id|null, tasa].
     * @return void
     */
    public function test_rechaza_medio_inexistente_repetido_o_tasa_invalida_sin_escribir_nada($filas)
    {
        $this->dar_extencion();

        // El cuerpo inválido, armado con los ids reales del catálogo.
        $medios_invalidos = [];

        foreach ($filas as $fila) {

            $medio = [];

            if (!is_null($fila[0])) {
                $medio['id'] = $this->medio($fila[0])->id;
            } elseif (!is_null($fila[1])) {
                $medio['id'] = $fila[1];
            }

            $medio['pivot'] = ['puntos_por_tramo' => $fila[2]];

            $medios_invalidos[] = $medio;
        }

        // Un programa válido de partida, para comprobar que el PUT inválido no lo toca.
        $sistema = $this->programa_de_masquito();

        $antes_fila   = $this->fila_del_programa($sistema->id);
        $antes_medios = $this->medios_guardados($sistema->id);
        $programas_antes = SistemaDePuntos::where('user_id', $this->comercio()->id)->count();

        // PUT inválido: además de la lista mala cambia el nombre y apaga el filtro, para que si algo
        // se escribiera se note.
        $respuesta = $this->putJson('api/sistema-de-puntos/'.$sistema->id, $this->cuerpo_del_programa(0, null, [
            'nombre'                         => 'No tiene que guardarse',
            'current_acount_payment_methods' => $medios_invalidos,
        ]));

        $respuesta->assertStatus(422);
        $this->assertTrue(
            (bool) json_decode($respuesta->getContent(), true)['medios_de_pago_invalidos'],
            'El 422 tiene que traer medios_de_pago_invalidos:true.'
        );
        $this->assertNotEmpty(json_decode($respuesta->getContent(), true)['message']);

        $this->assertEquals($antes_fila, $this->fila_del_programa($sistema->id), 'El PUT rechazado escribió en la fila del programa.');
        $this->assertEquals($antes_medios, $this->medios_guardados($sistema->id), 'El PUT rechazado tocó el pivot de medios.');

        // POST inválido: tampoco crea el programa.
        $alta = $this->postJson('api/sistema-de-puntos', $this->cuerpo_del_programa(1, null, [
            'nombre'                         => 'Alta que no tiene que existir',
            'current_acount_payment_methods' => $medios_invalidos,
        ]));

        $alta->assertStatus(422);
        $this->assertTrue((bool) json_decode($alta->getContent(), true)['medios_de_pago_invalidos']);
        $this->assertEquals(
            $programas_antes,
            SistemaDePuntos::where('user_id', $this->comercio()->id)->count(),
            'El alta rechazada creó un programa.'
        );
        $this->assertEquals($antes_medios, $this->medios_guardados($sistema->id));
    }

    /**
     * Filtro activo con la lista de medios vacía: se guarda tal cual (no acumula, CA2) y una lista
     * vacía PRESENTE en un PUT reemplaza a la anterior, a diferencia de la clave ausente.
     *
     * @group puntos
     * @test
     */
    public function test_el_filtro_activo_con_la_lista_vacia_se_guarda()
    {
        $this->dar_extencion();

        // Alta con filtro prendido y ningún medio.
        $sistema = $this->crear_programa_por_el_abm(1, []);

        $fila = $this->fila_del_programa($sistema->id);

        $this->assertEquals(1, (int) $fila['filtrar_por_medio_de_pago'], 'El filtro prendido con lista vacía se acepta y se guarda.');
        $this->assertNotNull($fila['filtro_medio_de_pago_desde']);
        $this->assertSame([], $this->medios_guardados($sistema->id));

        // Un programa con medios al que se le manda la lista vacía: queda vacío.
        $otro = $this->programa_de_masquito();

        $this->assertCount(3, $this->medios_guardados($otro->id));

        $this->editar_programa_por_el_abm($otro, 1, [])->assertStatus(200);

        $this->assertSame([], $this->medios_guardados($otro->id), 'Una lista vacía presente tiene que reemplazar a la lista anterior.');
        $this->assertEquals(1, (int) $this->fila_del_programa($otro->id)['filtrar_por_medio_de_pago']);
    }

    /**
     * El esquema nuevo (PLAN §2.1 y §2.2): las columnas y las tablas existen con sus defaults, y un
     * programa que ya existía —creado sin ninguna de las columnas nuevas— lee el filtro en 0.
     *
     * @group puntos
     * @test
     */
    public function test_las_columnas_nuevas_tienen_sus_defaults()
    {
        // Columnas nuevas de sistemas_de_puntos.
        $this->assertTrue(
            Schema::hasColumns('sistemas_de_puntos', ['filtrar_por_medio_de_pago', 'filtro_medio_de_pago_desde']),
            'Faltan las columnas filtrar_por_medio_de_pago / filtro_medio_de_pago_desde en sistemas_de_puntos.'
        );

        $columnas = [];

        foreach (DB::select(
            'SELECT COLUMN_NAME AS nombre, COLUMN_TYPE AS tipo, IS_NULLABLE AS nulo, COLUMN_DEFAULT AS defecto
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            ['sistemas_de_puntos']
        ) as $columna) {
            $columnas[$columna->nombre] = $columna;
        }

        $this->assertEquals('NO', $columnas['filtrar_por_medio_de_pago']->nulo, 'El filtro no puede ser null: apagado = 0.');
        $this->assertEquals(0, (int) $columnas['filtrar_por_medio_de_pago']->defecto, 'El default del filtro es 0 (apagado).');
        $this->assertEquals('YES', $columnas['filtro_medio_de_pago_desde']->nulo, 'La fecha desde es null mientras nadie prendió el filtro.');

        // Pivot programa <-> medio, con la tasa propia nullable.
        $this->assertTrue(
            Schema::hasColumns('current_acount_payment_method_sistema_de_puntos', [
                'sistema_de_puntos_id',
                'current_acount_payment_method_id',
                'puntos_por_tramo',
            ]),
            'Falta la tabla pivot current_acount_payment_method_sistema_de_puntos o alguna de sus columnas.'
        );

        $tasa = DB::selectOne(
            'SELECT COLUMN_TYPE AS tipo, IS_NULLABLE AS nulo FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            ['current_acount_payment_method_sistema_de_puntos', 'puntos_por_tramo']
        );

        $this->assertEquals('decimal(20,2)', $tasa->tipo);
        $this->assertEquals('YES', $tasa->nulo, 'La tasa propia es nullable: null = la tasa del programa.');

        // Regla aplicada por venta (PLAN §2.2), con una fila como máximo por venta.
        $this->assertTrue(
            Schema::hasColumns('puntos_reglas_de_venta', [
                'user_id',
                'sale_id',
                'sistema_de_puntos_id',
                'puntos_cada',
                'puntos_por_tramo',
                'medios',
                'porciones',
                'cobro_current_acount_id',
            ]),
            'Falta la tabla puntos_reglas_de_venta o alguna de sus columnas.'
        );

        $unique_por_venta = DB::select(
            'SHOW INDEX FROM puntos_reglas_de_venta WHERE Column_name = ? AND Non_unique = 0',
            ['sale_id']
        );

        $this->assertNotEmpty($unique_por_venta, 'puntos_reglas_de_venta tiene que tener un unique sobre sale_id.');

        // Un programa "existente": se inserta SIN mencionar las columnas nuevas, como los de hoy.
        $id = DB::table('sistemas_de_puntos')->insertGetId([
            'user_id'           => $this->comercio()->id,
            'nombre'            => 'Programa existente',
            'activo'            => 0,
            'puntos_cada'       => 1000,
            'puntos_por_tramo'  => 1,
            'valor_punto'       => 10,
            'vencimiento_meses' => 12,
            'minimo_canje'      => 500,
            'tope_porcentaje'   => 20,
            'created_at'        => Carbon::now(),
            'updated_at'        => Carbon::now(),
        ]);

        $fila = $this->fila_del_programa($id);

        $this->assertEquals(0, (int) $fila['filtrar_por_medio_de_pago'], 'Un programa existente lee el filtro apagado.');
        $this->assertNull($fila['filtro_medio_de_pago_desde']);
    }
}
