<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\WhatsappChatHelper;
use App\Http\Controllers\Helpers\WhatsappMultiItemSearchHelper;
use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\AiTokenUsage;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\ArticleEmbeddingService;
use App\Services\WhatsappAgentScheduler;
use App\Services\WhatsappBotAiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use ReflectionClassConstant;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Misión agente-whatsapp-busqueda-multiitem — cuando el cliente pide VARIOS productos en un mismo
 * mensaje, el agente de WhatsApp tiene que recibir artículos de TODOS ellos.
 *
 * 🔴 EL DEFECTO. `generar_respuesta` hacía UNA sola búsqueda híbrida con todo el texto y RAG_LIMIT = 8:
 * con siete productos nombrados entraban seis coincidencias léxicas (LEXICOS_MAX) más los distractores
 * del vectorial, y los últimos productos del pedido se perdían; con tres productos, las coincidencias de
 * otros ítems agotaban el cupo del que sólo encajaba por una palabra del nombre («tanza» en el carretel).
 * Pedido ítem por ítem funcionaba; todo junto, no.
 *
 * Qué se mide: lo que RECIBE el modelo (el último turno `user`: mensaje + catálogo), no lo que contesta.
 * Todo sin red: embeddings de la consulta [1,0,0] y proveedor de IA fingidos con `Http::fake`.
 * Vectores de artículo `[s, sqrt(1 - s²), 0]` → coseno = `s`.
 *
 * Catálogo FICTICIO (sin datos de clientes): cinco distractores con similitud alta (0.90 a 0.70) que el
 * vectorial trae siempre, y 18 productos con similitud 0.10, dos por palabra y sin palabras cruzadas.
 *
 * El helper `WhatsappMultiItemSearchHelper` todavía no existe cuando se escribe este archivo: los CA de
 * comportamiento (1, 2, 3, 5, 6, 7) fallan porque hoy se pierden artículos, y los que lo invocan
 * directamente (3, 11) fallan además por «Class not found». Los CA 4 y 8 son guardas de no regresión:
 * pasan hoy y tienen que seguir pasando.
 *
 * @group whatsapp
 */
class Busqueda_multiitem_del_agente_Test extends TestCase
{
    use DatabaseTransactions;

    /** Slug de la extensión que gatea el módulo. */
    const SLUG = 'agentes_ia';

    /** Encabezado de la sección de productos ya ofrecidos (texto exacto del helper de catálogo del turno). */
    const AGREED_HEADER = '[Nota interna del sistema, el cliente no la ve] Productos que ya se le ofrecieron al cliente en esta conversación, el más reciente primero. Si el cliente se refiere a ellos sin nombrarlos (por ejemplo «los dos», «ese», «1 de cada uno» o «anotame»), son estos: si de varios parecidos eligió uno, usá el que eligió y no otro.';

    /** Distractores del vectorial: nombre => similitud. Entran a cualquier búsqueda por significado. */
    const DISTRACTORES = [
        'SOPLADORA ELECTRICA 600W' => 0.90,
        'HIDROLAVADORA COMPACTA'   => 0.85,
        'AMOLADORA ANGULAR 115MM'  => 0.80,
        'TALADRO PERCUTOR 13MM'    => 0.75,
        'LIJADORA ORBITAL'         => 0.70,
    ];

    /** Productos del catálogo ficticio: dos por palabra de producto (nivel 0), sin palabras cruzadas. */
    const PRODUCTOS = [
        'MARTILLO CARPINTERO 500G', 'MARTILLO GALPONERO 750G',
        'PALA ANCHA MANGO LARGO', 'PALA PUNTA CORAZON',
        'BALDE PLASTICO 10L', 'BALDE ALBANIL REFORZADO',
        'GUANTE MOTEADO T9', 'GUANTE NITRILO T8',
        'ESCOBA INDUSTRIAL', 'ESCOBA DE PAJA',
        'RASTRILLO 14 DIENTES', 'RASTRILLO DE PLASTICO',
        'MANGUERA RIEGO 15M', 'MANGUERA REFORZADA 25M',
        'CARRETEL P/BORDEADORA C/TANZA', 'AMARGO SERRANO 750CC',
        'TORNILLO FIX 3 PULGADAS', 'TARUGO NYLON 8MM',
    ];

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /**
     * Cuerpos de los requests que viajaron al proveedor de IA, en orden.
     *
     * @var array<int,array>
     */
    protected $payloads_ia = [];

