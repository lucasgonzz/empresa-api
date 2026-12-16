<?php

namespace Tests\Feature\Impresion;

use App\Models\PrintAgent;
use App\Models\PrintJob;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Feature tests del agente de impresion, el reemplazo de QZ Tray.
 *
 * Lo que protege es todo lo que puede fallar EN SILENCIO y terminar en un ticket que sale dos
 * veces, uno que no sale, o uno que sale en la caja de otro comercio:
 *
 * - que el codigo de vinculacion sea de UN SOLO USO y que venza;
 * - que un sondeo repetido no se lleve dos veces el mismo trabajo;
 * - que un equipo no pueda encolar ni cerrar los trabajos de otro comercio;
 * - que sin token no se pueda hacer nada.
 *
 * DatabaseTransactions (no RefreshDatabase): la base de testing esta sembrada de antes y un
 * refresh la vaciaria, rompiendo el resto de las suites.
 */
class Agente_De_Impresion_Test extends TestCase
{
    use DatabaseTransactions;

    /**
     * @return \App\Models\User|null
     */
    protected function usuario_de_testing()
    {
        return User::find(500);
    }

    /**
     * Abre el codigo pegable igual que lo hace el agente: prefijo + base64url de un json.
     *
     * @param string $codigo_pegable
     * @return array
     */
    protected function abrir_codigo($codigo_pegable)
    {
        $crudo = substr($codigo_pegable, strlen('CC1.'));

        return json_decode(base64_decode(strtr($crudo, '-_', '+/')), true);
    }

    /**
     * Vincula un equipo y devuelve [PrintAgent, token, codigo].
     *
     * @param \App\Models\User $user
     * @return array
     */
    protected function vincular_un_equipo($user)
    {
        $this->actingAs($user, 'web');

        $response = $this->postJson('api/print-agents/codigo');
        $response->assertStatus(200);

        $datos = $this->abrir_codigo($response->json('codigo'));

        $vinculacion = $this->postJson('api/print-agent/vincular', [
            'codigo'        => $datos['c'],
            'nombre_equipo' => 'CAJA-TESTING',
            'impresoras'    => ['XP-80', 'Microsoft Print to PDF'],
        ]);

        $vinculacion->assertStatus(200);

        $token = $vinculacion->json('token');

        $print_agent = PrintAgent::where('token_hash', hash('sha256', $token))->first();

        return [$print_agent, $token, $datos['c']];
    }

    /**
     * @group impresion
     * @test
     */
    public function el_codigo_de_vinculacion_lleva_adentro_la_url_de_la_api()
    {
        $user = $this->usuario_de_testing();
        if (is_null($user)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }
        $this->actingAs($user, 'web');

        $response = $this->postJson('api/print-agents/codigo');

        $response->assertStatus(200);

        $codigo_pegable = $response->json('codigo');

        $this->assertStringStartsWith('CC1.', $codigo_pegable);

        $datos = $this->abrir_codigo($codigo_pegable);

        /*
         * La url va adentro del codigo justamente para que el cliente no tenga que tipear ninguna
         * direccion: si faltara, el agente no sabria con quien hablar.
         */
        $this->assertArrayHasKey('u', $datos);
        $this->assertArrayHasKey('c', $datos);
        $this->assertNotEmpty($datos['u']);
        $this->assertNotEmpty($datos['c']);
    }

    /**
     * Pide el codigo de vinculacion como lo recibe el servidor segun donde viva la API, y devuelve
     * la `u` que trae adentro.
     *
     * @param string $url_del_pedido URL completa a la que "llega" el pedido.
     * @param string $script_name    Lo que el servidor web informa como SCRIPT_NAME.
     * @return string
     */
    protected function url_del_codigo_segun_el_servidor($url_del_pedido, $script_name)
    {
        $user = $this->usuario_de_testing();
        if (is_null($user)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }
        $this->actingAs($user, 'web');

        $response = $this->call('POST', $url_del_pedido, [], [], [], [
            'SCRIPT_NAME'     => $script_name,
            'SCRIPT_FILENAME' => '/home/u1/domains/comerciocity.com/public_html/api-x' . $script_name,
            'PHP_SELF'        => $script_name,
            'HTTP_ACCEPT'     => 'application/json',
        ]);

        $response->assertStatus(200);

        $datos = $this->abrir_codigo($response->json('codigo'));

        return $datos['u'];
    }

