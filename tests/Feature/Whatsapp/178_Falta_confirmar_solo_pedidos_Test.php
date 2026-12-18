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
 * Misión asistente-diario-20261217 (tanda B), unidad B4 / W12 — «Falta confirmar» sólo con lo que parece un pedido.
 *
 * 🔴 EL CASO REAL (nueve rondas en soporte-t190-m64 para no perder renglones en silencio, y ahora el efecto contrario). Un cliente mandó varios AUDIOS
 * contando para qué era el material: «después tengo 13 m de largo. [golpe fuerte]», «es para el dueño de acá de la casa…», «el negro… el nailon grueso de… para
 * tema humedad». `uncovered_requests()` decide la intención por MENSAJE entero (cualquier dígito o «un/una» alcanza) y acepta toda pieza con una palabra que
 * esté en algún artículo del catálogo («largo», «golpe», «casa», «tema»…), así que el detalle salió con «Falta confirmar» de cosas que no eran productos y
 * un subtotal parcial.
 *
 * Contrato (PLAN §2 B4 y §6 CA13 a CA15; RONDA 2: sólo quedan las reglas a y b, se retiraron c y d). Sólo cambian los pendientes que se agregan de lo que dijo el cliente:
 *  a. en todos los mensajes se sacan las anotaciones de audio entre corchetes («[golpe fuerte]») antes de partir;
 *  b. en todos no cuentan las palabras de dimensión detrás de «de» (largo, ancho, alto, espesor, profundidad, diámetro);
 *  c. en todos no cuenta la pieza que niega existencia («no viene/biene/hay/tienen/existe») si no trae un verbo de pedido ni «falt…»;
 *  d. SÓLO en mensajes de audio (`media_type = audio`) y piezas de más de 6 palabras: cuenta únicamente con señal propia — una cantidad pegada a una
 *     palabra del catálogo o seguida de unidad/envase, un verbo de pedido con una palabra del catálogo en las 4 siguientes, o «falt…».
 * Una pieza corta, un renglón escrito y todo lo que tenga cantidad o verbo siguen igual: NO se pierde un pedido. Los tests 60, 61 y 68 a 80 siguen
 * verdes sin tocarlos (si uno se pone rojo, B4 se retira).
 *
 * Los CA13 y CA14 nacen en rojo; los de «no se pierde nada» (CA15) ya están en verde (no regresión). Sin red. PHP 7.4.
 *
 * @group whatsapp
 */