    /**
     * Prepara el dueño ficticio, su configuración de bot y la extensión del módulo.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => null,
            'services.openai.api_key'          => 'clave-openai-de-prueba',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba',
            'services.deepseek.model_agil'     => 'deepseek-flash-test',
            'services.deepseek.model_profundo' => 'deepseek-pro-test',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Ferreteria multiitem',
            'company_name' => 'Ferreteria multiitem',
            'email'        => 'multiitem-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-multiitem',
            'phone_number_id'          => '5491100000060',
            'webhook_secret'           => 'secreto-multiitem',
            'is_active'                => false,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
        ]);

        $this->dar_extension('agentes_ia');
    }

    // ── Utilidades ──────────────────────────────────────────────────────────────────────────────

    /**
     * Le da una extensión al comercio (la crea si la base de testing no la trae).
     *
     * @param string $slug Slug de la extensión.
     * @return void
     */
    protected function dar_extension($slug)
    {
        $extencion = ExtencionEmpresa::where('slug', $slug)->first();

        if (! $extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
        }

        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');
    }

    /**
     * Fake de OpenAI (embedding de la consulta [1,0,0]), de DeepSeek y de Anthropic (respuesta fija,
     * guardando cada payload de chat en `$payloads_ia`) y de Kapso. El '*' final evita salir a la red.
     *
     * @return void
     */
    protected function fingir_red()
    {
        $this->payloads_ia = [];

        $responder = function ($request) {
            $this->payloads_ia[] = $request->data();

            return Http::response([
                'model'   => 'modelo-de-prueba',
                'content' => [['type' => 'text', 'text' => 'Respuesta del agente.']],
                'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
            ], 200);
        };

        Http::fake([
            'api.openai.com/*'    => Http::response([
                'model' => 'text-embedding-3-small',
                'data'  => [['embedding' => [1.0, 0.0, 0.0]]],
                'usage' => ['prompt_tokens' => 7, 'total_tokens' => 7],
            ], 200),
            'api.deepseek.com/*'  => $responder,
            'api.anthropic.com/*' => $responder,
            'api.kapso.ai/*'      => Http::response(['messages' => [['id' => 'wamid.MULTIITEM']]], 200),
            '*'                   => Http::response([], 200),
        ]);
    }

    /**
     * Artículo del catálogo con su vector guardado por SQL crudo.
     *
     * @param string     $nombre
     * @param float|null $s     Similitud con la consulta [1,0,0]; null = sin embedding.
     * @param array      $extra Columnas extra (stock, final_price...).
     * @return Article
     */
    protected function articulo($nombre, $s, array $extra = [])
    {
        $article = Article::create(array_merge([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => 1000,
            'stock'       => 10,
            'slug'        => Str::slug($nombre) . '-' . uniqid(),
        ], $extra));

        if (! is_null($s)) {
            DB::table('articles')->where('id', $article->id)->update([
                'embedding' => json_encode([$s, sqrt(max(0.0, 1 - $s * $s)), 0.0]),
            ]);
        }

        return $article;
    }

    /**
     * Siembra el catálogo ficticio: cinco distractores con similitud alta y los 18 productos con 0.10.
     *
     * @return array<string,int> nombre => id
     */
    protected function sembrar_catalogo()
    {
        $ids = [];

        foreach (self::DISTRACTORES as $nombre => $similitud) {
            $ids[$nombre] = $this->articulo($nombre, $similitud)->id;
        }

        foreach (self::PRODUCTOS as $nombre) {
            $ids[$nombre] = $this->articulo($nombre, 0.10)->id;
        }

        return $ids;
    }

    /**
     * Simula un mensaje del cliente con el simulador del agente y devuelve el último turno `user` que
     * recibió la IA (mensaje + catálogo).
     *
     * @param string $mensaje Texto del cliente.
     * @return string
     */
    protected function turno_simulado($mensaje)
    {
        $this->fingir_red();

        (new WhatsappBotAiService())->simular_respuesta($this->comercio->id, $mensaje);

        return $this->ultimo_turno();
    }

