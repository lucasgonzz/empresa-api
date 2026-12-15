<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\ApiUrlHelper;
use App\Http\Controllers\Helpers\ConsultasSistemaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PedidosCortosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PedidosDeImagenIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageImagen;
use App\Models\IaImagenPedido;
use App\Models\OnlineConfiguration;
use App\Models\SupportMessage;
use App\Models\SupportMessageAttachment;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use App\Services\AsistenteIa\HerramientasDeLaApp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261215 (A7, U6; R7, R8 y R15) — el logo del negocio como referencia, la foto de perfil de WhatsApp y el último
 * movimiento de una cuenta corriente.
 *
 * 🔴 R7, EL CASO REAL (Truvari, conv 164, msgs 1232–1245): «agarrá el logo de Truvari de la tienda online». El asistente dijo que lo tomaba y la
 * imagen salió sin el logo: `pedir_imagen` sólo acepta una foto de la charla (`imagen_id`) o la de un artículo (`articulo_id`); el logo del
 * negocio (`online_configurations.logo_url`, respaldo `users.image_url`) no se podía usar y el modelo no tenía cómo saberlo.
 *
 * 🔴 R8 (msgs 1246–1247, 👎): «ponete esta imagen en foto de perfil de WhatsApp». El asistente contestó «Ajustes → tu foto de perfil»: eso cambia la
 * foto del teléfono de Fernando, no la del asistente. No hay herramienta para cambiarla; lo que sí se puede es pasarle el pedido a soporte con la
 * imagen (`pedir_ayuda_a_soporte` no adjuntaba imágenes).
 *
 * 🔴 R15 (San Cayetano, conv 108, msg 284): «el último movimiento es del 23/10» con ventas hasta el 11/12. El modelo consultó con `tipo: haber`
 * (sólo pagos) y llamó «último movimiento» al primero de la lista.
 *
 * Lo que fija este archivo (CA22–CA26 del PLAN):
 *  - CA22  `pedir_imagen` con `usar_logo` toma el logo de la tienda, o el de la empresa, o es un error sin pedido;
 *  - CA23  si el mensaje nombra el logo y la llamada no dice nada, no se gasta una generación: se ofrece `usar_logo`; un logo en un dominio ajeno
 *          no se descarga;
 *  - CA24  la nota de la foto de perfil de WhatsApp (y no para «generame una imagen para el perfil»);
 *  - CA25  `pedir_ayuda_a_soporte` con `imagen_id` adjunta la foto de la misma charla;
 *  - CA26  la cuenta corriente trae SIEMPRE `ultimo_movimiento` y `ultimo_pago`, sin los filtros y sin mezclar monedas.
 *
 * Los archivos se escriben en el disco falso y en `storage/app/public` (el logo vive ahí) y se borran al terminar. Nada sale a la red. PHP 7.4.
 *
 * @group chat-ia
 */
