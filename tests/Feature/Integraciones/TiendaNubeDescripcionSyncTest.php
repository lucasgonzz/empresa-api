<?php

namespace Tests\Feature\Integraciones;

use App\Http\Controllers\Helpers\ArticleChannelDescriptionHelper;
use App\Http\Controllers\Helpers\DescriptionHtmlHelper;
use App\Jobs\ProcessSyncArticleDescriptionTiendaNube;
use App\Models\Article;
use App\Models\Description;
use App\Models\SyncToTNArticle;
use App\Notifications\GlobalNotification;
use App\Services\TiendaNube\TiendaNubeProductDescriptionService;
use App\Services\TiendaNube\TiendaNubeProductService;
use App\Services\TiendaNube\TiendaNubeSyncArticleService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\EmpresaTestCase;

/**
 * Misión soporte-t235-m74 (ticket #235, cliente 3DTisk): la descripción con formato de Categoría
 * tiene que llegar a Tiendanube como HTML saneado (títulos, negritas, listas) y no como la copia
 * plana buscable (`articles.descripcion`).
 *
 * Contrato que fijan estos tests (PLAN.md §2 y §6):
 * - Precedencia: source 'manual' -> sanitize(general_description) o nada (no se resucitan filas ni
 *   el plano); otro source -> sanitize(general_description), si no todas las filas con título
 *   (`rows_to_html`), si no el texto plano escapado en párrafos, si no nada.
 * - Vacío = ningún PUT con `description` (nunca se pisa la remota con vacío).
 * - El PUT de descripción lleva como única clave `description` (sin precio, stock ni otros canales).
 * - Se reintenta sólo lo transitorio (conexión, 5xx, 429): 3 intentos. Un 4xx se corta en el primero.
 * - Un rechazo deja un motivo preciso en español en el historial (`sync_to_t_n_articles`), una
 *   notificación, un log de error con extracto corto y NUNCA el contenido íntegro en los logs.
 * - El job de descripción no lanza ante un rechazo (nunca "Server Error"): deja el pendiente.
 *
 * Se escriben ANTES del código (commit "test:"): fallan por la aserción sobre el payload, la
 * cantidad de PUT, el mensaje o el 500 del endpoint. Los casos de compatibilidad (vacío, reintento
 * transitorio que ya anda) pueden estar en verde desde el primer día.
 *
 * Todo pasa por HTTP simulado (`Http::fake`): jamás se llama a Tiendanube de verdad.
 *
 * PHP 7.4: sin match, ?->, str_contains, argumentos nombrados ni union types.
 *
 * @group tienda-nube-descripcion
 */
class TiendaNubeDescripcionSyncTest extends EmpresaTestCase
{
    /** HTML del artículo 929 del cliente: formato real + un script y un onclick que el saneado debe sacar. */
    const HTML_929 = '<h2>Características</h2><p>Impresora <strong>3D</strong> de precisión.</p><ul><li>Volumen 220 mm</li><li>Cama caliente</li></ul><ol><li>Paso uno</li></ol><p onclick="x()">Fin</p><script>alert(1)</script>';

    /** Marcador al final de un cuerpo de error enorme: no tiene que aparecer en ningún log. */
    const MARCADOR_INTEGRO = 'MARCADOR-INTEGRO-929';

    /** Cierre fijo del mensaje de rechazo recuperable (PLAN.md §2.5). */
    const CIERRE_RECHAZO = 'Revisá el texto y volvé a guardar el artículo para reintentar.';

    /** @var int Id de producto de Tiendanube que simula devolver el alta. */
    const TN_PRODUCT_ID = 7654321;

    /** @var array<int, array<string, mixed>> Todos los pedidos que hizo el código (method, url, data). */
    protected $pedidos = [];

    /**
     * Respuestas encoladas SÓLO para el PUT que lleva la clave `description`. Cada elemento es un
     * status (int), 'conexion' (lanza ConnectionException) o [status, cuerpo]. Con la cola vacía
     * responde 200.
     *
     * @var array<int, mixed>
     */
    protected $respuestas_descripcion = [];

    /** @var array<int, array<string, mixed>> Registros de log (level, message, context) del test. */
    protected $logs = [];

