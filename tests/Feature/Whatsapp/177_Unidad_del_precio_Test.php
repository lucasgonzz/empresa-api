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
 * Misión asistente-diario-20261217 (tanda B), unidad B3 / W11 — la unidad del precio en el catálogo del agente de clientes.
 *
 * 🔴 EL CASO REAL. Un cliente preguntó por un polietileno «ROLLO 200MICR 3X50MTS»; el agente dio el precio sin decir si era por rollo o por metro, y en
 * otro mensaje afirmó que era «por rollo» sin saberlo. El artículo tiene `unidad_medida_id` con default 1 («Unidad»), que no informa nada, y `medida` es el
 * contenido del envase (2,5 litros), no «precio por litro»: al modelo no le llegaba ninguna de las dos.
 *
 * Contrato (PLAN §2 B3 y §6 CA11, CA12), una consulta por turno, como sufijo al final de la línea del catálogo:
 *  - unidad Metro, Kilo o Rollo con `medida` vacía, 0 o 1 → « | Unidad de venta: metro» (kilo, rollo). «Unidad», Litro, Gramo y el resto: nada;
 *  - sin esa unidad y con nombre de «rollo» o «bobina» más ancho×largo en metros (ancho ≤ 10, largo ≥ 10: «3X50MTS») → « | Unidad del precio: sin cargar».
 *    No entran «ROLLO 10 MTS», «18MM X 10MTS» ni «48X100 MTS»;
 *  - un artículo con «Precio por: caja de N» no lleva sufijo;
 *  - sólo si hay algún artículo «sin cargar», la nota del turno le dice al modelo que no afirme que es por rollo ni por metro, que no multiplique ni
 *    sume, y que en `[TOTAL]` lo ponga como `?<producto> (confirmar si el precio es por rollo o por metro)`.
 *
 * Es dato del servidor más indicación: que el modelo la siga no se puede probar acá. Los casos «idéntico a hoy» ya nacen en verde (no regresión). Sin red.
 * PHP 7.4.
 *
 * @group whatsapp
 */
