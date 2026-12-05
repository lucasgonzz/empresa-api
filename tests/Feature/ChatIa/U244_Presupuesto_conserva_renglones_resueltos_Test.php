<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\PropuestaPresupuestoIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Client;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261205, unidad U6 (problema F5, media) — el presupuesto largo conserva, entre turnos, los
 * renglones que ya se resolvieron.
 *
 * 🔴 EL CASO REAL (San Blas, conversaciones 55-56 del 04/12/2026): un presupuesto de muchos renglones. Un renglón era
 * ambiguo («rejilla 10x10»: dos artículos), el asistente preguntó cuál y la persona contestó. En el turno siguiente el
 * modelo mandó los renglones OTRA VEZ por nombre: como «rejilla pvc 10x10» coincide exacto con otro artículo, el sistema
 * lo tomó y repreguntó por cosas ya contestadas, y el presupuesto terminó con una rejilla que la persona no había
 * elegido. Causa: con `faltan`, `proponer()` sale sin guardar nada de lo resuelto y el `tool_result` no viaja al historial
 * del turno siguiente.
 *
 * Lo que se arregla: cuando el presupuesto sale con `faltan`, la respuesta suma `ya_resueltos` (renglón, articulo_id,
 * nombre y cantidad de los que SÍ se resolvieron); el asistente los guarda en `ai_messages.renglones_resueltos` y el
 * historial del turno siguiente se los vuelve a mostrar al modelo para que los mande por `articulo_id`.
 *
 * Fixture (PLAN §6): «REJILLA PVC 10x10» (R1), «REJILLAS PVC P/PIL.PATIO 10x10» (R2) y «CAÑO PVC 40 X 4M» (C1);
 * cliente CAMILO. El modelo es un `Http::fake` con secuencia. Ningún test sale a la red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U244_Presupuesto_conserva_renglones_resueltos_Test extends EmpresaTestCase
{
    /** @var User */
    protected $dueno;

    /** @var array<int,ExtencionEmpresa> Extensiones enganchadas por este archivo. */
    protected $extensiones_enganchadas = [];

    /** @var Article R1: «REJILLA PVC 10x10». */
    protected $rejilla_1;

    /** @var Article R2: «REJILLAS PVC P/PIL.PATIO 10x10». */
    protected $rejilla_2;

    /** @var Article C1: «CAÑO PVC 40 X 4M». */
    protected $cano;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => 'clave-anthropic-de-prueba-u244',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u244',
            'services.deepseek.model'          => 'deepseek-general-u244',
            'services.deepseek.model_agil'     => 'deepseek-flash-u244',
            'services.deepseek.model_profundo' => 'deepseek-pro-u244',
            'services.deepseek.model_vision'   => 'deepseek-vision-u244',
            'broadcasting.default'             => 'null',
        ]);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->dar_extension('agentes_ia');
        $this->dar_extension(PropuestaPresupuestoIaHelper::EXTENSION);

        User::where('id', $this->dueno->id)->update(['agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'agil', 'agente_confianza' => 'cauteloso']);
        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        Auth::forgetGuards();
        Auth::shouldUse('web');
        $this->actingAs($this->dueno, 'web');

        Client::create(['name' => 'CAMILO', 'user_id' => $this->dueno->id]);

        $this->rejilla_1 = $this->crear_articulo_u244('REJILLA PVC 10x10', 1500);
        $this->rejilla_2 = $this->crear_articulo_u244('REJILLAS PVC P/PIL.PATIO 10x10', 2500);
        $this->cano      = $this->crear_articulo_u244('CAÑO PVC 40 X 4M', 4000);
    }

    protected function tearDown(): void
    {
        foreach ($this->extensiones_enganchadas as $extencion) {
            $this->dueno->extencions()->detach($extencion->id);
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * @param  string  $slug
     * @return void
     */
    protected function dar_extension($slug)
    {
        $extencion = ExtencionEmpresa::where('slug', $slug)->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');

        $this->extensiones_enganchadas[] = $extencion;
    }

    /**
     * Un artículo del dueño con el precio fijo dado.
     *
     * @param  string  $nombre
     * @param  int|float  $precio
     * @return Article
     */
    protected function crear_articulo_u244($nombre, $precio)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => $precio,
            'cost'        => $precio / 2,
            'stock'       => 100,
            'iva_id'      => 2,
        ]);
    }

    /**
     * Una conversación del panel con el pedido y el assistant pendiente (con las herramientas de carga).
     *
     * @param  string  $pedido
     * @param  AiConversation|null  $conversation  Si se da, el pedido se suma a esa conversación.
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido, $conversation = null)
    {
        if (is_null($conversation)) {
            $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);
        }

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * El pedido del presupuesto de la charla real: el caño (un solo artículo) y la rejilla (dos candidatos).
     *
     * @return array
     */
    protected function pedido_con_rejilla_ambigua()
    {
        return [
            'cliente' => 'Camilo',
            'items'   => [
                ['articulo' => 'caño pvc 40', 'cantidad' => 3],
                ['articulo' => 'rejilla 10x10', 'cantidad' => 2],
            ],
        ];
    }

    /**
     * Llama a una herramienta de carga por el despacho real del bucle y devuelve lo que ve el modelo.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  string  $nombre
     * @param  array  $input
     * @return array
     */
    protected function herramienta($conversation, $assistant, $nombre, array $input)
    {
        $resultado = HerramientasDeCarga::ejecutar($nombre, $input, $conversation, $assistant);

        $cuerpo = json_decode($resultado['content'], true);

        return is_array($cuerpo) ? $cuerpo : ['_crudo' => (string) $resultado['content']];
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

    protected function tool_use($nombre, array $input)
    {
        return $this->respuesta('tool_use', [['type' => 'tool_use', 'id' => 'toolu_u244_' . uniqid(), 'name' => $nombre, 'input' => $input]]);
    }

    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (U244)']], 500));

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

    /**
     * Todo el texto del historial que viaja al modelo en un pedido (strings y bloques `text`), sin escapar.
     *
     * @param  array  $body
     * @return string
     */
    protected function historial_como_texto(array $body)
    {
        $textos = [];

        foreach ($body['messages'] as $mensaje) {

            if (is_string($mensaje['content'])) {
                $textos[] = $mensaje['content'];

                continue;
            }

            foreach ($mensaje['content'] as $bloque) {
                if (isset($bloque['type']) && $bloque['type'] === 'text') {
                    $textos[] = (string) $bloque['text'];
                }
            }
        }

        return implode("\n", $textos);
    }

    // ---------------------------------------------------------------------
    // CA20 a CA22
    // ---------------------------------------------------------------------

    /**
     * CA20: con un renglón ambiguo, `faltan` trae las dos rejillas como opciones y `ya_resueltos` trae el caño que SÍ se
     * resolvió, con el texto con que lo pidió el modelo, su articulo_id, su nombre y la cantidad.
     *
     * @test
     */
    public function faltan_trae_ya_resueltos()
    {
        list($conversation, $assistant) = $this->conversacion('Hacele un presupuesto a Camilo: 3 caños pvc 40 y 2 rejillas 10x10');

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_presupuesto', $this->pedido_con_rejilla_ambigua());

        $texto = json_encode($respuesta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->assertArrayHasKey('faltan', $respuesta, 'La rejilla es ambigua: pide aclarar. ' . $texto);
        $this->assertStringContainsString('REJILLA PVC 10x10', $texto);
        $this->assertStringContainsString('REJILLAS PVC P/PIL.PATIO 10x10', $texto);

        $this->assertArrayHasKey('ya_resueltos', $respuesta, 'Lo que sí se resolvió viaja en la respuesta: ' . $texto);
        $this->assertCount(1, $respuesta['ya_resueltos']);

        $caño = $respuesta['ya_resueltos'][0];

        $this->assertSame('caño pvc 40', $caño['renglon']);
        $this->assertEquals($this->cano->id, $caño['articulo_id']);
        $this->assertSame('CAÑO PVC 40 X 4M', $caño['articulo']);
        $this->assertEquals(3, $caño['cantidad']);

        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'Con `faltan` no hay tarjeta.');
    }

    /**
     * 🔴 CA21 (dos turnos, el caso real): el primer turno llama `proponer_presupuesto` y pregunta cuál rejilla; el
     * assistant guarda en `renglones_resueltos` el caño ya resuelto. En el turno siguiente, lo que viaja al modelo trae
     * «YA resueltos» y el `articulo_id` del caño: puede mandarlo por id y no repreguntar.
     *
     * @test
     */
    public function los_resueltos_viajan_al_turno_siguiente()
    {
        $pregunta = '¿Cuál rejilla querés: la REJILLA PVC 10x10 o la REJILLAS PVC P/PIL.PATIO 10x10?';

        $this->el_modelo_contesta([
            $this->tool_use('proponer_presupuesto', $this->pedido_con_rejilla_ambigua()),
            $this->end_turn($pregunta),
            $this->end_turn('Entendido, la rejilla de patio.'),
        ]);

        list($conversation, $assistant) = $this->conversacion('Hacele un presupuesto a Camilo: 3 caños pvc 40 y 2 rejillas 10x10');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame($pregunta, $texto);

        // Lo que el job hace al terminar el turno: deja el texto en el mensaje.
        $assistant->contenido = $texto;
        $assistant->estado    = 'listo';
        $assistant->save();

        $guardado = $assistant->fresh()->renglones_resueltos;

        $this->assertNotEmpty($guardado, 'El assistant guardó los renglones resueltos (ai_messages.renglones_resueltos).');
        $this->assertSame((int) $this->cano->id, (int) $guardado[0]['articulo_id']);

        // Turno siguiente: la persona elige la rejilla.
        list($conversation, $assistant_2) = $this->conversacion('La rejilla de patio, la segunda', $conversation);

        (new AsistenteIaService())->responder($conversation, $assistant_2);

        $bodies = $this->bodies_enviados();

        $this->assertCount(3, $bodies, 'La consulta del primer turno, su cierre y el segundo turno.');

        $historial = $this->historial_como_texto($bodies[2]);

        $this->assertStringContainsString('YA resueltos', $historial, 'El historial del turno siguiente trae los renglones ya resueltos.');
        $this->assertStringContainsString('"articulo_id":' . $this->cano->id, $historial, 'Con el articulo_id del caño, para mandarlo por id.');
    }

    /**
     * CA22 (regresión de lo que ya funciona; fija el caso real): si el modelo manda el renglón con `articulo_id`, ese
     * artículo gana aunque el nombre coincida exacto con otro. La tarjeta lleva R2 y no R1.
     *
     * @test
     */
    public function el_id_elegido_se_respeta()
    {
        list($conversation, $assistant) = $this->conversacion('La rejilla de patio');

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_presupuesto', [
            'cliente' => 'Camilo',
            'items'   => [
                ['articulo_id' => $this->cano->id, 'articulo' => 'caño pvc 40', 'cantidad' => 3],
                // El nombre coincide EXACTO con R1, pero la persona eligió R2: el id manda.
                ['articulo_id' => $this->rejilla_2->id, 'articulo' => 'REJILLA PVC 10x10', 'cantidad' => 2],
            ],
        ]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $tarjeta = AiMessageAction::find($respuesta['tarjeta_id']);

        $ids = [];

        foreach ($tarjeta->datos['payload']['articles'] as $articulo) {
            $ids[] = (int) $articulo['id'];
        }

        $this->assertEqualsCanonicalizing([(int) $this->cano->id, (int) $this->rejilla_2->id], $ids, 'La tarjeta lleva R2, no R1.');
    }
}
