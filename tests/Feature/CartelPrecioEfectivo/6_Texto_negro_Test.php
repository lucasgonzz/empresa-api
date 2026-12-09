<?php

namespace Tests\Feature\CartelPrecioEfectivo;

use App\Models\ArticlePdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CA1 a CA7 — opción «texto negro» de la plantilla SUPER OFERTA (misión soporte-t221-m58,
 * ticket 221 de La Martina): con `texto_negro` prendido, el texto que hoy sale en azul marino
 * sale en negro; el precio del recuadro amarillo sigue en rojo y nada más cambia.
 *
 * Cómo se leen los colores: se genera el PDF sin comprimir y FPDF emite cada texto como
 * `q <color> BT <x> <y> Td (<texto>) Tj ET Q`, donde el color es `0.078 0.157 0.549 rg` (azul marino
 * [20,40,140]), `0.863 0.000 0.000 rg` (rojo [220,0,0]) o `0.000 g` (negro). Verificado contra un PDF
 * real antes de escribir los tests.
 *
 * @group cartel_precio_efectivo
 */
class Texto_negro_Test extends CartelPrecioEfectivoTestCase
{
    /** Color de relleno que emite FPDF para el azul marino [20,40,140]. */
    const AZUL = '0.078 0.157 0.549 rg';

    /** Color de relleno que emite FPDF para el rojo [220,0,0]. */
    const ROJO = '0.863 0.000 0.000 rg';

    /** Color de relleno que emite FPDF para el negro [0,0,0]. */
    const NEGRO = '0.000 g';

    /**
     * Color con el que el PDF imprime un texto puntual.
     *
     * @param  string  $pdf    PDF sin comprimir.
     * @param  string  $texto  Texto exacto (sin acentos), tal como sale entre paréntesis.
     * @return string|null  El operador de color (ej. `0.000 g`) o null si el texto no está.
     */
    protected function color_de($pdf, $texto)
    {
        $patron = '#q ([0-9. ]+ (?:rg|g)) BT [0-9. -]+ Td \('.preg_quote($texto, '#').'\) Tj ET Q#';

        return preg_match($patron, $pdf, $coincidencia) ? $coincidencia[1] : null;
    }

    /**
     * Contenido de las páginas del PDF (los streams) con el color de cada texto en azul o negro
     * reemplazado por un marcador común. Sirve para comparar «opción prendida» contra «apagada»
     * ignorando sólo ese color: lo demás (textos, posiciones, recuadro, rojo) tiene que ser igual.
     *
     * @param  string  $pdf
     * @return array
     */
    protected function streams_sin_color_de_texto($pdf)
    {
        preg_match_all('#stream\n(.*?)endstream#s', $pdf, $coincidencias);

        $normalizados = array();
        foreach ($coincidencias[1] as $contenido) {
            $normalizados[] = preg_replace('#^q (?:0\.078 0\.157 0\.549 rg|0\.000 g) BT#m', 'q COLOR BT', $contenido);
        }

        return $normalizados;
    }

    /**
     * Escenario del ticket: regla de efectivo del 5 %, un artículo de $2.499 y la plantilla del cartel.
     *
     * @param  array  $atributos_plantilla
     * @param  bool   $con_regla
     * @return string  El PDF sin comprimir.
     */
    protected function pdf_del_ticket(array $atributos_plantilla, $con_regla = true)
    {
        $dueno = $this->crear_dueno();
        if ($con_regla) {
            $this->crear_regla($dueno, $this->crear_metodo('Efectivo'), 5);
        }
        $articulo_id = $this->crear_articulo($dueno);
        $plantilla = $this->crear_plantilla($dueno, $atributos_plantilla);

        return $this->pdf_plano($plantilla, array($articulo_id), $dueno);
    }

