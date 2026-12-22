<?php

namespace Tests\Feature\Horarios;

use App\Models\BusinessHoursConfig;
use App\Models\User;
use App\Services\BusinessHoursReader;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Misión agente-empleados-horario-laboral (22/12/2026) — CA12, CA13 y CA14: el negocio carga sus horarios desde
 * el sistema (`GET|PUT api/business-hours`).
 *
 * CA12 usa `tests/Fixtures/horarios/semana_resuelta.json`, idéntico byte a byte al de admin-api. PHP 7.4.
 *
 * @group horarios
 * @group agente-horario-laboral
 */
class Horarios_desde_el_sistema_Test extends EmpresaTestCase
{
    /** Zona horaria del negocio. */
    const TZ = 'America/Argentina/Buenos_Aires';

    /** Ruta del contrato C3. */
    const RUTA = 'api/business-hours';

    /** @var \App\Models\User */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2027-01-04 10:00:00', self::TZ));

        /* El admin sin configurar: guardar no depende de él. */
        config(['services.admin_api.url' => null, 'services.admin_api.inbound_key' => null]);
        Http::fake(['*' => Http::response(['error' => 'sin red en los tests'], 500)]);

        $this->comercio = User::create([
            'name'     => 'Comercio con horarios',
            'email'    => 'hl-abm-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        $this->como($this->comercio);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * CA13: el dueño y un `admin_access` guardan; un empleado común lee y al guardar recibe 403.
     *
     * @return void
     */
    public function test_guardar_y_leer()
    {
        /* Sin nada cargado. */
        $vacio = $this->getJson(self::RUTA)->assertStatus(200);

        $this->assertFalse($vacio->json('hay_dato'));
        $this->assertTrue($vacio->json('puede_editar'));
        $this->assertCount(7, $vacio->json('semana'));
        $this->assertSame([], $vacio->json('dias'));
        $this->assertSame(self::TZ, $vacio->json('timezone'));
        $this->assertContains('todos', array_column($vacio->json('day_keys'), 'key'));
        $this->assertContains('lunes', array_column($vacio->json('day_keys'), 'key'));

        /* El dueño guarda el lunes con dos rangos. */
        $rangos = [['desde' => '08:00', 'hasta' => '13:00'], ['desde' => '16:00', 'hasta' => '20:00']];

        $guardado = $this->putJson(self::RUTA, ['dias' => [['dia' => 'lunes', 'rangos' => $rangos]]])->assertStatus(200);

        $lunes = $this->dia_de($guardado->json('semana'), 1);

        $this->assertEquals($rangos, $lunes['rangos']);
        $this->assertSame('20:00', $lunes['cierre']);
        $this->assertTrue($guardado->json('hay_dato'));
        $this->assertSame('lunes', $guardado->json('dias.0.dia'));
        $this->assertSame('Lunes', $guardado->json('dias.0.dia_label'));
        $this->assertEquals($rangos, $guardado->json('dias.0.rangos'));

        /* El lector lo usa en el acto. */
        $this->assertSame('20:00', BusinessHoursReader::for_user($this->comercio->id)->dia(1)['cierre']);

        $fila = $this->fila();

        $this->assertSame(1, (int) $fila->getAttribute('pendiente_admin'), 'La edición queda pendiente de ir al admin.');
        $this->assertNotNull($fila->getAttribute('editado_en'));

        /* Dos guardados en el mismo segundo: el segundo queda con una fecha posterior. */
        $primera = Carbon::parse((string) $fila->getAttribute('editado_en'));

        $this->putJson(self::RUTA, ['dias' => [['dia' => 'lunes', 'rangos' => $rangos]]])->assertStatus(200);

        $this->assertTrue(Carbon::parse((string) $this->fila()->getAttribute('editado_en'))->greaterThan($primera));

        /* Un encargado con admin_access también guarda, sobre el horario del dueño. */
        $this->como($this->empleado(1));

        $this->getJson(self::RUTA)->assertStatus(200)->assertJsonPath('puede_editar', true);
        $this->putJson(self::RUTA, ['dias' => [['dia' => 'lunes', 'rangos' => $rangos], ['dia' => 'domingo', 'rangos' => []]]])
            ->assertStatus(200);

        $this->assertFalse($this->dia_de($this->fila()->semana, 0)['abierto'], 'Día sin rangos = cerrado.');

        /* Un empleado común lee y no guarda. */
        $antes = $this->fila()->toArray();
        $this->como($this->empleado(0));

        $lectura = $this->getJson(self::RUTA)->assertStatus(200);

        $this->assertFalse($lectura->json('puede_editar'));
        $this->assertSame('20:00', $this->dia_de($lectura->json('semana'), 1)['cierre']);

        $rechazo = $this->putJson(self::RUTA, ['dias' => []])->assertStatus(403);

        $this->assertNotEmpty($rechazo->json('message'));
        $this->assertEquals($antes, $this->fila()->toArray());

        /* Sin días = sin horarios, no «cerrado». */
        $this->como($this->comercio);
        $this->putJson(self::RUTA, ['dias' => []])->assertStatus(200)->assertJsonPath('hay_dato', false);
        $this->assertNull(BusinessHoursReader::for_user($this->comercio->id)->dia(1)['abierto']);

        Http::assertNothingSent();
    }

    /**
     * CA14: 422 con mensaje legible y sin escribir nada; rangos que se tocan son válidos.
     *
     * @return void
     */
    public function test_validaciones()
    {
        $this->putJson(self::RUTA, ['dias' => [$this->lunes([['08:00', '12:00']])]])->assertStatus(200);
        $antes = $this->fila()->toArray();

        $casos = [
            'día repetido'          => [$this->lunes([['08:00', '12:00']]), $this->lunes([['14:00', '18:00']])],
            'día inexistente'       => [['dia' => 'feriado', 'rangos' => [['desde' => '08:00', 'hasta' => '12:00']]]],
            'hora inválida'         => [$this->lunes([['25:00', '26:00']])],
            'hora que no es hora'   => [$this->lunes([['ocho', '12:00']])],
            'cierre igual'          => [$this->lunes([['13:00', '13:00']])],
            'cierre anterior'       => [$this->lunes([['13:00', '09:00']])],
            'rangos superpuestos'   => [$this->lunes([['09:00', '13:00'], ['12:00', '16:00']])],
        ];

        foreach ($casos as $caso => $dias) {
            $respuesta = $this->putJson(self::RUTA, ['dias' => $dias]);

            $respuesta->assertStatus(422);
            $this->assertNotEmpty($respuesta->json('message'), $caso);
            $this->assertEquals($antes, $this->fila()->toArray(), $caso . ': no se escribe nada.');
        }

        $this->putJson(self::RUTA, ['dias' => [$this->lunes([['09:00', '13:00'], ['13:00', '16:00']])]])->assertStatus(200);
    }

    /**
     * CA12: cada caso del archivo compartido da la misma `semana` que en el admin.
     *
     * @return void
     */
    public function test_paridad_con_el_admin()
    {
        $archivo = base_path('tests/Fixtures/horarios/semana_resuelta.json');

        $this->assertFileExists($archivo);

        $fixture = json_decode(file_get_contents($archivo), true);

        $this->assertNotEmpty($fixture['casos']);

        foreach ($fixture['casos'] as $caso) {
            $respuesta = $this->putJson(self::RUTA, ['dias' => $caso['dias']])->assertStatus(200);

            /* assertSame con las claves ordenadas: assertEquals daría por iguales null y false. */
            $this->assertSame($this->ordenado($caso['semana']), $this->ordenado($respuesta->json('semana')), $caso['nombre']);

            /* Lo guardado, que es lo que lee el agente, contesta lo mismo día por día. */
            $lector = BusinessHoursReader::for_user($this->comercio->id);

            foreach ($caso['semana'] as $dia) {
                $leido = $lector->dia($dia['dia_semana']);

                $this->assertSame($dia['abierto'], $leido['abierto'], $caso['nombre'] . ' ' . $dia['dia']);
                $this->assertSame($dia['cierre'], $leido['cierre'], $caso['nombre'] . ' ' . $dia['dia']);
            }
        }
    }

    /**
     * Ordena las claves de cada objeto (las listas quedan como están).
     *
     * @param  mixed  $valor
     * @return mixed
     */
    protected function ordenado($valor)
    {
        if (!is_array($valor)) {
            return $valor;
        }

        $salida = [];

        foreach ($valor as $clave => $item) {
            $salida[$clave] = $this->ordenado($item);
        }

        ksort($salida);

        return $salida;
    }

    /**
     * @param  array  $semana
     * @param  int  $dow
     * @return array
     */
    protected function dia_de($semana, $dow)
    {
        foreach ($semana as $dia) {
            if ((int) $dia['dia_semana'] === $dow) {
                return $dia;
            }
        }

        $this->fail('La semana no trae el día ' . $dow);
    }

    /**
     * El lunes con los rangos pedidos.
     *
     * @param  array  $pares  Lista de [desde, hasta].
     * @return array
     */
    protected function lunes(array $pares)
    {
        $rangos = [];

        foreach ($pares as $par) {
            $rangos[] = ['desde' => $par[0], 'hasta' => $par[1]];
        }

        return ['dia' => 'lunes', 'rangos' => $rangos];
    }

    /**
     * La fila de horarios del comercio del test.
     *
     * @return \App\Models\BusinessHoursConfig
     */
    protected function fila()
    {
        return BusinessHoursConfig::where('user_id', $this->comercio->id)->firstOrFail();
    }

    /**
     * @param  int  $admin_access
     * @return \App\Models\User
     */
    protected function empleado($admin_access)
    {
        return User::create([
            'name'         => 'Empleado horarios',
            'email'        => 'hl-abm-empleado-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
            'owner_id'     => $this->comercio->id,
            'admin_access' => $admin_access,
        ]);
    }

    /**
     * Autentica a una persona, limpiando el guard que dejó la request anterior.
     *
     * @param  \App\Models\User  $persona
     * @return void
     */
    protected function como(User $persona)
    {
        Auth::forgetGuards();
        Auth::shouldUse('web');

        $this->actingAs($persona, 'web');
    }
}
