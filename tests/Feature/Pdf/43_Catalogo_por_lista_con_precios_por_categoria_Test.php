<?php

namespace Tests\Feature\Pdf;

use App\Http\Controllers\Helpers\ArticleTablePdfHelper;
use App\Http\Controllers\Helpers\ArticleTablePdfPriceTypeHelper;
use App\Http\Controllers\Pdf\ArticleTablePdf;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\PdfColumnOption;
use App\Models\PdfColumnProfile;
use App\Models\PriceType;
use App\Models\User;
use App\Services\PdfColumnService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\DocumentosParaPdf;
use Tests\EmpresaTestCase;

/**
 * El catálogo PDF por lista en un negocio con precios por categoría / rango, o sea con
 * `users.listas_de_precio = 0` y la extensión `lista_de_precios_por_categoria` (la cuenta tipo
 * Gol al Norte, ticket #179, misión soporte-t179-m47). Criterios CA1 a CA9 y CA12 del PLAN.
 *
 * Datos ficticios fijos (los crea cada test, dueño nuevo con el flag APAGADO y la extensión):
 *  - Listas Revendedor (1), Mayorista (2), Minorista (3).
 *  - A "Pastillas Estrellitas": final_price 1210, pivots Revendedor 1500 / Mayorista 1800 / Minorista 2200.
 *  - B "Tornillo Test": final_price 605, pivots Revendedor 700 / Minorista 900, SIN Mayorista.
 *  - C "Clavo Nulo": final_price 333, pivot Revendedor con final_price NULL y nada en las otras.
 *
 * Qué está en rojo hoy y qué es regresión (verde de entrada, declarado en cada docblock):
 *  - ROJO: CA1, CA2, CA4, CA5, CA6, CA9, CA12 (hoy `uses_listas_de_precio()` apagado ignora toda lista).
 *  - VERDE de entrada (regresión): CA3, CA7, CA8.
 *
 * `ArticleTablePdf` hace `Output(); exit;`: se arma con `$emitir = false` (patrón del test 41) y sólo
 * el rechazo de una lista ajena se prueba por HTTP, porque aborta antes de emitir.
 *
 * @group soporte-t179-m47
 */
class Catalogo_por_lista_con_precios_por_categoria_Test extends EmpresaTestCase
{
    use DocumentosParaPdf;

    /** Slug de la extensión de precios por categoría. */
    const EXTENSION_POR_CATEGORIA = 'lista_de_precios_por_categoria';

    /** Listas del dueño por nombre. */
    protected $listas = [];

    /** Artículos: ['a' => Article, 'b' => Article, 'c' => Article]. */
    protected $articulos = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_dueno_para_pdf(false);

        /* La cuenta tipo Golonorte: flag apagado + extensión por categoría. */
        $this->dueno->update(['listas_de_precio' => 0]);
        $this->dar_extension($this->dueno, self::EXTENSION_POR_CATEGORIA);

        $this->actingAs($this->dueno, 'web');

        require_once app_path('Http/Controllers/CommonLaravel/fpdf/fpdf.php');

