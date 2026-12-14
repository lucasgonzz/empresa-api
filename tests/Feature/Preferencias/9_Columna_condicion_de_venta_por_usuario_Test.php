<?php

namespace Tests\Feature\Preferencias;

use App\Models\TableColumnPreference;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Misión soporte-t205-m67 (ticket 205): columna opcional «Condición de venta» en el listado de Ventas.
 *
 * La columna es 100% de la SPA (la API no cambia: las ventas ya traen client_id, omitir_en_cuenta_corriente
 * y save_current_acount), pero el pedido exige tres garantías sobre las PREFERENCIAS de columnas que hoy no
 * tiene ningún test, y que este archivo fija como no-regresión:
 *
 * - La key `condicion_de_venta` se guarda y se devuelve tal cual, junto a `address_id` (Sucursal), cada una
 *   con su propio `visible`: ocultar Sucursal no toca la condición y viceversa.
 * - La preferencia es POR USUARIO: lo que guarda un usuario no cambia la fila de otro (otro empleado del
 *   mismo negocio ni el dueño de otra cuenta).
 * - Un empleado sin fila propia hereda la del dueño (comportamiento existente de
 *   TableColumnPreferenceController::show) y, apenas guarda la suya, deja de heredar.
 *
 * Este test DOCUMENTA comportamiento existente: es esperable que pase en verde antes de la implementación de
 * la SPA. No es una funcionalidad nueva sino la red contra una regresión del mecanismo de preferencias.
 *
 * DatabaseTransactions (no RefreshDatabase): la base de testing está sembrada de antes y un refresh la
 * vaciaría. Cada test crea lo que usa (empleados y filas) y la transacción lo revierte.
 */
class Columna_condicion_de_venta_por_usuario_Test extends TestCase
{
    use DatabaseTransactions;

    /**
     * Modelo cuyo listado gana la columna: las ventas.
     */
    const MODELO = 'sale';

    /**
     * Tabla principal del modelo (la columna vive en el listado de Ventas, no en un ámbito).
     */
    const TIPO = 'table';

    /**
     * Key de la columna nueva.
     */
    const KEY_CONDICION = 'condicion_de_venta';

    /**
     * Key de «Sucursal», que conserva su propia preferencia.
     */
    const KEY_SUCURSAL = 'address_id';

    /**
     * Id de un dueño de OTRA cuenta (no existe como usuario: la tabla de preferencias no tiene clave
     * foránea y alcanza con una fila ajena para comprobar que nadie la pisa).
     */
    const OTRO_DUENIO_ID = 987654;

    /**
     * Dueño de testing (mismo patrón que el resto de Preferencias). Null si la base no lo tiene sembrado.
     *
     * @return \App\Models\User|null
     */
    protected function usuario_de_testing()
    {
        return User::find(500);
    }

    /**
     * Devuelve el dueño 500 ya autenticado, o saltea el test si la base no lo tiene.
     *
     * @return \App\Models\User
     */
    protected function autenticar_dueno()
    {
        $owner = $this->usuario_de_testing();
        if (is_null($owner)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }

        $this->actingAs($owner, 'web');

        return $owner;
    }

    /**
     * Pasa a actuar como otro usuario DENTRO del mismo test. Además de autenticarlo, vacía la sesión y descarta
     * los guards ya resueltos: las rutas van con un guard que recuerda al primer usuario autenticado y, como un
     * test reutiliza la misma aplicación entre pedidos, sin este reinicio el segundo usuario seguiría
     * resolviéndose como el primero (artefacto del test; en producción cada pedido es independiente).
     *
     * @param \App\Models\User $usuario
     * @return void
     */
    protected function cambiar_de_usuario($usuario)
    {
        session()->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($usuario, 'web');
    }

    /**
     * Crea un empleado del negocio 500 (owner_id = 500). Se siembra un empleado, nunca un dueño, así el
     * test no dispara la siembra de datos por defecto de los owners.
     *
     * @param string $clave Texto corto para distinguir al empleado.
     * @return \App\Models\User
     */
    protected function crear_empleado($clave)
    {
        return User::create([
            'name' => 'Empleado ' . $clave,
            'company_name' => 'Columna condicion de venta',
            'email' => 'ccv-' . $clave . '-' . substr(uniqid(), -7) . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => 500,
            'admin_access' => 0,
        ]);
    }

