<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\PropuestaPresupuestoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\TranscripcionDeFotosIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Brand;
use App\Models\Client;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261215 (A3, U4) — armar un presupuesto desde la foto de una lista.
 *
 * 🔴 EL CASO REAL (San Cayetano, conv 110, msgs 287–300): Ernesto mandó la foto de una lista de materiales y pidió «hacer presupuesto» para
 * consumidor final. En siete turnos el asistente nunca dijo qué leía en la foto: pidió palabras clave o códigos y el presupuesto quedó sin
 * hacer. Tres causas: (1) el modelo que transcribe la foto tiene prohibido transcribir «cantidades ni renglones» de «cualquier comprobante» y una
 * lista de materiales puede caer ahí; (2) `proponer_presupuesto` corta en el PRIMER renglón que no existe y no dice nada de los demás; (3) la foto
 * deja de viajar a los pocos mensajes y la lectura se perdía («desde "De TUBONOR", el cuarto mensaje, el modelo ya no tenía la foto»).
 *
 * Lo que fija este archivo (CA15–CA19 del PLAN):
 *  - CA15  una lista de 4 renglones (1 seguro, 2 ambiguos, 1 inexistente) devuelve `faltan` con `lectura` de los 4, en orden, con su estado y
 *          sus candidatos, y ninguna tarjeta;
 *  - CA16  la misma lista con `solo_lo_seguro` arma la tarjeta con el seguro y lista los otros 3 afuera;
 *  - CA17  `marca` se aplica a los renglones sin id (el que ya tenía `articulo_id` no cambia); una marca que ningún artículo tiene no vuelve
 *          «seguro» a nadie;
 *  - CA18  cinco mensajes después de la foto, el historial que viaja al modelo todavía trae los renglones leídos con su cantidad;
 *  - CA19  el pedido de transcripción lleva la excepción de las listas, conserva la regla de facturas y cambia la clave del caché.
 *
 * El modelo no interviene: se llama a la herramienta por el despacho real. Nada sale a la red. PHP 7.4.
 *
 * @group chat-ia
 */
class A3_Presupuesto_desde_la_foto_de_una_lista_Test extends EmpresaTestCase
{
    /** @var User */
    protected $dueno;

    /** @var array<int, ExtencionEmpresa> Extensiones enganchadas por este archivo. */
    protected $extensiones_enganchadas = [];

    /** @var array<string, Article> Los artículos del escenario por clave corta. */
    protected $articulos = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-deepseek-de-prueba-a3', 'broadcasting.default' => 'null']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->dar_extension('agentes_ia');
        $this->dar_extension(PropuestaPresupuestoIaHelper::EXTENSION);

