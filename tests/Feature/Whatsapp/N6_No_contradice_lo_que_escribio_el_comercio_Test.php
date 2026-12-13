<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappAgentScheduler;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261213-b (N6) — el agente de clientes no contradice lo que escribió una persona del comercio.
 *
 * 🔴 EL CASO REAL (Ferre Total, chat 139, mensajes 702-713): el cliente preguntó por un artículo («tienen de 3 1/2?»), el
 * agente contestó que no había stock y que lo consultaba con el equipo, y 21 minutos después un empleado escribió desde el
 * celular «tenemos cuantos necesitas». Cuando el cliente repreguntó «Genial! Cuánto salen?», el agente (que ya no estaba en
 * pausa: la pausa por persona es de 10 minutos) contestó «sin stock… lo consulto con el equipo», o sea que contradijo al
 * empleado delante del cliente. El bloque del catálogo («SIN STOCK») va al final del último turno y le ganó a la consigna.
 *
 * Lo que fija este archivo:
 *  - CA9: si la persona del negocio dijo que hay (hace menos de 3 horas) y la IA contesta que no hay stock o que lo consulta
 *    con el equipo, el job no guarda ni manda nada (el chat queda para quien ya lo atiende);
 *  - CA10: el último turno del cliente que viaja a la IA lleva una nota con lo último que dijo la persona, y va DESPUÉS del
 *    encabezado del catálogo (lo más cercano a la respuesta, que es lo que le ganó a la consigna);
 *  - CA11 (guardas): si la IA contesta otra cosa («Sale $199,27…») se guarda como siempre; sin lo escrito por la persona, la
 *    respuesta «sin stock… lo consulto» se guarda como hoy y no hay nota; con lo escrito hace 4 horas no hay nota ni silencio.
 *
 * Todo sin red real: la IA y los embeddings van con Http::fake y la cola con Queue::fake (con sync el delay se ignora).
 * PHP 7.4.
 *
 * @group whatsapp
 * @group asistente-diario-20261213-b
 */
class N6_No_contradice_lo_que_escribio_el_comercio_Test extends TestCase
{
    use DatabaseTransactions;

    const SLUG = 'agentes_ia';

    /** Lo que escribió el empleado desde el celular. */
    const DICHO_POR_EL_EMPLEADO = 'tenemos cuantos necesitas';

    /** El artículo del caso, sin stock cargado. */
    const NOMBRE_DEL_ARTICULO = 'TORNILLO AUTOPERFORANTE 3 1/2 N6';

    /** Lo que contesta la IA cuando contradice al empleado. */
    const RESPUESTA_QUE_CONTRADICE = 'Ese artículo figura a $199,27 pero sin stock cargado ahora. Lo consulto con el equipo y te confirmo.';

    /** Lo que contesta la IA cuando sigue lo que dijo el empleado. */
    const RESPUESTA_QUE_SIGUE = 'Sale $199,27 cada uno. ¿Cuántos te separo?';

    /** Encabezado del bloque del catálogo (prefijo fijo del texto de WhatsappBotAiService::CATALOG_HEADER). */
    const ENCABEZADO_DEL_CATALOGO = '[Nota interna del sistema, el cliente no la ve] Resultado de buscar la consulta';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** Texto crudo que devuelve el fake de la IA. */
    protected $texto_de_la_ia = self::RESPUESTA_QUE_CONTRADICE;

