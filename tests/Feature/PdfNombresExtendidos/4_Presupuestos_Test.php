<?php

namespace Tests\Feature\PdfNombresExtendidos;

use App\Http\Controllers\Helpers\PdfDocument\BudgetPdfDocument;
use App\Http\Controllers\Helpers\PdfDocumentSetupHelper;
use App\Http\Controllers\Pdf\BudgetPdf;
use App\Http\Controllers\Pdf\ProfileDocumentPdf;
use App\Models\Budget;
use App\Models\PdfColumnProfile;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 4 — CA14: presupuestos (`GET budget/pdf/{id}/{with_prices}/{with_images}`). Con la opción NUEVA prendida
 * el PDF sugiere «Cliente - Presupuesto N.pdf» (sin cliente utilizable «Presupuesto N.pdf»; sin número, el nombre
 * de siempre), con el contenido de siempre (`BudgetPdf` clásico o el diseño de `ProfileDocumentPdf`).
 *
 * Antes de implementar, estos tests tienen que fallar por la columna inexistente
 * (`Unknown column 'pdf_name_extended_with_client_and_num'`).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group sales
 * @group pdf_nombres_extendidos
 */
class Presupuestos_Test extends PdfNombresExtendidosTestCase
{
    /**
     * Nombre esperado de un presupuesto del cliente de cuenta corriente del fixture.
     *
     * @param  \App\Models\Budget  $presupuesto
     * @return string
     */
    protected function nombre_del_presupuesto($presupuesto)
    {
        return TestingFerreteriaSeeder::CLIENTE_CC.' - Presupuesto '.$presupuesto->num.'.pdf';
    }

    /**
     * CA14 + CA20 — presupuesto clásico con precios y sin precios, con y sin imágenes (`/1/0`, `/0/0`, `/1/1`): el
     * mismo nombre en los tres y el cuerpo de cada uno es el de `new BudgetPdf(..., false)`; no cambia ninguna fila.
     *
     * @test
     */
    public function test_presupuesto_clasico_con_y_sin_precios()
    {
        $presupuesto = $this->presupuesto_del_cliente_cc();

        $this->opcion_extendida(true);

        $antes = $this->foto_de_las_tablas();

        foreach ([['1', '0'], ['0', '0'], ['1', '1']] as $variante) {
            $esperado = (new BudgetPdf(Budget::find($presupuesto->id), $variante[0], $variante[1], false))->Output('S');

            $emitido = $this->emitir('budget/pdf/'.$presupuesto->id.'/'.$variante[0].'/'.$variante[1]);

            $this->assert_nombre($emitido, $this->nombre_del_presupuesto($presupuesto));
            $this->assert_mismo_cuerpo($esperado, $emitido, 'El contenido del presupuesto /'.$variante[0].'/'.$variante[1].' no cambia.');
        }

        $this->assertSame($antes, $this->foto_de_las_tablas(), 'Abrir el presupuesto no escribe en la base.');
    }

    /**
     * CA14 — presupuesto con diseño (`?pdf_column_profile_id=`): el nombre es el mismo y el cuerpo es el de
     * `ProfileDocumentPdf::try_render`.
     *
     * @test
     */
    public function test_presupuesto_con_diseno()
    {
        $presupuesto = $this->presupuesto_del_cliente_cc();

        // El dueño del fixture no trae los diseños por defecto: se crean acá, dentro de la transacción del test.
        PdfDocumentSetupHelper::apply_for_owner($this->comercio()->id);

        $perfil = PdfColumnProfile::where('user_id', $this->comercio()->id)->where('model_name', 'budget')->where('name', 'Presupuesto')->first();

        $this->assertNotNull($perfil, 'Guarda: el dueño del fixture tiene el diseño «Presupuesto».');

        $this->opcion_extendida(true);

        $con_diseno = ProfileDocumentPdf::try_render(new BudgetPdfDocument(Budget::find($presupuesto->id)), $perfil);

        $this->assertNotNull($con_diseno, 'Guarda: el diseño de la escena se dibuja.');

        $emitido = $this->emitir('budget/pdf/'.$presupuesto->id.'/1/0?pdf_column_profile_id='.$perfil->id);

        $this->assert_nombre($emitido, $this->nombre_del_presupuesto($presupuesto));
        $this->assert_mismo_cuerpo($con_diseno->Output('S'), $emitido, 'El contenido del presupuesto con diseño no cambia.');
    }

    /**
     * CA14 — un presupuesto sin cliente, o con un cliente sin nombre utilizable, sale «Presupuesto N.pdf»; uno sin
     * número (`num` nulo) sale con el nombre de siempre.
     *
     * @test
     */
    public function test_presupuesto_sin_cliente_y_sin_numero()
    {
        $sin_cliente = $this->presupuesto_del_cliente_cc([], false);
        $sin_nombre = $this->presupuesto_del_cliente_cc([], false);
        $sin_numero = $this->presupuesto_del_cliente_cc([], false);

        // `budgets.client_id` no admite null: un cliente inexistente (id 0) es el «presupuesto sin cliente».
        DB::table('budgets')->where('id', $sin_cliente->id)->update(['client_id' => 0]);
        DB::table('clients')->where('id', $sin_nombre->client_id)->update(['name' => '  ///  ']);
        DB::table('budgets')->where('id', $sin_numero->id)->update(['num' => null]);

        $this->opcion_extendida(true);

        $this->assert_nombre($this->emitir('budget/pdf/'.$sin_cliente->id.'/1/0'), 'Presupuesto '.$sin_cliente->num.'.pdf');

        // Los tres presupuestos comparten el cliente de la escena: al dejarlo sin nombre, también el sin número lo pierde.
        $this->assert_nombre($this->emitir('budget/pdf/'.$sin_nombre->id.'/1/0'), 'Presupuesto '.$sin_nombre->num.'.pdf');

        $this->assert_nombre_de_siempre($this->emitir('budget/pdf/'.$sin_numero->id.'/1/0'));
    }
}
