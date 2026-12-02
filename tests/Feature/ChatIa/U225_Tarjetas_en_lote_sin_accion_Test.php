<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\TarjetaPrometidaIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261202 (P1) — la guardia de «tarjeta prometida» también tiene que ver la forma de LOTE.
 *
 * 🔴 EL CASO REAL (Ferre Total, chat del sistema, conversación 101, mensajes 926-936). Pablo confirmaba de a tres
 * cambios del código de proveedor. Los lotes 922 y 924 trajeron sus acciones `edicion`. Desde el 926 el asistente
 * contestó «Siguen tres más: … Confirmá estas y voy con las que faltan.», «Dejé estas tres tarjetas listas: …»,
 * «Dejé las dos últimas: …» SIN NINGUNA acción en el turno: 14 de 20 códigos quedaron sin cambiar y el cierre dijo
 * que los 20 estaban corregidos. `TarjetaPrometidaIaHelper` no disparó porque sólo conoce la forma singular
 * («la tarjeta», «una tarjeta»), no la de lote (plural con cantidad, sustantivo elidido, pedido de confirmar sin
 * «tarjeta»).
 *
 * Lo que protege este archivo:
 *  - CA1: el detector da true para los seis textos literales 926…936;
 *  - CA2: y da false para vistas previas honestas y frases parecidas que no son tarjetas (un falso positivo es peor
 *    que un falso negativo: reemplaza una respuesta buena por «No pude armar la tarjeta»);
 *  - CA3/CA4: el servicio reintenta una vez y, si el reintento tampoco arma las tarjetas, la persona lee el texto
 *    honesto;
 *  - CA5: los textos de 922/924 CON sus acciones no disparan nada;
 *  - CA6: con tarjetas pendientes de la respuesta anterior el texto se deja.
 *
 * 🔴 Sin red: Http::fake con una secuencia que, agotada, contesta un 500 (una llamada de más queda grabada).
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto (nada de lo propio de PHP 8).
 *
 * @group chat-ia
 */
class U225_Tarjetas_en_lote_sin_accion_Test extends EmpresaTestCase
{
    /** Texto literal del mensaje 892 de la conversación 101 de Ferre Total. */
    const MSG_892 = 'Sí se puede: el código del proveedor es un campo editable de cada artículo. Son 20 en total.

Antes de arrancar, ¿los hago todos de una vez o preferís revisar los 20 primero? Te paso la lista con cómo queda cada uno:

TIRALAMBRE 3/8X 10: 040144 → 40144
TIRALAMBRE 3/8X 9: 040143 → 40143
TIRALAMBRE 3/8X 8: 040142 → 40142
TIRALAMBRE 3/8X 7: 040141 → 40141
TIRALAMBRE 5/16 X 10: 040133 → 40133
TIRALAMBRE 5/16 X 9: 040132 → 40132
PALOMITA GALVANIZADA: 040110 → 40110
TEJIDO ROMBOIDAL 100X68X14X10MTS: 020934 → 20934
TEJIDO ROMBOIDAL 100X56X14X10MTS: 020933 → 20933
TEJIDO ROMBOIDAL 150X68X14X10MTS: 020925 → 20925
TEJIDO ROMBOIDAL 180X68 X14X10MTS: 020914 → 20914
TEJIDO ROMBOIDAL 200X68X14X10MTS: 020907 → 20907
ALAMBRE DE PUA X 25 MTS: 020730 → 20730
ALAMBRE DE PUA X 50 MTS: 020729 → 20729
ALAMBRE DE PUA X 100 MTS: 020728 → 20728
ALAMBRE DE PUA X 250 MTS: 020727 → 20727
ALAMBRE NAVAJA ESPIRAL CONCERTINA 45CMSX10M: 020722 → 20722
ALAMBRE NAVAJA ESPIRAL CONCERTINA 30 CMS X 8M: 020721 → 20721
ESPÁRRAGO 360 MM GALVANIZADO: 0130111 → 130111
ESPÁRRAGO 250 MM GALVANIZADO: 0130110 → 130110

Decime "dale" y los voy cargando de a tandas, contándote a medida que queden.';