    /**
     * En el shared hosting la API vive bajo `/public`: el agente arma `u + /api/print-agent/vincular`,
     * asi que sin `/public` en `u` pega contra la pagina 404 HTML del hosting (SanBlas, 20/10/2026).
     *
     * @group impresion
     * @test
     */
    public function en_el_shared_hosting_la_url_del_codigo_incluye_el_public()
    {
        $u = $this->url_del_codigo_segun_el_servidor(
            'https://api-sanblas.comerciocity.com/public/api/print-agents/codigo',
            '/public/index.php'
        );

        $this->assertSame('https://api-sanblas.comerciocity.com/public', $u);
    }

    /**
     * En el VPS la API vive en la raiz del dominio: `u` queda como siempre, sin ningun path ni
     * barra final, para no romper a los clientes que ya vinculan bien.
     *
     * @group impresion
     * @test
     */
    public function en_el_vps_la_url_del_codigo_es_el_host_pelado()
    {
        $u = $this->url_del_codigo_segun_el_servidor(
            'https://api-cliente.comerciocity.com/api/print-agents/codigo',
            '/index.php'
        );

        $this->assertSame('https://api-cliente.comerciocity.com', $u);
    }

    /**
     * @group impresion
     * @test
     */
    public function el_agente_se_vincula_y_queda_con_sus_impresoras()
    {
        $user = $this->usuario_de_testing();
        if (is_null($user)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }

        list($print_agent, $token) = $this->vincular_un_equipo($user);

        $this->assertNotNull($print_agent);
        $this->assertNotEmpty($token);
        $this->assertEquals('CAJA-TESTING', $print_agent->nombre_equipo);
        $this->assertEquals(['XP-80', 'Microsoft Print to PDF'], $print_agent->impresoras_array);
        $this->assertNotNull($print_agent->vinculado_at);

        /* El codigo se consume al canjearlo. */
        $this->assertNull($print_agent->link_code_hash);
    }

    /**
     * El codigo es de un solo uso: si se pudiera reusar, cualquiera que lo viera de reojo en la
     * pantalla podria vincular su propia maquina y quedarse con los tickets del comercio.
     *
     * @group impresion
     * @test
     */
    public function el_codigo_no_se_puede_usar_dos_veces()
    {
        $user = $this->usuario_de_testing();
        if (is_null($user)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }

        list($print_agent, $token, $codigo) = $this->vincular_un_equipo($user);

        $segundo_intento = $this->postJson('api/print-agent/vincular', [
            'codigo'        => $codigo,
            'nombre_equipo' => 'CAJA-INTRUSA',
            'impresoras'    => ['XP-80'],
        ]);

        $segundo_intento->assertStatus(404);
    }

    /**
     * @group impresion
     * @test
     */
    public function un_codigo_vencido_no_vincula()
    {
        $user = $this->usuario_de_testing();
        if (is_null($user)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }
        $this->actingAs($user, 'web');

        $response = $this->postJson('api/print-agents/codigo');
        $datos = $this->abrir_codigo($response->json('codigo'));

        /* Se lo vence a mano en vez de esperar media hora. */
        PrintAgent::where('link_code_hash', hash('sha256', $datos['c']))
            ->update(['link_code_expira_at' => Carbon::now()->subMinute()]);

        $vinculacion = $this->postJson('api/print-agent/vincular', [
            'codigo'     => $datos['c'],
            'impresoras' => ['XP-80'],
        ]);

        $vinculacion->assertStatus(410);
    }

    /**
     * @group impresion
     * @test
     */
    public function sin_token_el_agente_no_puede_hacer_nada()
    {
        $this->getJson('api/print-agent/jobs')->assertStatus(401);

        $this->withHeaders(['X-Print-Agent-Token' => 'un-token-inventado'])
            ->getJson('api/print-agent/jobs')
            ->assertStatus(401);
    }

