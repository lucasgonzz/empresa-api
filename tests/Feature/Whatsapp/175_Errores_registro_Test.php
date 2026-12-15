<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\WhatsappErrorEventHelper;
use App\Models\User;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Models\WhatsappErrorEvent;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Misión errores-whatsapp-resumen — el REGISTRO de errores de WhatsApp (`WhatsappErrorEventHelper::registrar()`).
 *
 * Origen: 261 entrantes de un cliente (Ferretotal) no se guardaron durante dos semanas y nadie se enteró: el webhook
 * capturaba la excepción, la dejaba en el log y contestaba 200. Esta misión agrega la tabla `whatsapp_error_events`
 * y un helper único que todo punto de falla invoca; este archivo prueba el helper solo (agrupación, saneo, dueño),
 * sin pasar por los enganches (esos viven en 175b) ni por los endpoints (175c).
 *
 * Qué protege (PLAN §2.1 y CA3, CA4):
 *  - CA3: una ráfaga del mismo dueño/tipo/teléfono dentro de 10 minutos es UNA fila con `occurrences` en aumento; fuera
 *    de la ventana, con otro teléfono, otro tipo, otro dueño o con la fila resuelta, es una fila nueva; una ocurrencia
 *    nueva sobre una fila ya vista la devuelve a «sin ver».
 *  - CA4: el mensaje no guarda secretos (`api_key=…`, `token: …`), `context` sólo admite la lista blanca de claves y se
 *    corta a 120 caracteres; el mensaje entero se corta a 255.
 *  - El registro NUNCA lanza: un error al registrar un error no puede romper el flujo que ya estaba fallando.
 *
 * 🔴 PHP 7.4: sin `?->`, `match`, `str_contains`, argumentos nombrados.
 */
class Errores_registro_Test extends TestCase
{
    use DatabaseTransactions;

    /** Teléfono del cliente final (el del caso real de Ferretotal). */
    const PHONE = '5493416017501';

    /** @var User Dueño del comercio de prueba. */
    protected $comercio;

    /** @var User Otro comercio, para probar que no se mezclan. */
    protected $otro_comercio;

    protected function setUp(): void
    {
        parent::setUp();

        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio errores registro',
            'company_name' => 'Ferreteria errores registro',
            'email'        => 'errores-registro-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->otro_comercio = User::create([
            'name'         => 'Otro comercio errores registro',
            'company_name' => 'Otra ferreteria errores registro',
            'email'        => 'errores-registro-otro-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);
    }

    protected function tearDown(): void
    {
        // Saca los listeners de falla simulada para que no se filtren a otros tests del mismo proceso.
        if (class_exists(WhatsappErrorEvent::class)) {
            WhatsappErrorEvent::flushEventListeners();
        }
        WhatsappChatMessage::flushEventListeners();

        parent::tearDown();
    }

    /**
     * Arma los datos mínimos de un registro y les pisa lo que pida el test.
     *
     * @param  array  $pisar  Claves a reemplazar.
     * @return array
     */
    protected function datos(array $pisar = [])
    {
        return array_merge([
            'user_id' => $this->comercio->id,
            'type'    => 'envio_fallido',
            'message' => 'Kapso rechazó el envío',
            'phone'   => self::PHONE,
        ], $pisar);
    }

    /**
     * Cantidad de filas de error del comercio de prueba (de todos los tipos).
     *
     * @return int
     */
    protected function filas_del_comercio()
    {
        return WhatsappErrorEvent::where('user_id', $this->comercio->id)->count();
    }

