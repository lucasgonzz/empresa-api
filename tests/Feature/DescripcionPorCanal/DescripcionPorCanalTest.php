<?php

namespace Tests\Feature\DescripcionPorCanal;

use App\Models\Article;
use App\Models\Description;
use App\Models\User;
use App\Services\MercadoLibre\MercadoLibreArticuloService;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\EmpresaTestCase;

/**
 * Misión descripcion-articulo-por-canal (10/12/2026): tests de aceptación del lado empresa-api.
 *
 * Contrato que fijan (PLAN.md §2 y §6):
 * - `articles` gana tres campos HTML MEDIUMTEXT nullable: `general_description` (Categoría),
 *   `online_store_description` (Tienda online) y `meli_description_html` (Mercado Libre), más
 *   `general_description_source` (null = legado, `rows` = migrada desde la tabla `descriptions`
 *   conservando la apariencia pública, `manual` = editada o vaciada a mano).
 * - `articles.descripcion` sigue siendo el texto plano visible de Categoría (el buscador) y
 *   `articles.meli_descripcion` el texto plano de Mercado Libre (compatibilidad con lo ya publicado).
 * - El HTML se sanea (HTMLPurifier restringido); Mercado Libre recibe texto plano.
 * - Una clave omitida en el request NUNCA limpia el valor guardado (SPA vieja).
 * - `articles:unify-descriptions` (--dry-run, --user_id) es idempotente, conserva las filas, no toca
 *   `updated_at`, no encola jobs y guarda en un respaldo el texto de Categoría anterior que las filas
 *   ocultaban. El nombre de la columna de respaldo no está fijado por el contrato: los tests lo
 *   buscan por contenido en las columnas de `articles` que no son las públicas.
 * - Una edición manual vacía no vuelve a traer las filas antiguas, ni en el lote ni en Mercado Libre.
 *
 * Estos tests se escriben ANTES del código (commit "test:"): fallan por la falta de las columnas, del
 * comando y de la lógica. Los casos marcados "compatibilidad" describen conducta que hoy ya anda y
 * tiene que seguir andando (pueden estar en verde desde el primer día).
 *
 * Todo corre contra la base ficticia de la misión (DatabaseTransactions de EmpresaTestCase), con
 * artículos y dueños creados acá, y pasa por los endpoints reales (`/api/article`, `/api/description`).
 *
 * PHP 7.4: sin match, ?->, str_contains, argumentos nombrados ni union types.
 *
 * @group descripcion-por-canal
 */
class DescripcionPorCanalTest extends EmpresaTestCase
{
    /** Fecha fija vieja para comprobar que el lote no toca `articles.updated_at`. */
    const UPDATED_AT_VIEJO = '2026-01-15 10:00:00';

    /** Texto de Categoría anterior que las filas ocultaban (no tiene que salir en la ficha pública). */
    const TEXTO_OCULTO = 'Texto oculto anterior ZZ-OCULTO';

    /** Columnas de `articles` que son públicas/compatibles: el respaldo NO es ninguna de ellas. */
    const COLUMNAS_NO_RESPALDO = [
        'descripcion', 'general_description', 'online_store_description',
        'meli_description_html', 'meli_descripcion', 'general_description_source',
    ];

    /** @var User Dueño A: el del fixture de testing. */
    protected $owner_a;

    /** @var User Dueño B: segundo negocio, para probar el alcance por dueño. */
    protected $owner_b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner_a = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->owner_b = User::create([
            'name'         => 'Comercio B descripcion por canal',
            'company_name' => 'Comercio B ficticio',
            'email'        => 'descripcion-canal-b-'.uniqid().'@test.local',
            'password'     => Hash::make('secret'),
        ]);