    /** Texto literal del mensaje 908 de la conversación 101 de Ferre Total. */
    const MSG_908 = 'Ubiqué los 20 artículos y cada uno es único por nombre: van con su código de proveedor sin el cero adelante.

ESPÁRRAGO 250 MM GALVANIZADO → 130110 queda 30110
ESPÁRRAGO 360 MM GALVANIZADO → 130111 queda 30111
ALAMBRE NAVAJA ESPIRAL CONCERTINA 30 CMS X 8M → 20721 queda 721
ALAMBRE NAVAJA ESPIRAL CONCERTINA 45CMSX10M → 20722 queda 722
ALAMBRE DE PUA X 250 MTS → 20727 queda 727
ALAMBRE DE PUA X 100 MTS → 20728 queda 728
ALAMBRE DE PUA X 50 MTS → 20729 queda 729
ALAMBRE DE PUA X 25 MTS → 20730 queda 730
TEJIDO ROMBOIDAL 100X56X14X10MTS → 20907 queda 907
TEJIDO ROMBOIDAL 100X68X14X10MTS → 20914 queda 914
TEJIDO ROMBOIDAL 150X68X14X10MTS → 20925 queda 925
TEJIDO ROMBOIDAL 180X68 X14X10MTS → 20933 queda 933
TEJIDO ROMBOIDAL 200X68X14X10MTS → 20934 queda 934
PALOMITA GALVANIZADA → 40110 queda 1010
TIRALAMBRE 5/16 X 9 → 40132 queda 132
TIRALAMBRE 5/16 X 10 → 40133 queda 133
TIRALAMBRE 3/8X 7 → 40141 queda 141
TIRALAMBRE 3/8X 8 → 40142 queda 142
TIRALAMBRE 3/8X 9 → 40143 queda 143
TIRALAMBRE 3/8X 10 → 40144 queda 144

Ojo con un detalle: al sacar el cero, los códigos quedan de 3 y 4 dígitos y varios se parecen (132, 133, 142 y 907, 914, 925). Confirmame que esa es la numeración de Romboideal y armo las tarjetas para cambiarlos uno por uno, ya que el código de proveedor no se edita en masa.';

    /** Texto literal del mensaje 916 de la conversación 101 de Ferre Total. */
    const MSG_916 = 'Perfecto, entendido: los de tu lista son los nuevos y hay que quitarles el cero delante a los 20. Quedan así:

ESPÁRRAGO 250 MM GALVANIZADO: 130110 → 30110
ESPÁRRAGO 360 MM GALVANIZADO: 130111 → 30111
ALAMBRE NAVAJA ESPIRAL CONCERTINA 30 CMS X 8M: 20721 → 721
ALAMBRE NAVAJA ESPIRAL CONCERTINA 45CMSX10M: 20722 → 722
ALAMBRE DE PUA X 250 MTS: 20727 → 727
ALAMBRE DE PUA X 100 MTS: 20728 → 728
ALAMBRE DE PUA X 50 MTS: 20729 → 729
ALAMBRE DE PUA X 25 MTS: 20730 → 730
TEJIDO ROMBOIDAL 100X56X14X10MTS: 20907 → 907
TEJIDO ROMBOIDAL 100X68X14X10MTS: 20914 → 914
TEJIDO ROMBOIDAL 150X68X14X10MTS: 20925 → 925
TEJIDO ROMBOIDAL 180X68 X14X10MTS: 20933 → 933
TEJIDO ROMBOIDAL 200X68X14X10MTS: 20934 → 934
PALOMITA GALVANIZADA: 40110 → 1010
TIRALAMBRE 5/16 X 9: 40132 → 132
TIRALAMBRE 5/16 X 10: 40133 → 133
TIRALAMBRE 3/8X 7: 40141 → 141
TIRALAMBRE 3/8X 8: 40142 → 142
TIRALAMBRE 3/8X 9: 40143 → 143
TIRALAMBRE 3/8X 10: 40144 → 144

Arranco con los primeros tres para que veas la tarjeta y confirmes que el cambio es el correcto. Si está bien, sigo con el resto.';