    /**
     * 🔴 CA3. Tres registros del mismo dueño, tipo y teléfono dentro de la ventana son UNA fila con tres ocurrencias,
     * y el texto es el de la última. Una ráfaga de 50 fallas de un chat no puede llenar la pantalla.
     *
     * @group whatsapp
     * @test
     */
    public function agrupa_repetidos_en_diez_minutos()
    {
        WhatsappErrorEventHelper::registrar($this->datos(['message' => 'Primera falla']));
        WhatsappErrorEventHelper::registrar($this->datos(['message' => 'Segunda falla']));
        WhatsappErrorEventHelper::registrar($this->datos(['message' => 'Tercera falla']));

        $this->assertSame(1, $this->filas_del_comercio(), 'Tres fallas iguales seguidas son una sola fila.');

        $fila = WhatsappErrorEvent::where('user_id', $this->comercio->id)->first();
        $this->assertSame(3, (int) $fila->occurrences);
        $this->assertSame('envio_fallido', $fila->type);
        $this->assertSame(self::PHONE, $fila->phone);
        $this->assertStringContainsString('Tercera falla', (string) $fila->message, 'El mensaje es el de la última ocurrencia.');
        $this->assertNotNull($fila->first_occurred_at);
        $this->assertNotNull($fila->last_occurred_at);
        $this->assertNull($fila->seen_at);
        $this->assertNull($fila->resolved_at);

        // A los 9 minutos de la última ocurrencia todavía es la misma ventana.
        $fila->last_occurred_at = now()->subMinutes(9);
        $fila->save();
        WhatsappErrorEventHelper::registrar($this->datos());
        $this->assertSame(1, $this->filas_del_comercio(), 'A los 9 minutos sigue agrupando.');
        $this->assertSame(4, (int) $fila->fresh()->occurrences);
    }

    /**
     * 🔴 CA3. Sin teléfono (un problema de conexión no tiene contacto) el agrupado también funciona: la comparación es
     * null-safe y dos registros sin teléfono son la misma fila.
     *
     * @group whatsapp
     * @test
     */
    public function sin_telefono_tambien_agrupa()
    {
        $datos = $this->datos(['type' => 'conexion_webhook', 'phone' => null, 'message' => 'Firma inválida']);

        WhatsappErrorEventHelper::registrar($datos);
        WhatsappErrorEventHelper::registrar($datos);

        $filas = WhatsappErrorEvent::where('user_id', $this->comercio->id)->where('type', 'conexion_webhook')->get();
        $this->assertCount(1, $filas);
        $this->assertSame(2, (int) $filas[0]->occurrences);
        $this->assertNull($filas[0]->phone);
    }

    /**
     * 🔴 CA3. Fuera de la ventana (11 minutos), con otro teléfono, otro tipo, otro dueño o con la fila ya resuelta, el
     * registro abre una fila nueva.
     *
     * @group whatsapp
     * @test
     */
    public function fuera_de_ventana_otro_telefono_o_resuelto_es_fila_nueva()
    {
        // Fuera de ventana: la última ocurrencia fue hace 11 minutos.
        WhatsappErrorEventHelper::registrar($this->datos());
        WhatsappErrorEvent::where('user_id', $this->comercio->id)->update(['last_occurred_at' => now()->subMinutes(11)]);
        WhatsappErrorEventHelper::registrar($this->datos());

        $this->assertSame(2, $this->filas_del_comercio(), 'A los 11 minutos es una fila nueva.');
        $this->assertSame(
            [1, 1],
            WhatsappErrorEvent::where('user_id', $this->comercio->id)->orderBy('id')->pluck('occurrences')->map(function ($n) {
                return (int) $n;
            })->all()
        );

        // Otro teléfono: fila nueva aunque la ventana esté abierta.
        WhatsappErrorEventHelper::registrar($this->datos(['phone' => '5493416017502']));
        $this->assertSame(3, $this->filas_del_comercio(), 'Otro teléfono es otra fila.');

        // Otro tipo para el mismo teléfono: fila nueva.
        WhatsappErrorEventHelper::registrar($this->datos(['type' => 'entrega_fallida']));
        $this->assertSame(4, $this->filas_del_comercio(), 'Otro tipo es otra fila.');

        // Otro dueño con los mismos datos: fila de ese dueño, no suma a la del primero.
        WhatsappErrorEventHelper::registrar($this->datos(['user_id' => $this->otro_comercio->id]));
        $this->assertSame(1, WhatsappErrorEvent::where('user_id', $this->otro_comercio->id)->count());
        $this->assertSame(4, $this->filas_del_comercio(), 'Lo del otro dueño no entra en el conteo del primero.');

        // Fila resuelta: la ocurrencia siguiente NO la reabre, abre una nueva.
        WhatsappErrorEventHelper::registrar($this->datos(['phone' => '5493416017503']));
        WhatsappErrorEvent::where('user_id', $this->comercio->id)->where('phone', '5493416017503')->update(['resolved_at' => now()]);
        WhatsappErrorEventHelper::registrar($this->datos(['phone' => '5493416017503']));

        $filas = WhatsappErrorEvent::where('user_id', $this->comercio->id)->where('phone', '5493416017503')->orderBy('id')->get();
        $this->assertCount(2, $filas, 'Una fila resuelta no se reabre: la ocurrencia nueva es una fila nueva.');
        $this->assertNotNull($filas[0]->resolved_at);
        $this->assertNull($filas[1]->resolved_at);
        $this->assertSame(1, (int) $filas[1]->occurrences);
    }

