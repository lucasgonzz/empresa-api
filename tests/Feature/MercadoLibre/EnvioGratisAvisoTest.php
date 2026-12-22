<?php

namespace Tests\Feature\MercadoLibre;

use App\Models\SyncToMeliArticle;
use App\Notifications\GlobalNotification;
use App\Services\MercadoLibre\ProductService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/**
 * Misión ml-envio-aviso-no-frena (22/12/2026). Medido contra la cuenta real: con un artículo barato
 * `items/validate` responde 400 con solo advertencias (`lost_me1_by_user` y
 * `free_shipping.cost_exceeded`) y `POST items` con ese mismo payload publica (201, me2, envío a
 * cargo del comprador). El sistema tiene que publicar, avisar cómo quedó el envío y, cuando no
 * puede publicar, contar todo lo que sabe (motivos, datos enviados y precios probados).
 *
 * @group mercado-libre
 */
class EnvioGratisAvisoTest extends MercadoLibreTestCase
{
    /** Precio del artículo de prueba (el medido con la cuenta real). */
    const PRECIO = 8162;

    /** Precio desde el cual el ML de mentira deja de decir que el envío supera al producto. */
    const UMBRAL = 11000;

    /** @var \App\Models\MeliCategory */
    protected $categoria;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->categoria = $this->categoria_local('MLA5232');
    }

    /**
     * Rutas de ML de un alta. El validate contesta según el precio que recibe (ver `validate_de_ml`).
     *
     * @param array<string, mixed> $shipping_del_item `shipping` del ítem que devuelve `POST items`.
     * @param array<string, mixed> $extra Rutas que pisan a las de base.
     * @return array<string, mixed>
     */
    protected function rutas(array $shipping_del_item = ['mode' => 'me2', 'free_shipping' => false], array $extra = [])
    {
        return array_merge([
            'GET categories/MLA5232'                                => [200, $this->categoria_ml_hoja('MLA5232', 60)],
            'GET users/'.self::SELLER_ID.'/available_listing_types' => [200, ['available' => [['id' => 'gold_special']]]],
            'POST items/validate'                                   => $this->validate_de_ml(self::UMBRAL),
            'POST items'                                            => [201, [
                'id'        => 'MLA111',
                'permalink' => 'https://articulo.mercadolibre.com.ar/MLA-111',
                'status'    => 'active',
                'shipping'  => $shipping_del_item,
            ]],
            'POST items/*/description'                              => [201, ['plain_text' => 'ok']],
        ], $extra);
    }

    /**
     * ML de mentira para el validate: siempre la advertencia de ME1 y, debajo del umbral, además la
     * del costo de envío (con el tipo que se pida).
     *
     * @param int $umbral
     * @param string $tipo `warning` o `error`.
     * @param array<int, array<string, string>> $otras Causas que se suman siempre.
     * @return \Closure
     */
    protected function validate_de_ml($umbral, $tipo = 'warning', array $otras = [])
    {
        return function ($request) use ($umbral, $tipo, $otras) {
            $causas = array_merge([
                ['code' => 'shipping.lost_me1_by_user', 'message' => 'User has not mode me1', 'type' => 'warning'],
            ], $otras);

            if ($request->data()['price'] < $umbral) {
                $causas[] = ['code' => 'shipping.free_shipping.cost_exceeded', 'message' => 'Free shipping costs exceeds sale', 'type' => $tipo];
            }

            return Http::response(['message' => 'Validation error', 'error' => 'validation_error', 'status' => 400, 'cause' => $causas], 400);
        };
    }

    /**
     * Publica un artículo nuevo al precio pedido y devuelve la sincronización ya procesada.
     *
     * @param array<string, mixed> $atributos
     * @return SyncToMeliArticle
     */
    protected function sincronizar(array $atributos = [])
    {
        $article = $this->articulo_ml($this->categoria, array_merge(['final_price' => self::PRECIO], $atributos));
        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        return $sync->fresh();
    }

    /**
     * Precios que se mandaron a `items/validate`, en orden.
     *
     * @return array<int, float>
     */
    protected function precios_validados()
    {
        $precios = [];
        foreach ($this->pedidos_ml('POST', 'items/validate') as $pedido) {
            $precios[] = (float) $pedido->data()['price'];
        }

        return $precios;
    }

    /**
     * La tabla con los tres precios: el actual, el más alto que rechaza y el más bajo que acepta.
     *
     * @param string $mensaje
     * @return void
     */
    protected function assert_tabla($mensaje)
    {
        $this->assertStringContainsString("\n• $8.162 (precio actual): con envío gratis lo rechaza.", $mensaje);
        $this->assertStringContainsString("\n• $10.500: con envío gratis todavía lo rechaza.", $mensaje);
        $this->assertStringContainsString("\n• $11.000: con envío gratis ya lo acepta.", $mensaje);
    }

    public function test_ca1_la_advertencia_de_costo_de_envio_no_frena_el_alta()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas());

        $sync = $this->sincronizar();

        $this->assertSame('exitosa', $sync->status, (string) $sync->error_message);
        $altas = $this->pedidos_ml('POST', 'items');
        $this->assertCount(1, $altas);
        $this->assertArrayNotHasKey('shipping', $altas[0]->data(), 'Se publica el mismo payload que se validó.');
        $this->assertSame('MLA111', $sync->article->me_li_id);
    }

    public function test_ca1_el_costo_de_envio_como_error_sigue_frenando()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas([], ['POST items/validate' => $this->validate_de_ml(self::UMBRAL, 'error')]));

        $sync = $this->sincronizar();

        $this->assertSame('error', $sync->status);
        $this->assertCount(0, $this->pedidos_ml('POST', 'items'));
    }

    public function test_ca2_publicada_con_envio_a_cargo_del_comprador_dice_por_que_y_trae_la_tabla()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas());

        $sync = $this->sincronizar();

        $this->assertStringStartsWith('Aviso: La publicación se creó con el envío a cargo del comprador', (string) $sync->error_message);
        $this->assertStringContainsString('el envío gratis cuesta más que el producto.', $sync->error_message);
        $this->assertStringNotContainsString('ATENCIÓN', $sync->error_message);
        $this->assert_tabla($sync->error_message);
    }

    public function test_ca2_publicada_con_envio_gratis_avisa_con_atencion()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas(['mode' => 'me2', 'free_shipping' => true]));

        $sync = $this->sincronizar();

        $this->assertSame('exitosa', $sync->status, (string) $sync->error_message);
        $this->assertStringStartsWith('Aviso: ATENCIÓN', (string) $sync->error_message);
        $this->assertStringContainsString('lo pagás vos', $sync->error_message);
        $this->assertStringContainsString('Revisala en Mercado Libre.', $sync->error_message);
        $this->assert_tabla($sync->error_message);
    }

    public function test_publicada_con_envio_gratis_notifica_al_dueno_porque_lo_paga_el()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas(['mode' => 'me2', 'free_shipping' => true]));

        $sync = $this->sincronizar();

        $this->assertSame('exitosa', $sync->status, (string) $sync->error_message);
        Notification::assertSentToTimes($this->owner, GlobalNotification::class, 1);
        Notification::assertSentTo($this->owner, GlobalNotification::class, function ($notification) use ($sync) {
            $bloque = $notification->info_to_show[0];

            return $notification->color_variant === 'warning'
                && $bloque['title'] === $sync->article->name
                && strpos($bloque['parrafos'][0], 'ATENCIÓN') === 0
                && strpos($bloque['parrafos'][0], 'lo pagás vos') !== false;
        });
    }

    public function test_publicada_con_envio_a_cargo_del_comprador_no_notifica()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas());

        $this->assertSame('exitosa', $this->sincronizar()->status);
        Notification::assertNothingSent();
    }

    public function test_ca3_la_tabla_usa_pocas_llamadas_y_se_cachea()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas());

        $this->sincronizar();

        $llamadas = count($this->precios_validados());
        $this->assertGreaterThan(1, $llamadas);
        $this->assertLessThanOrEqual(8, $llamadas, 'El validate del alta más 7 pruebas como máximo.');

        $segunda = $this->sincronizar();

        $this->assertCount($llamadas + 1, $this->precios_validados(), 'Mismo precio, categoría y medidas: la tabla sale de la caché.');
        $this->assert_tabla($segunda->error_message);
    }

    public function test_ca3_si_ningun_precio_pasa_respeta_el_tope_y_el_maximo_de_llamadas()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas([], ['POST items/validate' => $this->validate_de_ml(PHP_INT_MAX)]));

        $sync = $this->sincronizar(['final_price' => 1000]);

        $this->assertSame('exitosa', $sync->status, (string) $sync->error_message);
        $precios = $this->precios_validados();
        $this->assertLessThanOrEqual(8, count($precios));
        $this->assertLessThanOrEqual(200000, max($precios));
        $this->assertStringContainsString("\n• $200.000: con envío gratis todavía lo rechaza.", $sync->error_message);
        $this->assertStringNotContainsString('ya lo acepta', $sync->error_message);
    }

    /**
     * @dataProvider respuestas_de_prueba_fallida
     */
    public function test_ca3_una_prueba_fallida_omite_la_tabla_y_no_frena($status, $cuerpo)
    {
        $this->conector_ml();
        $validate = $this->validate_de_ml(self::UMBRAL);
        $this->fake_ml($this->rutas(['mode' => 'me2', 'free_shipping' => false], [
            'POST items/validate' => function ($request) use ($validate, $status, $cuerpo) {
                return (float) $request->data()['price'] === (float) self::PRECIO
                    ? $validate($request)
                    : Http::response($cuerpo, $status);
            },
        ]));

        $sync = $this->sincronizar();

        $this->assertSame('exitosa', $sync->status, (string) $sync->error_message);
        $this->assertSame('MLA111', $sync->article->me_li_id);
        $this->assertStringContainsString('a cargo del comprador', $sync->error_message);
        $this->assertStringNotContainsString('•', $sync->error_message);
        $this->assertCount(2, $this->precios_validados(), 'Con la primera prueba fallida no se sigue probando.');
    }

    /** Respuestas que no permiten saber si a ese precio pasa. */
    public static function respuestas_de_prueba_fallida()
    {
        return [
            'límite de llamadas'  => [429, ['message' => 'too many requests']],
            'ML caído'            => [500, ['message' => 'error']],
            '400 sin causas'      => [400, ['message' => 'Validation error']],
            'error que no estaba' => [400, ['cause' => [['code' => 'item.price.invalid', 'type' => 'error']]]],
        ];
    }

    public function test_ca3_el_rechazo_que_incluye_el_costo_de_envio_trae_la_tabla()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas([], ['POST items/validate' => $this->validate_de_ml(self::UMBRAL, 'error')]));

        $sync = $this->sincronizar();

        $this->assertSame('error', $sync->status);
        $this->assert_tabla($sync->error_message);
        $this->assertStringNotContainsString('Free shipping costs', $sync->error_message);
    }

    public function test_ca4_con_mercado_envios_2_no_se_menciona_mercado_envios_1()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas(['mode' => 'me2', 'free_shipping' => false], [
            'POST items/validate' => $this->validate_de_ml(0),
        ]));

        $sync = $this->sincronizar();

        $this->assertSame('exitosa', $sync->status, (string) $sync->error_message);
        $this->assertNull($sync->error_message);
    }

    public function test_ca4_y_ca5_el_rechazo_separa_lo_que_frena_de_los_avisos_y_cuenta_lo_enviado()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas([], ['POST items/validate' => $this->validate_de_ml(self::UMBRAL, 'warning', [
            ['code' => 'item.attribute.missing_required', 'message' => 'The attributes [MODEL] are required', 'type' => 'error'],
        ])]));

        $sync = $this->sincronizar(['peso' => 0.35, 'alto' => 10, 'ancho' => 20, 'profundidad' => 30]);

        $this->assertSame('error', $sync->status);
        $mensaje = $sync->error_message;

        $partes = preg_split('/\n(?=Lo que la frena:|Avisos que no la frenan:|Datos que se enviaron:)/u', $mensaje);
        $this->assertCount(4, $partes, $mensaje);
        $this->assertStringContainsString('no se publicó nada', $partes[0]);
        $this->assertStringContainsString('Modelo', $partes[1]);
        $this->assertStringNotContainsString('envío gratis', $partes[1]);
        $this->assertStringContainsString('el envío gratis cuesta más que el producto', $partes[2]);
        $this->assertStringNotContainsString('Forma de envío', $mensaje, 'La advertencia de ME1 no es un motivo.');

        foreach ([
            '• Precio: $8.162.',
            '• Tipo de publicación: Clásica.',
            '• Condición: Nuevo.',
            '• Categoría: Martillos (MLA5232).',
            '• Stock: 10.',
            '• Paquete: peso 350 g, alto 10 cm, ancho 20 cm, largo 30 cm.',
        ] as $linea) {
            $this->assertStringContainsString($linea, $partes[3]);
        }

        $this->assertStringNotContainsString('The attributes', $mensaje);
        $this->assertStringNotContainsString('item.attribute.missing_required', $mensaje);
        $this->assertStringContainsString('item.attribute.missing_required', $sync->error_message_crudo);
    }

    public function test_ca5_el_rechazo_del_post_items_tambien_cuenta_lo_enviado()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas([], [
            'POST items/validate' => [204, null],
            'POST items'          => [400, ['cause' => [['code' => 'item.pictures.invalid', 'message' => 'Bad picture', 'type' => 'error']]]],
        ]));

        $sync = $this->sincronizar();

        $this->assertSame('error', $sync->status);
        $this->assertStringContainsString("\nLo que la frena:\n• Fotos rechazadas.", $sync->error_message);
        $this->assertStringContainsString("\nDatos que se enviaron:\n• Precio: $8.162.", $sync->error_message);
        $this->assertStringContainsString('• Paquete: el peso y las medidas no están cargados.', $sync->error_message);
        $this->assertStringNotContainsString('Avisos que no la frenan:', $sync->error_message);
        $this->assertStringNotContainsString('Bad picture', $sync->error_message);
    }

    public function test_ca5_un_cambio_de_stock_no_repite_la_notificacion_del_mismo_rechazo()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas([], [
            'POST items/validate' => [400, ['cause' => [['code' => 'item.pictures.invalid', 'type' => 'error']]]],
        ]));

        $article = $this->articulo_ml($this->categoria);
        $service = new ProductService($this->owner->id);
        $service->sync_article($this->sync_pendiente($article));

        $article->stock = 9;
        $article->save();
        $segunda = $this->sync_pendiente($article);
        $service->sync_article($segunda);

        $this->assertStringContainsString('• Stock: 9.', $segunda->fresh()->error_message);
        Notification::assertSentToTimes($this->owner, GlobalNotification::class, 1);
    }
}
