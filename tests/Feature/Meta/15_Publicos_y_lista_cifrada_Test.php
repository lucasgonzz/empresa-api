<?php

namespace Tests\Feature\Meta;

use App\Models\AiMessageAction;
use App\Models\Client;
use App\Models\User;
use App\Services\Meta\NormalizadorDeDatosMeta;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-campanas-agente (14/12/2026), ETAPA E1 — CA15 y los públicos de la receta (plan D5 y D8, enmiendas 8, 9
 * y 10): públicos de interacción y de video, y la lista de clientes del sistema subida CIFRADA.
 *
 * Contrato que fija:
 *   - `crear_publico_en_meta {tipo: interaccion|video, dias}` crea el público EN PAUSA DE USO (no gasta) y lo registra
 *     (`nivel=audience`):
 *       interacción → `POST act_301/customaudiences` SIN `subtype`, nombre «<comercio> | Interacción <dias> d» y
 *         `rule` con `inclusions.operator=or` y una regla por fuente (`event_sources` `page` 101 con el evento
 *         `page_engaged`, e `ig_business` 201 con `ig_business_profile_all`), cada una con
 *         `retention_seconds = dias × 86400`.
 *       video → lee los videos de la Página (`GET 101/videos`) y manda `subtype=ENGAGEMENT`, nombre «<comercio> |
 *         Video 50 % <dias> d» y `rule=[{object_id: <video>, event_name: video_view_50_percent}, …]`.
 *   - `consultar_publicos_en_meta {}` lee `GET act_301/customaudiences` con `approximate_count_lower_bound`.
 *   - `proponer_lista_de_clientes_en_meta {}`: antes de proponer lee `GET act_301?fields=…tos_accepted…`; con los
 *     términos de públicos personalizados aceptados (`tos_accepted.custom_audience_tos == 1` o
 *     `user_tos_accepted.custom_audience_tos == 1`) deja la tarjeta `lista_clientes_meta`; si no, NO hay tarjeta y la
 *     respuesta trae el enlace `https://business.facebook.com/ads/manage/customaudiences/tos/?act=301`.
 *   - Confirmarla: `POST act_301/customaudiences` (`subtype=CUSTOM`, `customer_file_source=USER_PROVIDED_ONLY`, nombre
 *     «<comercio> | Clientes del sistema») y `POST <audiencia>/users` con `payload {schema: [EMAIL, PHONE], data}` en
 *     SHA-256 (email recortado y en minúsculas; teléfono argentino en dos variantes, `549…` y `54…`, una fila cada una)
 *     y `session {session_id, batch_seq, last_batch_flag}` en lotes de hasta 10.000 filas (`last_batch_flag=true` sólo
 *     en el último). NINGÚN cuerpo lleva un dato en claro. El error de Graph con subcódigo 1870090 (términos sin
 *     aceptar) responde lo mismo que «sin términos» (el enlace), no un 500.
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta.
 *
 * @group meta
 */
class Publicos_y_lista_cifrada_Test extends MetaTestCase
{
    /** SHA-256 del email normalizado `juan@mail.com`. */
    const HASH_EMAIL = '9552778d32faab7c88be037a2c861852c40cd714e4f7de862ff62b7d921de287';

    /** SHA-256 del teléfono `5493444123456` (celular argentino con el 9). */
    const HASH_TELEFONO_549 = '919d2bdd5bb54e774b2b580cf0adb2b33a3adf949a8b73e61c2762b5e47445ea';

    /** SHA-256 de la variante `543444123456` (sin el 9). */
    const HASH_TELEFONO_54 = '328297046c2d3cde32c3b5b8d5fc6c99413b06499ea10e6d0fb8cfff0862ae30';

    /** Enlace para aceptar los términos de públicos personalizados de la cuenta `act_301`. */
    const ENLACE_DE_TERMINOS = 'https://business.facebook.com/ads/manage/customaudiences/tos/?act=301';