    /** Payloads que viajaron al modelo, en orden. */
    protected $payloads_ia = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => null]);
        config(['services.openai.api_key' => 'clave-openai-de-prueba']);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp N6',
            'company_name' => 'Ferreteria N6',
            'email'        => 'whatsapp-n6-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-n6',
            'phone_number_id'          => '5491100000106',
            'webhook_secret'           => 'secreto-n6',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
        ]);

        $extencion = ExtencionEmpresa::where('slug', self::SLUG)->first()
            ?: ExtencionEmpresa::forceCreate(['slug' => self::SLUG, 'name' => 'WhatsApp']);
        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');

        Queue::fake();
        Event::fake();

        $this->fakes_de_red();

        // El artículo del caso: stock 0 y un embedding igual al de cualquier consulta (la búsqueda lo trae siempre).
        $articulo = Article::create([
            'name'        => self::NOMBRE_DEL_ARTICULO,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => 199.27,
            'stock'       => 0,
            'slug'        => Str::slug(self::NOMBRE_DEL_ARTICULO) . '-' . uniqid(),
        ]);

        DB::table('articles')->where('id', $articulo->id)->update(['embedding' => json_encode([1.0, 0.0, 0.0])]);
    }

    /**
     * Dobla la red: los embeddings y el modelo (que devuelve `$texto_de_la_ia` y guarda lo que recibió).
     *
     * @return void
     */
    protected function fakes_de_red()
    {
        Http::fake([
            'api.openai.com/*'    => Http::response(['model' => 'text-embedding-3-small', 'data' => [['embedding' => [1.0, 0.0, 0.0]]], 'usage' => ['prompt_tokens' => 7, 'total_tokens' => 7]], 200),
            'api.deepseek.com/*' => function ($request) {
                $this->payloads_ia[] = $request->data();

                return Http::response([
                    'model'   => 'claude-de-prueba',
                    'content' => [['type' => 'text', 'text' => $this->texto_de_la_ia]],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
    }

    /**
     * El chat del caso real. Mensajes, del más viejo al más nuevo:
     *   entrante «tienen de 3 1/2?» (hace 40 min) · saliente de la IA «sin stock… lo consulto con el equipo» (hace 38 min) ·
     *   [saliente `celular` «tenemos cuantos necesitas» hace `$minutos_del_celular` min, si se pide] · entrante «Genial! Cuánto salen?» (ahora).
     *
     * @param  int|null  $minutos_del_celular  null = la persona del negocio no escribió nada.
     * @return \App\Models\WhatsappChat
     */
    protected function chat_del_caso($minutos_del_celular = 21)
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => 'test-' . uniqid(),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        $primero = $this->mensaje($chat, 'in', 'cliente', 'tienen de 3 1/2?', 40 * 60 + 5);

        $this->mensaje($chat, 'out', 'ia', 'Ese artículo figura sin stock cargado ahora. Lo consulto con el equipo y te confirmo.', 38 * 60, ['ai_status' => 'enviado']);

        if (!is_null($minutos_del_celular)) {

            $this->mensaje($chat, 'out', 'celular', self::DICHO_POR_EL_EMPLEADO, $minutos_del_celular * 60);
        }

        $this->mensaje($chat, 'in', 'cliente', 'Genial! Cuánto salen?', 0);

        // Un token de debounce vigente para correr el job.
        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        return $chat;
    }

    /**
     * Un mensaje del chat, creado hace `$segundos_atras` segundos.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @param  string  $direccion  in | out
     * @param  string  $source
     * @param  string  $texto
     * @param  int  $segundos_atras
     * @param  array  $extra
     * @return \App\Models\WhatsappChatMessage
     */
    protected function mensaje(WhatsappChat $chat, $direccion, $source, $texto, $segundos_atras, array $extra = [])
    {
        $mensaje = WhatsappChatMessage::create(array_merge([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => $direccion,
            'source'           => $source,
            'body'             => $texto,
        ], $extra));

        DB::table('whatsapp_chat_messages')->where('id', $mensaje->id)->update([
            'created_at' => now()->subSeconds($segundos_atras),
            'updated_at' => now()->subSeconds($segundos_atras),
        ]);

        return $mensaje;
    }

    /**
     * Corre el job con el token vigente.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return void
     */
    protected function correr_job(WhatsappChat $chat)
    {
        $token = (int) $chat->fresh()->ai_schedule_token;

        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));
    }

    /**
     * Cuántos salientes tiene el chat.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return int
     */
    protected function cantidad_de_salientes(WhatsappChat $chat)
    {
        return WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->count();
    }

    /**
     * El texto del último turno `user` del último payload que viajó a la IA.
     *
     * @return string
     */
    protected function ultimo_turno_del_cliente()
    {
        $this->assertNotEmpty($this->payloads_ia, 'El turno tenía que hablarle al modelo.');

        $payload = $this->payloads_ia[count($this->payloads_ia) - 1];

        $turnos = $payload['messages'];

        $ultimo = $turnos[count($turnos) - 1];

        $this->assertSame('user', $ultimo['role']);

        return is_array($ultimo['content']) ? json_encode($ultimo['content'], JSON_UNESCAPED_UNICODE) : (string) $ultimo['content'];
    }

    /**
     * 🔴 CA9 — La persona dijo «tenemos cuantos necesitas» hace 21 minutos y la IA contesta «sin stock… lo consulto con el
     * equipo»: no se guarda ni se manda nada (ni borrador ni envío).
     *
     * @test
     */
    public function ca9_la_respuesta_que_contradice_al_comercio_no_se_guarda_ni_se_manda()
    {
        $chat = $this->chat_del_caso(21);

        $antes = $this->cantidad_de_salientes($chat);

        $this->assertSame(2, $antes, 'La escena tiene dos salientes: el de la IA y el del celular.');

        $this->texto_de_la_ia = self::RESPUESTA_QUE_CONTRADICE;

        $this->correr_job($chat);

        // El modelo sí se consultó (con el catálogo, que trae el artículo sin stock): lo que cambia es lo que se hace con la respuesta.
        $this->assertNotEmpty($this->payloads_ia, 'El agente tenía que llegar al modelo (fuera de la pausa de 10 minutos).');
        $this->assertStringContainsString(self::NOMBRE_DEL_ARTICULO, $this->ultimo_turno_del_cliente(), 'El catálogo del turno trae el artículo.');

        $this->assertSame($antes, $this->cantidad_de_salientes($chat), 'No queda ningún saliente nuevo: el chat es de la persona que ya lo atiende.');
        $this->assertSame(0, WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('source', 'ia')->where('ai_status', 'a_confirmar')->count(), 'Tampoco un borrador.');
    }

    /**
     * 🔴 CA10 — El último turno del cliente que viaja a la IA lleva lo que escribió la persona, DESPUÉS del bloque del catálogo.
     *
     * @test
     */
    public function ca10_el_turno_lleva_la_nota_de_lo_que_dijo_el_comercio_despues_del_catalogo()
    {
        $chat = $this->chat_del_caso(21);

        $this->texto_de_la_ia = self::RESPUESTA_QUE_SIGUE;

        $this->correr_job($chat);

        $turno = $this->ultimo_turno_del_cliente();

        $posicion_del_catalogo = strpos($turno, self::ENCABEZADO_DEL_CATALOGO);

        $this->assertNotFalse($posicion_del_catalogo, 'El turno trae el bloque del catálogo.');

        $posicion_de_la_nota = strpos($turno, self::DICHO_POR_EL_EMPLEADO);

        $this->assertNotFalse($posicion_de_la_nota, 'El último turno del cliente tiene que traer lo que escribió la persona del negocio.');
        $this->assertGreaterThan($posicion_del_catalogo, $posicion_de_la_nota, 'La nota va después del catálogo (lo más cerca de la respuesta).');
    }

    /**
     * CA11 (guarda) — Con lo dicho por la persona, una respuesta que NO contradice (da el precio y pregunta la cantidad) se
     * guarda como siempre.
     *
     * @test
     */
    public function ca11_una_respuesta_que_sigue_lo_que_dijo_el_comercio_se_guarda()
    {
        $chat = $this->chat_del_caso(21);

        $antes = $this->cantidad_de_salientes($chat);

        $this->texto_de_la_ia = self::RESPUESTA_QUE_SIGUE;

        $this->correr_job($chat);

        $this->assertSame($antes + 1, $this->cantidad_de_salientes($chat), 'La respuesta se guarda.');

        $ultima = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->orderBy('id', 'DESC')->first();

        $this->assertStringContainsString('Sale $199,27 cada uno', (string) $ultima->body);
    }

    /**
     * CA11 (guarda) — Sin nada escrito por la persona, «sin stock… lo consulto con el equipo» se guarda como hoy y el turno no
     * lleva ninguna nota.
     *
     * @test
     */
    public function ca11_sin_lo_escrito_por_una_persona_la_respuesta_sin_stock_se_guarda_y_no_hay_nota()
    {
        $chat = $this->chat_del_caso(null);

        $antes = $this->cantidad_de_salientes($chat);

        $this->texto_de_la_ia = self::RESPUESTA_QUE_CONTRADICE;

        $this->correr_job($chat);

        $this->assertSame($antes + 1, $this->cantidad_de_salientes($chat), 'Sin lo dicho por el comercio, la respuesta se guarda como hoy.');
        $this->assertStringNotContainsString(self::DICHO_POR_EL_EMPLEADO, $this->ultimo_turno_del_cliente());
    }

    /**
     * CA11 (guarda) — Lo escrito por la persona hace 4 horas ya no cuenta (la ventana es de 3): ni nota ni silencio.
     *
     * @test
     */
    public function ca11_lo_escrito_hace_cuatro_horas_no_pone_nota_ni_calla_al_agente()
    {
        $chat = $this->chat_del_caso(4 * 60);

        $antes = $this->cantidad_de_salientes($chat);

        $this->texto_de_la_ia = self::RESPUESTA_QUE_CONTRADICE;

        $this->correr_job($chat);

        $this->assertSame($antes + 1, $this->cantidad_de_salientes($chat), 'Con lo dicho fuera de la ventana, la respuesta se guarda como hoy.');
        $this->assertStringNotContainsString(self::DICHO_POR_EL_EMPLEADO, $this->ultimo_turno_del_cliente());
    }
}