        User::where('id', $this->dueno->id)->update(['agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'agil', 'agente_confianza' => 'cauteloso']);
        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        Auth::forgetGuards();
        Auth::shouldUse('web');
        $this->actingAs($this->dueno, 'web');

        Client::create(['name' => 'CONSUMIDOR FINAL A3', 'user_id' => $this->dueno->id]);

        $awaduct = Brand::create(['name' => 'Awaduct', 'user_id' => $this->dueno->id]);
        $tigre   = Brand::create(['name' => 'Tigre', 'user_id' => $this->dueno->id]);

        // 1 seguro: un único artículo con ese nombre.
        $this->articulos['cano'] = $this->crear_articulo_a3('CAÑO PVC 40 X 4M', 4000, null);
        // 2 ambiguos: dos artículos encajan con lo que dice la lista.
        $this->articulos['rejilla_1'] = $this->crear_articulo_a3('REJILLA PVC 10x10', 1500, null);
        $this->articulos['rejilla_2'] = $this->crear_articulo_a3('REJILLAS PVC P/PIL.PATIO 10x10', 2500, null);
        $this->articulos['codo_90']   = $this->crear_articulo_a3('CODO PVC 40 90 GRADOS', 800, null);
        $this->articulos['codo_45']   = $this->crear_articulo_a3('CODO PVC 40 45 GRADOS', 700, null);
        // La marca: el mismo tubo de dos marcas.
        $this->articulos['tubo_awaduct'] = $this->crear_articulo_a3('TUBO PVC 40 MM X 4M', 3000, $awaduct->id);
        $this->articulos['tubo_tigre']   = $this->crear_articulo_a3('TUBO PVC 40 MM X 4M REFORZADO', 3500, $tigre->id);
    }

    protected function tearDown(): void
    {
        foreach ($this->extensiones_enganchadas as $extencion) {
            $this->dueno->extencions()->detach($extencion->id);
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * @param  string  $slug
     * @return void
     */
    protected function dar_extension($slug)
    {
        $extencion = ExtencionEmpresa::where('slug', $slug)->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');

        $this->extensiones_enganchadas[] = $extencion;
    }

    /**
     * Un artículo del dueño con el precio fijo dado.
     *
     * @param  string  $nombre
     * @param  int|float  $precio
     * @param  int|null  $brand_id
     * @return Article
     */
    protected function crear_articulo_a3($nombre, $precio, $brand_id)
    {
        return Article::create([
            'name' => $nombre, 'user_id' => $this->dueno->id, 'status' => 'active', 'final_price' => $precio,
            'cost' => $precio / 2, 'stock' => 100, 'iva_id' => 2, 'brand_id' => $brand_id,
        ]);
    }

    /**
     * Una conversación del panel con el pedido y el assistant pendiente (con las herramientas de carga).
     *
     * @param  string  $pedido
     * @param  AiConversation|null  $conversation
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido, $conversation = null)
    {
        if (is_null($conversation)) {
            $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);
        }

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * Llama a una herramienta de carga por el despacho real del bucle y devuelve lo que ve el modelo.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  string  $nombre
     * @param  array  $input
     * @return array
     */
    protected function herramienta($conversation, $assistant, $nombre, array $input)
    {
        $resultado = HerramientasDeCarga::ejecutar($nombre, $input, $conversation, $assistant);

        $cuerpo = json_decode($resultado['content'], true);

        return is_array($cuerpo) ? $cuerpo : ['_crudo' => (string) $resultado['content']];
    }

    /**
     * Los renglones de la lista de la foto: 1 seguro, 2 ambiguos y 1 que no existe, en este orden.
     *
     * @return array
     */
    protected function lista_de_cuatro_renglones()
    {
        return [
            'cliente' => 'consumidor final a3',
            'items'   => [
                ['articulo' => 'caño pvc 40 x 4m', 'cantidad' => 3],
                ['articulo' => 'rejilla 10x10', 'cantidad' => 2],
                ['articulo' => 'codo 40', 'cantidad' => 6],
                ['articulo' => 'tanque de fibrocemento 500 litros', 'cantidad' => 1],
            ],
        ];
    }

    /**
     * Los ids de los artículos de la tarjeta de un presupuesto.
     *
     * @param  int  $tarjeta_id
     * @return array<int, int>
     */
    protected function ids_de_la_tarjeta($tarjeta_id)
    {
        $ids = [];

        foreach (AiMessageAction::find($tarjeta_id)->datos['payload']['articles'] as $articulo) {
            $ids[] = (int) $articulo['id'];
        }

        sort($ids);

        return $ids;
    }

    // ---------------------------------------------------------------------
    // CA15 y CA16
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA15: una lista de 4 renglones (1 seguro, 2 ambiguos, 1 inexistente) devuelve `faltan` con `lectura` de los 4 en orden, su estado y
     * sus candidatos (hasta 3), conserva `ya_resueltos` y las `opciones`, y NO deja ninguna tarjeta.
     *
     * @test
     */
    public function ca15_la_lista_con_dudas_devuelve_la_lectura_completa_y_ninguna_tarjeta()
    {
        list($conversation, $assistant) = $this->conversacion('Hacé un presupuesto para consumidor final con la lista de la foto');

        $r = $this->herramienta($conversation, $assistant, 'proponer_presupuesto', $this->lista_de_cuatro_renglones());

        $texto = json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->assertFalse($r['ok'], $texto);
        $this->assertNotEmpty($r['faltan'], 'Falta decidir: ' . $texto);
        $this->assertArrayHasKey('lectura', $r, 'Lo que se leyó, renglón por renglón: ' . $texto);
        $this->assertCount(4, $r['lectura']);

        $this->assertSame([1, 2, 3, 4], array_map('intval', array_column($r['lectura'], 'n')), 'En el orden de la lista.');
        $this->assertSame(['seguro', 'dudoso', 'dudoso', 'no_encontrado'], array_column($r['lectura'], 'estado'));
        $this->assertSame(['caño pvc 40 x 4m', 'rejilla 10x10', 'codo 40', 'tanque de fibrocemento 500 litros'], array_column($r['lectura'], 'pedido'));
        $this->assertEquals([3, 2, 6, 1], array_column($r['lectura'], 'cantidad'));

        $seguro = $r['lectura'][0];

        $this->assertSame((int) $this->articulos['cano']->id, (int) $seguro['articulo_id']);
        $this->assertSame('CAÑO PVC 40 X 4M', $seguro['articulo']);

        $rejilla = $r['lectura'][1];

        $this->assertCount(2, $rejilla['candidatos']);
        $this->assertEqualsCanonicalizing(
            [(int) $this->articulos['rejilla_1']->id, (int) $this->articulos['rejilla_2']->id],
            array_map('intval', array_column($rejilla['candidatos'], 'articulo_id'))
        );

        $this->assertCount(2, $r['lectura'][2]['candidatos'], 'Los dos codos.');
        $this->assertSame([], $r['lectura'][3]['candidatos'], 'Nada se le parece: sin candidatos.');
        $this->assertArrayNotHasKey('articulo_id', $r['lectura'][3]);

        // Lo de siempre se conserva: lo ya resuelto y las opciones de los ambiguos.
        $this->assertCount(1, $r['ya_resueltos']);
        $this->assertSame((int) $this->articulos['cano']->id, (int) $r['ya_resueltos'][0]['articulo_id']);
        $this->assertNotEmpty($r['opciones']['articulos']);

        $this->assertStringContainsString('renglón por renglón', $r['nota_de_lectura']);
        $this->assertStringContainsString('SÓLO', $r['nota_de_lectura'], 'Se pregunta sólo por lo dudoso y lo no encontrado.');

        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'Con `faltan` no hay tarjeta.');
    }

    /**
     * CA15 (lo que no cambia): con UN solo renglón sin resolver el comportamiento es el de siempre (error del primer renglón, sin `lectura`).
     *
     * @test
     */
    public function ca15_con_un_solo_renglon_nada_cambia()
    {
        list($conversation, $assistant) = $this->conversacion('un tanque');

        $r = $this->herramienta($conversation, $assistant, 'proponer_presupuesto', [
            'cliente' => 'consumidor final a3',
            'items'   => [['articulo' => 'tanque de fibrocemento 500 litros', 'cantidad' => 1]],
        ]);

        $this->assertFalse($r['ok']);
        $this->assertArrayNotHasKey('lectura', $r);
        $this->assertStringContainsString('No encontré ningún artículo activo', (string) $r['error']);
    }

    /**
     * 🔴 CA16: la misma lista con `solo_lo_seguro` arma la tarjeta con el renglón seguro y lista los otros tres afuera (con su estado).
     *
     * @test
     */
    public function ca16_solo_lo_seguro_arma_la_tarjeta_y_lista_el_resto_afuera()
    {
        list($conversation, $assistant) = $this->conversacion('Armalo con lo que tengas seguro');

        $r = $this->herramienta($conversation, $assistant, 'proponer_presupuesto', array_merge($this->lista_de_cuatro_renglones(), ['solo_lo_seguro' => true]));

        $this->assertTrue(!empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame([(int) $this->articulos['cano']->id], $this->ids_de_la_tarjeta($r['tarjeta_id']), 'Sólo el renglón seguro.');

        $this->assertCount(3, $r['sin_incluir']);
        $this->assertSame(['dudoso', 'dudoso', 'no_encontrado'], array_column($r['sin_incluir'], 'estado'));
        $this->assertSame(['rejilla 10x10', 'codo 40', 'tanque de fibrocemento 500 litros'], array_column($r['sin_incluir'], 'pedido'));
        $this->assertSame(1, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
    }

    /**
     * CA16 (el borde): con `solo_lo_seguro` y NINGÚN renglón seguro no hay tarjeta; contesta `faltan` con la lectura.
     *
     * @test
     */
    public function ca16_sin_ningun_renglon_seguro_no_arma_nada()
    {
        list($conversation, $assistant) = $this->conversacion('Armalo con lo que tengas seguro');

        $r = $this->herramienta($conversation, $assistant, 'proponer_presupuesto', [
            'cliente'        => 'consumidor final a3',
            'solo_lo_seguro' => true,
            'items'          => [['articulo' => 'rejilla 10x10', 'cantidad' => 2], ['articulo' => 'tanque de fibrocemento 500 litros', 'cantidad' => 1]],
        ]);

        $this->assertFalse($r['ok']);
        $this->assertCount(2, $r['lectura']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
    }

    // ---------------------------------------------------------------------
    // CA17: la marca
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA17: con `marca: "Awaduct"` el renglón sin id («tubo pvc 40») se resuelve al artículo de esa marca (aunque sin la marca habría dos
     * candidatos) y el renglón que ya tenía `articulo_id` no cambia.
     *
     * @test
     */
    public function ca17_la_marca_resuelve_los_renglones_sin_id_y_no_toca_el_que_ya_tenia()
    {
        list($conversation, $assistant) = $this->conversacion('Todo de marca Awaduct');

        $r = $this->herramienta($conversation, $assistant, 'proponer_presupuesto', [
            'cliente' => 'consumidor final a3',
            'marca'   => 'Awaduct',
            'items'   => [
                ['articulo_id' => $this->articulos['cano']->id, 'articulo' => 'caño pvc 40 x 4m', 'cantidad' => 3],
                ['articulo' => 'tubo pvc 40', 'cantidad' => 2],
            ],
        ]);

        $this->assertTrue(!empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertEqualsCanonicalizing(
            [(int) $this->articulos['cano']->id, (int) $this->articulos['tubo_awaduct']->id],
            $this->ids_de_la_tarjeta($r['tarjeta_id']),
            'El tubo Awaduct (no el Tigre) y el caño de siempre.'
        );
    }

    /**
     * 🔴 CA17: con una marca que ningún artículo tiene («TUBONOR») la respuesta lo dice (`marca_sin_articulos`), trae la lectura completa y
     * ningún renglón pasa a «seguro» por haber ignorado la marca: el que sin marca encajaba solo queda «dudoso».
     *
     * @test
     */
    public function ca17_una_marca_que_nadie_tiene_no_vuelve_seguro_a_ningun_renglon()
    {
        list($conversation, $assistant) = $this->conversacion('Todo de marca TUBONOR');

        $r = $this->herramienta($conversation, $assistant, 'proponer_presupuesto', [
            'cliente' => 'consumidor final a3',
            'marca'   => 'TUBONOR',
            'items'   => [
                ['articulo_id' => $this->articulos['cano']->id, 'articulo' => 'caño pvc 40 x 4m', 'cantidad' => 3],
                ['articulo' => 'codo pvc 40 90 grados', 'cantidad' => 4],
            ],
        ]);

        $this->assertFalse($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertTrue($r['marca_sin_articulos']);
        $this->assertCount(2, $r['lectura']);
        $this->assertSame('seguro', $r['lectura'][0]['estado'], 'El que ya tenía id no depende de la marca.');
        $this->assertSame('dudoso', $r['lectura'][1]['estado'], 'Sin la marca encajaba solo, pero la persona dijo otra marca: se confirma.');
        $this->assertSame((int) $this->articulos['codo_90']->id, (int) $r['lectura'][1]['candidatos'][0]['articulo_id']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
    }

    // ---------------------------------------------------------------------
    // CA18: la lectura sobrevive aunque la foto deje de viajar
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA18: cinco mensajes del dueño después de la foto, el historial que viaja al modelo todavía trae los renglones leídos y sin resolver
     * con su cantidad (aunque ninguno se haya encontrado: el 297 del caso real).
     *
     * @test
     */
    public function ca18_la_lectura_sobrevive_cinco_mensajes_despues_de_la_foto()
    {
        list($conversation, $assistant) = $this->conversacion('Hacer presupuesto con la lista de la foto');

        $r = $this->herramienta($conversation, $assistant, 'proponer_presupuesto', [
            'cliente' => 'consumidor final a3',
            'items'   => [
                ['articulo' => 'tubo de plomo 2 pulgadas', 'cantidad' => 3],
                ['articulo' => 'llave de paso esferica bronce', 'cantidad' => 2],
                ['articulo' => 'tanque de fibrocemento 500 litros', 'cantidad' => 1],
                ['articulo' => 'cupla de bronce 1/2', 'cantidad' => 8],
            ],
        ]);

        $this->assertFalse($r['ok']);
        $this->assertCount(4, $r['lectura']);
        $this->assertSame(['no_encontrado', 'no_encontrado', 'no_encontrado', 'no_encontrado'], array_column($r['lectura'], 'estado'));

        // Lo que hace el job al terminar el turno.
        $assistant->contenido = '¿Me pasás los códigos o la marca de estos renglones?';
        $assistant->estado    = 'listo';
        $assistant->save();

        $guardado = $assistant->fresh()->renglones_resueltos;

        $this->assertCount(4, $guardado, 'Se guardan aunque no se haya encontrado ninguno.');

        // Cinco intercambios más (la foto ya no viaja).
        foreach (['de TUBONOR', 'son de 2 pulgadas', 'sí', 'no sé', 'mirá la foto'] as $mensaje) {
            list($conversation, $siguiente) = $this->conversacion($mensaje, $conversation);

            $siguiente->contenido = 'Anotado.';
            $siguiente->estado    = 'listo';
            $siguiente->save();
        }

        $payload = (new AsistenteIaService())->build_messages_payload($conversation);

        $historial = '';

        foreach ($payload as $turno) {
            $historial .= (is_string($turno['content']) ? $turno['content'] : json_encode($turno['content'], JSON_UNESCAPED_UNICODE)) . "\n";
        }

        $this->assertStringContainsString('Renglones leídos y todavía sin resolver', $historial);

        foreach ([['tubo de plomo 2 pulgadas', 3], ['llave de paso esferica bronce', 2], ['tanque de fibrocemento 500 litros', 1], ['cupla de bronce 1/2', 8]] as $par) {
            $this->assertStringContainsString($par[0], $historial, 'El renglón leído sigue en el historial.');
        }

        $this->assertStringContainsString('"cantidad":8', $historial);
    }

    // ---------------------------------------------------------------------
    // CA19: la transcripción
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA19: el pedido de transcripción lleva la excepción de las listas de materiales (renglón por renglón, sin datos fiscales), conserva la
     * regla de facturas y remitos, y la clave del caché cambió para no reusar lecturas viejas que se salteaban los renglones.
     *
     * @test
     */
    public function ca19_la_transcripcion_lee_las_listas_y_conserva_la_regla_de_las_facturas()
    {
        $prompt = TranscripcionDeFotosIaHelper::PROMPT_DE_TRANSCRIPCION;

        $this->assertStringContainsString('NO transcribas montos', $prompt, 'La regla de facturas y remitos no cambia.');
        $this->assertStringContainsString('Renglón N | cantidad | descripción', $prompt, 'El formato de la lista.');
        $this->assertStringContainsString('materiales', $prompt);
        $this->assertStringContainsString('CUIT', $prompt);

        $this->assertNotSame('asistente_ia:transcripcion_foto_flash:', TranscripcionDeFotosIaHelper::PREFIJO_DE_CACHE, 'Una lectura vieja no se reusa.');
        $this->assertStringStartsWith('asistente_ia:transcripcion_foto', TranscripcionDeFotosIaHelper::PREFIJO_DE_CACHE);
        $this->assertGreaterThanOrEqual(3000, TranscripcionDeFotosIaHelper::MAX_TOKENS, 'Una lista de 50 renglones tiene que entrar.');
    }

    /**
     * Las reglas del prompt del sistema mencionan los parámetros nuevos (un renglón en las listas largas), y los parámetros están al FINAL del
     * esquema (el prefijo del caché).
     *
     * @test
     */
    public function el_esquema_trae_los_parametros_nuevos_al_final()
    {
        $definicion = null;

        foreach (HerramientasDeCarga::definiciones(true) as $candidata) {
            if ($candidata['name'] === 'proponer_presupuesto') {
                $definicion = $candidata;
            }
        }

        $this->assertNotNull($definicion);

        $claves = array_keys($definicion['input_schema']['properties']);

        $this->assertSame(['solo_lo_seguro', 'marca'], array_slice($claves, -2), 'Al final, por el prefijo del caché.');
        $this->assertSame('boolean', $definicion['input_schema']['properties']['solo_lo_seguro']['type']);
        $this->assertSame('string', $definicion['input_schema']['properties']['marca']['type']);
    }
}
