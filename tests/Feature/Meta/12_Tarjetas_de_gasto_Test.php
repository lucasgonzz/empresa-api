<?php

namespace Tests\Feature\Meta;

use App\Http\Controllers\Helpers\asistente_ia\ConfirmacionDeterministaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ConfirmacionPorTextoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\EjecutorAccionesIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-campanas-agente (14/12/2026), ETAPA E1 — CA7 a CA10 y CA19 del plan: la tarjeta `gasto_meta`, la ÚNICA
 * puerta a activar, subir un presupuesto o subir un tope.
 *
 * Contrato que fija (plan D3/D4, con las enmiendas):
 *   - `AiMessageAction::TIPO_GASTO_META = 'gasto_meta'` y `TIPO_LISTA_CLIENTES_META = 'lista_clientes_meta'`; los dos
 *     en `HerramientasDeCarga::NUNCA_AUTO_CONFIRMABLES`, al FINAL de `EjecutorAccionesIaHelper::TIPOS_DE_DOS_ETAPAS`
 *     y en la constante nueva `HerramientasDeCarga::TIPOS_DE_GASTO_META`; NO en `TIPOS_DE_ENVIO`.
 *   - `proponer_gasto_en_meta {operacion: activar|presupuesto|tope, objeto_ids[], presupuesto_diario?, tope_total?,
 *     fecha_fin?}` (importes en PESOS) deja la tarjeta y no escribe en Meta. Presentación (renglones por etiqueta):
 *     «Qué», «Campaña», «Conjuntos», «Presupuesto diario total» ($ 10.000,00), «Tope total de gasto» ($ 300.000,00),
 *     «Fecha de fin» («Sin fecha de fin: corre hasta llegar al tope» o dd/mm/aaaa) y «Moneda»; aviso: «Desde que
 *     confirmes, Meta empieza a cobrar a la tarjeta de tu cuenta publicitaria hasta el tope.».
 *   - Al confirmar (ruta real `POST api/ai-conversations/{id}/acciones/{id}/confirmar`): relee de Meta, UN `GET <id>`
 *     por objeto con `fields` que incluya `status`, `daily_budget`, `spend_cap` y `end_time`; si algo difiere de lo que
 *     decía la tarjeta (y no está ya en el valor pedido) responde 422 con «Cambió» y no escribe; si no, escribe con
 *     la autorización (`POST <id> {status: ACTIVE}` / `{daily_budget}` / `{spend_cap}`), un objeto que ya está en el
 *     valor pedido no se reescribe, y un fallo parcial se informa («parcial») sin reintentar solo.
 *   - Sólo se opera sobre objetos del registro `meta_objetos_publicitarios` del dueño (D7): lo ajeno se rechaza (CA19).
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta.
 *
 * @group meta
 */
class Tarjetas_de_gasto_Test extends MetaTestCase
{
    /** El aviso fijo de la tarjeta (plan D4). */
    const AVISO = 'Desde que confirmes, Meta empieza a cobrar a la tarjeta de tu cuenta publicitaria hasta el tope.';

    /**
     * La escena base: dueño conectado con anuncios, embudo registrado en pausa (campaña 5101, conjuntos 5201 y 5202,
     * anuncios 5301 y 5302) y los stubs de Meta de esos cinco objetos.
     *
     * @param  array  $campos_por_id  Lo que Meta devuelve hoy de cada objeto, pisando el estado por defecto.
     * @param  string  $estado_registrado  Estado conocido de todos en el registro local.
     * @param  array  $stubs_extra  Stubs que van POR DELANTE de los de la escena (un segundo `Http::fake()` quedaría
     *                              tapado por el comodín 599 del primero: todo se registra de una vez).
     * @return void
     */
    protected function escena($campos_por_id = [], $estado_registrado = 'PAUSED', array $stubs_extra = [])
    {
        $this->conector_con_anuncios();
        $this->registrar_embudo($estado_registrado);
        $this->fake_meta($this->stubs_de_anuncios($stubs_extra + $this->stubs_del_embudo_en_meta($campos_por_id)));
    }