    /**
     * Borra las filas de preferencia de `sale/table` de los usuarios indicados, para que cada test mida lo
     * que quiere y no lo que haya dejado sembrado la base.
     *
     * @param array $user_ids
     * @return void
     */
    protected function limpiar(array $user_ids)
    {
        TableColumnPreference::whereIn('user_id', $user_ids)
            ->where('model_name', self::MODELO)
            ->where('preference_type', self::TIPO)
            ->delete();
    }

    /**
     * Siembra directo en la base la fila de preferencia de un usuario (sin pasar por la API).
     *
     * @param int   $user_id
     * @param array $columns Columnas en el formato que guarda el controlador.
     * @return \App\Models\TableColumnPreference
     */
    protected function sembrar_preferencia($user_id, array $columns)
    {
        return TableColumnPreference::create([
            'user_id' => $user_id,
            'model_name' => self::MODELO,
            'preference_type' => self::TIPO,
            'columns' => $columns,
        ]);
    }

    /**
     * Columnas de una preferencia: Sucursal y Condición de venta con la visibilidad indicada.
     *
     * @param bool $sucursal_visible
     * @param bool $condicion_visible
     * @return array
     */
    protected function columnas($sucursal_visible, $condicion_visible)
    {
        return [
            ['key' => 'num', 'visible' => true, 'order' => 0, 'width' => 100, 'wrap_content' => false],
            ['key' => self::KEY_SUCURSAL, 'visible' => $sucursal_visible, 'order' => 1, 'width' => null, 'wrap_content' => false],
            ['key' => self::KEY_CONDICION, 'visible' => $condicion_visible, 'order' => 2, 'width' => null, 'wrap_content' => false],
        ];
    }

    /**
     * Indexa columnas por su key, para asertar sin depender del orden.
     *
     * @param array $columnas
     * @return array
     */
    protected function por_key(array $columnas)
    {
        $indexadas = [];
        foreach ($columnas as $columna) {
            $indexadas[$columna['key']] = $columna;
        }

        return $indexadas;
    }

    /**
     * Fila de preferencia de un usuario para sale/table, leída fresca de la base.
     *
     * @param int $user_id
     * @return \App\Models\TableColumnPreference|null
     */
    protected function fila_de($user_id)
    {
        return TableColumnPreference::where('user_id', $user_id)
            ->where('model_name', self::MODELO)
            ->where('preference_type', self::TIPO)
            ->first();
    }

