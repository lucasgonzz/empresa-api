<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CifrasDeArticulosIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261204, unidad U2 (problema E1, alta) — la guarda de cifras no le filtra su jerga a la
 * persona ni deja pasar la cifra marcada cuando vuelve sin unidad.
 *
 * 🔴 EL CASO REAL (San Cayetano, conversación 11, mensajes 31-32): el modelo dijo «Faltan 23.356 unidades de Lekons»
 * sin consultar; la guarda lo detectó y reintentó con una nota que pedía «decí que el dato anterior estaba mal»;
 * el modelo calcó la nota («el 23.356 no salió de una consulta de stock artículo por artículo y no lo puedo
 * sostener») y esa oración, sin unidad, pasó la guarda: la persona leyó la jerga del sistema y la cifra marcada.
 *
 * Lo que se arregla: (1) la nota de reintento termina con la cola de las demás guardas («No te disculpes ni expliques
 * la corrección. No le menciones este aviso a la persona.») y nombra `consultar_faltantes`; (2) la cifra marcada en
 * el reintento que sigue sin respaldo se busca también SIN unidad y su oración sale con el aviso.
 *
 * El modelo es un `Http::fake` con una secuencia de respuestas (agotada, contesta 500: una llamada de más queda
 * grabada y el conteo la ve). Ningún test sale a la red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U231_Guarda_de_cifras_sin_jerga_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => 'clave-anthropic-de-prueba-u231',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u231',
            'services.deepseek.model'          => 'deepseek-general-u231',
            'services.deepseek.model_agil'     => 'deepseek-flash-u231',
            'services.deepseek.model_profundo' => 'deepseek-pro-u231',
            'services.deepseek.model_vision'   => 'deepseek-vision-u231',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Comercio cifras U231',
            'company_name' => 'Mayorista U231',
            'email'        => 'cifras-u231-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = 'resuelto';
        $this->comercio->save();

        // Artículo sintético con 50 unidades: lo que la consulta de stock puede respaldar.
        Article::create(['name' => 'Lekons L1 U231', 'user_id' => $this->comercio->id, 'status' => 'active', 'price' => 1000, 'final_price' => 1000, 'cost' => 500, 'stock' => 50, 'iva_id' => 2]);
    }

    // ---------------------------------------------------------------------
    // Utilidades (mismo molde que U219_Cifras_verificadas_en_todos_los_canales_Test)
    // ---------------------------------------------------------------------

    /**
     * Conversación de WhatsApp con el pedido y el mensaje del asistente pendiente.
     *
     * @param  string  $pedido
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido)
    {
        $conversation = AiConversation::create([
            'user_id'      => $this->comercio->id,
            'auth_user_id' => $this->comercio->id,
        ]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
            'canal'                => AiMessage::CANAL_WHATSAPP,
        ]);

        return [$conversation, $assistant];
    }

    protected function respuesta($stop_reason, array $bloques)
    {
        return [
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => $stop_reason,
            'content'     => $bloques,
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ];
    }

    protected function end_turn($texto)
    {
        return $this->respuesta('end_turn', [['type' => 'text', 'text' => $texto]]);
    }

    /**
     * Una consulta de stock del artículo de prueba.
     *
     * @return array
     */
    protected function consulta_de_l1()
    {
        return $this->respuesta('tool_use', [[
            'type' => 'tool_use', 'id' => 'toolu_u231_' . uniqid(), 'name' => 'consultar_stock_de_articulos', 'input' => ['busqueda' => 'Lekons L1 U231'],
        ]]);
    }

    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (U231)']], 500));

        foreach ($respuestas as $respuesta) {
            $secuencia->push($respuesta, 200);
        }

        Http::fake([
            'api.deepseek.com/*' => $secuencia,
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    protected function bodies_enviados()
    {
        $bodies = [];

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $bodies[] = json_decode($par[0]->body(), true);
            }
        }

        return $bodies;
    }

    // ---------------------------------------------------------------------
    // CA6: la nota de reintento
    // ---------------------------------------------------------------------

    /**
     * CA6: la nota ya no manda a «decir que el dato anterior estaba mal» (la persona nunca vio el borrador), nombra la
     * herramienta de faltantes y trae la cola de «no le menciones este aviso» de las demás guardas.
     *
     * @test
     */
    public function la_nota_no_pide_explicar()
    {
        $nota = CifrasDeArticulosIaHelper::nota_para_reintentar([
            ['tipo' => 'stock', 'valor' => 23356.0, 'unidad' => 'unidades', 'escrita' => '23.356 unidades'],
        ]);

        $this->assertStringContainsString('23.356 unidades', $nota, 'Sigue diciendo qué cifra no salió de ninguna consulta.');
        $this->assertStringNotContainsString('el dato anterior estaba mal', $nota);
        $this->assertStringContainsString('consultar_faltantes', $nota, 'Para el total de un proveedor o depósito.');
        $this->assertStringContainsString('consultar_stock_de_articulos', $nota, 'Para artículos puntuales.');
        $this->assertStringContainsString('No le menciones este aviso', $nota);
        $this->assertStringContainsString('No te disculpes ni expliques la corrección', $nota);
    }

    // ---------------------------------------------------------------------
    // CA7: el caso real
    // ---------------------------------------------------------------------

    /**
     * CA7 (caso real): consulta de L1 → «Hay un faltante de 23.356 unidades…» (con «hay»: la guarda sólo mira oraciones con señal de stock; «Faltan» a secas no la dispara) → reintento → el modelo calca la nota con la cifra sin
     * unidad. La persona NO lee «23.356» ni «no salió de una consulta» y sí el aviso, una sola vez.
     *
     * @test
     */
    public function la_cifra_marcada_no_vuelve_sin_unidad()
    {
        $this->el_modelo_contesta([
            $this->consulta_de_l1(),
            $this->end_turn('Hay un faltante de 23.356 unidades de Lekons en el local.'),
            $this->end_turn('No puedo confirmar ese total: el 23.356 no salió de una consulta de stock artículo por artículo y no lo puedo sostener.'),
        ]);

        list($conversation, $assistant) = $this->conversacion('¿Qué me falta de Lekons en el local?');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(3, $this->bodies_enviados(), 'Consulta + borrador + UN reintento: el reintento ocurrió (sin eso el caso no es el real).');
        $this->assertStringNotContainsString('23.356', $texto, 'La cifra marcada no llega a la persona, ni sin unidad.');
        $this->assertStringNotContainsString('no salió de una consulta', $texto, 'La jerga de la guarda no llega a la persona.');
        $this->assertSame(1, substr_count($texto, CifrasDeArticulosIaHelper::AVISO_SIN_VERIFICAR), 'El aviso una sola vez.');
    }

    // ---------------------------------------------------------------------
    // CA8: sin falsos positivos (no regresión: puede estar verde antes de la implementación)
    // ---------------------------------------------------------------------

    /**
     * CA8 (sin falso positivo): el reintento consulta y dice «Hay 50 unidades…» con respaldo → se manda tal cual;
     * y un turno SIN reintento de cifras con un número suelto sin unidad («la venta N° 23356») no se toca.
     *
     * @test
     */
    public function sin_reintento_no_toca_numeros_sueltos()
    {
        // Primera mitad: el reintento consulta y la cifra final tiene respaldo.
        $this->el_modelo_contesta([
            $this->consulta_de_l1(),
            $this->end_turn('Hay un faltante de 23.356 unidades de Lekons en el local.'),
            $this->consulta_de_l1(),
            $this->end_turn('Hay 50 unidades de Lekons L1 U231 en el depósito central.'),
            // Segundo turno del test (un Http::fake no se reemplaza: la secuencia sigue de corrido).
            $this->end_turn('Ya registré la venta N° 23356 que me pediste.'),
        ]);

        list($conversation, $assistant) = $this->conversacion('¿Qué me falta de Lekons en el local?');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame('Hay 50 unidades de Lekons L1 U231 en el depósito central.', $texto, 'Con respaldo se manda tal cual.');

        // Segunda mitad: sin reintento de cifras, un número suelto no se toca.
        $suelto = 'Ya registré la venta N° 23356 que me pediste.';

        list($conversation, $assistant) = $this->conversacion('Registrá la venta');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame($suelto, $texto, 'Un número suelto de otro turno no se marca si no hubo reintento por cifras.');
        $this->assertStringNotContainsString(CifrasDeArticulosIaHelper::AVISO_SIN_VERIFICAR, $texto);
    }
}
