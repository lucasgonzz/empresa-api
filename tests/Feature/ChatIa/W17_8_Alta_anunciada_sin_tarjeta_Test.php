<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CargaSinPropuestaIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261217, unidad A8 (W8b): «Armé el alta… ¿La confirmo?» sin tarjeta.
 *
 * Caso real: por WhatsApp el asistente escribió que había armado el alta de un artículo, con el costo y el margen en
 * la primera oración y la pregunta «¿La confirmo?» al final, pero no existía ninguna tarjeta: el «sí» de la persona
 * no tenía nada que registrar. La guarda de la «carga sin propuesta» sólo buscaba los datos de la carga en la
 * última oración y la anterior, y acá estaban tres oraciones atrás.
 *
 * Lo que se pide: si el texto afirma haber armado una carga, trae un número en cualquier parte y sus últimas dos
 * oraciones piden confirmar, y el turno no dejó una tarjeta, se hace el reintento único de siempre y, si sigue sin
 * tarjeta, sale el texto honesto. Para esa forma, haber llamado a un `proponer_*` que volvió con `faltan` o con un
 * error no alcanza: tiene que haber uno que salió bien.
 *
 * El modelo es un Http::fake con las vueltas en secuencia (agotada, contesta 500: una llamada de más se ve en el
 * conteo). CA29 (si hay tarjeta, o es una oferta sin datos o una pregunta por un dato, no hay reintento) es de no
 * regresión.
 *
 * @group w17
 */
class W17_8_Alta_anunciada_sin_tarjeta_Test extends EmpresaTestCase
{
    /** Lo que escribió el modelo en el caso real (sintético): los datos están en la primera de tres oraciones. */
    const ARME_EL_ALTA = 'Armé el alta del Torrontés Reserva W17 con costo $ 8.100 y margen 25 %. La dejé con el proveedor y la bodega que me dijiste. ¿La confirmo?';

