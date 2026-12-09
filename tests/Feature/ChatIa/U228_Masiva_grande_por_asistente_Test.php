<?php

namespace Tests\Feature\ChatIa;

use App\Events\BackgroundProcessUpdated;
use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaActualizacionMasivaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaRenombreMasivoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\RespuestaDeCargaIa;
use App\Http\Controllers\Helpers\masivas\EjecucionPorTandasHelper;
use App\Jobs\ProcessMasiveUpdateJob;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\ExtencionEmpresa;
use App\Models\MasiveUpdate;
use App\Models\Provider;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Misión mcp-masiva-un-pedido — el asistente (y el MCP, que usa las mismas herramientas) acepta
 * una masiva de hasta el techo del motor por tandas (EjecucionPorTandasHelper::MAXIMO_ARTICULOS,
 * 50.000) en UNA tarjeta, en vez del tope de 3.000 (renombre: 2.000) que tenía.
 *
 * Lo que protege (criterios CA3 a CA7 del plan):
 *  - CA3: 50.000 alcanzados entran y al confirmar se encolan enteros (1 masiva con 50.000 ids); con
 *    50.001 vuelve el error EXACTO que explica cómo dividir y no deja tarjeta;
 *  - CA4: una sola fuente del número (las dos constantes TOPE valen lo que el motor) y la
 *    descripción de la herramienta para el modelo lo dice sin el «3000» viejo;
 *  - CA5: el renombre pasa de 2.000 (2.500 generan tarjeta) y frena en el techo con su texto exacto;
 *  - CA6: el código de proveedor conserva su límite de 3.000 (con el texto nuevo);
 *  - CA7: el análisis de precio lee los alcanzados por tandas (ninguna consulta de lectura de
 *    percentage_gain sin limit), para no cargar 50.000 modelos en el request.
 *
 * Siembra barata por insert directo en lotes de 2.000 (sin observers ni precios): lo único que se
 * mide es el conteo y los ids.
 *
 * 🔴 Sin red: la clave de Anthropic va en null y la cola se falsea donde se encola.
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 *
 * @group chat-ia
 */
class U228_Masiva_grande_por_asistente_Test extends TestCase
{
    use DatabaseTransactions;

    /** Slug de la extensión que gatea las rutas del chat. */
    const SLUG = 'agentes_ia';

    /** Filas por insert de la siembra. */
    const TANDA_DE_SIEMBRA = 2000;