    /** @test */
    public function test_ca1_la_columna_existe_y_la_plantilla_sin_el_campo_queda_apagada()
    {
        $this->assertTrue(Schema::hasColumn('article_pdfs', 'texto_negro'));

        $dueno = $this->crear_dueno();
        /* Plantilla creada "antes de la migración": insert sin mencionar la columna. */
        $id = DB::table('article_pdfs')->insertGetId(array(
            'user_id' => $dueno->id,
            'nombre'  => 'zz Vieja',
        ));

        $valor = ArticlePdf::find($id)->texto_negro;
        $this->assertNotNull($valor);
        $this->assertFalse((bool) $valor);
    }

    /** @test */
    public function test_ca2_crear_con_la_opcion_la_guarda_y_sin_ella_queda_apagada()
    {
        $dueno = $this->crear_dueno();
        $this->actingAs($dueno, 'web');

        $con = $this->postJson('api/article-pdf', array('nombre' => 'zz Negro', 'texto_negro' => true));
        $con->assertStatus(201);
        $this->assertTrue((bool) ArticlePdf::find($con->json('model.id'))->texto_negro);

        $sin = $this->postJson('api/article-pdf', array('nombre' => 'zz Azul'));
        $sin->assertStatus(201);
        $this->assertFalse((bool) ArticlePdf::find($sin->json('model.id'))->texto_negro);
    }

    /** @test */
    public function test_ca2_update_false_la_apaga_y_sin_el_campo_no_la_toca()
    {
        $dueno = $this->crear_dueno();
        $plantilla = $this->crear_plantilla($dueno, array('texto_negro' => 1));
        $this->actingAs($dueno, 'web');

        /* Un SPA viejo en caché no manda el campo: no puede apagar una opción prendida. */
        $this->putJson('api/article-pdf/'.$plantilla->id, array('nombre' => 'zz Renombrada'))->assertStatus(200);
        $this->assertTrue((bool) ArticlePdf::find($plantilla->id)->texto_negro);

        /* Mandándolo en false, sí se apaga. */
        $this->putJson('api/article-pdf/'.$plantilla->id, array('nombre' => 'zz Renombrada', 'texto_negro' => false))->assertStatus(200);
        $this->assertFalse((bool) ArticlePdf::find($plantilla->id)->texto_negro);

        /* Y mandándolo en true, se prende. */
        $this->putJson('api/article-pdf/'.$plantilla->id, array('nombre' => 'zz Renombrada', 'texto_negro' => true))->assertStatus(200);
        $this->assertTrue((bool) ArticlePdf::find($plantilla->id)->texto_negro);
    }

    /** @test */
    public function test_ca3_opcion_apagada_imprime_en_azul_marino_con_los_mismos_importes()
    {
        $pdf = $this->pdf_del_ticket(array('mostrar_precio_efectivo' => 1));

        $this->assertStringContainsString(self::AZUL, $pdf);
        $this->assertSame(self::AZUL, $this->color_de($pdf, 'SUPER OFERTA'));
        $this->assertSame(self::AZUL, $this->color_de($pdf, 'zz Yerba Mate Playadito 1 kg'));
        $this->assertSame(self::AZUL, $this->color_de($pdf, '$2.499'));
        $this->assertSame(self::AZUL, $this->color_de($pdf, 'PAGANDO EN EFECTIVO'));
        $this->assertSame(self::ROJO, $this->color_de($pdf, '$2.374'));
    }

