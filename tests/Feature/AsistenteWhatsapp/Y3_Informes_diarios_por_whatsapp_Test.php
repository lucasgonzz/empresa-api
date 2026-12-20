<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaAvisosDelDuenoIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessageAction;
use App\Models\MostradorReporte;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Misión asistente-diario-20261220, Y3 — «No te mando nada hasta que me lo pidas» y el informe seguía saliendo.
 *
 * 🔴 EL CASO REAL (Ferre Total, conversación 206, mensajes 1271–1272). Sobre el informe diario de Rendimiento
 * que le llega por WhatsApp, el dueño escribió «No me mandes más yo te lo pido cuando lo necesito» y el asistente
 * contestó «Me lo anoto. No te mando nada hasta que me lo pidas.». Anotarlo en la memoria (`guardar_en_contexto`)
 * no frena nada: `informes-pendientes` no consulta ninguna preferencia del dueño y el admin sigue mandando el
 * informe a las 8:30. La afirmación era falsa.
 *
 * Lo que fija este archivo (CA9–CA12 del PLAN):
 *
 *  - CA9: con `users.agente_informes_por_whatsapp` = 0 el endpoint devuelve `informes: []` aunque haya uno listo,
 *    y no crea conversaciones; con 1 lista como siempre; con `agente_informes_desde` no salen los informes
 *    anteriores (al retomar no llegan de golpe los atrasados);
 *  - CA10: la tarjeta de `proponer_avisos_por_whatsapp` con `informes_diarios` apaga y prende la columna sin
 *    tocar los avisos de pedidos ni de stock;
 *  - CA11: la promesa «no te mando nada» sin la tarjeta se corrige; con la tarjeta del turno no se toca;
 *  - CA12: la descripción de la herramienta lo dice: anotarlo en la memoria NO frena el envío.
 *
 * Las columnas `agente_informes_por_whatsapp` y `agente_informes_desde` las crea la migración de la misión:
 * hasta que exista, los tests que la usan fallan por columna inexistente.
 *
 * 🔴 Ningún test sale a la red: Http::fake con claves e ids de modelo inventados.
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types, promoción de constructor,
 * readonly, enum ni #[...].
 *
 * @group asistente-whatsapp
 */
class Y3_Informes_diarios_por_whatsapp_Test extends AsistenteWhatsappTestCase
{
    /** La URL del sistema del cliente, como la tendría cargada una instancia real. */
    const SPA = 'https://elcliente.comerciocity.com';

    /** El texto de la promesa falsa del caso real (mensaje 1272). */
    const PROMESA_FALSA = 'Me lo anoto. No te mando nada hasta que me lo pidas.';

    /** Lo que el resultado de la propuesta le dice al modelo sobre cómo siguen los informes. */
    const COMO_LLEGAN_LOS_INFORMES = 'Los informes se siguen armando y quedan en el sistema; cuando quieras uno pedímelo y te lo cuento.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->dar_extension();