    /**
     * 🔴 CA3. Una fila que el dueño ya marcó como vista y que recibe otra ocurrencia vuelve a «sin ver»: si el problema
     * sigue pasando, el número rojo tiene que volver a encenderse.
     *
     * @group whatsapp
     * @test
     */
    public function una_ocurrencia_nueva_vuelve_a_sin_ver()
    {
        WhatsappErrorEventHelper::registrar($this->datos());
        WhatsappErrorEvent::where('user_id', $this->comercio->id)->update(['seen_at' => now()]);
        $this->assertNotNull(WhatsappErrorEvent::where('user_id', $this->comercio->id)->first()->seen_at);

        WhatsappErrorEventHelper::registrar($this->datos(['message' => 'Otra vez']));

        $fila = WhatsappErrorEvent::where('user_id', $this->comercio->id)->first();
        $this->assertSame(1, $this->filas_del_comercio());
        $this->assertSame(2, (int) $fila->occurrences);
        $this->assertNull($fila->seen_at, 'La fila vuelve a «sin ver».');
    }

    /**
     * 🔴 CA4. El mensaje no guarda secretos aunque la excepción los traiga, y `context` sólo conserva las claves de la
     * lista blanca (`direction, event, canal, status, motivo, wamid_length, job, http_status`), cortadas a 120.
     *
     * @group whatsapp
     * @test
     */
    public function sanea_claves_y_contexto()
    {
        WhatsappErrorEventHelper::registrar($this->datos([
            'message' => 'Falló el envío con api_key=SECRETO123 token: tok-abc-777 y authorization: Bearer-XYZ',
            'context' => [
                'direction'     => 'out',
                'canal'         => 'texto',
                'http_status'   => 500,
                'motivo'        => str_repeat('m', 300),
                // Fuera de la lista blanca: no tiene que sobrevivir.
                'kapso_api_key' => 'KAPSO-LEAK-999',
                'webhook_secret' => 'SECRETO-WEBHOOK-888',
                'body'          => 'texto privado del cliente',
                'payload'       => ['message' => ['text' => ['body' => 'otro texto privado']]],
            ],
        ]));

        $fila = WhatsappErrorEvent::where('user_id', $this->comercio->id)->first();
        $this->assertNotNull($fila);

        $this->assertStringNotContainsString('SECRETO123', (string) $fila->message);
        $this->assertStringNotContainsString('tok-abc-777', (string) $fila->message);
        $this->assertStringNotContainsString('Bearer-XYZ', (string) $fila->message);
        $this->assertStringContainsString('[oculto]', (string) $fila->message);

        $contexto = $fila->context;
        $this->assertIsArray($contexto);
        $this->assertSame('out', $contexto['direction']);
        $this->assertSame('texto', $contexto['canal']);
        $this->assertEquals(500, $contexto['http_status']);
        $this->assertSame(120, strlen((string) $contexto['motivo']), 'Cada valor del contexto se corta a 120 caracteres.');
        foreach (['kapso_api_key', 'webhook_secret', 'body', 'payload'] as $clave) {
            $this->assertArrayNotHasKey($clave, $contexto, 'La clave ' . $clave . ' no está en la lista blanca.');
        }

        // Ninguna columna de la fila trae los secretos del contexto.
        $crudo = json_encode($fila->getAttributes());
        $this->assertStringNotContainsString('KAPSO-LEAK-999', $crudo);
        $this->assertStringNotContainsString('SECRETO-WEBHOOK-888', $crudo);
        $this->assertStringNotContainsString('texto privado', $crudo);
    }