class Test178_Falta_confirmar_solo_pedidos_Test extends TestCase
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
            'name'         => 'Comercio whatsapp 178',
            'company_name' => 'Ferretería 178',
            'email'        => 'whatsapp-178-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-178',
            'phone_number_id'          => '5491100000178',
            'webhook_secret'           => 'secreto-178',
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

    /** @var array<string,\App\Models\Article> Artículos del catálogo del caso, por clave corta. */
    protected $articulos = [];

    /**
     * El catálogo del test: el polietileno que se pide y los artículos que hacen que palabras como «largo», «golpe», «fuerte», «casa», «medio», «ideal»,
     * «grueso», «tema» o «capas» sean palabras de producto (es lo que hace que hoy una frase suelta aparente un pedido).
     *
     * @return void
     */
    protected function catalogo()
    {
        if (count($this->articulos)) {

            return;
        }

        $this->articulos = [
            'polietileno' => $this->articulo('POLIETILENO NEGRO ROLLO 200MICR 3X50MTS', 1536.90),
            'cinta'       => $this->articulo('CINTA AISLADORA NEGRA 20 MTS', 1800),
            'nylon'       => $this->articulo('NYLON TRANSPARENTE GRUESO 200MICR', 4200),
            'rutini'      => $this->articulo('RUTINI MALBEC 750', 85000),
            'tornillos'   => $this->articulo('TORNILLOS AUTOPERFORANTES 8X1', 900),
            'mechas'      => $this->articulo('MECHAS ACERO RAPIDO 6MM', 700),
            'precintos'   => $this->articulo('PRECINTOS PLASTICOS 150MM', 24),
            'manguera'    => $this->articulo('MANGUERA JARDIN 25M', 9800),
        ];

        foreach (['REGLA METALICA LARGO 2M', 'ADHESIVO GOLPE FUERTE 100G', 'LLAVE CASA MEDIO PASO IDEAL', 'ETIQUETA TEMA INFANTIL', 'BOLSA CONSORCIO 5 CAPAS', 'SOGA GRUESO 10MM'] as $relleno) {

            $this->articulo($relleno, 1000);
        }
    }

    /**
     * Arma un chat con los mensajes dados, corre el job con la marca `[TOTAL:…]` del modelo y devuelve el cuerpo de la respuesta que ve el cliente.
     *
     * @param  array<int,array>  $mensajes  Cada uno [direccion, texto, tipo]: 'in' | 'out', el texto y 'audio' (o null para un mensaje escrito).
     * @param  array<string,int>  $marca  Renglones que el modelo marca: clave corta del artículo => cantidad.
     * @param  array<int,string>  $ofrecidos  Claves de los artículos que el agente ya ofreció (sus ids se guardan en el saliente).
     * @return string
     */
    protected function respuesta_a(array $mensajes, array $marca, array $ofrecidos = [])
    {
        $this->catalogo();

        $chat = $this->chat();

        foreach ($mensajes as $mensaje) {

            $extra = [];

            if (isset($mensaje[2]) && $mensaje[2] === 'audio') {

                $extra['media_type'] = 'audio';
            }

            if ($mensaje[0] === 'out' && count($ofrecidos)) {

                $extra['ai_catalog_article_ids'] = array_map(function ($clave) {
                    return (int) $this->articulos[$clave]->id;
                }, $ofrecidos);
            }

            $this->mensaje($chat, $mensaje[0], $mensaje[1], $extra);
        }

        $piezas = [];

        foreach ($marca as $clave => $cantidad) {

            $piezas[] = 'art' . $this->articulos[$clave]->id . 'x' . $cantidad;
        }

        $this->texto_de_la_ia = "Listo.\n[TOTAL:" . implode(', ', $piezas) . ']';

        return $this->correr_job($chat)->body;
    }

    /**
     * 🔴 CA13 — Los audios del chat 129 (marcados como audio) con la marca de 2 rollos: el bloque sale SIN «Falta confirmar» y con «Subtotal de productos:
     * $3.073,80». Las anotaciones («[golpe fuerte]») y la dimensión («13 m de largo») no son pedidos. (Ronda 2: el relato largo de un audio YA NO se descarta —decisión del coordinador: mejor una frase de más que un pedido perdido—; se retiraron las reglas c y d.)
     *
     * @group whatsapp
     * @test
     */
    public function test_ca13_los_audios_que_cuentan_para_que_es_no_agregan_pendientes()
    {
        $cuerpo = $this->respuesta_a([
            ['in', 'necesito 2 de polietileno negro'],
            ['out', 'Tenemos POLIETILENO NEGRO ROLLO 200MICR 3X50MTS a $1.536,90.'],
            ['in', 'después tengo 13 m de largo. [golpe fuerte]', 'audio'],
        ], ['polietileno' => 2], ['polietileno']);

        $this->assertStringContainsString('Subtotal de productos: $3.073,80', $cuerpo);
        $this->assertStringNotContainsString('Falta confirmar', $cuerpo, 'Nada de eso es un producto pedido.');
        $this->assertStringNotContainsString('Subtotal parcial', $cuerpo);
    }

    /**
     * 🔴 CA14 — Chat 156: «De largo» (una dimensión) no aparece como pendiente aunque «largo» sea una palabra de un artículo del catálogo y el mensaje traiga un
     * número. (Ronda 2: «Ah capas no biene de 25cm» ya no se descarta por negar existencia —se retiró la regla c, decisión del coordinador—; queda sólo la dimensión.)
     *
     * @group whatsapp
     * @test
     */
    public function test_ca14_una_frase_que_niega_existencia_y_una_dimension_no_son_pendientes()
    {
        $cuerpo = $this->respuesta_a([
            ['in', 'necesito 3 cintas aisladoras negras'],
            ['out', 'Tenemos CINTA AISLADORA NEGRA 20 MTS a $1.800.'],
            ['in', "de 25cm\nDe largo"],
        ], ['cinta' => 3], ['cinta']);

        $this->assertStringContainsString('Subtotal de productos: $5.400', $cuerpo);
        $this->assertStringNotContainsString('Falta confirmar', $cuerpo);
    }

    /**
     * CA15 (no regresión, ya verde) — Un audio con un pedido de verdad: «necesito un rollo de nylon negro grueso de 200 para la obra y dos cintas aisladoras»
     * con la marca sólo de la cinta deja el nylon en «Falta confirmar» (tiene un verbo de pedido con una palabra del catálogo a continuación).
     *
     * @group whatsapp
     * @test
     */
    public function test_ca15_un_audio_con_un_pedido_real_no_pierde_el_producto()
    {
        $cuerpo = $this->respuesta_a([
            ['in', 'necesito un rollo de nylon negro grueso de 200 para la obra y dos cintas aisladoras', 'audio'],
        ], ['cinta' => 2]);

        $this->assertStringContainsString('Falta confirmar', $cuerpo);
        $this->assertStringContainsStringIgnoringCase('nylon', $cuerpo, 'El nylon pedido queda como pendiente.');
        $this->assertStringContainsString('Subtotal parcial', $cuerpo);
    }

    /**
     * CA15 (no regresión, ya verde) — La lista ESCRITA de cuatro renglones sin cantidad deja los que no se marcaron: ni los renglones cortos ni lo escrito
     * pasan por la regla de los audios.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca15_la_lista_escrita_deja_los_no_marcados()
    {
        $cuerpo = $this->respuesta_a([
            ['in', "tornillos autoperforantes\nmechas acero\ncinta aisladora negra\nprecintos plasticos"],
        ], ['cinta' => 1]);

        $this->assertStringContainsString('Falta confirmar', $cuerpo);

        foreach (['tornillos', 'mechas', 'precintos'] as $palabra) {

            $this->assertStringContainsStringIgnoringCase($palabra, $cuerpo, 'Queda pendiente «' . $palabra . '».');
        }
    }

    /**
     * CA15 (no regresión, ya verde) — «no viene más el rutini? mandame dos» se conserva: aunque niegue existencia, trae un verbo de pedido.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca15_negar_existencia_con_un_verbo_de_pedido_se_conserva()
    {
        $cuerpo = $this->respuesta_a([
            ['in', 'necesito 1 cinta aisladora negra'],
            ['out', 'Tenemos CINTA AISLADORA NEGRA 20 MTS a $1.800.'],
            ['in', 'no viene más el rutini? mandame dos'],
        ], ['cinta' => 1], ['cinta']);

        $this->assertStringContainsString('Falta confirmar', $cuerpo);
        $this->assertStringContainsStringIgnoringCase('rutini', $cuerpo);
    }

    /**
     * CA15 (frases parecidas que NO activan la regla, ya verde) — Lo que se parece a lo que B4 descarta pero SÍ es un pedido, y por eso sigue como
     * pendiente: una cantidad pegada a un producto en un audio largo, un verbo de pedido con un producto a continuación en un audio largo, un «no hay…» con un
     * pedido adentro, y una dimensión «de largo» que acompaña a un producto que se pide («20 metros de largo de manguera»).
     *
     * @group whatsapp
     * @test
     */
    public function test_ca15_las_frases_parecidas_siguen_siendo_pedidos()
    {
        $casos = [
            'audio con cantidad pegada a un producto' => [['in', 'dos precintos plasticos de 150 milímetros para la obra', 'audio'], 'precintos'],
            'audio con verbo de pedido y producto'    => [['in', 'si podés mandame también los tornillos autoperforantes para la obra', 'audio'], 'tornillos'],
            'negación con un pedido adentro'          => [['in', 'no hay drama, mandame una cinta aisladora negra'], 'cinta'],
            'dimensión que acompaña a un producto'    => [['in', 'necesito 20 metros de largo de manguera jardin'], 'manguera'],
        ];

        foreach ($casos as $caso => $datos) {

            $cuerpo = $this->respuesta_a([$datos[0]], ['polietileno' => 1]);

            $this->assertStringContainsString('Falta confirmar', $cuerpo, $caso . ': sigue como pendiente.');
            $this->assertStringContainsStringIgnoringCase($datos[1], $cuerpo, $caso . ': el producto está en «Falta confirmar».');
        }
    }

    /**
     * 🔴 R2 — No se pierde un pedido real. Frases que las reglas c (negación) y d (señal propia en audios) hacían perder y que tienen que seguir como pendiente
     * cuando la marca del modelo no las cubre.
     *
     * @group whatsapp
     * @test
     */
    public function test_r2_las_frases_del_revisor_siguen_siendo_pedidos()
    {
        foreach (['ENCHUFE MACHO 10A', 'TOMA A TIERRA 10A', 'CABLE UNIPOLAR 2.5MM', 'MALBEC RESERVA 750', 'NICASIA MALBEC 750', 'CINTA PEGAMENTO DOBLE FAZ', 'CODOS PVC 3/4 ROSCA'] as $nombre) {

            $this->articulo($nombre, 1000);
        }

        $casos = [
            ['2 enchufes que no tienen toma a tierra', null, 'enchufes'],
            ['te pido veinte metros de cable unipolar de dos y medio', null, 'cable'],
            ['si no hay malbec 3 rutini', null, 'rutini'],
            ['2 rollos de la cinta que no viene con pegamento', null, 'cinta'],
            ['10 codos que no tienen rosca', null, 'codos'],
            ['Poneme 4 cajas del malbec. Si no hay rutini poneme 4 nicasia', null, 'nicasia'],
            ['traeme una buena cinta aisladora de las anchas negras', 'audio', 'cinta'],
        ];

        foreach ($casos as $caso) {

            $cuerpo = $this->respuesta_a([['in', $caso[0], $caso[1]]], ['polietileno' => 1]);

            $this->assertStringContainsString('Falta confirmar', $cuerpo, '«' . $caso[0] . '»: sigue como pendiente.');
            $this->assertStringContainsStringIgnoringCase($caso[2], $cuerpo, '«' . $caso[0] . '»: «' . $caso[2] . '» está en «Falta confirmar».');
        }
    }
}
