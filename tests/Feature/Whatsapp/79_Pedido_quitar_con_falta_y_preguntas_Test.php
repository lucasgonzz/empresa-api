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
 * Misión soporte-t190-m64, ronda 8 (tests 79) — «quitar» dicho con «hace falta» o en forma de pregunta («el gin no hace falta», «¿me sacás el gin?») es QUITAR: el renglón que el modelo omitió
 * no se re-agrega. Antes se tomaba «falt…» por recordatorio y la pregunta por consulta, y salía el total completo con gin.
 *
 * Regla: la señal de quitar se detecta por raíz (sac/quit/borr/elimin/cancel/anul/descont/olvid, «no hace falta», «dejalo afuera»...);
 * una pregunta con esa señal es quitar; «falt…» sólo es recordatorio si no está negado. Resultado válido: completo SIN gin con el
 * importe correcto, o pendiente; nunca «Subtotal de productos» con gin. Mismo fixture que 78_.
 * Importes: R 89.000 + E 102.000 + N 43.000 + L 81.000 = $315.000; con F 2x18.000 = $351.000; con F y G 2x34.000 = $419.000;
 * detalle sin F (R+E+N+L+G) = $383.000; sin G y con Rutini Malbec (85.000) $436.000; sin R y con RM re-agregando R = $504.000. PHP 7.4.
 */