    /**
     * CA4. El mensaje cabe en la columna (255) aunque la excepción sea larguísima.
     *
     * @group whatsapp
     * @test
     */
    public function el_mensaje_se_corta_a_255_caracteres()
    {
        WhatsappErrorEventHelper::registrar($this->datos([
            'message'   => 'No se pudo guardar el mensaje',
            'exception' => new \RuntimeException(str_repeat('detalle largo ', 100)),
        ]));

        $fila = WhatsappErrorEvent::where('user_id', $this->comercio->id)->first();
        $this->assertNotNull($fila, 'Un mensaje largo no impide registrar.');
        $this->assertLessThanOrEqual(255, mb_strlen((string) $fila->message));
        $this->assertStringContainsString('No se pudo guardar el mensaje', (string) $fila->message, 'Empieza con el texto en español.');
    }

    /**
     * La excepción original aporta su texto (es lo que el equipo necesita para diagnosticar) y el helper recuerda cuál
     * ya registró, para que el catch general del webhook no la registre dos veces. La marca se vacía al consultarla.
     *
     * @group whatsapp
     * @test
     */
    public function la_excepcion_aporta_su_texto_y_queda_marcada_como_registrada()
    {
        $excepcion = new \RuntimeException("SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'wa_message_id'");
        $otra = new \RuntimeException('otra excepción que nadie registró');

        WhatsappErrorEventHelper::registrar($this->datos([
            'type'      => 'mensaje_no_guardado',
            'message'   => 'No se pudo guardar el mensaje entrante',
            'exception' => $excepcion,
        ]));

        $fila = WhatsappErrorEvent::where('user_id', $this->comercio->id)->first();
        $this->assertStringContainsString('SQLSTATE[22001]', (string) $fila->message);

        $this->assertFalse(WhatsappErrorEventHelper::fue_registrada($otra), 'Una excepción que no se registró no figura.');
        $this->assertTrue(WhatsappErrorEventHelper::fue_registrada($excepcion), 'La registrada figura la primera vez.');
        $this->assertFalse(WhatsappErrorEventHelper::fue_registrada($excepcion), 'La marca se vacía al consultarla.');
    }

    /**
     * Un tipo que no está en la lista fija no se registra (y no rompe).
     *
     * @group whatsapp
     * @test
     */
    public function un_tipo_desconocido_no_se_registra()
    {
        WhatsappErrorEventHelper::registrar($this->datos(['type' => 'tipo_inventado']));

        $this->assertSame(0, $this->filas_del_comercio());
    }