    /** @var User */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => null]);

        $this->comercio = User::create([
            'name'             => 'Comercio masiva P228',
            'company_name'     => 'Ferreteria P228',
            'email'            => 'masiva-p228-' . uniqid() . '@test.local',
            'password'         => Hash::make('secret'),
            'agente_confianza' => 'cauteloso',
        ]);
    }

    /**
     * Crea un proveedor del comercio.
     *
     * @param  string  $nombre
     * @return Provider
     */
    protected function proveedor($nombre)
    {
        return Provider::create(['name' => $nombre, 'user_id' => $this->comercio->id]);
    }

    /**
     * Siembra artículos activos del proveedor por insert directo, en lotes de 2.000.
     *
     * @param  int  $cantidad
     * @param  int  $provider_id
     * @param  string  $prefijo  Prefijo del nombre.
     * @param  array  $extra  Columnas fijas más (costo, margen) o 'con_codigo' => true para el código de proveedor.
     * @param  int  $desde  Número del primer artículo (para seguir una siembra anterior).
     * @return void
     */
    protected function sembrar($cantidad, $provider_id, $prefijo, array $extra = [], $desde = 1)
    {
        $con_codigo = !empty($extra['con_codigo']);
        unset($extra['con_codigo']);

        foreach (array_chunk(range($desde, $desde + $cantidad - 1), self::TANDA_DE_SIEMBRA) as $numeros) {
            $filas = [];

            foreach ($numeros as $numero) {
                $fila = array_merge([
                    'name'        => $prefijo . ' ' . $numero,
                    'user_id'     => $this->comercio->id,
                    'provider_id' => $provider_id,
                    'status'      => 'active',
                ], $extra);

                if ($con_codigo) {
                    // Código con un cero adelante: «quitar ceros» lo cambia siempre.
                    $fila['provider_code'] = '0' . $numero;
                }

                $filas[] = $fila;
            }

            DB::table('articles')->insert($filas);
        }
    }

    /**
     * Le da la extensión del asistente al comercio (la piden las rutas del chat).
     *
     * @return void
     */
    protected function dar_extension()
    {
        $extencion = ExtencionEmpresa::where('slug', self::SLUG)->first();

        if (!$extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => self::SLUG, 'name' => 'Asistente IA']);
        }

        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');
    }

    /**
     * Conversación del comercio con el assistant pendiente que propone.
     *
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion()
    {
        $conversation = AiConversation::create([
            'user_id'      => $this->comercio->id,
            'auth_user_id' => $this->comercio->id,
        ]);

        AiMessage::create([
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => 'Actualizá todo lo de ese proveedor',
            'estado'             => 'listo',
        ]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Propone una masiva de artículos de un proveedor con los cambios dados.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  string  $proveedor  Nombre del proveedor del filtro.
     * @param  array  $cambios
     * @return array  La respuesta de la herramienta.
     */
    protected function proponer_masiva(AiConversation $conversation, AiMessage $assistant, $proveedor, array $cambios)
    {
        return PropuestaActualizacionMasivaIaHelper::proponer(
            ContextoDeCargaIa::de_la_conversacion($conversation),
            $assistant,
            [
                'filtros' => [['campo' => 'proveedor', 'operador' => 'igual', 'valor' => $proveedor]],
                'cambios' => $cambios,
            ]
        );
    }

    /**
     * Autentica para las requests que siguen (sanctum cachea el guard).
     *
     * @param  User  $user
     * @return void
     */
    protected function actuar_como($user)
    {
        Auth::forgetGuards();

        $this->actingAs($user, 'web');
    }

    /**
     * Cuántas tarjetas del tipo dejó la conversación.
     *
     * @param  AiConversation  $conversation
     * @param  string  $tipo
     * @return int
     */
    protected function tarjetas_de(AiConversation $conversation, $tipo)
    {
        return AiMessageAction::where('ai_conversation_id', $conversation->id)->where('tipo', $tipo)->count();
    }

    /**
     * 🔴 CA3: 50.000 artículos alcanzados entran y, al confirmar, se encolan enteros (la tarjeta
     * aceptada no rebota en el motor). Con 50.001 vuelve el texto exacto que explica cómo dividir
     * y no se crea otra tarjeta.
     *
     * @test
     */
    public function cincuenta_mil_entran_y_se_encolan_enteros_y_uno_mas_explica_como_dividir()
    {
        $this->dar_extension();

        $proveedor = $this->proveedor('Gigante P228');

        $this->sembrar(50000, $proveedor->id, 'zz-p228 gigante');

        list($conversation, $assistant) = $this->conversacion();

        $cambios = [['campo' => 'margen_de_ganancia', 'operacion' => 'setear', 'valor' => 40]];

        $en_el_techo = $this->proponer_masiva($conversation, $assistant, 'Gigante P228', $cambios);

        $this->assertTrue($en_el_techo['ok'], '50.000 tienen que poder proponerse: ' . json_encode($en_el_techo));
        $this->assertSame(50000, $en_el_techo['articulos_alcanzados']);
        $this->assertSame(1, $this->tarjetas_de($conversation, AiMessageAction::TIPO_ACTUALIZACION_MASIVA));

        // Confirmar por el endpoint de la tarjeta: UNA masiva con los 50.000 ids.
        $assistant->estado = 'listo';
        $assistant->save();

        Queue::fake();
        Event::fake([BackgroundProcessUpdated::class]);

        $this->actuar_como($this->comercio);

        $confirmacion = $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $en_el_techo['tarjeta_id'] . '/confirmar');

        $confirmacion->assertStatus(200);
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $confirmacion->json('model.estado'), json_encode($confirmacion->json()));

        Queue::assertPushed(ProcessMasiveUpdateJob::class, 1);

        $masivas = MasiveUpdate::where('user_id', $this->comercio->id)->get();

        $this->assertCount(1, $masivas);
        $this->assertCount(50000, json_decode($masivas[0]->criteria_json, true)['resolved_models_id'], 'El motor tiene que aceptar lo que la tarjeta aceptó.');

        // Uno más: 50.001, error exacto y ninguna tarjeta nueva.
        $this->sembrar(1, $proveedor->id, 'zz-p228 gigante', [], 50001);

        $tarjetas_antes = $this->tarjetas_de($conversation, AiMessageAction::TIPO_ACTUALIZACION_MASIVA);

        $de_mas = $this->proponer_masiva($conversation, $assistant, 'Gigante P228', $cambios);

        $this->assertTrue(RespuestaDeCargaIa::es_negativa($de_mas));
        $this->assertSame(
            'Son 50.001 artículos y una actualización masiva alcanza hasta 50.000. Dividila con un filtro más angosto (por ejemplo, además del proveedor, por categoría o por marca) y armá una tarjeta por cada parte: se procesan de a dos por vez.',
            $de_mas['error']
        );
        $this->assertSame($tarjetas_antes, $this->tarjetas_de($conversation, AiMessageAction::TIPO_ACTUALIZACION_MASIVA), 'El rechazo no deja tarjeta.');
    }

    /**
     * 🔴 CA4: una sola fuente del número. Las dos constantes TOPE valen lo que el motor, y la
     * descripción de proponer_actualizacion_masiva que lee el modelo dice 50.000, no el 3000 viejo,
     * y le indica que todo un proveedor es UNA tarjeta.
     *
     * @test
     */
    public function el_tope_del_asistente_es_el_techo_del_motor_y_la_descripcion_lo_dice()
    {
        $this->assertSame(EjecucionPorTandasHelper::MAXIMO_ARTICULOS, PropuestaActualizacionMasivaIaHelper::TOPE);
        $this->assertSame(EjecucionPorTandasHelper::MAXIMO_ARTICULOS, PropuestaRenombreMasivoIaHelper::TOPE);

        $descripcion = null;

        foreach (HerramientasDeCarga::definiciones(true) as $definicion) {
            if ($definicion['name'] === 'proponer_actualizacion_masiva') {
                $descripcion = $definicion['description'];
            }
        }

        $this->assertNotNull($descripcion, 'La herramienta tiene que estar definida.');
        $this->assertStringContainsString('50.000', $descripcion);
        $this->assertStringNotContainsString('3000', $descripcion);
        $this->assertStringContainsString('UNA sola tarjeta', $descripcion, 'El modelo tiene que saber que todo un proveedor es una tarjeta.');
    }

    /**
     * 🔴 CA5: el renombre ya no frena en 2.000: 2.500 artículos con el texto generan tarjeta con sus
     * 2.500 ids. Y con 50.001 candidatos vuelve el texto exacto del renombre, sin tarjeta nueva.
     *
     * @test
     */
    public function el_renombre_pasa_de_dos_mil_y_frena_en_el_techo()
    {
        $proveedor = $this->proveedor('Esmaltes P228');

        $this->sembrar(2500, $proveedor->id, 'ESMALTE AC. MULT.');

        list($conversation, $assistant) = $this->conversacion();
        $contexto = ContextoDeCargaIa::de_la_conversacion($conversation);

        $input = [
            'buscar'    => 'AC. MULT.',
            'reemplazo' => 'ACCIÓN MÚLTIPLE',
            'filtros'   => [['campo' => 'proveedor', 'operador' => 'igual', 'valor' => 'Esmaltes P228']],
        ];

        $pasa = PropuestaRenombreMasivoIaHelper::proponer($contexto, $assistant, $input);

        $this->assertTrue($pasa['ok'], '2.500 tienen que poder renombrarse: ' . json_encode($pasa));
        $this->assertSame(2500, $pasa['articulos_alcanzados']);
        $this->assertCount(2500, AiMessageAction::find($pasa['tarjeta_id'])->datos['ids']);

        // Hasta 50.001 candidatos.
        $this->sembrar(47501, $proveedor->id, 'ESMALTE AC. MULT.', [], 2501);

        $tarjetas_antes = $this->tarjetas_de($conversation, AiMessageAction::TIPO_RENOMBRE_MASIVO);

        $de_mas = PropuestaRenombreMasivoIaHelper::proponer($contexto, $assistant, $input);

        $this->assertTrue(RespuestaDeCargaIa::es_negativa($de_mas));
        $this->assertSame(
            'Son 50.001 artículos con «AC. MULT.» en el nombre y un renombre masivo alcanza hasta 50.000. Dividilo con un filtro más angosto (por ejemplo por categoría o por marca).',
            $de_mas['error']
        );
        $this->assertSame($tarjetas_antes, $this->tarjetas_de($conversation, AiMessageAction::TIPO_RENOMBRE_MASIVO), 'El rechazo no deja tarjeta.');
    }

    /**
     * 🔴 CA6: el cambio de código de proveedor conserva su límite de 3.000 por vez (calcula y lista
     * cada código en el request): con 3.000 genera tarjeta; con 3.001, el error con el texto nuevo.
     *
     * @test
     */
    public function el_codigo_de_proveedor_conserva_su_limite_de_tres_mil()
    {
        $proveedor = $this->proveedor('Codigos P228');

        $this->sembrar(3000, $proveedor->id, 'zz-p228 codigo', ['con_codigo' => true]);

        list($conversation, $assistant) = $this->conversacion();

        $cambios = [['campo' => 'codigo_de_proveedor', 'operacion' => 'quitar_ceros_a_la_izquierda']];

        $justo = $this->proponer_masiva($conversation, $assistant, 'Codigos P228', $cambios);

        $this->assertTrue($justo['ok'], '3.000 tienen que poder cambiar de código: ' . json_encode($justo));
        $this->assertSame(1, $this->tarjetas_de($conversation, AiMessageAction::TIPO_ACTUALIZACION_MASIVA));

        $this->sembrar(1, $proveedor->id, 'zz-p228 codigo', ['con_codigo' => true], 3001);

        $tarjetas_antes = $this->tarjetas_de($conversation, AiMessageAction::TIPO_ACTUALIZACION_MASIVA);

        $de_mas = $this->proponer_masiva($conversation, $assistant, 'Codigos P228', $cambios);

        $this->assertTrue(RespuestaDeCargaIa::es_negativa($de_mas));
        $this->assertSame(
            'Son 3.001 artículos y el cambio de código de proveedor alcanza hasta 3.000 por vez: acotá el filtro (por ejemplo por categoría o por marca).',
            $de_mas['error']
        );
        $this->assertSame($tarjetas_antes, $this->tarjetas_de($conversation, AiMessageAction::TIPO_ACTUALIZACION_MASIVA), 'El rechazo no deja tarjeta.');
    }

    /**
     * 🔴 CA7: subir el precio final de 3.100 artículos (costo 1.000, margen 30) propone bien, el renglón
     * «Cómo» cuenta los 3.100 y ninguna consulta que lea percentage_gain de articles corre sin limit:
     * el análisis lee por tandas, no trae los alcanzados de una sola vez (con 50.000 serían ~100 MB
     * de modelos en un request con 128 MB).
     *
     * @test
     */
    public function el_analisis_de_precio_lee_por_tandas()
    {
        $proveedor = $this->proveedor('Precios P228');

        $this->sembrar(3100, $proveedor->id, 'zz-p228 precio', ['cost' => 1000, 'percentage_gain' => 30]);

        list($conversation, $assistant) = $this->conversacion();

        $consultas = [];

        DB::listen(function ($consulta) use (&$consultas) {
            $consultas[] = $consulta->sql;
        });

        $respuesta = $this->proponer_masiva($conversation, $assistant, 'Precios P228', [
            ['campo' => 'precio_final', 'operacion' => 'subir_porcentaje', 'valor' => 10],
        ]);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));
        $this->assertSame(3100, $respuesta['articulos_alcanzados']);

        $como = null;

        foreach (AiMessageAction::find($respuesta['tarjeta_id'])->presentacion['renglones'] as $renglon) {
            if ($renglon['etiqueta'] === 'Cómo') {
                $como = $renglon['valor'];
            }
        }

        $this->assertNotNull($como, 'La tarjeta tiene el renglón «Cómo».');
        $this->assertMatchesRegularExpression('/^En 3\.?100 artículos se ajusta el margen/', $como);

        // Las lecturas de percentage_gain sobre articles: todas con limit (por tandas).
        $lecturas = array_filter($consultas, function ($sql) {
            return stripos($sql, 'select') === 0
                && stripos($sql, 'percentage_gain') !== false
                && stripos($sql, 'from `articles`') !== false;
        });

        $this->assertNotEmpty($lecturas, 'El análisis tiene que leer el margen de los alcanzados.');

        foreach ($lecturas as $sql) {
            $this->assertStringContainsStringIgnoringCase(' limit ', $sql, 'Lectura sin limit (trae todos los alcanzados de golpe): ' . $sql);
        }
    }
}
