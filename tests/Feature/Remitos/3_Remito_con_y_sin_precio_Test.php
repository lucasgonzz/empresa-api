<?php

namespace Tests\Feature\Remitos;

use App\Http\Controllers\DeliveryNoteController;
use App\Http\Controllers\Helpers\PdfLinkHelper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Remitos y entregas (a3a) - remito con y sin precio.
 *
 * Cubre CA6: el remito guarda `with_prices` (por defecto con precios) y la foto del precio de cada
 * renglon; el total del remito 1 es 6x100 + 5x200 + 2x50 = 1.700; el PDF se sirve al dueño y no
 * a otro comercio.
 *
 * 🔴 EL PDF REAL NO SE PUEDE PEDIR DESDE PHPUNIT: el constructor de las clases Pdf termina en un
 * `exit` que mata el proceso del test (ver `PdfDeVentaPublico/DescargaTestCase`). Por eso el
 * controlador se reemplaza en el contenedor por uno que contesta un PDF fijo: se prueba la ruta
 * real con su middleware real (`descarga.comercio`), hasta la puerta del controlador. Las columnas
 * del PDF las prueba `tests/Unit/Remitos/DeliveryNotePdfColumnsTest`.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Remito_con_y_sin_precio_Test extends RemitosTestCase
{
    /** Lo que contesta el controlador fingido. */
    const PDF_FINGIDO = '%PDF-fingido';

    /**
     * Venta del escenario base y su primer remito (A 6, B 5, C 2).
     *
     * @param array $e
     * @param array $extra  Claves del payload del remito.
     * @return array  [Sale, model del remito]
     */
    protected function venta_con_remito_1($e, $extra = [])
    {
        $venta = $this->venta_por_remitos([
            [$e['a'], 12, 100],
            [$e['b'], 10, 200],
            [$e['c'], 4, 50],
        ], $e['cliente']);

        return [$venta, $this->remito_ok($venta, [[$e['a'], 6], [$e['b'], 5], [$e['c'], 2]], $extra)];
    }

    /**
     * Reemplaza el controlador del PDF por uno que contesta un PDF fijo, sin armar nada.
     *
     * @return void
     */
    protected function fingir_el_controlador_del_pdf()
    {
        $this->assertTrue(class_exists(DeliveryNoteController::class), 'Falta la clase App\\Http\\Controllers\\DeliveryNoteController.');

        $this->app->instance(DeliveryNoteController::class, new class {
            /**
             * @return \Illuminate\Http\Response
             */
            public function pdf()
            {
                return response(Remito_con_y_sin_precio_Test::PDF_FINGIDO, 200)->header('Content-Type', 'application/pdf');
            }
        });
    }

    /**
     * Middleware de la ruta web de PDF de remitos, o null si la ruta no existe.
     *
     * @return array|null
     */
    protected function middleware_de_la_ruta_del_pdf()
    {
        foreach (Route::getRoutes() as $ruta) {

            if ($ruta->uri() === 'delivery-note/pdf/{id}') {
                return $ruta->gatherMiddleware();
            }
        }

        return null;
    }

    /**
     * CA6: por defecto el remito sale con precios y guarda la foto del precio de la venta en cada
     * renglon (total 1.700); con `with_prices` en 0 se guarda con 0.
     *
     * @group remitos
     * @test
     */
    public function test_guarda_with_prices_y_el_pdf_responde()
    {
        $e = $this->escenario_remitos();

        list($venta, $remito) = $this->venta_con_remito_1($e);

        $this->assertNotNull($remito['with_prices'], 'with_prices no puede quedar en null.');
        $this->assertEquals(1, (int) $remito['with_prices'], 'Por defecto el remito va con precios.');

        $precio_por_articulo = [];
        $total = 0.0;

        foreach ($remito['items'] as $renglon) {
            $precio_por_articulo[(int) $renglon['article_id']] = (float) $renglon['price'];
            $total += (float) $renglon['amount'] * (float) $renglon['price'];
        }

        $this->assertEquals([$e['a']->id => 100.0, $e['b']->id => 200.0, $e['c']->id => 50.0], $precio_por_articulo, 'Foto del precio de la venta en cada renglon.');
        $this->assertEquals(1700.0, round($total, 2), 'Total con precio del remito 1: 6x100 + 5x200 + 2x50.');

        /* El mismo remito leido de la base. */
        $en_base = $this->remito_en_base($remito['id']);

        $this->assertNotNull($en_base, 'El remito tiene que existir en delivery_notes.');
        $this->assertEquals(1, (int) $en_base->with_prices);

        /* Con with_prices en 0 se guarda con 0. */
        $sin_precio = $this->remito_ok($venta, [[$e['a'], 1]], ['with_prices' => 0]);

        $this->assertNotNull($sin_precio['with_prices'], 'with_prices en 0 tiene que guardarse como 0 y no como null.');
        $this->assertEquals(0, (int) $sin_precio['with_prices']);
        $this->assertEquals(0, (int) $this->remito_en_base($sin_precio['id'])->with_prices);

        /* El PDF se sirve al dueño con su regla de descarga. */
        $this->assertContains('descarga.comercio:delivery_note,id', (array) $this->middleware_de_la_ruta_del_pdf(), 'La ruta del PDF tiene que pasar por descarga.comercio con el tipo delivery_note.');

        $this->assertEquals(
            [$this->usuario()->id],
            PdfLinkHelper::duenios_del_recurso('delivery_note', $remito['id']),
            'El dueño del recurso delivery_note es el dueño del remito.'
        );

        $this->fingir_el_controlador_del_pdf();

        $respuesta = $this->get('delivery-note/pdf/'.$remito['id']);

        $respuesta->assertStatus(200);

        $this->assertStringContainsString('application/pdf', (string) $respuesta->headers->get('Content-Type'));
        $this->assertEquals(self::PDF_FINGIDO, $respuesta->getContent());
    }

    /**
     * CA6: el remito de otro dueño no se baja: el mismo 404 de "no existe", con la ruta registrada.
     *
     * @group remitos
     * @test
     */
    public function test_otro_duenio_no_baja_el_pdf()
    {
        $e = $this->escenario_remitos();

        list($venta, $remito) = $this->venta_con_remito_1($e);

        $otro_user_id = $this->remitos_otro_duenio();

        $ajeno_id = $this->remitos_sembrar_remito_ajeno($otro_user_id, 1);

        $this->assertNotNull($this->middleware_de_la_ruta_del_pdf(), 'La ruta delivery-note/pdf/{id} tiene que estar registrada (sin ruta, el 404 no prueba nada).');

        $this->assertEquals([$otro_user_id], PdfLinkHelper::duenios_del_recurso('delivery_note', $ajeno_id), 'El dueño del remito ajeno es el otro comercio.');

        $this->fingir_el_controlador_del_pdf();

        /* Control: el propio sale, el ajeno no. */
        $this->get('delivery-note/pdf/'.$remito['id'])->assertStatus(200);

        $ajeno = $this->get('delivery-note/pdf/'.$ajeno_id);

        $this->assertContains($ajeno->getStatusCode(), [403, 404], 'El remito de otro comercio no se sirve.');
        $this->assertNotEquals(self::PDF_FINGIDO, $ajeno->getContent(), 'El cuerpo del PDF no puede salir.');

        /* Un id que no existe da el mismo codigo que el ajeno. */
        $inexistente = DB::table('delivery_notes')->max('id') + 1000;

        $this->assertEquals($ajeno->getStatusCode(), $this->get('delivery-note/pdf/'.$inexistente)->getStatusCode(), 'Ajeno e inexistente dan lo mismo.');
    }
}