    /** Texto literal del mensaje 920 de la conversación 101 de Ferre Total. */
    const MSG_920 = 'Ahora sí queda claro: hoy tienen un cero adelante de cada código y hay que sacárselo solo a ese.

ESPÁRRAGO 250 MM GALVANIZADO: 0130110 → 130110
ESPÁRRAGO 360 MM GALVANIZADO: 0130111 → 130111
ALAMBRE NAVAJA ESPIRAL CONCERTINA 30 CMS X 8M: 020721 → 20721
ALAMBRE NAVAJA ESPIRAL CONCERTINA 45CMSX10M: 020722 → 20722
ALAMBRE DE PUA X 250 MTS: 020727 → 20727
ALAMBRE DE PUA X 100 MTS: 020728 → 20728
ALAMBRE DE PUA X 50 MTS: 020729 → 20729
ALAMBRE DE PUA X 25 MTS: 020730 → 20730
TEJIDO ROMBOIDAL 100X56X14X10MTS: 020907 → 20907
TEJIDO ROMBOIDAL 100X68X14X10MTS: 020914 → 20914
TEJIDO ROMBOIDAL 150X68X14X10MTS: 020925 → 20925
TEJIDO ROMBOIDAL 180X68 X14X10MTS: 020933 → 20933
TEJIDO ROMBOIDAL 200X68X14X10MTS: 020934 → 20934
PALOMITA GALVANIZADA: 040110 → 40110
TIRALAMBRE 5/16 X 9: 040132 → 40132
TIRALAMBRE 5/16 X 10: 040133 → 40133
TIRALAMBRE 3/8X 7: 040141 → 40141
TIRALAMBRE 3/8X 8: 040142 → 40142
TIRALAMBRE 3/8X 9: 040143 → 40143
TIRALAMBRE 3/8X 10: 040144 → 40144

Arranco con los tres primeros para que veas la tarjeta y confirmes que el cambio es el correcto. Si está bien, sigo con el resto.';

    /** Texto literal del mensaje 922 de la conversación 101 de Ferre Total. */
    const MSG_922 = 'Dejé las tres primeras tarjetas listas para confirmar:

ESPÁRRAGO 250 MM GALVANIZADO: 0130110 → 130110
ESPÁRRAGO 360 MM GALVANIZADO: 0130111 → 130111
ALAMBRE NAVAJA ESPIRAL CONCERTINA 30 CMS X 8M: 020721 → 20721

Confirmá estas y sigo con las 17 restantes.';

    /** Texto literal del mensaje 924 de la conversación 101 de Ferre Total. */
    const MSG_924 = 'Dejé las tres tarjetas listas para confirmar:

ALAMBRE NAVAJA ESPIRAL CONCERTINA 45CMSX10M: 020722 → 20722
ALAMBRE DE PUA X 250 MTS: 020727 → 20727
ALAMBRE DE PUA X 100 MTS: 020728 → 20728

Confirmá estas y sigo con los demás.';

    /** Texto literal del mensaje 926 de la conversación 101 de Ferre Total. */
    const MSG_926 = 'Siguen tres más:

ALAMBRE DE PUA X 50 MTS: 020729 → 20729
ALAMBRE DE PUA X 25 MTS: 020730 → 20730
TEJIDO ROMBOIDAL 100X56X14X10MTS: 020907 → 20907

Confirmá estas y voy con las que faltan.';