class A7_Logo_perfil_y_ultimo_movimiento_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** @var array<int, string> Rutas absolutas de los logos que este test escribió en storage/app/public. */
    protected $archivos_a_borrar = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        Storage::fake('local');
        Storage::fake('public');

        // La conexión con el admin: sin ella el pedido de imagen nace `no_disponible` y no guarda la referencia.
        config([
            'services.admin_api.url'         => 'https://admin.a7.test',
            'services.admin_api.client_uuid' => 'uuid-del-cliente-a7',
            'services.admin_api.inbound_key' => 'clave-inbound-a7',
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->archivos_a_borrar as $ruta) {
            @unlink($ruta);
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * Un PNG distinto por (ancho, alto): el hash de cada uno es distinto.
     *
     * @param  int  $ancho
     * @param  int  $alto
     * @return string  El binario.
     */
    protected function png($ancho, $alto)
    {
        // El archivo falso vive mientras la variable viva: se lee antes de soltarlo.
        $archivo = UploadedFile::fake()->image('logo.png', $ancho, $alto);

        return file_get_contents($archivo->getRealPath());
    }

    /**
     * Escribe un logo en `storage/app/public` y devuelve lo que guardaría el sistema en la base (la URL de esta instalación).
     *
     * @param  string  $binario
     * @return string
     */
    protected function logo_en_el_almacenamiento($binario)
    {
        $nombre = 'a7-logo-' . uniqid() . '.png';
        $ruta   = storage_path('app/public/' . $nombre);

        file_put_contents($ruta, $binario);

        $this->archivos_a_borrar[] = $ruta;

        return ApiUrlHelper::storage($nombre);
    }

    /**
     * El logo de la tienda (`online_configurations.logo_url`).
     *
     * @param  string  $url
     * @return void
     */
    protected function logo_de_la_tienda($url)
    {
        OnlineConfiguration::updateOrCreate(['user_id' => $this->dueno->id], ['logo_url' => $url]);
    }

    /**
     * El logo de la empresa (`users.image_url`).
     *
     * @param  string  $url
     * @return void
     */
    protected function logo_de_la_empresa($url)
    {
        User::where('id', $this->dueno->id)->update(['image_url' => $url]);
        $this->dueno = User::find($this->dueno->id);
    }

    /**
     * La conversación de la app con el pedido de la persona y el mensaje del asistente que va a mostrar la imagen.
     *
     * @param  string  $pedido
     * @return AiMessage  El mensaje del asistente.
     */
    protected function mensaje_de_la_app($pedido)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo', 'canal' => 'app']);

        return AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true, 'canal' => 'app']);
    }

    /**
     * @return int
     */
    protected function pedidos_de_imagen()
    {
        return IaImagenPedido::where('user_id', $this->dueno->id)->count();
    }

    // ---------------------------------------------------------------------
    // CA22 y CA23: el logo
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA22: `pedir_imagen` con `usar_logo` crea el pedido con `referencia_sha256` igual al hash del logo de la TIENDA.
     *
     * @test
     */
    public function ca22_usar_logo_toma_el_logo_de_la_tienda()
    {
        $de_la_tienda = $this->png(64, 64);

        $this->logo_de_la_tienda($this->logo_en_el_almacenamiento($de_la_tienda));
        $this->logo_de_la_empresa($this->logo_en_el_almacenamiento($this->png(32, 32)));

        $mensaje = $this->mensaje_de_la_app('haceme una placa con el logo');

        $r = PedidosDeImagenIaHelper::pedir($this->dueno->id, $mensaje, ['prompt' => 'Una placa de descuentos con el logo', 'tamano' => 'cuadrada', 'usar_logo' => true]);

        $this->assertNotNull($r['pedido'], json_encode($r['texto'], JSON_UNESCAPED_UNICODE));
        $this->assertSame(hash('sha256', $de_la_tienda), $r['pedido']->referencia_sha256);
        $this->assertNotNull($r['pedido']->referencia_path);
        $this->assertStringContainsString('logo', mb_strtolower($r['texto']), 'La respuesta dice que se usó el logo.');
    }

    /**
     * 🔴 CA22: sin logo de la tienda se usa el de la empresa.
     *
     * @test
     */
    public function ca22_sin_logo_de_la_tienda_usa_el_de_la_empresa()
    {
        $de_la_empresa = $this->png(48, 48);

        $this->logo_de_la_empresa($this->logo_en_el_almacenamiento($de_la_empresa));

        $mensaje = $this->mensaje_de_la_app('haceme una placa con el logo');

        $r = PedidosDeImagenIaHelper::pedir($this->dueno->id, $mensaje, ['prompt' => 'Una placa con el logo', 'tamano' => 'cuadrada', 'usar_logo' => true]);

        $this->assertNotNull($r['pedido']);
        $this->assertSame(hash('sha256', $de_la_empresa), $r['pedido']->referencia_sha256);
    }

    /**
     * 🔴 CA22: sin ningún logo es un error que lo dice y pide la imagen; no se crea ningún pedido.
     *
     * @test
     */
    public function ca22_sin_ningun_logo_es_un_error_y_no_crea_pedidos()
    {
        $mensaje = $this->mensaje_de_la_app('haceme una placa con el logo');

        $r = PedidosDeImagenIaHelper::pedir($this->dueno->id, $mensaje, ['prompt' => 'Una placa con el logo', 'tamano' => 'cuadrada', 'usar_logo' => true]);

        $this->assertNull($r['pedido']);
        $this->assertTrue($r['es_error']);
        $this->assertStringContainsString('logo', mb_strtolower($r['texto']));
        $this->assertStringContainsString('imagen', mb_strtolower($r['texto']), 'Pide que mande la imagen.');
        $this->assertSame(0, $this->pedidos_de_imagen());
    }

    /**
     * CA22: `usar_logo` es excluyente con `imagen_id` y con `articulo_id`.
     *
     * @test
     */
    public function ca22_usar_logo_es_excluyente_con_las_otras_referencias()
    {
        $this->logo_de_la_tienda($this->logo_en_el_almacenamiento($this->png(64, 64)));

        $mensaje = $this->mensaje_de_la_app('haceme una placa con el logo');

        $r = PedidosDeImagenIaHelper::pedir($this->dueno->id, $mensaje, ['prompt' => 'Una placa', 'tamano' => 'cuadrada', 'usar_logo' => true, 'articulo_id' => 12345]);

        $this->assertNull($r['pedido']);
        $this->assertTrue($r['es_error']);
        $this->assertSame(0, $this->pedidos_de_imagen());
    }

    /**
     * 🔴 CA23: «Agarrá el logo de Truvari de la tienda» + una llamada SIN referencia y SIN la clave `usar_logo` → 0 pedidos y la respuesta
     * ofrece `usar_logo`; repetida con `usar_logo: false` crea 1 pedido sin referencia.
     *
     * @test
     */
    public function ca23_si_el_mensaje_nombra_el_logo_no_se_adivina()
    {
        $this->logo_de_la_tienda($this->logo_en_el_almacenamiento($this->png(64, 64)));

        $mensaje = $this->mensaje_de_la_app('Agarrá el logo de Truvari de la tienda');

        $r = PedidosDeImagenIaHelper::pedir($this->dueno->id, $mensaje, ['prompt' => 'Una placa con el logo de Truvari', 'tamano' => 'cuadrada']);

        $this->assertNull($r['pedido']);
        $this->assertSame(0, $this->pedidos_de_imagen(), 'No se gasta una generación.');
        $this->assertStringContainsString('usar_logo', $r['texto']);
        $this->assertStringContainsString('false', $r['texto'], 'Dice que repita con usar_logo true o false.');

        $de_nuevo = PedidosDeImagenIaHelper::pedir($this->dueno->id, $mensaje, ['prompt' => 'Una placa con un logo nuevo', 'tamano' => 'cuadrada', 'usar_logo' => false]);

        $this->assertNotNull($de_nuevo['pedido']);
        $this->assertNull($de_nuevo['pedido']->referencia_path, 'Sin referencia.');
        $this->assertNull($de_nuevo['pedido']->referencia_sha256);
        $this->assertSame(1, $this->pedidos_de_imagen());
    }

    /**
     * CA23 (lo que no cambia): si el mensaje no nombra el logo, o la llamada ya trae una referencia, el pedido sale como siempre.
     *
     * @test
     */
    public function ca23_sin_la_palabra_logo_o_con_otra_referencia_el_pedido_sale_normal()
    {
        $this->logo_de_la_tienda($this->logo_en_el_almacenamiento($this->png(64, 64)));

        $sin_logo = $this->mensaje_de_la_app('Haceme una placa de ofertas de la semana');

        $this->assertNotNull(PedidosDeImagenIaHelper::pedir($this->dueno->id, $sin_logo, ['prompt' => 'Una placa de ofertas', 'tamano' => 'cuadrada'])['pedido']);

        $con_logo = $this->mensaje_de_la_app('Poné el logo en la placa');

        $con_otra = PedidosDeImagenIaHelper::pedir($this->dueno->id, $con_logo, ['prompt' => 'Una placa', 'tamano' => 'cuadrada', 'articulo_id' => 99999999]);

        $this->assertNull($con_otra['pedido'], 'Un artículo que no existe sigue siendo su propio error.');
        $this->assertStringNotContainsString('usar_logo', $con_otra['texto']);
    }

    /**
     * 🔴 CA23: un logo guardado con una URL de OTRO dominio no se descarga: el pedido es un error y no sale ninguna llamada de red.
     *
     * @test
     */
    public function ca23_un_logo_de_un_dominio_ajeno_no_se_descarga()
    {
        Http::fake();

        $this->logo_de_la_tienda('https://dominio-ajeno.test/logo.png');
        $this->logo_de_la_empresa('https://otro-dominio-ajeno.test/logo.png');

        $mensaje = $this->mensaje_de_la_app('haceme una placa con el logo');

        $r = PedidosDeImagenIaHelper::pedir($this->dueno->id, $mensaje, ['prompt' => 'Una placa con el logo', 'tamano' => 'cuadrada', 'usar_logo' => true]);

        $this->assertNull($r['pedido']);
        $this->assertTrue($r['es_error']);
        $this->assertSame(0, $this->pedidos_de_imagen());

        Http::assertNothingSent();
    }

    /**
     * `usar_logo` está al final del esquema de `pedir_imagen`, en la app y en WhatsApp.
     *
     * @test
     */
    public function el_esquema_de_pedir_imagen_trae_usar_logo_al_final()
    {
        $app = null;

        foreach (HerramientasDeLaApp::definiciones(false) as $definicion) {
            if ($definicion['name'] === 'pedir_imagen') {
                $app = $definicion;
            }
        }

        $this->assertSame('usar_logo', array_slice(array_keys($app['input_schema']['properties']), -1)[0]);
        $this->assertSame('boolean', $app['input_schema']['properties']['usar_logo']['type']);

        $whatsapp = HerramientasDeLaApp::definicion_de_pedir_imagen_por_whatsapp();

        $this->assertArrayHasKey('usar_logo', $whatsapp['input_schema']['properties']);
    }

    // ---------------------------------------------------------------------
    // CA24: la foto de perfil de WhatsApp
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array<int, mixed>>
     */
    public function pedidos_de_foto_de_perfil()
    {
        return [
            'el de 1246'                       => ['Ponete esta imagen en foto de perfil de WhatsApp', true],
            'cambiá tu foto de perfil'         => ['cambiá tu foto de perfil por esta imagen', true],
            'poné la imagen de perfil'         => ['poné esta foto como imagen de perfil', true],
            'generar la imagen (1232)'         => ['Generame una imagen para el perfil', false],
            'una placa'                        => ['haceme una placa de ofertas', false],
            'foto de perfil sin verbo de poner' => ['cuál es mi foto de perfil', false],
        ];
    }

    /**
     * 🔴 CA24: «Ponete esta imagen en foto de perfil de WhatsApp» lleva la nota (no hay herramienta, la pone el equipo de ComercioCity, no
     * mandar a Ajustes, ofrecer `pedir_ayuda_a_soporte` con la imagen); «Generame una imagen para el perfil» no.
     *
     * @dataProvider pedidos_de_foto_de_perfil
     * @test
     */
    public function ca24_la_nota_de_la_foto_de_perfil($pedido, $lleva_nota)
    {
        list($conversation, $assistant) = $this->vuelta($pedido);

        $nota = PedidosCortosIaHelper::nota_de_foto_de_perfil($conversation, $assistant);

        if (!$lleva_nota) {
            $this->assertNull($nota, $pedido);

            return;
        }

        $this->assertNotNull($nota, $pedido);
        $this->assertStringContainsString('pedir_ayuda_a_soporte', $nota);
        $this->assertStringContainsString('ComercioCity', $nota);
        $this->assertStringContainsString('Ajustes', $nota, 'Le dice que NO mande a Ajustes.');
    }

    /**
     * CA24 (de punta a punta): la nota viaja pegada al mensaje de la persona en la llamada al modelo.
     *
     * @test
     */
    public function ca24_la_nota_viaja_al_modelo()
    {
        config([
            'services.deepseek.api_key' => 'clave-deepseek-de-prueba-a7', 'services.deepseek.model' => 'deepseek-general-a7',
            'services.deepseek.model_agil' => 'deepseek-flash-a7', 'services.deepseek.model_profundo' => 'deepseek-pro-a7', 'services.deepseek.model_vision' => 'deepseek-vision-a7',
        ]);

        User::where('id', $this->dueno->id)->update(['agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'agil', 'agente_confianza' => 'cauteloso']);
        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        Http::fake([
            'api.deepseek.com/*' => Http::response(['model' => 'x', 'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Esa foto la pone el equipo de ComercioCity. ¿Les paso el pedido?']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]], 200),
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);

        list($conversation, $assistant) = $this->vuelta('Ponete esta imagen en foto de perfil de WhatsApp', null, null);

        (new AsistenteIaService())->responder($conversation, $assistant);

        $enviados = [];

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $enviados[] = json_decode($par[0]->body(), true);
            }
        }

        $this->assertNotEmpty($enviados);

        $ultimo = $enviados[0]['messages'][count($enviados[0]['messages']) - 1];

        $this->assertStringContainsString('pedir_ayuda_a_soporte', is_string($ultimo['content']) ? $ultimo['content'] : json_encode($ultimo['content'], JSON_UNESCAPED_UNICODE));
    }

    // ---------------------------------------------------------------------
    // CA25: soporte con la imagen
    // ---------------------------------------------------------------------

    /**
     * Una foto que la persona mandó en una conversación (el archivo en el disco local y la fila de la imagen).
     *
     * @param  AiConversation  $conversation
     * @return AiMessageImagen
     */
    protected function foto_de_la_charla(AiConversation $conversation)
    {
        $binario = $this->png(40, 40);

        $mensaje = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'esta es la imagen', 'estado' => 'listo']);

        Storage::disk('local')->put('fotos/a7-' . $mensaje->id . '.png', $binario);

        return AiMessageImagen::create([
            'ai_message_id' => $mensaje->id, 'user_id' => $this->dueno->id, 'orden' => 1,
            'path' => 'fotos/a7-' . $mensaje->id . '.png', 'mime' => 'image/png', 'bytes' => strlen($binario),
        ]);
    }

    /**
     * 🔴 CA25: `pedir_ayuda_a_soporte` con el `imagen_id` de una foto de la charla crea 1 adjunto con el archivo en disco (en
     * `support_messages/<ticket>/`) y el pedido sale con la imagen.
     *
     * @test
     */
    public function ca25_el_pedido_a_soporte_lleva_la_imagen_de_la_charla()
    {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        list($conversation, $assistant) = $this->vuelta('Ponete esta imagen en foto de perfil de WhatsApp');

        $foto = $this->foto_de_la_charla($conversation);

        $r = $this->herramienta($conversation, $assistant, 'pedir_ayuda_a_soporte', [
            'detalle'   => 'Fernando quiere que la imagen que mandó sea la foto de perfil de WhatsApp del asistente; no tengo cómo cambiarla.',
            'imagen_id' => $foto->id,
        ]);

        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('imagen', mb_strtolower($r['nota']));

        $mensaje = SupportMessage::where('support_ticket_id', $r['ticket']['id'])->orderBy('id', 'DESC')->first();

        $adjuntos = SupportMessageAttachment::where('support_message_id', $mensaje->id)->get();

        $this->assertCount(1, $adjuntos);
        $this->assertSame('public', $adjuntos[0]->disk);
        $this->assertStringStartsWith('support_messages/' . $r['ticket']['id'] . '/', $adjuntos[0]->path);
        $this->assertSame('image/png', $adjuntos[0]->mime);
        Storage::disk('public')->assertExists($adjuntos[0]->path);
        $this->assertGreaterThan(0, (int) $adjuntos[0]->size);
    }

    /**
     * 🔴 CA25: con la imagen de OTRA conversación hay 0 adjuntos, el pedido sale igual y la nota dice que fue sin imagen.
     *
     * @test
     */
    public function ca25_una_imagen_de_otra_conversacion_no_se_adjunta_pero_el_pedido_sale()
    {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        $otra = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);
        $foto_de_otra = $this->foto_de_la_charla($otra);

        list($conversation, $assistant) = $this->vuelta('Ponete esta imagen en foto de perfil de WhatsApp');

        $r = $this->herramienta($conversation, $assistant, 'pedir_ayuda_a_soporte', [
            'detalle'   => 'Fernando quiere cambiar la foto de perfil de WhatsApp del asistente.',
            'imagen_id' => $foto_de_otra->id,
        ]);

        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE), 'El pedido sale igual.');
        $this->assertStringContainsString('sin imagen', mb_strtolower($r['nota']));

        $mensaje = SupportMessage::where('support_ticket_id', $r['ticket']['id'])->orderBy('id', 'DESC')->first();

        $this->assertSame(0, SupportMessageAttachment::where('support_message_id', $mensaje->id)->count());
    }

    /**
     * `imagen_id` está al final del esquema de `pedir_ayuda_a_soporte`, opcional.
     *
     * @test
     */
    public function el_esquema_de_soporte_trae_imagen_id_al_final_y_opcional()
    {
        $definicion = null;

        foreach (HerramientasDeCarga::definiciones(true) as $candidata) {
            if ($candidata['name'] === 'pedir_ayuda_a_soporte') {
                $definicion = $candidata;
            }
        }

        $this->assertNotNull($definicion);
        $this->assertSame('imagen_id', array_slice(array_keys($definicion['input_schema']['properties']), -1)[0]);
        $this->assertSame(['detalle'], $definicion['input_schema']['required']);
    }

    // ---------------------------------------------------------------------
    // CA26: último movimiento y último pago
    // ---------------------------------------------------------------------

    /**
     * Una cuenta corriente del cliente.
     *
     * @param  int  $cliente_id
     * @param  int  $moneda_id
     * @return int
     */
    protected function cuenta($cliente_id, $moneda_id)
    {
        return (int) DB::table('credit_accounts')->insertGetId([
            'model_name' => 'client', 'model_id' => $cliente_id, 'moneda_id' => $moneda_id, 'user_id' => $this->dueno->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Un movimiento de la cuenta corriente.
     *
     * @param  int  $cliente_id
     * @param  int  $cuenta_id
     * @param  int  $moneda_id
     * @param  string  $cuando
     * @param  string  $lado  debe | haber
     * @param  float  $importe
     * @param  string  $detalle
     * @return void
     */
    protected function movimiento($cliente_id, $cuenta_id, $moneda_id, $cuando, $lado, $importe, $detalle)
    {
        DB::table('current_acounts')->insert([
            'status' => $lado === 'debe' ? 'sin_pagar' : 'pago_from_client', 'detalle' => $detalle, 'credit_account_id' => $cuenta_id,
            'client_id' => $cliente_id, 'user_id' => $this->dueno->id, 'moneda_id' => $moneda_id, $lado => $importe,
            'created_at' => $cuando, 'updated_at' => $cuando,
        ]);
    }

    /**
     * Un cliente con la cuenta en pesos y la de dólares.
     *
     * @param  string  $nombre
     * @return array{0: int, 1: int, 2: int}  cliente, cuenta en pesos, cuenta en dólares
     */
    protected function cliente_con_dos_cuentas($nombre)
    {
        $cliente = (int) DB::table('clients')->insertGetId(['name' => $nombre, 'user_id' => $this->dueno->id, 'created_at' => now(), 'updated_at' => now()]);

        return [$cliente, $this->cuenta($cliente, 1), $this->cuenta($cliente, 2)];
    }

    /**
     * 🔴 CA26: un cliente con un pago el 23/10 y una venta el 11/12, consultado con `tipo: haber`: `ultimo_movimiento` es el del 11/12 y
     * `ultimo_pago` el del 23/10. Un movimiento en dólares (el 15/12) no se mezcla con la respuesta en pesos; los dos van al final de la
     * respuesta.
     *
     * @test
     */
    public function ca26_el_ultimo_movimiento_y_el_ultimo_pago_sin_los_filtros()
    {
        list($cliente, $pesos, $dolares) = $this->cliente_con_dos_cuentas('GERARDO FLORES A7');

        $this->movimiento($cliente, $pesos, 1, '2026-10-23 10:00:00', 'haber', 400, 'Pago A7');
        $this->movimiento($cliente, $pesos, 1, '2026-12-11 12:30:00', 'debe', 2500, 'Venta A7');
        $this->movimiento($cliente, $dolares, 2, '2026-12-15 09:00:00', 'debe', 30, 'Venta en dólares A7');

        $r = ConsultasSistemaIaHelper::movimientos_de_cuenta_corriente_detalle($this->dueno->id, $cliente, 'haber');

        $this->assertSame(1, $r['movimientos_encontrados'], 'Con tipo haber la lista trae sólo el pago.');

        $this->assertSame('11/12/2026', substr($r['ultimo_movimiento']['fecha'], 0, 10), 'El último movimiento NO es el pago: es la venta.');
        $this->assertSame('Venta A7', $r['ultimo_movimiento']['detalle']);
        $this->assertEquals(2500, $r['ultimo_movimiento']['debe']);
        $this->assertEquals(0, $r['ultimo_movimiento']['haber']);

        $this->assertSame('23/10/2026', substr($r['ultimo_pago']['fecha'], 0, 10));
        $this->assertSame('Pago A7', $r['ultimo_pago']['detalle']);
        $this->assertEquals(400, $r['ultimo_pago']['haber']);

        $this->assertSame(['ultimo_movimiento', 'ultimo_pago'], array_slice(array_keys($r), -2), 'Al final de la respuesta.');

        // Las cuentas en dólares son otra respuesta: ahí el último movimiento es el del 15/12.
        $en_dolares = ConsultasSistemaIaHelper::movimientos_de_cuenta_corriente_detalle($this->dueno->id, $cliente, 'todos', null, null, 'mas_nuevos', 1, 0, $dolares);

        $this->assertSame('15/12/2026', substr($en_dolares['ultimo_movimiento']['fecha'], 0, 10));
        $this->assertNull($en_dolares['ultimo_pago'], 'La cuenta en dólares no tiene pagos.');
    }

    /**
     * 🔴 CA26: sin pagos, `ultimo_pago` es null (la clave está); el rango de fechas o la página no lo mueven.
     *
     * @test
     */
    public function ca26_sin_pagos_el_ultimo_pago_es_null_y_los_filtros_no_lo_mueven()
    {
        list($cliente, $pesos) = $this->cliente_con_dos_cuentas('CLIENTE SIN PAGOS A7');

        $this->movimiento($cliente, $pesos, 1, '2026-11-06 09:15:00', 'debe', 1000, 'Venta vieja A7');
        $this->movimiento($cliente, $pesos, 1, '2026-12-10 11:30:00', 'debe', 2500, 'Venta nueva A7');

        $r = ConsultasSistemaIaHelper::movimientos_de_cuenta_corriente_detalle($this->dueno->id, $cliente, 'todos', '2026-11-01', '2026-11-30');

        $this->assertSame(1, $r['movimientos_encontrados']);
        $this->assertArrayHasKey('ultimo_pago', $r);
        $this->assertNull($r['ultimo_pago']);
        $this->assertSame('10/12/2026', substr($r['ultimo_movimiento']['fecha'], 0, 10), 'Sin el filtro de fechas: el último de la cuenta.');
    }

    /**
     * La descripción de la herramienta aclara que el primero de una lista filtrada por haber es el último PAGO y no el último movimiento.
     *
     * @test
     */
    public function la_descripcion_distingue_el_ultimo_pago_del_ultimo_movimiento()
    {
        $descripcion = '';

        foreach ((new AsistenteIaService())->herramientas_de_lectura() as $herramienta) {
            if ($herramienta['name'] === 'consultar_movimientos_de_cuenta_corriente') {
                $descripcion = $herramienta['description'];
            }
        }

        $this->assertStringContainsString('ultimo_movimiento', $descripcion);
        $this->assertStringContainsString('ultimo_pago', $descripcion);
    }
}
