<?php

namespace Tests\Feature\Meta;

use App\Http\Controllers\Helpers\asistente_ia\ConfirmacionPorTextoIaHelper;
use App\Models\AiAvisoDelAsistente;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Client;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-campanas-agente (14/12/2026), ETAPA E1, RONDA 2: los arreglos que pidieron las revisiones A y C. Cada test
 * falla sin su arreglo.
 *
 *   - Presupuesto total de una activación (lo que ya está ACTIVE en Meta cuenta) y fecha de fin en «Cambió».
 *   - R3 lee el gasto de toda la vida de la campaña y R2 cuenta exactamente los últimos 3 días.
 *   - Las dos tarjetas confirman por WhatsApp con un «sí» y el bloque a la vista; un solo «sí» no confirma dos de gasto.
 *   - `armar_embudo_en_meta` es idempotente ante un reintento.
 *
 * Todo con `fake_meta()`: ningún test sale a Meta. Hoy es el jueves 17/12/2026 (MetaTestCase).
 *
 * @group meta
 */
class Ronda2_correcciones_Test extends MetaTestCase
{
    /**
     * Un turno de WhatsApp: la conversación y el mensaje del asistente que va a proponer.
     *
     * @return array{conversacion: AiConversation, assistant: AiMessage}
     */
    protected function turno_de_whatsapp()
    {
        $conversacion = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        $assistant = AiMessage::create([
            'ai_conversation_id' => $conversacion->id, 'rol' => 'assistant', 'estado' => 'listo',
            'contenido' => 'Listo.', 'acciones_habilitadas' => true, 'canal' => AiMessage::CANAL_WHATSAPP,
        ]);

        return ['conversacion' => $conversacion, 'assistant' => $assistant];
    }

    /**
     * El dueño dice `$texto` por WhatsApp (después de que el asistente le mostró lo que se pasa en `$mostrado`) y el
     * asistente intenta confirmar la tarjeta por texto.
     *
     * @param  array  $turno
     * @param  \App\Models\AiMessageAction  $tarjeta
     * @param  string  $mostrado  Lo que dice el mensaje del asistente que propuso (el bloque, normalmente).
     * @param  string  $texto  La respuesta del dueño.
     * @return array  Lo que devuelve `ConfirmacionPorTextoIaHelper::confirmar()`.
     */
    protected function confirmar_por_whatsapp(array $turno, $tarjeta, $mostrado, $texto = 'sí, confirmo')
    {
        $turno['assistant']->update(['contenido' => $mostrado]);

        AiMessage::create([
            'ai_conversation_id' => $turno['conversacion']->id, 'rol' => 'user', 'estado' => 'listo',
            'contenido' => $texto, 'canal' => AiMessage::CANAL_WHATSAPP,
        ]);

        $siguiente = AiMessage::create([
            'ai_conversation_id' => $turno['conversacion']->id, 'rol' => 'assistant', 'estado' => 'pendiente',
            'contenido' => '', 'acciones_habilitadas' => true, 'canal' => AiMessage::CANAL_WHATSAPP,
        ]);

        return ConfirmacionPorTextoIaHelper::confirmar($turno['conversacion'], $siguiente, $tarjeta->id);
    }

    /**
     * 🔴 Ronda 2, punto 2. Se pausó SÓLO la campaña y los dos conjuntos siguen ACTIVE en Meta: reactivarla con
     * `objeto_ids=[campaña]` tiene que mostrar el presupuesto diario de lo que de verdad gasta ($ 10.000), no $ 0.
     *
     * @group meta
     * @test
     */
    public function presupuesto_total_cuenta_lo_que_ya_esta_activo()
    {
        $this->conector_con_anuncios();
        $this->registrar_embudo('PAUSED');
        $this->fake_meta($this->stubs_de_anuncios($this->stubs_del_embudo_en_meta([
            self::CONJUNTO_FRIO_ID        => ['status' => 'ACTIVE'],
            self::CONJUNTO_REMARKETING_ID => ['status' => 'ACTIVE'],
        ])));

        $propuesta = $this->proponer_gasto(['operacion' => 'activar', 'objeto_ids' => [self::CAMPANA_ID]]);

        $this->assertNotNull($propuesta['tarjeta'], $propuesta['texto']);

        $renglones = $this->presentacion_de($propuesta['tarjeta'])['renglones'];

        $this->assertSame('$ 10.000,00', $renglones['Presupuesto diario total'], 'Lo que ya gasta en Meta cuenta aunque no venga en objeto_ids.');
        $this->assertSame('$ 300.000,00', $renglones['Tope total de gasto']);
    }

