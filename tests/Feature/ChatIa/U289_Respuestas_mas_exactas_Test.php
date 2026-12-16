<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\AvisosDelAsistenteHelper;
use App\Http\Controllers\Helpers\ConsultasSistemaIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\UnidadMedida;
use App\Services\AsistenteIa\AsistenteIaService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261216 — T5 / S5, S6, S7, S11, S12 y S14: respuestas más exactas.
 *
 * LOS CASOS REALES (San Cayetano y otros, 15/12/2026):
 *  - S5 (conv 116, mensajes 311-316): «Presupuesto a nombre de consumidor final… las 45 son Bobadilla.» y, dos mensajes después, el asistente
 *    seguía pidiendo «el nombre del cliente»: Ernesto tuvo que repetir «Ponele consumidor final».
 *  - S6 (conv 119, mensaje 340): «el precio del metro» del Agropol de 4 m → «$10.983 por unidad, que es el rollo de 50 m (unos $220 el metro)»:
 *    dividió por el «50M» del nombre; la ficha no dice si el precio es por rollo o por metro.
 *  - S7 (conv 125, mensaje 372): «calefones eléctricos» → «los calefones que hay son todos a gas»; eran los Diluvio «C/RES.» (con resistencia).
 *  - S11 (conv 164, mensaje 618): «24 ventas sin cobrar (te listé 20…)», sin ninguna lista: el modelo leyó 20 y no las escribió.
 *  - S12 (conv 121, mensajes 357-358): «👌» después de «Si querés, te armo el presupuesto…» → repitió precio y stock.
 *  - S14 (3D Tisk, conv 2, mensaje 12): «la dirección del sistema ya sirve de destino, porque ahí el cliente encuentra todo».
 *
 * Todo lo que acá se prueba es del SERVIDOR (qué nota viaja y cuándo, qué dato trae una consulta): que el modelo haga caso es consigna y no se
 * prueba con un modelo real. Ningún test sale a la red. PHP 7.4.
 *
 * @group chat-ia
 */