    /**
     * Último turno `user` del último payload que salió hacia el proveedor de IA.
     *
     * @return string
     */
    protected function ultimo_turno()
    {
        $this->assertNotEmpty($this->payloads_ia, 'Tendría que haber salido un request al proveedor de IA.');

        $payload = $this->payloads_ia[count($this->payloads_ia) - 1];
        $turnos  = $payload['messages'];
        $ultimo  = $turnos[count($turnos) - 1];

        $this->assertSame('user', $ultimo['role']);
        $this->assertIsString($ultimo['content']);

        return $ultimo['content'];
    }

    /**
     * Líneas de artículo de un texto (las que traen `| Ref: art<ID>`), en orden de aparición.
     *
     * @param string $texto Turno o sección del catálogo.
     * @return array<int,array{id:int,name:string}>
     */
    protected function lineas_de_articulo($texto)
    {
        $lineas = [];

        foreach (explode("\n", $texto) as $linea) {
            if (preg_match('/^- (.*?) \|.*\| Ref: art(\d+)/u', $linea, $coincidencia)) {
                $lineas[] = ['id' => (int) $coincidencia[2], 'name' => $coincidencia[1]];
            }
        }

        return $lineas;
    }

    /**
     * Nombres de las líneas de artículo de un texto, en orden.
     *
     * @param string $texto
     * @return array<int,string>
     */
    protected function nombres_de($texto)
    {
        return array_column($this->lineas_de_articulo($texto), 'name');
    }

    /**
     * Sección de BÚSQUEDA del catálogo del turno: desde «Resultado de buscar la consulta» hasta la
     * próxima nota interna (acordados, agotados o arrastrados) o el final.
     *
     * @param string $texto Turno completo o payload aplanado.
     * @return string
     */
    protected function seccion_de_busqueda($texto)
    {
        $inicio = strrpos($texto, 'Resultado de buscar la consulta');
        if ($inicio === false) {
            return '';
        }

        $cuerpo = substr($texto, $inicio);
        // Salta el resto del encabezado (que empieza con «[Nota interna») y corta en la próxima nota.
        $siguiente = strpos($cuerpo, '[Nota interna');

        return $siguiente === false ? $cuerpo : substr($cuerpo, 0, $siguiente);
    }

    /**
     * Afirma que el turno trae al menos un artículo cuyo nombre incluye la palabra (palabra entera).
     *
     * @param string $palabra Palabra de producto en mayúsculas.
     * @param string $turno   Turno completo.
     * @return void
     */
    protected function assertTraeArticuloDe($palabra, $turno)
    {
        $encontrados = array_filter($this->nombres_de($turno), function ($nombre) use ($palabra) {
            return preg_match('/\b' . preg_quote($palabra, '/') . '\b/u', $nombre) === 1;
        });

        $this->assertNotEmpty($encontrados, 'El modelo no recibió ningún artículo de «' . $palabra . '». Recibió: ' . implode(' | ', $this->nombres_de($turno)));
    }

    /**
     * Cantidad de requests de embedding (`/embeddings` de OpenAI) hechos desde el último `Http::fake`.
     *
     * @return int
     */
    protected function embeddings_pedidos()
    {
        $cantidad = 0;
        foreach (Http::recorded() as $par) {
            $url = $par[0]->url();
            if (strpos($url, 'api.openai.com') !== false && strpos($url, '/embeddings') !== false) {
                $cantidad++;
            }
        }

        return $cantidad;
    }

    /**
     * Filas de consumo de embeddings de búsqueda del comercio.
     *
     * @return int
     */
    protected function filas_de_embeddings()
    {
        return AiTokenUsage::where('user_id', $this->comercio->id)->where('proceso', 'embeddings_busqueda')->count();
    }

    /**
     * Lee una constante privada del service (`CATALOG_HEADER`, `RAG_LIMIT`).
     *
     * @param string $nombre
     * @return mixed
     */
    protected function constante_del_service($nombre)
    {
        return (new ReflectionClassConstant(WhatsappBotAiService::class, $nombre))->getValue();
    }

