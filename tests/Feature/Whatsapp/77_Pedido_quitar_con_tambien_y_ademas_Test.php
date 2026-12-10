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
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión soporte-t190-m64, ronda 6 (tests 77) — «también/además» son conectores, no una señal propia de sumar.
 *
 * Regla: en un segmento cuya única señal es «también/además», se hereda la señal del segmento anterior (quitar, sumar, cambiar), del mismo
 * mensaje o del último segmento del mensaje anterior del cliente. Sin segmento anterior con señal valen como sumar. Los verbos explícitos
 * (sumame, agregame) siguen siendo señal propia. Mismo fixture que 76_.
 * Importes: R 89.000 + E 102.000 + N 43.000 + L 81.000 + F 2x18.000 + G 2x34.000 = $419.000; sin F ni G $315.000; sin G y con Rutini Malbec
 * (85.000) $436.000; sin R y con RM re-agregando R: 102.000 + 43.000 + 81.000 + 36.000 + 68.000 + 85.000 + 89.000 = $504.000. PHP 7.4.
 */
class Pedido_quitar_con_tambien_y_ademas_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Pedido original del cliente en el caso real. */
    const PEDIDO_ORIGINAL = 'quiero una caja de Rutini, El Enemigo, Nicasia y Luigi Bosca, dos botellas de Fernet y dos gin Bombay';

    /** Frase fija que el filtro de cotizaciones pone cuando deriva. */
    const FRASE_FIJA = 'El costo de envío y el total final los confirma el equipo en breve.';

    /** Regla de envío de Truvari en tres renglones. */
    const REGLA_DE_ENVIO = "Envío sin cargo en Córdoba capital con compras desde \$80.000.\nEn Córdoba capital, para compras de menos de \$80.000, el envío cuesta \$7.000.\nA La Calera, Villa Allende y Carlos Paz se suma el peaje.";

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var string Lo que contesta el modelo. */
    protected $texto_de_la_ia = 'Le paso el detalle.';

    /** @var array<string,\App\Models\Article> Artículos del caso, por clave corta (R, E, N, NM, L, F, G). */
    protected $articulos = [];

    /**
     * Dueño con la extensión de agentes y vinoteca, config con el filtro apagado, los artículos del caso y la IA falsa.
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
            'name'         => 'Comercio whatsapp 77',
            'company_name' => 'Vinoteca 77',
            'email'        => 'whatsapp-f77-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-f77',
            'phone_number_id'          => '5491100000077',
            'webhook_secret'           => 'secreto-f77',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);
        $this->dar_extension('vinoteca');

        // Rutini se vende por caja de 6 (presentación 6): su renglón dice «1 caja de 6 × ...».
        $rutini = Article::create([
            'name' => 'RUTINI CABERNET MALBEC 750', 'user_id' => $this->comercio->id, 'status' => 'active', 'cost' => 1000,
            'percentage_gain' => 50, 'final_price' => 89000, 'stock' => 10, 'presentacion' => 6,
            'slug' => 'rutini-cabernet-' . uniqid(),
        ]);

        $this->articulos = [
            'R'  => $rutini,
            'E'  => $this->articulo('EL ENEMIGO MALBEC 750', 102000),
            'N'  => $this->articulo('NICASIA RED BLEND 750', 43000),
            'NM' => $this->articulo('NICASIA MALBEC 750', 45000),
            'L'  => $this->articulo('LUIGI BOSCA MALBEC 750', 81000),
            'F'  => $this->articulo('FERNET BRANCA 750', 18000),
            'G'  => $this->articulo('GIN BOMBAY 700', 34000),
            'RM' => $this->articulo('RUTINI MALBEC 750', 85000),
            'LC' => $this->articulo('LUIGI BOSCA CABERNET SAUVIGNON 750', 90000),
            'FM' => $this->articulo('FERNET BRANCA MENTA 750', 20000),
        ];

        // Tres gin más: «gin» está en cuatro artículos y deja de ser una palabra rara del catálogo.
        foreach (['GIN GORDONS 700', 'GIN BEEFEATER 700', 'GIN HENDRICKS 700'] as $nombre) {
            $this->articulo($nombre, 30000);
        }

        // Malbecs de relleno: hacen que «malbec» esté en muchos nombres y no sirva para identificar un renglón.
        foreach (['CATENA ZAPATA MALBEC 750', 'TRAPICHE MALBEC 750', 'ALMA NEGRA MALBEC 750'] as $nombre) {
            $this->articulo($nombre, 30000);
        }

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'    => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => function ($request) {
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
     * @return \App\Models\Article
     */
    protected function articulo($nombre, $precio)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => $precio,
            'stock'       => 10,
            'slug'        => Str::slug($nombre) . '-' . uniqid(),
        ]);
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
     * Chat nuevo.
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
     * @param  array   $extra  Columnas extra del mensaje (ai_catalog_article_ids...).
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
     * Corre el job y devuelve la respuesta guardada (la saliente más nueva).
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return \App\Models\WhatsappChatMessage
     */
    protected function correr_job(WhatsappChat $chat)
    {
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
     * Cuerpos (JSON) de los requests que salieron al modelo, en orden.
     *
     * @return array<int,array>
     */
    protected function requests_al_modelo()
    {
        $salida = [];
        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $salida[] = $par[0]->data();
            }
        }

        return $salida;
    }

    /**
     * Arma una marca [TOTAL:...] desde pares clave => cantidad (en ese orden) y pendientes opcionales.
     *
     * @param  array<string,int>  $renglones  Clave corta del artículo => cantidad.
     * @param  array<int,string>  $pendientes  Piezas «?texto» ya escritas.
     * @return string
     */
    protected function marca(array $renglones, array $pendientes = [])
    {
        $piezas = [];
        foreach ($renglones as $clave => $cantidad) {
            $piezas[] = 'art' . $this->articulos[$clave]->id . 'x' . $cantidad;
        }
        foreach ($pendientes as $pendiente) {
            $piezas[] = $pendiente;
        }

        return '[TOTAL:' . implode(', ', $piezas) . ']';
    }

    /**
     * Línea de detalle como la escribe el sistema (precio por unidad y total del renglón si la cantidad es mayor a 1).
     *
     * @param  string  $clave     Clave corta del artículo.
     * @param  int     $cantidad
     * @return string
     */
    protected function renglon($clave, $cantidad)
    {
        $articulo = $this->articulos[$clave];
        $precio   = (float) $articulo->final_price;
        $unidad   = $clave === 'R' ? ($cantidad === 1 ? '1 caja de 6' : $cantidad . ' cajas de 6') : (string) $cantidad;
        $linea    = '• ' . $unidad . ' × ' . $articulo->name . ' — $' . number_format($precio, 0, ',', '.');
        if ($cantidad > 1) {
            $linea .= ' c/u = $' . number_format($precio * $cantidad, 0, ',', '.');
        }

        return $linea;
    }

    /**
     * Cuerpo de un «Detalle del pedido» tal como lo deja el sistema en un turno anterior.
     *
     * @param  array<string,int>  $renglones  Clave corta => cantidad.
     * @param  string             $cierre     Línea de subtotal (con su importe), tal cual.
     * @param  array<int,string>  $pendientes  Textos de «Falta confirmar».
     * @return string
     */
    protected function detalle_previo(array $renglones, $cierre, array $pendientes = [])
    {
        $lineas = ['Detalle del pedido:'];
        foreach ($renglones as $clave => $cantidad) {
            $lineas[] = $this->renglon($clave, $cantidad);
        }
        if (! empty($pendientes)) {
            $lineas[] = 'Falta confirmar:';
            foreach ($pendientes as $pendiente) {
                $lineas[] = '• ' . $pendiente;
            }
        }
        $lineas[] = $cierre;
        $lineas[] = 'El envío no está incluido: te lo confirmamos aparte.';

        return implode("\n", $lineas);
    }

    /**
     * Ids de los artículos de las claves dadas (lo que el sistema recuerda en ai_catalog_article_ids del detalle).
     *
     * @param  array<int,string>  $claves
     * @return array<int,int>
     */
    protected function ids_de(array $claves)
    {
        $ids = [];
        foreach ($claves as $clave) {
            $ids[] = (int) $this->articulos[$clave]->id;
        }

        return $ids;
    }

    /**
     * Chat con el pedido original, un detalle previo del sistema y el entrante que sigue.
     *
     * @param  string  $detalle    Cuerpo del detalle previo (con o sin texto del modelo delante).
     * @param  array<int,string>  $claves_del_detalle  Claves de los artículos que recuerda el detalle.
     * @param  string  $entrante   Mensaje nuevo del cliente (sin responder).
     * @return \App\Models\WhatsappChat
     */
    protected function chat_con_detalle_previo($detalle, array $claves_del_detalle, $entrante)
    {
        $chat = $this->chat();
        $this->mensaje($chat, 'in', self::PEDIDO_ORIGINAL);
        $this->mensaje($chat, 'out', "Le paso el detalle.\n\n" . $detalle, ['ai_catalog_article_ids' => $this->ids_de($claves_del_detalle)]);
        $this->mensaje($chat, 'in', $entrante);

        return $chat;
    }

    /**
     * Chat del caso real SIN detalle previo: pedido original, el agente pregunta la variante de Nicasia y el cliente la aclara.
     *
     * @param  array<int,string>  $entrantes_extra  Entrantes que siguen a «la de malbec».
     * @return \App\Models\WhatsappChat
     */
    protected function chat_sin_detalle_previo(array $entrantes_extra)
    {
        $chat = $this->chat();
        $this->mensaje($chat, 'in', self::PEDIDO_ORIGINAL);
        $this->mensaje($chat, 'out', '¿Qué Nicasia querés, Red Blend o Malbec?');
        $this->mensaje($chat, 'in', 'la de malbec');
        foreach ($entrantes_extra as $texto) {
            $this->mensaje($chat, 'in', $texto);
        }

        return $chat;
    }

    /**
     * Pone en null el ai_status de todo para poder correr otro turno en el mismo método de test.
     *
     * @return void
     */
    protected function liberar_estado()
    {
        WhatsappChatMessage::query()->update(['ai_status' => null]);
    }

    /** Los seis renglones del detalle anterior (con la Red Blend) y su cierre ($419.000). */
    protected function seis_con_red_blend()
    {
        return ['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'G' => 2];
    }

    /** Claves de los seis renglones del detalle anterior. */
    protected function claves_previas()
    {
        return ['R', 'E', 'N', 'L', 'F', 'G'];
    }


    /**
     * Afirma el invariante del principio rector: si el cuerpo dice «Subtotal de productos» entonces la cuenta de renglones y el
     * importe son exactamente los correctos; si no, tiene que ser un subtotal parcial con «Falta confirmar».
     *
     * @param  \App\Models\WhatsappChatMessage  $mensaje
     * @param  int     $renglones  Cantidad correcta de renglones si el subtotal es completo.
     * @param  string  $importe    Importe correcto si el subtotal es completo (ej. '$421.000').
     * @param  string  $contexto   Frase del caso, para el mensaje de falla.
     * @return bool  true si el subtotal salió completo.
     */
    protected function afirmar_sin_subtotal_falso($mensaje, $renglones, $importe, $contexto)
    {
        if (strpos($mensaje->body, 'Subtotal de productos') !== false) {
            $this->assertSame($renglones, substr_count($mensaje->body, '×'), $contexto . ': cantidad de renglones del subtotal completo.');
            $this->assertStringContainsString('Subtotal de productos: ' . $importe, $mensaje->body, $contexto . ': importe del subtotal completo.');

            return true;
        }

        $this->assertStringContainsString('Falta confirmar', $mensaje->body, $contexto . ': si no es completo, tiene que avisar lo pendiente.');
        $this->assertStringContainsString('Subtotal parcial', $mensaje->body, $contexto);

        return false;
    }

    /**
     * Corre un turno: chat con el detalle de los seis renglones, el entrante y la marca del modelo; devuelve la respuesta.
     *
     * @param  string  $entrante  Mensaje del cliente.
     * @param  array<string,int>  $marca  Renglones de la marca del modelo.
     * @return \App\Models\WhatsappChatMessage
     */
    protected function turno($entrante, array $marca)
    {
        $this->liberar_estado();
        $previo = $this->detalle_previo($this->seis_con_red_blend(), 'Subtotal de productos: $419.000');
        $chat   = $this->chat_con_detalle_previo($previo, $this->claves_previas(), $entrante);

        $this->texto_de_la_ia = "Listo.\n" . $this->marca($marca);

        return $this->correr_job($chat);
    }

    /** Marca del modelo sin Fernet ni Gin (omite los dos renglones). */
    protected function sin_fernet_ni_gin()
    {
        return ['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1];
    }

    /** Marca del modelo sin Gin. */
    protected function sin_gin()
    {
        return ['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1, 'F' => 2];
    }

    /**
     * «también/además» en una enumeración de quitar heredan la señal: se quitan Fernet y Gin, $315.000 completo con cuatro renglones.
     *
     * @group whatsapp
     * @test
     */
    public function test_tambien_y_ademas_en_enumeraciones_de_quitar_heredan_quitar()
    {
        $frases = [
            'sacá el fernet y también el gin',
            'sacá el fernet y el gin también',
            'sacá el fernet y además el gin',
            'sacá el fernet, y también el gin',
        ];

        foreach ($frases as $frase) {
            $mensaje = $this->turno($frase, $this->sin_fernet_ni_gin());

            $this->assertStringContainsString('Subtotal de productos: $315.000', $mensaje->body, $frase);
            $this->assertSame(4, substr_count($mensaje->body, '×'), $frase . ': cuatro renglones.');
            $this->assertStringNotContainsString('GIN BOMBAY', $mensaje->body, $frase);
            $this->assertStringNotContainsString('FERNET BRANCA', $mensaje->body, $frase);
        }
    }

    /**
     * Dos mensajes: «sacá el fernet» y después «y el gin también» (hereda del último segmento del mensaje anterior): $315.000 completo.
     *
     * @group whatsapp
     * @test
     */
    public function test_tambien_en_un_segundo_mensaje_hereda_quitar_del_anterior()
    {
        $this->liberar_estado();
        $previo = $this->detalle_previo($this->seis_con_red_blend(), 'Subtotal de productos: $419.000');
        $chat   = $this->chat_con_detalle_previo($previo, $this->claves_previas(), 'sacá el fernet');
        $this->mensaje($chat, 'in', 'y el gin también');

        $this->texto_de_la_ia = "Listo.\n" . $this->marca($this->sin_fernet_ni_gin());
        $mensaje = $this->correr_job($chat);

        $this->assertStringContainsString('Subtotal de productos: $315.000', $mensaje->body);
        $this->assertSame(4, substr_count($mensaje->body, '×'));
        $this->assertStringNotContainsString('GIN BOMBAY', $mensaje->body);
        $this->assertStringNotContainsString('FERNET BRANCA', $mensaje->body);
    }

    /**
     * Control: «sumame también un Rutini Malbec» sigue siendo sumar (sin segmento anterior): se re-agrega la caja de Rutini Cabernet: $504.000.
     *
     * @group whatsapp
     * @test
     */
    public function test_sumame_tambien_un_rutini_malbec_sigue_sumando()
    {
        $mensaje = $this->turno('sumame también un Rutini Malbec', ['E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'G' => 2, 'RM' => 1]);

        $this->assertStringContainsString('Subtotal de productos: $504.000', $mensaje->body);
        $this->assertSame(7, substr_count($mensaje->body, '×'));
    }

    /**
     * Control: un verbo explícito de sumar no hereda: «sacá el gin y sumame un rutini malbec» = $436.000.
     *
     * @group whatsapp
     * @test
     */
    public function test_sacar_el_gin_y_sumame_un_rutini_malbec_no_hereda()
    {
        $mensaje = $this->turno('sacá el gin y sumame un rutini malbec', ['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'RM' => 1]);

        $this->assertStringContainsString('Subtotal de productos: $436.000', $mensaje->body);
        $this->assertSame(6, substr_count($mensaje->body, '×'));
        $this->assertStringNotContainsString('GIN BOMBAY', $mensaje->body);
    }

    /**
     * Control: «sacá el fernet y el gin» (sin también) sigue quitando ambos: $315.000.
     *
     * @group whatsapp
     * @test
     */
    public function test_sacar_el_fernet_y_el_gin_sigue_igual()
    {
        $mensaje = $this->turno('sacá el fernet y el gin', $this->sin_fernet_ni_gin());

        $this->assertStringContainsString('Subtotal de productos: $315.000', $mensaje->body);
        $this->assertSame(4, substr_count($mensaje->body, '×'));
    }
}