    /**
     * Deja a los clientes del fixture sin email ni teléfono (para que los números de estos tests no dependan del
     * fixture) y crea los de la escena: uno con datos y mal escritos, uno sin datos y uno de otro comercio.
     *
     * @return void
     */
    protected function clientes_de_la_escena()
    {
        DB::table('clients')->where('user_id', $this->dueno->id)->update(['email' => null, 'phone' => null]);

        $otro_dueno = User::create([
            'name' => 'Otro comercio', 'email' => 'meta-otro-' . uniqid() . '@test.local', 'password' => Hash::make('secret'),
        ]);

        Client::create(['name' => 'Juan Pérez', 'user_id' => $this->dueno->id, 'email' => '  Juan@Mail.COM ', 'phone' => '03444 15-123456']);
        Client::create(['name' => 'Sin datos', 'user_id' => $this->dueno->id]);
        Client::create(['name' => 'Cliente del vecino', 'user_id' => $otro_dueno->id, 'email' => 'vecino@mail.com', 'phone' => '03444 15-999999']);
    }

    /**
     * Las tres reglas de una regla de interacción como `[tipo de fuente => [id, evento, retención]]`.
     *
     * @param  mixed  $regla  El `rule` del cuerpo (objeto o JSON).
     * @return array
     */
    protected function fuentes_de_la_regla($regla)
    {
        $regla = $this->decodificado($regla);

        $this->assertSame('or', $regla['inclusions']['operator']);

        $fuentes = [];

        foreach ($regla['inclusions']['rules'] as $unidad) {

            $fuente = $unidad['event_sources'][0];
            $filtro = $unidad['filter']['filters'][0];

            $this->assertSame('and', $unidad['filter']['operator']);
            $this->assertSame('event', $filtro['field']);
            $this->assertSame('eq', $filtro['operator']);

            $fuentes[$fuente['type']] = [(string) $fuente['id'], $filtro['value'], (int) $unidad['retention_seconds']];
        }

        return $fuentes;
    }

