<?php

namespace Tests\Feature\MercadoLibre;

use App\Models\Article;
use App\Models\ArticleMeliAttribute;
use App\Models\Brand;
use App\Models\PriceType;
use App\Models\SyncToMeliArticle;
use App\Notifications\GlobalNotification;
use App\Services\MercadoLibre\ErrorHandler;
use App\Services\MercadoLibre\ProductService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/**
 * Sincronización de artículos hacia Mercado Libre (misión mercado-libre-integracion, 27/10/2026):
 * alta clásica y User Products, validate antes de publicar, precio (fallback y mínimo), 429 →
 * pendiente, stock 0 en publicaciones nuevas vs gratuitas, artículo borrado, actualización sin
 * cambios, el gate de `add_article_to_sync` y el comando.
 *
 * @group mercado-libre
 */
class PublicacionTest extends MercadoLibreTestCase
{
    /** @var \App\Models\MeliCategory */
    protected $categoria;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->categoria = $this->categoria_local('MLA5232');
    }

    /**
     * Rutas de ML que usa cualquier alta.
     *
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    protected function rutas_de_alta(array $extra = [])
    {
        return array_merge([
            'GET categories/MLA5232'                       => [200, $this->categoria_ml_hoja('MLA5232', 60)],
            'GET users/'.self::SELLER_ID.'/available_listing_types' => [200, ['available' => [['id' => 'gold_special'], ['id' => 'gold_pro'], ['id' => 'free']]]],
            'POST items/validate'                          => [204, null],
            'POST items'                                   => [201, [
                'id'              => 'MLA111',
                'permalink'       => 'https://articulo.mercadolibre.com.ar/MLA-111-martillo',
                'status'          => 'active',
                'user_product_id' => null,
            ]],
            'POST items/*/description'                     => [201, ['plain_text' => 'ok']],
            'PUT items/*/description'                      => [200, ['plain_text' => 'ok']],
        ], $extra);
    }

    /**
     * Ítem de ML ya publicado, con la forma de `GET items/{id}`.
     *
     * @param Article $article
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    protected function item_publicado(Article $article, array $extra = [])
    {
        return array_merge([
            'id'                 => 'MLA222',
            'title'              => $article->name,
            'family_name'        => null,
            'category_id'        => 'MLA5232',
            'price'              => 15000,
            'available_quantity' => 10,
            'sold_quantity'      => 0,
            'listing_type_id'    => 'gold_special',
            'condition'          => 'new',
            'status'             => 'active',
            'permalink'          => 'https://articulo.mercadolibre.com.ar/MLA-222',
            'tags'               => [],
        ], $extra);
    }

    /**
     * Cuerpo JSON (array) de un pedido grabado por el fake.
     *
     * @param \Illuminate\Http\Client\Request $request
     * @return array<string, mixed>
     */
    protected function cuerpo($request)
    {
        return $request->data();
    }

    /**
     * Atributos del payload indexados por id.
     *
     * @param array<string, mixed> $payload
     * @return array<string, array<string, string>>
     */
    protected function atributos_por_id(array $payload)
    {
        $por_id = [];
        foreach (isset($payload['attributes']) ? $payload['attributes'] : [] as $atributo) {
            $por_id[$atributo['id']] = $atributo;
        }

        return $por_id;
    }

    /**
     * Índice (orden) del primer pedido grabado que cumple método + patrón.
     *
     * @param string $metodo
     * @param string $path_exacto
     * @return int|null
     */
    protected function orden_del_pedido($metodo, $path_exacto)
    {
        foreach (Http::recorded() as $i => $par) {
            $path = ltrim((string) parse_url($par[0]->url(), PHP_URL_PATH), '/');
            if (strtoupper($par[0]->method()) === $metodo && $path === $path_exacto) {
                return $i;
            }
        }

        return null;
    }

    public function test_alta_clasica_valida_antes_publica_con_title_y_atributos_automaticos()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());

        $marca = Brand::create(['name' => 'Stanley', 'user_id' => $this->owner->id]);
        $article = $this->articulo_ml($this->categoria, ['brand_id' => $marca->id, 'meli_descripcion' => 'Martillo de acero forjado.']);

        ArticleMeliAttribute::create([
            'article_id'        => $article->id,
            'meli_attribute_id' => $this->atributo($this->categoria, 'MODEL')->id,
            'value_name'        => 'M-100',
        ]);

        $sync = $this->sync_pendiente($article);

        (new ProductService($this->owner->id))->sync_article($sync);

        $sync = $sync->fresh();
        $this->assertSame('exitosa', $sync->status, (string) $sync->error_message);

        $validate = $this->orden_del_pedido('POST', 'items/validate');
        $alta = $this->orden_del_pedido('POST', 'items');
        $this->assertNotNull($validate, 'No se validó con ML antes de publicar.');
        $this->assertNotNull($alta);
        $this->assertLessThan($alta, $validate, 'El validate tiene que ir ANTES del POST items.');

        $payload = $this->cuerpo($this->pedidos_ml('POST', 'items')[0]);

        $this->assertSame($article->name, $payload['title']);
        $this->assertArrayNotHasKey('family_name', $payload);
        $this->assertEquals(15000, $payload['price'], 'Sin lista para ML tiene que usar el precio final.');
        $this->assertSame(10, $payload['available_quantity']);
        $this->assertSame('gold_special', $payload['listing_type_id']);
        $this->assertSame([['source' => 'https://imagenes.comerciocity.test/martillo-'.$article->id.'.jpg']], $payload['pictures']);

        $atributos = $this->atributos_por_id($payload);
        $this->assertSame('Stanley', $atributos['BRAND']['value_name']);
        $this->assertSame('7790001234567', $atributos['GTIN']['value_name']);
        $this->assertSame('SKU-PRUEBA-1', $atributos['SELLER_SKU']['value_name']);
        $this->assertSame('M-100', $atributos['MODEL']['value_name']);

        $article = $article->fresh();
        $this->assertSame('MLA111', $article->me_li_id);
        $this->assertSame('https://articulo.mercadolibre.com.ar/MLA-111-martillo', $article->meli_permalink);
        $this->assertSame('active', $article->meli_status);

        $descripciones = $this->pedidos_ml('POST', 'items/MLA111/description');
        $this->assertCount(1, $descripciones);
        $this->assertSame('Martillo de acero forjado.', $this->cuerpo($descripciones[0])['plain_text']);
    }

    // ------------------------------------------------------------------------------------------
    // Misión ml-envio-gratis-servian: peso y medidas del paquete (sin ellas ML calcula el envío
    // gratis con las medidas por defecto de la categoría y rechaza repuestos chicos)
    // ------------------------------------------------------------------------------------------

    /**
     * Le agrega a la categoría los atributos de medidas del paquete que ML ofrece en algunas.
     *
     * @param \App\Models\MeliCategory $categoria
     * @return void
     */
    protected function agregar_atributos_de_paquete($categoria)
    {
        foreach (['SELLER_PACKAGE_WEIGHT', 'SELLER_PACKAGE_HEIGHT', 'SELLER_PACKAGE_WIDTH', 'SELLER_PACKAGE_LENGTH'] as $meli_id) {
            \App\Models\MeliAttribute::create([
                'meli_id'          => $meli_id,
                'name'             => $meli_id,
                'value_type'       => 'number_unit',
                'meli_category_id' => $categoria->id,
            ]);
        }
    }

    /**
     * Medidas del repuesto de Servian: 350 g, 10 x 20 x 30 cm (peso en kg, medidas en cm).
     *
     * @return array<string, mixed>
     */
    protected function medidas_de_paquete()
    {
        return ['peso' => 0.35, 'alto' => 10, 'ancho' => 20, 'profundidad' => 30];
    }

    public function test_ca1_el_alta_manda_las_medidas_del_paquete_como_atributos_si_la_categoria_los_tiene()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());
        $this->agregar_atributos_de_paquete($this->categoria);

        $article = $this->articulo_ml($this->categoria, $this->medidas_de_paquete());
        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);
        $this->assertSame('exitosa', $sync->fresh()->status, (string) $sync->fresh()->error_message);

        $payload = $this->cuerpo($this->pedidos_ml('POST', 'items')[0]);
        $atributos = $this->atributos_por_id($payload);

        $this->assertSame('350 g', $atributos['SELLER_PACKAGE_WEIGHT']['value_name']);
        $this->assertSame('10 cm', $atributos['SELLER_PACKAGE_HEIGHT']['value_name']);
        $this->assertSame('20 cm', $atributos['SELLER_PACKAGE_WIDTH']['value_name']);
        $this->assertSame('30 cm', $atributos['SELLER_PACKAGE_LENGTH']['value_name']);
        $this->assertArrayNotHasKey('shipping', $payload, 'Con los atributos en la categoría no hace falta shipping.dimensions.');
    }

    public function test_ca2_un_atributo_de_paquete_cargado_a_mano_gana_sobre_el_automatico()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());
        $this->agregar_atributos_de_paquete($this->categoria);

        $article = $this->articulo_ml($this->categoria, $this->medidas_de_paquete());
        ArticleMeliAttribute::create([
            'article_id'        => $article->id,
            'meli_attribute_id' => $this->atributo($this->categoria, 'SELLER_PACKAGE_WEIGHT')->id,
            'value_name'        => '500',
        ]);

        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);
        $this->assertSame('exitosa', $sync->fresh()->status, (string) $sync->fresh()->error_message);

        $atributos = $this->atributos_por_id($this->cuerpo($this->pedidos_ml('POST', 'items')[0]));

        $this->assertSame('500', $atributos['SELLER_PACKAGE_WEIGHT']['value_name'], 'Lo cargado a mano gana.');
        $this->assertSame('10 cm', $atributos['SELLER_PACKAGE_HEIGHT']['value_name'], 'Los que no cargó salen del artículo.');
    }

    public function test_ca3_sin_los_atributos_en_la_categoria_las_medidas_viajan_en_shipping_dimensions()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());

        $article = $this->articulo_ml($this->categoria, $this->medidas_de_paquete());
        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);
        $this->assertSame('exitosa', $sync->fresh()->status, (string) $sync->fresh()->error_message);

        $payload = $this->cuerpo($this->pedidos_ml('POST', 'items')[0]);

        $this->assertSame('10x20x30,350', $payload['shipping']['dimensions']);
        $this->assertArrayNotHasKey('free_shipping', $payload['shipping'], 'Si el envío es gratis lo decide ML.');
        $this->assertArrayNotHasKey('mode', $payload['shipping']);

        $atributos = $this->atributos_por_id($payload);
        $this->assertArrayNotHasKey('SELLER_PACKAGE_WEIGHT', $atributos);
        $this->assertArrayNotHasKey('SELLER_PACKAGE_HEIGHT', $atributos);
    }

    public function test_ca4_sin_medidas_o_con_alguna_en_cero_no_se_manda_nada_del_paquete()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());
        $this->agregar_atributos_de_paquete($this->categoria);

        // Sin ningún dato y con el largo en 0: los dos casos sin dato completo.
        $sin_medidas = $this->articulo_ml($this->categoria);
        $con_cero = $this->articulo_ml($this->categoria, ['peso' => 0.35, 'alto' => 10, 'ancho' => 20, 'profundidad' => 0]);

        foreach ([$sin_medidas, $con_cero] as $article) {
            $sync = $this->sync_pendiente($article);
            (new ProductService($this->owner->id))->sync_article($sync);
            $this->assertSame('exitosa', $sync->fresh()->status, (string) $sync->fresh()->error_message);
        }

        $altas = $this->pedidos_ml('POST', 'items');
        $this->assertCount(2, $altas);

        $payload_sin_medidas = $this->cuerpo($altas[0]);
        $this->assertArrayNotHasKey('shipping', $payload_sin_medidas);
        foreach (array_keys($this->atributos_por_id($payload_sin_medidas)) as $meli_id) {
            $this->assertStringStartsNotWith('SELLER_PACKAGE_', $meli_id);
        }

        // Con el largo en 0 no se mandan ni las medidas completas ni el peso suelto ni la mezcla.
        $payload_con_cero = $this->cuerpo($altas[1]);
        $this->assertArrayNotHasKey('shipping', $payload_con_cero);
        $atributos = $this->atributos_por_id($payload_con_cero);
        $this->assertArrayNotHasKey('SELLER_PACKAGE_LENGTH', $atributos, 'Un 0 es "sin dato", no se manda.');
    }

    public function test_ca5_la_actualizacion_manda_las_medidas_como_atributos_y_despues_no_las_repite()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());
        $this->agregar_atributos_de_paquete($this->categoria);

        // Publicado sin medidas.
        $article = $this->articulo_ml($this->categoria);
        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);
        $this->assertSame('exitosa', $sync->fresh()->status, (string) $sync->fresh()->error_message);

        // El comercio carga peso y medidas: tiene que contar como cambio y viajar en el PUT.
        $article->update($this->medidas_de_paquete());
        $article = $article->fresh();
        $this->rutas_ml['GET items/MLA111'] = [200, $this->item_publicado($article, ['id' => 'MLA111'])];
        $this->rutas_ml['PUT items/MLA111'] = [200, ['id' => 'MLA111', 'status' => 'active']];

        $sync2 = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync2);
        $this->assertSame('exitosa', $sync2->fresh()->status, (string) $sync2->fresh()->error_message);

        $puts = $this->pedidos_ml('PUT', 'items/MLA111');
        $this->assertCount(1, $puts);
        $atributos = $this->atributos_por_id($this->cuerpo($puts[0]));
        $this->assertSame('350 g', $atributos['SELLER_PACKAGE_WEIGHT']['value_name']);
        $this->assertSame('30 cm', $atributos['SELLER_PACKAGE_LENGTH']['value_name']);

        // Sin cambios después: no hay un PUT más (se conserva el ahorro de llamadas).
        $sync3 = $this->sync_pendiente($article->fresh());
        (new ProductService($this->owner->id))->sync_article($sync3);
        $this->assertCount(1, $this->pedidos_ml('PUT', 'items/MLA111'));
    }

    public function test_ca5_la_actualizacion_manda_shipping_dimensions_si_la_categoria_no_tiene_los_atributos()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());

        $article = $this->articulo_ml($this->categoria);
        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);
        $this->assertSame('exitosa', $sync->fresh()->status, (string) $sync->fresh()->error_message);

        $article->update($this->medidas_de_paquete());
        $article = $article->fresh();
        $this->rutas_ml['GET items/MLA111'] = [200, $this->item_publicado($article, ['id' => 'MLA111'])];
        $this->rutas_ml['PUT items/MLA111'] = [200, ['id' => 'MLA111', 'status' => 'active']];

        $sync2 = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync2);
        $this->assertSame('exitosa', $sync2->fresh()->status, (string) $sync2->fresh()->error_message);

        $puts = $this->pedidos_ml('PUT', 'items/MLA111');
        $this->assertCount(1, $puts);
        $this->assertSame('10x20x30,350', $this->cuerpo($puts[0])['shipping']['dimensions']);

        // Mismas medidas: no se vuelve a mandar. Medidas nuevas: sí.
        $sync3 = $this->sync_pendiente($article->fresh());
        (new ProductService($this->owner->id))->sync_article($sync3);
        $this->assertCount(1, $this->pedidos_ml('PUT', 'items/MLA111'), 'Sin cambios no hay otro PUT.');

        $article->update(['alto' => 12]);
        $sync4 = $this->sync_pendiente($article->fresh());
        (new ProductService($this->owner->id))->sync_article($sync4);
        $puts = $this->pedidos_ml('PUT', 'items/MLA111');
        $this->assertCount(2, $puts);
        $this->assertSame('12x20x30,350', $this->cuerpo($puts[1])['shipping']['dimensions']);
    }

    public function test_ca5_si_ml_rechaza_el_put_combinado_las_medidas_no_se_dan_por_mandadas()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());

        // Publicado sin medidas y después el comercio las carga.
        $article = $this->articulo_ml($this->categoria);
        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);
        $this->assertSame('exitosa', $sync->fresh()->status, (string) $sync->fresh()->error_message);

        $article->update(array_merge($this->medidas_de_paquete(), ['stock' => 3]));
        $article = $article->fresh();
        $this->rutas_ml['GET items/MLA111'] = [200, $this->item_publicado($article, ['id' => 'MLA111'])];

        // ML rechaza todo PUT que traiga las medidas y sólo deja pasar el stock.
        $this->rutas_ml['PUT items/MLA111'] = function ($request) {
            if (isset($request->data()['shipping'])) {
                return Http::response([
                    'message' => 'Validation error', 'error' => 'validation_error', 'status' => 400,
                    'cause'   => [['code' => 'shipping.dimensions.invalid', 'message' => 'Invalid dimensions', 'type' => 'error']],
                ], 400);
            }

            return Http::response(['id' => 'MLA111', 'status' => 'active'], 200);
        };

        $sync2 = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync2);
        $this->assertSame('error', $sync2->fresh()->status);

        $estado = json_decode((string) $article->fresh()->meli_sync_state, true);
        $this->assertTrue(!is_array($estado) || !isset($estado['dimensiones']), 'Las medidas no llegaron: no se anotan como mandadas.');

        // ML vuelve a aceptar: el siguiente sync reenvía las medidas.
        $this->rutas_ml['PUT items/MLA111'] = [200, ['id' => 'MLA111', 'status' => 'active']];
        $sync3 = $this->sync_pendiente($article->fresh());
        (new ProductService($this->owner->id))->sync_article($sync3);

        $puts = $this->pedidos_ml('PUT', 'items/MLA111');
        $ultimo = $this->cuerpo($puts[count($puts) - 1]);
        $this->assertSame('10x20x30,350', $ultimo['shipping']['dimensions']);
    }

    // ------------------------------------------------------------------------------------------
    // Misión ml-envio-gratis-servian, parte 2: la cuenta tiene envío gratis a todo el país por
    // defecto y, si el costo supera el precio, se reintenta con el envío a cargo del comprador.
    // ------------------------------------------------------------------------------------------

    /**
     * Respuesta del validate de ML con el costo de envío gratis superando el precio.
     *
     * @return \Illuminate\Http\Client\Response|\GuzzleHttp\Promise\PromiseInterface
     */
    protected function rechazo_por_costo_de_envio()
    {
        return Http::response([
            'message' => 'Validation error', 'error' => 'validation_error', 'status' => 400,
            'cause'   => [
                ['code' => 'shipping.lost_me1_by_user', 'message' => 'User has not mode me1', 'type' => 'warning'],
                ['code' => 'shipping.free_shipping.cost_exceeded', 'message' => 'Free shipping costs exceeds sale', 'type' => 'error'],
            ],
        ], 400);
    }

    /**
     * Pedidos grabados a `POST items/validate`: el cuerpo de cada uno, en orden.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function cuerpos_de_validate()
    {
        $cuerpos = [];
        foreach ($this->pedidos_ml('POST', 'items/validate') as $pedido) {
            $cuerpos[] = $this->cuerpo($pedido);
        }

        return $cuerpos;
    }

    public function test_costo_de_envio_excedido_reintenta_con_envio_a_cargo_del_comprador_y_avisa()
    {
        $this->conector_ml();
        // La primera validación (sin free_shipping:false) es rechazada; la segunda pasa.
        $this->fake_ml($this->rutas_de_alta([
            'POST items/validate' => function ($request) {
                $shipping = isset($request->data()['shipping']) ? $request->data()['shipping'] : [];

                return array_key_exists('free_shipping', $shipping)
                    ? Http::response(null, 204)
                    : $this->rechazo_por_costo_de_envio();
            },
        ]));

        $article = $this->articulo_ml($this->categoria);
        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $sync = $sync->fresh();
        $this->assertSame('exitosa', $sync->status, (string) $sync->error_message);
        $this->assertStringContainsString(
            'El envío gratis superaba el precio de venta, así que se publicó con el envío a cargo del comprador.',
            (string) $sync->error_message
        );

        $validaciones = $this->cuerpos_de_validate();
        $this->assertCount(2, $validaciones, 'Se reintenta UNA sola vez.');
        $this->assertArrayNotHasKey('shipping', $validaciones[0], 'De entrada no se manda free_shipping.');

        $altas = $this->pedidos_ml('POST', 'items');
        $this->assertCount(1, $altas);
        $this->assertSame(
            ['mode' => 'me2', 'free_shipping' => false, 'local_pick_up' => false],
            $this->cuerpo($altas[0])['shipping']
        );
        $this->assertSame('MLA111', $article->fresh()->me_li_id);
    }

    public function test_costo_de_envio_excedido_si_la_segunda_validacion_tambien_falla_da_el_error_original_sin_publicar()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta([
            'POST items/validate' => function ($request) {
                return $this->rechazo_por_costo_de_envio();
            },
        ]));

        $article = $this->articulo_ml($this->categoria);
        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        // Desde ml-envio-aviso-no-frena, después del reintento se prueban otros precios para la tabla:
        // al precio del artículo siguen siendo dos validaciones (la original y el reintento).
        $al_precio_del_articulo = array_filter($this->cuerpos_de_validate(), function ($cuerpo) {
            return (float) $cuerpo['price'] === 15000.0;
        });
        $this->assertCount(2, $al_precio_del_articulo, 'Se reintenta UNA sola vez.');
        $this->assertCount(0, $this->pedidos_ml('POST', 'items'), 'Si no valida ninguno de los dos, no se publica.');

        $sync = $sync->fresh();
        $this->assertSame('error', $sync->status);
        $this->assertStringContainsString('no se publicó nada', $sync->error_message);
        $this->assertStringContainsString('Mercado Libre calculó un costo de envío gratis mayor que el precio de venta', $sync->error_message);
        $this->assertNull($article->fresh()->me_li_id);
    }

    public function test_si_el_validate_pasa_limpio_no_se_manda_free_shipping()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());

        $article = $this->articulo_ml($this->categoria);
        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);
        $this->assertSame('exitosa', $sync->fresh()->status, (string) $sync->fresh()->error_message);
        $this->assertNull($sync->fresh()->error_message, 'Sin rechazo no hay aviso.');

        $this->assertCount(1, $this->cuerpos_de_validate());
        $this->assertArrayNotHasKey('shipping', $this->cuerpo($this->pedidos_ml('POST', 'items')[0]));
    }

    public function test_el_reintento_por_costo_de_envio_conserva_las_dimensiones_y_las_anota()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta([
            'POST items/validate' => function ($request) {
                $shipping = isset($request->data()['shipping']) ? $request->data()['shipping'] : [];

                return array_key_exists('free_shipping', $shipping)
                    ? Http::response(null, 204)
                    : $this->rechazo_por_costo_de_envio();
            },
        ]));

        // Categoría sin SELLER_PACKAGE_*: las medidas viajan en shipping.dimensions.
        $article = $this->articulo_ml($this->categoria, $this->medidas_de_paquete());
        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);
        $this->assertSame('exitosa', $sync->fresh()->status, (string) $sync->fresh()->error_message);

        $validaciones = $this->cuerpos_de_validate();
        $this->assertSame(['dimensions' => '10x20x30,350'], $validaciones[0]['shipping']);

        $shipping = $this->cuerpo($this->pedidos_ml('POST', 'items')[0])['shipping'];
        $this->assertSame('10x20x30,350', $shipping['dimensions']);
        $this->assertSame('me2', $shipping['mode']);
        $this->assertFalse($shipping['free_shipping']);
        $this->assertFalse($shipping['local_pick_up']);

        // El estado guardado refleja lo que se mandó: las medidas quedan anotadas.
        $estado = json_decode((string) $article->fresh()->meli_sync_state, true);
        $this->assertArrayHasKey('dimensiones', $estado);
    }

    public function test_alta_user_products_manda_family_name_y_no_title()
    {
        $this->conector_ml([], [
            'nickname' => 'VENDEDOR_PRUEBA', 'user_product_seller' => true, 'multiorigen' => false, 'site_id' => 'MLA',
            'conectado_en' => Carbon::now()->subDays(3)->toIso8601String(),
        ]);
        $this->fake_ml($this->rutas_de_alta());

        $article = $this->articulo_ml($this->categoria);
        $sync = $this->sync_pendiente($article);

        (new ProductService($this->owner->id))->sync_article($sync);

        $this->assertSame('exitosa', $sync->fresh()->status, (string) $sync->fresh()->error_message);

        foreach (['items/validate', 'items'] as $path) {
            $payload = $this->cuerpo($this->pedidos_ml('POST', $path)[0]);
            $this->assertSame($article->name, $payload['family_name'], $path);
            $this->assertArrayNotHasKey('title', $payload, $path.': en User Products ML rechaza el title.');
        }
    }

    public function test_el_titulo_se_recorta_al_largo_de_la_categoria()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta([
            'GET categories/MLA5232' => [200, $this->categoria_ml_hoja('MLA5232', 20)],
        ]));

        $article = $this->articulo_ml($this->categoria, ['name' => 'Martillo de carpintero con mango de fibra de vidrio']);
        $sync = $this->sync_pendiente($article);

        (new ProductService($this->owner->id))->sync_article($sync);

        $payload = $this->cuerpo($this->pedidos_ml('POST', 'items')[0]);
        $this->assertLessThanOrEqual(20, mb_strlen($payload['title']));
        $this->assertSame('Martillo de carpinte', $payload['title']);
    }

    public function test_si_ml_no_valida_no_se_publica_y_queda_el_motivo_legible()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta([
            'POST items/validate' => [400, [
                'message' => 'Validation error',
                'error'   => 'validation_error',
                'status'  => 400,
                'cause'   => [
                    ['code' => 'item.attribute.missing_required', 'message' => 'The attributes [MODEL] are required for category MLA5232', 'type' => 'error'],
                    ['code' => 'item.title.length', 'message' => 'Title is too long', 'type' => 'warning'],
                ],
            ]],
        ]));

        $article = $this->articulo_ml($this->categoria);
        $sync = $this->sync_pendiente($article);

        (new ProductService($this->owner->id))->sync_article($sync);

        $this->assertCount(0, $this->pedidos_ml('POST', 'items'), 'Con el validate fallido no se puede publicar.');

        $sync = $sync->fresh();
        $this->assertSame('error', $sync->status);
        $this->assertStringContainsString('no se publicó nada', $sync->error_message);
        $this->assertStringContainsString('son obligatorios para la categoría', $sync->error_message);
        $this->assertStringContainsString('Modelo', $sync->error_message);
        $this->assertStringNotContainsString('item.attribute.missing_required', $sync->error_message);
        $this->assertStringContainsString('item.attribute.missing_required', $sync->error_message_crudo);
        $this->assertStringNotContainsString('Title is too long', $sync->error_message, 'Con errores, las advertencias no se mezclan.');
        $this->assertNull($article->fresh()->me_li_id);

        Notification::assertSentTo($this->owner, GlobalNotification::class);
    }

    public function test_el_alta_rechazada_no_muestra_el_cuerpo_invalido_en_el_modal_ni_en_el_historial()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta([
            'POST items' => [400, 'respuesta no JSON, solo para diagnóstico'],
        ]));

        $article = $this->articulo_ml($this->categoria);
        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $sync->refresh();
        $this->assertSame('error', $sync->status);
        $this->assertStringContainsString('soporte', $sync->error_message);
        $this->assertStringNotContainsString('solo para diagnóstico', $sync->error_message);
        $this->assertStringContainsString('solo para diagnóstico', $sync->error_message_crudo);
        $this->assertArrayNotHasKey('error_message_crudo', $sync->toArray());
        Notification::assertSentTo($this->owner, GlobalNotification::class, function ($notification) {
            $detalle = $notification->info_to_show[0]['parrafos'][0];

            return strpos($detalle, 'soporte') !== false && strpos($detalle, 'solo para diagnóstico') === false;
        });
        $this->assertCount(1, $this->pedidos_ml('POST', 'items'));
        $this->assertNull($article->fresh()->me_li_id);
    }

    /** @dataProvider datos_del_paquete_rechazado */
    public function test_el_error_de_costo_de_envio_explica_como_reintentarlo(array $medidas, $usar_atributos, $indicacion)
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta([
            'POST items/validate' => [400, [
                'message' => 'Validation error',
                'cause' => [
                    ['code' => 'shipping.lost_me1_by_user', 'message' => 'User has not mode me1', 'type' => 'warning'],
                    ['code' => 'shipping.free_shipping.cost_exceeded', 'message' => 'Free shipping costs exceeds sale', 'type' => 'error'],
                ],
            ]],
        ]));

        if ($usar_atributos) {
            $this->agregar_atributos_de_paquete($this->categoria);
        }

        $article = $this->articulo_ml($this->categoria, $medidas);
        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $sync = $sync->fresh();
        $this->assertSame('error', $sync->status);
        $this->assertStringContainsString($indicacion, $sync->error_message);
        $this->assertStringContainsString('Sincronizar ahora', $sync->error_message);
        $this->assertStringNotContainsString('shipping.free_shipping.cost_exceeded', $sync->error_message);
        $this->assertStringContainsString('shipping.free_shipping.cost_exceeded', $sync->error_message_crudo);
        $this->assertCount(0, $this->pedidos_ml('POST', 'items'));
        Notification::assertSentTo($this->owner, GlobalNotification::class);
    }

    /** Casos sin medidas, con medidas parciales y con los dos formatos completos que recibe ML. */
    public static function datos_del_paquete_rechazado()
    {
        $medidas_completas = ['peso' => 0.35, 'alto' => 10, 'ancho' => 20, 'profundidad' => 30];
        $completar = 'Cargá el peso (kg), alto, ancho y largo (cm)';
        $revisar = 'Revisá el peso y las medidas del paquete, y el precio para Mercado Libre';

        return [
            'sin medidas' => [[], true, $completar],
            'medida faltante' => [array_replace($medidas_completas, ['profundidad' => null]), true, $completar],
            'dimensiones en shipping' => [$medidas_completas, false, $revisar],
            'dimensiones como atributos' => [$medidas_completas, true, $revisar],
        ];
    }

    /**
     * Prueba real del 28/10/2026 con un vendedor de prueba sin Mercado Envíos: `items/validate`
     * contestó 400 con DOS advertencias y ningún error, y `POST items` con el mismo payload publicó
     * (201). El sistema cortaba en el validate y no publicaba nada.
     */
    public function test_si_ml_valida_solo_con_advertencias_se_publica_igual_y_queda_el_aviso()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta([
            'POST items/validate' => [400, [
                'message' => 'Validation error',
                'error'   => 'validation_error',
                'status'  => 400,
                'cause'   => [
                    ['code' => 'shipping.lost_me1_by_user', 'message' => 'User has not mode me1', 'type' => 'warning'],
                    ['code' => 'shipping.me2_adoption_mandatory', 'message' => 'ME2 adoption is mandatory for the user', 'type' => 'warning'],
                ],
            ]],
        ]));

        $article = $this->articulo_ml($this->categoria);
        $sync = $this->sync_pendiente($article);

        (new ProductService($this->owner->id))->sync_article($sync);

        $this->assertCount(1, $this->pedidos_ml('POST', 'items'), 'Con solo advertencias ML publica: el sistema tiene que publicar.');

        $sync = $sync->fresh();
        $this->assertSame('exitosa', $sync->status, (string) $sync->error_message);
        $this->assertStringStartsWith('Aviso: ', (string) $sync->error_message);
        $this->assertStringContainsString('sin Mercado Envíos', $sync->error_message);
        $this->assertStringNotContainsString('Mercado Envíos 1', $sync->error_message, 'La advertencia de ME1 repite la de ME2: no se muestra.');
        $this->assertSame('MLA111', $article->fresh()->me_li_id);
    }

    public function test_precio_debajo_del_minimo_da_error_legible_y_no_llama_a_ml()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());

        $article = $this->articulo_ml($this->categoria, ['final_price' => 850]);
        $sync = $this->sync_pendiente($article);

        (new ProductService($this->owner->id))->sync_article($sync);

        $sync = $sync->fresh();
        $this->assertSame('error', $sync->status);
        $this->assertSame('El precio para Mercado Libre ($850) está debajo del mínimo de $1.000 que exige Mercado Libre.', $sync->error_message);
        $this->assertCount(0, $this->pedidos_ml('POST', 'items/validate'));
        $this->assertCount(0, $this->pedidos_ml('POST', 'items'));
    }

    public function test_si_hay_lista_para_ml_se_usa_su_precio()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());

        $lista = PriceType::create(['name' => 'Lista ML de prueba', 'user_id' => $this->owner->id, 'se_usa_en_ml' => 1, 'position' => 99]);
        $article = $this->articulo_ml($this->categoria);
        $article->price_types()->attach($lista->id, ['final_price' => 21000]);

        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $payload = $this->cuerpo($this->pedidos_ml('POST', 'items')[0]);
        $this->assertEquals(21000, $payload['price']);
    }

    public function test_sin_fotos_publicables_da_error_legible()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());

        $article = $this->articulo_ml($this->categoria, [], false);
        $sync = $this->sync_pendiente($article);

        (new ProductService($this->owner->id))->sync_article($sync);

        $this->assertSame('El artículo no tiene fotos que Mercado Libre pueda bajar. Cargale al menos una foto.', $sync->fresh()->error_message);
    }

    public function test_si_ml_pide_esperar_la_sincronizacion_vuelve_a_pendiente_sin_avisar()
    {
        $this->conector_ml();
        $article = $this->articulo_ml($this->categoria, ['me_li_id' => 'MLA222']);
        $this->fake_ml(['GET items/MLA222' => [429, ['message' => 'too many requests']]]);

        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $sync = $sync->fresh();
        $this->assertSame('pendiente', $sync->status);
        $this->assertNotNull($sync->attempted_at);
        $this->assertSame('Mercado Libre pidió esperar; se reintenta solo.', $sync->error_message);

        Notification::assertNothingSent();
    }

    public function test_stock_cero_en_publicacion_nueva_manda_cantidad_cero_sin_pausar()
    {
        $this->conector_ml();
        $article = $this->articulo_ml($this->categoria, ['me_li_id' => 'MLA222', 'stock' => 0]);
        $this->fake_ml($this->rutas_de_alta([
            'GET items/MLA222' => [200, $this->item_publicado($article)],
            'PUT items/MLA222' => [200, ['id' => 'MLA222', 'status' => 'paused']],
        ]));

        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $this->assertSame('exitosa', $sync->fresh()->status, (string) $sync->fresh()->error_message);

        $payload = $this->cuerpo($this->pedidos_ml('PUT', 'items/MLA222')[0]);
        $this->assertSame(0, $payload['available_quantity']);
        $this->assertArrayNotHasKey('status', $payload, 'En una publicación nueva no gratuita ML pausa sola por falta de stock.');
    }

    public function test_stock_cero_en_publicacion_gratuita_pausa_y_al_volver_el_stock_la_reactiva()
    {
        $this->conector_ml();
        $article = $this->articulo_ml($this->categoria, ['me_li_id' => 'MLA222', 'stock' => 0]);
        $this->fake_ml($this->rutas_de_alta([
            'GET items/MLA222' => [200, $this->item_publicado($article, ['listing_type_id' => 'free', 'available_quantity' => 1])],
            'PUT items/MLA222' => [200, ['id' => 'MLA222', 'status' => 'paused']],
        ]));

        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $payload = $this->cuerpo($this->pedidos_ml('PUT', 'items/MLA222')[0]);
        $this->assertSame('paused', $payload['status']);
        $this->assertArrayNotHasKey('available_quantity', $payload);

        $estado = json_decode($article->fresh()->meli_sync_state, true);
        $this->assertTrue($estado['pausado_por_sistema']);

        // Vuelve el stock: la publicación está pausada (por el sistema) y se reactiva.
        $article->stock = 5;
        $article->save();

        $this->rutas_ml['GET items/MLA222'] = [200, $this->item_publicado($article->fresh(), ['listing_type_id' => 'free', 'available_quantity' => 1, 'status' => 'paused'])];
        $this->rutas_ml['PUT items/MLA222'] = [200, ['id' => 'MLA222', 'status' => 'active']];

        $sync2 = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync2);

        $puts = $this->pedidos_ml('PUT', 'items/MLA222');
        $payload2 = $this->cuerpo($puts[count($puts) - 1]);
        $this->assertSame('active', $payload2['status']);
        $this->assertArrayNotHasKey('available_quantity', $payload2, 'La gratuita ya tiene 1 unidad: no hay que mandarla de nuevo.');

        $estado = json_decode($article->fresh()->meli_sync_state, true);
        $this->assertFalse($estado['pausado_por_sistema']);
        $this->assertSame('active', $article->fresh()->meli_status);
    }

    public function test_una_pausa_del_vendedor_no_se_reactiva_sola()
    {
        $this->conector_ml();
        $article = $this->articulo_ml($this->categoria, ['me_li_id' => 'MLA222', 'stock' => 5]);
        $this->fake_ml($this->rutas_de_alta([
            'GET items/MLA222' => [200, $this->item_publicado($article, ['listing_type_id' => 'free', 'available_quantity' => 1, 'status' => 'paused'])],
            'PUT items/MLA222' => [200, ['id' => 'MLA222', 'status' => 'paused']],
        ]));

        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        foreach ($this->pedidos_ml('PUT', 'items/MLA222') as $put) {
            $this->assertArrayNotHasKey('status', $this->cuerpo($put), 'Una pausa que no hizo el sistema no se toca.');
        }
    }

    public function test_un_articulo_borrado_deja_error_sin_avisar_ni_llamar_a_ml()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());

        $article = $this->articulo_ml($this->categoria);
        $sync = $this->sync_pendiente($article);
        $article->delete();

        (new ProductService($this->owner->id))->sync_article($sync);

        $sync = $sync->fresh();
        $this->assertSame('error', $sync->status);
        $this->assertSame('El artículo ya no existe en el sistema.', $sync->error_message);
        $this->assertCount(0, Http::recorded());
        Notification::assertNothingSent();
    }

    public function test_actualizar_sin_cambios_no_manda_put_ni_fotos_ni_descripcion()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());

        $article = $this->articulo_ml($this->categoria, ['meli_descripcion' => 'Descripción para ML.']);
        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);
        $this->assertSame('exitosa', $sync->fresh()->status, (string) $sync->fresh()->error_message);

        $article = $article->fresh();
        $this->rutas_ml['GET items/MLA111'] = [200, $this->item_publicado($article, ['id' => 'MLA111'])];
        $this->rutas_ml['PUT items/MLA111'] = [200, ['id' => 'MLA111']];

        $descripciones_antes = count($this->pedidos_ml('POST', 'items/*/description')) + count($this->pedidos_ml('PUT', 'items/*/description'));

        $sync2 = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync2);

        $this->assertSame('exitosa', $sync2->fresh()->status, (string) $sync2->fresh()->error_message);
        $this->assertCount(1, $this->pedidos_ml('GET', 'items/MLA111'));
        $this->assertCount(0, $this->pedidos_ml('PUT', 'items/MLA111'), 'Sin cambios no hay nada que mandar.');

        $descripciones_despues = count($this->pedidos_ml('POST', 'items/*/description')) + count($this->pedidos_ml('PUT', 'items/*/description'));
        $this->assertSame($descripciones_antes, $descripciones_despues);
    }

    public function test_actualizar_solo_el_precio_manda_solo_el_precio()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());

        $article = $this->articulo_ml($this->categoria);
        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $article = $article->fresh();
        $this->rutas_ml['GET items/MLA111'] = [200, $this->item_publicado($article, ['id' => 'MLA111', 'price' => 12000])];
        $this->rutas_ml['PUT items/MLA111'] = [200, ['id' => 'MLA111', 'status' => 'active']];

        $sync2 = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync2);

        $payload = $this->cuerpo($this->pedidos_ml('PUT', 'items/MLA111')[0]);
        $this->assertSame(['price'], array_keys($payload));
        $this->assertEquals(15000, $payload['price']);
    }

    /**
     * Arreglo 3 (revisión, 27/10/2026): un precio que no valida no puede frenar el stock (riesgo de
     * sobreventa). Precio 900 + stock 0 → se manda la cantidad 0, no el precio, y la sync queda
     * con el error del precio diciendo que el stock sí se actualizó.
     */
    public function test_con_el_precio_invalido_el_stock_viaja_igual_y_la_sync_avisa_el_precio()
    {
        $this->conector_ml();
        $article = $this->articulo_ml($this->categoria, ['me_li_id' => 'MLA222', 'stock' => 0, 'final_price' => 900]);
        $this->fake_ml($this->rutas_de_alta([
            'GET items/MLA222' => [200, $this->item_publicado($article, ['price' => 15000])],
            'PUT items/MLA222' => [200, ['id' => 'MLA222', 'status' => 'paused']],
        ]));

        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $puts = $this->pedidos_ml('PUT', 'items/MLA222');
        $this->assertCount(1, $puts, 'El stock tiene que viajar aunque el precio no valide.');
        $payload = $this->cuerpo($puts[0]);
        $this->assertSame(0, $payload['available_quantity']);
        $this->assertArrayNotHasKey('price', $payload);

        $sync = $sync->fresh();
        $this->assertSame('error', $sync->status);
        $this->assertStringContainsString('está debajo del mínimo de $1.000', $sync->error_message);
        $this->assertStringContainsString('stock', $sync->error_message);
    }

    /**
     * Arreglo 6 de la revisión de merge: con el precio debajo del mínimo, cada cambio de stock
     * dispara una sync que termina con el mismo error. Se notifica UNA vez por ese motivo en ese
     * artículo (la sync igual queda con el aviso); si el motivo cambia, o se arregla y vuelve, se
     * notifica de nuevo.
     */
    public function test_el_mismo_motivo_de_error_no_se_notifica_en_cada_sync()
    {
        $this->conector_ml();
        $article = $this->articulo_ml($this->categoria, ['me_li_id' => 'MLA222', 'stock' => 5, 'final_price' => 900]);
        $this->fake_ml($this->rutas_de_alta([
            'GET items/MLA222' => [200, $this->item_publicado($article, ['price' => 15000, 'available_quantity' => 10])],
            'PUT items/MLA222' => [200, ['id' => 'MLA222', 'status' => 'active']],
        ]));

        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);
        $this->assertSame('error', $sync->fresh()->status);
        Notification::assertSentToTimes($this->owner, GlobalNotification::class, 1);

        // Cambia el stock: misma sync, mismo motivo. Queda con el aviso, sin otra notificación.
        $article->stock = 4;
        $article->save();
        $this->rutas_ml['GET items/MLA222'] = [200, $this->item_publicado($article->fresh(), ['price' => 15000, 'available_quantity' => 5])];

        $sync2 = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync2);
        $this->assertSame('error', $sync2->fresh()->status);
        $this->assertStringContainsString('debajo del mínimo', $sync2->fresh()->error_message);
        Notification::assertSentToTimes($this->owner, GlobalNotification::class, 1);

        // Otro motivo (otro precio): sí se notifica.
        $article->final_price = 800;
        $article->save();
        $this->rutas_ml['GET items/MLA222'] = [200, $this->item_publicado($article->fresh(), ['price' => 15000, 'available_quantity' => 4])];

        $sync3 = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync3);
        Notification::assertSentToTimes($this->owner, GlobalNotification::class, 2);
    }

    /**
     * Arreglo 3: si el PUT combinado da un 400 que no es de límite, se reintenta con SOLO stock y
     * estado antes de rendirse.
     */
    public function test_si_el_put_combinado_falla_se_reintenta_solo_con_el_stock()
    {
        $this->conector_ml();
        $article = $this->articulo_ml($this->categoria, ['me_li_id' => 'MLA222', 'stock' => 3]);
        $this->fake_ml($this->rutas_de_alta([
            'GET items/MLA222' => [200, $this->item_publicado($article, ['price' => 12000, 'available_quantity' => 10])],
            'PUT items/MLA222' => function ($request) {
                $cuerpo = $request->data();

                if (isset($cuerpo['pictures']) || isset($cuerpo['price'])) {
                    return Http::response([
                        'message' => 'Validation error',
                        'error'   => 'validation_error',
                        'status'  => 400,
                        'cause'   => [['code' => 'item.pictures.invalid', 'message' => 'Invalid picture source', 'type' => 'error']],
                    ], 400);
                }

                return Http::response(['id' => 'MLA222', 'status' => 'active'], 200);
            },
        ]));

        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $puts = $this->pedidos_ml('PUT', 'items/MLA222');
        $ultimo = $this->cuerpo($puts[count($puts) - 1]);
        $this->assertSame(['available_quantity' => 3], $ultimo, 'El último intento tiene que ser solo el stock.');

        $sync = $sync->fresh();
        $this->assertSame('error', $sync->status);
        $this->assertStringContainsString('fotos', $sync->error_message);
        $this->assertStringNotContainsString('item.pictures.invalid', $sync->error_message);
        $this->assertStringContainsString('item.pictures.invalid', $sync->error_message_crudo);
        $this->assertStringContainsString('stock', $sync->error_message);

        // Las fotos NO se dan por mandadas: el próximo intento las vuelve a mandar.
        $estado = json_decode((string) $article->fresh()->meli_sync_state, true);
        $this->assertTrue(!is_array($estado) || !isset($estado['fotos']));
    }

    public function test_una_publicacion_cerrada_da_error_legible()
    {
        $this->conector_ml();
        $article = $this->articulo_ml($this->categoria, ['me_li_id' => 'MLA222']);
        $this->fake_ml($this->rutas_de_alta([
            'GET items/MLA222' => [200, $this->item_publicado($article, ['status' => 'closed'])],
        ]));

        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $this->assertStringContainsString('finalizada en Mercado Libre', $sync->fresh()->error_message);
        $this->assertSame('closed', $article->fresh()->meli_status);
        $this->assertCount(0, $this->pedidos_ml('PUT', 'items/MLA222'));
    }

    /**
     * `moderations/last_moderation/{id}-ITM` con la forma real que devolvió ML el 28/10/2026.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function moderacion_real()
    {
        return [[
            'name'     => 'INCONSISTENCY_CHECK',
            'wordings' => [
                ['type' => 'REASON', 'value' => 'El título y/o las fotos no coinciden con el producto.'],
                ['type' => 'REMEDY', 'value' => 'Pausamos la publicación porque infringe nuestras políticasAjusta el título y/o reemplaza las fotos, asegurándote que coincidan con el producto en venta.'],
            ],
        ]];
    }

    /**
     * Prueba real del 28/10/2026: ML frenó una publicación por "el título y/o las fotos no
     * coinciden" con `waiting_for_patch`. Corregir el nombre en el sistema tiene que llegar a ML
     * (antes se cortaba sin mandar nada), sin tocar el estado, y la sync deja el motivo.
     */
    public function test_en_revision_esperando_correccion_se_manda_lo_que_cambio_y_queda_el_motivo()
    {
        $this->conector_ml();
        $article = $this->articulo_ml($this->categoria, ['me_li_id' => 'MLA222', 'name' => 'Taladro atornillador inalambrico']);
        $this->fake_ml($this->rutas_de_alta([
            'GET items/MLA222' => [200, $this->item_publicado($article, [
                'title'      => 'Item De Prueba - Por Favor, No Ofertar',
                'status'     => 'under_review',
                'sub_status' => ['waiting_for_patch'],
            ])],
            'GET moderations/last_moderation/MLA222-ITM' => [200, $this->moderacion_real()],
            'PUT items/MLA222' => [200, ['id' => 'MLA222', 'status' => 'under_review']],
        ]));

        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $puts = $this->pedidos_ml('PUT', 'items/MLA222');
        $this->assertCount(1, $puts, 'Con waiting_for_patch la corrección tiene que llegar a ML.');
        $payload = $this->cuerpo($puts[0]);
        $this->assertSame('Taladro atornillador inalambrico', $payload['title']);
        $this->assertArrayNotHasKey('status', $payload, 'Una publicación en revisión no se activa ni se pausa desde el sistema.');

        $sync = $sync->fresh();
        $this->assertSame('exitosa', $sync->status, (string) $sync->error_message);
        $this->assertStringContainsString('sigue en revisión', $sync->error_message);
        $this->assertStringContainsString('El título y/o las fotos no coinciden con el producto.', $sync->error_message);
        $this->assertStringContainsString('nuestras políticas. Ajusta el título', $sync->error_message, 'Las oraciones pegadas del REMEDY se separan.');
        $this->assertSame('under_review', $article->fresh()->meli_status);
    }

    /**
     * En revisión SIN `waiting_for_patch` ML no acepta cambios: no se manda nada y la sync muestra el
     * motivo de la moderación (con la forma real de la respuesta, que antes no se leía).
     */
    public function test_en_revision_sin_correccion_posible_da_error_con_el_motivo_sin_mandar_nada()
    {
        $this->conector_ml();
        $article = $this->articulo_ml($this->categoria, ['me_li_id' => 'MLA222']);
        $this->fake_ml($this->rutas_de_alta([
            'GET items/MLA222' => [200, $this->item_publicado($article, ['status' => 'under_review', 'sub_status' => []])],
            'GET moderations/last_moderation/MLA222-ITM' => [200, $this->moderacion_real()],
        ]));

        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $this->assertCount(0, $this->pedidos_ml('PUT', 'items/MLA222'));

        $sync = $sync->fresh();
        $this->assertSame('error', $sync->status);
        $this->assertStringContainsString('Mercado Libre está revisando la publicación: El título y/o las fotos no coinciden con el producto.', $sync->error_message);
        $this->assertStringNotContainsString('Entrá a Mercado Libre para ver', $sync->error_message);
    }

    /**
     * Prueba real del 28/10/2026: en User Products ML no deja cambiar el nombre y rechaza el PUT
     * entero (BODY_INVALID_FIELDS), con el precio adentro. Se reintenta sin el nombre, el precio
     * llega, queda el aviso, y en la sync siguiente ese nombre no se vuelve a mandar.
     */
    public function test_en_user_products_ml_no_deja_cambiar_el_nombre_y_el_precio_llega_igual()
    {
        $this->conector_ml();
        $article = $this->articulo_ml($this->categoria, ['me_li_id' => 'MLA222', 'name' => 'Taladro atornillador inalambrico']);
        $item = $this->item_publicado($article, [
            'title'           => 'Item De Prueba',
            'family_name'     => 'Item De Prueba',
            'user_product_id' => 'MLAU1',
            'price'           => 12000,
            'tags'            => ['user_product_listing'],
        ]);
        $this->fake_ml($this->rutas_de_alta([
            'GET items/MLA222' => [200, $item],
            'PUT items/MLA222' => function ($request) {
                if (array_key_exists('family_name', $request->data())) {
                    return Http::response(['cause' => 374, 'message' => 'BODY_INVALID_FIELDS', 'error' => 'The field family name is invalid', 'status' => 400], 400);
                }

                return Http::response(['id' => 'MLA222', 'status' => 'active'], 200);
            },
        ]));

        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $puts = $this->pedidos_ml('PUT', 'items/MLA222');
        $this->assertCount(2, $puts, 'Rechazado el nombre, se reintenta una vez sin él.');
        $this->assertSame('Taladro atornillador inalambrico', $this->cuerpo($puts[0])['family_name']);
        $segundo = $this->cuerpo($puts[1]);
        $this->assertArrayNotHasKey('family_name', $segundo);
        $this->assertEquals(15000, $segundo['price'], 'El precio tiene que llegar aunque ML rechace el nombre.');

        $sync = $sync->fresh();
        $this->assertSame('exitosa', $sync->status, (string) $sync->error_message);
        $this->assertStringContainsString('no aceptó el nombre nuevo', $sync->error_message);

        // Siguiente sync, con el precio ya al día: el nombre rechazado no se vuelve a mandar.
        $this->rutas_ml['GET items/MLA222'] = [200, array_merge($item, ['price' => 15000])];
        $sync2 = $this->sync_pendiente($article->fresh());
        (new ProductService($this->owner->id))->sync_article($sync2);

        $this->assertCount(2, $this->pedidos_ml('PUT', 'items/MLA222'), 'El nombre que ML ya rechazó no se manda en cada sync.');
        $this->assertSame('exitosa', $sync2->fresh()->status, (string) $sync2->fresh()->error_message);
    }

    /**
     * El traductor reemplaza palabras enteras: un código como BODY_INVALID_FIELDS queda igual (antes
     * salía "BODY_inválido_FIELDS").
     */
    public function test_el_traductor_de_mensajes_no_deforma_codigos()
    {
        $this->assertSame('BODY_INVALID_FIELDS', ErrorHandler::translate_meli_message('BODY_INVALID_FIELDS'));
        $this->assertSame('El precio es inválido', ErrorHandler::translate_meli_message('El precio es invalid'));
        $this->assertSame('Mercado Libre no aceptó el nombre de la publicación', ErrorHandler::translate_meli_message('The field family name is invalid'));
    }

    /**
     * Revisión del 28/10/2026, punto 1: en revisión, si lo único corregido es la descripción (va en
     * otra llamada), la corrección tiene que llegar igual.
     */
    public function test_en_revision_si_solo_se_corrige_la_descripcion_se_manda()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());

        $article = $this->articulo_ml($this->categoria, ['meli_descripcion' => 'Llamame al 341 555 5555.']);
        (new ProductService($this->owner->id))->sync_article($this->sync_pendiente($article));

        $article = $article->fresh();
        $article->meli_descripcion = 'Martillo de acero forjado.';
        $article->save();

        $this->rutas_ml['GET items/MLA111'] = [200, $this->item_publicado($article->fresh(), [
            'id' => 'MLA111', 'available_quantity' => 10, 'status' => 'under_review', 'sub_status' => ['waiting_for_patch'],
        ])];
        $this->rutas_ml['GET moderations/last_moderation/MLA111-ITM'] = [200, $this->moderacion_real()];

        $sync = $this->sync_pendiente($article->fresh());
        (new ProductService($this->owner->id))->sync_article($sync);

        $descripciones = $this->pedidos_ml('PUT', 'items/MLA111/description');
        $this->assertCount(1, $descripciones, 'La descripción corregida no llegó a ML.');
        $this->assertSame('Martillo de acero forjado.', $this->cuerpo($descripciones[0])['plain_text']);
        $this->assertCount(0, $this->pedidos_ml('PUT', 'items/MLA111'));

        $sync = $sync->fresh();
        $this->assertSame('exitosa', $sync->status, (string) $sync->error_message);
        $this->assertStringContainsString('Se le mandó la corrección', $sync->error_message);
    }

    /**
     * Revisión del 28/10/2026, punto 3: en revisión, solo precio o stock no corrigen nada. El stock
     * viaja igual (no venderlo de más), pero la sync queda en error con el motivo.
     */
    public function test_en_revision_solo_el_stock_viaja_pero_la_sync_queda_con_el_motivo()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());

        $article = $this->articulo_ml($this->categoria);
        (new ProductService($this->owner->id))->sync_article($this->sync_pendiente($article));

        $article = $article->fresh();
        $article->stock = 7;
        $article->save();

        $this->rutas_ml['GET items/MLA111'] = [200, $this->item_publicado($article->fresh(), [
            'id' => 'MLA111', 'available_quantity' => 10, 'status' => 'under_review', 'sub_status' => ['waiting_for_patch'],
        ])];
        $this->rutas_ml['GET moderations/last_moderation/MLA111-ITM'] = [200, $this->moderacion_real()];
        $this->rutas_ml['PUT items/MLA111'] = [200, ['id' => 'MLA111', 'status' => 'under_review']];

        $sync = $this->sync_pendiente($article->fresh());
        (new ProductService($this->owner->id))->sync_article($sync);

        $puts = $this->pedidos_ml('PUT', 'items/MLA111');
        $this->assertCount(1, $puts);
        $this->assertSame(['available_quantity' => 7], $this->cuerpo($puts[0]));

        $sync = $sync->fresh();
        $this->assertSame('error', $sync->status);
        $this->assertStringContainsString('pausó la publicación hasta que la corrijas: El título y/o las fotos no coinciden', $sync->error_message);
        $this->assertStringContainsString('El stock sí se actualizó', $sync->error_message);
        $this->assertStringNotContainsString('Se le mandó la corrección', $sync->error_message);
    }

    /**
     * Revisión del 28/10/2026, punto 4: en revisión no se manda la pausa por stock, y entonces
     * tampoco se anota `pausado_por_sistema` (si no, después se reactivaría una pausa ajena).
     */
    public function test_en_revision_la_pausa_por_stock_no_se_manda_ni_se_anota()
    {
        $this->conector_ml();
        $article = $this->articulo_ml($this->categoria, ['me_li_id' => 'MLA222', 'stock' => 0, 'name' => 'Taladro atornillador inalambrico']);
        $this->fake_ml($this->rutas_de_alta([
            'GET items/MLA222' => [200, $this->item_publicado($article, [
                'title' => 'Item De Prueba', 'listing_type_id' => 'free', 'available_quantity' => 1,
                'status' => 'under_review', 'sub_status' => ['waiting_for_patch'],
            ])],
            'GET moderations/last_moderation/MLA222-ITM' => [200, $this->moderacion_real()],
            'PUT items/MLA222' => [200, ['id' => 'MLA222', 'status' => 'under_review']],
        ]));

        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $payload = $this->cuerpo($this->pedidos_ml('PUT', 'items/MLA222')[0]);
        $this->assertArrayNotHasKey('status', $payload);
        $this->assertSame('Taladro atornillador inalambrico', $payload['title']);

        $estado = json_decode((string) $article->fresh()->meli_sync_state, true);
        $this->assertTrue(!is_array($estado) || empty($estado['pausado_por_sistema']), 'Se anotó una pausa que no se mandó.');
    }

    /**
     * Revisión de merge del 28/10/2026, punto 1: User Products en revisión y el dueño corrige solo
     * el nombre. ML no deja cambiarlo, así que pedirle "corregí y guardá" lo dejaba en un bucle: el
     * mensaje tiene que decir que el nombre no se puede cambiar y qué hacer, y en la sync siguiente
     * no se vuelve a mandar el nombre.
     */
    public function test_en_user_products_en_revision_si_solo_cambio_el_nombre_dice_que_no_se_puede()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());

        // Publicada (fotos, atributos y descripción quedan anotados); después el dueño cambia solo el nombre.
        $article = $this->articulo_ml($this->categoria);
        (new ProductService($this->owner->id))->sync_article($this->sync_pendiente($article));

        $article = $article->fresh();
        $article->name = 'Taladro atornillador inalambrico';
        $article->save();

        $this->rutas_ml['GET items/MLA111'] = [200, $this->item_publicado($article->fresh(), [
            'id' => 'MLA111', 'title' => 'Item De Prueba', 'family_name' => 'Item De Prueba', 'user_product_id' => 'MLAU1',
            'tags' => ['user_product_listing'], 'status' => 'under_review', 'sub_status' => ['waiting_for_patch'],
        ])];
        $this->rutas_ml['GET moderations/last_moderation/MLA111-ITM'] = [200, $this->moderacion_real()];
        $this->rutas_ml['PUT items/MLA111'] = function ($request) {
            if (array_key_exists('family_name', $request->data())) {
                return Http::response(['cause' => 374, 'message' => 'BODY_INVALID_FIELDS', 'error' => 'The field family name is invalid', 'status' => 400], 400);
            }

            return Http::response(['id' => 'MLA111', 'status' => 'under_review'], 200);
        };

        $sync = $this->sync_pendiente($article->fresh());
        (new ProductService($this->owner->id))->sync_article($sync);

        $puts = $this->pedidos_ml('PUT', 'items/MLA111');
        $this->assertCount(1, $puts, 'Rechazado el nombre no queda nada más para mandar.');
        $this->assertSame(['family_name' => 'Taladro atornillador inalambrico'], $this->cuerpo($puts[0]));

        $sync = $sync->fresh();
        $this->assertSame('error', $sync->status);
        $this->assertStringContainsString('El título y/o las fotos no coinciden con el producto.', $sync->error_message);
        $this->assertStringContainsString('no deja cambiar el nombre de esta publicación (sigue publicada como «Item De Prueba»)', $sync->error_message);
        $this->assertStringNotContainsString('Corregí el artículo y guardalo', $sync->error_message, 'Corregir el nombre no llega a ML: no se le puede pedir eso.');

        $sync2 = $this->sync_pendiente($article->fresh());
        (new ProductService($this->owner->id))->sync_article($sync2);

        $this->assertCount(1, $this->pedidos_ml('PUT', 'items/MLA111'), 'El nombre rechazado no se vuelve a mandar.');
        $this->assertSame('error', $sync2->fresh()->status);
        $this->assertStringContainsString('sigue publicada como «Item De Prueba»', $sync2->fresh()->error_message);
    }

    /**
     * Revisión de merge del 28/10/2026, punto 2: ML deja la publicación en `waiting_for_patch` hasta
     * que la vuelve a revisar (prueba real: horas después seguía igual). Con la corrección ya
     * mandada, un cambio de stock posterior no puede volver a pedirla; un motivo nuevo, sí.
     */
    public function test_en_revision_con_la_correccion_ya_mandada_el_stock_no_vuelve_a_pedirla()
    {
        $this->conector_ml();
        $article = $this->articulo_ml($this->categoria, ['me_li_id' => 'MLA222', 'name' => 'Taladro atornillador inalambrico']);
        $this->fake_ml($this->rutas_de_alta([
            'GET items/MLA222' => [200, $this->item_publicado($article, [
                'title' => 'Item De Prueba', 'status' => 'under_review', 'sub_status' => ['waiting_for_patch'],
            ])],
            'GET moderations/last_moderation/MLA222-ITM' => [200, $this->moderacion_real()],
            'PUT items/MLA222' => [200, ['id' => 'MLA222', 'status' => 'under_review']],
        ]));

        (new ProductService($this->owner->id))->sync_article($this->sync_pendiente($article));
        $this->assertCount(1, $this->pedidos_ml('PUT', 'items/MLA222'), 'La corrección del nombre tenía que mandarse.');

        // ML ya tiene el nombre corregido pero sigue esperando revisar; entra una venta (stock 9).
        $article = $article->fresh();
        $article->stock = 9;
        $article->save();
        $this->rutas_ml['GET items/MLA222'] = [200, $this->item_publicado($article->fresh(), [
            'status' => 'under_review', 'sub_status' => ['waiting_for_patch'],
        ])];

        $sync = $this->sync_pendiente($article->fresh());
        (new ProductService($this->owner->id))->sync_article($sync);

        $puts = $this->pedidos_ml('PUT', 'items/MLA222');
        $this->assertSame(['available_quantity' => 9], $this->cuerpo($puts[count($puts) - 1]));

        $sync = $sync->fresh();
        $this->assertSame('exitosa', $sync->status, (string) $sync->error_message);
        $this->assertStringContainsString('Se le mandó la corrección', $sync->error_message);
        $this->assertStringNotContainsString('Corregí el artículo', $sync->error_message);

        // ML revisó la corrección y la vuelve a frenar con el MISMO texto: es otra moderación (otro
        // id), así que hay que corregir de nuevo.
        $otra_moderacion = $this->moderacion_real();
        $otra_moderacion[0]['id'] = '11235434999';
        $this->rutas_ml['GET moderations/last_moderation/MLA222-ITM'] = [200, $otra_moderacion];

        $sync3 = $this->sync_pendiente($article->fresh());
        (new ProductService($this->owner->id))->sync_article($sync3);

        $sync3 = $sync3->fresh();
        $this->assertSame('error', $sync3->status);
        $this->assertStringContainsString('hasta que la corrijas: El título y/o las fotos no coinciden', $sync3->error_message);
        $this->assertStringContainsString('Corregí el artículo', $sync3->error_message);
    }

    /**
     * Revisión de merge del 28/10/2026, punto 3: una publicación que el sistema pausó por falta de
     * stock y que ML frenó para revisar no pierde la marca de pausa del sistema cuando vuelve el
     * stock (si no, al aprobarla quedaría pausada para siempre).
     */
    public function test_en_revision_la_marca_de_pausa_del_sistema_no_se_pierde_al_volver_el_stock()
    {
        $this->conector_ml();
        $article = $this->articulo_ml($this->categoria, [
            'me_li_id' => 'MLA222', 'stock' => 5, 'meli_sync_state' => json_encode(['pausado_por_sistema' => true]),
        ]);
        $this->fake_ml($this->rutas_de_alta([
            'GET items/MLA222' => [200, $this->item_publicado($article, [
                'available_quantity' => 0, 'status' => 'under_review', 'sub_status' => ['waiting_for_patch'],
            ])],
            'GET moderations/last_moderation/MLA222-ITM' => [200, $this->moderacion_real()],
            'PUT items/MLA222' => [200, ['id' => 'MLA222', 'status' => 'under_review']],
        ]));

        (new ProductService($this->owner->id))->sync_article($this->sync_pendiente($article));

        $payload = $this->cuerpo($this->pedidos_ml('PUT', 'items/MLA222')[0]);
        $this->assertSame(5, $payload['available_quantity'], 'El stock viaja aunque esté en revisión.');
        $this->assertArrayNotHasKey('status', $payload, 'En revisión no se reactiva desde el sistema.');

        $estado = json_decode((string) $article->fresh()->meli_sync_state, true);
        $this->assertTrue(!empty($estado['pausado_por_sistema']), 'Se perdió la marca de la pausa que hizo el sistema.');
    }

    /**
     * Revisión de merge del 28/10/2026, punto 4: en revisión, sin nada que mandar, el error del precio
     * no se pierde detrás del mensaje de la corrección.
     */
    public function test_en_revision_sin_nada_que_mandar_el_error_del_precio_tambien_se_muestra()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());

        // Publicada; después el precio baja del mínimo y ML la frena para revisar.
        $article = $this->articulo_ml($this->categoria);
        (new ProductService($this->owner->id))->sync_article($this->sync_pendiente($article));

        $article = $article->fresh();
        $article->final_price = 500;
        $article->save();

        $this->rutas_ml['GET items/MLA111'] = [200, $this->item_publicado($article->fresh(), [
            'id' => 'MLA111', 'available_quantity' => 10, 'status' => 'under_review', 'sub_status' => ['waiting_for_patch'],
        ])];
        $this->rutas_ml['GET moderations/last_moderation/MLA111-ITM'] = [200, $this->moderacion_real()];

        $sync = $this->sync_pendiente($article->fresh());
        (new ProductService($this->owner->id))->sync_article($sync);

        $this->assertCount(0, $this->pedidos_ml('PUT', 'items/MLA111'));

        $sync = $sync->fresh();
        $this->assertSame('error', $sync->status);
        $this->assertStringContainsString('hasta que la corrijas', $sync->error_message);
        $this->assertStringContainsString('1.000', $sync->error_message, 'El error del precio debajo del mínimo se perdía.');
    }

    /**
     * Revisión de merge del 28/10/2026, punto 5: la advertencia de Mercado Envíos 1 sola (sin la de
     * ME2) publica igual pero con su aviso, no en silencio.
     */
    public function test_la_advertencia_de_mercado_envios_1_sola_publica_con_aviso()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta([
            'POST items/validate' => [400, [
                'message' => 'Validation error', 'error' => 'validation_error', 'status' => 400,
                'cause'   => [['code' => 'shipping.lost_me1_by_user', 'message' => 'User has not mode me1', 'type' => 'warning']],
            ]],
        ]));

        $sync = $this->sync_pendiente($this->articulo_ml($this->categoria));
        (new ProductService($this->owner->id))->sync_article($sync);

        $sync = $sync->fresh();
        $this->assertSame('exitosa', $sync->status, (string) $sync->error_message);
        $this->assertStringContainsString('ya no puede usar Mercado Envíos 1', $sync->error_message);
    }

    /**
     * Caso Servian (artículo 887263): el validate devolvió 400 con DOS advertencias, la de ME1 y
     * "envío gratis obligatorio". Es informativa (ML agrega sola el envío gratis), así que se
     * publica igual; el aviso explica el envío gratis y NO repite el de Mercado Envíos 1.
     */
    public function test_el_envio_gratis_obligatorio_como_advertencia_publica_con_aviso()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta([
            'POST items/validate' => [400, [
                'message' => 'Validation error', 'error' => 'validation_error', 'status' => 400,
                'cause'   => [
                    ['code' => 'shipping.lost_me1_by_user', 'message' => 'User has not mode me1', 'type' => 'warning'],
                    ['code' => 'item.shipping.mandatory_free_shipping', 'message' => 'Mandatory free shipping added', 'type' => 'warning'],
                ],
            ]],
        ]));

        $article = $this->articulo_ml($this->categoria);
        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $this->assertCount(1, $this->pedidos_ml('POST', 'items'), 'Con solo advertencias ML publica: el sistema tiene que publicar.');

        $sync = $sync->fresh();
        $this->assertSame('exitosa', $sync->status, (string) $sync->error_message);
        $this->assertStringStartsWith('Aviso: ', (string) $sync->error_message);
        $this->assertStringContainsString('envío gratis obligatorio', $sync->error_message);
        $this->assertStringNotContainsString('Mercado Envíos 1', $sync->error_message, 'La advertencia de ME1 no se repite con la del envío gratis.');
        $this->assertSame('MLA111', $article->fresh()->me_li_id);
    }

    /**
     * Misma causa pero como error (`type: error`): sigue frenando, no se publica y el motivo es legible.
     */
    public function test_el_envio_gratis_obligatorio_como_error_sigue_frenando()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta([
            'POST items/validate' => [400, [
                'message' => 'Validation error', 'error' => 'validation_error', 'status' => 400,
                'cause'   => [
                    ['code' => 'shipping.lost_me1_by_user', 'message' => 'User has not mode me1', 'type' => 'warning'],
                    ['code' => 'item.shipping.mandatory_free_shipping', 'message' => 'Mandatory free shipping added', 'type' => 'error'],
                ],
            ]],
        ]));

        $article = $this->articulo_ml($this->categoria);
        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $this->assertCount(0, $this->pedidos_ml('POST', 'items'), 'Con un error en el validate no se puede publicar.');

        $sync = $sync->fresh();
        $this->assertSame('error', $sync->status);
        $this->assertStringContainsString('no se publicó nada', $sync->error_message);
        $this->assertStringContainsString('envío gratis obligatorio', $sync->error_message);
        $this->assertNull($article->fresh()->me_li_id);
    }

    /**
     * La traducción de "Mandatory free shipping added" decía que la cuenta no tiene Mercado Envíos
     * activado, y no es eso: ML agregó el envío gratis obligatorio y el costo lo paga el vendedor.
     */
    public function test_la_traduccion_del_envio_gratis_obligatorio_no_culpa_a_la_cuenta()
    {
        $texto = ErrorHandler::translate_meli_message('Mandatory free shipping added');

        $this->assertStringNotContainsString('no tiene Mercado Envíos activado', $texto);
        $this->assertStringContainsString('envío gratis obligatorio', $texto);
    }

    /**
     * Revisión del 28/10/2026, punto 2: si ML rechaza el PUT por otra cosa (una foto) y se cae al
     * "solo stock", el nombre NO se anota como rechazado: tiene que volver a mandarse.
     */
    public function test_un_rechazo_ajeno_al_nombre_no_lo_anota_como_rechazado()
    {
        $this->conector_ml();
        $article = $this->articulo_ml($this->categoria, ['me_li_id' => 'MLA222', 'name' => 'Taladro atornillador inalambrico']);
        $this->fake_ml($this->rutas_de_alta([
            'GET items/MLA222' => [200, $this->item_publicado($article, [
                'title' => 'Item De Prueba', 'family_name' => 'Item De Prueba', 'user_product_id' => 'MLAU1',
                'available_quantity' => 5, 'tags' => ['user_product_listing'],
            ])],
            'PUT items/MLA222' => function ($request) {
                if (array_key_exists('pictures', $request->data())) {
                    return Http::response(['message' => 'Validation error', 'error' => 'validation_error', 'status' => 400, 'cause' => [
                        ['code' => 'item.pictures.invalid', 'message' => 'Picture is not valid', 'type' => 'error'],
                    ]], 400);
                }

                return Http::response(['id' => 'MLA222', 'status' => 'active'], 200);
            },
        ]));

        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $puts = $this->pedidos_ml('PUT', 'items/MLA222');
        $this->assertSame(['available_quantity' => 10], $this->cuerpo($puts[count($puts) - 1]), 'Tenía que caer al "solo stock".');

        $estado = json_decode((string) $article->fresh()->meli_sync_state, true);
        $this->assertTrue(!is_array($estado) || !isset($estado['nombre_rechazado']), 'Se anotó el nombre como rechazado por un error de la foto.');
        $this->assertSame('error', $sync->fresh()->status);
    }

    /**
     * Revisión del 28/10/2026, punto 6: una advertencia que no está comprobada como inofensiva
     * sigue frenando el alta.
     */
    public function test_una_advertencia_desconocida_del_validate_sigue_frenando()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta([
            'POST items/validate' => [400, [
                'message' => 'Validation error', 'error' => 'validation_error', 'status' => 400,
                'cause'   => [['code' => 'item.title.length', 'message' => 'Title is too long', 'type' => 'warning']],
            ]],
        ]));

        $article = $this->articulo_ml($this->categoria);
        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $this->assertCount(0, $this->pedidos_ml('POST', 'items'));
        $this->assertSame('error', $sync->fresh()->status);
    }

    /**
     * Revisión del 28/10/2026, punto 5: separar las oraciones pegadas del REMEDY sin partir nombres
     * con mayúsculas en el medio.
     */
    public function test_el_texto_de_moderacion_separa_oraciones_sin_partir_nombres()
    {
        $this->conector_ml();
        $metodo = new \ReflectionMethod(ProductService::class, 'texto_de_moderacion');
        $metodo->setAccessible(true);
        $servicio = new ProductService($this->owner->id);

        $this->assertSame(
            'Infringe nuestras políticas. Ajusta el título.',
            $metodo->invoke($servicio, 'Infringe nuestras políticasAjusta el título.')
        );
        $this->assertSame(
            'No pongas tu WhatsApp ni tu MercadoLibre en el iPhone 13.',
            $metodo->invoke($servicio, 'No pongas tu WhatsApp ni tu MercadoLibre en el iPhone 13.')
        );
    }

    /**
     * Arreglo 9: una publicación cerrada no se reintenta en cada cambio de stock o precio.
     */
    public function test_una_publicacion_cerrada_no_se_encola_en_cada_cambio()
    {
        $article = $this->articulo_ml($this->categoria, ['me_li_id' => 'MLA222', 'meli_status' => 'closed']);

        ProductService::add_article_to_sync($article);

        $this->assertFalse(SyncToMeliArticle::where('article_id', $article->id)->exists());
    }

    /**
     * Arreglo 9: un timeout en el POST del alta se trata como el 5xx (pudo haber creado el ítem):
     * no se reintenta solo y queda el aviso de revisar en ML.
     */
    public function test_un_timeout_en_el_alta_no_se_reintenta_y_pide_revisar_en_ml()
    {
        $this->conector_ml();

        // Un pedido que tira en el fake no queda en Http::recorded(): se cuentan los intentos acá.
        $intentos = 0;
        $this->fake_ml($this->rutas_de_alta([
            'POST items' => function ($request) use (&$intentos) {
                $intentos++;

                throw new \GuzzleHttp\Exception\ConnectException('cURL error 28: Operation timed out', $request->toPsrRequest());
            },
        ]));

        $article = $this->articulo_ml($this->categoria);
        $sync = $this->sync_pendiente($article);

        (new ProductService($this->owner->id))->sync_article($sync);

        $this->assertSame(1, $intentos, 'Un timeout en el alta no se reintenta solo.');

        $sync = $sync->fresh();
        $this->assertSame('error', $sync->status);
        $this->assertStringContainsString('fijate en tu cuenta de Mercado Libre si la publicación quedó creada', $sync->error_message);
    }

    /**
     * Arreglo 9: el comando toma cada fila con un update atómico; si otro proceso ya la tomó, la
     * saltea.
     */
    public function test_una_fila_se_toma_una_sola_vez()
    {
        $article = $this->articulo_ml($this->categoria);
        $sync = $this->sync_pendiente($article);

        $this->assertTrue(ProductService::tomar_para_procesar($sync));
        $this->assertSame('en_progreso', $sync->fresh()->status);

        $otra_copia = SyncToMeliArticle::find($sync->id);
        $otra_copia->status = 'pendiente';
        $this->assertFalse(ProductService::tomar_para_procesar($otra_copia), 'Otro proceso ya la tomó: no se procesa dos veces.');
    }

    public function test_add_article_to_sync_usa_la_extension_y_no_encola_la_papelera()
    {
        // Punto de partida propio: sin la extensión (la base del slot puede tenerla prendida).
        $this->extension_usa_mercado_libre(false);
        $article = $this->articulo_ml($this->categoria);

        ProductService::add_article_to_sync($article);
        $this->assertFalse(SyncToMeliArticle::where('article_id', $article->id)->exists(), 'Sin la extensión no se encola.');

        $this->extension_usa_mercado_libre(true);

        ProductService::add_article_to_sync($article);
        $this->assertSame(1, SyncToMeliArticle::where('article_id', $article->id)->where('status', 'pendiente')->count());

        // Dos veces no duplica.
        ProductService::add_article_to_sync($article);
        $this->assertSame(1, SyncToMeliArticle::where('article_id', $article->id)->count());

        $otro = $this->articulo_ml($this->categoria);
        $otro->delete();
        ProductService::add_article_to_sync(Article::withTrashed()->find($otro->id));
        $this->assertFalse(SyncToMeliArticle::where('article_id', $otro->id)->exists(), 'Un artículo de la papelera no se encola.');
    }

    /**
     * Arreglo 10 (revisión, 27/10/2026): encolar, el Kernel y el listado de pedidos usan el MISMO
     * criterio, la extensión. Con `USA_MERCADO_LIBRE=true` en el .env pero sin la extensión, el
     * Kernel no corre la cola: encolar dejaba filas que nadie procesaba.
     */
    public function test_el_env_usa_mercado_libre_sin_la_extension_no_encola()
    {
        $this->forzar_env_usa_mercado_libre('true');
        $this->extension_usa_mercado_libre(false);

        $article = $this->articulo_ml($this->categoria);
        ProductService::add_article_to_sync($article);

        $this->assertFalse(SyncToMeliArticle::where('article_id', $article->id)->exists());
    }

    /**
     * Arreglo 2: un artículo publicado que se desmarca de "Disponible en Mercado Libre" se encola
     * igual (para pausarlo); uno que nunca se publicó, no.
     */
    public function test_desmarcado_se_encola_solo_si_tiene_publicacion()
    {
        $sin_publicar = $this->articulo_ml($this->categoria, ['mercado_libre' => 0]);
        ProductService::add_article_to_sync($sin_publicar);
        $this->assertFalse(SyncToMeliArticle::where('article_id', $sin_publicar->id)->exists());

        $publicado = $this->articulo_ml($this->categoria, ['mercado_libre' => 0, 'me_li_id' => 'MLA222', 'meli_status' => 'active']);
        ProductService::add_article_to_sync($publicado);
        $this->assertSame(1, SyncToMeliArticle::where('article_id', $publicado->id)->where('status', 'pendiente')->count());

        // Ya pausado por el sistema: no hay nada más que hacer, no se encola de nuevo.
        $pausado = $this->articulo_ml($this->categoria, [
            'mercado_libre'   => 0,
            'me_li_id'        => 'MLA333',
            'meli_status'     => 'paused',
            'meli_sync_state' => json_encode(['pausado_por_sistema' => true]),
        ]);
        ProductService::add_article_to_sync($pausado);
        $this->assertFalse(SyncToMeliArticle::where('article_id', $pausado->id)->exists());
    }

    public function test_un_articulo_desmarcado_y_publicado_se_pausa_y_al_marcarlo_se_reactiva()
    {
        $this->conector_ml();
        $article = $this->articulo_ml($this->categoria, ['me_li_id' => 'MLA222', 'mercado_libre' => 0, 'stock' => 5]);
        $this->fake_ml($this->rutas_de_alta([
            'GET items/MLA222' => [200, $this->item_publicado($article, ['available_quantity' => 5])],
            'PUT items/MLA222' => [200, ['id' => 'MLA222', 'status' => 'paused']],
        ]));

        $sync = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync);

        $sync = $sync->fresh();
        $this->assertSame('exitosa', $sync->status, (string) $sync->error_message);
        $this->assertStringContainsString('la publicación se pausó', $sync->error_message);

        $puts = $this->pedidos_ml('PUT', 'items/MLA222');
        $this->assertCount(1, $puts);
        $this->assertSame(['status' => 'paused'], $this->cuerpo($puts[0]), 'Desmarcado solo se pausa: ni precio ni stock.');

        $article = $article->fresh();
        $this->assertSame('paused', $article->meli_status);
        $this->assertTrue(json_decode($article->meli_sync_state, true)['pausado_por_sistema']);

        // Se vuelve a marcar: la sincronización normal reactiva la que pausó el sistema.
        $article->mercado_libre = 1;
        $article->save();

        $this->rutas_ml['GET items/MLA222'] = [200, $this->item_publicado($article->fresh(), ['status' => 'paused', 'available_quantity' => 5])];
        $this->rutas_ml['PUT items/MLA222'] = [200, ['id' => 'MLA222', 'status' => 'active']];

        $sync2 = $this->sync_pendiente($article);
        (new ProductService($this->owner->id))->sync_article($sync2);

        $puts = $this->pedidos_ml('PUT', 'items/MLA222');
        $this->assertSame('active', $this->cuerpo($puts[count($puts) - 1])['status']);
        $this->assertSame('active', $article->fresh()->meli_status);
    }

    public function test_sincronizar_un_articulo_desmarcado_sin_publicacion_da_error_legible_sin_llamar_a_ml()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());

        $article = $this->articulo_ml($this->categoria, ['mercado_libre' => 0]);
        $sync = $this->sync_pendiente($article);

        (new ProductService($this->owner->id))->sync_article($sync);

        $sync = $sync->fresh();
        $this->assertSame('error', $sync->status);
        $this->assertStringContainsString('no está marcado como «Disponible en Mercado Libre»', $sync->error_message);
        $this->assertCount(0, Http::recorded());
    }

    public function test_el_comando_toma_pendientes_respeta_la_espera_y_libera_los_colgados()
    {
        $this->conector_ml();
        $this->fake_ml($this->rutas_de_alta());

        $listo = $this->articulo_ml($this->categoria);
        $esperando = $this->articulo_ml($this->categoria);
        $colgado = $this->articulo_ml($this->categoria);

        $sync_listo = $this->sync_pendiente($listo);

        $sync_esperando = $this->sync_pendiente($esperando);
        $sync_esperando->attempted_at = Carbon::now()->subSeconds(30);
        $sync_esperando->save();

        $sync_colgado = SyncToMeliArticle::create([
            'article_id'   => $colgado->id,
            'user_id'      => $this->owner->id,
            'status'       => 'en_progreso',
            'attempted_at' => Carbon::now()->subMinutes(40),
        ]);

        Artisan::call('sync_to_meli_articles');

        $this->assertSame('exitosa', $sync_listo->fresh()->status, (string) $sync_listo->fresh()->error_message);
        $this->assertSame('pendiente', $sync_esperando->fresh()->status, 'Uno con intento de hace menos de 2 minutos espera.');
        $this->assertSame('exitosa', $sync_colgado->fresh()->status, 'El en_progreso colgado volvió a la cola y se procesó.');
    }

    public function test_el_comando_sin_conexion_no_hace_nada_ni_avisa()
    {
        $this->fake_ml([]);

        $article = $this->articulo_ml($this->categoria);
        $sync = $this->sync_pendiente($article);

        Artisan::call('sync_to_meli_articles');

        $this->assertSame('pendiente', $sync->fresh()->status);
        Notification::assertNothingSent();
        $this->assertCount(0, Http::recorded());
    }
}
