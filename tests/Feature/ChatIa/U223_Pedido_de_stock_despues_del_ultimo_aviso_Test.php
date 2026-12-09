<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ReferenciaALoAnteriorIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261201 (P5, CA19 y CA20): un pedido de stock que llega enseguida después del
 * último aviso de «se quedó sin stock» propone ESE artículo en una línea, en vez de preguntar cuál de los tres.
 *
 * 🔴 EL CASO REAL (Truvari, WhatsApp): tres avisos «📦 Se quedó sin stock *X* (stock 0)» (15:14:51, 15:15:51 y
 * 15:45:50) y, 30 segundos después del último, «Agrégale 4 unidades en stock». El asistente preguntó «¿a cuál de
 * los tres?» y después repitió la pregunta. Lo que la persona tenía delante era el último aviso.
 *
 * Qué fija este archivo (`ReferenciaALoAnteriorIaHelper::nota()`, rama nueva sin palabra de referencia):
 *   - CA19: pedido de carga con cantidad, sin artículo nombrado, a ≤ 5 min del último aviso → nota con los
 *     segundos, el nombre y el articulo_id de ese aviso, y la nota viaja pegada al último turno del usuario.
 *   - CA20 (regresión, hoy ya pasa): pasados 5 minutos, sin cantidad o nombrando otro artículo → null, como hoy.
 *
 * Fixtures sintéticos (artículos «P223»). Moldes: U192 (la conversación con avisos) y 107 (el modelo doblado).
 *
 * IMPORTANTE (PHP 7.4): sin match, sin str_contains, sin nullsafe, sin argumentos nombrados, sin union types ni enum.
 *
 * @group chat-ia
 */
