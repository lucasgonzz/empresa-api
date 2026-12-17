<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CifrasDeArticulosIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageImagen;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261217, unidad A6 (W6): el aviso de cifras no aparece donde nadie preguntó.
 *
 * Caso real: en un alta por foto de cinco vinos, el asistente cerró una pregunta suya con «No te paso ese stock ni
 * ese precio porque no los pude verificar… Preguntame de nuevo por ese artículo». La persona no había preguntado
 * ningún stock ni ningún precio: la guarda de cifras tomó como stock las «12 unidades» de la foto (que la persona
 * mandó) y las «2 cajas» que ella misma había dicho antes, porque sólo respaldaban las cifras de las herramientas del
 * turno y las del ÚLTIMO mensaje de la persona.
 *
 * Lo que se pide:
 *  - las cifras que la persona dijo en la charla o que figuran en la transcripción de su foto respaldan por
 *    IGUALDAD (nunca como multiplicador: con 15 renglones casi cualquier número se «derivaría»);
 *  - si igual queda una cifra sin respaldo y la persona no preguntó ni pidió nada de stock, precio o costo, la
 *    oración se saca pero sin el aviso «No te paso ese stock…».
 *
 * Los tests corren el servicio completo con el modelo simulado. CA25 (una cifra derivada sigue sin respaldo y el
 * aviso se mantiene cuando la persona sí preguntó) es de no regresión.
 *
 * Los mensajes son sintéticos: ningún dato de ningún negocio real.
 *
 * @group w17
 */
class W17_6_Aviso_de_cifras_sin_pedido_Test extends TestCase
{
    use DatabaseTransactions;

    /** Lo que «lee» el modelo con visión (un listado, sin datos de nadie). */
    const LISTADO = "Renglón 1 | 12 | Vino malbec de prueba\nRenglón 2 | 15 | Vino torrontés de prueba";

    /** @var \App\Models\User */
    protected $comercio;

    /** @var array Lo que va contestando el modelo del turno (el último se repite si se acaba). */
    protected $vueltas = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-w17-6',
            'services.deepseek.model'          => 'deepseek-general-w17',
            'services.deepseek.model_agil'     => 'deepseek-flash-w17',
            'services.deepseek.model_profundo' => 'deepseek-pro-w17',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Comercio cifras W17',
            'company_name' => 'Vinoteca W17',
            'email'        => 'cifras-w17-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = 'resuelto';
        $this->comercio->save();

        $test = $this;