        config(['services.mostrador.spa_url' => self::SPA]);

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-y3',
            'services.deepseek.model'          => 'deepseek-general-y3',
            'services.deepseek.model_agil'     => 'deepseek-flash-y3',
            'services.deepseek.model_profundo' => 'deepseek-pro-y3',
            'services.deepseek.model_vision'   => 'deepseek-vision-y3',
        ]);

        // La configuración del caso real: DeepSeek ágil, y la tarjeta espera el sí (cauteloso).
        DB::table('users')->where('id', $this->comercio->id)->update([
            'agente_proveedor'   => 'deepseek',
            'agente_pensamiento' => 'agil',
            'agente_confianza'   => 'cauteloso',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * Un informe del mostrador ya depositado por la skill.
     *
     * @param  array  $overrides
     * @return \App\Models\MostradorReporte
     */
    protected function informe(array $overrides = [])
    {
        return MostradorReporte::create(array_merge([
            'user_id'     => $this->comercio->id,
            'tipo'        => 'dia',
            'fecha'       => Carbon::yesterday()->format('Y-m-d'),
            'titulo'      => 'Ayer vendiste bien',
            'resumen'     => 'Cerraste 38 ventas por $ 420.000.',
            'contenido'   => ['bloques' => [['tipo' => 'parrafo', 'texto' => 'Ayer fue un buen día.']]],
            'estado'      => MostradorReporte::ESTADO_LISTO,
            'generado_at' => Carbon::now(),
        ], $overrides));
    }

    /**
     * GET informes-pendientes, como lo pide el admin.
     *
     * @return array  La lista `informes`.
     */
    protected function informes_pendientes()
    {
        return $this->getJson('api/admin-sync/asistente/informes-pendientes', $this->headers())
            ->assertStatus(200)
            ->json('informes');
    }

    /**
     * Una conversación de WhatsApp con el mensaje de la persona y el assistant pendiente.
     *
     * @param  string  $texto
     * @return array{0: \App\Models\AiConversation, 1: \App\Models\AiMessage}
     */
    protected function turno_de_whatsapp($texto)
    {
        $conversacion = $this->conversacion_whatsapp();

        $this->mensaje($conversacion, 'user', 'listo', ['contenido' => $texto]);

        $assistant = $this->mensaje($conversacion, 'assistant', 'pendiente', ['acciones_habilitadas' => true]);

        return [$conversacion, $assistant];
    }

    /**
     * Una respuesta end_turn del proveedor.
     *
     * @param  string  $texto
     * @return array
     */
    protected function end_turn($texto)
    {
        return [
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => 'end_turn',
            'content'     => [['type' => 'text', 'text' => $texto]],
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ];
    }

    /**
     * Una respuesta del proveedor que pide llamar a una herramienta.
     *
     * @param  string  $nombre
     * @param  array  $input
     * @return array
     */
    protected function tool_use($nombre, array $input)
    {
        return [
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => 'tool_use',
            'content'     => [['type' => 'tool_use', 'id' => 'toolu_y3_' . uniqid(), 'name' => $nombre, 'input' => $input]],
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ];
    }

    /**
     * Secuencia que, al agotarse, contesta un 500 (una llamada de más queda grabada y se cuenta).
     *
     * @return \Illuminate\Http\Client\ResponseSequence
     */
    protected function secuencia()
    {
        return Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (Y3)']], 500));
    }

    /**
     * El renglón de la tarjeta con esa etiqueta.
     *
     * @param  \App\Models\AiMessageAction  $tarjeta
     * @param  string  $etiqueta
     * @return string|null
     */
    protected function renglon($tarjeta, $etiqueta)
    {
        foreach ($tarjeta->presentacion['renglones'] as $renglon) {
            if ($renglon['etiqueta'] === $etiqueta) {
                return $renglon['valor'];
            }
        }

        return null;
    }

    // ---------------------------------------------------------------------
    // CA9 — el envío respeta la preferencia
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA9: con la preferencia en 0 el endpoint devuelve la lista vacía aunque haya un informe listo de hoy, y
     * no deja conversaciones nuevas. Con 1 lista como hoy.
     *
     * @test
     */
    public function apagado_no_lista()
    {
        $informe = $this->informe();

        // Como hoy: por defecto los informes salen.
        $prendido = $this->informes_pendientes();

        $this->assertCount(1, $prendido);
        $this->assertSame((int) $informe->id, (int) $prendido[0]['id']);

        // Se apaga: la columna la crea la migración de la misión.
        DB::table('users')->where('id', $this->comercio->id)->update(['agente_informes_por_whatsapp' => 0]);

        $conversaciones_antes = AiConversation::where('user_id', $this->comercio->id)->count();

        $this->assertSame([], $this->informes_pendientes(), 'Con los informes apagados no sale ninguno, aunque esté listo.');
        $this->assertSame($conversaciones_antes, AiConversation::where('user_id', $this->comercio->id)->count(), 'Apagado no crea conversaciones.');

        // Y al volver a prenderlo, el informe sale otra vez.
        DB::table('users')->where('id', $this->comercio->id)->update(['agente_informes_por_whatsapp' => 1]);

        $this->assertCount(1, $this->informes_pendientes());
    }

    /**
     * 🔴 CA9: con `agente_informes_desde` no salen los informes generados antes de ese momento (al retomar no
     * llegan de golpe los atrasados de los últimos 3 días).
     *
     * @test
     */
    public function desde_filtra_los_atrasados()
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 12:30:00'));

        DB::table('users')->where('id', $this->comercio->id)->update([
            'agente_informes_por_whatsapp' => 1,
            'agente_informes_desde'        => '2026-12-20 10:00:00',
        ]);

        $de_la_manana = $this->informe(['tipo' => 'dia', 'generado_at' => Carbon::parse('2026-12-20 07:00:00')]);
        $de_despues = $this->informe(['tipo' => 'caja', 'generado_at' => Carbon::parse('2026-12-20 11:00:00')]);

        $informes = $this->informes_pendientes();

        $this->assertSame([(int) $de_despues->id], array_map('intval', array_column($informes, 'id')), 'Sólo el de las 11:00: el de las 07:00 es anterior a «desde» (' . (int) $de_la_manana->id . ').');
    }

    // ---------------------------------------------------------------------
    // CA10 — la tarjeta
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA10: `informes_diarios=false` deja la tarjeta con el renglón «Informes diarios del sistema»; al confirmar
     * apaga la columna sin tocar los avisos de pedidos ni de stock; `true` la vuelve a prender y sella «desde».
     *
     * @test
     */
    public function la_tarjeta_apaga_y_prende()
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 09:15:00'));

        // Avisos que ya tenía prendidos: no se pueden mover.
        DB::table('users')->where('id', $this->comercio->id)->update([
            'agente_aviso_pedidos'      => 'al_toque',
            'agente_aviso_stock_cero'   => 1,
        ]);

        $antes = DB::table('users')->where('id', $this->comercio->id)->first(['agente_aviso_pedidos', 'agente_aviso_stock_cero']);

        list($conversacion, $assistant) = $this->turno_de_whatsapp('No me mandes más los informes, yo te lo pido cuando lo necesito');

        $respuesta = json_decode(HerramientasDeCarga::ejecutar('proponer_avisos_por_whatsapp', ['informes_diarios' => false], $conversacion, $assistant)['content'], true);

        $this->assertTrue($respuesta['ok'], 'La tarjeta de los informes tenía que armarse: ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertFalse($respuesta['informes_diarios']);
        $this->assertSame(self::COMO_LLEGAN_LOS_INFORMES, $respuesta['como_llegan_los_informes']);

        $tarjeta = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertSame(AiMessageAction::TIPO_AVISOS_DEL_DUENO, $tarjeta->tipo);
        $this->assertSame('Te llegan → No te llegan', $this->renglon($tarjeta, 'Informes diarios del sistema'));
        $this->assertSame(1, (int) DB::table('users')->where('id', $this->comercio->id)->value('agente_informes_por_whatsapp'), 'Sin el sí no cambia nada.');

        // Confirma.
        PropuestaAvisosDelDuenoIaHelper::ejecutar(ContextoDeCargaIa::de_la_conversacion($conversacion), $tarjeta);

        $fila = DB::table('users')->where('id', $this->comercio->id)->first();

        $this->assertSame(0, (int) $fila->agente_informes_por_whatsapp, 'Confirmada, los informes quedan apagados.');
        $this->assertSame($antes->agente_aviso_pedidos, $fila->agente_aviso_pedidos, 'Los avisos de pedidos no se tocan.');
        $this->assertSame((int) $antes->agente_aviso_stock_cero, (int) $fila->agente_aviso_stock_cero, 'Los avisos de stock no se tocan.');

        // Volver a prenderlos.
        Carbon::setTestNow(Carbon::parse('2026-12-20 18:00:00'));

        $prender = json_decode(HerramientasDeCarga::ejecutar('proponer_avisos_por_whatsapp', ['informes_diarios' => true], $conversacion, $assistant)['content'], true);

        $this->assertTrue($prender['ok'], json_encode($prender, JSON_UNESCAPED_UNICODE));

        $tarjeta_de_prender = AiMessageAction::find($prender['tarjeta_id']);

        $this->assertSame('No te llegan → Te llegan', $this->renglon($tarjeta_de_prender, 'Informes diarios del sistema'));

        PropuestaAvisosDelDuenoIaHelper::ejecutar(ContextoDeCargaIa::de_la_conversacion($conversacion), $tarjeta_de_prender);

        $fila = DB::table('users')->where('id', $this->comercio->id)->first();

        $this->assertSame(1, (int) $fila->agente_informes_por_whatsapp);
        $this->assertSame('2026-12-20 18:00:00', Carbon::parse($fila->agente_informes_desde)->format('Y-m-d H:i:s'), 'Al prender, «desde» arranca ahora.');
        $this->assertSame($antes->agente_aviso_pedidos, $fila->agente_aviso_pedidos);
    }

    // ---------------------------------------------------------------------
    // CA11 — la promesa falsa
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA11: el modelo promete «no te mando nada» sin la tarjeta (las dos veces: la respuesta y el reintento). La
     * persona no lee la mentira: lee que los informes le siguen llegando.
     *
     * @test
     */
    public function promesa_de_no_mandar_se_corrige()
    {
        Http::fake([
            'api.deepseek.com/*' => $this->secuencia()
                ->push($this->end_turn(self::PROMESA_FALSA), 200)
                ->push($this->end_turn(self::PROMESA_FALSA), 200),
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);

        list($conversacion, $assistant) = $this->turno_de_whatsapp('No me mandes más yo te lo pido cuando lo necesito');

        $texto = (new AsistenteIaService())->responder($conversacion, $assistant);

        $this->assertStringNotContainsString('No te mando nada', $texto, 'El informe sigue saliendo: la promesa es falsa.');
        $this->assertStringContainsString('Los informes diarios te siguen llegando por WhatsApp', $texto);
        $this->assertSame(0, AiMessageAction::where('ai_message_id', $assistant->id)->count());
    }

    /**
     * CA11: si en el turno quedó la tarjeta con `informes_diarios=false`, la promesa es verdad (queda esperando el
     * sí) y el texto no se toca.
     *
     * @test
     */
    public function con_tarjeta_no_se_toca()
    {
        $texto_del_modelo = 'Te dejo la tarjeta para cortarlos. No te mando nada hasta que me lo pidas.';

        Http::fake([
            'api.deepseek.com/*' => $this->secuencia()
                ->push($this->tool_use('proponer_avisos_por_whatsapp', ['informes_diarios' => false]), 200)
                ->push($this->end_turn($texto_del_modelo), 200),
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);

        list($conversacion, $assistant) = $this->turno_de_whatsapp('No me mandes más yo te lo pido cuando lo necesito');

        $texto = (new AsistenteIaService())->responder($conversacion, $assistant);

        $tarjeta = AiMessageAction::where('ai_message_id', $assistant->id)->where('tipo', AiMessageAction::TIPO_AVISOS_DEL_DUENO)->first();

        $this->assertNotNull($tarjeta, 'La herramienta tenía que dejar la tarjeta de los informes.');
        $this->assertFalse($tarjeta->datos['cambios']['informes_diarios']);
        $this->assertSame($texto_del_modelo, $texto, 'Con la tarjeta en el turno, la promesa es cierta y no se toca.');
    }

    // ---------------------------------------------------------------------
    // CA12 — la regla en la herramienta
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA12: la descripción de `proponer_avisos_por_whatsapp` dice que anotarlo en la memoria NO frena el envío, y
     * el parámetro `informes_diarios` (boolean) va AL FINAL del schema (el prefijo del caché no se mueve).
     *
     * @test
     */
    public function regla_en_la_descripcion()
    {
        $herramientas = (new AsistenteIaService())->build_tools(true, true, $this->comercio);

        $definicion = null;

        foreach ($herramientas as $herramienta) {
            if ($herramienta['name'] === 'proponer_avisos_por_whatsapp') {
                $definicion = $herramienta;
            }
        }

        $this->assertNotNull($definicion, 'proponer_avisos_por_whatsapp no está entre las herramientas de WhatsApp.');
        $this->assertStringContainsString('Anotarlo en la memoria NO frena el envío', $definicion['description']);
        $this->assertStringContainsString('informes_diarios=false', $definicion['description']);

        $propiedades = $definicion['input_schema']['properties'];

        $this->assertArrayHasKey('informes_diarios', $propiedades);
        $this->assertSame('boolean', $propiedades['informes_diarios']['type']);

        $nombres = array_keys($propiedades);
        $this->assertSame('informes_diarios', $nombres[count($nombres) - 1], 'El parámetro nuevo va al final del schema.');
    }
}