    /**
     * 🔴 D8 + enmienda 8. Público de interacción a 30 días: SIN `subtype`, con la regla de Página e Instagram y
     * retención de 2.592.000 s; queda registrado. Con 60 días, el nombre y la retención lo siguen.
     *
     * @group meta
     * @test
     */
    public function publico_de_interaccion()
    {
        $this->conector_con_anuncios();
        $this->fake_meta($this->stubs_de_anuncios());

        $resultado = $this->herramienta('crear_publico_en_meta', ['tipo' => 'interaccion', 'dias' => 30]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $cuerpos = $this->cuerpos_de('POST', 'act_301/customaudiences');
        $this->assertCount(1, $cuerpos);
        $this->assertSame(self::COMERCIO . ' | Interacción 30 d', $cuerpos[0]['name']);
        $this->assertArrayNotHasKey('subtype', $cuerpos[0], 'Los públicos de interacción no llevan subtype (enmienda 8).');
        $this->assertSame(self::TOKEN, $this->bearer_de($this->pedido_a('POST', 'act_301/customaudiences')));

        $this->assertEquals(
            ['page' => ['101', 'page_engaged', 2592000], 'ig_business' => ['201', 'ig_business_profile_all', 2592000]],
            $this->fuentes_de_la_regla($cuerpos[0]['rule'])
        );

        $fila = $this->objeto_del_registro(self::PUBLICO_INTERACCION_ID);
        $this->assertNotNull($fila, 'El público queda en meta_objetos_publicitarios.');
        $this->assertSame('audience', $fila->nivel);
        $this->assertSame(self::COMERCIO . ' | Interacción 30 d', $fila->nombre);
        $this->assertStringContainsString(self::PUBLICO_INTERACCION_ID, $resultado['texto']);
    }

    /**
     * 🔴 D8. Con 60 días el nombre y la retención cambian; 0 días o más de 730 se rechazan sin pedido.
     *
     * @group meta
     * @test
     */
    public function publico_de_interaccion_a_60_dias_y_dias_invalidos()
    {
        $this->conector_con_anuncios();
        $this->fake_meta($this->stubs_de_anuncios());

        foreach ([0, 731, -5] as $dias) {

            $mal = $this->herramienta('crear_publico_en_meta', ['tipo' => 'interaccion', 'dias' => $dias]);

            $this->assertRechazada($mal, $dias . ' días no es una retención válida');
        }

        $otro_tipo = $this->herramienta('crear_publico_en_meta', ['tipo' => 'sitio_web', 'dias' => 30]);
        $this->assertRechazada($otro_tipo, 'Los públicos del sitio llegan con E2');

        $this->assertSame([], $this->escrituras_a_graph());

        $bien = $this->herramienta('crear_publico_en_meta', ['tipo' => 'interaccion', 'dias' => 60]);

        $this->assertFalse($bien['rechazada'], $bien['texto']);

        $cuerpo = $this->cuerpos_de('POST', 'act_301/customaudiences')[0];
        $this->assertSame(self::COMERCIO . ' | Interacción 60 d', $cuerpo['name']);
        $this->assertEquals(
            ['page' => ['101', 'page_engaged', 5184000], 'ig_business' => ['201', 'ig_business_profile_all', 5184000]],
            $this->fuentes_de_la_regla($cuerpo['rule'])
        );
    }

    /**
     * 🔴 D8 + enmienda 8. Público de video 50 %: lee los videos de la Página y manda `subtype=ENGAGEMENT` con una
     * regla por video.
     *
     * @group meta
     * @test
     */
    public function publico_de_video()
    {
        $this->conector_con_anuncios();
        $this->fake_meta($this->stubs_de_anuncios());

        $resultado = $this->herramienta('crear_publico_en_meta', ['tipo' => 'video', 'dias' => 30]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);
        $this->assertNotNull($this->pedido_a('GET', '101/videos'), 'Tiene que leer los videos de la Página.');

        $cuerpos = $this->cuerpos_de('POST', 'act_301/customaudiences');
        $this->assertCount(1, $cuerpos);
        $this->assertSame(self::COMERCIO . ' | Video 50 % 30 d', $cuerpos[0]['name']);
        $this->assertSame('ENGAGEMENT', $cuerpos[0]['subtype']);
        $this->assertEquals(
            [
                ['object_id' => '7001', 'event_name' => 'video_view_50_percent'],
                ['object_id' => '7002', 'event_name' => 'video_view_50_percent'],
            ],
            $this->decodificado($cuerpos[0]['rule'])
        );

        // Treinta días de retención, dicho como lo diga la API (segundos o días).
        $this->assertTrue(
            strpos(json_encode($cuerpos[0]), '2592000') !== false
                || (isset($cuerpos[0]['retention_days']) && (int) $cuerpos[0]['retention_days'] === 30),
            'Tiene que quedar en 30 días de retención: ' . json_encode($cuerpos[0])
        );

        $this->assertSame('audience', $this->objeto_del_registro(self::PUBLICO_INTERACCION_ID)->nivel);
    }

    /**
     * 🔴 D8. Una Página sin videos no puede armar el público de video: error claro y ningún POST.
     *
     * @group meta
     * @test
     */
    public function publico_de_video_sin_videos()
    {
        $this->conector_con_anuncios();
        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph('101/videos*') => Http::response(['data' => []], 200),
        ]));

        $resultado = $this->herramienta('crear_publico_en_meta', ['tipo' => 'video', 'dias' => 30]);

        $this->assertRechazada($resultado, 'Sin videos en la Página no hay público de video');
        $this->assertStringContainsString('videos', mb_strtolower($resultado['texto']));
        $this->assertSame([], $this->escrituras_a_graph());
    }

    /**
     * 🔴 D8. Leer los públicos de la cuenta con su tamaño: sólo lectura.
     *
     * @group meta
     * @test
     */
    public function consultar_publicos()
    {
        $this->conector_con_anuncios();
        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph('act_301/customaudiences?*') => Http::response(['data' => [
                ['id' => '5501', 'name' => self::COMERCIO . ' | Interacción 30 d', 'subtype' => 'ENGAGEMENT', 'approximate_count_lower_bound' => 4200],
                ['id' => '5502', 'name' => self::COMERCIO . ' | Video 50 % 30 d', 'subtype' => 'ENGAGEMENT', 'approximate_count_lower_bound' => 800],
            ]], 200),
        ]));

        $resultado = $this->herramienta('consultar_publicos_en_meta', []);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $pedido = $this->pedido_a('GET', 'act_301/customaudiences');
        $this->assertNotNull($pedido);
        $this->assertSame(self::TOKEN, $this->bearer_de($pedido));
        $this->assertStringContainsString('approximate_count_lower_bound', $this->query_de($pedido)['fields']);

        foreach (['Interacción 30 d', 'Video 50 % 30 d', '4200', '800'] as $dato) {
            $this->assertStringContainsString($dato, $resultado['texto']);
        }

        $this->assertSame([], $this->escrituras_a_graph());
    }

    /**
     * 🔴 CA15. Con un cliente `"  Juan@Mail.COM "` / `"03444 15-123456"` la tarjeta dice «1 cliente» y avisa que se
     * suben cifrados; al confirmar salen los hashes EXACTOS del plan, en el esquema EMAIL + PHONE, y ningún cuerpo
     * enviado contiene `@`, `juan` ni `123456`.
     *
     * @group meta
     * @test
     */
    public function hash_exacto_y_nada_en_claro()
    {
        $this->assertTrue(class_exists(NormalizadorDeDatosMeta::class), 'Falta NormalizadorDeDatosMeta (portado de AudienciasMetaService).');

        $this->conector_con_anuncios();
        $this->clientes_de_la_escena();
        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph('5501/users') => Http::response(['audience_id' => '5501', 'num_received' => 2, 'num_invalid_entries' => 0], 200),
        ]));

        $propuesta = $this->herramienta('proponer_lista_de_clientes_en_meta', []);
        $tarjeta = $this->tarjeta_del_turno($propuesta['turno'], 'lista_clientes_meta');

        $this->assertFalse($propuesta['rechazada'], $propuesta['texto']);
        $this->assertNotNull($tarjeta, 'Tiene que dejar una tarjeta lista_clientes_meta.');
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $tarjeta->estado);
        $this->assertSame([], $this->escrituras_a_graph(), 'Proponer no sube nada.');

        // Antes de proponer leyó los términos de la cuenta.
        $cuenta = $this->pedido_a('GET', 'act_301');
        $this->assertNotNull($cuenta, 'Antes de proponer lee act_301?fields=…tos_accepted.');
        $this->assertStringContainsString('tos_accepted', $this->query_de($cuenta)['fields']);

        $presentacion = json_encode($this->presentacion_de($tarjeta), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('1 cliente', $presentacion);
        $this->assertStringContainsString('SHA-256', $presentacion);
        $this->assertStringContainsString(self::COMERCIO . ' | Clientes del sistema', $presentacion);
        $this->assertStringContainsString(
            'Confirmás que tus clientes te dieron sus datos y aceptás las condiciones de públicos personalizados de Meta',
            $this->presentacion_de($tarjeta)['aviso']
        );
        $this->assertStringNotContainsString('@', $presentacion, 'La tarjeta tampoco muestra los emails.');

        // Confirmar.
        $this->confirmar_tarjeta($tarjeta, $propuesta['turno'])->assertStatus(200);

        $audiencia = $this->cuerpos_de('POST', 'act_301/customaudiences');
        $this->assertCount(1, $audiencia);
        $this->assertSame(self::COMERCIO . ' | Clientes del sistema', $audiencia[0]['name']);
        $this->assertSame('CUSTOM', $audiencia[0]['subtype']);
        $this->assertSame('USER_PROVIDED_ONLY', $audiencia[0]['customer_file_source']);

        $lotes = $this->cuerpos_de('POST', self::PUBLICO_INTERACCION_ID . '/users');
        $this->assertCount(1, $lotes, 'Dos filas: caben en un solo lote.');

        $payload = $this->decodificado($lotes[0]['payload']);
        $this->assertSame(['EMAIL', 'PHONE'], $payload['schema']);
        $this->assertCount(2, $payload['data'], 'Una fila por variante de teléfono.');
        $this->assertContains([self::HASH_EMAIL, self::HASH_TELEFONO_549], $payload['data']);
        $this->assertContains([self::HASH_EMAIL, self::HASH_TELEFONO_54], $payload['data']);

        $sesion = $this->decodificado($lotes[0]['session']);
        $this->assertGreaterThan(0, (int) $sesion['session_id']);
        $this->assertSame(1, (int) $sesion['batch_seq']);
        $this->assertTrue($sesion['last_batch_flag']);

        // Nada en claro en NINGÚN pedido a Graph.
        foreach ($this->pedidos_a_graph() as $pedido) {

            $cuerpo = $pedido->body() . ' ' . $pedido->url();

            $this->assertStringNotContainsString('@', $cuerpo, 'Un dato en claro salió a Graph: ' . $pedido->url());
            $this->assertStringNotContainsString('juan', strtolower($cuerpo));
            $this->assertStringNotContainsString('123456', $cuerpo);
        }

        $this->assertNotNull($this->objeto_del_registro(self::PUBLICO_INTERACCION_ID), 'La audiencia queda registrada.');
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $tarjeta->fresh()->estado_guardado());
    }

    /**
     * 🔴 CA15 + enmienda 10. Más de 10.000 filas van en varios lotes: de a 10.000, con la misma sesión, `batch_seq`
     * 1…n y `last_batch_flag=true` sólo en el último.
     *
     * @group meta
     * @test
     */
    public function lotes_de_diez_mil_filas()
    {
        $this->conector_con_anuncios();
        $this->clientes_de_la_escena();

        // 5.000 clientes más con email y teléfono único: 5.001 clientes × 2 variantes = 10.002 filas.
        $filas = [];
        for ($n = 1; $n <= 5000; $n++) {
            $filas[] = [
                'name'       => 'Cliente ' . $n,
                'user_id'    => $this->dueno->id,
                'email'      => 'cliente' . $n . '@mail.com',
                'phone'      => '03444 15-' . str_pad((string) $n, 6, '0', STR_PAD_LEFT),
                'created_at' => '2026-12-17 11:00:00',
                'updated_at' => '2026-12-17 11:00:00',
            ];
        }
        foreach (array_chunk($filas, 500) as $parte) {
            DB::table('clients')->insert($parte);
        }

        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph('5501/users') => Http::response(['audience_id' => '5501', 'num_received' => 10000, 'num_invalid_entries' => 0], 200),
        ]));

        $propuesta = $this->herramienta('proponer_lista_de_clientes_en_meta', []);
        $tarjeta = $this->tarjeta_del_turno($propuesta['turno'], 'lista_clientes_meta');
        $this->assertNotNull($tarjeta, $propuesta['texto']);

        $this->confirmar_tarjeta($tarjeta, $propuesta['turno'])->assertStatus(200);

        $lotes = $this->cuerpos_de('POST', self::PUBLICO_INTERACCION_ID . '/users');
        $this->assertCount(2, $lotes, '10.002 filas: un lote de 10.000 y otro de 2.');

        $total = 0;
        $sesiones = [];

        foreach ($lotes as $posicion => $lote) {

            $filas_del_lote = count($this->decodificado($lote['payload'])['data']);
            $sesion = $this->decodificado($lote['session']);
            $es_el_ultimo = $posicion === count($lotes) - 1;

            $this->assertLessThanOrEqual(10000, $filas_del_lote);
            $this->assertSame($posicion + 1, (int) $sesion['batch_seq']);
            $this->assertSame($es_el_ultimo, (bool) $sesion['last_batch_flag'], 'last_batch_flag sólo en el último lote.');

            $sesiones[] = $sesion['session_id'];
            $total += $filas_del_lote;
        }

        $this->assertSame(10000, count($this->decodificado($lotes[0]['payload'])['data']), 'Los lotes se llenan de a 10.000.');
        $this->assertSame(10002, $total);
        $this->assertCount(1, array_unique($sesiones), 'Todos los lotes comparten la sesión.');
    }

    /**
     * 🔴 CA15 + enmienda 9. Sin los términos de públicos personalizados aceptados no hay tarjeta y la respuesta trae el
     * enlace de Meta para que el dueño los acepte (no se automatiza). Nada se escribe.
     *
     * @group meta
     * @test
     */
    public function sin_terminos()
    {
        $this->conector_con_anuncios();
        $this->clientes_de_la_escena();
        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph('act_301?*') => Http::response($this->cuenta_publicitaria_en_meta(['tos_accepted' => ['custom_audience_tos' => 0]]), 200),
        ]));

        $resultado = $this->herramienta('proponer_lista_de_clientes_en_meta', []);

        $this->assertNull($this->tarjeta_del_turno($resultado['turno'], 'lista_clientes_meta'), 'Sin términos aceptados no se deja tarjeta.');
        $this->assertStringContainsString(self::ENLACE_DE_TERMINOS, $resultado['texto']);
        $this->assertSame([], $this->escrituras_a_graph());
    }

    /**
     * 🔴 Enmienda 9. Los términos aceptados por el USUARIO (`user_tos_accepted`) también valen.
     *
     * @group meta
     * @test
     */
    public function terminos_aceptados_por_el_usuario()
    {
        $this->conector_con_anuncios();
        $this->clientes_de_la_escena();
        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph('act_301?*') => Http::response($this->cuenta_publicitaria_en_meta([
                'tos_accepted' => ['custom_audience_tos' => 0], 'user_tos_accepted' => ['custom_audience_tos' => 1],
            ]), 200),
        ]));

        $resultado = $this->herramienta('proponer_lista_de_clientes_en_meta', []);

        $this->assertNotNull($this->tarjeta_del_turno($resultado['turno'], 'lista_clientes_meta'), $resultado['texto']);
    }

    /**
     * 🔴 Enmienda 9. Si al confirmar Graph contesta con el subcódigo 1870090 (términos sin aceptar), la respuesta es la
     * misma de «sin términos» (el enlace) y NO un 500.
     *
     * @group meta
     * @test
     */
    public function error_1870090_al_crear_la_audiencia()
    {
        $this->conector_con_anuncios();
        $this->clientes_de_la_escena();
        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph('act_301/customaudiences') => Http::response(['error' => [
                'message' => 'Custom Audience Terms Not Accepted', 'type' => 'OAuthException', 'code' => 200, 'error_subcode' => 1870090,
            ]], 400),
        ]));

        $propuesta = $this->herramienta('proponer_lista_de_clientes_en_meta', []);
        $tarjeta = $this->tarjeta_del_turno($propuesta['turno'], 'lista_clientes_meta');
        $this->assertNotNull($tarjeta, $propuesta['texto']);

        $respuesta = $this->confirmar_tarjeta($tarjeta, $propuesta['turno']);

        $this->assertLessThan(500, $respuesta->getStatusCode(), 'Los términos sin aceptar no son un error del servidor.');
        $this->assertStringContainsString(self::ENLACE_DE_TERMINOS, $respuesta->getContent());
        $this->assertSame([], $this->cuerpos_de('POST', self::PUBLICO_INTERACCION_ID . '/users'), 'Sin audiencia no se sube nada.');
    }
}