        Http::fake([
            'api.deepseek.com/*' => function ($request) use ($test) {
                return $test->contestar($request);
            },
        ]);
    }

    /**
     * Lo que contesta el modelo: transcripción para la lectura de la foto, las vueltas preparadas para el turno.
     * Público porque lo llama la closure del fake.
     *
     * @param  \Illuminate\Http\Client\Request  $request
     * @return \GuzzleHttp\Promise\PromiseInterface
     */
    public function contestar($request)
    {
        $cuerpo = $request->data();

        if (!isset($cuerpo['tools'])) {
            return Http::response($this->end_turn('FOTO 1: ' . self::LISTADO), 200);
        }

        $vuelta = count($this->vueltas) > 1 ? array_shift($this->vueltas) : $this->vueltas[0];

        return Http::response($vuelta, 200);
    }

    // ---------------------------------------------------------------------------------- helpers

    /**
     * Una respuesta final del modelo.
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
     * Una conversación de WhatsApp con los mensajes de la persona (cada uno con una respuesta corta del asistente
     * en el medio) y el assistant pendiente. Con $con_foto la foto va colgada del ÚLTIMO mensaje de la persona.
     *
     * @param  array<int, string>  $mensajes
     * @param  bool  $con_foto
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion(array $mensajes, $con_foto = false)
    {
        $conversation = AiConversation::create([
            'user_id'      => $this->comercio->id,
            'auth_user_id' => $this->comercio->id,
            'origen'       => AiConversation::ORIGEN_WHATSAPP,
        ]);

        foreach ($mensajes as $i => $texto) {
            $user = AiMessage::create([
                'ai_conversation_id' => $conversation->id,
                'rol'                => 'user',
                'contenido'          => $texto,
                'estado'             => 'listo',
                'canal'              => AiMessage::CANAL_WHATSAPP,
            ]);

            if ($con_foto && $i === count($mensajes) - 1) {
                $this->foto_en($user);
            }

            if ($i < count($mensajes) - 1) {
                AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'contenido' => 'Anotado.', 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);
            }
        }

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
            'canal'                => AiMessage::CANAL_WHATSAPP,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Una foto en el disco falso, colgada del mensaje.
     *
     * @param  \App\Models\AiMessage  $mensaje
     * @return void
     */
    protected function foto_en(AiMessage $mensaje)
    {
        $recurso = imagecreatetruecolor(30, 30);
        ob_start();
        imagepng($recurso);
        $binario = ob_get_clean();

        $path = 'asistente_imagenes/' . $this->comercio->id . '/' . $mensaje->id . '/1.webp';

        Storage::disk('local')->put($path, $binario);

        AiMessageImagen::create([
            'ai_message_id' => $mensaje->id,
            'user_id'       => $this->comercio->id,
            'orden'         => 1,
            'path'          => $path,
            'mime'          => 'image/webp',
            'bytes'         => strlen($binario),
        ]);
    }

    /**
     * Cuántas veces se le preguntó al modelo del turno (no cuenta la lectura de la foto).
     *
     * @return int
     */
    protected function llamadas_del_turno()
    {
        $cuantas = 0;

        foreach (Http::recorded() as $par) {
            $cuerpo = json_decode($par[0]->body(), true);

            if (isset($cuerpo['tools'])) {
                $cuantas++;
            }
        }

        return $cuantas;
    }

    /**
     * Corre el turno entero con el modelo diciendo $respuesta (y repitiéndola si lo reintentan).
     *
     * @param  string  $respuesta
     * @param  array<int, string>  $mensajes_de_la_persona
     * @param  bool  $con_foto
     * @return string
     */
    protected function turno($respuesta, array $mensajes_de_la_persona, $con_foto = false)
    {
        $this->vueltas = [$this->end_turn($respuesta)];

        list($conversation, $assistant) = $this->conversacion($mensajes_de_la_persona, $con_foto);

        return (new AsistenteIaService())->responder($conversation, $assistant);
    }

    /**
     * Afirma que el texto no lleva ninguno de los dos avisos de la guarda de cifras.
     *
     * @param  string  $texto
     * @return void
     */
    protected function assertSinAvisoDeCifras($texto)
    {
        $this->assertStringNotContainsString('No te paso ese stock', $texto);
        $this->assertStringNotContainsString('Saqué de esta respuesta un dato', $texto);
    }

    // ------------------------------------------------------------------------------------ tests

    /**
     * CA23. La persona mandó una foto y dijo cosas que no son una pregunta ni un pedido de stock o precio; el modelo
     * insiste en una cifra que nadie respalda («50 unidades»): la oración sale (la guarda sigue funcionando) pero SIN
     * el aviso «No te paso ese stock ni ese precio…», y lo demás de la respuesta llega.
     *
     * @test
     */
    public function ca23_la_cifra_sin_respaldo_se_saca_pero_sin_el_aviso_si_nadie_pidio_un_stock_o_un_precio()
    {
        $casos = [
            ['Ahí te mando la foto con los vinos nuevos'],
            ['Los cinco son de la misma bodega', 'Ok, esos son los vinos de la foto'],
        ];

        foreach ($casos as $mensajes) {
            $texto = $this->turno('Perfecto, ya tengo los cinco vinos. El Malbec viene con 50 unidades. ¿Qué proveedor es?', $mensajes);

            $this->assertStringContainsString('Perfecto, ya tengo los cinco vinos.', $texto);
            $this->assertStringContainsString('¿Qué proveedor es?', $texto);
            $this->assertStringNotContainsString('50 unidades', $texto, 'La cifra sin respaldo sigue sin salir.');
            $this->assertSinAvisoDeCifras($texto);
        }
    }

    /**
     * CA23 (no regresión). Si de la respuesta no queda nada más que la cifra sin respaldo, igual sale el aviso: no se
     * puede contestar con un mensaje vacío. Y si la persona nombra un costo o un precio (aunque no pregunte), el
     * aviso se mantiene: es una frase parecida que NO tiene que relajar la guarda.
     *
     * @test
     */
    public function ca23_si_no_queda_otro_texto_o_la_persona_hablo_de_costos_el_aviso_se_mantiene()
    {
        // Sin otro texto: sólo el aviso.
        $texto = $this->turno('El Malbec viene con 50 unidades.', ['Ahí te mando la foto con los vinos nuevos']);

        $this->assertSame(CifrasDeArticulosIaHelper::AVISO_SIN_VERIFICAR, $texto);

        // La persona habló del costo: el aviso sigue donde hay otro texto.
        $texto = $this->turno('Perfecto, ya tengo los cinco vinos. El Malbec viene con 50 unidades. ¿Qué proveedor es?', ['Cargalos con el costo de la foto']);

        $this->assertStringNotContainsString('50 unidades', $texto);
        $this->assertStringContainsString('No te paso ese stock', $texto, 'La persona habló de un costo: el aviso se mantiene.');
    }

    /**
     * CA24 (a). «El Malbec viene con 12 unidades» tras una foto que dice 12: la cifra está en la transcripción que la
     * persona mandó. No se reintenta y la oración no se saca.
     *
     * @test
     */
    public function ca24_la_cifra_de_la_foto_que_mando_la_persona_respalda_la_respuesta()
    {
        $texto = $this->turno('El Malbec viene con 12 unidades en el listado.', ['Esta es la foto de los vinos nuevos'], true);

        $this->assertSame('El Malbec viene con 12 unidades en el listado.', $texto);
        $this->assertSame(1, $this->llamadas_del_turno(), 'Sin reintento.');
    }

    /**
     * CA24 (b). «El Malbec viene con 12 unidades» cuando la persona lo había dicho en un mensaje anterior («cuando
     * dice 12 unidades…»), no en el último: respalda igual, sin reintento.
     *
     * @test
     */
    public function ca24_la_cifra_que_la_persona_dijo_antes_en_la_charla_respalda_la_respuesta()
    {
        $texto = $this->turno('El Malbec viene con 12 unidades.', ['Cuando dice 12 unidades es por caja cerrada', 'Ok, seguí']);

        $this->assertSame('El Malbec viene con 12 unidades.', $texto);
        $this->assertSame(1, $this->llamadas_del_turno(), 'Sin reintento.');
    }

    /**
     * CA25 (no regresión). Las cifras derivadas siguen SIN respaldo: 180 unidades (12 × 15, ambos en la foto) no se
     * da por buena, porque como multiplicadores los números de la foto vaciarían la guarda. Se reintenta una vez y
     * la cifra no sale.
     *
     * @test
     */
    public function ca25_una_cifra_que_es_el_producto_de_dos_de_la_foto_sigue_sin_respaldo()
    {
        $texto = $this->turno('Entre los dos vinos tenés 180 unidades en el listado. ¿Seguimos?', ['Esta es la foto de los vinos nuevos'], true);

        $this->assertSame(2, $this->llamadas_del_turno(), 'Un reintento y listo.');
        $this->assertStringNotContainsString('180 unidades', $texto);
    }

    /**
     * CA25 (no regresión). Cuando la persona SÍ preguntó («Decime del Bolso Zeta»), el aviso sigue exactamente como
     * hasta hoy.
     *
     * @test
     */
    public function ca25_con_una_pregunta_de_stock_el_aviso_sigue()
    {
        $texto = $this->turno('Hay 10 unidades del Bolso Zeta ZT-QB109 en el depósito.', ['Decime del Bolso Zeta']);

        $this->assertSame(2, $this->llamadas_del_turno());
        $this->assertStringContainsString(CifrasDeArticulosIaHelper::AVISO_SIN_VERIFICAR, $texto);
        $this->assertStringNotContainsString('10 unidades', $texto);
    }

    /**
     * CA24 (RONDA 2). Los números de «Renglón N» nunca cuentan: el 2 de «Renglón 2» no respalda «2 unidades».
     *
     * @test
     */
    public function ca24_el_numero_de_renglon_no_respalda_una_cifra()
    {
        $texto = $this->turno('El Malbec viene con 2 unidades en el listado.', ['Esta es la foto de los vinos nuevos'], true);

        $this->assertSame(2, $this->llamadas_del_turno(), 'El 2 es el número de renglón: sin respaldo, un reintento.');
        $this->assertStringNotContainsString('2 unidades', $texto);
    }

    /**
     * CA25 (RONDA 2). Si la persona PREGUNTA por un stock, las cifras de su foto no respaldan la respuesta: sólo lo que respaldaba
     * antes (las consultas del turno y lo que escribió en el último mensaje).
     *
     * @test
     */
    public function ca25_si_la_persona_pregunta_la_cifra_de_la_foto_no_respalda()
    {
        $texto = $this->turno('Hay 12 unidades de Malbec en el listado.', ['¿Cuántas unidades de Malbec tengo según la foto?'], true);

        $this->assertSame(2, $this->llamadas_del_turno(), 'Pregunta por un stock: sin consulta, se reintenta como hoy.');
        $this->assertStringNotContainsString('12 unidades', $texto);
    }
}