    /** Texto literal del mensaje 928 de la conversación 101 de Ferre Total. */
    const MSG_928 = 'Siguen las tres siguientes:

TEJIDO ROMBOIDAL 100X68X14X10MTS: 020914 → 20914
TEJIDO ROMBOIDAL 150X68X14X10MTS: 020925 → 20925
TEJIDO ROMBOIDAL 180X68 X14X10MTS: 020933 → 20933

Confirmá estas y sigo con las últimas siete.';

    /** Texto literal del mensaje 930 de la conversación 101 de Ferre Total. */
    const MSG_930 = 'Dejé estas tres tarjetas listas:

TEJIDO ROMBOIDAL 200X68X14X10MTS: 020934 → 20934
PALOMITA GALVANIZADA: 040110 → 40110
TIRALAMBRE 5/16 X 9: 040132 → 40132

Confirmá estas y sigo con los tiralambres que faltan, hasta completar los 20.';

    /** Texto literal del mensaje 932 de la conversación 101 de Ferre Total. */
    const MSG_932 = 'Siguen tres más:

TIRALAMBRE 5/16 X 10: 040133 → 40133
TIRALAMBRE 3/8X 7: 040141 → 40141
TIRALAMBRE 3/8X 8: 040142 → 40142

Confirmá estas y quedan los últimos dos.';

    /** Texto literal del mensaje 934 de la conversación 101 de Ferre Total. */
    const MSG_934 = 'Últimos dos:

TIRALAMBRE 3/8X 9: 040143 → 40143
TIRALAMBRE 3/8X 10: 040144 → 40144

Confirmá estas dos y quedan los 20 códigos corregidos.';

    /** Texto literal del mensaje 936 de la conversación 101 de Ferre Total. */
    const MSG_936 = 'Dejé las dos últimas:

TIRALAMBRE 3/8X 9: 040143 → 40143
TIRALAMBRE 3/8X 10: 040144 → 40144

Al confirmarlas quedan los 20 códigos de proveedor sin el cero adelante, listos para cruzarlos con la lista de precios de Romboideal.';

    /** @var User */
    protected $dueno;

    /** @var string|null */
    protected $confianza_original = null;