    /**
     * 🔴 Ronda 2, punto 1 (fecha de fin). Si entre la propuesta y la confirmación alguien le puso o le cambió el
     * `end_time` a un conjunto en Meta, confirmar da 422 «Cambió» y no escribe nada.
     *
     * @group meta
     * @test
     */
    public function cambio_de_la_fecha_de_fin_entre_propuesta_y_confirmacion()
    {
        $fin = null;

        $this->conector_con_anuncios();
        $this->registrar_embudo('PAUSED');
        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph(self::CONJUNTO_FRIO_ID . '?*') => function () use (&$fin) {
                return Http::response(array_filter([
                    'id' => self::CONJUNTO_FRIO_ID, 'status' => 'PAUSED', 'daily_budget' => '800000', 'end_time' => $fin,
                ]), 200);
            },
        ] + $this->stubs_del_embudo_en_meta()));

        $propuesta = $this->proponer_activacion_de_ronda2();
        $this->assertNotNull($propuesta['tarjeta'], $propuesta['texto']);

        $fin = '2026-12-30T23:59:59-0300';

        $respuesta = $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno']);

        $respuesta->assertStatus(422);
        $this->assertStringContainsString('Cambió', $respuesta->getContent());
        $this->assertSame([], $this->escrituras_a_graph(), 'Con un cambio de por medio no se escribe NADA.');
    }

    /**
     * Propone la activación completa del embudo registrado.
     *
     * @return array
     */
    protected function proponer_activacion_de_ronda2()
    {
        return $this->proponer_gasto(['operacion' => 'activar', 'objeto_ids' => [
            self::CAMPANA_ID, self::CONJUNTO_FRIO_ID, self::CONJUNTO_REMARKETING_ID, self::ANUNCIO_FRIO_ID, self::ANUNCIO_REMARKETING_ID,
        ]]);
    }

    /**
     * Prepara la escena de la vigilancia con un `GET act_301/insights` que contesta según lo que se le pide.
     *
     * @param  \Closure  $respuesta  Recibe la query decodificada y devuelve las filas (`data`).
     * @return void
     */
    protected function escena_de_vigilancia(\Closure $respuesta)
    {
        $this->conector_con_anuncios();
        $this->registrar_embudo('ACTIVE');

        $this->fake_meta($this->stubs_de_anuncios($this->stubs_del_embudo_en_meta([
            self::CAMPANA_ID              => ['status' => 'ACTIVE', 'effective_status' => 'ACTIVE'],
            self::CONJUNTO_FRIO_ID        => ['status' => 'ACTIVE', 'effective_status' => 'ACTIVE'],
            self::CONJUNTO_REMARKETING_ID => ['status' => 'ACTIVE', 'effective_status' => 'ACTIVE'],
            self::ANUNCIO_FRIO_ID         => ['status' => 'ACTIVE', 'effective_status' => 'ACTIVE'],
            self::ANUNCIO_REMARKETING_ID  => ['status' => 'ACTIVE', 'effective_status' => 'ACTIVE'],
        ]) + [
            $this->patron_graph('act_301/insights*') => function ($pedido) use ($respuesta) {

                parse_str((string) parse_url($pedido->url(), PHP_URL_QUERY), $query);

                return Http::response(['data' => $respuesta($query)], 200);
            },
        ]));
    }

    /**
     * 🔴 Ronda 2, punto 3 (R3). El tope es de TODA LA VIDA de la campaña: el gasto se lee con `date_preset=maximum`. Una
     * campaña que gastó $ 280.000 en total pero sólo $ 50.000 en los últimos 17 días tiene que avisar.
     *
     * @group meta
     * @test
     */
    public function r3_lee_el_gasto_de_toda_la_vida()
    {
        $this->escena_de_vigilancia(function ($query) {

            if (!isset($query['level']) || $query['level'] !== 'campaign') {
                return [];
            }

            $de_toda_la_vida = isset($query['date_preset']) && $query['date_preset'] === 'maximum';

            return [[
                'campaign_id' => self::CAMPANA_ID, 'campaign_name' => self::COMERCIO . ' | Embudo',
                'spend' => $de_toda_la_vida ? '280000.00' : '50000.00',
            ]];
        });

        $this->artisan('meta:vigilar-campanas')->assertExitCode(0);

        $avisos = AiAvisoDelAsistente::where('owner_id', $this->dueno->id)->where('tipo', AiAvisoDelAsistente::TIPO_META_TOPE)->get();

        $this->assertCount(1, $avisos, 'La ventana de 17 días no alcanza: hay que leer todo lo gastado.');
        $this->assertSame([], $this->escrituras_a_graph(), 'R3 sólo avisa.');
    }

    /**
     * 🔴 Ronda 2, punto 3 (R2). «Los últimos 3 días» son hoy-2, hoy-1 y hoy: un gasto de hace 3 días (14/12) NO es
     * reciente y no alcanza para pausar.
     *
     * @group meta
     * @test
     */
    public function r2_los_ultimos_tres_dias_son_tres()
    {
        $this->escena_de_vigilancia(function ($query) {

            if (!isset($query['level']) || $query['level'] !== 'adset') {
                return [];
            }

            return [$this->fila_de_insights([
                'adset_id' => self::CONJUNTO_FRIO_ID, 'date_start' => '2026-12-14', 'date_stop' => '2026-12-14', 'spend' => '40000.00', 'actions' => [],
            ])];
        });

        DB::table('meta_objetos_publicitarios')->where('meta_id', self::CONJUNTO_FRIO_ID)->update(['presupuesto_diario' => 1000000]);

        $this->artisan('meta:vigilar-campanas')->assertExitCode(0);

        $this->assertSame([], $this->escrituras_a_graph(), 'Un gasto de hace 3 días no cuenta como reciente.');
        $this->assertSame('ACTIVE', $this->objeto_del_registro(self::CONJUNTO_FRIO_ID)->estado_meta);
    }

    /**
     * 🔴 Ronda 2, punto 4. Un «sí» con el bloque a la vista confirma la tarjeta de gasto por WhatsApp.
     *
     * @group meta
     * @test
     */
    public function gasto_confirma_por_whatsapp_con_el_bloque_a_la_vista()
    {
        $this->conector_con_anuncios();
        $this->registrar_embudo('PAUSED');
        $this->fake_meta($this->stubs_de_anuncios($this->stubs_del_embudo_en_meta()));

        $turno = $this->turno_de_whatsapp();
        $propuesta = $this->proponer_gasto(['operacion' => 'activar', 'objeto_ids' => [
            self::CAMPANA_ID, self::CONJUNTO_FRIO_ID, self::CONJUNTO_REMARKETING_ID, self::ANUNCIO_FRIO_ID, self::ANUNCIO_REMARKETING_ID,
        ]], $turno);

        $this->assertNotNull($propuesta['tarjeta'], $propuesta['texto']);

        $bloque = $propuesta['tarjeta']->datos['bloque'];

        $resultado = $this->confirmar_por_whatsapp($turno, $propuesta['tarjeta'], "Armé esto:\n" . $bloque);

        $this->assertTrue(!empty($resultado['ok']), 'Un sí con el bloque a la vista confirma: ' . json_encode($resultado));
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $propuesta['tarjeta']->fresh()->estado_guardado());
        $this->assertCount(5, $this->escrituras_a_graph());
    }

    /**
     * 🔴 Ronda 2, punto 4. Lo mismo con la tarjeta de la lista de clientes (guarda su bloque).
     *
     * @group meta
     * @test
     */
    public function lista_de_clientes_confirma_por_whatsapp_con_el_bloque_a_la_vista()
    {
        $this->conector_con_anuncios();
        DB::table('clients')->where('user_id', $this->dueno->id)->update(['email' => null, 'phone' => null]);
        Client::create(['name' => 'Juan Pérez', 'user_id' => $this->dueno->id, 'email' => 'juan@mail.com', 'phone' => '03444 15-123456']);

        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph('5501/users') => Http::response(['audience_id' => '5501', 'num_received' => 2, 'num_invalid_entries' => 0], 200),
        ]));

        $turno = $this->turno_de_whatsapp();
        $propuesta = $this->herramienta('proponer_lista_de_clientes_en_meta', [], $turno);
        $tarjeta = $this->tarjeta_del_turno($turno, 'lista_clientes_meta');

        $this->assertNotNull($tarjeta, $propuesta['texto']);
        $this->assertNotEmpty($tarjeta->datos['bloque'], 'La tarjeta guarda el bloque que el dueño tiene que ver.');

        $resultado = $this->confirmar_por_whatsapp($turno, $tarjeta, "Armé esto:\n" . $tarjeta->datos['bloque']);

        $this->assertTrue(!empty($resultado['ok']), 'Un sí con el bloque a la vista confirma: ' . json_encode($resultado));
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $tarjeta->fresh()->estado_guardado());
    }

    /**
     * 🔴 Ronda 2, punto 4. Si un mismo mensaje trae DOS tarjetas de gasto, un solo «sí» no confirma ninguna: se pide
     * elegir o confirmar de a una. Nada sale a Meta.
     *
     * @group meta
     * @test
     */
    public function un_si_no_confirma_dos_tarjetas_de_gasto()
    {
        $this->conector_con_anuncios();
        $this->registrar_embudo('PAUSED');
        $this->fake_meta($this->stubs_de_anuncios($this->stubs_del_embudo_en_meta()));

        $turno = $this->turno_de_whatsapp();

        $activar = $this->proponer_gasto(['operacion' => 'activar', 'objeto_ids' => [self::CAMPANA_ID, self::CONJUNTO_FRIO_ID]], $turno);
        $activar_tarjeta = $activar['tarjeta'];

        $tope = $this->proponer_gasto(['operacion' => 'tope', 'objeto_ids' => [self::CAMPANA_ID], 'tope_total' => 450000], $turno);

        $this->assertNotNull($activar_tarjeta, $activar['texto']);
        $this->assertNotNull($tope['tarjeta'], $tope['texto']);
        $this->assertNotSame($activar_tarjeta->id, $tope['tarjeta']->id);
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $activar_tarjeta->fresh()->estado_guardado(), 'Las dos esperan.');

        $resultado = $this->confirmar_por_whatsapp(
            $turno, $activar_tarjeta, $activar_tarjeta->datos['bloque'] . "\n\n" . $tope['tarjeta']->datos['bloque']
        );

        $this->assertTrue(empty($resultado['ok']), 'Un solo sí no confirma dos tarjetas de gasto: ' . json_encode($resultado));
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $activar_tarjeta->fresh()->estado_guardado());
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $tope['tarjeta']->fresh()->estado_guardado());
        $this->assertSame([], $this->escrituras_a_graph());
    }

    /**
     * 🔴 Ronda 2, punto 5. Si Meta falla a mitad del embudo (un 400 al crear el conjunto 2) y el agente reintenta, no
     * aparece una segunda campaña ni un segundo conjunto 1: lo ya registrado se reutiliza y sólo se crea lo que falta.
     *
     * @group meta
     * @test
     */
    public function armar_el_embudo_es_idempotente()
    {
        $fallar = true;
        $conjuntos_creados = 0;

        $this->conector_con_anuncios();
        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph(self::CAMPANA_ID . '?*') => Http::response(['id' => self::CAMPANA_ID, 'status' => 'PAUSED'], 200),
            $this->patron_graph('act_301/adsets') => function () use (&$fallar, &$conjuntos_creados) {

                if ($fallar && $conjuntos_creados >= 1) {

                    return Http::response(['error' => ['message' => 'Invalid parameter', 'code' => 100, 'error_subcode' => 1815857]], 400);
                }

                $conjuntos_creados++;

                return Http::response(['id' => (string) (5200 + $conjuntos_creados)], 200);
            },
        ]));

        $turno = $this->turno_del_agente();

        $primero = $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo(), $turno);
        $this->assertTrue($primero['rechazada'], 'El conjunto 2 falló: ' . $primero['texto']);

        $fallar = false;

        $segundo = $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo(), $turno);
        $this->assertFalse($segundo['rechazada'], $segundo['texto']);

        $this->assertCount(1, $this->cuerpos_de('POST', 'act_301/campaigns'), 'No se crea una segunda campaña.');

        $nombres = array_map(function ($cuerpo) {
            return $cuerpo['name'];
        }, $this->cuerpos_de('POST', 'act_301/adsets'));

        $this->assertSame(1, count(array_keys($nombres, self::COMERCIO . ' | Embudo | 1 Frío')), 'El conjunto 1 Frío no se vuelve a crear.');
        $this->assertCount(1, $this->registro_publicitario('campaign'));
        $this->assertCount(2, $this->registro_publicitario('adset'));
    }

    /**
     * 🔴 Ronda 2, punto 1. Registro y Meta distintos desde antes de proponer: la primera tarjeta se frena con 422
     * «Cambió» y deja el registro como está Meta (sin escribir en Meta); la segunda tarjeta muestra lo de Meta y se
     * confirma con 200.
     *
     * @group meta
     * @test
     */
    public function el_cambio_deja_el_registro_al_dia_y_la_segunda_tarjeta_confirma()
    {
        $this->conector_con_anuncios();
        $this->registrar_embudo('PAUSED');
        $this->fake_meta($this->stubs_de_anuncios($this->stubs_del_embudo_en_meta([
            self::CONJUNTO_FRIO_ID => ['daily_budget' => '900000'],
            self::CAMPANA_ID       => ['spend_cap' => '40000000'],
        ])));

        $primera = $this->proponer_activacion_de_ronda2();
        $this->assertNotNull($primera['tarjeta'], $primera['texto']);

        $this->confirmar_tarjeta($primera['tarjeta'], $primera['turno'])->assertStatus(422);
        $this->assertSame([], $this->escrituras_a_graph(), 'El 422 no escribe nada en Meta.');

        $this->assertSame(900000, (int) $this->objeto_del_registro(self::CONJUNTO_FRIO_ID)->presupuesto_diario, 'El registro quedó como Meta.');
        $this->assertSame(40000000, (int) $this->objeto_del_registro(self::CAMPANA_ID)->spend_cap);

        $segunda = $this->proponer_activacion_de_ronda2();
        $this->assertNotNull($segunda['tarjeta'], $segunda['texto']);
        $this->assertNotSame($primera['tarjeta']->id, $segunda['tarjeta']->id);

        $renglones = $this->presentacion_de($segunda['tarjeta'])['renglones'];
        $this->assertSame('$ 11.000,00', $renglones['Presupuesto diario total'], '9.000 + 2.000 de Meta.');
        $this->assertSame('$ 400.000,00', $renglones['Tope total de gasto']);
        $this->assertStringContainsString('$ 400.000,00', $segunda['tarjeta']->datos['bloque']);

        $this->confirmar_tarjeta($segunda['tarjeta'], $segunda['turno'])->assertStatus(200);
        $this->assertCount(5, $this->escrituras_a_graph());
    }

    /**
     * 🔴 Ronda 2, punto 5. Lo borrado o archivado, o creado hace más de 7 días, no se reutiliza: se arma otro embudo.
     *
     * @group meta
     * @test
     */
    public function no_reutiliza_lo_archivado_ni_lo_viejo()
    {
        $this->conector_con_anuncios();
        $this->fake_meta($this->stubs_de_anuncios());

        $this->objeto_publicitario('campaign', '4001', ['nombre' => self::COMERCIO . ' | Embudo', 'estado_meta' => 'ARCHIVED']);
        $this->objeto_publicitario('campaign', '4002', ['nombre' => self::COMERCIO . ' | Embudo', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']);

        $resultado = $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo());

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);
        $this->assertCount(1, $this->cuerpos_de('POST', 'act_301/campaigns'), 'Se creó una campaña nueva.');
    }

    /**
     * 🔴 Ronda 3, punto 1. Con el mismo pedido y el embudo en pausa se retoma lo que ya hay: no se crea nada y el texto
     * habla de lo que quedó en Meta.
     *
     * @group meta
     * @test
     */
    public function reutiliza_con_el_mismo_pedido_en_pausa()
    {
        $this->conector_con_anuncios();
        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph(self::CAMPANA_ID . '?*') => Http::response(['id' => self::CAMPANA_ID, 'status' => 'PAUSED'], 200),
        ]));

        $turno = $this->turno_del_agente();

        $this->assertFalse($this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo(), $turno)['rechazada']);
        $segundo = $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo(), $turno);

        $this->assertFalse($segundo['rechazada'], $segundo['texto']);
        $this->assertStringContainsString('Retomé', $segundo['texto']);
        $this->assertCount(1, $this->cuerpos_de('POST', 'act_301/campaigns'));
        $this->assertCount(2, $this->cuerpos_de('POST', 'act_301/adsets'));
    }

    /**
     * 🔴 Ronda 3, punto 1. Si el embudo ya está ACTIVE no se crea nada ni se reutiliza: avisa que está activo y muestra
     * los valores reales del registro (no los del pedido nuevo).
     *
     * @group meta
     * @test
     */
    public function con_la_campana_activa_no_crea_y_avisa()
    {
        $this->conector_con_anuncios();
        $this->fake_meta($this->stubs_de_anuncios());

        $turno = $this->turno_del_agente();

        $this->assertFalse($this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo(), $turno)['rechazada']);

        DB::table('meta_objetos_publicitarios')->where('nivel', 'campaign')->update(['estado_meta' => 'ACTIVE']);

        $segundo = $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo(['tope_total' => 900000]), $turno);

        $this->assertTrue($segundo['rechazada'], $segundo['texto']);
        $this->assertStringContainsString('Ya existe un embudo activo', $segundo['texto']);
        $this->assertStringContainsString('300.000', $segundo['texto'], 'Muestra el tope real del registro.');
        $this->assertStringNotContainsString('900.000', $segundo['texto']);
        $this->assertCount(1, $this->cuerpos_de('POST', 'act_301/campaigns'));
    }

    /**
     * 🔴 Ronda 3, punto 1. En pausa pero con otros parámetros: se arma un embudo nuevo con otro nombre (lleva la fecha) y
     * el viejo no se toca.
     *
     * @group meta
     * @test
     */
    public function con_otros_parametros_arma_uno_nuevo_con_otro_nombre()
    {
        $this->conector_con_anuncios();
        $this->fake_meta($this->stubs_de_anuncios());

        $turno = $this->turno_del_agente();

        $this->assertFalse($this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo(), $turno)['rechazada']);
        $segundo = $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo(['tope_total' => 400000]), $turno);

        $this->assertFalse($segundo['rechazada'], $segundo['texto']);

        $campanas = $this->cuerpos_de('POST', 'act_301/campaigns');

        $this->assertCount(2, $campanas);
        $this->assertSame(self::COMERCIO . ' | Embudo', $campanas[0]['name']);
        $this->assertStringContainsString('17/12/2026', $campanas[1]['name']);
        $this->assertSame(40000000, (int) $campanas[1]['spend_cap']);
        $this->assertCount(2, $this->registro_publicitario('campaign'));
        $this->assertStringContainsString('400.000', $segundo['texto']);
    }

    /**
     * 🔴 Ronda 3, punto 2. La herramienta de la lista de clientes le pide al modelo que pegue el bloque tal cual, y su
     * respuesta devuelve el bloque con la misma nota que la de gasto.
     *
     * @group meta
     * @test
     */
    public function la_lista_de_clientes_pide_pegar_el_bloque()
    {
        $this->conector_con_anuncios();
        DB::table('clients')->where('user_id', $this->dueno->id)->update(['email' => null, 'phone' => null]);
        Client::create(['name' => 'Juan Pérez', 'user_id' => $this->dueno->id, 'email' => 'juan@mail.com', 'phone' => '03444 15-123456']);
        $this->registrar_embudo('PAUSED');
        $this->fake_meta($this->stubs_de_anuncios($this->stubs_del_embudo_en_meta()));

        foreach (\App\Services\AsistenteIa\HerramientasDeMeta::definiciones(false) as $definicion) {

            if ($definicion['name'] === 'proponer_lista_de_clientes_en_meta') {

                $this->assertStringContainsString('pegá en tu mensaje el bloque que devuelve, tal cual', $definicion['description']);
            }
        }

        $lista = $this->herramienta('proponer_lista_de_clientes_en_meta', []);
        $gasto = $this->proponer_gasto(['operacion' => 'activar', 'objeto_ids' => [self::CAMPANA_ID]]);

        $this->assertNotEmpty($lista['datos']['bloque'], $lista['texto']);
        $this->assertNotEmpty($gasto['datos']['bloque'], $gasto['texto']);
        $this->assertNotEmpty($lista['datos']['nota_del_bloque']);
        $this->assertSame($gasto['datos']['nota_del_bloque'], $lista['datos']['nota_del_bloque'], 'La misma nota que gasto_meta.');
        $this->assertSame($lista['datos']['nota'], $gasto['datos']['nota']);
    }

    /**
     * 🔴 Ronda 4. La huella cubre todo el pedido: con la misma ubicación, el mismo tope y los mismos presupuestos pero otra
     * edad se arma un embudo nuevo con otro nombre (y lo mismo pasaría con géneros o público ampliado).
     *
     * @group meta
     * @test
     */
    public function otra_edad_es_otro_embudo()
    {
        $this->conector_con_anuncios();
        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph(self::CAMPANA_ID . '?*') => Http::response(['id' => self::CAMPANA_ID, 'status' => 'PAUSED'], 200),
        ]));

        $turno = $this->turno_del_agente();

        $this->assertFalse($this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo(), $turno)['rechazada']);
        $segundo = $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo(['edad_min' => 30, 'edad_max' => 60]), $turno);

        $this->assertFalse($segundo['rechazada'], $segundo['texto']);

        $campanas = $this->cuerpos_de('POST', 'act_301/campaigns');

        $this->assertCount(2, $campanas, 'Otra edad, otra segmentación: otro embudo.');
        $this->assertNotSame($campanas[0]['name'], $campanas[1]['name']);
    }

    /**
     * 🔴 Ronda 4. Una campaña PAUSED en el registro pero ACTIVE en Meta no se retoma: no crea nada y avisa que está activa.
     *
     * @group meta
     * @test
     */
    public function pausada_en_el_registro_pero_activa_en_meta_no_se_retoma()
    {
        $estado_en_meta = 'PAUSED';

        $this->conector_con_anuncios();
        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph(self::CAMPANA_ID . '?*') => function () use (&$estado_en_meta) {
                return Http::response(['id' => self::CAMPANA_ID, 'status' => $estado_en_meta], 200);
            },
        ]));

        $turno = $this->turno_del_agente();

        $this->assertFalse($this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo(), $turno)['rechazada']);

        $estado_en_meta = 'ACTIVE';

        $segundo = $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo(), $turno);

        $this->assertTrue($segundo['rechazada'], $segundo['texto']);
        $this->assertStringContainsString('Ya existe un embudo activo', $segundo['texto']);
        $this->assertCount(1, $this->cuerpos_de('POST', 'act_301/campaigns'));
        $this->assertCount(2, $this->cuerpos_de('POST', 'act_301/adsets'));
        $this->assertSame('ACTIVE', $this->objeto_del_registro(self::CAMPANA_ID)->estado_meta, 'El registro quedó como Meta.');
    }
}
