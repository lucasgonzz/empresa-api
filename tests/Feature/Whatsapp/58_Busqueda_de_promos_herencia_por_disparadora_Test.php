<?php

namespace Tests\Feature\Whatsapp;

use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\PromocionVinoteca;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\ArticleEmbeddingService;
use App\Services\WhatsappBotAiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionClassConstant;
use ReflectionMethod;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión soporte-t190-m51, ronda 3: la herencia del modo mix/promo, más allá del bloque entrante inmediato anterior,
 * sólo vale si el ÚLTIMO mensaje del agente (el que está justo antes del pendiente) contiene una palabra DISPARADORA
 * entera (mix, mixes, combo, combos, promo, promos). Las palabras del nombre de una promo («Catena», «Zapata», «de»,
 * «vinos»…) NO alcanzan: son marcas que comparten los vinos sueltos y palabras vacías.
 *
 * Qué se mide: lo que RECIBE el modelo (el último turno `user`) con la opción PRENDIDA. Sin red.
 *
 * @group whatsapp
 */
class Busqueda_de_promos_herencia_por_disparadora_Test extends TestCase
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

    /** Línea de la promo elegida en el modo encendido: precio y unidad de venta, sin `Stock:`. */
    const LINEA_ERNESTO_ON = '- Promo: Mix Ernesto Catena | Precio: $45.000,00 | Se vende por mix completo: la cantidad se cuenta en mixes, no en botellas sueltas.';

    /**
     * Siembra las dos promos del caso con el stock de Ernesto a elección, y los dos vinos sueltos con mucho stock (el de
     * los vinos NO es el stock del mix: el test comprueba que no se infiere de ahí).
     *
     * @param int|null $stock_ernesto Stock de «Mix Ernesto Catena» (null = sin dato).
     * @return void
     */
    protected function sembrar_promos_y_vinos($stock_ernesto)
    {
        $this->promo('Mix Ernesto Catena', 45000, $stock_ernesto);
        $this->promo('Mix Catena Zapata', 52000, 4);
        $this->articulo('Catena Zapata Malbec', 0.90, ['final_price' => 38000, 'stock' => 50]);
        $this->articulo('Ernesto Catena Cabernet', 0.85, ['final_price' => 36000, 'stock' => 50]);
    }


    // ── Casos de la revisión ────────────────────────────────────────────────────────────────────

    /**
     * Caso T (Truvari): el cliente pidió un mix, lo descartó («un vino suelto») y el agente habló de vinos sueltos con
     * marcas que también están en el nombre de las promos. La consulta siguiente es normal: sin capa de promos, sin
     * bloque NONE y con los vinos sueltos en el catálogo.
     *
     * @group whatsapp
     * @test
     */
    public function caso_t_el_agente_habla_de_vinos_sueltos_con_marcas_de_las_promos_no_hereda()
    {
        $this->sembrar_promos_y_vinos(7);
        $this->encender();

        $turno = $this->turno_del_chat([
            ['in', '¿Tenés el mix Catena?'],
            ['out', 'Tengo el Mix Ernesto Catena y el Mix Catena Zapata. ¿Cuál querés?'],
            ['in', 'Ninguno, mejor un vino suelto'],
            ['out', 'Tenemos Catena Zapata Malbec y Ernesto Catena Cabernet sueltos, ¿te interesa alguno?'],
            ['in', '¿Cuál me recomendás para regalar?'],
        ]);

        $this->assertStringNotContainsString(self::HEADER, $turno, 'Sin capa de promos.');
        $this->assertStringNotContainsString(self::NONE, $turno);
        $this->assertStringNotContainsString('- Promo:', $turno);
        $this->assertStringNotContainsString('cuántos mixes', $turno);
        $this->assertStringContainsString('Catena Zapata Malbec', $turno, 'El catálogo habitual no se filtra.');
    }

    /**
     * Caso D: promos con nombres de palabras vacías («Mix de vinos», «Promo dos vinos»). Un saludo del agente con «de»
     * no es hablar de mixes: sin capa y sin bloque NONE.
     *
     * @group whatsapp
     * @test
     */
    public function caso_d_promos_con_palabras_vacias_un_saludo_no_hereda()
    {
        $this->promo('Mix de vinos', 30000, 5);
        $this->promo('Promo dos vinos', 40000, 3);
        // El vino no comparte palabras con el mensaje del cliente a propósito (así `changed_topic()` no interviene).
        $this->articulo('Malbec Gran Reserva', 0.95, ['final_price' => 30000, 'stock' => 20]);
        $this->encender();

        $turno = $this->turno_del_chat([
            ['in', '¿Tenés el mix de vinos?'],
            ['out', 'Tengo el Mix de vinos y la Promo dos vinos. ¿Cuál querés?'],
            ['in', 'Ninguno por ahora, gracias'],
            ['out', 'Dale, cualquier cosa avisame.'],
            ['in', 'Hola de nuevo'],
            ['out', '¡Hola de nuevo! ¿En qué te ayudo?'],
            ['in', '¿Me recomendás un tinto para regalar?'],
        ]);

        $this->assertStringNotContainsString(self::HEADER, $turno, 'Sin capa de promos.');
        $this->assertStringNotContainsString(self::NONE, $turno, 'Sin bloque «no hay coincidencia».');
        $this->assertStringNotContainsString('- Promo:', $turno);
        $this->assertStringContainsString('Malbec Gran Reserva', $turno, 'El catálogo habitual no se filtra.');
    }

    /**
     * Un último mensaje del agente con «mix» (disparadora entera) mantiene la herencia: «¿mix Catena?» → «el de Ernesto» →
     * «¿Cuántos mixes querés?» → «4».
     *
     * @group whatsapp
     * @test
     */
    public function el_ultimo_mensaje_del_agente_con_mix_mantiene_la_herencia()
    {
        $this->sembrar_promos_y_vinos(7);
        $this->encender();

        $turno = $this->turno_del_chat([
            ['in', '¿mix Catena?'],
            ['out', '¿Cuál querés?'],
            ['in', 'el de Ernesto'],
            ['out', 'Perfecto. ¿Cuántos mixes querés?'],
            ['in', '4'],
        ]);

        $this->assertStringContainsString(self::LINEA_ERNESTO_ON, $turno);
        $this->assertStringContainsString($this->regla_qty_ok(4), $turno);
    }

    /**
     * Un último mensaje del agente SIN disparadora, aunque nombre a la promo («Ernesto Catena»), NO mantiene la herencia
     * más allá del bloque inmediato: el «4» llega sin capa de promos.
     *
     * @group whatsapp
     * @test
     */
    public function el_ultimo_mensaje_del_agente_con_el_nombre_pero_sin_disparadora_no_hereda()
    {
        $this->sembrar_promos_y_vinos(7);
        $this->encender();

        $turno = $this->turno_del_chat([
            ['in', '¿mix Catena?'],
            ['out', '¿Cuál querés?'],
            ['in', 'el de Ernesto'],
            ['out', 'Perfecto, el Ernesto Catena. ¿Cuántos querés?'],
            ['in', '4'],
        ]);

        $this->assertStringNotContainsString(self::HEADER, $turno, 'Sin capa de promos.');
        $this->assertStringNotContainsString('- Promo:', $turno);
        $this->assertStringNotContainsString(self::NONE, $turno);
    }
}