class U289_Respuestas_mas_exactas_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        // Después de armar_negocio(), que borra las claves: el modelo simulado.
        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u289',
            'services.deepseek.model'          => 'deepseek-general-u289',
            'services.deepseek.model_agil'     => 'deepseek-flash-u289',
            'services.deepseek.model_profundo' => 'deepseek-pro-u289',
        ]);

        $this->dueno->agente_proveedor   = 'deepseek';
        $this->dueno->agente_pensamiento = 'agil';
        $this->dueno->agente_confianza   = 'resuelto';
        $this->dueno->save();

        Http::fake([
            'api.deepseek.com/*' => Http::response([
                'model'       => 'lo-que-diga-el-proveedor',
                'stop_reason' => 'end_turn',
                'content'     => [['type' => 'text', 'text' => 'Dale.']],
                'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
            ], 200),
            '*' => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * Una conversación por WhatsApp con el historial dado y el assistant pendiente. Cada renglón: [rol, contenido] o
     * [rol, contenido, minutos_atras] o [rol, contenido, minutos_atras, tipo].
     *
     * @param  array<int, array>  $historial
     * @param  string  $canal
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion(array $historial, $canal = AiMessage::CANAL_WHATSAPP)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        foreach ($historial as $renglon) {
            $this->sumar($conversation, $renglon, $canal);
        }

        return [$conversation, $this->assistant_pendiente($conversation, $canal)];
    }

    /**
     * Suma un mensaje a la conversación.
     *
     * @param  AiConversation  $conversation
     * @param  array  $renglon
     * @param  string  $canal
     * @return AiMessage
     */
    protected function sumar(AiConversation $conversation, array $renglon, $canal = AiMessage::CANAL_WHATSAPP)
    {
        $datos = [
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => $renglon[0],
            'contenido'            => $renglon[1],
            'estado'               => 'listo',
            'acciones_habilitadas' => $renglon[0] === 'assistant',
            'canal'                => $canal,
        ];

        if (isset($renglon[3])) {
            $datos['tipo'] = $renglon[3];
        }

        $mensaje = AiMessage::create($datos);

        if (isset($renglon[2]) && !is_null($renglon[2])) {

            DB::table('ai_messages')->where('id', $mensaje->id)->update([
                'created_at' => Carbon::now()->subMinutes((int) $renglon[2]),
                'updated_at' => Carbon::now()->subMinutes((int) $renglon[2]),
            ]);
        }

        return $mensaje;
    }

    /**
     * El assistant que se va a generar.
     *
     * @param  AiConversation  $conversation
     * @param  string  $canal
     * @return AiMessage
     */
    protected function assistant_pendiente(AiConversation $conversation, $canal = AiMessage::CANAL_WHATSAPP)
    {
        return AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
            'canal'                => $canal,
        ]);
    }

    /**
     * Corre el turno con el modelo simulado y devuelve el último mensaje de la persona tal como viajó (con las notas del servidor).
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @return string
     */
    protected function lo_que_viaja($conversation, $assistant)
    {
        (new AsistenteIaService())->responder($conversation, $assistant);

        $cuerpo = null;

        foreach (array_reverse(Http::recorded()->all()) as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $cuerpo = json_decode($par[0]->body(), true);
                break;
            }
        }

        $this->assertNotNull($cuerpo, 'El turno tiene que llamar al modelo.');

        $ultimo = $cuerpo['messages'][count($cuerpo['messages']) - 1];

        if (is_string($ultimo['content'])) {
            return $ultimo['content'];
        }

        $textos = [];

        foreach ($ultimo['content'] as $bloque) {
            if (isset($bloque['text'])) {
                $textos[] = $bloque['text'];
            }
        }

        return implode("\n", $textos);
    }

    /**
     * Una tarjeta del asistente en la conversación.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $mensaje  El assistant que la propuso.
     * @param  string  $tipo
     * @param  string  $estado
     * @return AiMessageAction
     */
    protected function tarjeta(AiConversation $conversation, AiMessage $mensaje, $tipo, $estado)
    {
        return AiMessageAction::create([
            'ai_conversation_id' => $conversation->id,
            'user_id'            => $this->dueno->id,
            'auth_user_id'       => $this->dueno->id,
            'ai_message_id'      => $mensaje->id,
            'tipo'               => $tipo,
            'clave'              => $tipo . ':u289:' . uniqid(),
            'estado'             => $estado,
            'datos'              => ['payload' => []],
            'presentacion'       => ['titulo' => 'Tarjeta de prueba u289'],
        ]);
    }

    // =====================================================================
    // CA18 — «consumidor final» ya dicho
    // =====================================================================

    /** Lo que dice la nota de «consumidor final». */
    const NOTA_CF = 'ya dijo que va a Consumidor Final';

    /**
     * 🔴 CA18 (a): la escena real 309-316. La nota de «consumidor final» viaja en el turno de «las 45 son Bobadilla» y en los DOS siguientes (el
     * asistente no vuelve a pedir el cliente).
     *
     * @test
     */
    public function consumidor_final_ya_dicho()
    {
        list($conversation, $assistant) = $this->conversacion([
            ['user', '45 bovadilla'],
            ['assistant', 'No encuentro "bovadilla" como artículo del catálogo. ¿Me lo escribís con otra forma, o es un error de tipeo?'],
            ['user', 'Presupuesto a nombre de consumidor final, el local Pasaje Carmen Fría, las 45 son Bobadilla.'],
        ]);

        $primero = $this->lo_que_viaja($conversation, $assistant);

        $this->assertStringContainsString(self::NOTA_CF, $primero, 'En el turno de «las 45 son Bobadilla».');
        $this->assertStringContainsString('no vuelvas a pedir el cliente', $primero);
        $this->assertStringContainsString('Presupuesto a nombre de consumidor final', $primero, 'El mensaje de la persona viaja intacto.');

        // Sigue el asistente (que habla de «consumidor final» él también) y la persona dice otra cosa.
        $this->sumar($conversation, ['assistant', 'Falta el nombre del cliente: no tengo ningún cliente "Bobadilla". Si va a nombre de consumidor final, confirmame.']);
        $this->sumar($conversation, ['user', 'La malla es 15-15, hierro del 5, de 2,40 m por 6. Este, la bobadilla es esa, de Teropol, y el hierro es el torsionado.']);

        $segundo = $this->lo_que_viaja($conversation, $this->assistant_pendiente($conversation));

        $this->assertStringContainsString(self::NOTA_CF, $segundo, 'En el primer turno siguiente.');

        $this->sumar($conversation, ['assistant', 'Me falta un dato para poder armar el presupuesto: el nombre del cliente.']);
        $this->sumar($conversation, ['user', 'Ponele consumidor final y pasame en PDF.']);

        $tercero = $this->lo_que_viaja($conversation, $this->assistant_pendiente($conversation));

        $this->assertStringContainsString(self::NOTA_CF, $tercero, 'En el segundo turno siguiente.');
    }

    /**
     * 🔴 CA18 (b): la nota NO viaja si «consumidor final» lo dijo el asistente, si la persona lo negó («no es a consumidor final», «a consumidor
     * final no»), si en la última mención lo negó aunque antes lo hubiera dicho, si era una pregunta, si lo dijo una tarea programada o hace más de
     * 30 minutos, ni si después nombró a un cliente.
     *
     * @test
     */
    public function la_nota_de_consumidor_final_no_viaja_cuando_no_corresponde()
    {
        $casos = [
            'lo dijo el asistente' => [
                ['user', 'Armame un presupuesto de tres palos'],
                ['assistant', '¿A nombre de quién? Si es consumidor final, decímelo.'],
                ['user', 'dale'],
            ],
            'la persona dijo que no es' => [
                ['user', 'Presupuesto de tres palos, no es a consumidor final'],
            ],
            'consumidor final no' => [
                ['user', 'Presupuesto de tres palos a consumidor final no, es para Juan Perez'],
            ],
            'lo negó después de decirlo' => [
                ['user', 'Presupuesto a nombre de consumidor final'],
                ['assistant', 'Armo el presupuesto a nombre de consumidor final. ¿Lo registro?'],
                ['user', 'No, a consumidor final no'],
            ],
            'una pregunta' => [
                ['user', '¿Se puede hacer el presupuesto a consumidor final?'],
            ],
            'una tarea programada' => [
                ['user', '[Tarea programada] Revisá los presupuestos a consumidor final de hoy', 1, AiMessage::TIPO_TAREA_PROGRAMADA],
                ['assistant', 'Hay dos presupuestos de hoy.'],
                ['user', 'Gracias, armame uno de tres palos'],
            ],
            'hace más de 30 minutos' => [
                ['user', 'Presupuesto a nombre de consumidor final', 40],
                ['assistant', 'Listo.', 39],
                ['user', 'Y ahora uno de tres tirantes'],
            ],
            'después nombró a un cliente' => [
                ['user', 'Presupuesto a nombre de consumidor final'],
                ['assistant', 'Armo el presupuesto a nombre de consumidor final. ¿Lo registro?'],
                ['user', 'Mejor a nombre de Juan Perez'],
            ],
            'después dijo el cliente' => [
                ['user', 'Presupuesto a consumidor final de dos tirantes'],
                ['assistant', 'Ahí lo armo.'],
                ['user', 'El cliente es Marcos Gomez'],
            ],
        ];

        foreach ($casos as $descripcion => $historial) {

            list($conversation, $assistant) = $this->conversacion($historial);

            $this->assertStringNotContainsString(self::NOTA_CF, $this->lo_que_viaja($conversation, $assistant), 'Caso «' . $descripcion . '»: no tiene que viajar la nota.');
        }
    }

    /**
     * CA18 (c): ni después de confirmar el presupuesto (o una venta): esa carga ya se cerró, y la siguiente puede ser a otro cliente.
     *
     * @test
     */
    public function la_nota_de_consumidor_final_no_viaja_despues_de_confirmar()
    {
        foreach ([AiMessageAction::TIPO_PRESUPUESTO, AiMessageAction::TIPO_VENTA] as $tipo) {

            $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

            $this->sumar($conversation, ['user', 'Presupuesto a nombre de consumidor final, tres palos de 2 por 4']);
            $propuso = $this->sumar($conversation, ['assistant', 'Armo el presupuesto a nombre de CONSUMIDOR FINAL. ¿Lo registro?']);
            $this->tarjeta($conversation, $propuso, $tipo, AiMessageAction::ESTADO_CONFIRMADA);
            $this->sumar($conversation, ['user', 'Si']);
            $this->sumar($conversation, ['assistant', 'Quedó registrado.']);
            $this->sumar($conversation, ['user', 'Ahora hacé otro de dos chapas']);

            $viaja = $this->lo_que_viaja($conversation, $this->assistant_pendiente($conversation));

            $this->assertStringNotContainsString(self::NOTA_CF, $viaja, 'Con ' . $tipo . ' confirmado, la nota no viaja.');
        }

        // Control: con la tarjeta sin confirmar la nota sigue.
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        $this->sumar($conversation, ['user', 'Presupuesto a nombre de consumidor final, tres palos de 2 por 4']);
        $propuso = $this->sumar($conversation, ['assistant', 'Armo el presupuesto. ¿Lo registro?']);
        $this->tarjeta($conversation, $propuso, AiMessageAction::TIPO_PRESUPUESTO, AiMessageAction::ESTADO_PROPUESTA);
        $this->sumar($conversation, ['user', 'Cambiale la cantidad a cuatro']);

        $this->assertStringContainsString(self::NOTA_CF, $this->lo_que_viaja($conversation, $this->assistant_pendiente($conversation)));
    }

    // =====================================================================
    // CA19 — el precio por metro no se inventa
    // =====================================================================

    /**
     * Un artículo del negocio de prueba.
     *
     * @param  string  $nombre
     * @param  array  $extra
     * @return Article
     */
    protected function crear_articulo($nombre, array $extra = [])
    {
        return Article::create(array_merge([
            'name'        => $nombre,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => 10983,
            'stock'       => 99,
        ], $extra));
    }

    /**
     * La fila de una búsqueda, por el nombre exacto.
     *
     * @param  string  $busqueda
     * @param  string  $nombre
     * @return array|null
     */
    protected function fila_de_stock($busqueda, $nombre)
    {
        foreach (ConsultasSistemaIaHelper::stock_de_articulos($this->dueno->id, $busqueda) as $fila) {
            if ($fila['nombre'] === $nombre) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * 🔴 CA19: la fila de «AGROPOL NEGRO 4/400X50M CONER» trae `nota_del_precio` (la ficha no dice si el precio es por rollo o por metro: se dice
     * el precio cargado y se pregunta, no se divide). «TORNILLO 14X2», un largo de 1 metro, los milímetros y un artículo con unidad Metro, no.
     *
     * @test
     */
    public function no_inventa_el_precio_por_metro()
    {
        $this->crear_articulo('AGROPOL NEGRO 4/400X50M CONER');
        $this->crear_articulo('FILM STRETCH TRANSPARENTE x 50 mts');
        $this->crear_articulo('TORNILLO 14X2');
        $this->crear_articulo('CABLE UNIPOLAR 2X1,5MM');
        $this->crear_articulo('CAÑO ESTRUCTURAL X1M');
        $this->crear_articulo('SOGA TRENZADA X50M UNIDAD METRO', ['unidad_medida_id' => UnidadMedida::create(['name' => 'Metro'])->id]);

        $agropol = $this->fila_de_stock('AGROPOL', 'AGROPOL NEGRO 4/400X50M CONER');

        $this->assertNotNull($agropol);
        $this->assertArrayHasKey('nota_del_precio', $agropol, json_encode($agropol, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('no lo dividas', (string) $agropol['nota_del_precio']);
        $this->assertStringContainsString('rollo o por metro', (string) $agropol['nota_del_precio']);

        $film = $this->fila_de_stock('FILM STRETCH', 'FILM STRETCH TRANSPARENTE x 50 mts');

        $this->assertArrayHasKey('nota_del_precio', $film, '«x 50 mts» también es un largo.');

        foreach ([
            ['TORNILLO', 'TORNILLO 14X2'],
            ['CABLE UNIPOLAR', 'CABLE UNIPOLAR 2X1,5MM'],
            ['CAÑO ESTRUCTURAL', 'CAÑO ESTRUCTURAL X1M'],
            ['SOGA TRENZADA', 'SOGA TRENZADA X50M UNIDAD METRO'],
        ] as $caso) {

            $fila = $this->fila_de_stock($caso[0], $caso[1]);

            $this->assertNotNull($fila, $caso[1]);
            $this->assertArrayNotHasKey('nota_del_precio', $fila, 'Sin nota: ' . $caso[1]);
        }
    }

    // =====================================================================
    // CA20 — «eléctrico» es «C/RES.»
    // =====================================================================

    /**
     * 🔴 CA20: «calefones eléctricos» (con y sin tilde) encuentra «CALEFON PVC 25LT. C/RES. ACERO DILUVIO» y no «CALEFON A GAS». Contra la base.
     *
     * @test
     */
    public function electrico_encuentra_c_res()
    {
        $con_resistencia = $this->crear_articulo('CALEFON PVC 25LT. C/RES. ACERO DILUVIO');
        $a_gas = $this->crear_articulo('CALEFON A GAS 14 LTS TIRO NATURAL');
        $termotanque = $this->crear_articulo('TERMOTANQUE ELECTRICO ZAFIRO 30 LT');

        foreach (['calefones eléctricos', 'calefones electricos', 'calefon eléctrico', 'calefon electrico'] as $pedido) {

            $ids = array_column(ConsultasSistemaIaHelper::stock_de_articulos($this->dueno->id, $pedido), 'id');

            $this->assertContains((int) $con_resistencia->id, $ids, '«' . $pedido . '» tiene que encontrar el calefón C/RES.');
            $this->assertNotContains((int) $a_gas->id, $ids, '«' . $pedido . '» no es el de gas.');
            $this->assertNotContains((int) $termotanque->id, $ids, '«' . $pedido . '» pidió un calefón.');
        }

        // Sin la palabra «calefón», «eléctrico» a secas también trae al que lo dice entero y al C/RES.
        $ids = array_column(ConsultasSistemaIaHelper::stock_de_articulos($this->dueno->id, 'eléctricos'), 'id');

        $this->assertContains((int) $termotanque->id, $ids);
        $this->assertContains((int) $con_resistencia->id, $ids);
        $this->assertNotContains((int) $a_gas->id, $ids);

        // «C/RES» no es una palabra suelta que encuentre cualquier cosa: «TERMOTANQUE» sigue sin ser un calefón.
        $this->assertNotContains((int) $termotanque->id, array_column(ConsultasSistemaIaHelper::stock_de_articulos($this->dueno->id, 'calefon gas'), 'id'));
    }

    // =====================================================================
    // CA21 — la lista recortada lo dice
    // =====================================================================

    /**
     * 🔴 CA21: 24 ventas impagas con límite 20 → la respuesta trae la nota «la persona no ve esta lista: no digas "te listé"»; con 5, no.
     *
     * @test
     */
    public function la_lista_recortada_lo_aclara()
    {
        $muchas = $this->cliente('Cliente con 24 impagas', '5493444000001', 'muchas@test.local');

        for ($i = 1; $i <= 24; $i++) {
            $this->venta_impaga($muchas, $i, 1000 + $i, 5000 + $i);
        }

        $pocas = $this->cliente('Cliente con 5 impagas', '5493444000002', 'pocas@test.local');

        for ($i = 1; $i <= 5; $i++) {
            $this->venta_impaga($pocas, $i, 500 + $i, 6000 + $i);
        }

        $recortada = ConsultasSistemaIaHelper::ventas_impagas_de_un_cliente($this->dueno->id, $muchas->id, 'mas_viejas', 20);

        $this->assertSame(24, $recortada['ventas_impagas_encontradas']);
        $this->assertSame(20, $recortada['ventas_en_esta_lista']);
        $this->assertArrayHasKey('nota', $recortada, 'Recortada: tiene que aclarar que la persona no ve la lista.');
        $this->assertStringContainsString('la persona no ve esta lista', (string) $recortada['nota']);
        $this->assertStringContainsString('te listé', (string) $recortada['nota']);

        $entera = ConsultasSistemaIaHelper::ventas_impagas_de_un_cliente($this->dueno->id, $pocas->id, 'mas_viejas', 20);

        $this->assertSame(5, $entera['ventas_impagas_encontradas']);
        $this->assertSame(5, $entera['ventas_en_esta_lista']);
        $this->assertArrayNotHasKey('nota', $entera, 'Con la lista entera no hay nada que aclarar.');
    }

    // =====================================================================
    // CA22 — el acuse corto y la dirección del sistema
    // =====================================================================

    /** Lo que dice la nota del acuse a un ofrecimiento. */
    const NOTA_ACUSE = 'es un acuse';

    /** La escena 354-356: el asistente contestó y terminó OFRECIENDO, sin preguntar. */
    const OFRECIMIENTO = 'Es el MONOTOP107 SEAL X 25 KG: *$70.856* la bolsa de 25 kg, y hay 19 en stock, todos en el local de Pje. Carmen Frías (0 en San Carlos). Si querés, te armo el presupuesto o la venta con la cantidad que necesites.';

    /**
     * 🔴 CA22 (a): «👌» después de la respuesta que terminó ofreciendo (mensaje 356) lleva la nota de acuse: una línea, sin repetir precio ni stock.
     *
     * @test
     */
    public function acuse_corto_y_direccion_del_sistema()
    {
        list($conversation, $assistant) = $this->conversacion([
            ['user', 'Cuánto sale eso'],
            ['assistant', 'El *Sika MonoTop-107* (MONOTOP107 SEAL X 25 KG) sale *$70.856*. Hay 19, todos en el local de Pje. Carmen Frías y 0 en San Carlos.'],
            ['user', '??'],
            ['assistant', self::OFRECIMIENTO],
            ['user', '👌'],
        ]);

        $viaja = $this->lo_que_viaja($conversation, $assistant);

        $this->assertStringContainsString(self::NOTA_ACUSE, $viaja);
        $this->assertStringContainsString('sin repetir precio ni stock', $viaja);
        $this->assertStringContainsString('pedí sólo el dato que falta', $viaja);
    }

    /**
     * CA22 (b): con una pregunta real, una tarjeta viva, un «dale» o un agradecimiento con letras, el acuse sigue como hoy: sin la nota nueva.
     *
     * @test
     */
    public function el_acuse_con_pregunta_tarjeta_o_dale_sigue_como_hoy()
    {
        $casos = [
            'después de «¿Lo registro?»' => [
                ['user', 'Armame el presupuesto de ese'],
                ['assistant', 'Va el presupuesto de 1 × MONOTOP107 a $70.856. ¿Lo registro?'],
                ['user', '👌'],
            ],
            'con un «dale»' => [
                ['user', '??'],
                ['assistant', self::OFRECIMIENTO],
                ['user', 'dale'],
            ],
            'con un agradecimiento con letras' => [
                ['user', '??'],
                ['assistant', self::OFRECIMIENTO],
                ['user', 'Muchas gracias'],
            ],
        ];

        foreach ($casos as $descripcion => $historial) {

            list($conversation, $assistant) = $this->conversacion($historial);

            $this->assertStringNotContainsString(self::NOTA_ACUSE, $this->lo_que_viaja($conversation, $assistant), 'Caso «' . $descripcion . '».');
        }

        // Con una tarjeta viva en la charla.
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        $this->sumar($conversation, ['user', 'Registrame una venta de ese']);
        $propuso = $this->sumar($conversation, ['assistant', 'Dejé la venta lista. Te armo el presupuesto si querés, pero ahí tenés la venta para confirmar.']);
        $this->tarjeta($conversation, $propuso, AiMessageAction::TIPO_VENTA, AiMessageAction::ESTADO_PROPUESTA);
        $this->sumar($conversation, ['user', '👌']);

        $this->assertStringNotContainsString(self::NOTA_ACUSE, $this->lo_que_viaja($conversation, $this->assistant_pendiente($conversation)), 'Con una tarjeta viva.');
    }

    /**
     * El prompt de un turno.
     *
     * @return string
     */
    protected function prompt()
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        return (new AsistenteIaService())->build_system_prompt($conversation, $this->dueno->fresh(), true, true);
    }

    /**
     * CA22 (c) / S14: el bloque de la dirección del sistema dice que es sólo para el dueño y sus empleados, y que a un cliente le corresponde la
     * tienda online. Con la dirección conocida y sin ella.
     *
     * @test
     */
    public function la_direccion_del_sistema_no_es_para_clientes()
    {
        Cache::forget(AvisosDelAsistenteHelper::CLAVE_SPA_URL . $this->dueno->id);
        config(['services.mostrador.spa_url' => null]);

        $sin_direccion = $this->prompt();

        $this->assertStringContainsString('no la inventes', $sin_direccion);
        $this->assertStringContainsString('es sólo para el dueño y sus empleados', mb_strtolower($sin_direccion));
        $this->assertStringContainsString('nunca la propongas para clientes', $sin_direccion);
        $this->assertStringContainsString('la tienda online', $sin_direccion);

        AvisosDelAsistenteHelper::anunciar($this->dueno->id, 1, 'https://ferre-zzu289.comerciocity.com/');

        $con_direccion = $this->prompt();

        $this->assertStringContainsString('La dirección del sistema de este negocio es https://ferre-zzu289.comerciocity.com .', $con_direccion);
        $this->assertStringContainsString('es sólo para el dueño y sus empleados', mb_strtolower($con_direccion));
        $this->assertStringContainsString('nunca la propongas para clientes', $con_direccion);

        Cache::forget(AvisosDelAsistenteHelper::CLAVE_SPA_URL . $this->dueno->id);
    }

    /**
     * S7 (consigna): el prompt dice que una característica (a gas, eléctrico, el material) se afirma sólo si está en el nombre, la descripción o
     * la ficha. Que el modelo haga caso no se prueba acá: se prueba que la regla viaja.
     *
     * @test
     */
    public function el_prompt_dice_que_una_caracteristica_se_afirma_solo_si_esta_cargada()
    {
        $prompt = $this->prompt();

        $this->assertStringContainsString('sólo si está en el nombre, la descripción o la ficha', $prompt);
    }
}
