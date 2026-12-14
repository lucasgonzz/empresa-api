<?php

namespace Tests\Feature\IaApp;

use App\Http\Controllers\Helpers\asistente_ia\PedidosDeImagenIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\TopeDeTokensHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\IaImagenPedido;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\EscondeColumnas;

/**
 * El costo real de una imagen llega al ERP junto con la entrega (misión saldo-mensual-agentes, 14/12/2026,
 * §2.3, §12.1 y Addendum del plan; CA10 y CA11).
 *
 * El admin agrega al `POST admin-sync/ia-imagenes/{uuid}/resultado` (multipart) un campo OPCIONAL `consumo`: un
 * string JSON escalar con `costo_usd`, los tokens y, si el admin lo conoce, el `periodo` (YYYY-MM) en que
 * cobró. El ERP lo registra UNA sola vez por uuid (cualquiera sea el orden o la cantidad de entregas), lo
 * suma al saldo del mes y NUNCA cambia la respuesta por culpa del `consumo`: un consumo inválido, un admin
 * viejo que no lo manda o una base sin migrar siguen devolviendo 200 con la imagen guardada.
 *
 * Nada sale a la red y no se usa ninguna credencial real.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe ni argumentos nombrados.
 */
class Consumo_openai_de_la_imagen_Test extends IaAppTestCase
{
    use EscondeColumnas;

    /** @var array Los mensajes del log capturados durante el test (nivel + texto + contexto). */
    protected $log_capturado = [];

