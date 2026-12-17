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

    /** @var string|null Si se pone, es lo que «lee» la lectura normal en lugar de LECTURA_NORMAL. */
    protected $lectura_normal = null;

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
            return Http::response($this->texto(is_null($this->lectura_normal) ? self::LECTURA_NORMAL : $this->lectura_normal, 'FOTO 1: '), 200);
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
     * El prompt normal de transcripción es byte a byte el de d157c9917 y con un pedido de precios NO cambia: no hay lectura con
     * precios (A3 retirada: se reemplazaron los tests de la lectura con precios, autorizado por el coordinador).
     *
     * @test
     */
    public function el_prompt_normal_no_cambia_ni_con_un_pedido_de_precios()
    {
        $this->assertSame(self::SHA1_DEL_PROMPT_NORMAL, sha1(TranscripcionDeFotosIaHelper::PROMPT_DE_TRANSCRIPCION));

        $this->turno($this->conversacion(), 'Dame de alta los artículos de la factura con el precio unitario de la columna', true);

        foreach ($this->lecturas() as $lectura) {
            $this->assertSame(self::SHA1_DEL_PROMPT_NORMAL, sha1($lectura['system']));
        }

        $this->assertSame(1, count($this->lecturas()));
    }

    /**
     * El aviso honesto viaja con el mensaje cuando la foto es un comprobante o un listado sin importes, y no dice que no se ven.
     *
     * @test
     */
    public function el_aviso_honesto_esta_en_un_comprobante_sin_precios()
    {
        $this->turno($this->conversacion(), 'Mirá esta factura de un proveedor', true);

        $visto = $this->lo_que_vio_el_modelo();

        $this->assertMatchesRegularExpression('/no se leen en el chat/u', $visto);
        $this->assertMatchesRegularExpression('/Nunca digas que no se ven/u', $visto);
        $this->assertMatchesRegularExpression('/cargarla como compra/u', $visto);
    }

    /**
     * Una foto de producto no lleva el aviso.
     *
     * @test
     */
    public function el_aviso_no_esta_en_una_foto_de_producto()
    {
        $this->lectura_normal = 'Botella de aceite de girasol 1,5 L. Código de barras: 7 798111 212032';

        $this->turno($this->conversacion(), '¿Qué producto es?', true);

        $this->assertDoesNotMatchRegularExpression('/no se leen en el chat/u', $this->lo_que_vio_el_modelo());
    }

    /**
     * El modo directo no cambia: una edición de costo que la persona dictó se ejecuta sola, aunque haya una foto en la charla.
     *
     * @test
     */
    public function el_modo_directo_no_cambia()
    {
        $this->dueno->forceFill(['agente_confianza' => 'directo'])->save();

        $articulo = $this->articulo_w17();

        $conversation = $this->conversacion();
        $con_foto = $this->mensaje($conversation, 'user', 'listo', ['contenido' => 'Mirá esta factura']);
        $this->foto_en($con_foto);
        $this->mensaje($conversation, 'user', 'listo', ['contenido' => 'Poné el costo del Malbec en $16.900']);
        $assistant = $this->mensaje($conversation, 'assistant', 'pendiente', ['acciones_habilitadas' => true]);

        $resultado = HerramientasDeCarga::ejecutar('proponer_edicion', [
            'entidad'  => 'article',
            'registro' => $articulo->id,
            'cambios'  => ['cost' => 16900],
        ], $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], $resultado['content']);
        $this->assertEquals(16900, (float) $articulo->fresh()->cost);
    }

    /**
     * Un LISTADO con «Renglón N»: las cantidades SÍ se transcriben (sirven para armar presupuestos), así que el aviso sólo habla de los
     * PRECIOS: no dice que las cantidades no se leen y la compra no es el primer camino (primero, que los pase escritos).
     *
     * @test
     */
    public function el_aviso_de_un_listado_habla_solo_de_los_precios()
    {
        $this->lectura_normal = "Lista de materiales\nRenglón 1 | 12 | Cemento\nRenglón 2 | 6 | Cal";

        $this->turno($this->conversacion(), 'Armame un presupuesto con esta lista', true);

        $visto = $this->lo_que_vio_el_modelo();

        $this->assertStringContainsString('De este listado se transcriben las cantidades y las descripciones', $visto);
        $this->assertDoesNotMatchRegularExpression('/cantidades de este comprobante no se leen|no se leen en el chat/u', $visto);
        $this->assertLessThan(mb_strpos($visto, 'cargue como compra'), mb_strpos($visto, 'pase escritos'), 'Primero que los pase escritos; la compra, si es una factura.');
    }

    /**
     * Un comprobante sin «Renglón N»: el texto condicionado («Si la persona quiere usar los precios o renglones…»).
     *
     * @test
     */
    public function el_aviso_de_un_comprobante_va_condicionado()
    {
        $this->turno($this->conversacion(), 'Mirá esta factura de un proveedor', true);

        $this->assertStringContainsString('Si la persona quiere usar los precios o renglones de este comprobante', $this->lo_que_vio_el_modelo());
    }

    /**
     * «Presupuesto», «pedido de», «lista de» o «planilla» sueltos, sin «Renglón N», no disparan ningún aviso.
     *
     * @test
     */
    public function palabras_sueltas_como_presupuesto_o_planilla_no_disparan_el_aviso()
    {
        $this->lectura_normal = 'Presupuesto de pintura para una obra. Planilla de materiales. Pedido de la semana. Lista de precios del mes.';

        $this->turno($this->conversacion(), 'Qué dice esto', true);

        $visto = $this->lo_que_vio_el_modelo();

        $this->assertDoesNotMatchRegularExpression('/no se leen en el chat|De este listado se transcriben/u', $visto);
    }
}
