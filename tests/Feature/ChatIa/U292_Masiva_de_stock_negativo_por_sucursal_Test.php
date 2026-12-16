<?php

namespace Tests\Feature\ChatIa;

use App\Events\BackgroundProcessUpdated;
use App\Http\Controllers\Helpers\MasiveUpdateHelper;
use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaActualizacionMasivaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\RespuestaDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\VerificacionDeMasivaIaHelper;
use App\Http\Controllers\Helpers\masivas\EjecucionPorTandasHelper as Tandas;
use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Category;
use App\Models\ExtencionEmpresa;
use App\Models\MasiveUpdate;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Misión stock-masivo-sucursales, unidad U292 — «poné en 0 los negativos» por el asistente.
 *
 * 🔴 El caso real (3DTisk): el agente armó la tarjeta «Stock → 0», se confirmó, y terminó «completada»
 * sin cambiar ningún artículo porque el negocio reparte el stock entre sucursales. Además el filtro
 * `stock menor 0` mira sólo el total: los artículos con una sucursal en negativo y total positivo
 * quedaban afuera.
 *
 * Contrato: la tarjeta se convierte en «negativos a cero por sucursal», avisa antes lo que no se va a
 * cambiar, confirmarla corrige sólo las sucursales en negativo, y `consultar_actualizacion_masiva`
 * devuelve lo que no se aplicó.
 *
 * Negocio propio del test (no el de la ferretería sembrada) para que no se cuelen otros artículos.
 * Sin red. PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class U292_Masiva_de_stock_negativo_por_sucursal_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User Dueño del negocio del test. */
    protected $comercio;

    /** @var Address Primera sucursal. */
    protected $a;

    /** @var Address|null Segunda sucursal (el test de una sola sucursal no la tiene). */
    protected $b;

    /**
     * Negocio con extensión del agente y dos sucursales.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => null]);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->armar_negocio(true);
    }

    /**
     * Libera el reloj que congelan las tandas.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Crea el dueño con sus sucursales y lo autentica.
     *
     * @param  bool  $dos_sucursales
     * @return void
     */
    protected function armar_negocio($dos_sucursales)
    {
        $this->comercio = User::create([
            'name'             => 'zz Comercio U292',
            'company_name'     => 'zz Impresiones U292',
            'email'            => 'u292-' . uniqid() . '@test.local',
            'password'         => Hash::make('secret'),
            'agente_confianza' => 'cauteloso',
        ]);

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (!$extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Agentes de IA']);
        }

        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');

        Auth::forgetGuards();
        $this->actingAs($this->comercio, 'web');

        $this->a = Address::create(['street' => 'zz U292 A', 'user_id' => $this->comercio->id, 'default_address' => 1]);
        $this->b = $dos_sucursales ? Address::create(['street' => 'zz U292 B', 'user_id' => $this->comercio->id]) : null;
    }

    /**
     * Artículo con stock cargado por el endpoint real de movimientos.
     *
     * @param  string  $nombre
     * @param  float|null  $en_a  Null = sin filas (stock global).
     * @param  float|null  $en_b
     * @param  float|null  $global  Stock global cuando no hay filas.
     * @return Article
     */
    protected function articulo($nombre, $en_a = null, $en_b = null, $global = null)
    {
        $articulo = Article::create([
            'name'            => 'zz U292 ' . $nombre,
            'user_id'         => $this->comercio->id,
            'status'          => 'active',
            'cost'            => 100,
            'percentage_gain' => 50,
        ]);

        if (!is_null($global)) {
            $this->postJson('api/stock-movement', ['model_id' => $articulo->id, 'amount' => $global])->assertStatus(201);
        }

        foreach ([[$this->a, $en_a], [$this->b, $en_b]] as $fila) {

            list($sucursal, $cantidad) = $fila;

            if (is_null($cantidad)) {
                continue;
            }

            $this->postJson('api/stock-movement', [
                'model_id'                     => $articulo->id,
                'amount'                       => $cantidad,
                'to_address_id'                => $sucursal->id,
                'concepto_stock_movement_name' => 'Creacion de deposito',
            ])->assertStatus(201);
        }

        return $articulo;
    }

    /**
     * Art1 -3/-2 · Art2 -4/0 · Art3 5/-8 · Art4 10/-2 · Art5 global -6.
     *
     * @return Article[] Indexados del 1 al 5.
     */
    protected function escenario()
    {
        $articulos = [
            1 => $this->articulo('Art1', -3, -2),
            2 => $this->articulo('Art2', -4, 0),
            3 => $this->articulo('Art3', 5, -8),
            4 => $this->articulo('Art4', 10, -2),
            5 => $this->articulo('Art5', null, null, -6),
        ];

        $this->afirmar_escenario_base($articulos);

        return $articulos;
    }

    /**
     * El escenario tal como se armó.
     *
     * @param  Article[]  $articulos
     * @return void
     */
    protected function afirmar_escenario_base(array $articulos)
    {
        $this->afirmar_stock($articulos[1], -3, -2, -5);
        $this->afirmar_stock($articulos[2], -4, 0, -4);
        $this->afirmar_stock($articulos[3], 5, -8, -3);
        $this->afirmar_stock($articulos[4], 10, -2, 8);
        $this->afirmar_stock($articulos[5], null, null, -6);
    }

    /**
     * Filas y total leídos de la base.
     *
     * @param  Article  $articulo
     * @param  float|null  $en_a  Null = sin fila.
     * @param  float|null  $en_b
     * @param  float  $total
     * @return void
     */
    protected function afirmar_stock(Article $articulo, $en_a, $en_b, $total)
    {
        foreach ([[$this->a, $en_a], [$this->b, $en_b]] as $fila) {

            list($sucursal, $esperado) = $fila;

            if (is_null($sucursal)) {
                continue;
            }

            $amount = DB::table('address_article')->where('article_id', $articulo->id)->where('address_id', $sucursal->id)->value('amount');

            $this->assertSame(
                is_null($esperado) ? null : (float) $esperado,
                is_null($amount) ? null : (float) $amount,
                $articulo->name . ' en ' . $sucursal->street
            );
        }

        $this->assertSame((float) $total, (float) DB::table('articles')->where('id', $articulo->id)->value('stock'), $articulo->name . ' total');
    }

    /**
     * Conversación del dueño con el assistant pendiente que propone.
     *
     * @return array [AiConversation, AiMessage]
     */
    protected function conversacion()
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        AiMessage::create([
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => 'Poné en 0 los artículos con stock negativo',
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
     * Propone una masiva por el helper real.
     *
     * @param  array  $filtros
     * @param  float  $valor  Stock que se pide fijar.
     * @return array [respuesta, conversación, assistant]
     */
    protected function proponer(array $filtros, $valor)
    {
        list($conversation, $assistant) = $this->conversacion();

        $respuesta = PropuestaActualizacionMasivaIaHelper::proponer(
            ContextoDeCargaIa::de_la_conversacion($conversation),
            $assistant,
            ['filtros' => $filtros, 'cambios' => [['campo' => 'stock', 'operacion' => 'setear', 'valor' => $valor]]]
        );

        return [$respuesta, $conversation, $assistant];
    }

    /** @return array El filtro que manda el modelo para «los negativos». */
    protected function filtro_de_negativos()
    {
        return [['campo' => 'stock', 'operador' => 'menor', 'valor' => 0]];
    }

    /**
     * Junta a unos artículos en una categoría propia y devuelve el filtro que los alcanza.
     *
     * @param  Article[]  $articulos
     * @return array
     */
    protected function filtro_de_categoria(array $articulos)
    {
        $categoria = Category::create(['name' => 'zz Cat U292 ' . uniqid(), 'user_id' => $this->comercio->id]);

        foreach ($articulos as $articulo) {
            DB::table('articles')->where('id', $articulo->id)->update(['category_id' => $categoria->id]);
        }

        return [['campo' => 'categoria', 'operador' => 'igual', 'valor' => $categoria->name]];
    }

    /**
     * Textos de los renglones de una etiqueta en la tarjeta, unidos.
     *
     * @param  AiMessageAction  $accion
     * @param  string  $etiqueta
     * @return string
     */
    protected function renglones(AiMessageAction $accion, $etiqueta)
    {
        $textos = [];

        foreach ($accion->presentacion['renglones'] as $renglon) {
            if ($renglon['etiqueta'] === $etiqueta) {
                $textos[] = $renglon['valor'];
            }
        }

        return implode(' | ', $textos);
    }

    /**
     * Afirma que la tarjeta es la de «negativos a cero».
     *
     * @param  AiMessageAction  $accion
     * @return void
     */
    protected function afirmar_convertida(AiMessageAction $accion)
    {
        $this->assertCount(1, $accion->datos['update_form']);
        $this->assertSame('stock_negativos_a_cero', $accion->datos['update_form'][0]['type'], 'La tarjeta tiene que convertirse: ' . json_encode($accion->datos['update_form']));
        $this->assertSame('stock_negativos_a_cero', $accion->datos['update_form'][0]['key']);
        $this->assertTrue($accion->datos['stock_negativo']);
    }

    /**
     * Propone la de negativos, la confirma por el endpoint de la tarjeta y corre las tandas.
     *
     * @return MasiveUpdate
     */
    protected function confirmar_la_de_negativos()
    {
        list($respuesta, $conversation, $assistant) = $this->proponer($this->filtro_de_negativos(), 0);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));
        $this->afirmar_convertida(AiMessageAction::find($respuesta['tarjeta_id']));

        $assistant->estado = 'listo';
        $assistant->save();

        Queue::fake();
        Event::fake([BackgroundProcessUpdated::class]);
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00'));

        $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $respuesta['tarjeta_id'] . '/confirmar')
            ->assertStatus(200);

        $masiva = MasiveUpdate::where('user_id', $this->comercio->id)->orderBy('id', 'DESC')->first();

        $this->assertNotNull($masiva, 'Confirmar tiene que encolar la masiva.');

        for ($i = 0; $i < 20; $i++) {

            $masiva = $masiva->fresh();

            if (!in_array($masiva->status, ['pending', 'processing'], true)) {
                break;
            }

            $estado = Tandas::estado($masiva);

            Carbon::setTestNow(Carbon::createFromTimestamp(max(now()->timestamp, $estado['no_antes'])));

            Tandas::ejecutar($masiva->id, $estado['cursor'], $estado['generacion']);
        }

        $masiva = $masiva->fresh();

        $this->assertSame('completed', $masiva->status);

        return $masiva;
    }

    /**
     * CA7: «stock menor 0» + «stock → 0» sale como negativos a cero por sucursal y avisa.
     *
     * @test
     */
    public function la_tarjeta_convierte_stock_cero_en_negativos_por_sucursal_y_avisa()
    {
        $articulos = $this->escenario();

        list($respuesta) = $this->proponer($this->filtro_de_negativos(), 0);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        $accion = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertSame(5, (int) $accion->datos['total_estimado'], 'Art4 (total 8, B -2) también tiene un negativo.');
        $this->assertSame(5, $respuesta['articulos_alcanzados']);
        $this->afirmar_convertida($accion);

        $esperados = [];

        foreach ($articulos as $articulo) {
            $esperados[] = (int) $articulo->id;
        }

        $obtenidos = array_map('intval', $accion->datos['articulo_ids']);
        sort($esperados);
        sort($obtenidos);

        $this->assertSame($esperados, $obtenidos);
        $this->assertStringContainsString('negativo', $this->renglones($accion, 'Cambio'));

        $atencion = $this->renglones($accion, 'Atención');

        $this->assertStringContainsString('1 artículo', $atencion);
        $this->assertStringContainsString('total', $atencion);
        $this->assertArrayHasKey('avisos', $respuesta);
        $this->assertStringContainsString('1 artículo', implode(' | ', $respuesta['avisos']));

        // Un negocio sin ningún negativo: error y sin tarjeta.
        $this->armar_negocio(true);
        $this->articulo('sin negativos', 3, 4);

        $antes = AiMessageAction::count();

        list($vacia) = $this->proponer($this->filtro_de_negativos(), 0);

        $this->assertTrue(RespuestaDeCargaIa::es_negativa($vacia), json_encode($vacia));
        $this->assertStringContainsString('stock negativo', $vacia['error']);
        $this->assertSame($antes, AiMessageAction::count());
    }

    /**
     * CA8 + CA6: confirmar deja en 0 sólo lo negativo, y revertir deja todo como estaba.
     *
     * @test
     */
    public function confirmar_deja_en_cero_solo_las_sucursales_negativas_y_se_revierte()
    {
        $articulos = $this->escenario();

        $masiva = $this->confirmar_la_de_negativos();

        $this->assertSame(5, (int) $masiva->affected_count);

        $this->afirmar_stock($articulos[1], 0, 0, 0);
        $this->afirmar_stock($articulos[2], 0, 0, 0);
        // 🔴 CA6: el stock positivo no se toca.
        $this->afirmar_stock($articulos[3], 5, 0, 5);
        $this->afirmar_stock($articulos[4], 10, 0, 10);
        $this->afirmar_stock($articulos[5], null, null, 0);

        $reversion = MasiveUpdateHelper::create_pending_revert($masiva, $this->comercio->id);
        MasiveUpdateHelper::process_revert($reversion->fresh(), $masiva->fresh());

        $this->afirmar_escenario_base($articulos);
    }

    /**
     * CA9: con un número que no se puede repartir se avisa antes, o directamente no hay tarjeta.
     *
     * @test
     */
    public function setear_otro_numero_con_sucursales_se_avisa_antes_o_no_hay_tarjeta()
    {
        $articulos = $this->escenario();

        list($respuesta) = $this->proponer($this->filtro_de_categoria([$articulos[1], $articulos[2], $articulos[5]]), 5);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        $accion = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertSame(3, (int) $accion->datos['total_estimado']);

        $atencion = $this->renglones($accion, 'Atención');

        $this->assertStringContainsString('2 artículos', $atencion);
        $this->assertStringContainsString('no se les va a cambiar', $atencion);
        $this->assertArrayHasKey('avisos', $respuesta);
        $this->assertStringContainsString('2 artículos', implode(' | ', $respuesta['avisos']));

        // Ninguno puede cambiar: sin tarjeta.
        $antes = AiMessageAction::count();

        list($ninguno) = $this->proponer($this->filtro_de_categoria([$articulos[1], $articulos[2]]), 5);

        $this->assertTrue(RespuestaDeCargaIa::es_negativa($ninguno), json_encode($ninguno));
        $this->assertStringContainsString('sucursales', $ninguno['error']);
        $this->assertSame($antes, AiMessageAction::count());

        // «Stock → 0» sin el filtro de stock no se convierte, pero avisa el mixto.
        list($mixta) = $this->proponer($this->filtro_de_categoria([$articulos[1], $articulos[3]]), 0);

        $this->assertTrue($mixta['ok'], json_encode($mixta));

        $accion = AiMessageAction::find($mixta['tarjeta_id']);

        $this->assertSame('set_stock', $accion->datos['update_form'][0]['key']);
        $this->assertStringContainsString('1 artículo', $this->renglones($accion, 'Atención'));
    }

    /**
     * CA10: con una sola sucursal la fila en negativo va a 0 por movimiento.
     *
     * @test
     */
    public function con_una_sola_sucursal_la_fila_negativa_va_a_cero()
    {
        $this->armar_negocio(false);

        $articulo = $this->articulo('una sola sucursal', -3);

        $movimientos = DB::table('stock_movements')->where('article_id', $articulo->id)->count();

        $masiva = $this->confirmar_la_de_negativos();

        $this->assertSame(1, (int) $masiva->affected_count);
        $this->afirmar_stock($articulo, 0, null, 0);
        $this->assertSame($movimientos + 1, DB::table('stock_movements')->where('article_id', $articulo->id)->count());
    }

    /**
     * CA11: el asistente se entera de lo que no se aplicó.
     *
     * @test
     */
    public function consultar_la_masiva_dice_lo_que_no_se_aplico()
    {
        $articulos = $this->escenario();

        $aplicar = function (array $ids) {

            $masiva = MasiveUpdateHelper::create_pending_update($this->comercio->id, $this->comercio->id, 'article', false, [
                'from_filter'        => false,
                'used_filters'       => [['key' => 'Seleccion manual']],
                'update_form'        => [['type' => 'number', 'key' => 'set_stock', 'value' => 0]],
                'models_id'          => $ids,
                'resolved_models_id' => $ids,
                'filter_form'        => [],
            ]);

            MasiveUpdateHelper::process_update($masiva);

            return $masiva->fresh();
        };

        $con_salteo = $aplicar([$articulos[1]->id, $articulos[2]->id, $articulos[3]->id]);

        $respuesta = VerificacionDeMasivaIaHelper::verificar($this->comercio->id, null, ['masiva_id' => $con_salteo->id]);

        $this->assertSame('terminada', $respuesta['estado']);
        $this->assertArrayHasKey('no_aplicado', $respuesta);
        $this->assertStringContainsString('1 artículo', implode(' ', $respuesta['no_aplicado']));
        $this->assertStringContainsString('sucursal', implode(' ', $respuesta['no_aplicado']));

        // Sin nada salteado, la clave no está.
        $sin_salteo = $aplicar([$articulos[5]->id]);

        $respuesta = VerificacionDeMasivaIaHelper::verificar($this->comercio->id, null, ['masiva_id' => $sin_salteo->id]);

        $this->assertArrayNotHasKey('no_aplicado', $respuesta);
    }

    /**
     * CA12: la herramienta le explica al modelo cómo se piden los negativos.
     *
     * @test
     */
    public function la_herramienta_explica_los_negativos_por_sucursal()
    {
        $descripcion = null;

        foreach (HerramientasDeCarga::definiciones() as $herramienta) {
            if ($herramienta['name'] === 'proponer_actualizacion_masiva') {
                $descripcion = $herramienta['description'];
            }
        }

        $this->assertNotNull($descripcion);
        $this->assertStringContainsString('stock menor 0', $descripcion);
        $this->assertStringContainsString('sucursal', $descripcion);
    }
}