    /** @var \App\Models\User */
    protected $dueno;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-w17-8',
            'services.deepseek.model'          => 'deepseek-general-w17',
            'services.deepseek.model_agil'     => 'deepseek-flash-w17',
            'services.deepseek.model_profundo' => 'deepseek-pro-w17',
            'broadcasting.default'             => 'null',
        ]);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();
        $this->dueno->forceFill(['agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'agil', 'agente_confianza' => 'cauteloso'])->save();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'agentes_ia']);
        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');

        // Con una categoría, el alta exige elegirla: es la forma sencilla de tener un proponer_alta que vuelve con error.
        DB::table('categories')->insert(['name' => 'Bebidas W17', 'user_id' => $this->dueno->id]);

        $this->actingAs($this->dueno, 'web');
    }

    // ---------------------------------------------------------------------------------- helpers

    /**
     * Una respuesta de texto del modelo.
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
     * Una vuelta del modelo que llama a proponer_alta con o sin categoría (sin categoría vuelve con error).
     *
     * @param  bool  $completa
     * @return array
     */
    protected function proponer_alta($completa)
    {
        $datos = ['name' => 'Torrontés Reserva W17', 'cost' => 8100];

        if ($completa) {
            $datos['category_id'] = 'Bebidas W17';
        }

        return [
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => 'tool_use',
            'content'     => [['type' => 'tool_use', 'id' => 'toolu_w17_' . uniqid(), 'name' => 'proponer_alta', 'input' => ['entidad' => 'article', 'datos' => $datos]]],
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ];
    }

    /**
     * Deja al modelo contestando esas vueltas en orden (si se agotan, 500: una llamada de más queda grabada).
     *
     * @param  array  $vueltas
     * @return void
     */
    protected function el_modelo_contesta(array $vueltas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (W17-8)']], 500));

        foreach ($vueltas as $vuelta) {
            $secuencia->push($vuelta, 200);
        }

        Http::fake(['api.deepseek.com/*' => $secuencia, '*' => Http::response(['error' => 'host sin stub'], 500)]);
    }

    /**
     * Cuántas llamadas salieron al modelo.
     *
     * @return int
     */
    protected function llamadas()
    {
        $cuantas = 0;

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $cuantas++;
            }
        }

        return $cuantas;
    }

    /**
     * Corre un turno por WhatsApp con el pedido dado.
     *
     * @param  string  $pedido
     * @return array{0: string, 1: \App\Models\AiConversation}  El texto final y la conversación.
     */
    protected function turno($pedido = 'Dame de alta el torrontés reserva, costo 8100 y margen 25')
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id, 'origen' => AiConversation::ORIGEN_WHATSAPP]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
            'canal'                => AiMessage::CANAL_WHATSAPP,
        ]);

        return [(new AsistenteIaService())->responder($conversation, $assistant), $conversation];
    }

    /**
     * Cuántas tarjetas de alta propuestas quedaron en la conversación.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @return int
     */
    protected function tarjetas($conversation)
    {
        return AiMessageAction::where('ai_conversation_id', $conversation->id)->where('estado', AiMessageAction::ESTADO_PROPUESTA)->count();
    }

    // ------------------------------------------------------------------------------------ tests

    /**
     * CA28 (a). El texto del caso real sin tarjeta y sin ninguna herramienta: hay UN reintento y, si el reintento sí
     * arma la tarjeta, sale el texto nuevo.
     *
     * @test
     */
    public function ca28_el_alta_anunciada_sin_tarjeta_reintenta_una_vez_y_sale_el_texto_del_reintento()
    {
        $nuevo = 'Ahora sí dejé armada la tarjeta del alta del Torrontés Reserva W17 a $ 8.100. ¿La confirmo?';

        $this->el_modelo_contesta([
            $this->end_turn(self::ARME_EL_ALTA),
            $this->proponer_alta(true),
            $this->end_turn($nuevo),
        ]);

        list($texto, $conversation) = $this->turno();

        $this->assertSame(3, $this->llamadas(), 'Un solo reintento.');
        $this->assertSame($nuevo, $texto);
        $this->assertSame(1, $this->tarjetas($conversation), 'Ahora sí hay una tarjeta esperando el sí.');
    }

    /**
     * CA28 (b). Si el reintento tampoco arma la tarjeta, sale el texto honesto y no la pregunta vacía.
     *
     * @test
     */
    public function ca28_si_el_reintento_tampoco_arma_la_tarjeta_sale_el_texto_honesto()
    {
        $this->el_modelo_contesta([$this->end_turn(self::ARME_EL_ALTA), $this->end_turn(self::ARME_EL_ALTA)]);

        list($texto, $conversation) = $this->turno();

        $this->assertSame(2, $this->llamadas(), 'Un reintento y listo.');
        $this->assertStringContainsString(CargaSinPropuestaIaHelper::TEXTO_HONESTO, $texto);
        $this->assertStringNotContainsString('¿La confirmo?', $texto);
        $this->assertStringContainsString('Armé el alta del Torrontés Reserva W17', $texto, 'Lo demás que dijo el modelo queda.');
        $this->assertSame(0, $this->tarjetas($conversation));
    }

    /**
     * CA28 (c). El turno SÍ llamó a proponer_alta, pero volvió con error (faltaba la categoría): no hay tarjeta, así
     * que el «Armé el alta… ¿La confirmo?» es falso igual. Se reintenta una vez; si el reintento arma la tarjeta, sale
     * el texto nuevo.
     *
     * @test
     */
    public function ca28_con_un_proponer_alta_que_volvio_con_error_tambien_reintenta()
    {
        $nuevo = 'Dejé armada la tarjeta del alta del Torrontés Reserva W17 con el costo $ 8.100. ¿La confirmo?';

        $this->el_modelo_contesta([
            $this->proponer_alta(false),
            $this->end_turn(self::ARME_EL_ALTA),
            $this->proponer_alta(true),
            $this->end_turn($nuevo),
        ]);

        list($texto, $conversation) = $this->turno();

        $this->assertSame(4, $this->llamadas(), 'La vuelta con error, el texto, y el reintento con la tarjeta.');
        $this->assertSame($nuevo, $texto);
        $this->assertSame(1, $this->tarjetas($conversation));
    }

    /**
     * CA28 (d). Lo mismo, y el reintento tampoco arma la tarjeta: texto honesto.
     *
     * @test
     */
    public function ca28_con_un_proponer_alta_que_volvio_con_error_y_sin_arreglo_sale_el_texto_honesto()
    {
        $this->el_modelo_contesta([
            $this->proponer_alta(false),
            $this->end_turn(self::ARME_EL_ALTA),
            $this->end_turn(self::ARME_EL_ALTA),
        ]);

        list($texto, $conversation) = $this->turno();

        $this->assertStringContainsString(CargaSinPropuestaIaHelper::TEXTO_HONESTO, $texto);
        $this->assertStringNotContainsString('¿La confirmo?', $texto);
        $this->assertSame(0, $this->tarjetas($conversation));
    }

    /**
     * CA29 (no regresión). Con la tarjeta realmente creada, el mismo texto sale como está, sin reintento.
     *
     * @test
     */
    public function ca29_con_la_tarjeta_creada_no_hay_reintento()
    {
        $this->el_modelo_contesta([
            $this->proponer_alta(true),
            $this->end_turn(self::ARME_EL_ALTA),
        ]);

        list($texto, $conversation) = $this->turno();

        $this->assertSame(2, $this->llamadas());
        $this->assertSame(self::ARME_EL_ALTA, $texto);
        $this->assertSame(1, $this->tarjetas($conversation));
    }

    /**
     * Frases parecidas a la del caso real que NO tienen que activar la guarda: una oferta sin datos, un «armé» sin
     * ningún número en el texto y «armé el alta… ¿con qué proveedor?» (una pregunta por un dato, no un pedido de
     * confirmar). Un caso por vez: los stubs de Http::fake se apilan y no se pueden rearmar dentro de un test.
     *
     * @return array<string, array<int, string>>
     */
    public function frases_que_no_activan_la_guarda()
    {
        return [
            'oferta sin datos'            => ['Es un aceite. ¿Lo cargo?'],
            'armé sin ningún número'      => ['Armé el alta del aceite sin precio ni costo. La dejé lista para cuando quieras. ¿La confirmo?'],
            'pregunta por un dato'        => ['Armé el alta del Torrontés Reserva W17 a $ 8.100. La dejé casi lista. ¿Con qué proveedor la cargo?'],
        ];
    }

    /**
     * CA29 (no regresión). Las ofertas sin datos y las preguntas por un dato salen tal cual y sin reintento.
     *
     * @dataProvider frases_que_no_activan_la_guarda
     * @test
     */
    public function ca29_las_ofertas_sin_datos_y_las_preguntas_por_un_dato_no_reintentan($frase)
    {
        $this->el_modelo_contesta([$this->end_turn($frase)]);

        list($texto) = $this->turno();

        $this->assertSame($frase, $texto, 'Sale tal cual: ' . $frase);
        $this->assertSame(1, $this->llamadas(), 'Sin reintento: ' . $frase);
    }

    /**
     * CA29 (RONDA 2). Una cancelación correcta del turno (cancelar_carga_pendiente) satisface la guarda, como en la base: no hay
     * reintento aunque el texto diga «Armé el alta… ¿La confirmo?» sin una tarjeta nueva. Sólo se descarta el proponer_* que
     * volvió con faltan o error.
     *
     * @test
     */
    public function ca29_una_cancelacion_correcta_del_turno_satisface_la_guarda()
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id, 'origen' => AiConversation::ORIGEN_WHATSAPP]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Dame de alta el torrontés, costo 8100', 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);
        $anterior = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'contenido' => 'Armé el alta. ¿La confirmo?', 'estado' => 'listo', 'acciones_habilitadas' => true, 'canal' => AiMessage::CANAL_WHATSAPP]);

        $tarjeta = AiMessageAction::create([
            'ai_conversation_id' => $conversation->id,
            'ai_message_id'      => $anterior->id,
            'user_id'            => $this->dueno->id,
            'auth_user_id'       => $this->dueno->id,
            'tipo'               => AiMessageAction::TIPO_TAREA_NUEVA,
            'clave'              => 'tarea_nueva:w17',
            'estado'             => AiMessageAction::ESTADO_PROPUESTA,
            'datos'              => ['detalle' => 'Algo', 'fecha_realizacion' => now()->addDay()->format('Y-m-d'), 'es_recurrente' => false],
            'presentacion'       => ['titulo' => 'Tarea', 'renglones' => [], 'aviso' => null],
        ]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'No, cancelá esa y armá el alta con costo 8100', 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
            'canal'                => AiMessage::CANAL_WHATSAPP,
        ]);

        $cancelar = [
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => 'tool_use',
            'content'     => [['type' => 'tool_use', 'id' => 'toolu_w17_c', 'name' => 'cancelar_carga_pendiente', 'input' => ['tarjeta_id' => $tarjeta->id]]],
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ];

        $this->el_modelo_contesta([$cancelar, $this->end_turn('Cancelé la anterior. Armé el alta del Torrontés Reserva W17 con costo $ 8.100. ¿La confirmo?')]);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame(AiMessageAction::ESTADO_CANCELADA, $tarjeta->fresh()->estado, 'Precondición: la cancelación salió bien.');
        $this->assertSame(2, $this->llamadas(), 'La cancelación correcta satisface la guarda: sin reintento.');
        $this->assertStringNotContainsString(CargaSinPropuestaIaHelper::TEXTO_HONESTO, $texto);
    }
}
