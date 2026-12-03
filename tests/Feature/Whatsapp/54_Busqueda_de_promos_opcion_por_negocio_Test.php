<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\PromocionVinoteca;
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
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionClassConstant;
use ReflectionMethod;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión soporte-t190-m51 (ticket 190, Truvari) — CA1, CA2, CA10, CA11 y CA12: la búsqueda estricta de promos es una
 * OPCIÓN POR NEGOCIO (`whatsapp_bot_configs.ai_promos_search_enabled`, nace apagada).
 *
 * 🔴 QUÉ PROTEGE ESTE ARCHIVO. Apagada, el agente tiene que recibir EXACTAMENTE lo que recibe en develop de hoy (la capa
 * del 27/11, tests 41/42/43/47), comparado string a string contra un literal armado con los textos de hoy; prendida
 * sólo cambia lo que el plan dice, sólo para ese negocio, y llega por los tres consumidores del agente (simulador de la
 * prueba, simulador del chat y «sugerir respuesta»). La API de la opción no se pisa ni se acepta basura.
 *
 * Qué se mide: lo que RECIBE el modelo (el último turno `user` del payload), no lo que contesta. Todo sin red:
 * embeddings de consulta [1,0,0] y proveedor de IA fingidos con `Http::fake`.
 *
 * Casos «apagado = como hoy» (CA1, la rama apagada de CA11): PASAN antes de implementar (son la red del modo apagado).
 * Los casos con la opción prendida fallan hoy por la columna inexistente (`exigir_columna`).
 *
 * @group whatsapp
 */