class U223_Pedido_de_stock_despues_del_ultimo_aviso_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User */
    protected $comercio;

    /** @var array<string, Article> Los artículos de los avisos, por clave corta. */
    protected $articulos = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => 'clave-anthropic-de-prueba-u223',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u223',
            'services.deepseek.model'          => 'deepseek-general-u223',
            'services.deepseek.model_agil'     => 'deepseek-flash-u223',
            'services.deepseek.model_profundo' => 'deepseek-pro-u223',
            'services.deepseek.model_vision'   => 'deepseek-vision-u223',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Vinoteca U223',
            'company_name' => 'Bebidas U223',
            'email'        => 'ultimo-aviso-u223-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = 'resuelto';
        $this->comercio->save();

        foreach (['renacer' => 'Renacer Cabernet Franc P223', 'jack' => 'Jack Daniels P223', 'ala' => 'Ala Colorada Cabernet Franc P223'] as $clave => $nombre) {
            $this->articulos[$clave] = Article::create(['name' => $nombre, 'user_id' => $this->comercio->id, 'status' => 'active', 'stock' => 0]);
        }
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * Un mensaje de WhatsApp con su hora (la hora se fija cruda: las marcas de tiempo las pone la base).
     *
     * @param  AiConversation  $conversation
     * @param  string  $rol
     * @param  string|null  $contenido
     * @param  string  $hora  'HH:MM:SS' del 30/11/2026.
     * @param  string  $estado
     * @return AiMessage
     */
    protected function mensaje(AiConversation $conversation, $rol, $contenido, $hora, $estado = 'listo')
    {
        $mensaje = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => $rol,
            'contenido'            => $contenido,
            'estado'               => $estado,
            'acciones_habilitadas' => $rol === 'assistant',
            'canal'                => AiMessage::CANAL_WHATSAPP,
        ]);

        DB::table('ai_messages')->where('id', $mensaje->id)->update(['created_at' => '2026-11-30 ' . $hora, 'updated_at' => '2026-11-30 ' . $hora]);

        return $mensaje->fresh();
    }

    /**
     * El aviso automático de sin stock de un artículo.
     *
     * @param  string  $nombre
     * @return string
     */
    protected function aviso_de($nombre)
    {
        return '📦 Se quedó sin stock *' . $nombre . '* (stock 0). Si querés, te ayudo a reponerlo.';
    }

    /**
     * La conversación del caso real: tres avisos y el pedido a la hora dada, con el assistant pendiente.
     *
     * @param  string  $pedido
     * @param  string  $hora_del_pedido  'HH:MM:SS'.
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function la_conversacion($pedido, $hora_del_pedido)
    {
        $conversation = AiConversation::create([
            'user_id'      => $this->comercio->id,
            'auth_user_id' => $this->comercio->id,
            'origen'       => AiConversation::ORIGEN_WHATSAPP,
        ]);

        $this->mensaje($conversation, 'assistant', $this->aviso_de('Renacer Cabernet Franc P223'), '15:14:51');
        $this->mensaje($conversation, 'assistant', $this->aviso_de('Jack Daniels P223'), '15:15:51');
        $this->mensaje($conversation, 'assistant', $this->aviso_de('Ala Colorada Cabernet Franc P223'), '15:45:50');
        $this->mensaje($conversation, 'user', $pedido, $hora_del_pedido);

        $pendiente = $this->mensaje($conversation, 'assistant', null, $hora_del_pedido, 'pendiente');

        return [$conversation, $pendiente];
    }

    // ---------------------------------------------------------------------
    // CA19 — el último aviso es el candidato
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA19: «Agrégale 4 unidades en stock» 30 segundos después del aviso de Ala Colorada: la nota dice los
     * segundos, el nombre, el articulo_id y que no se le listen los otros avisos. Y esa nota viaja pegada al
     * último turno del usuario que recibe el modelo. Hoy `nota()` devuelve null (no hay palabra de referencia).
     *
     * @test
     */
    public function propone_el_ultimo_aviso()
    {
        list($conversation, $pendiente) = $this->la_conversacion('Agrégale 4 unidades en stock', '15:46:20');

        $nota = ReferenciaALoAnteriorIaHelper::nota($conversation, $pendiente);

        $this->assertNotNull($nota, 'El pedido llegó enseguida del último aviso: hay nota.');
        $this->assertStringContainsString('30 s después', $nota);
        $this->assertStringContainsString('Ala Colorada Cabernet Franc P223', $nota);
        $this->assertStringContainsString('articulo_id ' . $this->articulos['ala']->id, $nota);
        $this->assertStringContainsString('no le listes los otros avisos', $nota);
        $this->assertStringNotContainsString('Renacer', $nota, 'No se nombran los otros avisos.');

        // De punta a punta: el último turno del usuario que le llega al modelo lleva la nota.
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (U223)']], 500));
        $secuencia->push([
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => 'end_turn',
            'content'     => [['type' => 'text', 'text' => '¿Las 4 van a Ala Colorada Cabernet Franc P223, el último que se quedó sin stock?']],
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ], 200);

        Http::fake(['api.deepseek.com/*' => $secuencia, '*' => Http::response(['error' => 'host sin stub'], 500)]);

        (new AsistenteIaService())->responder($conversation, $pendiente);

        $cuerpos = [];

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $cuerpos[] = json_decode($par[0]->body(), true);
            }
        }

        $this->assertNotEmpty($cuerpos, 'El modelo recibió el pedido.');

        $ultimo = $cuerpos[0]['messages'][count($cuerpos[0]['messages']) - 1];

        $this->assertSame('user', $ultimo['role']);
        $this->assertStringContainsString('30 s después', is_string($ultimo['content']) ? $ultimo['content'] : json_encode($ultimo['content'], JSON_UNESCAPED_UNICODE), 'La nota viaja pegada al último turno del usuario.');
    }

    // ---------------------------------------------------------------------
    // CA20 — lo que NO dispara
    // ---------------------------------------------------------------------

    /**
     * CA20 (guarda de regresión, hoy ya pasa): sin nota si el pedido llega 6 minutos después del último aviso,
     * si no trae cantidad («Gracias») o si nombra otro artículo («Agregale 4 al Jack Daniels P223»).
     *
     * @test
     */
    public function sin_nota_si_paso_el_tiempo_o_no_es_carga()
    {
        $casos = [
            'seis minutos después del último aviso' => ['Agrégale 4 unidades en stock', '15:51:50'],
            'sin cantidad'                          => ['Gracias', '15:46:20'],
            'nombra otro artículo'                  => ['Agregale 4 al Jack Daniels P223', '15:46:20'],
        ];

        foreach ($casos as $descripcion => $caso) {

            list($conversation, $pendiente) = $this->la_conversacion($caso[0], $caso[1]);

            $this->assertNull(ReferenciaALoAnteriorIaHelper::nota($conversation, $pendiente), 'Sin nota: ' . $descripcion . '.');
        }
    }
}