    protected function setUp(): void
    {
        parent::setUp();

        putenv('TN_USER_ID=123456');
        $_ENV['TN_USER_ID'] = '123456';
        putenv('CARGAR_IMAGENES_DE_ARTICULOS_A_TIENDA_NUBE=false');
        $_ENV['CARGAR_IMAGENES_DE_ARTICULOS_A_TIENDA_NUBE'] = 'false';
        putenv('USA_TIENDA_NUBE=true');
        $_ENV['USA_TIENDA_NUBE'] = 'true';

        // Captura de todo lo que se loguea (sin Event::fake, que dejaría muertos los listeners reales).
        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            $this->logs[] = [
                'level'   => $event->level,
                'message' => (string) $event->message,
                'context' => $event->context,
            ];
        });

        Http::fake(function ($request) {
            $data = $request->data();
            $this->pedidos[] = ['method' => $request->method(), 'url' => $request->url(), 'data' => $data];

            // PUT de descripción: toma su respuesta de la cola configurable.
            if ($request->method() === 'PUT' && is_array($data) && array_key_exists('description', $data)) {
                if (count($this->respuestas_descripcion) === 0) {
                    return Http::response(['id' => self::TN_PRODUCT_ID], 200);
                }
                $siguiente = array_shift($this->respuestas_descripcion);
                if ($siguiente === 'conexion') {
                    throw new ConnectionException('Conexión simulada caída');
                }
                if (is_array($siguiente)) {
                    return Http::response($siguiente[1], $siguiente[0]);
                }
                return Http::response(['id' => self::TN_PRODUCT_ID], $siguiente);
            }

            // Alta del producto.
            if ($request->method() === 'POST') {
                return Http::response([
                    'id'       => self::TN_PRODUCT_ID,
                    'variants' => [['id' => 8765432]],
                    'handle'   => ['es' => 'impresora'],
                ], 201);
            }

            // Lecturas (imágenes remotas, etc.): lista vacía.
            if ($request->method() === 'GET') {
                return Http::response([], 200);
            }

            // Resto de los PUT (producto, variante).
            return Http::response(['id' => self::TN_PRODUCT_ID, 'handle' => ['es' => 'impresora']], 200);
        });
    }

    protected function tearDown(): void
    {
        putenv('TN_USER_ID');
        putenv('CARGAR_IMAGENES_DE_ARTICULOS_A_TIENDA_NUBE');
        putenv('USA_TIENDA_NUBE');
        unset($_ENV['TN_USER_ID'], $_ENV['CARGAR_IMAGENES_DE_ARTICULOS_A_TIENDA_NUBE'], $_ENV['USA_TIENDA_NUBE']);
        parent::tearDown();
    }

    // ------------------------------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------------------------------

    /**
     * Crea un artículo vinculado a Tiendanube (o sin vincular) y le escribe los campos de descripción
     * con Query Builder, sin pasar por el saneado del formulario (como el cliente real).
     *
     * @param array<string, mixed> $campos Columnas a pisar directo en `articles`.
     * @param bool $vinculado Si tiene `tiendanube_product_id`.
     * @return Article
     */
    protected function crear_articulo(array $campos = [], $vinculado = true)
    {
        $article = Article::withoutEvents(function () use ($vinculado) {
            return Article::create([
                'name'                   => 'Impresora 3D Pro 929',
                'user_id'                => auth()->id(),
                'stock'                  => 9,
                'final_price'            => 1250,
                'price'                  => 1250,
                'disponible_tienda_nube' => true,
                'tiendanube_product_id'  => $vinculado ? self::TN_PRODUCT_ID : null,
                'tiendanube_variant_id'  => $vinculado ? 8765432 : null,
                'needs_sync_with_tn'     => true,
            ]);
        });

        if (count($campos) > 0) {
            DB::table('articles')->where('id', $article->id)->update($campos);
        }

        return Article::find($article->id);
    }

    /**
     * Artículo con la descripción manual del caso original (HTML_929 + copia plana).
     *
     * @param array<string, mixed> $campos
     * @param bool $vinculado
     * @return Article
     */
    protected function articulo_manual_929(array $campos = [], $vinculado = true)
    {
        return $this->crear_articulo(array_merge([
            'general_description'        => self::HTML_929,
            'general_description_source' => 'manual',
            'descripcion'                => 'Características Impresora 3D de precisión. Volumen 220 mm Cama caliente Paso uno Fin',
        ], $campos), $vinculado);
    }

    /**
     * Agrega una fila legada de la tabla `descriptions` sin pasar por observers.
     *
     * @param Article $article
     * @param string|null $title
     * @param string|null $content
     * @return void
     */
    protected function agregar_fila(Article $article, $title, $content)
    {
        DB::table('descriptions')->insert([
            'article_id'  => $article->id,
            'title'       => $title,
            'content'     => $content,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
    }

    /**
     * Servicio de descripción del dueño del artículo.
     *
     * @param Article $article
     * @return TiendaNubeProductDescriptionService
     */
    protected function servicio_descripcion(Article $article)
    {
        return new TiendaNubeProductDescriptionService($article->user_id);
    }

    /**
     * Pedidos PUT que llevan la clave `description` (los de descripción).
     *
     * @return array<int, array<string, mixed>>
     */
    protected function puts_de_descripcion()
    {
        return array_values(array_filter($this->pedidos, function ($pedido) {
            return $pedido['method'] === 'PUT'
                && is_array($pedido['data'])
                && array_key_exists('description', $pedido['data']);
        }));
    }

    /**
     * HTML (`description.es`) del único PUT de descripción; falla si no hay exactamente uno.
     *
     * @return string
     */
    protected function html_enviado()
    {
        $puts = $this->puts_de_descripcion();
        $this->assertCount(1, $puts, 'Tiene que haber exactamente 1 PUT con la clave description.');

        return $puts[0]['data']['description']['es'];
    }

    /**
     * Aplana un contexto de log a texto, incluyendo mensaje y cadena de `previous` de las excepciones.
     *
     * @param mixed $valor
     * @return string
     */
    protected function aplanar($valor)
    {
        if ($valor instanceof \Throwable) {
            $texto = get_class($valor).': '.$valor->getMessage();
            if ($valor->getPrevious()) {
                $texto .= ' <- '.$this->aplanar($valor->getPrevious());
            }
            return $texto;
        }
        if (is_array($valor)) {
            $texto = '';
            foreach ($valor as $clave => $item) {
                $texto .= $clave.'='.$this->aplanar($item).'|';
            }
            return $texto;
        }
        if (is_object($valor)) {
            return get_class($valor);
        }

        return (string) $valor;
    }

    /**
     * Texto completo de todos los logs del test (mensaje + contexto aplanado) de cualquier nivel.
     *
     * @return array<int, string>
     */
    protected function textos_de_logs()
    {
        $textos = [];
        foreach ($this->logs as $log) {
            $textos[] = $log['message'].' '.$this->aplanar($log['context']);
        }

        return $textos;
    }

    /**
     * Falla si algún registro de log contiene el texto indicado.
     *
     * @param string $texto
     * @return void
     */
    protected function assertNingunLogContiene($texto)
    {
        foreach ($this->textos_de_logs() as $registro) {
            $this->assertFalse(
                strpos($registro, $texto) !== false,
                'Un log contiene contenido que no debería volcarse: '.substr($texto, 0, 60)
            );
        }
    }

    /**
     * Crea el pendiente de sincronización de un artículo (como lo hace el guardado del artículo).
     *
     * @param Article $article
     * @return SyncToTNArticle
     */
    protected function crear_pendiente(Article $article)
    {
        return SyncToTNArticle::create([
            'article_id' => $article->id,
            'user_id'    => $article->user_id,
            'status'     => 'pendiente',
        ]);
    }

    // ------------------------------------------------------------------------------------------
    // CA1 y CA11: el caso original del artículo 929
    // ------------------------------------------------------------------------------------------

    /** CA1 + CA11: la descripción manual con formato llega saneada y sin volcar su contenido a los logs. */
    public function test_descripcion_manual_con_formato_llega_saneada_con_titulos_listas_y_negritas()
    {
        $article = $this->articulo_manual_929();

        $this->servicio_descripcion($article)->update_descriptions($article);

        $puts = $this->puts_de_descripcion();
        $this->assertCount(1, $puts);
        $this->assertSame('/123456/products/'.self::TN_PRODUCT_ID, substr($puts[0]['url'], -strlen('/123456/products/'.self::TN_PRODUCT_ID)));

        $html = $puts[0]['data']['description']['es'];
        $this->assertSame(DescriptionHtmlHelper::sanitize(self::HTML_929), $html);
        $this->assertStringContainsString('<h2>', $html);
        $this->assertStringContainsString('<strong>3D</strong>', $html);
        $this->assertStringContainsString('<ul><li>Volumen 220 mm</li>', $html);
        $this->assertStringContainsString('<ol>', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertNotSame($article->descripcion, $html, 'Se mandó la copia plana buscable en lugar del HTML.');

        // CA11: sin volcado del contenido ni de la respuesta de Tiendanube en los logs.
        $this->assertNingunLogContiene('Volumen 220 mm');
        $enviada = array_values(array_filter($this->logs, function ($log) {
            return $log['message'] === 'tienda_nube_descripcion_enviada';
        }));
        $this->assertCount(1, $enviada, 'Falta el log informativo tienda_nube_descripcion_enviada.');
        $this->assertSame(strlen($html), $enviada[0]['context']['longitud_html']);
    }

    // ------------------------------------------------------------------------------------------
    // CA2: filas legadas
    // ------------------------------------------------------------------------------------------

    /** CA2: sin descripción general, se mandan TODAS las filas con título y en orden. */
    public function test_filas_legadas_se_mandan_todas_con_titulos_y_en_orden()
    {
        $article = $this->crear_articulo([
            'general_description'        => null,
            'general_description_source' => null,
            'descripcion'                => 'Medidas 20 x 30 cm Material PLA',
        ]);
        $this->agregar_fila($article, 'Medidas', '20 x 30 cm');
        $this->agregar_fila($article, 'Material', '<p><strong>PLA</strong></p>');
        $article = Article::find($article->id);

        $this->servicio_descripcion($article)->update_descriptions($article);

        $html = $this->html_enviado();
        $this->assertSame(
            ArticleChannelDescriptionHelper::rows_to_html(ArticleChannelDescriptionHelper::rows_of_article($article->id)),
            $html
        );
        $this->assertTrue(strpos($html, 'Medidas') !== false && strpos($html, 'Medidas') < strpos($html, 'Material'));
        $this->assertStringContainsString('<strong>PLA</strong>', $html);
    }

    /** CA2: con source 'rows' manda la proyección HTML guardada en general_description. */
    public function test_fuente_rows_manda_la_proyeccion_de_categoria()
    {
        $article = $this->crear_articulo([
            'general_description'        => '<p>Proyección <strong>ZZ-ROWS</strong></p>',
            'general_description_source' => 'rows',
            'descripcion'                => 'Proyección ZZ-ROWS',
        ]);
        $this->agregar_fila($article, 'Otra', 'Fila distinta que no debe ganar');
        $article = Article::find($article->id);

        $this->servicio_descripcion($article)->update_descriptions($article);

        $this->assertSame(
            DescriptionHtmlHelper::sanitize('<p>Proyección <strong>ZZ-ROWS</strong></p>'),
            $this->html_enviado()
        );
    }

    // ------------------------------------------------------------------------------------------
    // CA3: una edición manual vacía no resucita las filas viejas
    // ------------------------------------------------------------------------------------------

    /**
     * CA3: source manual con la general vaciada y filas viejas -> no se manda nada.
     *
     * @dataProvider provider_categoria_manual_vaciada
     * @param string|null $general_description
     */
    public function test_categoria_manual_vaciada_no_resucita_filas_viejas($general_description)
    {
        $article = $this->crear_articulo([
            'general_description'        => $general_description,
            'general_description_source' => 'manual',
            'descripcion'                => 'Texto plano viejo ZZ-VIEJO',
        ]);
        $this->agregar_fila($article, 'Vieja', 'Fila vieja ZZ-FILA-VIEJA');
        $article = Article::find($article->id);

        $this->servicio_descripcion($article)->update_descriptions($article);

        $this->assertCount(0, $this->puts_de_descripcion(), 'Se resucitó una descripción vieja frente a una edición manual vacía.');
    }

    /** @return array<string, array<int, mixed>> */
    public function provider_categoria_manual_vaciada()
    {
        return [
            'nula'              => [null],
            'editor vacio'      => ['<p><br></p>'],
        ];
    }

    // ------------------------------------------------------------------------------------------
    // CA4: sólo texto plano
    // ------------------------------------------------------------------------------------------

    /** CA4: artículo legado sin HTML ni filas: el texto plano se escapa y arma párrafos. */
    public function test_solo_texto_plano_se_escapa_y_arma_parrafos()
    {
        $plano = "Línea 1\nLínea 2\n\nPárrafo <b>2</b> & más";
        $article = $this->crear_articulo([
            'general_description'        => null,
            'general_description_source' => null,
            'descripcion'                => $plano,
        ]);

        $this->servicio_descripcion($article)->update_descriptions($article);

        $html = $this->html_enviado();
        $this->assertSame("<p>Línea 1<br>\nLínea 2</p><p>Párrafo &lt;b&gt;2&lt;/b&gt; &amp; más</p>", $html);
        $this->assertSame(DescriptionHtmlHelper::from_plain_text($plano), $html);
    }

    // ------------------------------------------------------------------------------------------
    // CA5: vacío
    // ------------------------------------------------------------------------------------------

    /**
     * CA5: sin nada que mandar no hay PUT (no se pisa la descripción remota con vacío) ni excepción.
     *
     * @dataProvider provider_descripcion_vacia
     * @param string|null $source
     * @param string|null $general_description
     * @param string|null $descripcion
     */
    public function test_descripcion_vacia_no_hace_put_ni_pisa_la_remota($source, $general_description, $descripcion)
    {
        $article = $this->crear_articulo([
            'general_description'        => $general_description,
            'general_description_source' => $source,
            'descripcion'                => $descripcion,
        ]);

        $this->servicio_descripcion($article)->update_descriptions($article);

        $this->assertCount(0, $this->puts_de_descripcion());
        $this->assertCount(0, array_filter($this->pedidos, function ($pedido) {
            return $pedido['method'] === 'PUT';
        }), 'No debería haber ningún PUT a Tiendanube.');
    }

    /** @return array<string, array<int, mixed>> */
    public function provider_descripcion_vacia()
    {
        return [
            'plano nulo'              => [null, null, null],
            'plano vacio'             => [null, null, ''],
            'manual con editor vacio' => ['manual', '<p><br></p>', ''],
        ];
    }

    // ------------------------------------------------------------------------------------------
    // CA6: sólo la descripción, sin stock, precio ni otros canales
    // ------------------------------------------------------------------------------------------

    /** CA6: el PUT de descripción tiene como única clave `description` y no arrastra otros canales. */
    public function test_el_payload_de_descripcion_no_lleva_stock_precio_ni_otros_canales()
    {
        $article = $this->articulo_manual_929([
            'online_store_description' => '<p>SOLO-TIENDA-PROPIA</p>',
            'meli_description_html'    => '<p>SOLO-ML</p>',
        ]);

        $this->servicio_descripcion($article)->update_descriptions($article);

        $puts = $this->puts_de_descripcion();
        $this->assertCount(1, $puts);
        $this->assertSame(['description'], array_keys($puts[0]['data']));
        $this->assertSame(['es'], array_keys($puts[0]['data']['description']));
        $html = $puts[0]['data']['description']['es'];
        $this->assertStringNotContainsString('SOLO-TIENDA-PROPIA', $html);
        $this->assertStringNotContainsString('SOLO-ML', $html);
        // Y es la descripción de Categoría con su formato, no otra cosa.
        $this->assertSame(DescriptionHtmlHelper::sanitize(self::HTML_929), $html);
    }

    // ------------------------------------------------------------------------------------------
    // CA7: alta y actualización completas por crearOActualizarProducto
    // ------------------------------------------------------------------------------------------

    /** CA7: el alta no manda description en el POST; después un PUT con el HTML; precio y stock intactos. */
    public function test_alta_crea_producto_y_despues_manda_la_descripcion_con_formato()
    {
        $article = $this->articulo_manual_929([], false);

        (new TiendaNubeProductService(null, $article->user_id))->crearOActualizarProducto($article);

        $posts = array_values(array_filter($this->pedidos, function ($pedido) {
            return $pedido['method'] === 'POST';
        }));
        $this->assertCount(1, $posts);
        $this->assertArrayNotHasKey('description', $posts[0]['data']);

        $puts = $this->puts_de_descripcion();
        $this->assertCount(1, $puts);
        $this->assertSame('/products/'.self::TN_PRODUCT_ID, substr($puts[0]['url'], -strlen('/products/'.self::TN_PRODUCT_ID)));
        $this->assertSame(DescriptionHtmlHelper::sanitize(self::HTML_929), $puts[0]['data']['description']['es']);

        $fresco = Article::find($article->id);
        $this->assertFalse((bool) $fresco->needs_sync_with_tn);
        $this->assertEquals(9, $fresco->stock);
        $this->assertEquals(1250, $fresco->final_price);
    }

    /** CA7: la actualización manda producto (sin description), variante (precio y stock) y 1 PUT de descripción. */
    public function test_actualizacion_manda_producto_variante_y_descripcion()
    {
        $article = $this->articulo_manual_929();

        (new TiendaNubeProductService(null, $article->user_id))->crearOActualizarProducto($article);

        $puts = array_values(array_filter($this->pedidos, function ($pedido) {
            return $pedido['method'] === 'PUT';
        }));

        $producto_sin_descripcion = array_filter($puts, function ($pedido) {
            return substr($pedido['url'], -strlen('/products/'.self::TN_PRODUCT_ID)) === '/products/'.self::TN_PRODUCT_ID
                && !array_key_exists('description', $pedido['data']);
        });
        $this->assertCount(1, $producto_sin_descripcion, 'El PUT del producto no debe llevar description.');

        $variante = array_values(array_filter($puts, function ($pedido) {
            return strpos($pedido['url'], '/variants/8765432') !== false;
        }));
        $this->assertCount(1, $variante);
        $this->assertEquals(1250, $variante[0]['data']['price']);
        $this->assertEquals(9, $variante[0]['data']['stock']);

        $this->assertSame(DescriptionHtmlHelper::sanitize(self::HTML_929), $this->html_enviado());
        $this->assertFalse((bool) Article::find($article->id)->needs_sync_with_tn);
    }

    // ------------------------------------------------------------------------------------------
    // CA8: reintentos
    // ------------------------------------------------------------------------------------------

    /** CA8: un 503 seguido de 200 se reintenta y termina exitoso. */
    public function test_503_se_reintenta_y_termina_exitosa()
    {
        $article = $this->articulo_manual_929();
        $sync = $this->crear_pendiente($article);
        $this->respuestas_descripcion = [503, 200];

        (new TiendaNubeSyncArticleService())->sync_article($sync);

        $this->assertCount(2, $this->puts_de_descripcion());
        $this->assertSame('exitosa', $sync->fresh()->status);
        $this->assertFalse((bool) Article::find($article->id)->needs_sync_with_tn);
    }

    /** CA8: un corte de conexión seguido de 200 se reintenta y termina exitoso. */
    public function test_error_de_conexion_se_reintenta()
    {
        $article = $this->articulo_manual_929();
        $sync = $this->crear_pendiente($article);
        $this->respuestas_descripcion = ['conexion', 200];

        (new TiendaNubeSyncArticleService())->sync_article($sync);

        $this->assertCount(2, $this->puts_de_descripcion());
        $this->assertSame('exitosa', $sync->fresh()->status);
        $this->assertFalse((bool) Article::find($article->id)->needs_sync_with_tn);
    }

    /** CA8: 503 en los 3 intentos deja error con el motivo y el pendiente. */
    public function test_503_persistente_queda_en_error_con_motivo_y_pendiente()
    {
        Notification::fake();
        $article = $this->articulo_manual_929();
        $sync = $this->crear_pendiente($article);
        $this->respuestas_descripcion = [503, 503, 503];

        (new TiendaNubeSyncArticleService())->sync_article($sync);

        $this->assertCount(3, $this->puts_de_descripcion());
        $this->assertSame('error', $sync->fresh()->status);
        $this->assertSame(
            'Tienda Nube no respondió al actualizar la descripción de «Impresora 3D Pro 929» (código 503) después de 3 intentos. La publicación conserva la descripción anterior. Volvé a guardar el artículo más tarde para reintentar.',
            $sync->fresh()->error_message
        );
        $this->assertTrue((bool) Article::find($article->id)->needs_sync_with_tn);
    }

    // ------------------------------------------------------------------------------------------
    // CA9: rechazo recuperable
    // ------------------------------------------------------------------------------------------

    /** CA9: un 422 no se reintenta, deja motivo preciso y no vuelca el contenido íntegro a los logs. */
    public function test_422_no_se_reintenta_y_deja_motivo_preciso_sin_volcar_contenido()
    {
        Notification::fake();
        $article = $this->articulo_manual_929();
        $sync = $this->crear_pendiente($article);
        $this->respuestas_descripcion = [
            [422, [
                'description' => ['is invalid'],
                'eco'         => self::HTML_929.str_repeat('relleno ', 50).self::MARCADOR_INTEGRO,
            ]],
            [422, ['description' => ['is invalid']]],
            [422, ['description' => ['is invalid']]],
        ];

        (new TiendaNubeSyncArticleService())->sync_article($sync);

        $this->assertCount(1, $this->puts_de_descripcion(), 'Un 422 no se arregla insistiendo: tiene que ser 1 solo PUT.');

        $sync = $sync->fresh();
        $this->assertSame('error', $sync->status);
        $prefijo = 'Tienda Nube rechazó la descripción de «Impresora 3D Pro 929» (código 422: ';
        $this->assertSame(0, strpos($sync->error_message, $prefijo), 'Mensaje inesperado: '.$sync->error_message);
        $this->assertSame(self::CIERRE_RECHAZO, substr($sync->error_message, -strlen(self::CIERRE_RECHAZO)));
        $this->assertStringNotContainsString(self::MARCADOR_INTEGRO, (string) $sync->error_message);
        $this->assertTrue((bool) Article::find($article->id)->needs_sync_with_tn);
        Notification::assertSentTimes(GlobalNotification::class, 1);

        // Log de error preciso, con extracto corto.
        $errores = array_values(array_filter($this->logs, function ($log) {
            return $log['level'] === 'error' && array_key_exists('extracto', $log['context']);
        }));
        $this->assertCount(1, $errores, 'Falta el log de error con el extracto del rechazo.');
        $contexto = $errores[0]['context'];
        $this->assertSame(422, $contexto['status']);
        $this->assertEquals($article->id, $contexto['article_id']);
        $this->assertEquals(self::TN_PRODUCT_ID, $contexto['product_id']);
        $this->assertLessThanOrEqual(201, mb_strlen($contexto['extracto']));

        // Nunca el contenido íntegro en ningún log, de ningún nivel.
        $this->assertNingunLogContiene(self::MARCADOR_INTEGRO);
        $this->assertNingunLogContiene(DescriptionHtmlHelper::sanitize(self::HTML_929));
    }

    // ------------------------------------------------------------------------------------------
    // CA10: nunca "Server Error"
    // ------------------------------------------------------------------------------------------

    /** CA10: guardar una fila con TN rechazando responde 200, conserva la fila y deja el pendiente. */
    public function test_endpoint_de_fila_con_rechazo_de_tienda_nube_no_devuelve_server_error()
    {
        $article = $this->crear_articulo([
            'general_description'        => null,
            'general_description_source' => null,
            'descripcion'                => 'Texto plano',
            'needs_sync_with_tn'         => 0,
        ]);
        $fila = Description::create([
            'article_id' => $article->id,
            'title'      => 'Inicial',
            'content'    => 'Contenido inicial',
        ]);
        $this->pedidos = [];
        $this->respuestas_descripcion = [[422, ['description' => ['is invalid']]], [422, ['description' => ['is invalid']]], [422, ['description' => ['is invalid']]]];

        $respuesta = $this->putJson('/api/description/'.$fila->id, ['title' => 'Editada', 'content' => 'Cuerpo editado ZZ-EDIT']);

        $respuesta->assertStatus(200);
        $this->assertSame('Cuerpo editado ZZ-EDIT', DB::table('descriptions')->where('id', $fila->id)->value('content'));
        $this->assertSame(1, SyncToTNArticle::where('article_id', $article->id)->where('status', 'pendiente')->count());
        $this->assertTrue((bool) Article::find($article->id)->needs_sync_with_tn);
    }

    /** CA10: el job llamado directo no lanza ante el rechazo y deja el pendiente. */
    public function test_job_de_descripcion_con_rechazo_deja_pendiente_y_no_lanza()
    {
        $article = $this->articulo_manual_929(['needs_sync_with_tn' => 0]);
        $this->respuestas_descripcion = [[422, ['description' => ['is invalid']]], [422, ['description' => ['is invalid']]], [422, ['description' => ['is invalid']]]];

        (new ProcessSyncArticleDescriptionTiendaNube($article))->handle();

        $this->assertSame(1, SyncToTNArticle::where('article_id', $article->id)->where('status', 'pendiente')->count());
        $this->assertTrue((bool) Article::find($article->id)->needs_sync_with_tn);
    }
}
