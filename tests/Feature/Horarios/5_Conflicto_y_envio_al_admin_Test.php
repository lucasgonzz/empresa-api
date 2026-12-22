<?php

namespace Tests\Feature\Horarios;

use App\Models\BusinessHoursConfig;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\EmpresaTestCase;

/**
 * Misión agente-empleados-horario-laboral (22/12/2026) — CA15 y CA16: «gana la última edición» en el push del
 * admin (contrato C1 ampliado) y el envío de lo editado en el sistema hacia el admin (contrato C2, comando
 * `horarios:enviar-al-admin`). PHP 7.4.
 *
 * @group horarios
 * @group agente-horario-laboral
 */
class Conflicto_y_envio_al_admin_Test extends EmpresaTestCase
{
    /** Zona horaria del negocio. */
    const TZ = 'America/Argentina/Buenos_Aires';

    /** Clave con la que el admin le pega a empresa. */
    const CLAVE_DE_ENTRADA = 'clave-de-admin-del-test-de-conflicto';

    /** Clave con la que empresa le pega al admin. */
    const CLAVE_DE_SALIDA = 'clave-de-salida-del-test-de-conflicto';

    /** Texto exacto del 409 de C1. */
    const MENSAJE_409 = 'El negocio cargó desde su sistema un horario más nuevo. No se pisó.';

    /** @var int|string Lo que contesta el admin doblado: un status o 'timeout'. */
    protected $respuesta_del_admin = 200;

    /** @var array<int, \Illuminate\Http\Client\Request> Lo que se le mandó al admin doblado. */
    protected $envios = [];

    /** @var \Closure|null Algo que pasa mientras el envío está en el aire. */
    protected $durante_el_envio = null;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2027-01-04 10:00:00', self::TZ));

        BusinessHoursConfig::query()->delete();

        config([
            'services.admin_api.api_key'     => self::CLAVE_DE_ENTRADA,
            'services.admin_api.url'         => 'https://admin.test',
            'services.admin_api.inbound_key' => self::CLAVE_DE_SALIDA,
        ]);

        Http::fake(function ($request) {
            $this->envios[] = $request;

            if (!is_null($this->durante_el_envio)) {
                call_user_func($this->durante_el_envio);
            }

            if ($this->respuesta_del_admin === 'timeout') {
                throw new ConnectionException('timeout de prueba');
            }

            return Http::response(['ok' => $this->respuesta_del_admin === 200], $this->respuesta_del_admin);
        });

        $this->actingAs($this->owner(), 'web');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * CA15: el push del admin sobre un horario editado en el sistema.
     *
     * @return void
     */
    public function test_push_del_admin()
    {
        /* Fila nunca editada en empresa: el contrato viejo funciona como hoy. */
        $this->push('09:00')->assertStatus(200);
        $this->push('10:00')->assertStatus(200);
        $this->assertSame('10:00', $this->desde_del_lunes());

        /* El negocio lo edita a las 10:00. */
        $this->marcar_editado('2027-01-04 10:00:00', 0);

        $conflictos = [
            'sin editado_en'    => null,
            'más viejo'         => '2027-01-04T09:59:59-03:00',
            'ilegible'          => 'no-es-una-fecha',
        ];

        foreach ($conflictos as $caso => $editado_en) {
            $this->marcar_editado('2027-01-04 10:00:00', 0);

            $respuesta = $this->push('11:00', $editado_en);

            $respuesta->assertStatus(409)
                ->assertJsonPath('error', 'horario_mas_nuevo_en_el_sistema')
                ->assertJsonPath('message', self::MENSAJE_409);

            $this->assertTrue(Carbon::parse($respuesta->json('editado_en'))->equalTo(Carbon::parse('2027-01-04 10:00:00', self::TZ)), $caso);
            $this->assertSame('10:00', $this->desde_del_lunes(), $caso . ': el horario queda intacto.');
            $this->assertSame(1, (int) $this->fila()->getAttribute('pendiente_admin'), $caso . ': queda pendiente.');
        }

        /* Empate con envío pendiente: gana empresa. */
        $this->marcar_editado('2027-01-04 10:00:00', 1);
        $this->push('11:00', '2027-01-04T10:00:00-03:00')->assertStatus(409);
        $this->assertSame('10:00', $this->desde_del_lunes());

        /* Empate sin envío pendiente: se aplica. */
        $this->marcar_editado('2027-01-04 10:00:00', 0);
        $this->push('11:00', '2027-01-04T10:00:00-03:00')->assertStatus(200);
        $this->assertSame('11:00', $this->desde_del_lunes());

        /* Más nuevo (en UTC: 14:00Z son las 11:00 del negocio): se aplica y baja el pendiente. */
        $this->marcar_editado('2027-01-04 10:00:00', 1);
        $this->push('12:00', '2027-01-04T14:00:00Z')->assertStatus(200);

        $this->assertSame('12:00', $this->desde_del_lunes());
        $this->assertSame(0, (int) $this->fila()->getAttribute('pendiente_admin'));
        $this->assertSame(
            '2027-01-04 11:00:00',
            (string) DB::table('business_hours_configs')->where('user_id', $this->owner()->id)->value('editado_en'),
            'La fecha se guarda en la zona de la aplicación.'
        );
    }

