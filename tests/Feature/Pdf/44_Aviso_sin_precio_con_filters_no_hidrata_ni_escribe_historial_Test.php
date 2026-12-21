<?php

namespace Tests\Feature\Pdf;

use App\Http\Controllers\Helpers\ArticleTablePdfHelper;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\PdfColumnProfile;
use App\Models\PriceType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\DocumentosParaPdf;
use Tests\EmpresaTestCase;

/**
 * El aviso `article/table-pdf/sin-precio-de-lista` con `filters` (misión soporte-t179-m47, ronda 2)
 * tiene que resolver los ids de los artículos SIN hidratar un modelo por artículo, SIN consultar
 * imágenes y SIN escribir una fila en `filter_histories`, y el total tiene que ser EXACTAMENTE el
 * conjunto de ids que resuelve `ArticleTablePdfHelper::resolve_article_ids` (el que imprime el PDF).
 *
 * Datos ficticios: 12 artículos "Zeta NN" activos del dueño (cuenta con flag apagado + extensión por
 * categoría, lista Mayorista con precio sólo en el primero), uno inactivo, uno en la papelera y uno
 * de otro dueño, que tienen que quedar afuera igual que en el PDF.
 *
 * ROJO hoy: el endpoint pasa por `SearchController::search()` completo (withAll + get + log_action).
 *
 * @group soporte-t179-m47
 */
class Aviso_sin_precio_con_filters_no_hidrata_ni_escribe_historial_Test extends EmpresaTestCase
{
    use DocumentosParaPdf;

    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_dueno_para_pdf(false);

        $this->dueno->update(['listas_de_precio' => 0]);

        $extension = ExtencionEmpresa::where('slug', 'lista_de_precios_por_categoria')->first()
            ?: ExtencionEmpresa::forceCreate(['slug' => 'lista_de_precios_por_categoria', 'name' => 'Precios por categoria']);
        $this->dueno->extencions()->attach($extension->id);

        $this->actingAs($this->dueno->fresh(), 'web');
    }

    /**
     * Filtro de texto sobre el nombre, con el formato de la SPA.
     *
     * @return string JSON listo para la URL.
     */
    protected function filtros_json()
    {
        return json_encode([[
            'key' => 'name', 'type' => 'text', 'que_contenga' => 'Zeta', 'ordenar_de' => null,
            'igual_que' => '', 'en_blanco' => 0, 'no_en_blanco' => 0,
        ]]);
    }

    /**
     * @test
     */
    public function con_filters_el_aviso_no_hidrata_no_consulta_imagenes_ni_escribe_historial()
    {
        $mayorista = PriceType::create(['name' => 'Mayorista', 'user_id' => $this->dueno->id, 'position' => 1]);
        PriceType::create(['name' => 'Minorista', 'user_id' => $this->dueno->id, 'position' => 2]);

        $primero = null;
        for ($i = 1; $i <= 12; $i++) {
            $articulo = $this->crear_articulo('Zeta '.sprintf('%02d', $i), ['status' => 'active']);
            $primero = $primero ?: $articulo;
        }
        $primero->price_types()->attach($mayorista->id, ['final_price' => 100]);

        $this->crear_articulo('Zeta inactivo', ['status' => 'inactive']);
        $this->crear_articulo('Zeta papelera', ['status' => 'active'])->delete();
        Article::create(['name' => 'Zeta ajeno', 'user_id' => $this->crear_dueno('Ajeno')->id, 'status' => 'active']);

        $perfil = PdfColumnProfile::create([
            'user_id' => $this->dueno->id, 'model_name' => 'article', 'name' => 'Catálogo',
            'paper_width_mm' => 210, 'printable_width_mm' => 210, 'margin_mm' => 5, 'columns' => [],
        ]);

        $historial_antes = DB::table('filter_histories')->count();

        $hidratados = 0;
        Event::listen('eloquent.retrieved: '.Article::class, function () use (&$hidratados) {
            $hidratados++;
        });

        $consultas_a_images = 0;
        DB::listen(function ($consulta) use (&$consultas_a_images) {
            if (preg_match('~from\s+`?images`?~i', $consulta->sql)) {
                $consultas_a_images++;
            }
        });

        $respuesta = $this->getJson('api/article/table-pdf/sin-precio-de-lista?pdf_column_profile_id='.$perfil->id
            .'&filters='.urlencode($this->filtros_json()).'&price_type_id='.$mayorista->id);

        $respuesta->assertStatus(200);

        $this->assertSame(0, DB::table('filter_histories')->count() - $historial_antes, 'El aviso no escribe historial de filtrado.');
        $this->assertSame(0, $consultas_a_images, 'El aviso no consulta imágenes.');
        $this->assertSame(0, $hidratados, 'El aviso no hidrata ningún artículo.');

        /* El total es exactamente el conjunto de ids que imprime el PDF (se mide después: esto sí escribe historial). */
        $request = Request::create('/api/article/table-pdf', 'GET', [
            'pdf_column_profile_id' => $perfil->id,
            'filters'               => $this->filtros_json(),
        ]);
        $ids_del_pdf = ArticleTablePdfHelper::resolve_article_ids($request);

        $this->assertCount(12, $ids_del_pdf, 'El PDF imprime los 12 activos del dueño.');
        $this->assertSame(count($ids_del_pdf), $respuesta->json('total'));
        $this->assertSame(11, $respuesta->json('sin_precio'));
        $this->assertSame('Mayorista', $respuesta->json('lista'));
    }
}