class Pedido_quitar_con_falta_y_preguntas_Test extends TestCase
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
            'name'         => 'Comercio whatsapp 79',
            'company_name' => 'Vinoteca 79',
            'email'        => 'whatsapp-f79-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-f79',
            'phone_number_id'          => '5491100000079',
            'webhook_secret'           => 'secreto-f79',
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
     * Flujo de TRES turnos: «sacá el fernet» -> detalle del agente sin Fernet ($383.000, con Gin) -> el cliente dice una frase que
     * suma el gin y el modelo omite el Gin. Devuelve la respuesta del tercer turno.
     *
     * @param  string  $frase  Último mensaje del cliente.
     * @return \App\Models\WhatsappChatMessage
     */
    protected function tres_turnos($frase)
    {
        $this->liberar_estado();
        $primero = $this->detalle_previo($this->seis_con_red_blend(), 'Subtotal de productos: $419.000');
        $chat    = $this->chat_con_detalle_previo($primero, $this->claves_previas(), 'sacá el fernet');

        $segundo = $this->detalle_previo(['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1, 'G' => 2], 'Subtotal de productos: $383.000');
        $this->mensaje($chat, 'out', "Le paso el detalle.\n\n" . $segundo, ['ai_catalog_article_ids' => $this->ids_de(['R', 'E', 'N', 'L', 'G'])]);
        $this->mensaje($chat, 'in', $frase);

        $this->texto_de_la_ia = "Listo.\n" . $this->marca(['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1]);

        return $this->correr_job($chat);
    }

    /**
     * Afirma que el pedido NO volvió a cotizar el Gin: o es un subtotal completo sin gin con el importe correcto, o queda pendiente.
     * Nunca vale un «Subtotal de productos» con gin ni el importe viejo.
     *
     * @param  \App\Models\WhatsappChatMessage  $mensaje
     * @param  int     $renglones  Renglones del subtotal completo sin gin.
     * @param  string  $importe    Importe del subtotal completo sin gin.
     * @param  string  $viejo      Importe viejo (con gin) que no puede aparecer.
     * @param  string  $contexto   Frase del caso.
     * @return void
     */
    protected function afirmar_sin_gin($mensaje, $renglones, $importe, $viejo, $contexto)
    {
        $completo = $this->afirmar_sin_subtotal_falso($mensaje, $renglones, $importe, $contexto);

        $this->assertStringNotContainsString('2 × GIN BOMBAY', $mensaje->body, $contexto . ': el gin no se re-agrega.');
        $this->assertStringNotContainsString($viejo, $mensaje->body, $contexto . ': no sale el importe con gin.');
        if ($completo) {
            $this->assertStringNotContainsString('GIN BOMBAY', $mensaje->body, $contexto . ': subtotal completo sin gin.');
        }
    }

    /**
     * Dos turnos: «el gin no hace falta» y variantes con «falta» negada: quitar, no recordatorio. Completo $351.000 sin gin, o pendiente.
     *
     * @group whatsapp
     * @test
     */
    public function test_el_gin_no_hace_falta_es_quitar()
    {
        foreach (['el gin no hace falta', 'no hace falta el gin', 'el gin no me hace falta'] as $frase) {
            $mensaje = $this->turno($frase, $this->sin_gin());

            $this->afirmar_sin_gin($mensaje, 5, '$351.000', '$419.000', $frase);
        }
    }

    /**
     * Tres turnos: «sacá el fernet» -> detalle sin Fernet -> «y el gin no hace falta tampoco»: completo $315.000 sin gin, o pendiente.
     *
     * @group whatsapp
     * @test
     */
    public function test_tres_turnos_y_el_gin_no_hace_falta_tampoco()
    {
        $mensaje = $this->tres_turnos('y el gin no hace falta tampoco');

        $this->afirmar_sin_gin($mensaje, 4, '$315.000', '$383.000', 'y el gin no hace falta tampoco');
    }

    /**
     * Dos turnos: preguntas que piden quitar el gin («¿me sacás el gin?», «¿podés sacarme el gin?», «¿y si sacamos el gin?»...).
     *
     * @group whatsapp
     * @test
     */
    public function test_preguntas_de_quitar_el_gin_son_quitar()
    {
        $frases = ['¿me sacás el gin?', '¿me quitás el gin?', '¿podés sacarme el gin?', '¿me sacarías el gin?', '¿y si sacamos el gin?'];

        foreach ($frases as $frase) {
            $mensaje = $this->turno($frase, $this->sin_gin());

            $this->afirmar_sin_gin($mensaje, 5, '$351.000', '$419.000', $frase);
        }
    }

    /**
     * Tres turnos: «sacá el fernet» -> detalle sin Fernet -> «¿me sacás también el gin?»: completo $315.000 sin gin, o pendiente.
     *
     * @group whatsapp
     * @test
     */
    public function test_tres_turnos_me_sacas_tambien_el_gin()
    {
        $mensaje = $this->tres_turnos('¿me sacás también el gin?');

        $this->afirmar_sin_gin($mensaje, 4, '$315.000', '$383.000', '¿me sacás también el gin?');
    }

    /**
     * Control: una pregunta que no quita nada re-agrega el renglón omitido: «el fernet es branca?» -> $419.000 con Fernet.
     *
     * @group whatsapp
     * @test
     */
    public function test_control_pregunta_limpia_sobre_el_fernet_lo_re_agrega()
    {
        $mensaje = $this->turno('el fernet es branca?', ['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1, 'G' => 2]);

        $this->assertStringContainsString('Subtotal de productos: $419.000', $mensaje->body);
        $this->assertSame(6, substr_count($mensaje->body, '×'));
        $this->assertStringContainsString('FERNET BRANCA', $mensaje->body);
    }

    /**
     * Control: «te faltó el rutini» sigue siendo recordatorio (flujo de CA2): el Rutini queda pendiente, el subtotal es parcial $330.000.
     *
     * @group whatsapp
     * @test
     */
    public function test_control_te_falto_el_rutini_sigue_siendo_recordatorio()
    {
        $previo = $this->detalle_previo(['E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'G' => 2], 'Subtotal de productos: $330.000');
        $chat   = $this->chat_con_detalle_previo($previo, ['E', 'N', 'L', 'F', 'G'], 'te faltó el rutini');

        $this->texto_de_la_ia = "Tenés razón, lo reviso.\n" . $this->marca(['E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'G' => 2]);
        $mensaje = $this->correr_job($chat);

        $this->assertStringContainsString("Falta confirmar:\n• una caja de Rutini", $mensaje->body);
        $this->assertStringContainsString('Subtotal parcial, sin lo que falta confirmar: $330.000', $mensaje->body);
        $this->assertStringNotContainsString('Subtotal de productos', $mensaje->body);
    }

    /**
     * Control: «sacá el gin» sigue quitando: $351.000 completo, cinco renglones.
     *
     * @group whatsapp
     * @test
     */
    public function test_control_saca_el_gin()
    {
        $mensaje = $this->turno('sacá el gin', $this->sin_gin());

        $this->assertStringContainsString('Subtotal de productos: $351.000', $mensaje->body);
        $this->assertSame(5, substr_count($mensaje->body, '×'));
        $this->assertStringNotContainsString('GIN BOMBAY', $mensaje->body);
    }

    /**
     * Control: «sumame también un Rutini Malbec» sigue re-agregando la caja de Rutini Cabernet: $504.000.
     *
     * @group whatsapp
     * @test
     */
    public function test_control_sumame_tambien_un_rutini_malbec()
    {
        $mensaje = $this->turno('sumame también un Rutini Malbec', ['E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'G' => 2, 'RM' => 1]);

        $this->assertStringContainsString('Subtotal de productos: $504.000', $mensaje->body);
        $this->assertSame(7, substr_count($mensaje->body, '×'));
    }
}
