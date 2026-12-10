<?php

namespace Tests\Feature\Pdf;

use App\Http\Controllers\Helpers\ArticleTablePdfHelper;
use App\Http\Controllers\Helpers\ArticleTablePdfPriceTypeHelper;
use App\Http\Controllers\Pdf\ArticleTablePdf;
use App\Models\Article;
use App\Models\PdfColumnOption;
use App\Models\PdfColumnProfile;
use App\Models\PriceType;
use App\Services\PdfColumnService;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\DocumentosParaPdf;
use Tests\EmpresaTestCase;

/**
 * El PDF de "Lista de artículos" sale con el precio de la lista a la que está atado el diseño y la
 * columna lo dice (misión pdf-articulos-listas-cc, ticket #179 de Gol al Norte). CA4 a CA9 del PLAN.
 *
 * Datos ficticios fijos (los crea cada test, dueño nuevo con `listas_de_precio = 1`):
 *  - Listas Revendedor (1), Mayorista (2), Minorista (3).
 *  - Artículo A "Pastillas Estrellitas": costo 1000, `articles.final_price` 1210 (costo + IVA, el caso
 *    del ticket), pivots Revendedor 1500 / Mayorista 1800 / Minorista 2200.
 *  - Artículo B "Tornillo Test": costo 500, final_price 605, pivots Revendedor 700 / Minorista 900 y
 *    SIN Mayorista.
 *
 * Nota de fixture: `articles.cost` y `articles.final_price` se escriben con `DB::table()` DESPUÉS de
 * crear el artículo, para que ningún observer de precios los recalcule y los números sean exactamente
 * los de arriba.
 *
 * `ArticleTablePdf` no se puede llamar por HTTP en un test (`Output(); exit;`): se arma con
 * `$emitir = false` y se lee el binario con `Output('S')` (patrón de los tests 38 y 39), cargando los
 * artículos con el mismo helper que usa `ArticleController@tablePdf`.
 *
 * @group pdf-articulos-listas-cc
 */
class Catalogo_con_el_precio_de_la_lista_del_diseno_Test extends EmpresaTestCase
{
    use DocumentosParaPdf;

    /** Listas del dueño por nombre. */
    protected $listas = [];

    /** Los dos artículos de §6: ['a' => Article, 'b' => Article]. */
    protected $articulos = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_dueno_para_pdf(false);

        $this->dueno->update(['listas_de_precio' => 1]);

        $this->actingAs($this->dueno, 'web');

        require_once app_path('Http/Controllers/CommonLaravel/fpdf/fpdf.php');