    /**
     * El dueño se resuelve por `chat_id` o por `message_id` cuando no viene `user_id`, y un teléfono sin chat se
     * completa buscando el chat del dueño. El teléfono se guarda normalizado (sólo dígitos).
     *
     * @group whatsapp
     * @test
     */
    public function resuelve_el_dueno_por_chat_o_mensaje_y_completa_el_chat_por_telefono()
    {
        $chat = WhatsappChat::create([
            'user_id'      => $this->comercio->id,
            'phone'        => self::PHONE,
            'unread_count' => 0,
        ]);
        $mensaje = WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => 'out',
            'source'           => 'manual',
            'body'             => 'hola',
        ]);

        // Por chat.
        WhatsappErrorEventHelper::registrar([
            'chat_id' => $chat->id,
            'type'    => 'envio_fallido',
            'message' => 'Falló por chat',
        ]);
        $por_chat = WhatsappErrorEvent::where('message', 'like', '%Falló por chat%')->first();
        $this->assertNotNull($por_chat);
        $this->assertSame((int) $this->comercio->id, (int) $por_chat->user_id);
        $this->assertSame((int) $chat->id, (int) $por_chat->whatsapp_chat_id);

        // Por mensaje (otro tipo para no agrupar con el anterior).
        WhatsappErrorEventHelper::registrar([
            'message_id' => $mensaje->id,
            'type'       => 'entrega_fallida',
            'message'    => 'Falló por mensaje',
        ]);
        $por_mensaje = WhatsappErrorEvent::where('message', 'like', '%Falló por mensaje%')->first();
        $this->assertNotNull($por_mensaje);
        $this->assertSame((int) $this->comercio->id, (int) $por_mensaje->user_id);
        $this->assertSame((int) $chat->id, (int) $por_mensaje->whatsapp_chat_id);

        // Por teléfono: con formato libre, se normaliza y se completa el chat del dueño.
        WhatsappErrorEventHelper::registrar([
            'user_id' => $this->comercio->id,
            'type'    => 'adjunto_no_descargado',
            'message' => 'Falló por teléfono',
            'phone'   => '+54 9 341 601-7501',
        ]);
        $por_telefono = WhatsappErrorEvent::where('message', 'like', '%Falló por teléfono%')->first();
        $this->assertNotNull($por_telefono);
        $this->assertSame(self::PHONE, $por_telefono->phone, 'El teléfono se guarda sólo con dígitos.');
        $this->assertSame((int) $chat->id, (int) $por_telefono->whatsapp_chat_id, 'El chat se completa buscando por dueño y teléfono.');
    }

    /**
     * 🔴 CA2 (a nivel helper). El registro NUNCA rompe a quien lo llama: si guardar la fila de error falla, la llamada
     * vuelve normal y no queda ninguna fila.
     *
     * @group whatsapp
     * @test
     */
    public function registrar_nunca_lanza_aunque_falle_guardar_la_fila()
    {
        WhatsappErrorEvent::creating(function () {
            throw new \RuntimeException('falla simulada al guardar el error');
        });

        $fallo = null;
        try {
            WhatsappErrorEventHelper::registrar($this->datos());
        } catch (\Throwable $e) {
            $fallo = $e;
        }

        $this->assertNull($fallo, 'registrar() no puede lanzar.');
        WhatsappErrorEvent::flushEventListeners();
        $this->assertSame(0, $this->filas_del_comercio());
    }

    /**
     * `type_label` (accesor del modelo) devuelve la etiqueta en español de cada uno de los seis tipos.
     *
     * @group whatsapp
     * @test
     */
    public function cada_tipo_tiene_su_etiqueta_en_castellano()
    {
        $esperadas = [
            'mensaje_no_guardado'   => 'Mensajes que no se guardaron',
            'envio_fallido'         => 'Mensajes que no se pudieron enviar',
            'entrega_fallida'       => 'Mensajes que WhatsApp no entregó',
            'agente_fallo'          => 'Respuestas del agente que fallaron',
            'adjunto_no_descargado' => 'Adjuntos que no se pudieron bajar',
            'conexion_webhook'      => 'Problemas de conexión con WhatsApp',
        ];

        foreach ($esperadas as $tipo => $etiqueta) {
            WhatsappErrorEventHelper::registrar($this->datos(['type' => $tipo, 'phone' => null, 'message' => 'x']));
            $fila = WhatsappErrorEvent::where('user_id', $this->comercio->id)->where('type', $tipo)->first();
            $this->assertNotNull($fila, 'Se registra el tipo ' . $tipo);
            $this->assertSame($etiqueta, $fila->type_label);
        }
    }
}