    /**
     * Revisa sólo existencia de trabajo y mantiene presencia cuando la cola está vacía.
     * @group impresion
     * @test
     * @return void
     */
    public function un_sondeo_vacio_no_rescata_ni_bloquea_trabajos()
    {
        // Equipo real de la prueba, con la presencia vencida para comprobar que aún se actualiza.
        $user = $this->usuario_de_testing();
        $this->assertNotNull($user);
        list($print_agent, $token) = $this->vincular_un_equipo($user);
        $print_agent->last_seen_at = Carbon::now()->subMinutes(2);
        $print_agent->save();

        $this->assert_sondeo_sin_trabajos_liviano($token);

        $this->assertLessThan(10, $print_agent->fresh()->last_seen_at->diffInSeconds(Carbon::now()));
    }

    /**
     * Un tomado reciente y una cola ajena no activan el rescate ni la selección con bloqueo.
     * @group impresion
     * @test
     * @return void
     */
    public function un_sondeo_ignora_trabajos_tomados_recientes_y_de_otro_equipo()
    {
        // Dos equipos del mismo comercio mantienen colas independientes.
        $user = $this->usuario_de_testing();
        $this->assertNotNull($user);
        list($print_agent, $token) = $this->vincular_un_equipo($user);
        list($otro_equipo) = $this->vincular_un_equipo($user);

        // El trabajo de esta caja sigue dentro de su ventana para informar el resultado.
        $tomado = PrintJob::create([
            'print_agent_id' => $print_agent->id,
            'user_id'        => $user->id,
            'printer_name'   => 'XP-80',
            'payload_base64' => base64_encode('ticket en curso'),
            'status'         => PrintJob::STATUS_TOMADO,
            'tomado_at'      => Carbon::now()->subMinute(),
        ]);

        // El pendiente de otra caja no habilita el camino con bloqueo para ésta.
        $pendiente_ajeno = PrintJob::create([
            'print_agent_id' => $otro_equipo->id,
            'user_id'        => $user->id,
            'printer_name'   => 'XP-80',
            'payload_base64' => base64_encode('ticket de otra caja'),
            'status'         => PrintJob::STATUS_PENDIENTE,
        ]);

        $this->assert_sondeo_sin_trabajos_liviano($token);

        $this->assertSame(PrintJob::STATUS_TOMADO, $tomado->fresh()->status);
        $this->assertSame(PrintJob::STATUS_PENDIENTE, $pendiente_ajeno->fresh()->status);
    }

    /**
     * Verifica el camino SQL del endpoint real para una cola sin trabajos elegibles.
     * @param string $token Token del equipo que realiza la consulta.
     * @return void
     */
    private function assert_sondeo_sin_trabajos_liviano(string $token): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            // El registro se limita al sondeo: no incluye la vinculación ni los datos de prueba.
            $sondeo = $this->withHeaders(['X-Print-Agent-Token' => $token])
                ->getJson('api/print-agent/jobs');