    protected function setUp(): void
    {
        parent::setUp();

        /* Hoy = 15/12/2026 12:00 (Argentina). */
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00'));

        Storage::fake('local');

        $this->log_capturado = [];
        $this->app['events']->listen(MessageLogged::class, function ($evento) {
            $this->log_capturado[] = $evento->level . ' ' . $evento->message . ' ' . json_encode($evento->context);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * CA10: `lista` + imagen + `consumo` (costo 0.05) → 200, el costo queda en el pedido y su marca de
     * registro; sin `periodo` en el consumo, el período es el mes (Argentina) en que se hizo el pedido.
     *
     * @test
     */
    public function la_entrega_con_consumo_registra_el_costo_y_usa_el_mes_del_pedido()
    {
        $pedido = $this->pedido_pendiente();

        $this->entregar($pedido, 'lista', $this->consumo(['costo_usd' => '0.050000']))
            ->assertStatus(200)
            ->assertExactJson(['ok' => true, 'estado' => 'lista']);

        $pedido->refresh();

        $this->assertSame('lista', $pedido->estado);
        $this->assertEqualsWithDelta(0.05, (float) $pedido->costo_usd, 0.0000001);
        $this->assertNotNull($pedido->consumo_registrado_en);
        $this->assertSame('2026-12', $pedido->consumo_periodo);
        $this->assertSame(50, (int) json_decode($pedido->uso_openai, true)['input_tokens']);
        $this->assertEqualsWithDelta(0.05, TopeDeTokensHelper::gasto_de_imagenes_del_mes($this->dueno), 0.0000001);
    }

    /**
     * CA10: el mismo POST otra vez (reintento del admin) y después uno con otro consumo (0.09) → 200 y sigue
     * valiendo 0.05 una sola vez; el saldo suma 0.05, no 0.10 ni 0.14.
     *
     * @test
     */
    public function el_reintento_y_un_consumo_distinto_no_se_registran_de_nuevo()
    {
        $pedido = $this->pedido_pendiente();

        $this->entregar($pedido, 'lista', $this->consumo(['costo_usd' => '0.050000']))->assertStatus(200);
        $registrado_en = $pedido->fresh()->consumo_registrado_en;

        $this->entregar($pedido, 'lista', $this->consumo(['costo_usd' => '0.050000']))
            ->assertStatus(200)
            ->assertExactJson(['ok' => true, 'estado' => 'lista']);

        $this->entregar($pedido, 'lista', $this->consumo(['costo_usd' => '0.090000']))
            ->assertStatus(200)
            ->assertExactJson(['ok' => true, 'estado' => 'lista']);

        $pedido->refresh();

        $this->assertEqualsWithDelta(0.05, (float) $pedido->costo_usd, 0.0000001);
        $this->assertEquals($registrado_en, $pedido->consumo_registrado_en);
        $this->assertEqualsWithDelta(0.05, TopeDeTokensHelper::gasto_de_imagenes_del_mes($this->dueno), 0.0000001);
    }

    /**
     * Addendum: si el consumo trae el `periodo` del admin, manda ese período y no el de la fecha del
     * pedido: una imagen que el admin cobró en noviembre no consume el saldo de diciembre aunque el pedido
     * se haya creado en diciembre (y al revés).
     *
     * @test
     */
    public function el_periodo_del_admin_manda_sobre_la_fecha_del_pedido()
    {
        $pedido = $this->pedido_pendiente();

        $this->entregar($pedido, 'lista', $this->consumo(['costo_usd' => '0.200000', 'periodo' => '2026-11']))
            ->assertStatus(200);

        $this->assertSame('2026-11', $pedido->fresh()->consumo_periodo);
        $this->assertEqualsWithDelta(0.0, TopeDeTokensHelper::gasto_de_imagenes_del_mes($this->dueno), 0.0000001);

        Carbon::setTestNow(Carbon::parse('2026-11-30 22:00:00'));

        $this->assertEqualsWithDelta(0.2, TopeDeTokensHelper::gasto_de_imagenes_del_mes($this->dueno), 0.0000001);
    }

    /**
     * Un `periodo` que no es YYYY-MM no invalida el consumo: se ignora y vale el mes del pedido.
     *
     * @test
     */
    public function un_periodo_mal_formado_cae_al_mes_del_pedido()
    {
        $pedido = $this->pedido_pendiente();

        $this->entregar($pedido, 'lista', $this->consumo(['costo_usd' => '0.100000', 'periodo' => '2026-13']))
            ->assertStatus(200);

        $pedido->refresh();

        $this->assertEqualsWithDelta(0.1, (float) $pedido->costo_usd, 0.0000001);
        $this->assertSame('2026-12', $pedido->consumo_periodo);
    }

    /**
     * CA10: una imagen `fallida` que OpenAI cobró también registra su costo (es gasto real).
     *
     * @test
     */
    public function una_entrega_fallida_con_consumo_tambien_registra()
    {
        $pedido = $this->pedido_pendiente();

        $this->entregar($pedido, 'fallida', $this->consumo(['costo_usd' => '0.031930']), false)
            ->assertStatus(200)
            ->assertExactJson(['ok' => true, 'estado' => 'fallida']);

        $pedido->refresh();

        $this->assertSame('fallida', $pedido->estado);
        $this->assertEqualsWithDelta(0.03193, (float) $pedido->costo_usd, 0.0000001);
        $this->assertNotNull($pedido->consumo_registrado_en);
    }

    /**
     * CA10: un pedido que el ERP ya había marcado fallido por vencimiento y recibe la `lista` tardía:
     * guarda la imagen y registra el consumo una vez; un reintento posterior no lo duplica.
     *
     * @test
     */
    public function la_lista_tardia_de_un_pedido_vencido_registra_una_sola_vez()
    {
        $pedido = $this->pedido_pendiente();
        PedidosDeImagenIaHelper::marcar_fallido($pedido, 'venció la espera');

        $this->assertSame('fallida', $pedido->fresh()->estado);

        $this->entregar($pedido, 'lista', $this->consumo(['costo_usd' => '0.050000']))->assertStatus(200);
        $this->entregar($pedido, 'lista', $this->consumo(['costo_usd' => '0.070000']))->assertStatus(200);

        $pedido->refresh();

        $this->assertSame('lista', $pedido->estado);
        $this->assertEqualsWithDelta(0.05, (float) $pedido->costo_usd, 0.0000001);
        $this->assertEqualsWithDelta(0.05, TopeDeTokensHelper::gasto_de_imagenes_del_mes($this->dueno), 0.0000001);
    }

    /**
     * CA11: un admin viejo no manda `consumo`: todo como hoy, nada registrado y el gasto sin imágenes.
     *
     * @test
     */
    public function sin_consumo_se_comporta_como_hoy()
    {
        $pedido = $this->pedido_pendiente();

        $this->entregar($pedido, 'lista', null)
            ->assertStatus(200)
            ->assertExactJson(['ok' => true, 'estado' => 'lista']);

        $pedido->refresh();

        $this->assertSame('lista', $pedido->estado);
        $this->assertNull($pedido->costo_usd);
        $this->assertNull($pedido->consumo_registrado_en);
        $this->assertEqualsWithDelta(0.0, TopeDeTokensHelper::gasto_de_imagenes_del_mes($this->dueno), 0.0000001);
    }

    /**
     * CA11: un `consumo` inválido (no es JSON, costo fuera de rango, tokens negativos o no enteros) no
     * bloquea la imagen: 200, imagen guardada, nada registrado y un warning que NO vuelca el cuerpo.
     *
     * @test
     * @dataProvider provider_consumos_invalidos
     */
    public function un_consumo_invalido_se_ignora_con_warning_y_la_imagen_se_guarda($consumo)
    {
        $pedido = $this->pedido_pendiente();

        $this->entregar($pedido, 'lista', $consumo)
            ->assertStatus(200)
            ->assertExactJson(['ok' => true, 'estado' => 'lista']);

        $pedido->refresh();

        $this->assertSame('lista', $pedido->estado);
        Storage::disk('local')->assertExists($pedido->path);
        $this->assertNull($pedido->costo_usd);
        $this->assertNull($pedido->consumo_registrado_en);

        $avisos = array_filter($this->log_capturado, function ($linea) {
            return strpos($linea, 'warning') === 0 && stripos($linea, 'consumo') !== false;
        });

        $this->assertNotEmpty($avisos, 'Un consumo inválido deja un warning.');

        foreach ($this->log_capturado as $linea) {
            $this->assertStringNotContainsString('7654321', $linea, 'El warning no vuelca el cuerpo del consumo.');
            $this->assertStringNotContainsString('XYZ', $linea, 'El warning no vuelca el cuerpo del consumo.');
        }
    }

    /**
     * @return array
     */
    public function provider_consumos_invalidos()
    {
        return [
            'no es json'         => ['consumo-roto-XYZ'],
            'costo fuera de tope' => [json_encode(['version' => 1, 'costo_usd' => '9.000000', 'input_tokens' => 50, 'output_tokens' => 7654321])],
            'costo negativo'     => [json_encode(['version' => 1, 'costo_usd' => '-0.010000', 'input_tokens' => 50, 'output_tokens' => 10])],
            'costo no numérico'  => [json_encode(['version' => 1, 'costo_usd' => 'XYZ', 'input_tokens' => 50, 'output_tokens' => 10])],
            'tokens negativos'   => [json_encode(['version' => 1, 'costo_usd' => '0.050000', 'input_tokens' => -1, 'output_tokens' => 10])],
            'tokens no enteros'  => [json_encode(['version' => 1, 'costo_usd' => '0.050000', 'input_tokens' => 'muchos', 'output_tokens' => 10])],
            'sin costo'          => [json_encode(['version' => 1, 'input_tokens' => 50, 'output_tokens' => 10])],
        ];
    }

    /**
     * CA11: base sin migrar (la columna del registro no existe): 200 y la imagen se guarda igual.
     *
     * @test
     */
    public function sin_la_columna_del_registro_la_entrega_sigue_andando()
    {
        $this->sin_la_columna('ia_imagen_pedidos', 'consumo_registrado_en', function () {
            /* `sin_la_columna()` revierte la transacción: el dueño y el pedido se arman acá adentro. */
            $this->dueno = User::create([
                'name'         => 'Dueño de la app',
                'company_name' => 'Ferretería de la app ' . uniqid(),
                'email'        => 'ia-app-' . uniqid() . '@test.local',
                'doc_number'   => self::DOCUMENTO . substr(uniqid(), -5),
                'password'     => \Illuminate\Support\Facades\Hash::make(self::CLAVE),
            ]);
            config(['app.USER_ID' => $this->dueno->id]);
            $this->dar_extension($this->dueno);

            $pedido = $this->pedido_pendiente();

            $this->entregar($pedido, 'lista', $this->consumo(['costo_usd' => '0.050000']))
                ->assertStatus(200)
                ->assertExactJson(['ok' => true, 'estado' => 'lista']);

            $this->assertSame('lista', $pedido->fresh()->estado);
            Storage::disk('local')->assertExists($pedido->fresh()->path);
        });
    }

    /**
     * Un consumo de otro dueño no entra en el saldo de este: el gasto de imágenes es por dueño.
     *
     * @test
     */
    public function el_consumo_de_un_negocio_no_cuenta_en_el_de_otro()
    {
        $pedido = $this->pedido_pendiente();

        $this->entregar($pedido, 'lista', $this->consumo(['costo_usd' => '0.250000']))->assertStatus(200);

        $otro = \App\Models\User::create([
            'name'         => 'Otro negocio',
            'company_name' => 'Otro ' . uniqid(),
            'email'        => 'otro-' . uniqid() . '@test.local',
            'password'     => \Illuminate\Support\Facades\Hash::make('x'),
        ]);

        $this->assertEqualsWithDelta(0.25, TopeDeTokensHelper::gasto_de_imagenes_del_mes($this->dueno), 0.0000001);
        $this->assertEqualsWithDelta(0.0, TopeDeTokensHelper::gasto_de_imagenes_del_mes($otro), 0.0000001);
    }

    /* -------------------------------------------------------------------------------------------------
     | Fixture
     * ---------------------------------------------------------------------------------------------- */

    /**
     * El string JSON de `consumo` del contrato §12.1, con los valores del ejemplo y lo que se pise.
     *
     * @param  array  $pisar
     * @return string
     */
    protected function consumo(array $pisar = [])
    {
        return json_encode(array_merge([
            'version'             => 1,
            'modelo'              => 'gpt-image-2',
            'costo_usd'           => '0.031930',
            'input_tokens'        => 50,
            'output_tokens'       => 1056,
            'input_text_tokens'   => 50,
            'input_image_tokens'  => 0,
            'output_image_tokens' => 1056,
        ], $pisar));
    }

    /**
     * El POST multipart del admin al resultado de un pedido.
     *
     * @param  \App\Models\IaImagenPedido  $pedido
     * @param  string  $estado
     * @param  string|null  $consumo  El string JSON; null = el admin viejo, que no manda el campo.
     * @param  bool  $con_imagen
     * @return \Illuminate\Testing\TestResponse
     */
    protected function entregar(IaImagenPedido $pedido, $estado, $consumo, $con_imagen = true)
    {
        $cuerpo = ['estado' => $estado];

        if ($con_imagen) {
            $cuerpo['imagen'] = UploadedFile::fake()->image('generada.png', 64, 64);
        }

        if (!is_null($consumo)) {
            $cuerpo['consumo'] = $consumo;
        }

        return $this->post('api/admin-sync/ia-imagenes/' . $pedido->uuid . '/resultado', $cuerpo, $this->del_admin());
    }

    /**
     * Un pedido pendiente del dueño, ya enviado al admin, creado "hoy" (15/12/2026).
     *
     * @return \App\Models\IaImagenPedido
     */
    protected function pedido_pendiente()
    {
        $conversacion = AiConversation::create([
            'user_id'      => $this->dueno->id,
            'auth_user_id' => $this->dueno->id,
            'titulo'       => 'Imagen',
        ]);

        $mensaje = AiMessage::create([
            'ai_conversation_id' => $conversacion->id,
            'rol'                => 'assistant',
            'estado'             => 'listo',
            'contenido'          => 'Te la estoy haciendo.',
            'canal'              => 'app',
        ]);

        return IaImagenPedido::create([
            'uuid'                => (string) Str::uuid(),
            'user_id'             => $this->dueno->id,
            'ai_message_id'       => $mensaje->id,
            'prompt'              => 'Una placa',
            'tamano'              => 'cuadrada',
            'estado'              => 'pendiente',
            'enviado_al_admin_en' => now(),
        ]);
    }
}
