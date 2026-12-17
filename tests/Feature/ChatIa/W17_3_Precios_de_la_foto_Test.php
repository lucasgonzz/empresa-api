<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\TranscripcionDeFotosIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\AiMessageImagen;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261217, unidad A3 (W1): leer los precios de la foto cuando la persona quiere usarlos.
 *
 * Caso real: un dueño mandó la foto de una factura de proveedor y pidió dar de alta los productos nuevos y actualizar
 * los precios con la columna de precio unitario. El asistente dijo «no veo los precios en la imagen»: la
 * transcripción de comprobantes tiene prohibido anotar montos (para que nadie tome un número leído por el chat como
 * dato de una COMPRA, que lee el escaneo) y la lista sin datos fiscales no tiene columna de precio.
 *
 * Lo que se pide: cuando la persona quiere esos precios para altas o costos, se hace una lectura distinta, con
 * precios; en los demás casos la lectura es la de siempre (byte a byte). Y como un número leído de una foto puede
 * estar mal, un costo que la persona no escribió nunca se ejecuta solo, ni en el modo «directo».
 *
 * Todo el HTTP está simulado: estos tests NO prueban que el modelo lea bien los números, sólo el cableado.
 * CA13 (la compra con factura queda como está) y la segunda mitad de CA14 (el costo que la persona escribió se
 * ejecuta como hoy) son de no regresión.
 *
 * @group w17
 */
class W17_3_Precios_de_la_foto_Test extends EmpresaTestCase
{
    /** sha1 de PROMPT_DE_TRANSCRIPCION en d157c9917 (la base de la misión). Tiene que seguir siendo el mismo. */
    const SHA1_DEL_PROMPT_NORMAL = '0855c90714fd77ff8c8f123fbf11995aaa291fc1';

    /** Lo que «lee» el modelo con visión cuando la lectura es la normal (comprobante sin importes). */
    const LECTURA_NORMAL = 'Factura A de Distribuidora Ficticia SA, CUIT 30-00000000-0, del 10/12/2026.';

    /** Lo que «lee» el modelo con visión cuando la lectura es con precios. */
    const LECTURA_CON_PRECIOS = "Factura A de Distribuidora Ficticia SA, CUIT 30-00000000-0.\nRenglón 1 | 12 | Malbec Reserva 750 cc | código: 7790001 | precio unitario: 16.900,00";

    /** @var \App\Models\User */
    protected $dueno;

    /** @var string El modo en que contestan las lecturas con precios del fake: 'ok', 'error' o 'cortada'. */
    protected $lectura_con_precios = 'ok';