            // Se separan las consultas de la cola de las necesarias para autenticación y presencia.
            $consultas_cola = array_values(array_filter(array_map(function ($consulta) {
                return strtolower($consulta['query']);
            }, DB::getQueryLog()), function ($sql) {
                return preg_match('/\bprint_jobs\b/', $sql) === 1;
            }));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $sondeo->assertOk()->assertExactJson(['jobs' => []]);
        $this->assertCount(1, $consultas_cola, 'Un sondeo sin trabajo sólo consulta si hay algo disponible.');
        $this->assertStringContainsString('select exists', $consultas_cola[0]);
        $this->assertStringNotContainsString('for update', $consultas_cola[0]);
    }

    /**
     * El test que mas importa: un ticket se entrega UNA sola vez.
     *
     * El agente sondea cada dos segundos, asi que dos sondeos se pisan solos apenas hay un poco de
     * latencia. Si el trabajo siguiera en pendiente despues de entregarlo, el ticket saldria dos
     * veces por la comandera.
     *
     * @group impresion
     * @test
     */
    public function un_trabajo_se_entrega_una_sola_vez()
    {
        $user = $this->usuario_de_testing();
        if (is_null($user)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }

        list($print_agent, $token) = $this->vincular_un_equipo($user);

        $this->actingAs($user, 'web');

        $creacion = $this->postJson('api/print-jobs', [
            'print_agent_id' => $print_agent->id,
            'printer_name'   => 'XP-80',
            'payload_base64' => base64_encode("hola comandera\n"),
        ]);

        $creacion->assertStatus(201);

        $primer_sondeo = $this->withHeaders(['X-Print-Agent-Token' => $token])
            ->getJson('api/print-agent/jobs');

        $primer_sondeo->assertStatus(200);
        $this->assertCount(1, $primer_sondeo->json('jobs'));
        $this->assertEquals('XP-80', $primer_sondeo->json('jobs.0.printer_name'));

        $segundo_sondeo = $this->withHeaders(['X-Print-Agent-Token' => $token])
            ->getJson('api/print-agent/jobs');

        $segundo_sondeo->assertStatus(200);
        $this->assertCount(0, $segundo_sondeo->json('jobs'));
    }

    /**
     * @group impresion
     * @test
     */
    public function el_agente_informa_como_le_fue_y_queda_registrado()
    {
        $user = $this->usuario_de_testing();
        if (is_null($user)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }

        list($print_agent, $token) = $this->vincular_un_equipo($user);

        $this->actingAs($user, 'web');

        $creacion = $this->postJson('api/print-jobs', [
            'print_agent_id' => $print_agent->id,
            'printer_name'   => 'XP-80',
            'payload_base64' => base64_encode("hola\n"),
        ]);

        $job_id = $creacion->json('model.id');

        $this->withHeaders(['X-Print-Agent-Token' => $token])->getJson('api/print-agent/jobs');

        $resultado = $this->withHeaders(['X-Print-Agent-Token' => $token])
            ->postJson('api/print-agent/jobs/' . $job_id . '/resultado', [
                'status' => 'error',
                'error'  => 'La impresora esta sin papel',
            ]);

        $resultado->assertStatus(200);

        $job = PrintJob::find($job_id);

        $this->assertEquals(PrintJob::STATUS_ERROR, $job->status);
        $this->assertEquals('La impresora esta sin papel', $job->error);
        $this->assertNotNull($job->terminado_at);
    }

    /**
     * Sin este filtro, mandar un id cualquiera imprimiria un ticket en la caja de otro comercio.
     *
     * @group impresion
     * @test
     */
    public function no_se_puede_encolar_en_el_equipo_de_otro_comercio()
    {
        $user = $this->usuario_de_testing();
        if (is_null($user)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }

        list($print_agent, $token) = $this->vincular_un_equipo($user);

        /* El equipo pasa a ser de otro comercio. */
        $print_agent->owner_id = $print_agent->owner_id + 99999;
        $print_agent->save();

        $this->actingAs($user, 'web');

        $creacion = $this->postJson('api/print-jobs', [
            'print_agent_id' => $print_agent->id,
            'printer_name'   => 'XP-80',
            'payload_base64' => base64_encode("hola\n"),
        ]);

        $creacion->assertStatus(404);
    }

    /**
     * Un equipo apagado tiene que avisarse ANTES de encolar: si el trabajo se aceptara igual, el
     * operador no veria ningun error y el ticket no saldria hasta que alguien prenda esa maquina.
     *
     * @group impresion
     * @test
     */
    public function no_se_encola_en_un_equipo_desconectado()
    {
        $user = $this->usuario_de_testing();
        if (is_null($user)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }

        list($print_agent, $token) = $this->vincular_un_equipo($user);

        $print_agent->last_seen_at = Carbon::now()->subMinutes(5);
        $print_agent->save();

        $this->actingAs($user, 'web');

        $creacion = $this->postJson('api/print-jobs', [
            'print_agent_id' => $print_agent->id,
            'printer_name'   => 'XP-80',
            'payload_base64' => base64_encode("hola\n"),
        ]);

        $creacion->assertStatus(409);
    }

    /**
     * Un equipo no puede cerrar los trabajos de otro: sin el filtro por print_agent_id, adivinar
     * un numero alcanzaria para marcar como impreso el ticket de otro comercio.
     *
     * @group impresion
     * @test
     */
    public function un_equipo_no_puede_cerrar_los_trabajos_de_otro()
    {
        $user = $this->usuario_de_testing();
        if (is_null($user)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }

        list($print_agent, $token) = $this->vincular_un_equipo($user);

        $this->actingAs($user, 'web');

        $creacion = $this->postJson('api/print-jobs', [
            'print_agent_id' => $print_agent->id,
            'printer_name'   => 'XP-80',
            'payload_base64' => base64_encode("hola
"),
        ]);

        $job_id = $creacion->json('model.id');

        $this->withHeaders(['X-Print-Agent-Token' => $token])->getJson('api/print-agent/jobs');

        /* Un segundo equipo, con su propio token. */
        list($otro_agente, $otro_token) = $this->vincular_un_equipo($user);

        $intruso = $this->withHeaders(['X-Print-Agent-Token' => $otro_token])
            ->postJson('api/print-agent/jobs/' . $job_id . '/resultado', [
                'status' => 'impreso',
            ]);

        $intruso->assertStatus(404);

        /* Y el trabajo sigue como estaba. */
        $this->assertEquals(PrintJob::STATUS_TOMADO, PrintJob::find($job_id)->status);
    }

    /**
     * Un trabajo que quedo tomado y nunca se cerro vuelve a la cola.
     *
     * Es el caso del corte de luz entre que el agente lo levanta y lo imprime, y el del aviso de
     * vuelta que se pierde. Sin el rescate, el ticket desaparece en silencio.
     *
     * @group impresion
     * @test
     */
    public function un_trabajo_colgado_vuelve_a_la_cola()
    {
        $user = $this->usuario_de_testing();
        if (is_null($user)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }

        list($print_agent, $token) = $this->vincular_un_equipo($user);

        $this->actingAs($user, 'web');

        $creacion = $this->postJson('api/print-jobs', [
            'print_agent_id' => $print_agent->id,
            'printer_name'   => 'XP-80',
            'payload_base64' => base64_encode("hola
"),
        ]);

        $job_id = $creacion->json('model.id');

        $this->withHeaders(['X-Print-Agent-Token' => $token])->getJson('api/print-agent/jobs');

        /* Se lo envejece a mano en vez de esperar los minutos de la ventana. */
        PrintJob::where('id', $job_id)->update(['tomado_at' => Carbon::now()->subMinutes(20)]);

        $sondeo = $this->withHeaders(['X-Print-Agent-Token' => $token])
            ->getJson('api/print-agent/jobs');

        $sondeo->assertStatus(200);
        $this->assertCount(1, $sondeo->json('jobs'));
        $this->assertEquals($job_id, $sondeo->json('jobs.0.id'));
    }

    /**
     * @group impresion
     * @test
     */
    public function no_se_puede_encolar_en_una_impresora_que_el_equipo_no_reporto()
    {
        $user = $this->usuario_de_testing();
        if (is_null($user)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }

        list($print_agent, $token) = $this->vincular_un_equipo($user);

        $this->actingAs($user, 'web');

        $creacion = $this->postJson('api/print-jobs', [
            'print_agent_id' => $print_agent->id,
            'printer_name'   => 'UNA-QUE-NO-EXISTE',
            'payload_base64' => base64_encode("hola
"),
        ]);

        $creacion->assertStatus(422);
    }

    /**
     * @group impresion
     * @test
     */
    public function el_heartbeat_actualiza_las_impresoras_pero_una_lista_ausente_no_las_borra()
    {
        $user = $this->usuario_de_testing();
        if (is_null($user)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }

        list($print_agent, $token) = $this->vincular_un_equipo($user);

        $this->withHeaders(['X-Print-Agent-Token' => $token])
            ->postJson('api/print-agent/heartbeat', ['impresoras' => ['SOLO-UNA']])
            ->assertStatus(200);

        $this->assertEquals(['SOLO-UNA'], $print_agent->fresh()->impresoras_array);

        /* Un heartbeat sin la lista no deja al equipo sin impresoras. */
        $this->withHeaders(['X-Print-Agent-Token' => $token])
            ->postJson('api/print-agent/heartbeat', [])
            ->assertStatus(200);

        $this->assertEquals(['SOLO-UNA'], $print_agent->fresh()->impresoras_array);
    }
}