        config(['app.USER_ID' => $this->owner_a->id]);
    }

    // ------------------------------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------------------------------

    /**
     * Payload mínimo del formulario del artículo (el mismo que usan las suites vecinas). No trae
     * ninguna de las claves de descripción: cada test agrega las que quiere probar.
     *
     * @param array<string, mixed> $props
     * @return array<string, mixed>
     */
    protected function payload_articulo(array $props = [])
    {
        return array_merge([
            'name'                           => 'ZZ Articulo descripcion canal '.uniqid(),
            'cost'                           => 100,
            'iva_id'                         => 2,
            'aplicar_iva'                    => 1,
            'apply_provider_percentage_gain' => 0,
            'cost_in_dollars'                => 0,
            'provider_cost_in_dollars'       => 0,
            'online'                         => 0,
            'in_offer'                       => 0,
            'precio_pausado'                 => 0,
            'default_in_vender'              => 0,
            'personalizar_price_en_vender'   => 0,
            'omitir_en_lista_pdf'            => 0,
            'mercado_libre'                  => 0,
            'disponible_tienda_nube'         => 0,
            'requires_shipping'              => 0,
            'free_shipping'                  => 0,
            'es_insumo'                      => 0,
            'featured'                       => 0,
            'price_types'                    => [],
            'price_type_monedas'             => [],
            'tags'                           => [],
            'addresses'                      => [],
            'childrens'                      => [],
        ], $props);
    }

    /**
     * Crea un artículo ficticio de un dueño con los atributos que pida el caso.
     *
     * @param int $user_id
     * @param array<string, mixed> $props
     * @return Article
     */
    protected function crear_articulo($user_id, array $props = [])
    {
        $article = Article::create(array_merge([
            'name'    => 'ZZ Descripcion canal '.uniqid(),
            'user_id' => $user_id,
            'status'  => 'active',
        ], $props));

        return Article::find($article->id);
    }

    /**
     * Agrega una fila de la tabla `descriptions` al artículo.
     *
     * @param Article $article
     * @param string|null $title
     * @param string|null $content
     * @return Description
     */
    protected function agregar_fila(Article $article, $title, $content)
    {
        return Description::create([
            'article_id' => $article->id,
            'title'      => $title,
            'content'    => $content,
        ]);
    }

    /**
     * Artículo "legado" con el caso rico de filas: título con caracteres especiales, texto plano con
     * salto de línea y `&`, contenido HTML al estilo de ApplyProductFacts, fila sólo con título,
     * fila vacía (no válida), y contenido con `<script>`. Las filas se crean en este orden (id).
     *
     * @param int $user_id
     * @param array<string, mixed> $props
     * @return Article
     */
    protected function articulo_con_filas_variadas($user_id, array $props = [])
    {
        $article = $this->crear_articulo($user_id, $props);

        $this->agregar_fila($article, 'Caracteristicas <b> & usos', "Rinde 5 m2 & dura\nmucho tiempo");
        $this->agregar_fila($article, null, '<p>Contenido <strong>HTML</strong> seguro</p><ul><li>item-a</li><li>item-b</li></ul>');
        $this->agregar_fila($article, 'Solo titulo', null);
        $this->agregar_fila($article, null, null);
        $this->agregar_fila($article, 'Con script', '<script>alert(1)</script>Texto seguro posterior');

        return Article::find($article->id);
    }

    /**
     * Deja un `updated_at` viejo y fijo en los artículos, sin pasar por Eloquent.
     *
     * @param array<int, int> $ids
     * @return void
     */
    protected function fijar_updated_at(array $ids)
    {
        DB::table('articles')->whereIn('id', $ids)->update(['updated_at' => self::UPDATED_AT_VIEJO]);
    }

    /**
     * Foto completa (todas las columnas) de los artículos y de sus filas de `descriptions`, para
     * comparar "no cambió nada" antes y después.
     *
     * @param array<int, int> $ids
     * @return array<string, array<int, array<string, mixed>>>
     */
    protected function foto(array $ids)
    {
        $articulos = DB::table('articles')->whereIn('id', $ids)->orderBy('id')->get()
            ->map(function ($fila) {
                return (array) $fila;
            })->all();

        $filas = DB::table('descriptions')->whereIn('article_id', $ids)->orderBy('id')->get()
            ->map(function ($fila) {
                return (array) $fila;
            })->all();

        return ['articles' => $articulos, 'descriptions' => $filas];
    }

    /**
     * Corre el lote con la cola simulada: ningún job puede encolarse (embeddings, Tienda Nube, etc.).
     *
     * @param array<string, mixed> $opciones Opciones del comando (`--dry-run`, `--user_id`).
     * @return int Código de salida.
     */
    protected function correr_unificacion(array $opciones = [])
    {
        Queue::fake();

        $salida = Artisan::call('articles:unify-descriptions', $opciones);

        Queue::assertNothingPushed();

        return $salida;
    }

    /**
     * Texto plano esperado de un HTML ya guardado (sin etiquetas ni entidades), para comparar.
     *
     * @param string|null $html
     * @return string
     */
    protected function plano($html)
    {
        return trim(html_entity_decode(strip_tags((string) $html), ENT_QUOTES, 'UTF-8'));
    }

    /**
     * Busca un texto en las columnas de `articles` que NO son las públicas/compatibles: ahí vive el
     * respaldo del texto de Categoría anterior (el nombre de la columna lo elige la implementación).
     *
     * @param int $article_id
     * @param string $texto
     * @return bool
     */
    protected function respaldo_contiene($article_id, $texto)
    {
        $fila = (array) DB::table('articles')->where('id', $article_id)->first();

        foreach ($fila as $columna => $valor) {
            if (in_array($columna, self::COLUMNAS_NO_RESPALDO, true)) {
                continue;
            }

            if (is_string($valor) && strpos($valor, $texto) !== false) {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------------------------------
    // CA1 · Endpoint real: guardado independiente, claves omitidas, precedencia, buscador
    // ------------------------------------------------------------------------------------------

    public function test_el_alta_guarda_los_tres_editores_por_separado_y_marca_la_fuente_manual()
    {
        $respuesta = $this->postJson('/api/article', $this->payload_articulo([
            'general_description'      => '<p>General <strong>ZZ-GEN</strong></p>',
            'online_store_description' => '<p>Tienda <em>ZZ-TIENDA</em></p>',
            'meli_description_html'    => '<p>Meli <strong>ZZ-MELI</strong></p>',
        ]));

        $respuesta->assertStatus(201);

        $article = Article::find((int) $respuesta->json('model.id'));

        $this->assertStringContainsString('ZZ-GEN', $article->general_description);
        $this->assertStringNotContainsString('ZZ-TIENDA', $article->general_description);
        $this->assertStringContainsString('ZZ-TIENDA', $article->online_store_description);
        $this->assertStringNotContainsString('ZZ-MELI', $article->online_store_description);
        $this->assertStringContainsString('ZZ-MELI', $article->meli_description_html);
        $this->assertSame('manual', $article->general_description_source);

        // La respuesta del endpoint trae los tres campos (fullModel) para que la SPA los recargue.
        $this->assertStringContainsString('ZZ-GEN', (string) $respuesta->json('model.general_description'));
        $this->assertStringContainsString('ZZ-TIENDA', (string) $respuesta->json('model.online_store_description'));
        $this->assertStringContainsString('ZZ-MELI', (string) $respuesta->json('model.meli_description_html'));
    }

    public function test_el_alta_sin_ninguna_clave_de_descripcion_deja_los_campos_en_null_y_la_fuente_legada()
    {
        $respuesta = $this->postJson('/api/article', $this->payload_articulo());

        $respuesta->assertStatus(201);

        $article = Article::find((int) $respuesta->json('model.id'));

        $this->assertNull($article->general_description);
        $this->assertNull($article->online_store_description);
        $this->assertNull($article->meli_description_html);
        $this->assertNull($article->general_description_source);
    }

    public function test_el_buscador_toma_el_texto_visible_de_categoria_en_descripcion()
    {
        $respuesta = $this->postJson('/api/article', $this->payload_articulo([
            'general_description' => '<p>Rinde <strong>mucho</strong> &amp; dura</p><ul><li>item-uno</li></ul>',
            // La SPA nueva puede mandar un `descripcion` viejo: Categoría manda.
            'descripcion'         => 'texto viejo que no debe quedar',
        ]));

        $respuesta->assertStatus(201);

        $descripcion = (string) Article::find((int) $respuesta->json('model.id'))->descripcion;

        $this->assertStringContainsString('Rinde mucho & dura', $descripcion);
        $this->assertStringContainsString('item-uno', $descripcion);
        $this->assertStringNotContainsString('<', $descripcion);
        $this->assertStringNotContainsString('&amp;', $descripcion);
        $this->assertStringNotContainsString('texto viejo', $descripcion);
    }

    public function test_editar_un_solo_canal_no_pisa_los_otros_ni_el_texto_de_busqueda()
    {
        $article = $this->crear_articulo($this->owner_a->id, [
            'general_description'        => '<p>General original ZZ-GEN</p>',
            'general_description_source' => 'manual',
            'online_store_description'   => '<p>Tienda original ZZ-TIENDA</p>',
            'meli_description_html'      => '<p>Meli original ZZ-MELI</p>',
            'meli_descripcion'           => 'Meli original ZZ-MELI',
            'descripcion'                => 'General original ZZ-GEN',
        ]);

        // Request de la SPA vieja/parcial: ninguna de las claves de descripción, salvo la de la tienda.
        $this->putJson('/api/article/'.$article->id, $this->payload_articulo([
            'id'                       => $article->id,
            'name'                     => $article->name,
            'online_store_description' => '<p>Tienda editada ZZ-TIENDA-2</p>',
        ]))->assertStatus(200);

        $fresco = $article->fresh();

        $this->assertStringContainsString('ZZ-TIENDA-2', $fresco->online_store_description);
        $this->assertStringContainsString('ZZ-GEN', $fresco->general_description);
        $this->assertStringContainsString('ZZ-MELI', $fresco->meli_description_html);
        $this->assertSame('Meli original ZZ-MELI', $fresco->meli_descripcion);
        $this->assertSame('General original ZZ-GEN', $fresco->descripcion);
        $this->assertSame('manual', $fresco->general_description_source);
    }

    public function test_un_request_sin_ninguna_clave_de_descripcion_no_limpia_nada()
    {
        $article = $this->crear_articulo($this->owner_a->id, [
            'general_description'        => '<p>General ZZ-GEN</p>',
            'general_description_source' => 'rows',
            'online_store_description'   => '<p>Tienda ZZ-TIENDA</p>',
            'meli_description_html'      => '<p>Meli ZZ-MELI</p>',
            'meli_descripcion'           => 'Meli ZZ-MELI',
            'descripcion'                => 'General ZZ-GEN',
        ]);

        $this->putJson('/api/article/'.$article->id, $this->payload_articulo([
            'id'   => $article->id,
            'name' => $article->name,
        ]))->assertStatus(200);

        $fresco = $article->fresh();

        $this->assertSame('<p>General ZZ-GEN</p>', $fresco->general_description);
        $this->assertSame('<p>Tienda ZZ-TIENDA</p>', $fresco->online_store_description);
        $this->assertSame('<p>Meli ZZ-MELI</p>', $fresco->meli_description_html);
        $this->assertSame('Meli ZZ-MELI', $fresco->meli_descripcion);
        $this->assertSame('General ZZ-GEN', $fresco->descripcion);
        // Sin tocar Categoría, la fuente no cambia (sigue siendo la proyección de las filas).
        $this->assertSame('rows', $fresco->general_description_source);
    }

    public function test_la_spa_vieja_que_manda_texto_plano_de_ml_conserva_ese_valor()
    {
        $article = $this->crear_articulo($this->owner_a->id, [
            'general_description'        => '<p>General ZZ-GEN</p>',
            'general_description_source' => 'manual',
            'meli_descripcion'           => 'Plano viejo',
        ]);

        // Edición vieja: sólo el texto plano, sin la clave nueva `meli_description_html`.
        $this->putJson('/api/article/'.$article->id, $this->payload_articulo([
            'id'               => $article->id,
            'name'             => $article->name,
            'meli_descripcion' => 'Plano editado por la SPA vieja',
        ]))->assertStatus(200);

        $fresco = $article->fresh();

        $this->assertSame('Plano editado por la SPA vieja', $fresco->meli_descripcion);
        $this->assertStringContainsString('ZZ-GEN', $fresco->general_description);
        $this->assertSame('Plano editado por la SPA vieja', MercadoLibreArticuloService::texto_de_descripcion($fresco));
    }

    public function test_la_spa_vieja_que_manda_descripcion_plana_la_conserva_y_no_toca_el_html()
    {
        $article = $this->crear_articulo($this->owner_a->id, [
            'general_description'        => '<p>General ZZ-GEN</p>',
            'general_description_source' => 'manual',
            'descripcion'                => 'General ZZ-GEN',
        ]);

        $this->putJson('/api/article/'.$article->id, $this->payload_articulo([
            'id'          => $article->id,
            'name'        => $article->name,
            'descripcion' => 'Autopartes editada a la vieja',
        ]))->assertStatus(200);

        $fresco = $article->fresh();

        $this->assertSame('Autopartes editada a la vieja', $fresco->descripcion);
        $this->assertSame('<p>General ZZ-GEN</p>', $fresco->general_description);
    }

    public function test_editar_categoria_actualiza_el_texto_de_busqueda_y_pasa_a_manual()
    {
        $article = $this->crear_articulo($this->owner_a->id, [
            'general_description_source' => 'rows',
            'general_description'        => '<p>Antes</p>',
            'descripcion'                => 'Antes',
        ]);

        $this->putJson('/api/article/'.$article->id, $this->payload_articulo([
            'id'                  => $article->id,
            'name'                => $article->name,
            'general_description' => '<h2>Nuevo titulo</h2><p>Nuevo cuerpo</p>',
        ]))->assertStatus(200);

        $fresco = $article->fresh();

        $this->assertSame('manual', $fresco->general_description_source);
        $this->assertStringContainsString('Nuevo titulo', $fresco->descripcion);
        $this->assertStringContainsString('Nuevo cuerpo', $fresco->descripcion);
        $this->assertStringNotContainsString('Antes', $fresco->descripcion);
    }

    // ------------------------------------------------------------------------------------------
    // Sanitización (HTML seguro) y texto plano de Mercado Libre
    // ------------------------------------------------------------------------------------------

    /**
     * @return array<string, array<int, string>>
     */
    public function campos_html()
    {
        return [
            'categoria'    => ['general_description'],
            'tienda'       => ['online_store_description'],
            'mercado_libre' => ['meli_description_html'],
        ];
    }

    /**
     * @dataProvider campos_html
     */
    public function test_el_html_se_sanea_pero_conserva_el_formato_seguro($campo)
    {
        $peligroso = '<h2 style="text-align:center;color:#ff0000">Titulo ZZ</h2>'
            .'<p>Hola <strong>fuerte</strong> <em>enfasis</em> '
            .'<a href="https://ejemplo.test/a" target="_blank">enlace</a> '
            .'<a href="javascript:alert(1)">malo</a></p>'
            .'<ul><li>uno</li></ul><ol><li>dos</li></ol>'
            .'<p style="background-color:#ffff00;font-size:18px">resaltado</p>'
            .'<img src="https://ejemplo.test/foto.jpg" alt="foto" onerror="alert(2)">'
            .'<script>alert(3)</script>'
            .'<iframe src="https://malo.test"></iframe>'
            .'<p onclick="alert(4)">clic</p>';

        $respuesta = $this->postJson('/api/article', $this->payload_articulo([$campo => $peligroso]));
        $respuesta->assertStatus(201);

        $guardado = (string) Article::find((int) $respuesta->json('model.id'))->{$campo};

        foreach (['<script', '<iframe', 'onclick', 'onerror', 'javascript:'] as $prohibido) {
            $this->assertStringNotContainsString($prohibido, $guardado, 'El saneado dejó pasar "'.$prohibido.'".');
        }

        foreach (['<h2', '<strong>', '<em>', '<ul>', '<ol>', '<li>', 'Titulo ZZ', 'href="https://ejemplo.test/a"',
                  '<img', 'src="https://ejemplo.test/foto.jpg"'] as $esperado) {
            $this->assertStringContainsString($esperado, $guardado, 'El saneado perdió "'.$esperado.'".');
        }

        $this->assertMatchesRegularExpression('/text-align:\s*center/i', $guardado);
        $this->assertMatchesRegularExpression('/color:\s*#ff0000/i', $guardado);
        $this->assertMatchesRegularExpression('/background-color:\s*#ffff00/i', $guardado);
        $this->assertMatchesRegularExpression('/font-size:\s*18px/i', $guardado);
    }

    public function test_mercado_libre_recibe_texto_plano_derivado_de_su_editor_html()
    {
        $respuesta = $this->postJson('/api/article', $this->payload_articulo([
            'meli_description_html' => '<h2>Caracteristicas</h2><p>Hola <strong>mundo</strong> &amp; co</p>'
                .'<ul><li>uno</li><li>dos</li></ul><p>Caf&eacute;</p>',
        ]));

        $respuesta->assertStatus(201);

        $article = Article::find((int) $respuesta->json('model.id'));
        $plano   = (string) $article->meli_descripcion;

        $this->assertStringNotContainsString('<', $plano);
        $this->assertStringNotContainsString('&amp;', $plano);
        $this->assertStringContainsString('Hola mundo & co', $plano);
        $this->assertStringContainsString('Café', $plano);
        $this->assertMatchesRegularExpression('/Caracteristicas\s*\n+\s*Hola/u', $plano);
        $this->assertMatchesRegularExpression('/uno\s*\n+\s*(?:[-•*]\s*)?dos/u', $plano);

        // Lo que se manda a ML es ese texto plano, sin etiquetas.
        $this->assertSame($plano, MercadoLibreArticuloService::texto_de_descripcion($article));
    }

    // ------------------------------------------------------------------------------------------
    // CA2 · Precedencia en Mercado Libre
    // ------------------------------------------------------------------------------------------

    public function test_mercado_libre_usa_su_campo_y_si_esta_vacio_categoria_nunca_tienda_online()
    {
        $article = $this->crear_articulo($this->owner_a->id, [
            'general_description'        => '<p>General ZZ-GEN</p>',
            'general_description_source' => 'manual',
            'online_store_description'   => '<p>Tienda ZZ-TIENDA</p>',
        ]);

        $texto = MercadoLibreArticuloService::texto_de_descripcion($article);

        $this->assertStringContainsString('General ZZ-GEN', (string) $texto);
        $this->assertStringNotContainsString('ZZ-TIENDA', (string) $texto);
        $this->assertStringNotContainsString('<', (string) $texto);

        // Con campo propio de ML, manda el propio.
        $article->meli_descripcion = 'Texto propio ML ZZ-MELI';
        $article->save();

        $this->assertSame('Texto propio ML ZZ-MELI', MercadoLibreArticuloService::texto_de_descripcion($article->fresh()));
    }

    public function test_compatibilidad_mercado_libre_sin_campos_nuevos_sigue_usando_las_filas()
    {
        $article = $this->crear_articulo($this->owner_a->id);
        $this->agregar_fila($article, 'Titulo viejo', 'Contenido viejo');

        $this->assertSame("Titulo viejo\nContenido viejo", MercadoLibreArticuloService::texto_de_descripcion($article->fresh()));
    }

    public function test_mercado_libre_no_vuelve_a_traer_las_filas_si_categoria_se_vacio_a_mano()
    {
        $article = $this->crear_articulo($this->owner_a->id, [
            'general_description'        => null,
            'general_description_source' => 'manual',
        ]);
        $this->agregar_fila($article, 'Titulo viejo', 'Contenido viejo ZZ-FILA');

        $texto = MercadoLibreArticuloService::texto_de_descripcion($article->fresh());

        $this->assertTrue($texto === null || strpos((string) $texto, 'ZZ-FILA') === false, 'Resucitó el texto de las filas.');
    }

    // ------------------------------------------------------------------------------------------
    // CA3 · Lote articles:unify-descriptions
    // ------------------------------------------------------------------------------------------

    public function test_el_lote_proyecta_las_filas_en_categoria_conservando_titulos_orden_y_formato()
    {
        $article = $this->articulo_con_filas_variadas($this->owner_a->id);

        $this->assertSame(0, $this->correr_unificacion(['--user_id' => $this->owner_a->id]));

        $fresco = $article->fresh();
        $html   = (string) $fresco->general_description;

        $this->assertSame('rows', $fresco->general_description_source);

        // Título literal escapado como texto (no como etiqueta).
        $this->assertStringContainsString('Caracteristicas &lt;b&gt; &amp; usos', $html);
        $this->assertStringNotContainsString('<b>', $html);

        // Texto plano: `&` escapado y el salto de línea se ve como salto.
        $this->assertStringContainsString('Rinde 5 m2 &amp; dura', $html);
        $this->assertMatchesRegularExpression('/dura\s*<br\s*\/?>\s*mucho tiempo/i', $html);

        // HTML seguro conservado; `<script>` fuera pero el texto seguro posterior queda.
        $this->assertStringContainsString('<strong>HTML</strong>', $html);
        $this->assertStringContainsString('<li>item-a</li>', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('Texto seguro posterior', $html);

        // Fila sólo con título: se ve (el helper de la tienda la considera una fila válida).
        $this->assertStringContainsString('Solo titulo', $html);

        // Orden de las filas (por id).
        $orden = [];
        foreach (['Caracteristicas', 'Rinde 5 m2', 'Contenido', 'item-a', 'Solo titulo', 'Con script', 'Texto seguro posterior'] as $marca) {
            $posicion = strpos($html, $marca);
            $this->assertNotFalse($posicion, 'Falta "'.$marca.'" en la proyección.');
            $orden[] = $posicion;
        }
        $ordenado = $orden;
        sort($ordenado);
        $this->assertSame($ordenado, $orden, 'Las filas no quedaron en el orden original.');

        // El texto de búsqueda es el visible de Categoría.
        $this->assertStringContainsString('Rinde 5 m2 & dura', (string) $fresco->descripcion);
        $this->assertStringNotContainsString('<', (string) $fresco->descripcion);
    }

    public function test_el_lote_conserva_las_filas_su_metadata_y_no_toca_updated_at_ni_encola_jobs()
    {
        $article = $this->articulo_con_filas_variadas($this->owner_a->id);

        // Metadata de IA en una fila: tiene que sobrevivir intacta.
        $fila_ia = Description::where('article_id', $article->id)->orderBy('id')->first();
        $fila_ia->ai_generated = true;
        $fila_ia->ai_confidence = 'high';
        $fila_ia->save();

        $this->fijar_updated_at([$article->id]);
        $antes = $this->foto([$article->id]);

        // `correr_unificacion` ya falla si se encola cualquier job.
        $this->assertSame(0, $this->correr_unificacion(['--user_id' => $this->owner_a->id]));

        $despues = $this->foto([$article->id]);

        $this->assertSame($antes['descriptions'], $despues['descriptions'], 'El lote tocó las filas de descriptions.');
        $this->assertSame(
            self::UPDATED_AT_VIEJO,
            $despues['articles'][0]['updated_at'],
            'El lote no puede mover articles.updated_at (es la clave del sync de la SPA).'
        );
        $this->assertSame(5, count($despues['descriptions']));
    }

    public function test_el_lote_guarda_en_un_respaldo_el_texto_anterior_que_las_filas_ocultaban()
    {
        $article = $this->crear_articulo($this->owner_a->id, ['descripcion' => self::TEXTO_OCULTO]);
        $this->agregar_fila($article, 'Visible', 'Contenido visible ZZ-VISIBLE');

        $this->correr_unificacion(['--user_id' => $this->owner_a->id]);

        $fresco = $article->fresh();

        // No se publica: ni en Categoría ni en el texto de búsqueda.
        $this->assertStringNotContainsString(self::TEXTO_OCULTO, (string) $fresco->general_description);
        $this->assertStringNotContainsString(self::TEXTO_OCULTO, (string) $fresco->descripcion);
        $this->assertStringContainsString('ZZ-VISIBLE', (string) $fresco->general_description);

        // Pero se conserva en algún campo de respaldo del artículo.
        $this->assertTrue(
            $this->respaldo_contiene($article->id, self::TEXTO_OCULTO),
            'El texto anterior de Categoría se perdió: tiene que quedar en el respaldo.'
        );

        // Y el respaldo no sale en la respuesta pública del artículo.
        $respuesta = $this->getJson('/api/article/'.$article->id);
        $respuesta->assertStatus(200);
        $this->assertStringNotContainsString(self::TEXTO_OCULTO, $respuesta->getContent());
    }

    public function test_el_lote_es_idempotente_y_la_segunda_pasada_no_pisa_el_respaldo()
    {
        $con_oculto = $this->crear_articulo($this->owner_a->id, ['descripcion' => self::TEXTO_OCULTO]);
        $this->agregar_fila($con_oculto, 'Visible', 'Contenido visible ZZ-VISIBLE');
        $variadas = $this->articulo_con_filas_variadas($this->owner_a->id);
        $ids      = [$con_oculto->id, $variadas->id];

        $this->fijar_updated_at($ids);
        $this->correr_unificacion(['--user_id' => $this->owner_a->id]);
        $primera = $this->foto($ids);

        $this->assertSame(0, $this->correr_unificacion(['--user_id' => $this->owner_a->id]));
        $segunda = $this->foto($ids);

        $this->assertSame($primera, $segunda, 'La segunda pasada cambió datos: el lote no es idempotente.');
        $this->assertTrue($this->respaldo_contiene($con_oculto->id, self::TEXTO_OCULTO), 'La segunda pasada pisó el respaldo.');
    }

    public function test_la_simulacion_no_cambia_nada_y_no_encola_jobs()
    {
        $article = $this->articulo_con_filas_variadas($this->owner_a->id, ['descripcion' => self::TEXTO_OCULTO]);

        $this->fijar_updated_at([$article->id]);
        $antes = $this->foto([$article->id]);

        $salida = $this->correr_unificacion(['--dry-run' => true]);

        $this->assertSame(0, $salida);
        $this->assertSame($antes, $this->foto([$article->id]), 'El --dry-run escribió datos.');
        $this->assertNotSame('', trim(Artisan::output()), 'La simulación tiene que informar qué haría.');
    }

    public function test_el_lote_se_limita_al_dueno_indicado_y_despues_completa_al_otro_sin_repetir()
    {
        $de_a = $this->articulo_con_filas_variadas($this->owner_a->id);
        $de_b = $this->articulo_con_filas_variadas($this->owner_b->id, ['descripcion' => self::TEXTO_OCULTO]);

        $this->fijar_updated_at([$de_a->id, $de_b->id]);
        $b_antes = $this->foto([$de_b->id]);

        // Sólo el dueño A: B queda exactamente como estaba.
        $this->correr_unificacion(['--user_id' => $this->owner_a->id]);

        $this->assertSame('rows', $de_a->fresh()->general_description_source);
        $this->assertSame($b_antes, $this->foto([$de_b->id]), 'El lote tocó a un dueño que no se indicó.');

        $a_migrado = $this->foto([$de_a->id]);

        // Sin filtro: migra a B y A no cambia (segunda pasada de A).
        $this->correr_unificacion();

        $fresco_b = $de_b->fresh();
        $this->assertSame('rows', $fresco_b->general_description_source);
        $this->assertStringContainsString('Rinde 5 m2 &amp; dura', (string) $fresco_b->general_description);
        $this->assertTrue($this->respaldo_contiene($de_b->id, self::TEXTO_OCULTO));
        $this->assertSame($a_migrado, $this->foto([$de_a->id]), 'La segunda pasada cambió al dueño A.');
    }

    public function test_el_lote_ignora_filas_no_validas_y_articulos_sin_filas_o_manuales()
    {
        $sin_filas = $this->crear_articulo($this->owner_a->id);

        $solo_vacias = $this->crear_articulo($this->owner_a->id);
        $this->agregar_fila($solo_vacias, null, null);
        $this->agregar_fila($solo_vacias, '', '   ');

        $manual = $this->crear_articulo($this->owner_a->id, [
            'general_description'        => '<p>Escrito a mano ZZ-MANUAL</p>',
            'general_description_source' => 'manual',
            'descripcion'                => 'Escrito a mano ZZ-MANUAL',
        ]);
        $this->agregar_fila($manual, 'Fila vieja', 'Contenido que no debe volver');

        $ids   = [$sin_filas->id, $solo_vacias->id, $manual->id];
        $antes = $this->foto($ids);

        $this->assertSame(0, $this->correr_unificacion(['--user_id' => $this->owner_a->id]));

        $this->assertSame($antes, $this->foto($ids), 'El lote tocó artículos que no tenía que tocar.');
        $this->assertNull($solo_vacias->fresh()->general_description);
        $this->assertNull($solo_vacias->fresh()->general_description_source);
    }

    public function test_una_edicion_en_blanco_no_vuelve_a_traer_las_filas_ni_en_el_lote_ni_en_ml()
    {
        $article = $this->articulo_con_filas_variadas($this->owner_a->id);
        $this->correr_unificacion(['--user_id' => $this->owner_a->id]);

        // El comercio vacía Categoría desde el formulario.
        $this->putJson('/api/article/'.$article->id, $this->payload_articulo([
            'id'                  => $article->id,
            'name'                => $article->name,
            'general_description' => '',
        ]))->assertStatus(200);

        $vaciado = $article->fresh();
        $this->assertSame('', trim((string) $vaciado->general_description));
        $this->assertSame('', trim((string) $vaciado->descripcion));
        $this->assertSame('manual', $vaciado->general_description_source);
        $this->assertSame(5, Description::where('article_id', $article->id)->count(), 'Las filas no se borran.');

        // Otra pasada del lote y Mercado Libre: nada de lo viejo vuelve.
        $this->correr_unificacion();

        $despues = $article->fresh();
        $this->assertSame('', trim((string) $despues->general_description));
        $this->assertSame('manual', $despues->general_description_source);

        $texto = MercadoLibreArticuloService::texto_de_descripcion($despues);
        $this->assertTrue($texto === null || strpos((string) $texto, 'Rinde') === false, 'Mercado Libre volvió a leer las filas.');
    }

    // ------------------------------------------------------------------------------------------
    // CA5 · Escritores de filas siguen funcionando y mantienen la proyección en modo rows
    // ------------------------------------------------------------------------------------------

    public function test_una_fila_nueva_por_el_endpoint_de_descripciones_actualiza_categoria_en_modo_rows()
    {
        $article = $this->crear_articulo($this->owner_a->id);
        $this->agregar_fila($article, 'Primera', 'Cuerpo primero');
        $this->correr_unificacion(['--user_id' => $this->owner_a->id]);

        $respuesta = $this->postJson('/api/description', [
            'title'    => 'Segunda',
            'content'  => 'Cuerpo segundo ZZ-NUEVA',
            'model_id' => $article->id,
        ]);
        $respuesta->assertStatus(201);

        $fresco = $article->fresh();
        $html   = (string) $fresco->general_description;

        $this->assertSame('rows', $fresco->general_description_source);
        $this->assertStringContainsString('Primera', $html);
        $this->assertStringContainsString('ZZ-NUEVA', $html);
        $this->assertLessThan(strpos($html, 'ZZ-NUEVA'), strpos($html, 'Cuerpo primero'));
        $this->assertStringContainsString('ZZ-NUEVA', (string) $fresco->descripcion);

        // Editar y borrar la fila también se refleja.
        $fila_id = (int) $respuesta->json('model.id');

        $this->putJson('/api/description/'.$fila_id, ['title' => 'Segunda', 'content' => 'Cuerpo editado ZZ-EDIT'])
            ->assertStatus(200);
        $this->assertStringContainsString('ZZ-EDIT', (string) $article->fresh()->general_description);
        $this->assertStringNotContainsString('ZZ-NUEVA', (string) $article->fresh()->general_description);

        $this->deleteJson('/api/description/'.$fila_id)->assertStatus(200);
        $this->assertStringNotContainsString('ZZ-EDIT', (string) $article->fresh()->general_description);
        $this->assertStringContainsString('Cuerpo primero', (string) $article->fresh()->general_description);
    }

    public function test_una_fila_nueva_no_pisa_a_categoria_cuando_la_edicion_es_manual()
    {
        $article = $this->crear_articulo($this->owner_a->id, [
            'general_description'        => '<p>Escrito a mano ZZ-MANUAL</p>',
            'general_description_source' => 'manual',
            'descripcion'                => 'Escrito a mano ZZ-MANUAL',
        ]);

        $this->postJson('/api/description', [
            'title'    => 'Fila',
            'content'  => 'Contenido ZZ-FILA',
            'model_id' => $article->id,
        ])->assertStatus(201);

        $fresco = $article->fresh();

        $this->assertSame('<p>Escrito a mano ZZ-MANUAL</p>', $fresco->general_description);
        $this->assertSame('Escrito a mano ZZ-MANUAL', $fresco->descripcion);
        $this->assertSame('manual', $fresco->general_description_source);
        $this->assertSame(1, Description::where('article_id', $article->id)->count(), 'La fila se guarda igual.');
    }

    public function test_una_edicion_manual_corta_la_proyeccion_de_las_filas()
    {
        $article = $this->crear_articulo($this->owner_a->id);
        $this->agregar_fila($article, 'Primera', 'Cuerpo primero');
        $this->correr_unificacion(['--user_id' => $this->owner_a->id]);

        $this->putJson('/api/article/'.$article->id, $this->payload_articulo([
            'id'                  => $article->id,
            'name'                => $article->name,
            'general_description' => '<p>Editado a mano ZZ-MANUAL</p>',
        ]))->assertStatus(200);

        $this->postJson('/api/description', [
            'title'    => 'Otra',
            'content'  => 'Contenido ZZ-FILA',
            'model_id' => $article->id,
        ])->assertStatus(201);

        $fresco = $article->fresh();

        $this->assertSame('manual', $fresco->general_description_source);
        $this->assertStringContainsString('ZZ-MANUAL', (string) $fresco->general_description);
        $this->assertStringNotContainsString('ZZ-FILA', (string) $fresco->general_description);
    }
}