class Test177_Unidad_del_precio_Test extends TestCase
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
            'name'         => 'Comercio whatsapp 177',
            'company_name' => 'Ferretería 177',
            'email'        => 'whatsapp-177-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-177',
            'phone_number_id'          => '5491100000177',
            'webhook_secret'           => 'secreto-177',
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

    /** El nombre del polietileno del caso real (ancho 3 m × largo 50 m). */
    const POLIETILENO = 'POLIETILENO NEGRO ROLLO 200MICR 3X50MTS';

    /** Lo que dice la nota del turno cuando hay un precio de unidad sin cargar (fragmento del PLAN para `[TOTAL]`). */
    const FRAGMENTO_DE_LA_NOTA = 'confirmar si el precio es por rollo o por metro';

    /**
     * La unidad por nombre (la crea si la base no la tiene: la tabla de la base de testing nace vacía).
     *
     * @param  string  $nombre
     * @return int
     */
    protected function unidad($nombre)
    {
        return (int) UnidadMedida::firstOrCreate(['name' => $nombre])->id;
    }

    /**
     * Chat donde el agente ya ofreció los artículos dados (por su nombre y con sus ids guardados, que es como llegan al catálogo del turno) y el cliente pregunta
     * el precio. Corre el job y devuelve el último turno que vio el modelo.
     *
     * @param  array<int,\App\Models\Article>  $articulos
     * @return string
     */
    protected function turno_con_ofrecidos(array $articulos)
    {
        $nombres = array_map(function ($articulo) {
            return $articulo->name;
        }, $articulos);

        $ids = array_map(function ($articulo) {
            return (int) $articulo->id;
        }, $articulos);

        $chat = $this->chat();
        $this->mensaje($chat, 'in', 'hola, ¿qué tienen de esto?');
        $this->mensaje($chat, 'out', 'Tenemos: ' . implode(', ', $nombres) . '.', ['ai_catalog_article_ids' => $ids]);
        $this->mensaje($chat, 'in', '¿cuánto sale?');

        $this->correr_job($chat);

        return $this->ultimo_turno();
    }

    /**
     * 🔴 CA11 — «POLIETILENO NEGRO ROLLO 200MICR 3X50MTS» con la unidad «Unidad» (el default) y sin medida: su línea termina en «Unidad del precio: sin
     * cargar» y la nota del turno le dice al modelo qué no afirmar.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca11_el_polietileno_con_unidad_sin_cargar_lo_dice_en_la_linea_y_en_la_nota()
    {
        $polietileno = $this->articulo(self::POLIETILENO, 48500, ['unidad_medida_id' => $this->unidad('Unidad')]);

        $turno = $this->turno_con_ofrecidos([$polietileno]);

        $linea = $this->linea_de($turno, $polietileno);

        $this->assertNotNull($linea, 'El artículo ofrecido tiene que estar en el catálogo del turno.');
        $this->assertStringEndsWith(' | Unidad del precio: sin cargar', $linea, 'El sufijo va al final de la línea.');
        $this->assertStringContainsString('| Ref: art' . $polietileno->id . ' | Unidad del precio: sin cargar', $linea);

        $this->assertStringContainsString(self::FRAGMENTO_DE_LA_NOTA, $turno, 'Viaja la nota: no afirmar si es por rollo o por metro.');
    }

    /**
     * 🔴 CA12 — El mismo polietileno con unidad Metro (también Kilo o Rollo) dice la unidad de venta, y entonces no hay nada que confirmar: sin nota.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca12_con_la_unidad_cargada_dice_la_unidad_de_venta_y_no_hay_nota()
    {
        $casos = ['Metro' => 'metro', 'Kilo' => 'kilo', 'Rollo' => 'rollo'];

        foreach ($casos as $unidad => $dicho) {

            $articulo = $this->articulo(self::POLIETILENO . ' ' . strtoupper($unidad), 48500, ['unidad_medida_id' => $this->unidad($unidad), 'medida' => 0]);

            $turno = $this->turno_con_ofrecidos([$articulo]);

            $linea = $this->linea_de($turno, $articulo);

            $this->assertNotNull($linea, $unidad . ': el artículo tiene que estar en el catálogo del turno.');
            $this->assertStringEndsWith(' | Unidad de venta: ' . $dicho, $linea, $unidad . ': el sufijo dice la unidad.');
            $this->assertStringNotContainsString('Unidad del precio', $turno, $unidad . ': con la unidad cargada no se pregunta nada.');
            $this->assertStringNotContainsString(self::FRAGMENTO_DE_LA_NOTA, $turno, $unidad . ': sin nota.');
        }
    }

    /**
     * CA12 (no regresión, ya verde) — Líneas idénticas a las de hoy, sin sufijo ni nota: un «ROLLO 10 MTS» (el largo solo), un «18MM X 10MTS» (sin ancho en
     * metros), un «48X100 MTS» (ancho de más de 10), un Litro con medida 4 (el contenido del envase, no la unidad del precio), un artículo común y la unidad
     * «Unidad» en una cinta que no es de las de ancho × largo.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca12_las_lineas_que_no_tienen_nada_que_aclarar_quedan_como_hoy()
    {
        $unidad = $this->unidad('Unidad');

        $articulos = [
            $this->articulo('CINTA AISLADORA ROLLO 10 MTS', 1800, ['unidad_medida_id' => $unidad]),
            $this->articulo('CINTA ROLLO 18MM X 10MTS', 1500, ['unidad_medida_id' => $unidad]),
            $this->articulo('MALLA ROLLO 48X100 MTS', 99000, ['unidad_medida_id' => $unidad]),
            $this->articulo('PINTURA LATEX INTERIOR 4 LITROS', 21000, ['unidad_medida_id' => $this->unidad('Litro'), 'medida' => 4]),
            $this->articulo('MARTILLO CARPINTERO 500G', 9000, ['unidad_medida_id' => $unidad]),
        ];

        $turno = $this->turno_con_ofrecidos($articulos);

        foreach ($articulos as $articulo) {

            $linea = $this->linea_de($turno, $articulo);

            $this->assertNotNull($linea, '«' . $articulo->name . '» tiene que estar en el catálogo del turno.');
            $this->assertStringEndsWith('| Ref: art' . $articulo->id, $linea, '«' . $articulo->name . '»: la línea queda idéntica a la de hoy, sin sufijo.');
        }

        $this->assertStringNotContainsString('Unidad del precio', $turno);
        $this->assertStringNotContainsString('Unidad de venta', $turno);
        $this->assertStringNotContainsString(self::FRAGMENTO_DE_LA_NOTA, $turno, 'Sin ningún «sin cargar» no viaja la nota.');
    }

    /**
     * CA12 (no regresión) — Una unidad Metro con una medida de contenido (2,5) no es «precio por metro» de un rollo: no se le agrega el sufijo de unidad de
     * venta. Y un artículo que se vende por CAJA («Precio por: caja de N») no lleva sufijo aunque su nombre sea de rollo con ancho × largo.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca12_con_medida_de_contenido_o_por_caja_no_lleva_sufijo()
    {
        $this->dar_extension('vinoteca');

        $con_medida = $this->articulo('CABLE FLEXIBLE ROLLO MEDIDO 2.5', 3000, ['unidad_medida_id' => $this->unidad('Metro'), 'medida' => 2.5]);

        // Se vende por caja de 6 (vinoteca + presentación + precio calculado), como el Rutini del test 78.
        $por_caja = $this->articulo(self::POLIETILENO . ' X CAJA', 89000, ['cost' => 1000, 'percentage_gain' => 50, 'presentacion' => 6, 'unidad_medida_id' => $this->unidad('Unidad')]);

        $turno = $this->turno_con_ofrecidos([$con_medida, $por_caja]);

        $linea_caja = $this->linea_de($turno, $por_caja);

        $this->assertNotNull($linea_caja);
        $this->assertStringContainsString('Precio por: caja de 6', $linea_caja, 'El fixture: el artículo se vende por caja.');
        $this->assertStringEndsWith('Precio por: caja de 6', $linea_caja, 'Una línea por caja no lleva sufijo de unidad.');

        $linea_medida = $this->linea_de($turno, $con_medida);

        $this->assertNotNull($linea_medida);
        $this->assertStringEndsWith('| Ref: art' . $con_medida->id, $linea_medida, 'Una medida de contenido no es la unidad del precio.');
    }

    /**
     * CA11 (cruce con B2, no regresión: hoy no hay cuenta alguna) — Un artículo cuya unidad del precio está sin cargar no entra en la cuenta hecha por el
     * servidor aunque el cliente dé una cantidad y pregunte el precio: multiplicar un precio que quizá es por metro por una cantidad de rollos sería inventar un
     * importe. Si se retira B3, se saca este test junto con esa línea de B2.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca11_un_precio_de_unidad_sin_cargar_no_se_multiplica()
    {
        $polietileno = $this->articulo(self::POLIETILENO, 48500, ['unidad_medida_id' => $this->unidad('Unidad')]);

        $chat = $this->chat();
        $this->mensaje($chat, 'in', 'hola, ¿tienen polietileno negro?');
        $this->mensaje($chat, 'out', 'Tenemos ' . $polietileno->name . ' a $48.500.', ['ai_catalog_article_ids' => [(int) $polietileno->id]]);
        $this->mensaje($chat, 'in', 'quiero 2, ¿cuánto sale?');

        $this->correr_job($chat);

        $turno = $this->ultimo_turno();

        $this->assertStringNotContainsString('(Ref art', $turno, 'No se hace la cuenta con un precio cuya unidad no se conoce.');
    }

    /**
     * 🔴 R2 — El sufijo y la nota también viajan cuando el artículo llega por [BUSCAR:…]: `search_result_note` arma su propio bloque de catálogo.
     *
     * @group whatsapp
     * @test
     */
    public function test_r2_el_sufijo_y_la_nota_viajan_en_el_resultado_de_una_busqueda()
    {
        $polietileno = $this->articulo(self::POLIETILENO, 48500, ['unidad_medida_id' => $this->unidad('Unidad')]);

        $chat = $this->chat();
        $this->mensaje($chat, 'in', '¿tienen film para invernadero?');

        // El modelo contesta siempre con la marca: la segunda llamada lleva el resultado de la búsqueda.
        $this->texto_de_la_ia = "Lo busco.\n[BUSCAR:polietileno negro rollo]";

        $this->correr_job($chat);

        $this->assertGreaterThanOrEqual(2, count($this->payloads), 'Hubo una segunda llamada con el resultado de la búsqueda.');

        $turnos  = $this->payloads[1]['messages'];
        $ultimo  = $turnos[count($turnos) - 1]['content'];
        $ultimo  = is_string($ultimo) ? $ultimo : json_encode($ultimo, JSON_UNESCAPED_UNICODE);

        $linea = $this->linea_de($ultimo, $polietileno);

        $this->assertNotNull($linea, 'El resultado de la búsqueda trae el artículo.');
        $this->assertStringEndsWith(' | Unidad del precio: sin cargar', $linea);
        $this->assertStringContainsString(self::FRAGMENTO_DE_LA_NOTA, $ultimo, 'Y viaja la nota.');
    }

    /**
     * 🔴 R2 — «3/4 X 10 MTS» es una fracción de pulgada por 10 metros, no 4 × 10: no es un rollo de ancho × largo en metros y la línea queda como hoy.
     *
     * @group whatsapp
     * @test
     */
    public function test_r2_una_fraccion_no_es_un_ancho_por_largo()
    {
        $cinta = $this->articulo('CINTA ROLLO 3/4 X 10 MTS', 1500, ['unidad_medida_id' => $this->unidad('Unidad')]);

        $turno = $this->turno_con_ofrecidos([$cinta]);

        $linea = $this->linea_de($turno, $cinta);

        $this->assertNotNull($linea);
        $this->assertStringEndsWith('| Ref: art' . $cinta->id, $linea, 'Sin sufijo.');
        $this->assertStringNotContainsString(self::FRAGMENTO_DE_LA_NOTA, $turno);
    }
}