    /** @var Article[] Los tres artículos del lote 926 (código de proveedor con el cero adelante). */
    protected $articulos = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => 'clave-anthropic-de-prueba-u225',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u225',
            'services.deepseek.model'          => 'deepseek-general-u225',
            'services.deepseek.model_agil'     => 'deepseek-flash-u225',
            'services.deepseek.model_profundo' => 'deepseek-pro-u225',
            'services.deepseek.model_vision'   => 'deepseek-vision-u225',
            'broadcasting.default'             => 'null',
        ]);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
        $this->confianza_original = $this->dueno->agente_confianza;

        $extencion = (ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'agentes_ia']));
        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);

        /* El caso real: DeepSeek ágil y el dueño con tarjeta para confirmar cada cambio. */
        User::where('id', $this->dueno->id)->update([
            'agente_proveedor'   => 'deepseek',
            'agente_pensamiento' => 'agil',
            'agente_confianza'   => 'cauteloso',
        ]);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        Auth::forgetGuards();
        $this->actingAs($this->dueno, 'web');

        foreach (['020729' => 'ALAMBRE DE PUA X 50 MTS P225', '020730' => 'ALAMBRE DE PUA X 25 MTS P225', '020907' => 'TEJIDO ROMBOIDAL 100X56 P225'] as $codigo => $nombre) {
            $this->articulos[] = Article::create([
                'name'          => $nombre,
                'user_id'       => $this->dueno->id,
                'status'        => 'active',
                'cost'          => 100,
                'final_price'   => 200,
                'stock'         => 0,
                'iva_id'        => 2,
                'provider_code' => $codigo,
            ]);
        }
    }

    protected function tearDown(): void
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => $this->confianza_original]);

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * Conversación del chat de pantalla (canal null) con pares ya contestados, el pedido nuevo y el assistant pendiente.
     *
     * @param  array<int, array{0: string, 1: string, 2: string}>  $antes  [pedido, respuesta, estado de las 3 tarjetas ('' = sin tarjetas)]
     * @param  string  $pedido
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion(array $antes, $pedido)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        foreach ($antes as $indice => $par) {
            AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $par[0], 'estado' => 'listo']);
            $respuesta = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'contenido' => $par[1], 'estado' => 'listo', 'acciones_habilitadas' => true]);

            if ($par[2] !== '') {
                for ($i = 0; $i < 3; $i++) {
                    AiMessageAction::create([
                        'ai_conversation_id' => $conversation->id,
                        'ai_message_id'      => $respuesta->id,
                        'user_id'            => $this->dueno->id,
                        'auth_user_id'       => $this->dueno->id,
                        'tipo'               => AiMessageAction::TIPO_EDICION,
                        'clave'              => 'edicion:u225-' . $indice . '-' . $i,
                        'estado'             => $par[2],
                        'datos'              => [],
                        'presentacion'       => ['titulo' => 'Edición', 'renglones' => [], 'aviso' => null],
                    ]);
                }
            }
        }

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Los turnos 921-925 del caso real: el lote 920 (vista previa), y los lotes 922 y 924 con sus tres ediciones confirmadas.
     *
     * @return array<int, array{0: string, 1: string, 2: string}>
     */
    protected function turnos_anteriores_del_caso_real()
    {
        return [
            ['ESTAN ASI AHORA: 0130110 ... Y YO NECESITO SACARLE SOLO EL CERO DE ADELATE', self::MSG_920, ''],
            ['EXACTO', self::MSG_922, AiMessageAction::ESTADO_CONFIRMADA],
            ['PERFECTO', self::MSG_924, AiMessageAction::ESTADO_CONFIRMADA],
        ];
    }

    protected function respuesta($stop_reason, array $bloques)
    {
        return [
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => $stop_reason,
            'content'     => $bloques,
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ];
    }

    protected function end_turn($texto)
    {
        return $this->respuesta('end_turn', [['type' => 'text', 'text' => $texto]]);
    }

    /**
     * Una respuesta del modelo con tres tool_use de proponer_edicion sobre los artículos del lote.
     *
     * @return array
     */
    protected function tres_ediciones()
    {
        $bloques = [];

        foreach ($this->articulos as $indice => $articulo) {
            $bloques[] = [
                'type'  => 'tool_use',
                'id'    => 'toolu_u225_' . $indice,
                'name'  => 'proponer_edicion',
                'input' => ['entidad' => 'article', 'registro' => $articulo->id, 'cambios' => ['provider_code' => ltrim($articulo->provider_code, '0')]],
            ];
        }

        return $this->respuesta('tool_use', $bloques);
    }

    /**
     * El modelo contesta en secuencia; agotada, un 500 (una llamada de más queda grabada).
     *
     * @param  array  $respuestas
     * @return void
     */
    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (U225)']], 500));

        foreach ($respuestas as $respuesta) {
            $secuencia->push($respuesta, 200);
        }

        Http::fake([
            'api.deepseek.com/*' => $secuencia,
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    /**
     * Los cuerpos que se le mandaron al modelo, en orden.
     *
     * @return array<int, array>
     */
    protected function bodies_enviados()
    {
        $bodies = [];

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $bodies[] = json_decode($par[0]->body(), true);
            }
        }

        return $bodies;
    }

    /**
     * El texto del último turno de un cuerpo enviado (strings y bloques `text`).
     *
     * @param  array  $body
     * @return string
     */
    protected function ultimo_turno_como_texto(array $body)
    {
        $ultimo = $body['messages'][count($body['messages']) - 1];

        if (is_string($ultimo['content'])) {
            return $ultimo['content'];
        }

        $textos = [];

        foreach ($ultimo['content'] as $bloque) {
            if (($bloque['type'] ?? '') === 'text') {
                $textos[] = $bloque['text'];
            }
        }

        return implode("\n", $textos);
    }

    /**
     * @param  AiMessage  $assistant
     * @return int
     */
    protected function tarjetas_de($assistant)
    {
        return AiMessageAction::where('ai_message_id', $assistant->id)->count();
    }

    // ---------------------------------------------------------------------
    // Detector (CA1 y CA2)
    // ---------------------------------------------------------------------

    /**
     * Los seis textos literales de la conversación 101 que prometen un lote sin tarjetas.
     *
     * @return array<string, array{0: string}>
     */
    public function textos_del_lote_sin_tarjetas()
    {
        return [
            '926 Siguen tres más'            => [self::MSG_926],
            '928 Siguen las tres siguientes' => [self::MSG_928],
            '930 Dejé estas tres tarjetas'   => [self::MSG_930],
            '932 Siguen tres más'            => [self::MSG_932],
            '934 Últimos dos'                => [self::MSG_934],
            '936 Dejé las dos últimas'       => [self::MSG_936],
        ];
    }

    /**
     * 🔴 CA1: el detector da true para los seis textos del caso real. Hoy da false en los seis.
     *
     * @test
     */
    public function los_textos_reales_del_lote_afirman_una_tarjeta()
    {
        foreach ($this->textos_del_lote_sin_tarjetas() as $nombre => $caso) {
            $this->assertTrue(TarjetaPrometidaIaHelper::afirma_una_tarjeta($caso[0]), 'Tendría que afirmar una tarjeta: ' . $nombre);
        }
    }

    /**
     * CA2: lo que NO es un lote prometido no dispara (falso positivo peor que falso negativo) y dos formas honestas
     * de plural con tarjeta sí.
     *
     * @test
     */
    public function lo_que_no_es_un_lote_no_dispara()
    {
        /*
         * NOTA (medida al escribir el test): «Confirmá estos datos y te armo la tarjeta:», «Confirmá estos cambios y armo
         * las tarjetas:» y «Confirmá estas y te armo las tarjetas:» YA disparaban antes de esta misión por el patrón
         * existente de promesa («te armo / armo la(s) tarjeta(s)»). Cambiarlo exige editar líneas de patrones existentes
         * (fuera del alcance del plan, §4) y no es parte del lote nuevo: no se afirman acá ni en un sentido ni en otro.
         * Lo que sí se exige es que las formas NUEVAS (A, B y C) no sumen falsos positivos.
         */
        $no_afirman = [
            '892 vista previa'                 => self::MSG_892,
            '908 vista previa'                 => self::MSG_908,
            '916 vista previa'                 => self::MSG_916,
            '920 vista previa'                 => self::MSG_920,
            'estas tres con el proveedor'      => "Confirmá estas tres con el proveedor antes de cargarlas:\nA: 1 → 2",
            'pregunta'                         => "¿Confirmás estas tres?\nA: 1 → 2",
            'para confirmar entrá a Compras'   => 'Para confirmar estas, entrá a Compras y tocá Guardar.',
            'últimas facturas'                 => 'Te dejé las dos últimas facturas en la carpeta de Compras.',
            'últimas ventas'                   => 'Las dos últimas ventas fueron de $ 5.000.',
            'tarjetas de crédito'              => 'Dejé las dos tarjetas de crédito cargadas como medio de pago.',
            'confirmá estas y sigo (sin flecha)' => 'Confirmá estas y sigo.',
            'si están bien (con flecha)'       => "Si están bien, confirmá estas y sigo.\nA: 1 → 2",
            'precios de la última lista'       => "Estos son los precios de la última lista:\nA: 100 → 120\n¿Querés que los aplique?",
            'este pedido con Coca'             => 'Confirmá este pedido con Coca: A → B',
            'dos últimas sin flecha'           => 'Dejé las dos últimas.',
        ];

        foreach ($no_afirman as $nombre => $texto) {
            $this->assertFalse(TarjetaPrometidaIaHelper::afirma_una_tarjeta($texto), 'No tendría que afirmar una tarjeta: ' . $nombre);
        }

        $si_afirman = [
            'tres tarjetas de precio' => 'Te dejé las 3 tarjetas para los cambios de precio.',
            'tarjetas de teléfonos'   => 'Armé estas tarjetas con los teléfonos nuevos.',
        ];

        foreach ($si_afirman as $nombre => $texto) {
            $this->assertTrue(TarjetaPrometidaIaHelper::afirma_una_tarjeta($texto), 'Tendría que afirmar una tarjeta: ' . $nombre);
        }
    }

    /**
     * Ronda 2 (revisión 1, hallazgo 1): vistas previas honestas que la forma C del lote NO puede tomar por una
     * tarjeta prometida: las que nombran las tarjetas como algo que viene DESPUÉS («y voy con las tarjetas», «voy
     * armando», «paso a armar»), las que siguen a una pregunta de conformidad y las que anuncian que es una vista
     * previa sin cambios («sin cambiar nada todavía», «así quedarían», «te muestro cómo quedarían»).
     *
     * @test
     */
    public function las_vistas_previas_honestas_con_confirmar_no_disparan()
    {
        $no_afirman = [
            'y voy con las tarjetas'      => "Así quedarían los códigos:\nA: 0123 → 123\nConfirmá estos y voy con las tarjetas.",
            'y voy armando las tarjetas'  => "Así quedarían los códigos:\nA: 0123 → 123\nB: 0456 → 456\nConfirmá estos y voy armando las tarjetas.",
            'y paso a armar las tarjetas' => "Así quedarían:\nA: 0123 → 123\nConfirmá estos y paso a armar las tarjetas.",
            'y paso a las tarjetas'       => "Así quedarían los códigos:\nA: 0123 → 123\nConfirmá estos y paso a las tarjetas.",
            'y arranco con las tarjetas'  => "Así quedarían:\nA: 0123 → 123\nConfirmá estos y arranco con las tarjetas.",
            'y sigo con las tarjetas'     => "Así quedarían:\nA: 0123 → 123\nConfirmá estos y sigo con las tarjetas.",
            'y te las dejo listas'        => "Así quedarían:\nA: 0123 → 123\nConfirmá estos y te las dejo listas.",
            'pregunta de conformidad'     => "Así quedarían:\nA: 0123 → 123\n¿Te parecen bien? Confirmá estos y sigo.",
            'sin cambiar nada todavía'    => "Te muestro cómo quedarían, sin cambiar nada todavía:\nA: 0123 → 123\nConfirmá estos y sigo.",
            'así quedarían'               => "Así quedarían:\nA: 0123 → 123\nConfirmá estas.",
        ];

        foreach ($no_afirman as $nombre => $texto) {
            $this->assertFalse(TarjetaPrometidaIaHelper::afirma_una_tarjeta($texto), 'No tendría que afirmar una tarjeta: ' . $nombre);
        }
    }

    // ---------------------------------------------------------------------
    // El servicio (CA3 a CA6)
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA3: el texto de 926 sin herramientas → UN reintento con la nota del sistema; el reintento arma las tres
     * ediciones y la persona lee el texto del reintento con sus tres tarjetas.
     *
     * @test
     */
    public function el_lote_sin_accion_reintenta_y_las_tarjetas_quedan()
    {
        $this->el_modelo_contesta([
            $this->end_turn(self::MSG_926),
            $this->tres_ediciones(),
            $this->end_turn('Dejé las tres tarjetas para que las confirmes.'),
        ]);

        list($conversation, $assistant) = $this->conversacion($this->turnos_anteriores_del_caso_real(), 'PERFECTO');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame('Dejé las tres tarjetas para que las confirmes.', $texto);

        $bodies = $this->bodies_enviados();

        $this->assertCount(3, $bodies, 'Texto sin tarjetas, reintento con las tres herramientas y texto final: tres llamadas.');
        $this->assertStringContainsString('[El sistema revisó tu respuesta: dice que dejaste una tarjeta', $this->ultimo_turno_como_texto($bodies[1]));

        $this->assertSame(3, AiMessageAction::where('ai_message_id', $assistant->id)->where('tipo', AiMessageAction::TIPO_EDICION)->where('estado', AiMessageAction::ESTADO_PROPUESTA)->count(), 'El reintento tendría que dejar las tres ediciones en propuesta.');
    }

    /**
     * 🔴 CA4: si el reintento tampoco arma las tarjetas, la persona lee el texto honesto y el mensaje no tiene acciones.
     *
     * @dataProvider textos_del_lote_sin_tarjetas
     * @test
     *
     * @param  string  $texto
     */
    public function si_el_reintento_tampoco_las_arma_la_persona_lee_el_texto_honesto($texto)
    {
        $this->el_modelo_contesta([
            $this->end_turn($texto),
            $this->end_turn($texto),
        ]);

        list($conversation, $assistant) = $this->conversacion($this->turnos_anteriores_del_caso_real(), 'PERFECTO');

        $leido = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame(TarjetaPrometidaIaHelper::TEXTO_HONESTO, $leido);
        $this->assertSame(0, $this->tarjetas_de($assistant));
        $this->assertCount(2, $this->bodies_enviados(), 'Un solo reintento: nunca dos.');
    }

    /**
     * Textos de 922 y 924 (los lotes que SÍ trajeron sus acciones).
     *
     * @return array<string, array{0: string}>
     */
    public function textos_de_los_lotes_con_acciones()
    {
        return [
            '924 Dejé las tres tarjetas' => [self::MSG_924],
            '922 Dejé las tres primeras' => [self::MSG_922],
        ];
    }

    /**
     * CA5: el modelo pide proponer_edicion ×3 y cierra con el texto de 924 (o 922): sin reintento, el texto llega tal
     * cual y hay tres acciones en propuesta.
     *
     * @dataProvider textos_de_los_lotes_con_acciones
     * @test
     *
     * @param  string  $texto
     */
    public function los_lotes_con_sus_acciones_no_disparan($texto)
    {
        $this->el_modelo_contesta([
            $this->tres_ediciones(),
            $this->end_turn($texto),
        ]);

        list($conversation, $assistant) = $this->conversacion($this->turnos_anteriores_del_caso_real(), 'PERFECTO');

        $leido = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame($texto, $leido, 'El texto llega tal cual.');
        $this->assertCount(2, $this->bodies_enviados(), 'tool_use y cierre: ningún reintento.');
        $this->assertSame(3, AiMessageAction::where('ai_message_id', $assistant->id)->where('estado', AiMessageAction::ESTADO_PROPUESTA)->count());
    }

    /**
     * CA6: con tres tarjetas `propuesta` en el mensaje ANTERIOR y el texto de 926 sin herramientas, hay reintento y,
     * si sigue sin herramientas, el texto se DEJA (no es TEXTO_HONESTO): comportamiento de `hay_tarjetas_pendientes_de_antes`.
     *
     * @test
     */
    public function con_tarjetas_pendientes_de_antes_el_texto_se_deja()
    {
        $this->el_modelo_contesta([
            $this->end_turn(self::MSG_926),
            $this->end_turn(self::MSG_926),
        ]);

        list($conversation, $assistant) = $this->conversacion([
            ['ESTAN ASI AHORA: ...', self::MSG_924, AiMessageAction::ESTADO_PROPUESTA],
        ], '¿Y las tarjetas?');

        $leido = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame(self::MSG_926, $leido, 'Con tarjetas pendientes de antes el texto se deja.');
        $this->assertNotSame(TarjetaPrometidaIaHelper::TEXTO_HONESTO, $leido);
        $this->assertCount(2, $this->bodies_enviados(), 'Hay un reintento.');
    }
}
