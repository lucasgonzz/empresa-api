<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CifrasDeArticulosIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261209, unidad U274 (J2a) — «El dato que te di antes estaba mal» en el PRIMER mensaje.
 *
 * 🔴 EL CASO REAL (Pesca, conversación 99, mensaje 773): el asistente contestó a la primera pregunta «El dato que te di antes
 * estaba mal: el valor del stock a precio de venta es $152.196.857,64. Se mantiene lo demás: …». La persona no había visto ningún
 * dato antes: la «corrección» le habla de algo que nunca leyó. Hoy sólo se limpia la apertura «Corrijo lo que dije antes…» y sólo
 * si hubo un reintento por cifras; el prompt incluso le enseña la frase («decí que el dato anterior estaba mal»).
 *
 * Contrato (CA3, CA4 del PLAN):
 *  - `CifrasDeArticulosIaHelper::sin_correccion_sin_dato_anterior($texto, $la_persona_vio_un_numero)`: con `false` saca la apertura
 *    «El dato que te di antes estaba mal:», «Ese dato anterior estaba mal.», «Me corrijo:» y «Se mantiene lo demás:»; con `true`
 *    devuelve el texto idéntico;
 *  - por el turno completo: en el primer mensaje de la conversación esa apertura no llega a la persona; si un mensaje anterior del
 *    asistente (listo) ya le dio un número, la corrección es legítima y llega igual;
 *  - el prompt ya no enseña la frase vieja y dice que la corrección va SOLO si ese otro número se lo diste antes.
 *
 * 🔴 Nada sale a la red: el modelo es un Http::fake. Los números del texto están en el pedido de la persona para que la guarda de
 * cifras sin respaldo no toque el texto (esta unidad no la prueba).
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class U274_Correccion_sin_dato_anterior_Test extends TestCase
{
    use DatabaseTransactions;

    /** El texto real de Pesca (mensaje 773). */
    const TEXTO_DE_PESCA = 'El dato que te di antes estaba mal: el valor del stock a precio de venta es $152.196.857,64. Se mantiene lo demás: 20 están en stock negativo.';

    /** @var User */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => 'clave-anthropic-de-prueba-u274',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u274',
            'services.deepseek.model'          => 'deepseek-general-u274',
            'services.deepseek.model_agil'     => 'deepseek-flash-u274',
            'services.deepseek.model_profundo' => 'deepseek-pro-u274',
            'services.deepseek.model_vision'   => 'deepseek-vision-u274',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Comercio corrección U274',
            'company_name' => 'Pesca U274',
            'email'        => 'correccion-u274-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = 'resuelto';
        $this->comercio->save();
    }

    /**
     * El proveedor simulado contesta SIEMPRE ese texto (cualquier reintento recibe lo mismo).
     *
     * @param  string  $texto
     * @return void
     */
    protected function el_modelo_contesta_siempre($texto)
    {
        Http::fake([
            'api.deepseek.com/*' => Http::response([
                'model'       => 'lo-que-diga-el-proveedor',
                'stop_reason' => 'end_turn',
                'content'     => [['type' => 'text', 'text' => $texto]],
                'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
            ], 200),
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    /**
     * Una conversación por WhatsApp con los mensajes previos que se pasen (pares [rol, texto], todos 'listo') y el pedido actual
     * con su assistant pendiente.
     *
     * @param  string  $pedido
     * @param  array  $previos
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido, array $previos = [])
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        foreach ($previos as $par) {
            AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => $par[0], 'contenido' => $par[1], 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);
        }

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => false,
            'canal'                => AiMessage::CANAL_WHATSAPP,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * 🔴 CA3 (reproduce J2a): en el PRIMER turno de la conversación, el texto de Pesca sale sin «El dato que te di antes estaba
     * mal:» y sin «Se mantiene lo demás:». Hoy sale tal cual.
     *
     * @test
     */
    public function test_ca3_en_el_primer_mensaje_no_se_habla_de_un_dato_anterior()
    {
        $this->el_modelo_contesta_siempre(self::TEXTO_DE_PESCA);

        list($conversation, $assistant) = $this->conversacion('¿Cuánto vale el stock a precio de venta? Me dijeron 152.196.857,64 y 20 en negativo.');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame(0, strpos($texto, 'El valor del stock a precio de venta es'), 'Tiene que empezar con el dato, no con una corrección. Salió: ' . $texto);
        $this->assertFalse(strpos($texto, 'estaba mal'), 'No puede decir que algo «estaba mal»: la persona no vio ningún dato antes. Salió: ' . $texto);
        $this->assertFalse(strpos($texto, 'Se mantiene lo demás'), 'Sin dato anterior no hay «lo demás» que se mantenga. Salió: ' . $texto);
        $this->assertNotFalse(strpos($texto, '152.196.857,64'), 'El dato verificado se conserva. Salió: ' . $texto);
        $this->assertNotFalse(strpos($texto, '20 están en stock negativo'), 'Lo que seguía a «Se mantiene lo demás:» se conserva. Salió: ' . $texto);
    }

    /**
     * 🔴 CA3 (unidad): con `false` (la persona no vio ningún número) salen las tres aperturas; con `true` el texto queda idéntico.
     *
     * @test
     */
    public function test_ca3_unidad_sin_correccion_sin_dato_anterior()
    {
        $this->assertTrue(
            method_exists(CifrasDeArticulosIaHelper::class, 'sin_correccion_sin_dato_anterior'),
            'Falta CifrasDeArticulosIaHelper::sin_correccion_sin_dato_anterior(string $texto, bool $la_persona_vio_un_numero): string.'
        );

        $casos = [
            'El dato que te di antes estaba mal: el valor es $5.'  => 'El valor es $5.',
            'Ese dato anterior estaba mal. El valor es $5.'        => 'El valor es $5.',
            'Me corrijo: hay 3 artículos.'                         => 'Hay 3 artículos.',
            'Se mantiene lo demás: hay 3 artículos.'               => 'Hay 3 artículos.',
        ];

        foreach ($casos as $entrada => $esperado) {

            $this->assertSame($esperado, CifrasDeArticulosIaHelper::sin_correccion_sin_dato_anterior($entrada, false), 'Sin dato anterior tiene que sacar la apertura de: ' . $entrada);

            $this->assertSame($entrada, CifrasDeArticulosIaHelper::sin_correccion_sin_dato_anterior($entrada, true), 'Con un número ya visto la corrección es legítima y no se toca: ' . $entrada);
        }

        // Un texto sin ninguna corrección queda idéntico en los dos casos.
        $limpio = 'Hay 3 artículos en stock negativo.';

        $this->assertSame($limpio, CifrasDeArticulosIaHelper::sin_correccion_sin_dato_anterior($limpio, false));
        $this->assertSame($limpio, CifrasDeArticulosIaHelper::sin_correccion_sin_dato_anterior($limpio, true));
    }

    /**
     * 🔴 CA4: si un mensaje anterior del asistente (listo) le dio un número a la persona, la corrección llega igual; y el prompt
     * ya no enseña la frase vieja y trae la nueva. Hoy el texto llega (eso ya funciona) pero el prompt todavía dice «decí que el
     * dato anterior estaba mal y dá el verificado» y no trae la condición.
     *
     * @test
     */
    public function test_ca4_con_un_numero_ya_visto_la_correccion_llega_y_el_prompt_trae_la_condicion()
    {
        $corregido = 'Son más que los 463 que te dije antes: ese dato anterior estaba mal, el número verificado es 599.';

        $this->el_modelo_contesta_siempre($corregido);

        list($conversation, $assistant) = $this->conversacion(
            'Antes dijiste 463 y el Excel trae 599, ¿cuál es?',
            [['user', '¿Cuántos artículos tienen el stock en cero?'], ['assistant', 'Hay 463 artículos con stock en cero.']]
        );

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame($corregido, $texto, 'La persona sí vio el 463: la corrección es legítima y llega igual.');

        $prompt = (new AsistenteIaService())->build_system_prompt($conversation, $this->comercio, false);

        // Con strpos y no assertStringContainsString: si falla no vuelca el prompt entero en la salida.
        $this->assertFalse(strpos($prompt, 'decí que el dato anterior estaba mal y dá el verificado'), 'El prompt ya no puede enseñar la frase vieja.');
        $this->assertNotFalse(strpos($prompt, 'SOLO si ese otro número se lo diste en un mensaje anterior de esta conversación'), 'El prompt tiene que traer la condición nueva.');
        $this->assertNotFalse(strpos($prompt, 'si es tu primera respuesta, dá el número sin hablar de correcciones'));
    }
}