        $this->crear_listas();
        $this->crear_los_articulos();
    }

    protected function tearDown(): void
    {
        /* El PDF de listas lee `price_type_id` del request: no se lo deja pegado al próximo test. */
        request()->query->remove('price_type_id');

        $this->borrar_archivos_de_prueba();

        parent::tearDown();
    }

    // ── Fixture ─────────────────────────────────────────────────────────────────────────────

    /**
     * Las tres listas del dueño (Revendedor 1, Mayorista 2, Minorista 3).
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
     * Los artículos A y B con los números fijos de §6 (costo, final_price y pivots por lista).
     *
     * @return void
     */
    protected function crear_los_articulos()
    {
        $a = $this->crear_articulo('Pastillas Estrellitas');
        $b = $this->crear_articulo('Tornillo Test');

        /** Directo a la base, sin observers: el costo y el final_price son exactamente los de §6. */
        DB::table('articles')->where('id', $a->id)->update(['cost' => 1000, 'final_price' => 1210]);
        DB::table('articles')->where('id', $b->id)->update(['cost' => 500, 'final_price' => 605]);

        $a->price_types()->attach($this->listas['Revendedor']->id, ['final_price' => 1500]);
        $a->price_types()->attach($this->listas['Mayorista']->id, ['final_price' => 1800]);
        $a->price_types()->attach($this->listas['Minorista']->id, ['final_price' => 2200]);

        $b->price_types()->attach($this->listas['Revendedor']->id, ['final_price' => 700]);
        $b->price_types()->attach($this->listas['Minorista']->id, ['final_price' => 900]);

        $this->articulos = ['a' => $a, 'b' => $b];
    }

    /**
     * Un diseño de catálogo (Nombre 150 mm + Precio final 50 mm sobre 200 mm útiles), SIN la
     * columna de costo. `$price_type_id` null = diseño de siempre.
     *
     * @param int|null $price_type_id
     * @return \App\Models\PdfColumnProfile
     */
    protected function crear_diseno($price_type_id, $nombre = 'Catálogo de prueba')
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

        /** Se pasa la clave sólo si hay lista: así el diseño "de siempre" no depende de la columna nueva. */
        if (! is_null($price_type_id)) {
            $atributos['price_type_id'] = $price_type_id;
        }

        $perfil = PdfColumnProfile::create($atributos);

        $perfil->pdf_column_options()->attach($this->opcion_de_articulo('article_name')->id, [
            'visible' => true, 'order' => 0, 'width' => 150, 'wrap_content' => false,
        ]);
        $perfil->pdf_column_options()->attach($this->opcion_de_articulo('article_final_price')->id, [
            'visible' => true, 'order' => 1, 'width' => 50, 'wrap_content' => false,
        ]);

        return PdfColumnProfile::find($perfil->id);
    }

    /**
     * La opción del catálogo global de columnas de artículo por su resolver.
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
     * El PDF del catálogo armado SIN emitirlo. Los artículos se cargan con el mismo helper que usa
     * `ArticleController@tablePdf` (con `$price_type_id_de_carga` = la lista con la que el controller
     * cargaría las listas de cada artículo).
     *
     * @param \App\Models\PdfColumnProfile $perfil
     * @param int|null                     $price_type_id_de_carga
     * @return string
     */
    protected function pdf_del_catalogo(PdfColumnProfile $perfil, $price_type_id_de_carga = null)
    {
        $articulos = ArticleTablePdfHelper::load_articles_in_order(
            [$this->articulos['a']->id, $this->articulos['b']->id],
            $this->dueno->id,
            $price_type_id_de_carga
        );

        $pdf = new ArticleTablePdf($perfil, $articulos, false);
        $pdf->SetCompression(false);

        return $pdf->Output('S');
    }

    /**
     * Simula el `?price_type_id=` de la URL del PDF.
     *
     * @param int $price_type_id
     * @return void
     */
    protected function pedir_con_lista($price_type_id)
    {
        request()->query->set('price_type_id', (string) $price_type_id);
    }

    /**
     * Afirma que el PDF no imprime NINGUNO de los importes dados (formato "$1.234").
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

    // ── CA4 y CA5 ───────────────────────────────────────────────────────────────────────────

    /**
     * El diseño atado a Mayorista dice "Precio Mayorista" e imprime 1.800; al artículo sin lista
     * Mayorista le deja la celda vacía y NO aparece ni su final_price (605), ni ningún costo, ni
     * los precios de otras listas.
     *
     * @test
     */
    public function el_diseno_mayorista_imprime_el_precio_mayorista_sin_costo_ni_otras_listas()
    {
        $perfil = $this->crear_diseno($this->listas['Mayorista']->id, 'Catálogo Mayorista');

        $pdf = $this->pdf_del_catalogo($perfil, $this->listas['Mayorista']->id);

        $this->assertContains('Precio Mayorista', $this->textos_del_pdf($pdf), 'El encabezado tiene que nombrar la lista.');
        $this->assertPdfContiene('($1.800)', $pdf);
        $this->assertSame(['$1.800'], $this->textos_con_importe($pdf), 'El único importe del PDF es el Mayorista de A: la celda de B queda vacía.');

        $this->assertPdfSinEstosImportes(
            ['$1.210', '$605', '$1.000', '$500', '$1.500', '$2.200', '$700', '$900'],
            $pdf,
            'Costo, final_price o precio de otra lista bajo el rótulo Mayorista.'
        );
    }

    /**
     * El diseño atado a Minorista dice "Precio Minorista" e imprime 2.200 y 900.
     *
     * @test
     */
    public function el_diseno_minorista_imprime_el_precio_minorista()
    {
        $perfil = $this->crear_diseno($this->listas['Minorista']->id, 'Catálogo Minorista');

        $pdf = $this->pdf_del_catalogo($perfil, $this->listas['Minorista']->id);

        $this->assertContains('Precio Minorista', $this->textos_del_pdf($pdf));
        $this->assertPdfContiene('($2.200)', $pdf);
        $this->assertPdfContiene('($900)', $pdf);

        $this->assertPdfSinEstosImportes(
            ['$1.800', '$1.210', '$605', '$1.000', '$500'],
            $pdf,
            'Costo, final_price o precio de otra lista bajo el rótulo Minorista.'
        );
    }

    // ── CA6 ─────────────────────────────────────────────────────────────────────────────────

    /**
     * La lista del diseño manda sobre la de la URL: el diseño Mayorista pedido con la lista
     * Minorista sigue saliendo con 1.800.
     *
     * @test
     */
    public function la_lista_del_diseno_manda_sobre_la_del_pedido()
    {
        $perfil = $this->crear_diseno($this->listas['Mayorista']->id, 'Catálogo Mayorista');

        $this->assertSame(
            $this->listas['Mayorista']->id,
            (int) ArticleTablePdfPriceTypeHelper::effective_price_type_id($perfil, $this->listas['Minorista']->id, $this->dueno),
            'La lista efectiva es la del diseño aunque la URL traiga otra.'
        );

        /** Como el controller: la URL trae Minorista; la carga y el PDF tienen que usar la del diseño. */
        $this->pedir_con_lista($this->listas['Minorista']->id);

        $pdf = $this->pdf_del_catalogo($perfil, $this->listas['Mayorista']->id);

        $this->assertContains('Precio Mayorista', $this->textos_del_pdf($pdf));
        $this->assertPdfContiene('($1.800)', $pdf);
        $this->assertPdfNoContiene('$2.200', $pdf, 'El precio Minorista de la URL no puede ganarle a la lista del diseño.');
    }

    // ── CA7 (regresión) ─────────────────────────────────────────────────────────────────────

    /**
     * Un diseño de antes (sin lista) en un negocio con listas sigue como hoy: encabezado "Precio"
     * sin nombre de lista; con `?price_type_id` imprime el pivot de esa lista y, donde el artículo
     * no la tiene, cae a `articles.final_price` (el comportamiento legado que el plan conserva);
     * sin `?price_type_id` imprime `articles.final_price`.
     *
     * Es una prueba de REGRESIÓN: pasa hoy y tiene que seguir pasando.
     *
     * @test
     */
    public function un_diseno_sin_lista_sigue_como_siempre_con_y_sin_lista_en_el_pedido()
    {
        $perfil = $this->crear_diseno(null, 'Catálogo de siempre');

        /** Con lista en el pedido. */
        $this->pedir_con_lista($this->listas['Mayorista']->id);
        $con_lista = $this->pdf_del_catalogo($perfil, $this->listas['Mayorista']->id);

        $textos = $this->textos_del_pdf($con_lista);
        $this->assertContains('Precio', $textos, 'El encabezado de siempre es "Precio".');
        $this->assertNotContains('Precio Mayorista', $textos, 'Sin lista fija el encabezado no nombra la lista.');
        $this->assertPdfContiene('($1.800)', $con_lista);
        $this->assertPdfContiene('($605)', $con_lista, 'B no tiene Mayorista: hoy cae a su final_price.');

        /** Sin lista en el pedido. */
        request()->query->remove('price_type_id');
        $sin_lista = $this->pdf_del_catalogo($perfil, null);

        $this->assertContains('Precio', $this->textos_del_pdf($sin_lista));
        $this->assertPdfContiene('($1.210)', $sin_lista);
        $this->assertPdfContiene('($605)', $sin_lista);
        $this->assertPdfNoContiene('$1.800', $sin_lista);
    }

    // ── CA8 (regresión) ─────────────────────────────────────────────────────────────────────

    /**
     * Un negocio sin listas imprime el precio final de siempre aunque el diseño tenga guardada una
     * lista de antes: la lista fija sólo vale si el negocio usa listas.
     *
     * @test
     */
    public function un_negocio_sin_listas_imprime_el_precio_final_de_siempre()
    {
        $perfil = $this->crear_diseno($this->listas['Mayorista']->id, 'Catálogo con lista vieja');

        $this->dueno->update(['listas_de_precio' => 0]);
        $this->actingAs($this->dueno->fresh(), 'web');

        $this->assertNull(
            ArticleTablePdfPriceTypeHelper::fixed_price_type($perfil, $this->dueno->fresh()),
            'Sin listas en el negocio no hay lista fija.'
        );

        $pdf = $this->pdf_del_catalogo($perfil, null);

        $textos = $this->textos_del_pdf($pdf);
        $this->assertContains('Precio', $textos);
        $this->assertNotContains('Precio Mayorista', $textos);
        $this->assertPdfContiene('($1.210)', $pdf);
        $this->assertPdfContiene('($605)', $pdf);
        $this->assertPdfNoContiene('$1.800', $pdf);
    }

    /**
     * Regresión pura de un negocio que nunca tuvo listas (diseño sin ninguna lista guardada): no
     * depende de nada nuevo, pasa hoy y tiene que seguir pasando.
     *
     * @test
     */
    public function un_negocio_que_nunca_uso_listas_no_cambia()
    {
        $perfil = $this->crear_diseno(null, 'Catálogo sin listas');

        $this->dueno->update(['listas_de_precio' => 0]);
        $this->actingAs($this->dueno->fresh(), 'web');

        $pdf = $this->pdf_del_catalogo($perfil, null);

        $this->assertContains('Precio', $this->textos_del_pdf($pdf));
        $this->assertPdfContiene('($1.210)', $pdf);
        $this->assertPdfContiene('($605)', $pdf);
        $this->assertPdfSinEstosImportes(['$1.800', '$1.500', '$2.200'], $pdf, 'Un negocio sin listas no imprime precios de lista.');
    }

    // ── CA9 ─────────────────────────────────────────────────────────────────────────────────

    /**
     * Si la lista del diseño se borró, el diseño se comporta como uno sin lista: encabezado "Precio" y
     * el precio por la regla de hoy.
     *
     * @test
     */
    public function una_lista_borrada_deja_el_diseno_como_sin_lista()
    {
        $perfil = $this->crear_diseno($this->listas['Mayorista']->id, 'Catálogo de lista borrada');

        $id_borrado = $this->listas['Mayorista']->id;
        PriceType::where('id', $id_borrado)->delete();

        $this->assertNull(
            ArticleTablePdfPriceTypeHelper::fixed_price_type($perfil->fresh(), $this->dueno),
            'Una lista borrada no es una lista fija.'
        );

        $pdf = $this->pdf_del_catalogo($perfil->fresh(), null);

        $textos = $this->textos_del_pdf($pdf);
        $this->assertContains('Precio', $textos);
        $this->assertNotContains('Precio Mayorista', $textos);
        $this->assertPdfContiene('($1.210)', $pdf);
        $this->assertPdfContiene('($605)', $pdf);
    }
}