    /**
     * El turno de HOY para un solo producto: mensaje + "\n\n" + el bloque de artículos de UNA búsqueda
     * híbrida con RAG_LIMIT (igual que `41_…::turno_de_hoy`, con `build_catalog_block` por reflexión).
     *
     * @param string $mensaje Texto del cliente.
     * @return string
     */
    protected function turno_de_hoy($mensaje)
    {
        $articulos = (new ArticleEmbeddingService())
            ->search_hybrid_articles($mensaje, (int) $this->comercio->id, $this->constante_del_service('RAG_LIMIT'))
            ->all();

        $metodo = new ReflectionMethod(WhatsappBotAiService::class, 'build_catalog_block');
        $metodo->setAccessible(true);
        $bloque = $metodo->invoke(new WhatsappBotAiService(), $articulos, $this->comercio->fresh(), [], []);

        return $mensaje . "\n\n" . $bloque;
    }

    // ── CA1 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * CA1 — Siete productos en un mensaje: el turno trae al menos un artículo de CADA uno. Hoy la
     * séptima palabra (manguera) queda fuera: LEXICOS_MAX = 6 y los distractores ocupan lo que sobra.
     *
     * @group whatsapp
     * @test
     */
    public function siete_productos_en_un_mensaje_llegan_todos()
    {
        $this->sembrar_catalogo();

        $turno = $this->turno_simulado('Necesito martillo, pala, balde, guante, escoba, rastrillo y manguera');

        foreach (['MARTILLO', 'PALA', 'BALDE', 'GUANTE', 'ESCOBA', 'RASTRILLO', 'MANGUERA'] as $palabra) {
            $this->assertTraeArticuloDe($palabra, $turno);
        }
    }

    // ── CA2 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * CA2 — Tres productos, uno de ellos sólo encaja por una palabra del nombre («tanza» en el carretel):
     * llegan el carretel, los dos martillos y las dos palas, y las tres primeras líneas son el mejor de
     * cada ítem en el orden en que el cliente los pidió (martillo, pala, carretel). Hoy las coincidencias
     * de martillo y pala (4) agotan el cupo del nivel 1 y el carretel desaparece.
     *
     * @group whatsapp
     * @test
     */
    public function el_item_de_nivel_uno_no_se_pierde_entre_tres()
    {
        $this->sembrar_catalogo();

        $turno   = $this->turno_simulado('tenés martillo, pala y tanza?');
        $nombres = $this->nombres_de($turno);

        $this->assertContains('CARRETEL P/BORDEADORA C/TANZA', $nombres, 'Se perdió el carretel (el ítem «tanza»). Recibió: ' . implode(' | ', $nombres));
        $this->assertContains('MARTILLO CARPINTERO 500G', $nombres);
        $this->assertContains('MARTILLO GALPONERO 750G', $nombres);
        $this->assertContains('PALA ANCHA MANGO LARGO', $nombres);
        $this->assertContains('PALA PUNTA CORAZON', $nombres);

        $this->assertStringStartsWith('MARTILLO', $nombres[0], 'La primera línea es la mejor del primer ítem.');
        $this->assertStringStartsWith('PALA', $nombres[1], 'La segunda línea es la mejor del segundo ítem.');
        $this->assertStringStartsWith('CARRETEL', $nombres[2], 'La tercera línea es la mejor del tercer ítem.');
    }

    // ── CA3 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * CA3 — Un pedido en renglones con viñetas y saludo: los tres productos llegan y el segmentador
     * devuelve exactamente tres piezas (el saludo y «te paso el pedido» se pegan al primer renglón).
     *
     * @group whatsapp
     * @test
     */
    public function renglones_y_vinetas_son_items()
    {
        $this->sembrar_catalogo();

        $mensaje = "Hola, te paso el pedido:\n- 2 martillos\n- 1 balde\n- tanza";
        $turno   = $this->turno_simulado($mensaje);

        $this->assertTraeArticuloDe('MARTILLO', $turno);
        $this->assertTraeArticuloDe('BALDE', $turno);
        $this->assertContains('CARRETEL P/BORDEADORA C/TANZA', $this->nombres_de($turno));

        $piezas = WhatsappMultiItemSearchHelper::item_segments($mensaje, (int) $this->comercio->id);
        $this->assertCount(3, $piezas, 'Tres productos, tres piezas: ' . json_encode($piezas, JSON_UNESCAPED_UNICODE));
    }

