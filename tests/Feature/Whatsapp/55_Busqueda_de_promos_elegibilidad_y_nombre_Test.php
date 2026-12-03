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
 * Misión soporte-t190-m51 (ticket 190, Truvari) — CA3, CA4, CA5 y CA6: con la búsqueda estricta de promos PRENDIDA, el
 * agente usa sólo promos vigentes y elegibles, va directo a la del nombre exacto y, con varias plausibles, pregunta
 * cuál SIN afirmar disponibilidad (las líneas no traen `Stock:`) y sin ofrecer vinos sueltos.
 *
 * Elegibilidad (plan §2): promo no borrada, del dueño, con al menos un artículo vinculado, y TODOS sus artículos del
 * mismo dueño, no borrados y `status = 'active'`. `online` no filtra; el stock tampoco.
 *
 * Qué se mide: lo que RECIBE el modelo (el último turno `user`). Sin red (`Http::fake`). Los casos con la opción
 * prendida fallan hoy por la columna inexistente (`exigir_columna`); `ca6_apagado_no_filtra_elegibilidad` es la
 * contracara «como hoy» y pasa antes de implementar.
 *
 * @group whatsapp
 */
class Busqueda_de_promos_elegibilidad_y_nombre_Test extends TestCase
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

    // ── CA3 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * CA3 — Varios candidatos «Mix Catena». Prendida, «¿Tenés el mix Catena?» nombra las dos promos con precio, NO trae
     * `Stock:` ni los números 7 y 4, trae la regla de preguntar cuál sin afirmar disponibilidad, y no aparece ningún vino
     * suelto.
     *
     * @group whatsapp
     * @test
     */
    public function ca3_mix_catena_pregunta_cual_sin_stock_ni_vinos()
    {
        $this->sembrar_negocio_base();
        $this->encender();

        $turno = $this->turno_simulado('¿Tenés el mix Catena?');

        $this->assertStringContainsString(self::HEADER, $turno);
        $this->assertCount(2, $this->lineas_de_promo($turno), 'Las dos promos plausibles, y nada más.');
        $this->assertStringContainsString('- Promo: Mix Catena Zapata | Precio: $52.000,00', $turno);
        $this->assertStringContainsString('- Promo: Mix Ernesto Catena | Precio: $45.000,00', $turno);

        $this->assertStringContainsString(self::RULE_ON_SEVERAL, $turno);
        $this->assertStringNotContainsString(self::RULE_SEVERAL, $turno, 'La regla de hoy («antes de confirmar precio o stock») no vale en el modo encendido.');

        $this->assertStringNotContainsString('Stock:', $turno, 'Con varias coincidencias no se afirma disponibilidad.');
        $this->assertFalse($this->menciona_numero($turno, 7), 'El stock de Ernesto (7) no viaja.');
        $this->assertFalse($this->menciona_numero($turno, 4), 'El stock de Zapata (4) no viaja.');

        $this->assertStringNotContainsString('Catena Zapata Malbec', $turno, 'Ningún vino suelto.');
        $this->assertStringNotContainsString('Ernesto Catena Cabernet', $turno, 'Ningún vino suelto.');
    }

    // ── CA4 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * Los tres casos de CA4: [consulta, promos que existen [nombre, precio, stock], nombres que tienen que quedar].
     *
     * @return array<string,array>
     */
    public function casos_de_nombre_exacto()
    {
        return [
            'mix catena con Mix Catena y Mix Catena Zapata' => [
                '¿tenés el mix catena?',
                [['Mix Catena', 30000, 5], ['Mix Catena Zapata', 52000, 4]],
                ['Mix Catena'],
            ],
            'mix catena zapata con las mismas dos' => [
                '¿tenés el mix catena zapata?',
                [['Mix Catena', 30000, 5], ['Mix Catena Zapata', 52000, 4]],
                ['Mix Catena Zapata'],
            ],
            'caso Truvari: Mix Ernesto Catena' => [
                '¿Tenés el mix Ernesto Catena?',
                [['Mix Ernesto Catena', 45000, 7], ['Mix Catena Zapata', 52000, 4]],
                ['Mix Ernesto Catena'],
            ],
        ];
    }

    /**
     * CA4 — Nombre exacto. Prendida, si el nombre completo de una promo está en la consulta, va directo a esa (la de más
     * palabras si hay varias completas) y no pregunta cuál.
     *
     * @dataProvider casos_de_nombre_exacto
     * @group whatsapp
     * @test
     */
    public function ca4_el_nombre_exacto_gana($consulta, array $promos, array $esperadas)
    {
        foreach ($promos as $datos) {
            $this->promo($datos[0], $datos[1], $datos[2]);
        }
        $this->articulo('Catena Zapata Malbec', 0.90, ['final_price' => 38000, 'stock' => 50]);
        $this->encender();

        $turno  = $this->turno_simulado($consulta);
        $lineas = $this->lineas_de_promo($turno);

        $this->assertCount(count($esperadas), $lineas, 'Sólo la promo del nombre exacto: ' . implode(' | ', $lineas));
        foreach ($esperadas as $nombre) {
            // El « |» del final evita que «Mix Catena» se confunda con el prefijo de «Mix Catena Zapata».
            $this->assertStringContainsString('- Promo: ' . $nombre . ' | Precio: $', $turno);
        }
        $this->assertStringNotContainsString(self::RULE_ON_SEVERAL, $turno, 'Con una coincidencia clara no se pregunta cuál.');
        $this->assertStringNotContainsString('Catena Zapata Malbec', $turno, 'Ningún vino suelto.');
    }

    // ── CA5 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * CA5 — Sin coincidencia. Prendida, «¿Tenés el mix Rutini?» deja la nota NONE (lo consulta y confirma, no ofrece otro
     * producto), sin promos y sin ningún artículo suelto.
     *
     * @group whatsapp
     * @test
     */
    public function ca5_sin_coincidencia_lo_consulta_sin_ofrecer_otro()
    {
        $this->sembrar_negocio_base();
        $this->articulo('Rutini Cabernet 750', 0.80, ['final_price' => 30000, 'stock' => 6]);
        $this->encender();

        $turno = $this->turno_simulado('¿Tenés el mix Rutini?');

        $this->assertStringEndsWith(self::NONE, $turno);
        $this->assertStringNotContainsString('- Promo:', $turno);
        $this->assertStringNotContainsString('Rutini Cabernet 750', $turno, 'Ningún artículo suelto.');
        $this->assertStringNotContainsString('Catena Zapata Malbec', $turno);
        $this->assertStringNotContainsString('Ernesto Catena Cabernet', $turno);
    }

    // ── CA6 ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * Los cuatro defectos de elegibilidad de CA6.
     *
     * @return array<string,array<int,string>>
     */
    public function defectos_de_elegibilidad()
    {
        return [
            'a. promo borrada'                 => ['borrada'],
            'b. promo sin artículos'           => ['sin_articulos'],
            'c. un artículo inactivo'          => ['articulo_inactivo'],
            'd. un artículo borrado'           => ['articulo_borrado'],
        ];
    }

    /**
     * CA6 — Elegibilidad. Prendida, «Mix Ernesto Catena» (sana) aparece y «Mix Catena Zapata» (con el defecto) no, en
     * cualquiera de los cuatro casos.
     *
     * @dataProvider defectos_de_elegibilidad
     * @group whatsapp
     * @test
     */
    public function ca6_solo_promos_elegibles($defecto)
    {
        $this->promo('Mix Ernesto Catena', 45000, 7);
        $defectuosa = $this->promo('Mix Catena Zapata', 52000, 4, null, $defecto === 'sin_articulos' ? 0 : 2);
        $this->articulo('Catena Zapata Malbec', 0.90, ['final_price' => 38000, 'stock' => 50]);

        switch ($defecto) {
            case 'borrada':
                $defectuosa->delete();
                break;

            case 'articulo_inactivo':
                $componente = $defectuosa->articles()->first();
                DB::table('articles')->where('id', $componente->id)->update(['status' => 'inactive']);
                break;

            case 'articulo_borrado':
                $componente = $defectuosa->articles()->first();
                $componente->delete();
                break;
        }

        $this->encender();
        $turno = $this->turno_simulado('¿Tenés el mix Catena?');

        $this->assertStringContainsString('- Promo: Mix Ernesto Catena | Precio: $45.000,00', $turno, 'La promo sana sigue.');
        $this->assertStringNotContainsString('Mix Catena Zapata', $turno, 'La promo no elegible (' . $defecto . ') no aparece.');
        $this->assertCount(1, $this->lineas_de_promo($turno));
    }

    /**
     * CA6 — Una promo con `online = 0` (no publicada en la tienda) SÍ es elegible: el catálogo del agente tampoco filtra
     * por `online` y lo despublicado se vende en el mostrador.
     *
     * @group whatsapp
     * @test
     */
    public function ca6_promo_no_publicada_en_la_tienda_si_aparece()
    {
        $this->promo('Mix Ernesto Catena', 45000, 7, null, 2, 0);
        $this->promo('Mix Catena Zapata', 52000, 4, null, 2, 1);
        $this->encender();

        $turno = $this->turno_simulado('¿Tenés el mix Catena?');

        $this->assertStringContainsString('- Promo: Mix Ernesto Catena | Precio: $45.000,00', $turno, 'online = 0 es elegible.');
        $this->assertStringContainsString('- Promo: Mix Catena Zapata | Precio: $52.000,00', $turno, 'online = 1 también.');
        $this->assertStringContainsString(self::RULE_ON_SEVERAL, $turno);
    }

    /**
     * CA6 — Apagado, la elegibilidad NO filtra: una promo sin artículos y otra con un artículo inactivo siguen apareciendo
     * como hoy, con `Stock:`. Compara el turno entero contra el literal de hoy (pasa antes de implementar).
     *
     * @group whatsapp
     * @test
     */
    public function ca6_apagado_no_filtra_elegibilidad()
    {
        $this->promo('Mix Ernesto Catena', 45000, 7, null, 0);
        $inactiva = $this->promo('Mix Catena Zapata', 52000, 4);
        $componente = $inactiva->articles()->first();
        DB::table('articles')->where('id', $componente->id)->update(['status' => 'inactive']);
        $this->articulo('Catena Zapata Malbec', 0.90, ['final_price' => 38000, 'stock' => 50]);
        $this->apagar_si_existe();

        $turno = $this->turno_simulado('¿Tenés el mix Catena?');

        $esperado = '¿Tenés el mix Catena?' . "\n\n" . self::HEADER . "\n"
            . '- Promo: Mix Catena Zapata | Precio: $52.000,00 | Stock: 4' . "\n"
            . '- Promo: Mix Ernesto Catena | Precio: $45.000,00 | Stock: 7' . "\n"
            . self::RULE_SEVERAL . "\n" . self::RULE_NO_STOCK . "\n" . self::RULE_STRICT;

        $this->assertSame($esperado, $turno, 'Apagada, las promos sin artículos o con artículos inactivos siguen apareciendo como hoy.');
    }
}