        $this->crear_listas();
        $this->crear_los_articulos();
    }

    protected function tearDown(): void
    {
        request()->query->remove('price_type_id');

        $this->borrar_archivos_de_prueba();

        parent::tearDown();
    }

    // ── Fixture ─────────────────────────────────────────────────────────────────────────────

    /**
     * Cuelga una extensión del dueño (creando la fila del catálogo si falta).
     *
     * @param \App\Models\User $usuario
     * @param string           $slug
     * @return void
     */
    protected function dar_extension(User $usuario, $slug)
    {
        $extension = ExtencionEmpresa::where('slug', $slug)->first();

        if (is_null($extension)) {
            $extension = ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
        }

        if (! $usuario->extencions()->where('extencion_empresas.id', $extension->id)->exists()) {
            $usuario->extencions()->attach($extension->id);
        }
    }

    /**
     * Las tres listas del dueño.
     *
     * @return void
     */
    protected function crear_listas()
    {
        foreach (['Revendedor' => 1, 'Mayorista' => 2, 'Minorista' => 3] as $nombre => $posicion) {
            $this->listas[$nombre] = PriceType::create([
                'name'     => $nombre,
                'user_id'  => $this->dueno->id,
                'position' => $posicion,
            ]);
        }
    }

    /**
     * Los artículos A, B y C con los números fijos. Costo y final_price van directo a la base, sin
     * observers, para que sean exactamente los de arriba.
     *
     * @return void
     */
    protected function crear_los_articulos()
    {
        $a = $this->crear_articulo('Pastillas Estrellitas');
        $b = $this->crear_articulo('Tornillo Test');
        $c = $this->crear_articulo('Clavo Nulo');

        DB::table('articles')->where('id', $a->id)->update(['cost' => 1000, 'final_price' => 1210]);
        DB::table('articles')->where('id', $b->id)->update(['cost' => 500, 'final_price' => 605]);
        DB::table('articles')->where('id', $c->id)->update(['cost' => 200, 'final_price' => 333]);

        $a->price_types()->attach($this->listas['Revendedor']->id, ['final_price' => 1500]);
        $a->price_types()->attach($this->listas['Mayorista']->id, ['final_price' => 1800]);
        $a->price_types()->attach($this->listas['Minorista']->id, ['final_price' => 2200]);

        $b->price_types()->attach($this->listas['Revendedor']->id, ['final_price' => 700]);
        $b->price_types()->attach($this->listas['Minorista']->id, ['final_price' => 900]);

        /* Pivote que existe pero sin precio cargado. */
        $c->price_types()->attach($this->listas['Revendedor']->id, ['final_price' => null]);

        $this->articulos = ['a' => $a, 'b' => $b, 'c' => $c];
    }

    /**
     * Diseño de catálogo (Nombre + Precio final). `$price_type_id` null = diseño de siempre.
     *
     * @param int|null $price_type_id
     * @param string   $nombre
     * @param bool     $con_imagen Suma la columna de la primera imagen.
     * @return \App\Models\PdfColumnProfile
     */
    protected function crear_diseno($price_type_id, $nombre = 'Catálogo de prueba', $con_imagen = false)
    {
        PdfColumnService::get_options('article');

        $atributos = [
            'user_id'            => $this->dueno->id,
            'model_name'         => 'article',
            'name'               => $nombre,
            'paper_width_mm'     => 210,
            'printable_width_mm' => 210,
            'margin_mm'          => 5,
            'columns'            => [],
        ];

        if (! is_null($price_type_id)) {
            $atributos['price_type_id'] = $price_type_id;
        }

        $perfil = PdfColumnProfile::create($atributos);

        $orden = 0;

        if ($con_imagen) {
            $perfil->pdf_column_options()->attach($this->opcion_de_articulo('article_first_image')->id, [
                'visible' => true, 'order' => $orden++, 'width' => 30, 'wrap_content' => false,
            ]);
        }

        $perfil->pdf_column_options()->attach($this->opcion_de_articulo('article_name')->id, [
            'visible' => true, 'order' => $orden++, 'width' => $con_imagen ? 120 : 150, 'wrap_content' => false,
        ]);
        $perfil->pdf_column_options()->attach($this->opcion_de_articulo('article_final_price')->id, [
            'visible' => true, 'order' => $orden++, 'width' => 50, 'wrap_content' => false,
        ]);

        return PdfColumnProfile::find($perfil->id);
    }

    /**
     * Opción del catálogo global de columnas de artículo.
     *
     * @param string $resolver
     * @return \App\Models\PdfColumnOption
     */
    protected function opcion_de_articulo($resolver)
    {
        $opcion = PdfColumnOption::where('model_name', 'article')->where('value_resolver', $resolver)->first();

        $this->assertNotNull($opcion, 'Falta la opción de artículo '.$resolver);

        return $opcion;
    }

    /**
     * El PDF armado SIN emitirlo, cargando los artículos con el mismo helper que el controller y con
     * la lista efectiva que el controller calcularía (la del diseño o la de la URL).
     *
     * @param \App\Models\PdfColumnProfile $perfil
     * @param array|null                   $ids Ids en el orden pedido (null = A, B, C).
     * @return string
     */
    protected function pdf_del_catalogo(PdfColumnProfile $perfil, $ids = null)
    {
        $ids = $ids ?: [$this->articulos['a']->id, $this->articulos['b']->id, $this->articulos['c']->id];

        $efectiva = ArticleTablePdfPriceTypeHelper::effective_price_type_id(
            $perfil,
            request()->query('price_type_id'),
            \App\Http\Controllers\Helpers\UserHelper::getFullModel()
        );

        $articulos = ArticleTablePdfHelper::load_articles_in_order($ids, $this->dueno->id, $efectiva);

        $pdf = new ArticleTablePdf($perfil, $articulos, false);
        $pdf->SetCompression(false);

        return $pdf->Output('S');
    }

    /**
     * Simula el `?price_type_id=` de la URL.
     *
     * @param int|string $price_type_id
     * @return void
     */
    protected function pedir_con_lista($price_type_id)
    {
        request()->query->set('price_type_id', (string) $price_type_id);
    }

    /**
     * Afirma que el PDF no imprime ninguno de los importes dados.
     *
     * @param array  $importes
     * @param string $pdf
     * @param string $contexto
     * @return void
     */
    protected function assertPdfSinEstosImportes(array $importes, $pdf, $contexto)
    {
        foreach ($importes as $importe) {
            $this->assertPdfNoContiene($importe, $pdf, $contexto);
        }
    }

    // ── CA1 ─────────────────────────────────────────────────────────────────────────────────

    /**
     * ROJO hoy. URL con Revendedor: encabezado "Precio Revendedor", 1.500 y 700; C (pivote nulo)
     * queda vacío y no sale ni su final_price ni el de otra lista.
     *
     * @test
     */
    public function ca1_revendedor_por_url_imprime_solo_el_precio_revendedor()
    {
        $perfil = $this->crear_diseno(null);
        $this->pedir_con_lista($this->listas['Revendedor']->id);

        $pdf = $this->pdf_del_catalogo($perfil);

        $this->assertContains('Precio Revendedor', $this->textos_del_pdf($pdf));
        $this->assertSame(['$1.500', '$700'], $this->textos_con_importe($pdf));
        $this->assertPdfSinEstosImportes(['$1.210', '$605', '$333', '$1.800', '$2.200', '$900', '$1.000', '$500'], $pdf, 'Sólo el precio Revendedor.');
    }

    /**
     * ROJO hoy. URL con Mayorista: sólo 1.800; B no tiene pivote (celda vacía, no 605) y C tampoco.
     *
     * @test
     */
    public function ca1_mayorista_por_url_imprime_solo_el_precio_mayorista()
    {
        $perfil = $this->crear_diseno(null);
        $this->pedir_con_lista($this->listas['Mayorista']->id);

        $pdf = $this->pdf_del_catalogo($perfil);

        $this->assertContains('Precio Mayorista', $this->textos_del_pdf($pdf));
        $this->assertSame(['$1.800'], $this->textos_con_importe($pdf));
        $this->assertPdfSinEstosImportes(['$1.210', '$605', '$333', '$1.500', '$2.200', '$700', '$900'], $pdf, 'Sólo el precio Mayorista.');
    }

    /**
     * ROJO hoy. URL con Minorista: 2.200 y 900.
     *
     * @test
     */
    public function ca1_minorista_por_url_imprime_solo_el_precio_minorista()
    {
        $perfil = $this->crear_diseno(null);
        $this->pedir_con_lista($this->listas['Minorista']->id);

        $pdf = $this->pdf_del_catalogo($perfil);

        $this->assertContains('Precio Minorista', $this->textos_del_pdf($pdf));
        $this->assertSame(['$2.200', '$900'], $this->textos_con_importe($pdf));
        $this->assertPdfSinEstosImportes(['$1.210', '$605', '$333', '$1.800', '$1.500', '$700'], $pdf, 'Sólo el precio Minorista.');
    }

    // ── CA2 ─────────────────────────────────────────────────────────────────────────────────

    /**
     * ROJO hoy. Artículo sin pivote (B en Mayorista) y artículo con pivote de final_price null (C en
     * Revendedor): celda vacía, sin final_price, sin costo, sin otra lista. Se mira el catálogo de B y C solos.
     *
     * @test
     */
    public function ca2_sin_pivote_o_con_pivote_nulo_la_celda_queda_vacia()
    {
        $perfil = $this->crear_diseno(null);
        $ids = [$this->articulos['b']->id, $this->articulos['c']->id];

        $this->pedir_con_lista($this->listas['Mayorista']->id);
        $en_mayorista = $this->pdf_del_catalogo($perfil, $ids);
        $this->assertContains('Precio Mayorista', $this->textos_del_pdf($en_mayorista));
        $this->assertPdfSinImportes($en_mayorista, 'B no tiene pivote Mayorista y C tampoco.');

        $this->pedir_con_lista($this->listas['Revendedor']->id);
        $en_revendedor = $this->pdf_del_catalogo($perfil, [$this->articulos['c']->id]);
        $this->assertContains('Precio Revendedor', $this->textos_del_pdf($en_revendedor));
        $this->assertPdfSinImportes($en_revendedor, 'El pivote Revendedor de C tiene final_price null.');
    }

    // ── CA3 (regresión) ─────────────────────────────────────────────────────────────────────

    /**
     * VERDE de entrada (regresión). Sin lista en la URL ni en el diseño: encabezado "Precio" y
     * articles.final_price, como hoy.
     *
     * @test
     */
    public function ca3_sin_lista_el_pdf_sale_como_hoy()
    {
        $perfil = $this->crear_diseno(null);

        $pdf = $this->pdf_del_catalogo($perfil);

        $textos = $this->textos_del_pdf($pdf);
        $this->assertContains('Precio', $textos);
        $this->assertSame(['$1.210', '$605', '$333'], $this->textos_con_importe($pdf));
    }

    // ── CA4 ─────────────────────────────────────────────────────────────────────────────────

    /**
     * ROJO hoy. El diseño atado a Mayorista manda sobre la URL (Minorista), también en este modo.
     * Y sin nada en la URL el diseño solo ya imprime Mayorista.
     *
     * @test
     */
    public function ca4_la_lista_del_diseno_manda_sobre_la_de_la_url()
    {
        $perfil = $this->crear_diseno($this->listas['Mayorista']->id, 'Catálogo Mayorista');

        $this->pedir_con_lista($this->listas['Minorista']->id);
        $pdf = $this->pdf_del_catalogo($perfil);

        $this->assertContains('Precio Mayorista', $this->textos_del_pdf($pdf));
        $this->assertSame(['$1.800'], $this->textos_con_importe($pdf));

        request()->query->remove('price_type_id');
        $sin_url = $this->pdf_del_catalogo($perfil);

        $this->assertContains('Precio Mayorista', $this->textos_del_pdf($sin_url));
        $this->assertSame(['$1.800'], $this->textos_con_importe($sin_url));
    }

    // ── CA5 ─────────────────────────────────────────────────────────────────────────────────

    /**
     * ROJO hoy. Lista de otro dueño, inexistente o basura en la URL: el helper la declara inválida
     * (el controller aborta con 404) y, por HTTP, la URL de table-pdf devuelve 404 y nunca un PDF
     * con el precio general. Una lista propia, vacía o ausente es válida.
     *
     * @test
     */
    public function ca5_lista_ajena_inexistente_o_basura_se_rechaza_con_404()
    {
        $otro = $this->crear_dueno('Otro comercio');
        $ajena = PriceType::create(['name' => 'Ajena', 'user_id' => $otro->id, 'position' => 1]);
        $perfil = $this->crear_diseno(null);

        $usuario = \App\Http\Controllers\Helpers\UserHelper::getFullModel();

        foreach ([$ajena->id, 99999999, 'abc', '-1', '0'] as $invalida) {
            $this->assertTrue(
                ArticleTablePdfPriceTypeHelper::requested_price_type_is_invalid($invalida, $usuario),
                'Tiene que rechazar la lista '.$invalida
            );
        }

        foreach ([$this->listas['Mayorista']->id, null, ''] as $valida) {
            $this->assertFalse(
                ArticleTablePdfPriceTypeHelper::requested_price_type_is_invalid($valida, $usuario),
                'No tiene que rechazar '.var_export($valida, true)
            );
        }

        /* Por HTTP: aborta antes de emitir el PDF. */
        $url = 'article/table-pdf?pdf_column_profile_id='.$perfil->id.'&articles_id='.$this->articulos['a']->id;

        foreach ([$ajena->id, 99999999, 'abc'] as $invalida) {
            $respuesta = $this->get($url.'&price_type_id='.$invalida);

            $respuesta->assertStatus(404);
            $this->assertStringNotContainsString('%PDF', (string) $respuesta->getContent());
        }
    }

    // ── CA6 ─────────────────────────────────────────────────────────────────────────────────

    /**
     * ROJO hoy. Un empleado del dueño ve lo mismo: la configuración (flag y extensión) es del dueño.
     *
     * @test
     */
    public function ca6_un_empleado_imprime_la_lista_de_su_dueno()
    {
        $empleado = User::create([
            'name'     => 'Empleado',
            'email'    => 'empleado-'.uniqid().'@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->dueno->id,
            'status'   => 'commerce',
        ]);

        $perfil = $this->crear_diseno(null);

        $this->actingAs($empleado, 'web');
        $this->pedir_con_lista($this->listas['Minorista']->id);

        $pdf = $this->pdf_del_catalogo($perfil);

        $this->assertContains('Precio Minorista', $this->textos_del_pdf($pdf));
        $this->assertSame(['$2.200', '$900'], $this->textos_con_importe($pdf));

        $this->assertTrue(ArticleTablePdfPriceTypeHelper::requested_price_type_is_invalid(99999999, $empleado));
    }

    // ── CA7 (regresión) ─────────────────────────────────────────────────────────────────────

    /**
     * VERDE de entrada (regresión). Flag PRENDIDO (con o sin la extensión): sigue como hoy, incluso
     * el legado que cae a final_price donde el artículo no tiene la lista, y una lista ajena no se
     * rechaza.
     *
     * @test
     */
    public function ca7_con_el_flag_prendido_nada_cambia()
    {
        $this->dueno->update(['listas_de_precio' => 1]);
        $this->actingAs($this->dueno->fresh(), 'web');

        $perfil = $this->crear_diseno(null);
        $this->pedir_con_lista($this->listas['Mayorista']->id);

        $pdf = $this->pdf_del_catalogo($perfil);

        $this->assertContains('Precio', $this->textos_del_pdf($pdf));
        $this->assertPdfContiene('($1.800)', $pdf);
        $this->assertPdfContiene('($605)', $pdf, 'Con el flag prendido B cae a su final_price, como hoy.');

        $this->assertFalse(
            ArticleTablePdfPriceTypeHelper::requested_price_type_is_invalid(99999999, $this->dueno->fresh()),
            'Con el flag prendido no se valida la lista de la URL.'
        );
    }

    /**
     * VERDE de entrada (regresión). Flag apagado SIN la extensión: el PDF sale con el precio general
     * aunque la URL traiga una lista, como hoy.
     *
     * @test
     */
    public function ca7_sin_flag_ni_extension_nada_cambia()
    {
        $this->dueno->extencions()->detach();
        $this->actingAs($this->dueno->fresh(), 'web');

        $perfil = $this->crear_diseno(null);
        $this->pedir_con_lista($this->listas['Mayorista']->id);

        $pdf = $this->pdf_del_catalogo($perfil);

        $this->assertContains('Precio', $this->textos_del_pdf($pdf));
        $this->assertSame(['$1.210', '$605', '$333'], $this->textos_con_importe($pdf));
    }

    // ── CA8 (regresión) ─────────────────────────────────────────────────────────────────────

    /**
     * VERDE de entrada (regresión). Con la extensión pero sólo la lista «Precio final»: se comporta
     * como una cuenta sin listas (precio general, encabezado "Precio").
     *
     * @test
     */
    public function ca8_con_extension_y_solo_la_lista_precio_final_sale_como_sin_listas()
    {
        PriceType::where('user_id', $this->dueno->id)->delete();

        $precio_final = PriceType::create(['name' => 'Precio final', 'user_id' => $this->dueno->id, 'position' => 1]);
        DB::table('price_types')->where('id', $precio_final->id)->update(['es_precio_final' => 1]);

        $this->actingAs($this->dueno->fresh(), 'web');

        $perfil = $this->crear_diseno(null);
        $this->pedir_con_lista($precio_final->id);

        $pdf = $this->pdf_del_catalogo($perfil);

        $textos = $this->textos_del_pdf($pdf);
        $this->assertContains('Precio', $textos);
        $this->assertNotContains('Precio Precio final', $textos);
        $this->assertSame(['$1.210', '$605', '$333'], $this->textos_con_importe($pdf));
    }

    // ── CA9 ─────────────────────────────────────────────────────────────────────────────────

    /**
     * ROJO hoy (404). El endpoint del aviso cuenta con articles_id: en Mayorista faltan B y C de 3;
     * un artículo de otro dueño en la lista de ids no se cuenta.
     *
     * @test
     */
    public function ca9_el_aviso_cuenta_los_articulos_sin_precio_con_articles_id()
    {
        $perfil = $this->crear_diseno(null);
        $ajeno = Article::create(['name' => 'Tornillo ajeno', 'user_id' => $this->crear_dueno('Ajeno')->id]);

        $ids = implode('-', [
            $this->articulos['a']->id, $this->articulos['b']->id, $this->articulos['c']->id, $ajeno->id,
        ]);

        $respuesta = $this->getJson('api/article/table-pdf/sin-precio-de-lista?pdf_column_profile_id='.$perfil->id
            .'&articles_id='.$ids.'&price_type_id='.$this->listas['Mayorista']->id);

        $respuesta->assertStatus(200);
        $this->assertSame(['sin_precio' => 2, 'total' => 3, 'lista' => 'Mayorista'], $respuesta->json());

        $en_minorista = $this->getJson('api/article/table-pdf/sin-precio-de-lista?pdf_column_profile_id='.$perfil->id
            .'&articles_id='.$ids.'&price_type_id='.$this->listas['Minorista']->id);

        $this->assertSame(['sin_precio' => 1, 'total' => 3, 'lista' => 'Minorista'], $en_minorista->json(), 'Sólo C no tiene Minorista.');

        $en_revendedor = $this->getJson('api/article/table-pdf/sin-precio-de-lista?pdf_column_profile_id='.$perfil->id
            .'&articles_id='.$ids.'&price_type_id='.$this->listas['Revendedor']->id);

        $this->assertSame(['sin_precio' => 1, 'total' => 3, 'lista' => 'Revendedor'], $en_revendedor->json(), 'C tiene pivote Revendedor con precio null.');
    }

    /**
     * ROJO hoy (404). El aviso con `filters` (los filtrados): mismo conteo, sólo los artículos del dueño.
     *
     * @test
     */
    public function ca9_el_aviso_cuenta_con_filters()
    {
        $perfil = $this->crear_diseno(null);
        Article::create(['name' => 'Tornillo ajeno', 'user_id' => $this->crear_dueno('Ajeno 2')->id]);

        $filtros = [[
            'key' => 'name', 'type' => 'text', 'que_contenga' => 'Tornillo', 'ordenar_de' => null,
            'igual_que' => '', 'en_blanco' => 0, 'no_en_blanco' => 0,
        ]];

        $respuesta = $this->getJson('api/article/table-pdf/sin-precio-de-lista?pdf_column_profile_id='.$perfil->id
            .'&filters='.urlencode(json_encode($filtros)).'&price_type_id='.$this->listas['Mayorista']->id);

        $respuesta->assertStatus(200);
        $this->assertSame(['sin_precio' => 1, 'total' => 1, 'lista' => 'Mayorista'], $respuesta->json());
    }

    /**
     * ROJO hoy (404). Con la lista fija del diseño y sin lista en la URL cuenta con la del diseño; sin
     * ninguna lista en juego devuelve ceros y lista null; con el flag prendido y sin lista fija, también.
     *
     * @test
     */
    public function ca9_el_aviso_usa_la_lista_del_diseno_y_sin_lista_devuelve_ceros()
    {
        $ids = $this->articulos['a']->id.'-'.$this->articulos['b']->id.'-'.$this->articulos['c']->id;

        $fijo = $this->crear_diseno($this->listas['Mayorista']->id, 'Catálogo Mayorista');
        $con_diseno = $this->getJson('api/article/table-pdf/sin-precio-de-lista?pdf_column_profile_id='.$fijo->id.'&articles_id='.$ids);
        $this->assertSame(['sin_precio' => 2, 'total' => 3, 'lista' => 'Mayorista'], $con_diseno->json());

        $general = $this->crear_diseno(null, 'Catálogo general');
        $sin_lista = $this->getJson('api/article/table-pdf/sin-precio-de-lista?pdf_column_profile_id='.$general->id.'&articles_id='.$ids);
        $this->assertSame(['sin_precio' => 0, 'total' => 3, 'lista' => null], $sin_lista->json());

        $this->dueno->update(['listas_de_precio' => 1]);
        $this->actingAs($this->dueno->fresh(), 'web');
        $con_flag = $this->getJson('api/article/table-pdf/sin-precio-de-lista?pdf_column_profile_id='.$general->id.'&articles_id='.$ids);
        $this->assertSame(0, $con_flag->json('sin_precio'));
        $this->assertNull($con_flag->json('lista'));
    }

    /**
     * ROJO hoy (404 también sin sesión: el 401 distingue). El endpoint exige sesión.
     *
     * @test
     */
    public function ca9_el_aviso_exige_sesion()
    {
        $perfil = $this->crear_diseno(null);

        $this->app['auth']->forgetGuards();
        $this->app['session']->flush();

        $respuesta = $this->getJson('api/article/table-pdf/sin-precio-de-lista?pdf_column_profile_id='.$perfil->id
            .'&articles_id='.$this->articulos['a']->id);

        $respuesta->assertStatus(401);
    }

    // ── CA12 ────────────────────────────────────────────────────────────────────────────────

    /**
     * ROJO hoy (por el encabezado de la lista). Con la lista elegida, el PDF conserva el orden pedido
     * (C, A, B) y dibuja la imagen del artículo.
     *
     * @test
     */
    public function ca12_se_conservan_el_orden_pedido_y_las_imagenes()
    {
        $this->colgar_imagen_jpg($this->articulos['a']);

        $perfil = $this->crear_diseno(null, 'Catálogo con imagen', true);
        $this->pedir_con_lista($this->listas['Revendedor']->id);

        $pdf = $this->pdf_del_catalogo($perfil, [
            $this->articulos['c']->id, $this->articulos['a']->id, $this->articulos['b']->id,
        ]);

        $textos = $this->textos_del_pdf($pdf);
        $this->assertContains('Precio Revendedor', $textos, 'Tiene que estar la lista elegida.');

        $posiciones = [];
        foreach (['Clavo Nulo', 'Pastillas Estrellitas', 'Tornillo Test'] as $nombre) {
            $posiciones[$nombre] = array_search($nombre, $textos, true);
            $this->assertNotFalse($posiciones[$nombre], $nombre.' tiene que estar en el PDF.');
        }

        $this->assertTrue(
            $posiciones['Clavo Nulo'] < $posiciones['Pastillas Estrellitas']
            && $posiciones['Pastillas Estrellitas'] < $posiciones['Tornillo Test'],
            'El orden pedido (C, A, B) se conserva.'
        );

        $this->assertSame(1, substr_count($pdf, '/Subtype /Image'), 'La imagen de A se dibuja.');
    }
}