    /**
     * CA16: el comando manda C2 exacto, baja el pendiente con 200 y 409, y reintenta lo demás.
     *
     * @return void
     */
    public function test_envio_y_reintento()
    {
        $rangos = [['desde' => '08:00', 'hasta' => '13:00'], ['desde' => '16:00', 'hasta' => '20:00']];
        $dias = [['dia' => 'lunes', 'rangos' => $rangos], ['dia' => 'domingo', 'rangos' => []]];

        $this->putJson('api/business-hours', ['dias' => $dias])->assertStatus(200);
        $this->assertSame(0, count($this->envios), 'Guardar no manda nada: el envío es del comando.');

        $editado_en = Carbon::parse((string) $this->fila()->getAttribute('editado_en'), self::TZ);

        $this->enviar();

        $this->assertCount(1, $this->envios);

        $envio = $this->envios[0];
        $cuerpo = json_decode($envio->body(), true);

        $this->assertSame('PUT', $envio->method());
        $this->assertSame('https://admin.test/api/inbound/business-hours', $envio->url());
        $this->assertSame([self::CLAVE_DE_SALIDA], $envio->header('X-Admin-Api-Key'));
        $this->assertEqualsCanonicalizing(['editado_en', 'timezone', 'dias'], array_keys($cuerpo));
        $this->assertSame(self::TZ, $cuerpo['timezone']);
        $this->assertMatchesRegularExpression('/(Z|[+-]\d{2}:\d{2})$/', $cuerpo['editado_en']);
        $this->assertTrue(Carbon::parse($cuerpo['editado_en'])->equalTo($editado_en));
        $this->assertEquals($dias, $cuerpo['dias']);
        $this->assertSame(0, $this->pendiente(), '200 baja el pendiente.');

        /* Sin pendiente no se llama. */
        $this->enviar();
        $this->assertCount(1, $this->envios);

        /* 409: el admin tiene uno más nuevo; se baja el pendiente. */
        $this->marcar_editado('2027-01-04 10:00:00', 1);
        $this->respuesta_del_admin = 409;
        $this->enviar();
        $this->assertCount(2, $this->envios);
        $this->assertSame(0, $this->pendiente(), '409 baja el pendiente.');

        /* Fallas: queda pendiente y el siguiente intento lo envía. */
        foreach ([404, 401, 422, 500, 'timeout'] as $falla) {
            $this->marcar_editado('2027-01-04 10:00:00', 1);

            $this->respuesta_del_admin = $falla;
            $this->enviar();
            $this->assertSame(1, $this->pendiente(), $falla . ': queda pendiente.');

            $antes = count($this->envios);
            $this->respuesta_del_admin = 200;
            $this->enviar();
            $this->assertCount($antes + 1, $this->envios, $falla . ': se reintenta.');
            $this->assertSame(0, $this->pendiente(), $falla);
        }

        /* Una edición hecha durante el envío sigue pendiente. */
        $this->marcar_editado('2027-01-04 10:00:00', 1);
        $this->durante_el_envio = function () {
            $this->marcar_editado('2027-01-04 10:00:05', 1);
        };
        $this->enviar();
        $this->assertSame(1, $this->pendiente(), 'La edición nueva no se pierde.');
        $this->durante_el_envio = null;

        /* Sin URL o sin clave no se llama a nadie. */
        $antes = count($this->envios);

        config(['services.admin_api.url' => null]);
        $this->enviar();

        config(['services.admin_api.url' => 'https://admin.test', 'services.admin_api.inbound_key' => null]);
        $this->enviar();

        $this->assertCount($antes, $this->envios);
        $this->assertSame(1, $this->pendiente());
    }

