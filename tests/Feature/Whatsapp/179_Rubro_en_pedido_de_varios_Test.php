<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\Article;
use App\Models\Category;
use App\Models\ExtencionEmpresa;
use App\Models\UnidadMedida;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappAgentScheduler;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261217 (tanda B), unidad B6 / W14 — el rubro en un pedido de varios productos.
 *
 * 🔴 EL CASO REAL. Un cliente pidió una lista («cable 2.5, toma exterior, enchufe macho, cinta aisladora») para una instalación eléctrica y el agente le ofreció
 * un enchufe de ROSCA de plomería: `search_articles()` busca cada ítem por separado y la línea del catálogo no trae el rubro, así que el modelo no tenía con
 * qué ver que ese «enchufe macho» era de otro trabajo.
 *
 * Contrato (PLAN §2 B6 y §6 CA19). Sólo cuando la búsqueda detectó 2 o más ítems, cada línea del catálogo que tiene categoría termina con « | Rubro:
 * <categoría>» (una consulta acotada al dueño; sin categoría, sin sufijo) y el turno lleva una nota: los productos de un mismo pedido suelen ser del mismo
 * trabajo, y si para uno sólo hay artículos de otro rubro no hay que ofrecerlos como si fueran lo que pidió: hay que preguntar si es eso o buscarlo con
 * `[BUSCAR:…]`. Con UN solo producto las líneas y el turno son los de hoy (ya verde: no regresión). Es dato del servidor más indicación; no se filtra por código
 * (callaría un pedido mixto legítimo). Sin red. PHP 7.4.
 *
 * @group whatsapp
 */