    /** @var array Lo que va contestando el modelo del turno, vuelta por vuelta (el último se repite). */
    protected $vueltas_del_turno = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-w17-3',
            'services.deepseek.model'          => 'deepseek-general-w17',
            'services.deepseek.model_agil'     => 'deepseek-flash-w17',
            'services.deepseek.model_profundo' => 'deepseek-pro-w17',
        ]);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();
        $this->dueno->forceFill(['agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'profundo', 'agente_confianza' => 'cauteloso'])->save();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'agentes_ia']);
        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');

        $this->actingAs($this->dueno, 'web');

        $test = $this;

        Http::fake([
            'api.deepseek.com/*' => function ($request) use ($test) {
                return $test->contestar($request);
            },
        ]);
    }

    /**
     * Lo que contesta el modelo según quién pregunta (turno con herramientas o lectura de la foto). Público porque lo
     * llama la closure del fake.
     *
     * @param  \Illuminate\Http\Client\Request  $request
     * @return \GuzzleHttp\Promise\PromiseInterface
     */
    public function contestar($request)
    {
        $cuerpo = $request->data();

        if (isset($cuerpo['tools'])) {
            $vuelta = count($this->vueltas_del_turno) > 1 ? array_shift($this->vueltas_del_turno) : (isset($this->vueltas_del_turno[0]) ? $this->vueltas_del_turno[0] : $this->texto('Listo.'));

            return Http::response($vuelta, 200);
        }

        $es_la_lectura_normal = ($cuerpo['system'] ?? '') === TranscripcionDeFotosIaHelper::PROMPT_DE_TRANSCRIPCION;

        if ($es_la_lectura_normal) {
            return Http::response($this->texto(self::LECTURA_NORMAL, 'FOTO 1: '), 200);
        }

        if ($this->lectura_con_precios === 'error') {
            return Http::response(['error' => ['type' => 'api_error']], 500);
        }

        if ($this->lectura_con_precios === 'cortada') {
            $respuesta = $this->texto(self::LECTURA_CON_PRECIOS, 'FOTO 1: ');
            $respuesta['stop_reason'] = 'max_tokens';

            return Http::response($respuesta, 200);
        }

        return Http::response($this->texto(self::LECTURA_CON_PRECIOS, 'FOTO 1: '), 200);
    }

    // ---------------------------------------------------------------------------------- helpers

    /**
     * Una respuesta de texto del modelo.
     *
     * @param  string  $texto
     * @param  string  $prefijo
     * @return array
     */
    protected function texto($texto, $prefijo = '')
    {
        return [
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => 'end_turn',
            'content'     => [['type' => 'text', 'text' => $prefijo . $texto]],
            'usage'       => ['input_tokens' => 50, 'output_tokens' => 12],
        ];
    }

    /**
     * Una vuelta del modelo que llama a una herramienta.
     *
     * @param  string  $nombre
     * @param  array  $input
     * @return array
     */
    protected function llamada($nombre, array $input)
    {
        return [
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => 'tool_use',
            'content'     => [['type' => 'tool_use', 'id' => 'toolu_w17_' . uniqid(), 'name' => $nombre, 'input' => $input]],
            'usage'       => ['input_tokens' => 50, 'output_tokens' => 12],
        ];
    }

    /**
     * Una conversación de WhatsApp del dueño de prueba.
     *
     * @return \App\Models\AiConversation
     */
    protected function conversacion()
    {
        return AiConversation::create([
            'user_id'         => $this->dueno->id,
            'auth_user_id'    => $this->dueno->id,
            'origen'          => AiConversation::ORIGEN_WHATSAPP,
            'last_message_at' => now(),
        ]);
    }

    /**
     * Un mensaje de la conversación (canal WhatsApp).
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  string  $rol
     * @param  string  $estado
     * @param  array  $extra
     * @return \App\Models\AiMessage
     */
    protected function mensaje($conversation, $rol, $estado = 'listo', array $extra = [])
    {
        return AiMessage::create(array_merge([
            'ai_conversation_id' => $conversation->id,
            'rol'                => $rol,
            'contenido'          => $estado === 'pendiente' ? null : 'Un mensaje.',
            'estado'             => $estado,
            'canal'              => AiMessage::CANAL_WHATSAPP,
        ], $extra));
    }

    /**
     * Una foto en el disco falso, colgada del mensaje.
     *
     * @param  \App\Models\AiMessage  $mensaje
     * @return \App\Models\AiMessageImagen
     */
    protected function foto_en(AiMessage $mensaje)
    {
        $recurso = imagecreatetruecolor(30, 30);
        ob_start();
        imagepng($recurso);
        $binario = ob_get_clean();

        $path = 'asistente_imagenes/' . $this->dueno->id . '/' . $mensaje->id . '/1.webp';

        Storage::disk('local')->put($path, $binario);

        return AiMessageImagen::create([
            'ai_message_id' => $mensaje->id,
            'user_id'       => $this->dueno->id,
            'orden'         => 1,
            'path'          => $path,
            'mime'          => 'image/webp',
            'bytes'         => strlen($binario),
        ]);
    }

    /**
     * Un turno completo: el mensaje de la persona (con foto si se pide) y el assistant pendiente; corre el servicio.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  string  $texto
     * @param  bool  $con_foto
     * @return string  Lo que contestó el servicio.
     */
    protected function turno($conversation, $texto, $con_foto = false)
    {
        $user = $this->mensaje($conversation, 'user', 'listo', ['contenido' => $texto]);

        if ($con_foto) {
            $this->foto_en($user);
        }

        $assistant = $this->mensaje($conversation, 'assistant', 'pendiente', ['acciones_habilitadas' => true]);

        $respuesta = (new AsistenteIaService())->responder($conversation, $assistant);

        $assistant->update(['estado' => 'listo', 'contenido' => $respuesta]);

        return $respuesta;
    }

    /**
     * Los cuerpos de los pedidos que salieron, en orden.
     *
     * @return array<int, array>
     */
    protected function cuerpos()
    {
        $cuerpos = [];

        foreach (Http::recorded() as $par) {
            $cuerpos[] = json_decode($par[0]->body(), true);
        }

        return $cuerpos;
    }

    /**
     * Los pedidos de lectura de foto (sin herramientas), en orden.
     *
     * @return array<int, array>
     */
    protected function lecturas()
    {
        return array_values(array_filter($this->cuerpos(), function ($cuerpo) {
            return !isset($cuerpo['tools']);
        }));
    }

    /**
     * Cuántas lecturas de foto fueron con el prompt normal y cuántas con otro (el de precios).
     *
     * @return array{normales: int, con_precios: int}
     */
    protected function tipos_de_lectura()
    {
        $normales = 0;
        $con_precios = 0;

        foreach ($this->lecturas() as $lectura) {
            if (($lectura['system'] ?? '') === TranscripcionDeFotosIaHelper::PROMPT_DE_TRANSCRIPCION) {
                $normales++;
            } else {
                $con_precios++;
            }
        }

        return ['normales' => $normales, 'con_precios' => $con_precios];
    }

    /**
     * Todo lo que le llegó al modelo en texto plano en el último pedido de turno.
     *
     * @return string
     */
    protected function lo_que_vio_el_modelo()
    {
        $turnos = array_values(array_filter($this->cuerpos(), function ($cuerpo) {
            return isset($cuerpo['tools']);
        }));

        $this->assertNotEmpty($turnos, 'Tendría que haber salido un pedido de turno.');

        $texto = '';

        foreach (end($turnos)['messages'] as $mensaje) {
            if (is_string($mensaje['content'])) {
                $texto .= $mensaje['content'] . "\n";
                continue;
            }

            foreach ($mensaje['content'] as $bloque) {
                if (($bloque['type'] ?? '') === 'text') {
                    $texto .= $bloque['text'] . "\n";
                }
            }
        }

        return $texto;
    }

    /**
     * Un artículo del negocio con un costo conocido.
     *
     * @param  string  $nombre
     * @return \App\Models\Article
     */
    protected function articulo_w17($nombre = 'Malbec Reserva W17')
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => 30000,
            'cost'        => 15000,
            'stock'       => 10,
            'iva_id'      => 2,
        ]);
    }

    // ------------------------------------------------------------------------------------ tests

    /**
     * CA11. Foto sin datos fiscales y «El precio unitario por artículo es el que figura en la columna donde empieza
     * con el numero 22.107,43»: se lee con un prompt distinto del normal (el de precios) y el modelo recibe «precio
     * unitario: …».
     *
     * @test
     */
    public function ca11_el_pedido_de_usar_la_columna_de_precios_lee_la_foto_con_precios()
    {
        $this->vueltas_del_turno = [$this->texto('Veo los renglones con su precio.')];

        $this->turno(
            $this->conversacion(),
            'El precio unitario por artículo es el que figura en la columna donde empieza con el numero 22.107,43',
            true
        );

        $tipos = $this->tipos_de_lectura();

        $this->assertSame(1, $tipos['con_precios'], 'Se lee una vez con el prompt de precios.');
        $this->assertSame(0, $tipos['normales'], 'Y no con el normal.');
        $this->assertStringContainsString('precio unitario', mb_strtolower($this->lecturas()[0]['system']), 'El prompt le pide el precio unitario.');
        $this->assertStringContainsString('precio unitario: 16.900,00', $this->lo_que_vio_el_modelo());
    }

    /**
     * CA12. La lectura normal ya está en caché (turno anterior) y la persona dice «No la cargues a la compra, solo
     * quiero dar de alta los productos nuevos y actualizar precio»: se vuelve a leer UNA vez con precios; el turno
     * siguiente no paga otra lectura.
     *
     * @test
     */
    public function ca12_el_pedido_de_alta_sin_compra_relee_una_vez_con_precios_y_no_vuelve_a_pagar()
    {
        $conversation = $this->conversacion();

        $this->turno($conversation, 'Mirá esta factura de un proveedor', true);

        $this->assertSame(['normales' => 1, 'con_precios' => 0], $this->tipos_de_lectura(), 'La primera lectura es la normal.');

        $this->turno($conversation, 'No la cargues a la compra, solo quiero dar de alta los productos nuevos y actualizar precio');

        $this->assertSame(['normales' => 1, 'con_precios' => 1], $this->tipos_de_lectura(), 'Se relee una vez con precios.');
        $this->assertStringContainsString('precio unitario: 16.900,00', $this->lo_que_vio_el_modelo());

        $this->turno($conversation, 'Dale, seguí con el primero');

        $this->assertSame(['normales' => 1, 'con_precios' => 1], $this->tipos_de_lectura(), 'El turno siguiente no paga otra lectura: la decisión vale para los turnos que siguen.');
        $this->assertStringContainsString('precio unitario: 16.900,00', $this->lo_que_vio_el_modelo());
    }

    /**
     * CA12 (variantes). El pedido de precios también se reconoce con otras palabras, y con un «sí» simple a la oferta
     * de leerlos que hizo el asistente.
     *
     * @test
     */
    public function ca12_otras_formas_de_pedir_los_precios_tambien_leen_con_precios()
    {
        $pedidos = [
            'Dame de alta los artículos nuevos de la factura con su precio',
            'Actualizá los costos de los productos con la foto',
            'Usá la columna de precio unitario de la imagen para cargar los artículos',
        ];

        foreach ($pedidos as $pedido) {
            $conversation = $this->conversacion();

            $this->turno($conversation, $pedido, true);
        }

        $this->assertSame(3, $this->tipos_de_lectura()['con_precios'], 'Cada pedido lee con precios.');

        // Un «sí» a la oferta del asistente.
        $conversation = $this->conversacion();
        $con_foto = $this->mensaje($conversation, 'user', 'listo', ['contenido' => 'Mirá esta factura']);
        $this->foto_en($con_foto);
        $this->mensaje($conversation, 'assistant', 'listo', ['contenido' => '¿Querés que lea los precios de la foto para dar de alta los artículos?']);

        $antes = $this->tipos_de_lectura()['con_precios'];

        $this->turno($conversation, 'Si');

        $this->assertSame($antes + 1, $this->tipos_de_lectura()['con_precios'], 'El «sí» a la oferta de leer los precios lee con precios.');
    }

    /**
     * CA13 (no regresión). «Cargá la compra de este proveedor» con la foto: lectura normal, sin importes, y el prompt
     * normal es byte a byte el de la base de la misión. Lo mismo con frases parecidas que hablan de la compra o la
     * factura sin pedir los precios para altas.
     *
     * @test
     */
    public function ca13_la_compra_con_factura_sigue_con_la_lectura_normal_y_el_prompt_no_cambia()
    {
        $this->assertSame(self::SHA1_DEL_PROMPT_NORMAL, sha1(TranscripcionDeFotosIaHelper::PROMPT_DE_TRANSCRIPCION), 'PROMPT_DE_TRANSCRIPCION no se toca.');

        foreach (['Cargá la compra de este proveedor', 'Pasá esta factura a compras', 'Cargá esta factura como una compra de Distribuidora Ficticia'] as $pedido) {
            $this->turno($this->conversacion(), $pedido, true);
        }

        $this->assertSame(['normales' => 3, 'con_precios' => 0], $this->tipos_de_lectura());

        foreach ($this->lecturas() as $lectura) {
            $this->assertSame(self::SHA1_DEL_PROMPT_NORMAL, sha1($lectura['system']), 'El prompt que sale es el de siempre.');
        }

        $this->assertStringNotContainsString('precio unitario:', $this->lo_que_vio_el_modelo());
    }

    /**
     * CA14 (RONDA 2, criterio nuevo). Si en ESTE turno viajó al modelo una transcripción CON precios, NINGUNA acción del turno se
     * autoconfirma, en ningún modo de confianza (acá «directo»): la edición de costo queda como tarjeta propuesta y el costo no
     * cambia. (Ajustado con autorización del coordinador: antes se fijaba por «el costo no lo escribió la persona».)
     *
     * @test
     */
    public function ca14_en_directo_con_precios_en_el_turno_la_edicion_no_se_ejecuta_sola()
    {
        $this->dueno->forceFill(['agente_confianza' => 'directo'])->save();

        $articulo = $this->articulo_w17();

        $this->vueltas_del_turno = [
            $this->llamada('proponer_edicion', ['entidad' => 'article', 'registro' => $articulo->id, 'cambios' => ['cost' => 16900]]),
            $this->texto('Armé el cambio de costo.'),
        ];

        $conversation = $this->conversacion();

        $this->turno($conversation, 'Actualizá el costo con el precio unitario de la columna de la foto', true);

        $tarjeta = AiMessageAction::where('ai_conversation_id', $conversation->id)->firstOrFail();

        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $tarjeta->fresh()->estado, 'Con precios leídos en el turno no se autoconfirma nada.');
        $this->assertEquals(15000, (float) $articulo->fresh()->cost, 'El costo no cambia.');
    }

    /**
     * CA14 (RONDA 2). Aunque la persona haya ESCRIBIDO el importe, con una lectura con precios en el turno tampoco se
     * autoconfirma: el control es del turno, no del número.
     *
     * @test
     */
    public function ca14_con_precios_en_el_turno_ni_el_importe_escrito_por_la_persona_se_autoconfirma()
    {
        $this->dueno->forceFill(['agente_confianza' => 'directo'])->save();

        $articulo = $this->articulo_w17();

        $this->vueltas_del_turno = [
            $this->llamada('proponer_edicion', ['entidad' => 'article', 'registro' => $articulo->id, 'cambios' => ['cost' => 16900]]),
            $this->texto('Armé el cambio de costo a $ 16.900.'),
        ];

        $conversation = $this->conversacion();

        $this->turno($conversation, 'Poné el costo en $16.900 con el precio unitario de la columna de la foto', true);

        $tarjeta = AiMessageAction::where('ai_conversation_id', $conversation->id)->firstOrFail();

        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $tarjeta->fresh()->estado);
        $this->assertEquals(15000, (float) $articulo->fresh()->cost);
    }

    /**
     * CA14 (RONDA 2, no regresión). Si NO viajó una lectura con precios, el modo directo queda como hoy: «Subile un 10 % el
     * costo» se ejecuta sola aunque haya una foto de otra charla del mismo día.
     *
     * @test
     */
    public function ca14_sin_precios_en_el_turno_el_directo_queda_como_hoy_aunque_haya_una_foto_de_otra_charla()
    {
        $this->dueno->forceFill(['agente_confianza' => 'directo'])->save();

        $articulo = $this->articulo_w17();

        $otra = $this->conversacion();
        $con_foto = $this->mensaje($otra, 'user', 'listo', ['contenido' => 'Mirá esta factura']);
        $this->foto_en($con_foto);

        $conversation = $this->conversacion();
        $this->mensaje($conversation, 'user', 'listo', ['contenido' => 'Subile un 10% el costo del Malbec']);
        $assistant = $this->mensaje($conversation, 'assistant', 'pendiente', ['acciones_habilitadas' => true]);

        $resultado = HerramientasDeCarga::ejecutar('proponer_edicion', [
            'entidad'  => 'article',
            'registro' => $articulo->id,
            'cambios'  => ['cost' => 16500],
        ], $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], $resultado['content']);
        $this->assertEquals(16500, (float) $articulo->fresh()->cost, 'Se ejecuta como hoy: no viajó ninguna lectura con precios.');
    }

    /**
     * CA15 (RONDA 2). «Leído de la foto» sólo si esa cifra está en la transcripción con precios de ESTE turno; si no, nunca lo
     * dice. El importe igual queda a la vista.
     *
     * @test
     */
    public function ca15_no_dice_leido_de_la_foto_si_la_cifra_no_esta_en_la_transcripcion()
    {
        $this->dueno->forceFill(['agente_confianza' => 'directo'])->save();

        $articulo = $this->articulo_w17();

        $this->vueltas_del_turno = [
            $this->llamada('proponer_edicion', ['entidad' => 'article', 'registro' => $articulo->id, 'cambios' => ['cost' => 17500]]),
            $this->texto('Armé el cambio de costo.'),
        ];

        $final = $this->turno($this->conversacion(), 'Actualizá el costo con el precio unitario de la columna de la foto', true);

        $this->assertStringNotContainsString('Leído de la foto', $final, 'El 17.500 no está en la transcripción: no se lo atribuye a la foto.');
        $this->assertMatchesRegularExpression('/17\.500/', $final, 'Pero el importe que se va a guardar sí se muestra.');
    }

    /**
     * CA12 (RONDA 2). Si la persona nombra la columna («la columna que dice Pr.Un.F.») se vuelve a leer, y el lector recibe ese
     * texto: la clave de caché suma la columna pedida.
     *
     * @test
     */
    public function ca12_la_columna_nombrada_vuelve_a_leer_y_el_lector_la_recibe()
    {
        $conversation = $this->conversacion();

        $this->turno($conversation, 'Dame de alta los artículos de la factura con los precios de la columna que dice Pr.Un.', true);
        $this->assertSame(1, $this->tipos_de_lectura()['con_precios']);

        $this->turno($conversation, 'No, usá los precios de la columna que dice Pr.Un.F. de la factura para dar de alta');

        $this->assertSame(2, $this->tipos_de_lectura()['con_precios'], 'Otra columna, otra lectura.');
        $this->assertStringContainsString('Pr.Un.F.', json_encode($this->lecturas()[1], JSON_UNESCAPED_UNICODE), 'El lector recibe el texto con la columna.');
    }

    /**
     * CA12 (RONDA 2). La decisión de leer con precios dura lo mismo que la foto de A2 (30 mensajes, 180 minutos): quince
     * mensajes después, «cuál sigue» no relee la foto sin precios ni avisa que no se leyó.
     *
     * @test
     */
    public function ca12_la_decision_dura_30_mensajes_y_no_se_relee_sin_precios()
    {
        $conversation = $this->conversacion();

        $this->turno($conversation, 'Dame de alta los artículos de la factura con su precio', true);

        for ($i = 1; $i <= 15; $i++) {
            $this->mensaje($conversation, 'user', 'listo', ['contenido' => 'Mensaje de la charla ' . $i]);
            $this->mensaje($conversation, 'assistant', 'listo', ['contenido' => 'Anotado ' . $i . '.']);
        }

        $this->turno($conversation, 'Cual articulo sigue?');

        $this->assertSame(['normales' => 0, 'con_precios' => 1], $this->tipos_de_lectura(), 'No se relee sin precios.');

        $visto = $this->lo_que_vio_el_modelo();

        $this->assertStringContainsString('precio unitario: 16.900,00', $visto);
        $this->assertDoesNotMatchRegularExpression('/NO se leyeron todav[ií]a|no pude leer los precios/iu', $visto);
    }

    /**
     * CA13 (RONDA 2). «Cargá la compra con los precios de la factura» va por el escaneo: lectura normal. Si ADEMÁS pide
     * actualizar costos o dar de alta artículos, sí se leen los precios.
     *
     * @test
     */
    public function ca13_cargar_la_compra_va_por_el_escaneo_salvo_que_tambien_pida_costos_o_altas()
    {
        $this->turno($this->conversacion(), 'Cargá la compra con los precios de la factura', true);

        $this->assertSame(['normales' => 1, 'con_precios' => 0], $this->tipos_de_lectura());

        $this->turno($this->conversacion(), 'Cargá la compra y actualizá los costos de los artículos con la factura', true);

        $this->assertSame(['normales' => 1, 'con_precios' => 1], $this->tipos_de_lectura());
    }

    /**
     * CA14 (no regresión). Si la persona escribió el costo («$16.900», «16900») o lo aceptó con un «sí» a un mensaje
     * del asistente que traía ese número, en «directo» se ejecuta como hoy.
     *
     * @test
     */
    public function ca14_el_costo_que_la_persona_escribio_o_acepto_se_ejecuta_como_hoy()
    {
        $this->dueno->forceFill(['agente_confianza' => 'directo'])->save();

        $casos = [
            'escrito con punto'   => ['Poné el costo del Malbec en $16.900', null],
            'escrito sin punto'   => ['Poné el costo del Malbec en 16900', null],
            'aceptado con un sí'  => ['Si', 'Dejo el costo del Malbec en $ 16.900, ¿confirmás?'],
        ];

        foreach ($casos as $nombre => $caso) {
            $articulo = $this->articulo_w17('Malbec Reserva ' . $nombre . ' W17');

            $conversation = $this->conversacion();

            if (!is_null($caso[1])) {
                $this->mensaje($conversation, 'user', 'listo', ['contenido' => 'Actualizá los costos con la foto']);
                $this->mensaje($conversation, 'assistant', 'listo', ['contenido' => $caso[1]]);
            }

            $this->mensaje($conversation, 'user', 'listo', ['contenido' => $caso[0]]);
            $assistant = $this->mensaje($conversation, 'assistant', 'pendiente', ['acciones_habilitadas' => true]);

            $resultado = HerramientasDeCarga::ejecutar('proponer_edicion', [
                'entidad'  => 'article',
                'registro' => $articulo->id,
                'cambios'  => ['cost' => 16900],
            ], $conversation, $assistant);

            $this->assertFalse($resultado['is_error'], $resultado['content']);
            $this->assertEquals(16900, (float) $articulo->fresh()->cost, 'Se ejecuta: ' . $nombre);
        }
    }

    /**
     * CA15. Si el texto final del modelo no trae el número leído de la foto, el mensaje final incluye «Leído de la
     * foto» con el artículo y $ 16.900, para que el «sí» siempre llegue con la cifra a la vista.
     *
     * @test
     */
    public function ca15_el_texto_final_muestra_el_costo_leido_de_la_foto_aunque_el_modelo_no_lo_diga()
    {
        $this->dueno->forceFill(['agente_confianza' => 'directo'])->save();

        $articulo = $this->articulo_w17();

        $this->vueltas_del_turno = [
            $this->llamada('proponer_edicion', ['entidad' => 'article', 'registro' => $articulo->id, 'cambios' => ['cost' => 16900]]),
            $this->texto('Armé el cambio de costo. ¿Lo confirmo?'),
        ];

        $final = $this->turno($this->conversacion(), 'Actualizá el costo con el precio unitario de la columna de la foto', true);

        $this->assertMatchesRegularExpression('/Leído de la foto.*Malbec Reserva W17.*\$\s?16\.900/su', $final);
    }

    /**
     * CA16. Si la lectura con precios falla (error de la API) o se corta por el techo de tokens, el turno sigue con la
     * lectura normal y el aviso «esta vez no pude leer los precios»: no hay error técnico.
     *
     * @test
     */
    public function ca16_si_la_lectura_con_precios_falla_o_se_corta_el_turno_sigue_con_la_normal()
    {
        foreach (['error', 'cortada'] as $modo) {
            $this->lectura_con_precios = $modo;
            $this->vueltas_del_turno   = [$this->texto('Te cuento lo que vi.')];

            $final = $this->turno(
                $this->conversacion(),
                'No la cargues a la compra, solo quiero dar de alta los productos nuevos y actualizar precio',
                true
            );

            $this->assertSame('Te cuento lo que vi.', $final, 'No hay error técnico: el turno se contesta. Modo: ' . $modo);

            $visto = $this->lo_que_vio_el_modelo();

            $this->assertStringContainsString('Distribuidora Ficticia SA', $visto, 'Viaja la lectura normal.');
            $this->assertMatchesRegularExpression('/esta vez no pude leer los precios/iu', $visto);
        }
    }

    /**
     * CA17. Sin pedido de precios, el aviso que acompaña la transcripción dice que los precios y renglones NO se
     * leyeron todavía y prohíbe decir que no se ven.
     *
     * @test
     */
    public function ca17_sin_pedido_de_precios_el_aviso_dice_que_no_se_leyeron_y_prohibe_decir_que_no_se_ven()
    {
        $this->turno($this->conversacion(), 'Mirá esta factura de un proveedor', true);

        $visto = $this->lo_que_vio_el_modelo();

        $this->assertMatchesRegularExpression('/NO se leyeron todav[ií]a/u', $visto);
        $this->assertMatchesRegularExpression('/nunca digas que no se ven/iu', $visto);
    }
}