    /** @test */
    public function test_ca4_opcion_prendida_pasa_a_negro_los_textos_azules_y_conserva_el_rojo_del_recuadro()
    {
        $pdf = $this->pdf_del_ticket(array('mostrar_precio_efectivo' => 1, 'texto_negro' => 1));

        /* Ya no queda ningún azul marino en el contenido. */
        $this->assertStringNotContainsString(self::AZUL, $pdf);

        /* Todo lo que era azul sale en negro. */
        $this->assertSame(self::NEGRO, $this->color_de($pdf, 'SUPER OFERTA'));
        $this->assertSame(self::NEGRO, $this->color_de($pdf, 'zz Yerba Mate Playadito 1 kg'));
        $this->assertSame(self::NEGRO, $this->color_de($pdf, '$2.499'));
        $this->assertSame(self::NEGRO, $this->color_de($pdf, 'PAGANDO EN EFECTIVO'));
        $this->assertSame(self::NEGRO, $this->color_de($pdf, 'O TRANSFERENCIA'));
        $this->assertSame(self::NEGRO, $this->color_de($pdf, 'OFERTA HASTA AGOTAR STOCK'));

        /* El precio del recuadro sigue en rojo, con recuadro amarillo y borde rojo. */
        $this->assertSame(self::ROJO, $this->color_de($pdf, '$2.374'));
        $this->assertStringContainsString("1.000 0.902 0.000 rg\n", $pdf);
        $this->assertStringContainsString("0.863 0.000 0.000 RG\n", $pdf);

        /* Mismos importes y textos de siempre. */
        $this->assertStringContainsString('$2.499', $pdf);
        $this->assertStringContainsString('$2.374', $pdf);
        $this->assertStringContainsString('O TRANSFERENCIA', $pdf);
        $this->assertStringContainsString('7790086438158', $pdf);
        $this->assertStringNotContainsString('Precio sin impuestos', $pdf);
        $this->assertStringNotContainsString('Precio anterior', $pdf);
    }

    /** @test */
    public function test_ca5_con_ambas_opciones_el_pdf_difiere_solo_en_el_color_del_texto()
    {
        $apagado = $this->pdf_del_ticket(array('mostrar_precio_efectivo' => 1));
        $prendido = $this->pdf_del_ticket(array('mostrar_precio_efectivo' => 1, 'texto_negro' => 1));

        $this->assertNotSame($apagado, $prendido);
        $this->assertSame(
            $this->streams_sin_color_de_texto($apagado),
            $this->streams_sin_color_de_texto($prendido)
        );
    }

    /** @test */
    public function test_ca6_sin_recuadro_de_efectivo_el_texto_tambien_sale_negro()
    {
        /* Flag de efectivo prendido pero sin ninguna regla: no hay recuadro. */
        $pdf = $this->pdf_del_ticket(array('mostrar_precio_efectivo' => 1, 'texto_negro' => 1), false);

        $this->assertStringNotContainsString('PAGANDO EN EFECTIVO', $pdf);
        $this->assertStringNotContainsString(self::AZUL, $pdf);
        $this->assertSame(self::NEGRO, $this->color_de($pdf, 'SUPER OFERTA'));
        $this->assertSame(self::NEGRO, $this->color_de($pdf, 'zz Yerba Mate Playadito 1 kg'));
        $this->assertSame(self::NEGRO, $this->color_de($pdf, '$2.499'));
        $this->assertSame(self::NEGRO, $this->color_de($pdf, 'OFERTA HASTA AGOTAR STOCK'));
    }

    /** @test */
    public function test_ca7_con_el_formato_de_efectivo_apagado_el_pdf_es_identico_con_la_opcion_prendida_o_apagada()
    {
        /*
         * Sin `mostrar_precio_efectivo` el cartel es el de siempre, que ya imprime en negro: la opción
         * nueva no puede cambiarle nada. Se compara el contenido completo, sin normalizar colores.
         */
        $apagado = $this->pdf_del_ticket(array());
        $prendido = $this->pdf_del_ticket(array('texto_negro' => 1));

        $this->assertStringNotContainsString(self::AZUL, $apagado);
        /* El cartel de siempre no fija color de texto: FPDF imprime el título sin `q <color> ... Q`. */
        $this->assertStringContainsString('Td (SUPER OFERTA) Tj ET', $apagado);
        $this->assertNull($this->color_de($apagado, 'SUPER OFERTA'));

        preg_match_all('#stream\n(.*?)endstream#s', $apagado, $streams_apagado);
        preg_match_all('#stream\n(.*?)endstream#s', $prendido, $streams_prendido);
        $this->assertNotEmpty($streams_apagado[1]);
        $this->assertSame($streams_apagado[1], $streams_prendido[1]);
    }
}