class Test179_Rubro_en_pedido_de_varios_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var string Lo que contesta el modelo. */
    protected $texto_de_la_ia = 'Listo.';

    /** @var array Los cuerpos que salieron hacia el modelo, en orden. */
    protected $payloads = [];

    /**
     * Dueño con la extensión de agentes, config con el filtro de cotizaciones apagado y la IA falsa (nada sale a la red).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp 179',
            'company_name' => 'Ferretería 179',
            'email'        => 'whatsapp-179-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-179',
            'phone_number_id'          => '5491100000179',
            'webhook_secret'           => 'secreto-179',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'   => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => function ($request) {
                $this->payloads[] = $request->data();

                return Http::response([
                    'model'   => 'deepseek-de-prueba',
                    'content' => [['type' => 'text', 'text' => $this->texto_de_la_ia]],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    /**
     * Crea un artículo activo con stock del comercio del test.
     *
     * @param  string  $nombre
     * @param  float   $precio
     * @param  array   $extra  Columnas que pisan las de por defecto.
     * @return \App\Models\Article
     */
    protected function articulo($nombre, $precio, array $extra = [])
    {
        return Article::create(array_merge([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => $precio,
            'stock'       => 500,
            'slug'        => Str::slug($nombre) . '-' . uniqid(),
        ], $extra));
    }

    /**
     * Le da al comercio una extensión (la crea si la base no la tiene).
     *
     * @param  string  $slug
     * @return void
     */
    protected function dar_extension($slug)
    {
        $extencion = ExtencionEmpresa::where('slug', $slug)->first() ?: ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);

        $this->comercio->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->comercio->load('extencions');
    }

    /**
     * Chat nuevo del comercio.
     *
     * @return \App\Models\WhatsappChat
     */
    protected function chat()
    {
        return WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);
    }

    /**
     * Agrega un mensaje al chat y bumpea el token de debounce.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @param  string  $direccion  'in' | 'out'
     * @param  string  $texto
     * @param  array   $extra  Columnas extra del mensaje (ai_catalog_article_ids, media_type...).
     * @return void
     */
    protected function mensaje(WhatsappChat $chat, $direccion, $texto, array $extra = [])
    {
        WhatsappChatMessage::create(array_merge([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => $direccion,
            'source'           => $direccion === 'in' ? 'cliente' : 'ia',
            'body'             => $texto,
        ], $extra));

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);
    }

    /**
     * Corre el job y devuelve la respuesta guardada (la saliente más nueva). Los pedidos al modelo quedan en `$this->payloads`.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return \App\Models\WhatsappChatMessage
     */
    protected function correr_job(WhatsappChat $chat)
    {
        $this->payloads = [];

        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $mensaje = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)
            ->where('direction', 'out')
            ->orderBy('id', 'DESC')
            ->first();

        $this->assertNotNull($mensaje, 'El job tenía que dejar una respuesta.');

        return $mensaje;
    }

    /**
     * El último turno `user` del primer pedido que salió al modelo: el mensaje del cliente, el catálogo y las notas internas del turno.
     *
     * @return string
     */
    protected function ultimo_turno()
    {
        $this->assertNotEmpty($this->payloads, 'Tendría que haber salido un pedido al modelo.');

        $turnos = $this->payloads[0]['messages'];
        $ultimo = $turnos[count($turnos) - 1];

        $this->assertSame('user', $ultimo['role']);

        return is_string($ultimo['content']) ? $ultimo['content'] : json_encode($ultimo['content'], JSON_UNESCAPED_UNICODE);
    }

    /**
     * La línea del catálogo de un artículo en un turno (la que empieza con «- NOMBRE |»), o null si no está.
     *
     * @param  string  $turno
     * @param  \App\Models\Article  $articulo
     * @return string|null
     */
    protected function linea_de($turno, Article $articulo)
    {
        foreach (explode("\n", $turno) as $linea) {

            if (strpos($linea, '- ' . $articulo->name . ' |') === 0) {

                return $linea;
            }
        }

        return null;
    }

    /** Fragmento de la nota del turno (PLAN §2 B6: «los productos de un mismo pedido suelen ser del mismo trabajo»). */
    const FRAGMENTO_DE_LA_NOTA = 'del mismo trabajo';

    /** @var array<string,\App\Models\Article> */
    protected $articulos = [];

    /**
     * El catálogo del caso: tres artículos de electricidad, el enchufe de rosca de plomería (el único «enchufe macho» que hay) y una cinta sin categoría.
     *
     * @return void
     */
    protected function catalogo()
    {
        $electricidad = Category::create(['name' => 'Electricidad', 'user_id' => $this->comercio->id]);
        $plomeria     = Category::create(['name' => 'Plomería', 'user_id' => $this->comercio->id]);

        $this->articulos = [
            'cable'   => $this->articulo('CABLE UNIPOLAR 2.5MM ROLLO', 9500, ['category_id' => $electricidad->id]),
            'toma'    => $this->articulo('TOMA EXTERIOR 10A', 3200, ['category_id' => $electricidad->id]),
            'enchufe' => $this->articulo('ENCHUFE MACHO ROSCA 1/2 BRONCE', 2100, ['category_id' => $plomeria->id]),
            'cinta'   => $this->articulo('CINTA AISLADORA NEGRA 20 MTS', 1800),
        ];
    }

    /**
     * Corre el job con el mensaje del cliente y devuelve el último turno que vio el modelo.
     *
     * @param  string  $mensaje
     * @return string
     */
    protected function turno_de($mensaje)
    {
        $chat = $this->chat();
        $this->mensaje($chat, 'in', $mensaje);

        $this->correr_job($chat);

        return $this->ultimo_turno();
    }

    /**
     * 🔴 CA19 — «cable 2.5 / toma exterior / enchufe macho / cinta aisladora»: cada línea del catálogo con categoría termina en «Rubro: …» (Plomería en el
     * enchufe de rosca), la que no tiene categoría queda como siempre, y la nota del turno viaja.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca19_un_pedido_de_varios_productos_dice_el_rubro_de_cada_linea()
    {
        $this->catalogo();

        $turno = $this->turno_de("cable 2.5\ntoma exterior\nenchufe macho\ncinta aisladora");

        $esperado = ['cable' => 'Electricidad', 'toma' => 'Electricidad', 'enchufe' => 'Plomería'];

        foreach ($esperado as $clave => $rubro) {

            $linea = $this->linea_de($turno, $this->articulos[$clave]);

            $this->assertNotNull($linea, '«' . $this->articulos[$clave]->name . '» tiene que llegar al catálogo del turno.');
            $this->assertStringEndsWith(' | Rubro: ' . $rubro, $linea, 'La línea termina con su rubro.');
        }

        $sin_categoria = $this->linea_de($turno, $this->articulos['cinta']);

        $this->assertNotNull($sin_categoria);
        $this->assertStringNotContainsString('Rubro:', $sin_categoria, 'Sin categoría, sin sufijo.');
        $this->assertStringEndsWith('| Ref: art' . $this->articulos['cinta']->id, $sin_categoria);

        $this->assertStringContainsString(self::FRAGMENTO_DE_LA_NOTA, $turno, 'Viaja la nota: preguntar o buscar con [BUSCAR:…] si sólo hay otro rubro.');
        $this->assertStringContainsString('[BUSCAR:', $turno, 'La nota nombra la marca para buscar de nuevo.');
    }

    /**
     * CA19 (no regresión, ya verde) — Con UN solo producto las líneas y el turno son los de hoy: sin «Rubro:» y sin la nota.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca19_con_un_solo_producto_no_cambia_nada()
    {
        $this->catalogo();

        $turno = $this->turno_de('enchufe macho');

        $linea = $this->linea_de($turno, $this->articulos['enchufe']);

        $this->assertNotNull($linea, 'El enchufe tiene que llegar al catálogo del turno.');
        $this->assertStringEndsWith('| Ref: art' . $this->articulos['enchufe']->id, $linea, 'Una sola búsqueda: la línea queda como hoy.');
        $this->assertStringNotContainsString('Rubro:', $turno);
        $this->assertStringNotContainsString(self::FRAGMENTO_DE_LA_NOTA, $turno);
    }
}