    /**
     * CA23 (§12, E3): en una base compartida, el push del admin y el envío tocan sólo la fila del dueño de la
     * instancia (`USER_ID`); sin `USER_ID` y con dos dueños no se escribe ni se envía nada.
     *
     * @return void
     */
    public function test_con_dos_duenos_manda_el_de_la_instancia()
    {
        $primero = $this->owner();
        $segundo = User::create([
            'name'     => 'Segundo comercio',
            'email'    => 'hl-segundo-' . uniqid() . '@test.local',
            'password' => 'no-se-usa',
        ]);

        config(['app.USER_ID' => $segundo->id]);

        $this->push('09:00')->assertStatus(200);

        $this->assertSame(
            [(int) $segundo->id],
            array_map('intval', DB::table('business_hours_configs')->pluck('user_id')->all()),
            'El push sólo escribe la fila del segundo.'
        );

        /* El primero también tiene algo pendiente: no se manda, la clave es del segundo. */
        BusinessHoursConfig::create(['user_id' => $primero->id, 'timezone' => self::TZ, 'configurado' => false, 'semana' => [], 'dias_crudos' => []]);
        DB::table('business_hours_configs')->update(['editado_en' => '2027-01-04 10:00:00', 'pendiente_admin' => 1]);

        $this->enviar();

        $this->assertCount(1, $this->envios);
        $this->assertSame('lunes', json_decode($this->envios[0]->body(), true)['dias'][0]['dia']);
        $this->assertSame(
            [(int) $primero->id],
            array_map('intval', DB::table('business_hours_configs')->where('pendiente_admin', 1)->pluck('user_id')->all()),
            'Sólo baja el pendiente del segundo.'
        );

        /* Sin USER_ID y con dos dueños: nada. */
        config(['app.USER_ID' => null]);
        DB::table('business_hours_configs')->update(['pendiente_admin' => 1]);
        $antes = DB::table('business_hours_configs')->orderBy('user_id')->get()->toJson();

        $this->push('11:00', '2027-01-04T12:00:00-03:00')->assertStatus(422);
        $this->enviar();

        $this->assertCount(1, $this->envios);
        $this->assertSame($antes, DB::table('business_hours_configs')->orderBy('user_id')->get()->toJson());
    }

    /**
     * Con algo pendiente y sin dueño de la instancia el comando no envía, pero lo dice en el log, sin repetirlo en
     * cada corrida.
     *
     * @return void
     */
    public function test_sin_dueno_de_la_instancia_avisa_una_vez()
    {
        $this->push('09:00')->assertStatus(200);
        DB::table('business_hours_configs')->update(['editado_en' => '2027-01-04 10:00:00', 'pendiente_admin' => 1]);

        User::create(['name' => 'Otro comercio', 'email' => 'hl-otro-' . uniqid() . '@test.local', 'password' => 'no-se-usa']);
        config(['app.USER_ID' => null]);

        Cache::flush();
        Log::spy();

        $this->enviar();
        $this->enviar();

        $this->assertCount(0, $this->envios);
        Log::shouldHaveReceived('warning')->once();
    }

    /**
     * Corre el comando del envío.
     *
     * @return void
     */
    protected function enviar()
    {
        Artisan::call('horarios:enviar-al-admin');
    }

    /**
     * Owner de la instancia: a él le llega el push del admin.
     *
     * @return \App\Models\User
     */
    protected function owner()
    {
        return BusinessHoursConfig::owner_de_la_instancia();
    }

    /**
     * Push del admin (contrato C1) con el lunes abriendo a la hora pedida.
     *
     * @param  string  $desde
     * @param  string|null  $editado_en  null = el admin viejo, sin la clave.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function push($desde, $editado_en = null)
    {
        $cuerpo = [
            'timezone'       => self::TZ,
            'actualizado_en' => '2027-01-04T10:00:00-03:00',
            'configurado'    => true,
            'semana'         => [[
                'dia_semana' => 1,
                'dia'        => 'lunes',
                'dia_label'  => 'Lunes',
                'abierto'    => true,
                'estado'     => 'con_horario',
                'origen'     => 'dia_propio',
                'rangos'     => [['desde' => $desde, 'hasta' => '18:00']],
                'cierre'     => '18:00',
            ]],
            'dias_crudos'    => [['dia' => 'lunes', 'dia_label' => 'Lunes', 'rangos' => [['desde' => $desde, 'hasta' => '18:00']]]],
        ];

        if (!is_null($editado_en)) {
            $cuerpo['editado_en'] = $editado_en;
        }

        return $this->putJson('api/admin-sync/business-hours', $cuerpo, ['X-Admin-Api-Key' => self::CLAVE_DE_ENTRADA]);
    }

    /**
     * @return \App\Models\BusinessHoursConfig
     */
    protected function fila()
    {
        return BusinessHoursConfig::where('user_id', $this->owner()->id)->firstOrFail();
    }

    /** @return string Hora de apertura guardada para el lunes. */
    protected function desde_del_lunes()
    {
        foreach ($this->fila()->semana as $dia) {
            if ((int) $dia['dia_semana'] === 1) {
                return $dia['rangos'][0]['desde'];
            }
        }

        return '';
    }

    /** @return int */
    protected function pendiente()
    {
        return (int) $this->fila()->getAttribute('pendiente_admin');
    }

    /**
     * Deja la fila como si el negocio la hubiera editado en ese momento.
     *
     * @param  string  $momento  'Y-m-d H:i:s' en la zona de la aplicación.
     * @param  int  $pendiente
     * @return void
     */
    protected function marcar_editado($momento, $pendiente)
    {
        DB::table('business_hours_configs')->where('user_id', $this->owner()->id)->update([
            'editado_en'      => $momento,
            'pendiente_admin' => $pendiente,
        ]);
    }
}