    /**
     * Los cinco ids del embudo, para `objeto_ids` de una activación.
     *
     * @return array<int,string>
     */
    protected function ids_del_embudo()
    {
        return [self::CAMPANA_ID, self::CONJUNTO_FRIO_ID, self::CONJUNTO_REMARKETING_ID, self::ANUNCIO_FRIO_ID, self::ANUNCIO_REMARKETING_ID];
    }

    /**
     * Propone la activación completa del embudo.
     *
     * @param  array  $extra  Campos extra del input (`fecha_fin`…).
     * @return array  Resultado de `proponer_gasto()`.
     */
    protected function proponer_activacion(array $extra = [])
    {
        return $this->proponer_gasto(array_merge(['operacion' => 'activar', 'objeto_ids' => $this->ids_del_embudo()], $extra));
    }

    /**
     * Cuántas veces se escribió en cada ruta numérica (`[id => cantidad]`).
     *
     * @return array<string,int>
     */
    protected function escrituras_por_id()
    {
        $cuenta = [];

        foreach ($this->escrituras_con_ruta() as $escritura) {
            $cuenta[$escritura['ruta']] = isset($cuenta[$escritura['ruta']]) ? $cuenta[$escritura['ruta']] + 1 : 1;
        }

        return $cuenta;
    }

    /**
     * 🔴 CA10. El tipo vive en todas las listas que corresponden y en ninguna de las que no: nunca se auto-confirma,
     * va por dos etapas (al final de la lista), el grupo de gasto lo trata como un envío con sí explícito y NO es un
     * envío a clientes (cambiaría la lógica de destinatarios).
     *
     * @group meta
     * @test
     */
    public function tipos_en_listas()
    {
        $this->assertSame('gasto_meta', AiMessageAction::TIPO_GASTO_META);
        $this->assertSame('lista_clientes_meta', AiMessageAction::TIPO_LISTA_CLIENTES_META);

        foreach ([AiMessageAction::TIPO_GASTO_META, AiMessageAction::TIPO_LISTA_CLIENTES_META] as $tipo) {

            $this->assertContains($tipo, HerramientasDeCarga::NUNCA_AUTO_CONFIRMABLES, $tipo . ': nunca se auto-confirma.');
            $this->assertContains($tipo, HerramientasDeCarga::TIPOS_DE_GASTO_META, $tipo . ': va en TIPOS_DE_GASTO_META.');
            $this->assertContains($tipo, EjecutorAccionesIaHelper::TIPOS_DE_DOS_ETAPAS, $tipo . ': sale a Meta, va por dos etapas.');
            $this->assertNotContains($tipo, HerramientasDeCarga::TIPOS_DE_ENVIO, $tipo . ' NO es un envío a clientes.');
            $this->assertNotContains($tipo, HerramientasDeCarga::AUTO_CONFIRMABLES_DIRECTO);
        }

        // Al final de la lista de dos etapas, en este orden (lo mismo que fija el test 42 del chat).
        $dos_etapas = EjecutorAccionesIaHelper::TIPOS_DE_DOS_ETAPAS;
        // (E4 suma después de estas dos la tarjeta de publicar un reel: lo que ya estaba no se mueve, sólo se agrega al final.)
        $this->assertSame(
            [AiMessageAction::TIPO_GASTO_META, AiMessageAction::TIPO_LISTA_CLIENTES_META, AiMessageAction::TIPO_PUBLICACION_VIDEO_META],
            array_slice($dos_etapas, -3)
        );
        $this->assertSame(AiMessageAction::TIPO_PUBLICACION_META, $dos_etapas[count($dos_etapas) - 4], 'Lo que ya estaba no se mueve.');
    }

    /**
     * 🔴 CA7. Proponer la activación deja la tarjeta `gasto_meta` con todos los renglones y el aviso, y NO escribe
     * nada en Meta; con el dueño en modo «directo» tampoco se confirma sola.
     *
     * @group meta
     * @test
     */
    public function tarjeta_de_activar_con_sus_renglones()
    {
        $this->escena();
        $this->dueno->agente_confianza = 'directo';
        $this->dueno->save();

        $propuesta = $this->proponer_activacion();

        $this->assertFalse($propuesta['rechazada'], $propuesta['texto']);
        $this->assertNotNull($propuesta['tarjeta'], 'Tiene que dejar una tarjeta gasto_meta.');
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $propuesta['tarjeta']->estado, 'Ni en modo directo se confirma sola.');
        $this->assertSame([], $this->escrituras_a_graph(), 'Proponer no escribe en Meta.');