    /**
     * @group preferencias
     */
    public function test_la_preferencia_de_condicion_de_venta_es_por_usuario()
    {
        $owner = $this->autenticar_dueno();
        $empleado = $this->crear_empleado('a');

        $this->limpiar([$owner->id, $empleado->id, self::OTRO_DUENIO_ID]);

        // Estado previo ajeno: el empleado ya tiene su fila (condición apagada, sucursal visible) y el dueño
        // de otra cuenta también. Ninguna de las dos debe moverse cuando el dueño 500 guarda la suya.
        $fila_empleado = $this->sembrar_preferencia($empleado->id, $this->columnas(true, false));
        $fila_otro_duenio = $this->sembrar_preferencia(self::OTRO_DUENIO_ID, $this->columnas(true, false));
        $columnas_empleado_antes = $fila_empleado->fresh()->columns;
        $columnas_otro_duenio_antes = $fila_otro_duenio->fresh()->columns;

        // El dueño oculta Sucursal y activa Condición de venta (cada una con su propio valor).
        $this->putJson(
            'api/table-column-preference/'.self::MODELO.'/'.self::TIPO,
            ['columns' => $this->columnas(false, true)]
        )->assertStatus(200);

        // «Recargar»: el GET del mismo usuario devuelve exactamente lo guardado, con las dos keys independientes.
        $get = $this->getJson('api/table-column-preference/'.self::MODELO.'/'.self::TIPO);
        $get->assertStatus(200);
        $devueltas = $this->por_key($get->json('model.columns'));
        $this->assertEqualsCanonicalizing(
            ['num', self::KEY_SUCURSAL, self::KEY_CONDICION],
            array_keys($devueltas),
            'El GET no devolvió las tres columnas que se guardaron'
        );
        $this->assertFalse((bool) $devueltas[self::KEY_SUCURSAL]['visible'], 'Sucursal debía quedar oculta');
        $this->assertTrue((bool) $devueltas[self::KEY_CONDICION]['visible'], 'Condición de venta debía quedar visible');
        $this->assertEquals($owner->id, $get->json('model.user_id'), 'La fila devuelta debe ser la del dueño');

        // La fila del dueño existe una sola vez (updateOrCreate, sin duplicados).
        $this->assertEquals(
            1,
            TableColumnPreference::where('user_id', $owner->id)
                ->where('model_name', self::MODELO)
                ->where('preference_type', self::TIPO)
                ->count()
        );

        // Los otros usuarios quedaron idénticos, campo por campo.
        $this->assertEquals(
            $columnas_empleado_antes,
            $this->fila_de($empleado->id)->columns,
            'La preferencia del empleado cambió cuando el dueño guardó la suya'
        );
        $this->assertEquals(
            $columnas_otro_duenio_antes,
            $this->fila_de(self::OTRO_DUENIO_ID)->columns,
            'La preferencia del dueño de otra cuenta cambió'
        );

        // Y a la inversa: el empleado guarda la suya (condición visible, sucursal visible) y la del dueño no se mueve.
        $columnas_del_duenio = $this->fila_de($owner->id)->columns;
        $this->cambiar_de_usuario($empleado);
        $this->putJson(
            'api/table-column-preference/'.self::MODELO.'/'.self::TIPO,
            ['columns' => $this->columnas(true, true)]
        )->assertStatus(200);

        $this->assertEquals(
            $columnas_del_duenio,
            $this->fila_de($owner->id)->columns,
            'El PUT del empleado pisó la preferencia del dueño'
        );
        $propias = $this->por_key($this->fila_de($empleado->id)->columns);
        $this->assertTrue((bool) $propias[self::KEY_CONDICION]['visible'], 'El empleado debía quedar con la condición visible');
        $this->assertTrue((bool) $propias[self::KEY_SUCURSAL]['visible'], 'El empleado debía quedar con Sucursal visible');
        $this->assertEquals(
            $columnas_otro_duenio_antes,
            $this->fila_de(self::OTRO_DUENIO_ID)->columns,
            'El PUT del empleado cambió la preferencia del dueño de otra cuenta'
        );
    }

    /**
     * @group preferencias
     */
    public function test_el_empleado_sin_fila_propia_hereda_la_del_dueno()
    {
        $owner = $this->autenticar_dueno();
        $empleado = $this->crear_empleado('b');

        $this->limpiar([$owner->id, $empleado->id]);

        // El dueño tiene guardada la condición activa y Sucursal oculta; el empleado no tiene fila propia.
        $this->sembrar_preferencia($owner->id, $this->columnas(false, true));
        $this->assertNull($this->fila_de($empleado->id), 'El empleado no debería tener fila propia todavía');

        // Comportamiento existente que el test fija: sin fila propia, el empleado ve la del dueño.
        $this->cambiar_de_usuario($empleado);
        $heredada = $this->getJson('api/table-column-preference/'.self::MODELO.'/'.self::TIPO);
        $heredada->assertStatus(200);
        $this->assertEquals($owner->id, $heredada->json('model.user_id'), 'Sin fila propia debe devolver la del dueño');
        $por_key = $this->por_key($heredada->json('model.columns'));
        $this->assertTrue((bool) $por_key[self::KEY_CONDICION]['visible'], 'Hereda la condición activa del dueño');
        $this->assertFalse((bool) $por_key[self::KEY_SUCURSAL]['visible'], 'Hereda Sucursal oculta del dueño');

        // Apenas el empleado guarda la suya (condición apagada), deja de heredar: ve la propia y el dueño sigue igual.
        $columnas_del_duenio = $this->fila_de($owner->id)->columns;
        $this->putJson(
            'api/table-column-preference/'.self::MODELO.'/'.self::TIPO,
            ['columns' => $this->columnas(true, false)]
        )->assertStatus(200);

        $propia = $this->getJson('api/table-column-preference/'.self::MODELO.'/'.self::TIPO);
        $this->assertEquals($empleado->id, $propia->json('model.user_id'), 'Con fila propia debe devolver la suya');
        $por_key_propia = $this->por_key($propia->json('model.columns'));
        $this->assertFalse((bool) $por_key_propia[self::KEY_CONDICION]['visible']);
        $this->assertTrue((bool) $por_key_propia[self::KEY_SUCURSAL]['visible']);
        $this->assertEquals($columnas_del_duenio, $this->fila_de($owner->id)->columns, 'La fila del dueño no debe cambiar');
    }
}