    // ── CA4 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * Mensajes de UN solo producto (saludos, renglones de continuación, medidas con «y», comas de
     * cantidad, aclaraciones sin producto). Ninguno se segmenta.
     *
     * @return array<string,array{0:string}>
     */
    public function mensajes_de_un_solo_producto()
    {
        return [
            'adjetivo de conversacion' => ['Busco un martillo económico'],
            'saludo con signos'        => ['hola, ¿tenés martillo?'],
            'medida en pulgadas'       => ['tornillo de 3 pulgadas'],
            'tres renglones'           => ["hola\ntenés tornillo\nde 3 pulgadas"],
            'aclaracion «llevar 2»'    => ["¿Tienen amargo serrano de 750?\nQuiero llevar 2"],
            'fraccion con y'           => ['caño de 1 y 1/2'],
            'carretel con tanza'       => ['carretel con tanza'],
            'cantidad tras la coma'    => ['tornillo de 3, 10 unidades'],
        ];
    }

    /**
     * CA4 — Con un solo producto el comportamiento es IDÉNTICO al de hoy: el turno es byte a byte el de
     * UNA búsqueda con RAG_LIMIT + `build_catalog_block`, y sale exactamente un embedding de búsqueda
     * (un request a `/embeddings` y una fila `embeddings_busqueda`). Guarda de no regresión: pasa hoy.
     *
     * @dataProvider mensajes_de_un_solo_producto
     * @group whatsapp
     * @test
     *
     * @param string $mensaje Texto del cliente.
     * @return void
     */
    public function un_solo_producto_es_identico_a_hoy($mensaje)
    {
        $this->sembrar_catalogo();

        $turno = $this->turno_simulado($mensaje);

        // Se cuenta ANTES de calcular el turno de referencia: ése también pide un embedding.
        $this->assertSame(1, $this->embeddings_pedidos(), 'Un solo producto, un solo embedding.');
        $this->assertSame(1, $this->filas_de_embeddings(), 'Una sola fila de consumo embeddings_busqueda.');

        $this->assertSame($this->turno_de_hoy($mensaje), $turno);
    }

    // ── CA5 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * CA5 — Costo acotado: siete productos hacen exactamente cinco búsquedas (MAX_ITEMS; del sexto en
     * adelante se juntan en la quinta) y tres productos hacen tres. Cada búsqueda es un embedding y una
     * fila `embeddings_busqueda`. Hoy los dos casos hacen UNA sola.
     *
     * @group whatsapp
     * @test
     */
    public function una_busqueda_por_item_con_tope_de_cinco()
    {
        $this->sembrar_catalogo();

        $this->turno_simulado('Necesito martillo, pala, balde, guante, escoba, rastrillo y manguera');
        $this->assertSame(5, $this->embeddings_pedidos(), 'Siete productos: tope de cinco búsquedas.');
        $this->assertSame(5, $this->filas_de_embeddings());

        $filas_antes = $this->filas_de_embeddings();
        $this->turno_simulado('tenés martillo, pala y tanza?');
        $this->assertSame(3, $this->embeddings_pedidos(), 'Tres productos: tres búsquedas.');
        $this->assertSame(3, $this->filas_de_embeddings() - $filas_antes);
    }

    // ── CA6 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * CA6 — Tope total: con siete productos la sección de búsqueda del catálogo aprovecha más de los 8
     * lugares de hoy (cada ítem tiene su cupo) pero nunca pasa de 12 líneas, y ningún artículo se repite.
     *
     * @group whatsapp
     * @test
     */
    public function la_union_no_pasa_de_doce_ni_repite()
    {
        $this->sembrar_catalogo();

        $turno  = $this->turno_simulado('Necesito martillo, pala, balde, guante, escoba, rastrillo y manguera');
        $lineas = $this->lineas_de_articulo($this->seccion_de_busqueda($turno));
        $ids    = array_column($lineas, 'id');

        $this->assertLessThanOrEqual(12, count($lineas), 'La unión no pasa de 12 artículos.');
        $this->assertGreaterThan($this->constante_del_service('RAG_LIMIT'), count($lineas), 'Con siete ítems el cupo supera al RAG_LIMIT de un solo producto.');
        $this->assertSame(count($ids), count(array_unique($ids)), 'Ningún artículo se repite en la búsqueda.');
    }

    // ── CA7 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * Agrega un entrante del cliente y deja vigente el token del debounce.
     *
     * @param WhatsappChat $chat
     * @param string       $mensaje
     * @return void
     */
    protected function entrante(WhatsappChat $chat, $mensaje)
    {
        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => 'in',
            'source'           => 'cliente',
            'body'             => $mensaje,
        ]);

        $chat->update(['last_inbound_at' => now()]);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);
    }

    /**
     * CA7 — Con ocho productos ya ofrecidos (acordados) y un pedido nuevo de tres productos, el catálogo
     * respeta los topes: la sección de acordados trae sus ocho, la búsqueda trae como mucho 8 (16 − 8)
     * con al menos un martillo, una pala y el carretel, ningún acordado se repite en la búsqueda, el
     * total no pasa de 16 líneas y los ids guardados en el saliente no se repiten ni pasan de 16.
     *
     * @group whatsapp
     * @test
     */
    public function con_acordados_el_catalogo_no_pasa_de_dieciseis()
    {
        Queue::fake();
        $this->sembrar_catalogo();
        $this->fingir_red();

        // Los ocho productos ya ofrecidos: los dos BALDE, las dos ESCOBA, los dos RASTRILLO y los dos GUANTE.
        $ofrecidos = [];
        foreach (['BALDE PLASTICO 10L', 'BALDE ALBANIL REFORZADO', 'ESCOBA INDUSTRIAL', 'ESCOBA DE PAJA', 'RASTRILLO 14 DIENTES', 'RASTRILLO DE PLASTICO', 'GUANTE MOTEADO T9', 'GUANTE NITRILO T8'] as $nombre) {
            $ofrecidos[] = Article::where('user_id', $this->comercio->id)->where('name', $nombre)->first();
        }

        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => 'test-' . uniqid(),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);
        $this->entrante($chat, 'Hola, necesito presupuesto');

        // Respuesta previa que nombra a los ocho (por nombre y por precio, como el catálogo del agente).
        $partes = [];
        $ids    = [];
        foreach ($ofrecidos as $articulo) {
            $partes[] = $articulo->name . ' a $' . number_format((float) $articulo->final_price, 2, ',', '.');
            $ids[]    = (int) $articulo->id;
        }
        WhatsappChatHelper::store_pending_ai_message($chat, 'Te cotizo: ' . implode(', ', $partes) . '.', ['ai_catalog_article_ids' => $ids]);
        $pendiente = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->orderByDesc('id')->first();
        WhatsappChatHelper::send_pending_ai_message($pendiente, WhatsappChat::find($chat->id), $this->config->fresh());

        $this->entrante($chat, 'martillo, pala y tanza');

        // El job elige el proveedor con la clave de Anthropic (igual que la suite 53).
        config(['services.anthropic.api_key' => 'clave-de-prueba']);
        $token = (int) WhatsappChat::find($chat->id)->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $this->assertNotEmpty($this->payloads_ia, 'Tendría que haber salido un request al proveedor de IA.');
        $payload = $this->aplanar($this->payloads_ia[count($this->payloads_ia) - 1]);

        // Sección de acordados: sus ocho, y sólo ésos.
        $inicio_acordados = strrpos($payload, self::AGREED_HEADER);
        $this->assertNotFalse($inicio_acordados, 'Falta la sección de productos ya ofrecidos.');
        $cuerpo_acordados = substr($payload, $inicio_acordados + strlen(self::AGREED_HEADER));
        $fin              = strpos($cuerpo_acordados, '[Nota interna');
        $cuerpo_acordados = $fin === false ? $cuerpo_acordados : substr($cuerpo_acordados, 0, $fin);
        $ids_acordados    = array_column($this->lineas_de_articulo($cuerpo_acordados), 'id');
        sort($ids_acordados);
        $ids_esperados = $ids;
        sort($ids_esperados);
        $this->assertSame($ids_esperados, $ids_acordados, 'La sección de acordados trae los ocho ofrecidos.');

        // Sección de búsqueda: ≤ 8 (16 − 8), con los tres productos pedidos y sin acordados repetidos.
        $busqueda        = $this->lineas_de_articulo($this->seccion_de_busqueda($payload));
        $nombres_busq    = array_column($busqueda, 'name');
        $this->assertLessThanOrEqual(8, count($busqueda), 'La búsqueda deja lugar a los acordados (16 − 8).');
        $this->assertNotEmpty(preg_grep('/^MARTILLO/', $nombres_busq), 'Falta un martillo en la búsqueda: ' . implode(' | ', $nombres_busq));
        $this->assertNotEmpty(preg_grep('/^PALA/', $nombres_busq), 'Falta una pala en la búsqueda: ' . implode(' | ', $nombres_busq));
        $this->assertContains('CARRETEL P/BORDEADORA C/TANZA', $nombres_busq, 'Falta el carretel en la búsqueda: ' . implode(' | ', $nombres_busq));
        $this->assertSame([], array_values(array_intersect(array_column($busqueda, 'id'), $ids)), 'Ningún acordado se repite en la búsqueda.');

        // Total de líneas de artículo del turno y ids guardados.
        $this->assertLessThanOrEqual(16, count($this->lineas_de_articulo($this->ultimo_turno())), 'El catálogo del turno no pasa de 16 líneas.');

        $guardados = array_map('intval', (array) WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->orderByDesc('id')->first()->ai_catalog_article_ids);
        $this->assertLessThanOrEqual(16, count($guardados));
        $this->assertSame(count($guardados), count(array_unique($guardados)), 'Los ids guardados no se repiten.');
    }

    /**
     * Aplana un payload de IA a texto plano (system + todos los strings de los mensajes).
     *
     * @param mixed $valor
     * @return string
     */
    protected function aplanar($valor)
    {
        if (is_array($valor)) {
            $partes = [];
            foreach ($valor as $hijo) {
                $partes[] = $this->aplanar($hijo);
            }

            return implode("\n", $partes);
        }

        return is_scalar($valor) ? (string) $valor : '';
    }

    // ── CA8 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * CA8 — El modo estricto de mix/combo filtra la UNIÓN igual que hoy filtraba la lista única: con
     * «quiero el mix, martillo y pala» (una línea con la palabra disparadora, sin palabras libres) llegan
     * los dos MIX y ningún martillo, pala ni distractor. Guarda de no regresión: pasa hoy.
     *
     * @group whatsapp
     * @test
     */
    public function el_modo_estricto_filtra_la_union()
    {
        $this->dar_extension('combos');
        $this->sembrar_catalogo();
        $this->articulo('MIX FRUTOS SECOS 500G', 0.95);
        $this->articulo('MIX SEMILLAS 250G', 0.95);

        $turno   = $this->turno_simulado('quiero el mix, martillo y pala');
        $nombres = $this->nombres_de($turno);

        $this->assertContains('MIX FRUTOS SECOS 500G', $nombres);
        $this->assertContains('MIX SEMILLAS 250G', $nombres);

        foreach ($nombres as $nombre) {
            $this->assertStringStartsWith('MIX', $nombre, 'En modo estricto sólo llegan mixes; llegó «' . $nombre . '».');
        }
    }

    // ── CA11 ────────────────────────────────────────────────────────────────────────────────────

    /**
     * CA11 — Un ítem que no existe en el catálogo («soldadora») no inventa ni rompe: el segmentador lo
     * pega al ítem anterior (dos piezas, no tres), el turno conserva el encabezado completo del catálogo
     * (que ordena «lo consultás y le confirmás») y trae los artículos de martillo y pala.
     *
     * @group whatsapp
     * @test
     */
    public function el_item_que_no_existe_se_pega_y_el_header_deriva()
    {
        $this->sembrar_catalogo();

        $turno = $this->turno_simulado('martillo, pala y soldadora');

        $this->assertStringContainsString($this->constante_del_service('CATALOG_HEADER'), $turno);
        // J6 (asistente-diario-20261209, ronda 2): el encabezado ya no manda prometer: manda buscar con la marca.
        $this->assertStringContainsString('[BUSCAR:<producto>]', $turno);
        $this->assertTraeArticuloDe('MARTILLO', $turno);
        $this->assertTraeArticuloDe('PALA', $turno);

        $piezas = WhatsappMultiItemSearchHelper::item_segments('martillo, pala y soldadora', (int) $this->comercio->id);
        $this->assertCount(2, $piezas, 'Dos piezas: «soldadora» no es un ítem del catálogo y se pegó a «pala». Piezas: ' . json_encode($piezas, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('soldadora', $piezas[1]);
    }
}