class Busqueda_de_promos_opcion_por_negocio_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Columna nueva de la opción por negocio (plan §2, decisión 1 del Coordinador). */
    const COLUMNA = 'ai_promos_search_enabled';

    // ── Textos de HOY (modo apagado), LITERALES: no se leen de la clase para que un cambio de texto se vea acá. ──

    /** Encabezado del bloque de promos. */
    const HEADER = '[Nota interna del sistema, el cliente no la ve] El cliente nombró un mix, un combo o una promo. Estas son las promos y combos del negocio que coinciden con lo que pidió. Cada uno se vende como una unidad, con su propio precio y su propio stock: no son los productos sueltos del catálogo.';

    /** Regla cuando coincide más de uno (modo de hoy). */
    const RULE_SEVERAL = 'Hay más de uno que coincide: antes de confirmar precio o stock, preguntale cuál quiere, nombrándolos.';

    /** Regla cuando coincide uno solo (modo de hoy). */
    const RULE_ONE = 'Coincide uno solo: contestá con su precio y su stock.';

    /** Regla cuando el cliente no dijo cuál (modo de hoy). */
    const RULE_LIST = 'El cliente no dijo cuál: si pregunta qué hay, podés nombrarlos; antes de confirmar precio o stock, preguntale cuál quiere.';

    /** Regla para los que no traen stock (modo de hoy). */
    const RULE_NO_STOCK = 'Si uno de la lista no trae Stock, no confirmes que hay: decile que lo consultás y le confirmás.';

    /** Regla del modo estricto (modo de hoy). */
    const RULE_STRICT = 'Si no podés confirmar lo que pidió, decilo y no le ofrezcas otros productos en su lugar.';

    /** Nota cuando nada coincide (modo de hoy y modo encendido: el texto se conserva). */
    const NONE = '[Nota interna del sistema, el cliente no la ve] El cliente nombró un mix, un combo o una promo, y ninguna promo ni combo del negocio coincide con lo que pidió. No digas que no existe ni que no hay: decile que lo consultás y le confirmás. No le ofrezcas otro producto en su lugar.';

    // ── Textos NUEVOS del modo encendido (plan §2, ítem 5 del helper). ──

    /** Regla del modo encendido cuando hay más de una promo plausible. */
    const RULE_ON_SEVERAL = 'Hay más de una promo que coincide: antes de decir si hay o cuántas hay, preguntale cuál quiere, nombrándolas. No afirmes disponibilidad todavía.';

    /** Unidad de venta de la promo, al final de su línea. */
    const UNIT_RULE = 'Se vende por mix completo: la cantidad se cuenta en mixes, no en botellas sueltas.';

    /** Stock sin dato verificable. */
    const RULE_ON_STOCK_UNKNOWN = 'No hay un stock verificable de esta promo: no confirmes que hay; decile que el equipo lo verifica y le confirma.';

    /** Stock en cero. */
    const RULE_ON_STOCK_NONE = 'No hay mixes armados disponibles: no confirmes disponibilidad; decile que el equipo lo verifica y le confirma. No ofrezcas los vinos sueltos ni otro producto.';

    /** Hay stock y el cliente no dijo cantidad: se pregunta sin revelar el total. */
    const RULE_ON_ASK_QTY = 'Hay stock de esta promo. Preguntale cuántos mixes quiere, sin decirle cuántos hay.';

    /** Teléfono de un cliente final (sintético). */
    const PHONE = '5493416040554';

    /** @var User Negocio A (con vinoteca y Agentes de IA). */
    protected $comercio;

    /** @var User Negocio B, otro dueño con vinoteca (aislamiento). */
    protected $otro_comercio;

    /** @var User Empleado del negocio A (no es dueño). */
    protected $empleado;

    /** @var WhatsappBotConfig Configuración del bot del negocio A. */
    protected $config;

    /** @var WhatsappBotConfig Configuración del bot del negocio B. */
    protected $config_otro;

    /** @var array<int,array> Cuerpos de los requests que viajaron al proveedor de IA, en orden. */
    protected $payloads_ia = [];

    /** @var int Contador para dar nombres neutros e irrepetibles a los artículos componentes de las promos. */
    protected $contador_componentes = 0;

    /**
     * Prepara los dos negocios con vinoteca, el empleado y la configuración de IA de prueba.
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
            'name'         => 'Vinoteca A t190-m51',
            'company_name' => 'Vinoteca A t190-m51',
            'email'        => 'promos-m51-a-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->otro_comercio = User::create([
            'name'         => 'Vinoteca B t190-m51',
            'company_name' => 'Vinoteca B t190-m51',
            'email'        => 'promos-m51-b-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->empleado = User::create([
            'name'     => 'Empleado A t190-m51',
            'email'    => 'promos-m51-emp-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->comercio->id,
        ]);

        foreach ([$this->comercio, $this->otro_comercio] as $dueno) {
            $this->dar_extension($dueno, 'vinoteca');
            $this->otorgar_agentes_ia($dueno);
        }

        $this->config      = $this->crear_config($this->comercio);
        $this->config_otro = $this->crear_config($this->otro_comercio);
    }

    // ── Utilidades ──────────────────────────────────────────────────────────────────────────────

    /**
     * Le da al usuario una extensión (la crea si la base de testing no la trae).
     *
     * @param User   $usuario Dueño del negocio.
     * @param string $slug    Slug de la extensión (`vinoteca`).
     * @return void
     */
    protected function dar_extension(User $usuario, $slug)
    {
        $extencion = ExtencionEmpresa::where('slug', $slug)->first();

        if (! $extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
        }

        $usuario->extencions()->syncWithoutDetaching([$extencion->id]);
        $usuario->load('extencions');
    }

    /**
     * Crea la fila de configuración del bot de un negocio (sin tocar la opción nueva: nace con su default).
     *
     * @param User $dueno Dueño del negocio.
     * @return WhatsappBotConfig
     */
    protected function crear_config(User $dueno)
    {
        return WhatsappBotConfig::create([
            'user_id'                  => $dueno->id,
            'kapso_api_key'            => 'kapso-m51-' . uniqid(),
            'phone_number_id'          => '549110' . random_int(1000000, 9999999),
            'webhook_secret'           => 'secreto-m51-' . uniqid(),
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'chat_simulation_enabled'  => true,
        ]);
    }

    /**
     * Exige que la columna de la opción exista: sin ella los casos «encendido» no tienen sentido y fallan
     * con este mensaje claro (la migración es parte de la implementación).
     *
     * @return void
     */
    protected function exigir_columna()
    {
        $this->assertTrue(
            Schema::hasColumn('whatsapp_bot_configs', self::COLUMNA),
            'Falta la columna whatsapp_bot_configs.' . self::COLUMNA . ' (la migración del plan §2 todavía no existe).'
        );
    }

    /**
     * Prende o apaga la opción del negocio por SQL directo (no depende del modelo ni del endpoint).
     *
     * @param User $dueno Dueño del negocio.
     * @param bool $valor true = búsqueda estricta de promos encendida.
     * @return void
     */
    protected function fijar_opcion(User $dueno, $valor)
    {
        $this->exigir_columna();

        DB::table('whatsapp_bot_configs')->where('user_id', $dueno->id)->update([self::COLUMNA => $valor ? 1 : 0]);
    }

    /**
     * Enciende la opción del negocio A.
     *
     * @return void
     */
    protected function encender()
    {
        $this->fijar_opcion($this->comercio, true);
    }

    /**
     * Deja la opción del negocio A en false si la columna ya existe (si todavía no existe, «apagado» es
     * exactamente el estado de develop de hoy y no hay nada que fijar).
     *
     * @return void
     */
    protected function apagar_si_existe()
    {
        if (Schema::hasColumn('whatsapp_bot_configs', self::COLUMNA)) {
            $this->fijar_opcion($this->comercio, false);
        }
    }

    /**
     * Fake de OpenAI (embedding de consulta [1,0,0]) y de DeepSeek (respuesta fija), guardando cada payload de
     * chat que sale hacia el proveedor en `$payloads_ia`.
     *
     * @param string $texto Respuesta fija del modelo.
     * @return void
     */
    protected function fingir_deepseek_y_openai($texto = 'Respuesta del agente.')
    {
        $this->payloads_ia = [];

        Http::fake([
            'api.openai.com/*'   => Http::response([
                'model' => 'text-embedding-3-small',
                'data'  => [['embedding' => [1.0, 0.0, 0.0]]],
                'usage' => ['prompt_tokens' => 7, 'total_tokens' => 7],
            ], 200),
            'api.deepseek.com/*' => function ($request) use ($texto) {
                $this->payloads_ia[] = $request->data();

                return Http::response([
                    'model'   => 'deepseek-flash-test',
                    'content' => [['type' => 'text', 'text' => $texto]],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*'                  => Http::response([], 200),
        ]);
    }

    /**
     * Artículo del catálogo con su vector guardado por SQL crudo (coseno = `s`).
     *
     * @param string     $nombre
     * @param float|null $s      Similitud con la consulta; null = sin embedding.
     * @param array      $extra  Columnas extra (stock, final_price, status...).
     * @param User|null  $dueno  Dueño (por defecto el negocio A).
     * @return Article
     */
    protected function articulo($nombre, $s, array $extra = [], $dueno = null)
    {
        $article = Article::create(array_merge([
            'name'        => $nombre,
            'user_id'     => ($dueno ? $dueno : $this->comercio)->id,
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
     * Crea una promo de vinoteca con N artículos componentes activos vinculados (3 unidades de cada uno por mix).
     * Los componentes llevan nombres neutros («Varietal 1 interno») para no parecerse a ninguna consulta.
     *
     * @param string     $nombre
     * @param float|null $precio
     * @param int|null   $stock
     * @param User|null  $dueno      Dueño (por defecto el negocio A).
     * @param int        $componentes Cantidad de artículos vinculados (0 = promo sin artículos).
     * @param int        $online     Valor de `online` (0 = no publicada en la tienda).
     * @return PromocionVinoteca
     */
    protected function promo($nombre, $precio, $stock, $dueno = null, $componentes = 2, $online = 0)
    {
        $dueno = $dueno ? $dueno : $this->comercio;

        $promo = PromocionVinoteca::create([
            'name'        => $nombre,
            'slug'        => Str::slug($nombre) . '-' . uniqid(),
            'final_price' => $precio,
            'stock'       => $stock,
            'online'      => $online,
            'user_id'     => $dueno->id,
        ]);

        for ($indice = 0; $indice < $componentes; $indice++) {
            $this->contador_componentes++;
            $componente = $this->articulo('Varietal ' . $this->contador_componentes . ' interno', null, [], $dueno);
            $promo->articles()->attach($componente->id, ['amount' => 1, 'unidades_por_promo' => 3]);
        }

        return $promo;
    }

    /**
     * Datos comunes del plan §6: las dos promos del caso (Ernesto stock 7, Zapata stock 4) y los dos vinos
     * sueltos del negocio A, todos activos, con similitud alta con la consulta.
     *
     * @return void
     */
    protected function sembrar_negocio_base()
    {
        $this->promo('Mix Ernesto Catena', 45000, 7);
        $this->promo('Mix Catena Zapata', 52000, 4);

        $this->articulo('Catena Zapata Malbec', 0.90, ['final_price' => 38000, 'stock' => 50]);
        $this->articulo('Ernesto Catena Cabernet', 0.85, ['final_price' => 36000, 'stock' => 50]);
    }

    /**
     * Simula un mensaje del cliente con el simulador del agente (`simular_respuesta`, que lee la config real del
     * dueño) y devuelve el último turno `user` que recibió la IA.
     *
     * @param string    $mensaje Texto del cliente.
     * @param User|null $dueno   Dueño (por defecto el negocio A).
     * @return string
     */
    protected function turno_simulado($mensaje, $dueno = null)
    {
        $this->fingir_deepseek_y_openai();

        (new WhatsappBotAiService())->simular_respuesta(($dueno ? $dueno : $this->comercio)->id, $mensaje);

        return $this->ultimo_turno();
    }

    /**
     * Último turno `user` del último payload que salió hacia el proveedor de IA.
     *
     * @return string
     */
    protected function ultimo_turno()
    {
        $this->assertNotEmpty($this->payloads_ia, 'Tendría que haber salido un request a DeepSeek.');

        $payload = $this->payloads_ia[count($this->payloads_ia) - 1];
        $turnos  = $payload['messages'];
        $ultimo  = $turnos[count($turnos) - 1];

        $this->assertSame('user', $ultimo['role']);
        $this->assertIsString($ultimo['content']);

        return $ultimo['content'];
    }

    /**
     * Corre el agente sobre un chat persistido del negocio A con ese historial y devuelve el último turno `user`.
     *
     * @param array $mensajes Lista de [direction, texto], en orden cronológico.
     * @return string
     */
    protected function turno_del_chat(array $mensajes)
    {
        $this->fingir_deepseek_y_openai();

        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => self::PHONE . random_int(10, 99),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        foreach ($mensajes as $indice => $mensaje) {
            WhatsappChatMessage::create([
                'whatsapp_chat_id' => $chat->id,
                'direction'        => $mensaje[0],
                'source'           => $mensaje[0] === 'in' ? 'cliente' : 'ia',
                'body'             => $mensaje[1],
                'created_at'       => now()->subMinutes(20 - $indice),
            ]);
        }

        (new WhatsappBotAiService())->generate_response_with_photo($chat, $this->config->fresh());

        return $this->ultimo_turno();
    }

    /**
     * Líneas del turno que arrancan con `- Promo:`.
     *
     * @param string $turno
     * @return array<int,string>
     */
    protected function lineas_de_promo($turno)
    {
        return array_values(array_filter(explode("\n", $turno), function ($linea) {
            return strpos($linea, '- Promo:') === 0;
        }));
    }

    /**
     * El turno de HOY para un mensaje sin capa de promos: mensaje + "\n\n" + el bloque de artículos que el
     * service arma con la misma búsqueda híbrida (invoca `build_catalog_block` por reflexión).
     *
     * @param string $mensaje Texto del cliente.
     * @return string
     */
    protected function turno_de_hoy($mensaje)
    {
        $limite = (new ReflectionClassConstant(WhatsappBotAiService::class, 'RAG_LIMIT'))->getValue();

        $articulos = (new ArticleEmbeddingService())
            ->search_hybrid_articles($mensaje, (int) $this->comercio->id, $limite)
            ->all();

        $metodo = new ReflectionMethod(WhatsappBotAiService::class, 'build_catalog_block');
        $metodo->setAccessible(true);
        $bloque = $metodo->invoke(new WhatsappBotAiService(), $articulos, $this->comercio->fresh(), [], []);

        return $mensaje . "\n\n" . $bloque;
    }

    /**
     * true si el turno menciona el número como cantidad suelta (no como parte de un precio, código o id).
     *
     * @param string $turno
     * @param int    $numero
     * @return bool
     */
    protected function menciona_numero($turno, $numero)
    {
        return preg_match('/(?<![\d.,A-Za-z])' . $numero . '(?![\d.,])/', $turno) === 1;
    }

    /**
     * Regla del modo encendido cuando el cliente pidió Q y alcanza (sin decir cuántos hay en total).
     *
     * @param int $pedido Cantidad pedida.
     * @return string
     */
    protected function regla_qty_ok($pedido)
    {
        return 'Pidió ' . $pedido . ': alcanza. Confirmale los ' . $pedido . ' sin decirle cuántos hay en total.';
    }

    /**
     * Regla del modo encendido cuando el cliente pidió más de lo que hay (único caso donde sale el disponible).
     *
     * @param int $pedido     Cantidad pedida.
     * @param int $disponible Stock de la promo.
     * @return string
     */
    protected function regla_qty_over($pedido, $disponible)
    {
        return 'Pidió ' . $pedido . ' y hay ' . $disponible . ' disponibles: decile que hay ' . $disponible . ' y preguntale si los quiere.';
    }

    // ── CA1 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * Las cinco frases de CA1.
     *
     * @return array<string,array<int,string>>
     */
    public function frases_del_modo_apagado()
    {
        return [
            'mix catena'      => ['mix_catena'],
            'el de ernesto'   => ['el_de_ernesto'],
            'mix rutini'      => ['mix_rutini'],
            'que mixes tenes' => ['que_mixes'],
            'promo de catena' => ['promo_catena'],
        ];
    }

    /**
     * CA1 — Modo apagado = develop. Con la opción en false (o con la columna todavía inexistente), el último turno es
     * IDÉNTICO (assertSame) al literal armado con los textos y el formato de hoy: con `Stock:` en cada línea, la regla
     * de varios («Hay más de uno…»), la nota NONE, etc.
     *
     * @dataProvider frases_del_modo_apagado
     * @group whatsapp
     * @test
     */
    public function ca1_apagado_el_turno_es_identico_al_de_hoy($caso)
    {
        $this->sembrar_negocio_base();
        $this->apagar_si_existe();

        // Líneas de promo con el formato de hoy: ordenadas por nombre, con precio y stock.
        $linea_zapata  = '- Promo: Mix Catena Zapata | Precio: $52.000,00 | Stock: 4';
        $linea_ernesto = '- Promo: Mix Ernesto Catena | Precio: $45.000,00 | Stock: 7';

        switch ($caso) {
            case 'mix_catena':
                $turno    = $this->turno_simulado('¿Tenés el mix Catena?');
                $esperado = '¿Tenés el mix Catena?' . "\n\n" . self::HEADER . "\n" . $linea_zapata . "\n" . $linea_ernesto . "\n"
                    . self::RULE_SEVERAL . "\n" . self::RULE_NO_STOCK . "\n" . self::RULE_STRICT;
                break;

            case 'el_de_ernesto':
                $turno    = $this->turno_del_chat([
                    ['in', '¿Tenés el mix Catena?'],
                    ['out', 'Tengo el Mix Ernesto Catena y el Mix Catena Zapata. ¿Cuál querés?'],
                    ['in', 'El de Ernesto'],
                ]);
                $esperado = 'El de Ernesto' . "\n\n" . self::HEADER . "\n" . $linea_ernesto . "\n"
                    . self::RULE_ONE . "\n" . self::RULE_NO_STOCK . "\n" . self::RULE_STRICT;
                break;

            case 'mix_rutini':
                $turno    = $this->turno_simulado('¿Tenés el mix Rutini?');
                $esperado = '¿Tenés el mix Rutini?' . "\n\n" . self::NONE;
                break;

            case 'que_mixes':
                $turno    = $this->turno_simulado('¿Qué mixes tenés?');
                $esperado = '¿Qué mixes tenés?' . "\n\n" . self::HEADER . "\n" . $linea_zapata . "\n" . $linea_ernesto . "\n"
                    . self::RULE_LIST . "\n" . self::RULE_NO_STOCK . "\n" . self::RULE_STRICT;
                break;

            default:
                // «promo» es modo suave: el catálogo de artículos queda y el bloque de promos se suma al final.
                $turno    = $this->turno_simulado('Tenés promo de Catena?');
                $esperado = $this->turno_de_hoy('Tenés promo de Catena?') . "\n\n" . self::HEADER . "\n" . $linea_zapata . "\n" . $linea_ernesto . "\n"
                    . self::RULE_SEVERAL . "\n" . self::RULE_NO_STOCK;
                break;
        }

        $this->assertSame($esperado, $turno, 'Apagada, la opción tiene que dejar el turno idéntico al de develop (' . $caso . ').');
    }

    /**
     * CA1 — Una configuración nueva nace con la opción en false (default de la columna + cast booleano).
     *
     * @group whatsapp
     * @test
     */
    public function ca1_una_config_nueva_nace_apagada()
    {
        $this->exigir_columna();

        $nuevo_dueno = User::create([
            'name'     => 'Vinoteca C t190-m51',
            'email'    => 'promos-m51-c-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        $nueva = $this->crear_config($nuevo_dueno);

        $this->assertSame(false, $nueva->fresh()->ai_promos_search_enabled, 'La opción nace apagada y el modelo la castea a boolean.');
        $this->assertSame(false, $this->config->fresh()->ai_promos_search_enabled);
    }

    // ── CA2 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * CA2 — Consultas normales. Con la opción PRENDIDA, «¿Tenés Catena Zapata Malbec?» (sin mix/combo/promo) produce un
     * turno idéntico al del modo apagado y al de hoy: trae el vino en el catálogo y ningún bloque de nota de promos.
     *
     * @group whatsapp
     * @test
     */
    public function ca2_consulta_sin_mix_ni_combo_es_igual_con_la_opcion_prendida()
    {
        $this->sembrar_negocio_base();
        $mensaje = '¿Tenés Catena Zapata Malbec?';

        // Apagada (o sin columna): es el turno de hoy. Esta parte pasa antes de implementar.
        $this->apagar_si_existe();
        $turno_apagado = $this->turno_simulado($mensaje);
        $this->assertSame($this->turno_de_hoy($mensaje), $turno_apagado, 'Apagada: el turno de una consulta normal es el de hoy.');

        // Prendida: el mismo turno, palabra por palabra.
        $this->encender();
        $turno_prendido = $this->turno_simulado($mensaje);

        $this->assertSame($turno_apagado, $turno_prendido, 'Prendida, una consulta de artículos no cambia.');
        $this->assertStringContainsString('Catena Zapata Malbec', $turno_prendido);
        $this->assertStringNotContainsString('- Promo:', $turno_prendido);
        $this->assertStringNotContainsString(self::HEADER, $turno_prendido);
        $this->assertStringNotContainsString(self::NONE, $turno_prendido);
    }

    // ── CA10 ────────────────────────────────────────────────────────────────────────────────────

    /**
     * CA10 — Aislamiento entre negocios. A prendido, B apagado con su propia promo «Mix Catena Rutini»: el turno de A no
     * trae la promo de B; el de B no trae las de A y tiene el formato de hoy (con `Stock:`) aunque A esté prendido. Además
     * una promo de A con un artículo vinculado de B deja de ser elegible para A.
     *
     * @group whatsapp
     * @test
     */
    public function ca10_otro_negocio_no_ve_las_promos_ni_cambia_su_formato()
    {
        $this->sembrar_negocio_base();

        // Negocio B: su propia promo y su opción apagada (default).
        $this->promo('Mix Catena Rutini', 41000, 2, $this->otro_comercio);
        $this->articulo('Rutini Cabernet 750', 0.80, [], $this->otro_comercio);

        // Promo de A que arrastra un artículo de B: no es elegible para A.
        $cruzada = $this->promo('Mix Catena Cruzado', 39000, 5, $this->comercio, 1);
        $ajeno   = $this->articulo('Varietal ajeno interno', null, [], $this->otro_comercio);
        $cruzada->articles()->attach($ajeno->id, ['amount' => 1, 'unidades_por_promo' => 3]);

        $this->encender();
        $this->assertSame(false, (bool) DB::table('whatsapp_bot_configs')->where('user_id', $this->otro_comercio->id)->value(self::COLUMNA), 'B sigue apagado.');

        // Turno de A (prendido).
        $turno_a = $this->turno_simulado('¿Tenés el mix Catena?');
        $this->assertStringContainsString(self::RULE_ON_SEVERAL, $turno_a);
        $this->assertStringContainsString('- Promo: Mix Ernesto Catena | Precio: $45.000,00', $turno_a);
        $this->assertStringContainsString('- Promo: Mix Catena Zapata | Precio: $52.000,00', $turno_a);
        $this->assertStringNotContainsString('Mix Catena Rutini', $turno_a, 'La promo de otro negocio no aparece.');
        $this->assertStringNotContainsString('Mix Catena Cruzado', $turno_a, 'Una promo con un artículo de otro dueño no es elegible.');
        $this->assertStringNotContainsString('Stock:', $turno_a);

        // Turno de B (apagado): formato de hoy, sin nada de A.
        $turno_b = $this->turno_simulado('¿Tenés el mix Catena?', $this->otro_comercio);
        $this->assertStringContainsString('- Promo: Mix Catena Rutini | Precio: $41.000,00 | Stock: 2', $turno_b);
        $this->assertStringContainsString(self::RULE_ONE, $turno_b);
        $this->assertStringNotContainsString(self::UNIT_RULE, $turno_b, 'B no recibe el modo prendido de A.');
        $this->assertStringNotContainsString('Mix Ernesto Catena', $turno_b);
        $this->assertStringNotContainsString('Mix Catena Zapata', $turno_b);
        $this->assertStringNotContainsString('Mix Catena Cruzado', $turno_b);
    }

    // ── CA11 ────────────────────────────────────────────────────────────────────────────────────

    /**
     * Pasa «¿Tenés el mix Catena?» por los tres consumidores del agente del negocio A y devuelve el último turno de cada
     * uno: el simulador de la prueba (`simular_respuesta`), el simulador del chat (`POST whatsapp-bot/simulate-inbound`
     * y el job que genera la respuesta) y «sugerir respuesta» (`POST whatsapp-chats/{id}/suggest`).
     *
     * @return array<string,string>
     */
    protected function turnos_de_los_tres_consumidores()
    {
        $turnos = [];

        // 1. Simulador de la prueba.
        $turnos['simulador_de_la_prueba'] = $this->turno_simulado('¿Tenés el mix Catena?');

        // 2. Simulador del chat: entra un mensaje simulado, queda el job con demora y se corre a mano.
        $this->fingir_deepseek_y_openai();
        Queue::fake();
        $this->config->ai_reply_delay_seconds = 30;
        $this->config->save();
        $this->actingAs($this->comercio, 'web');

        $respuesta = $this->postJson('api/whatsapp-bot/simulate-inbound', [
            'phone' => '34160' . random_int(10000, 99999),
            'body'  => '¿Tenés el mix Catena?',
        ])->assertStatus(201);

        $chat_simulado = WhatsappChat::find($respuesta->json('model.id'));
        (new GenerateWhatsappAiReplyJob((int) $chat_simulado->id, (int) $chat_simulado->ai_schedule_token))->handle(app(WhatsappAgentScheduler::class));
        $turnos['simulador_del_chat'] = $this->ultimo_turno();

        // 3. Sugerir respuesta sobre un chat con un entrante sin contestar.
        $this->fingir_deepseek_y_openai();
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);
        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => 'in',
            'source'           => 'cliente',
            'body'             => '¿Tenés el mix Catena?',
        ]);
        $this->postJson('api/whatsapp-chats/' . $chat->id . '/suggest')->assertStatus(200);
        $turnos['sugerir_respuesta'] = $this->ultimo_turno();

        return $turnos;
    }

    /**
     * CA11 — Simuladores y otros consumidores. Apagada: los tres reciben el bloque de hoy (con `Stock:`). Prendida: los
     * tres reciben el bloque del modo encendido de CA3 (sin stock, con la regla de preguntar cuál).
     *
     * @group whatsapp
     * @test
     */
    public function ca11_simulador_de_prueba_simulador_del_chat_y_sugerir_reciben_el_bloque()
    {
        $this->sembrar_negocio_base();

        // Apagada: develop de hoy (esta mitad pasa antes de implementar).
        $this->apagar_si_existe();
        foreach ($this->turnos_de_los_tres_consumidores() as $consumidor => $turno) {
            $this->assertStringContainsString('- Promo: Mix Catena Zapata | Precio: $52.000,00 | Stock: 4', $turno, 'Apagada, ' . $consumidor . ' recibe el bloque de hoy.');
            $this->assertStringContainsString(self::RULE_SEVERAL, $turno, $consumidor);
            $this->assertStringNotContainsString(self::RULE_ON_SEVERAL, $turno, $consumidor);
        }

        // Prendida: el bloque nuevo en los tres.
        $this->encender();
        foreach ($this->turnos_de_los_tres_consumidores() as $consumidor => $turno) {
            $this->assertStringContainsString(self::RULE_ON_SEVERAL, $turno, 'Prendida, ' . $consumidor . ' recibe el bloque del modo encendido.');
            $this->assertStringNotContainsString('Stock:', $turno, $consumidor);
            $this->assertStringNotContainsString(self::RULE_SEVERAL, $turno, $consumidor);
            $this->assertStringNotContainsString('Catena Zapata Malbec', $turno, $consumidor . ': ningún vino suelto.');
            $this->assertStringNotContainsString('Ernesto Catena Cabernet', $turno, $consumidor . ': ningún vino suelto.');
        }
    }

    // ── CA12 ────────────────────────────────────────────────────────────────────────────────────

    /**
     * CA12 — API de la opción. `PUT`/`POST whatsapp-bot/config` con `ai_promos_search_enabled: true` la guarda; un guardado
     * sin el campo no la pisa; un valor no booleano es 422 con el error en el campo y no cambia nada; `false` la apaga;
     * `GET` la devuelve como booleano; un empleado (no dueño) recibe 403.
     *
     * @group whatsapp
     * @test
     */
    public function ca12_la_api_guarda_no_pisa_rechaza_y_devuelve_la_opcion()
    {
        $this->exigir_columna();
        $ruta = 'api/whatsapp-bot/config';
        $this->actingAs($this->comercio, 'web');

        // Guardar la opción.
        $this->putJson($ruta, [self::COLUMNA => true])->assertStatus(200);
        $this->assertTrue((bool) $this->config->fresh()->{self::COLUMNA}, 'Con true la opción queda prendida.');

        // Un guardado sin el campo (otra pantalla) no la pisa.
        $this->putJson($ruta, ['agent_personality' => 'Sos el vendedor de la vinoteca.'])->assertStatus(200);
        $this->assertTrue((bool) $this->config->fresh()->{self::COLUMNA}, 'Guardar la personalidad no apaga la opción.');
        $this->assertSame('Sos el vendedor de la vinoteca.', $this->config->fresh()->agent_personality);

        // GET la devuelve como booleano.
        $leida = $this->getJson($ruta)->assertStatus(200);
        $this->assertSame(true, $leida->json('model.' . self::COLUMNA), 'GET devuelve un booleano true, no 1 ni "1".');

        // Un valor que no es booleano es 422 y no cambia nada.
        $this->putJson($ruta, [self::COLUMNA => 'quizás'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(self::COLUMNA);
        $this->assertTrue((bool) $this->config->fresh()->{self::COLUMNA}, 'Un valor inválido no pisa lo guardado.');

        // Con false se apaga (también por POST, que es la misma acción).
        $this->postJson($ruta, [self::COLUMNA => false])->assertStatus(200);
        $this->assertFalse((bool) $this->config->fresh()->{self::COLUMNA}, 'Con false la opción queda apagada.');
        $this->assertSame(false, $this->getJson($ruta)->json('model.' . self::COLUMNA));
    }

    /**
     * CA12 — Un empleado (no dueño) recibe 403 al intentar prender la opción y la columna no cambia. Va en su propio test
     * con UNA sola request: el guard `sanctum` conserva el primer usuario resuelto dentro de un mismo test, así que un
     * `actingAs` posterior al de otro usuario no cambiaría de identidad.
     *
     * @group whatsapp
     * @test
     */
    public function ca12_un_empleado_no_puede_cambiar_la_opcion()
    {
        $this->exigir_columna();

        // Un empleado no es dueño: 403 y no cambia.
        $this->actingAs($this->empleado, 'web');
        $this->putJson('api/whatsapp-bot/config', [self::COLUMNA => true])->assertStatus(403);
        $this->assertFalse((bool) $this->config->fresh()->{self::COLUMNA}, 'El empleado no puede prender la opción.');
    }
}