        $presentacion = $this->presentacion_de($propuesta['tarjeta']);
        $renglones = $presentacion['renglones'];

        foreach (['Qué', 'Campaña', 'Conjuntos', 'Presupuesto diario total', 'Tope total de gasto', 'Fecha de fin', 'Moneda'] as $etiqueta) {
            $this->assertArrayHasKey($etiqueta, $renglones, 'Falta el renglón «' . $etiqueta . '».');
        }

        $this->assertStringContainsString(self::COMERCIO . ' | Embudo', $renglones['Campaña']);
        $this->assertStringContainsString('1 Frío', $renglones['Conjuntos']);
        $this->assertStringContainsString('2 Remarketing', $renglones['Conjuntos']);
        $this->assertStringContainsString('$ 8.000,00', $renglones['Conjuntos']);
        $this->assertStringContainsString('$ 2.000,00', $renglones['Conjuntos']);
        $this->assertSame('$ 10.000,00', $renglones['Presupuesto diario total']);
        $this->assertSame('$ 300.000,00', $renglones['Tope total de gasto']);
        $this->assertSame('Sin fecha de fin: corre hasta llegar al tope', $renglones['Fecha de fin']);
        $this->assertSame('ARS', $renglones['Moneda']);
        $this->assertSame(self::AVISO, $presentacion['aviso']);
    }

    /**
     * 🔴 CA7. Confirmar por la ruta real relee cada objeto y manda `status=ACTIVE` a la campaña, a los conjuntos y a
     * los anuncios listados (uno por objeto, y nada más), con el token del comercio; el registro queda `ACTIVE`.
     *
     * @group meta
     * @test
     */
    public function activar_con_tarjeta()
    {
        $this->escena();

        $propuesta = $this->proponer_activacion();
        $this->assertNotNull($propuesta['tarjeta'], $propuesta['texto']);

        $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno'])->assertStatus(200);

        // Relee: un GET por objeto con los cuatro campos que se comparan.
        foreach ($this->ids_del_embudo() as $id) {

            $lectura = $this->pedido_a('GET', $id);

            $this->assertNotNull($lectura, 'Tiene que releer ' . $id . ' antes de escribir.');
            $this->assertSame(self::TOKEN, $this->bearer_de($lectura));

            foreach (['status', 'daily_budget', 'spend_cap', 'end_time'] as $campo) {
                $this->assertStringContainsString($campo, $this->query_de($lectura)['fields'], 'La relectura de ' . $id . ' pide ' . $campo . '.');
            }
        }

        // Escribe: una vez por objeto, sólo el status, con el token del comercio.
        $this->assertEquals(
            array_fill_keys($this->ids_del_embudo(), 1),
            $this->escrituras_por_id(),
            'Una escritura por objeto listado y ninguna otra.'
        );

        foreach ($this->ids_del_embudo() as $id) {

            $this->assertSame(['status' => 'ACTIVE'], $this->escrito_en($id), 'A ' . $id . ' sólo se le manda el status.');
            $this->assertSame(self::TOKEN, $this->bearer_de($this->pedido_a('POST', $id)));
            $this->assertSame('ACTIVE', $this->objeto_del_registro($id)->estado_meta, 'El registro queda ACTIVE: ' . $id);
        }

        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $propuesta['tarjeta']->fresh()->estado_guardado());
    }

    /**
     * 🔴 CA7. Confirmar dos veces la misma tarjeta no repite ninguna escritura.
     *
     * @group meta
     * @test
     */
    public function doble_confirmacion()
    {
        $this->escena();

        $propuesta = $this->proponer_activacion();
        $this->assertNotNull($propuesta['tarjeta'], $propuesta['texto']);

        $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno'])->assertStatus(200);
        $escrituras = count($this->escrituras_a_graph());
        $this->assertSame(5, $escrituras);

        $segunda = $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno']);

        $this->assertNotSame(500, $segunda->getStatusCode(), 'Reconfirmar no es un error del servidor.');
        $this->assertCount($escrituras, $this->escrituras_a_graph(), 'Reconfirmar no repite escrituras.');
    }

    /**
     * 🔴 CA7. Un objeto que en Meta YA está en el valor pedido (alguien activó ese anuncio a mano un instante antes)
     * no se vuelve a escribir; el resto sí, y no es un «Cambió».
     *
     * @group meta
     * @test
     */
    public function objeto_ya_activo_no_se_reescribe()
    {
        $this->escena([self::ANUNCIO_FRIO_ID => ['status' => 'ACTIVE']]);

        $propuesta = $this->proponer_activacion();
        $this->assertNotNull($propuesta['tarjeta'], $propuesta['texto']);

        $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno'])->assertStatus(200);

        $escritos = $this->escrituras_por_id();

        $this->assertArrayNotHasKey(self::ANUNCIO_FRIO_ID, $escritos, 'El que ya está ACTIVE no se reescribe.');
        $this->assertCount(4, $escritos, 'Los otros cuatro sí.');
        $this->assertSame('ACTIVE', $this->objeto_del_registro(self::ANUNCIO_FRIO_ID)->estado_meta, 'El registro refleja lo que Meta tiene.');
    }

    /**
     * 🔴 CA8. Si entre la propuesta y la confirmación el presupuesto del conjunto 1 Frío cambió en Meta (800000 →
     * 900000), confirmar devuelve 422 con «Cambió» y NO escribe nada; la tarjeta sigue esperando.
     *
     * @group meta
     * @test
     */
    public function cambio_entre_propuesta_y_confirmacion()
    {
        $this->escena([self::CONJUNTO_FRIO_ID => ['daily_budget' => '900000']]);

        $propuesta = $this->proponer_activacion();
        $this->assertNotNull($propuesta['tarjeta'], $propuesta['texto']);

        $respuesta = $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno']);

        $respuesta->assertStatus(422);
        $this->assertStringContainsString('Cambió', $respuesta->getContent());
        $this->assertSame([], $this->escrituras_a_graph(), 'Con un cambio de por medio no se escribe NADA.');
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $propuesta['tarjeta']->fresh()->estado_guardado(), 'La tarjeta sigue esperando.');
        $this->assertSame('PAUSED', $this->objeto_del_registro(self::CAMPANA_ID)->estado_meta);
    }

    /**
     * 🔴 CA8. Lo mismo con el tope de la campaña (30.000.000 → 40.000.000).
     *
     * @group meta
     * @test
     */
    public function cambio_del_tope_entre_propuesta_y_confirmacion()
    {
        $this->escena([self::CAMPANA_ID => ['spend_cap' => '40000000']]);

        $propuesta = $this->proponer_activacion();
        $this->assertNotNull($propuesta['tarjeta'], $propuesta['texto']);

        $respuesta = $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno']);

        $respuesta->assertStatus(422);
        $this->assertStringContainsString('Cambió', $respuesta->getContent());
        $this->assertSame([], $this->escrituras_a_graph());
    }

    /**
     * 🔴 CA7 (fecha de fin). Con `fecha_fin` la tarjeta la muestra como dd/mm/aaaa y al confirmar los conjuntos
     * reciben su `end_time` (lo que la tarjeta promete es lo que se hace).
     *
     * @group meta
     * @test
     */
    public function activar_con_fecha_de_fin()
    {
        $this->escena();

        $propuesta = $this->proponer_activacion(['fecha_fin' => '2026-12-31']);
        $this->assertNotNull($propuesta['tarjeta'], $propuesta['texto']);

        $this->assertSame('31/12/2026', $this->presentacion_de($propuesta['tarjeta'])['renglones']['Fecha de fin']);

        $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno'])->assertStatus(200);

        foreach ([self::CONJUNTO_FRIO_ID, self::CONJUNTO_REMARKETING_ID] as $conjunto) {

            $escrito = $this->escrito_en($conjunto);

            $this->assertSame('ACTIVE', $escrito['status']);
            $this->assertArrayHasKey('end_time', $escrito, 'El conjunto ' . $conjunto . ' recibe la fecha de fin de la tarjeta.');
            $this->assertSame(0, strpos((string) $escrito['end_time'], '2026-12-31'));
        }
    }

    /**
     * 🔴 CA9. Subir el presupuesto del conjunto 1 Frío a ARS 10.000 y el tope de la campaña a ARS 450.000 va SÓLO por
     * tarjeta, y al confirmar manda exactamente `{daily_budget: 1000000}` y `{spend_cap: 45000000}`.
     *
     * @group meta
     * @test
     */
    public function presupuesto_y_tope()
    {
        $this->escena();

        // Presupuesto.
        $presupuesto = $this->proponer_gasto([
            'operacion' => 'presupuesto', 'objeto_ids' => [self::CONJUNTO_FRIO_ID], 'presupuesto_diario' => 10000,
        ]);

        $this->assertFalse($presupuesto['rechazada'], $presupuesto['texto']);
        $this->assertNotNull($presupuesto['tarjeta']);
        $this->assertSame([], $this->escrituras_a_graph(), 'Proponer no escribe.');
        $this->assertStringContainsString('$ 10.000,00', json_encode($this->presentacion_de($presupuesto['tarjeta']), JSON_UNESCAPED_UNICODE));

        $this->confirmar_tarjeta($presupuesto['tarjeta'], $presupuesto['turno'])->assertStatus(200);

        $this->assertSame([self::CONJUNTO_FRIO_ID => 1], $this->escrituras_por_id());
        $this->assertSame(['daily_budget' => 1000000], $this->escrito_en(self::CONJUNTO_FRIO_ID));
        $this->assertSame(1000000, (int) $this->objeto_del_registro(self::CONJUNTO_FRIO_ID)->presupuesto_diario);

        // Tope.
        $tope = $this->proponer_gasto([
            'operacion' => 'tope', 'objeto_ids' => [self::CAMPANA_ID], 'tope_total' => 450000,
        ]);

        $this->assertFalse($tope['rechazada'], $tope['texto']);
        $this->assertNotNull($tope['tarjeta']);
        $this->assertStringContainsString('$ 450.000,00', json_encode($this->presentacion_de($tope['tarjeta']), JSON_UNESCAPED_UNICODE));

        $this->confirmar_tarjeta($tope['tarjeta'], $tope['turno'])->assertStatus(200);

        $this->assertSame(['daily_budget' => 1000000], $this->escrito_en(self::CONJUNTO_FRIO_ID), 'El presupuesto no se vuelve a escribir.');
        $this->assertSame(['spend_cap' => 45000000], $this->escrito_en(self::CAMPANA_ID));
        $this->assertSame(45000000, (int) $this->objeto_del_registro(self::CAMPANA_ID)->spend_cap);
    }

    /**
     * 🔴 CA9. `editar_conjunto_en_meta` con un presupuesto NO lo aplica: devuelve un error que deriva a la tarjeta
     * (`proponer_gasto_en_meta`) y no sale ningún pedido.
     *
     * @group meta
     * @test
     */
    public function editar_conjunto_con_presupuesto_deriva_a_la_tarjeta()
    {
        $this->escena();

        $resultado = $this->herramienta('editar_conjunto_en_meta', [
            'conjunto_id' => self::CONJUNTO_FRIO_ID, 'presupuesto_diario' => 5000,
        ]);

        $this->assertRechazada($resultado, 'El presupuesto no se edita por la herramienta libre');
        $this->assertStringContainsString('proponer_gasto_en_meta', $resultado['texto']);
        $this->assertSame([], $this->escrituras_a_graph());
    }

    /**
     * 🔴 CA10. Por el canal MCP una tarjeta de gasto NUNCA se confirma, y por WhatsApp sólo con un sí explícito: un
     * «gracias» no confirma; tampoco un «sí» si el dueño no tenía el bloque a la vista. En todos, nada sale a Meta y la
     * tarjeta sigue esperando.
     *
     * @group meta
     * @test
     */
    public function por_mcp_y_por_whatsapp()
    {
        $this->escena();

        foreach ([[AiMessage::CANAL_MCP, 'sí', 'MCP'], [AiMessage::CANAL_WHATSAPP, 'gracias', null], [AiMessage::CANAL_WHATSAPP, 'sí', null]] as $caso) {

            list($canal, $respuesta_del_dueno, $menciona) = $caso;

            // [propuso][sí del dueño][assistant que lo contesta], todo en el canal.
            $conversacion = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);
            $propuso = AiMessage::create([
                'ai_conversation_id' => $conversacion->id, 'rol' => 'assistant', 'estado' => 'listo',
                'contenido' => 'Listo.', 'acciones_habilitadas' => true, 'canal' => $canal,
            ]);
            $turno = ['conversacion' => $conversacion, 'assistant' => $propuso];

            $propuesta = $this->proponer_gasto(['operacion' => 'activar', 'objeto_ids' => $this->ids_del_embudo()], $turno);

            $this->assertNotNull($propuesta['tarjeta'], $canal . ': ' . $propuesta['texto']);

            AiMessage::create([
                'ai_conversation_id' => $conversacion->id, 'rol' => 'user', 'estado' => 'listo',
                'contenido' => $respuesta_del_dueno, 'canal' => $canal,
            ]);
            $siguiente = AiMessage::create([
                'ai_conversation_id' => $conversacion->id, 'rol' => 'assistant', 'estado' => 'pendiente',
                'contenido' => '', 'acciones_habilitadas' => true, 'canal' => $canal,
            ]);

            $intento = ConfirmacionPorTextoIaHelper::confirmar($conversacion, $siguiente, $propuesta['tarjeta']->id);

            $this->assertTrue(empty($intento['ok']), $canal . ' «' . $respuesta_del_dueno . '» no confirma una tarjeta de gasto: ' . json_encode($intento));
            $this->assertNotEmpty($intento['error']);

            if (!is_null($menciona)) {
                $this->assertStringContainsString($menciona, $intento['error']);
            }

            $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $propuesta['tarjeta']->fresh()->estado_guardado());
        }

        $this->assertSame([], $this->escrituras_a_graph(), 'Ningún intento por texto escribió en Meta.');
    }

    /**
     * 🔴 CA10. La confirmación determinista (un «dale» interpretado por código, sin pasar por el modelo) no confirma
     * una tarjeta de gasto: el tipo es nunca auto-confirmable y el turno sigue por el modelo.
     *
     * @group meta
     * @test
     */
    public function la_confirmacion_determinista_no_la_confirma()
    {
        $this->escena();

        $conversacion = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);
        $propuso = AiMessage::create([
            'ai_conversation_id' => $conversacion->id, 'rol' => 'assistant', 'estado' => 'listo',
            'contenido' => 'Listo.', 'acciones_habilitadas' => true, 'canal' => AiMessage::CANAL_WHATSAPP,
        ]);

        $propuesta = $this->proponer_gasto(['operacion' => 'activar', 'objeto_ids' => $this->ids_del_embudo()], ['conversacion' => $conversacion, 'assistant' => $propuso]);
        $this->assertNotNull($propuesta['tarjeta'], $propuesta['texto']);

        AiMessage::create(['ai_conversation_id' => $conversacion->id, 'rol' => 'user', 'estado' => 'listo', 'contenido' => 'dale', 'canal' => AiMessage::CANAL_WHATSAPP]);
        $siguiente = AiMessage::create([
            'ai_conversation_id' => $conversacion->id, 'rol' => 'assistant', 'estado' => 'pendiente',
            'contenido' => '', 'acciones_habilitadas' => true, 'canal' => AiMessage::CANAL_WHATSAPP,
        ]);

        $this->assertNull(ConfirmacionDeterministaIaHelper::quizas_confirmar($conversacion, $siguiente), 'Un «dale» suelto no activa anuncios.');
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $propuesta['tarjeta']->fresh()->estado_guardado());
        $this->assertSame([], $this->escrituras_a_graph());
    }

    /**
     * 🔴 CA19. Activar o editar un objeto que NO está en el registro del dueño (lo creó él a mano en el Administrador
     * de anuncios, o es de otro comercio) devuelve un error claro y no deja tarjeta ni escribe; PAUSARLO sí funciona.
     *
     * @group meta
     * @test
     */
    public function objetos_ajenos()
    {
        // El objeto 999000 (creado a mano por el dueño en Meta) acepta escrituras: sirve para probar que PAUSAR sí pasa.
        $this->escena([], 'PAUSED', [$this->patron_graph('999000') => Http::response(['success' => true], 200)]);

        $otro_dueno = User::create([
            'name' => 'Otro comercio', 'email' => 'meta-otro-' . uniqid() . '@test.local', 'password' => Hash::make('secret'),
        ]);
        $this->objeto_publicitario('adset', '7777', ['owner_id' => $otro_dueno->id, 'nombre' => 'Conjunto del vecino']);

        // Activar uno ajeno (a mano / de otro dueño).
        foreach (['999000', '7777'] as $ajeno) {

            $activar = $this->proponer_gasto(['operacion' => 'activar', 'objeto_ids' => [$ajeno]]);

            $this->assertRechazada($activar, 'Activar ' . $ajeno . ' (no es del asistente de este dueño)');
            $this->assertNull($activar['tarjeta'], 'No se deja tarjeta de algo que no es nuestro.');
        }

        // Mezclar uno propio con uno ajeno tampoco pasa: la tarjeta no se arma a medias.
        $mezcla = $this->proponer_gasto(['operacion' => 'activar', 'objeto_ids' => [self::CAMPANA_ID, '999000']]);
        $this->assertRechazada($mezcla, 'Una lista con un objeto ajeno se rechaza entera');
        $this->assertNull($mezcla['tarjeta']);

        // Editar uno ajeno.
        $editar = $this->herramienta('editar_conjunto_en_meta', ['conjunto_id' => '999000', 'nombre' => 'Otro nombre']);
        $this->assertRechazada($editar, 'Editar un conjunto que no armó el asistente');

        $editar_del_vecino = $this->herramienta('editar_conjunto_en_meta', ['conjunto_id' => '7777', 'nombre' => 'Otro nombre']);
        $this->assertRechazada($editar_del_vecino, 'Editar un conjunto de otro dueño');

        $this->assertSame([], $this->escrituras_a_graph(), 'Nada de lo ajeno se escribe.');

        // Pausar sí: nunca gasta y sirve para frenar lo que sea.
        $pausa = $this->herramienta('pausar_en_meta', ['objeto_id' => '999000', 'motivo' => 'Lo creé a mano y quiero frenarlo']);

        $this->assertFalse($pausa['rechazada'], $pausa['texto']);
        $this->assertSame([['status' => 'PAUSED']], $this->cuerpos_de('POST', '999000'));
    }

    /**
     * 🔴 D4 (4). Fallo parcial: si Meta rechaza la escritura de UN objeto, los demás igual quedan activos, el
     * resultado dice «parcial» y no se reintenta solo (una sola escritura al que falló).
     *
     * @group meta
     * @test
     */
    public function fallo_parcial_sin_reintento()
    {
        // El conjunto 2 Remarketing rechaza la escritura (Graph 400); los otros cuatro la aceptan.
        $this->escena([], 'PAUSED', [
            $this->patron_graph(self::CONJUNTO_REMARKETING_ID) => Http::response($this->error_de_graph(100, 'Parámetro inválido de prueba'), 400),
        ]);

        $propuesta = $this->proponer_activacion();
        $this->assertNotNull($propuesta['tarjeta'], $propuesta['texto']);

        $respuesta = $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno']);

        $this->assertStringContainsString('parcial', mb_strtolower($respuesta->getContent()), 'El resultado cuenta que fue parcial: ' . $respuesta->getContent());

        $escritos = $this->escrituras_por_id();

        $this->assertSame(1, $escritos[self::CONJUNTO_REMARKETING_ID], 'Al que falló no se le reintenta solo.');
        $this->assertNotSame('ACTIVE', $this->objeto_del_registro(self::CONJUNTO_REMARKETING_ID)->estado_meta);

        foreach ([self::CAMPANA_ID, self::CONJUNTO_FRIO_ID, self::ANUNCIO_FRIO_ID, self::ANUNCIO_REMARKETING_ID] as $id) {
            $this->assertSame(1, $escritos[$id], 'El resto sí se activó: ' . $id);
            $this->assertSame('ACTIVE', $this->objeto_del_registro($id)->estado_meta);
        }
    }
}
