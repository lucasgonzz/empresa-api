<?php

namespace Tests\Feature\PdfNombresExtendidos;

use App\Http\Controllers\Helpers\PdfLinkHelper;
use App\Http\Controllers\Helpers\sale\SalePdfFileNameHelper;
use App\Models\Budget;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 5 — CA15, CA17, CA18, CA19 y CA21: documentos históricos, aislamiento por negocio, la opción previa sola,
 * «ambas apagadas = hoy» y autorización idéntica.
 *
 * El camino «de siempre» de los controladores termina en `exit`: con las dos opciones apagadas no se pide nada por
 * el controlador, se prueba la DECISIÓN (`extended_names_enabled`, `suggested_file_name`) con datos reales y se
 * fija por lectura del fuente que los literales del camino de siempre siguen ahí (la medición por curl del plan
 * §7 la hace el Coordinador).
 *
 * Antes de implementar, estos tests tienen que fallar por la columna inexistente
 * (`Unknown column 'pdf_name_extended_with_client_and_num'`) o por el método inexistente
 * (`SalePdfFileNameHelper::extended_names_enabled`).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group sales
 * @group pdf_nombres_extendidos
 */
class Sin_cambio_y_aislamiento_Test extends PdfNombresExtendidosTestCase
{
    /**
     * CA15 — documentos de 2024 (venta, presupuesto y factura sin columnas de receptor): mismos formatos; el nombre
     * se calcula al abrir, sin datos nuevos.
     *
     * @test
     */
    public function test_documentos_historicos()
    {
        $venta = $this->venta_a_cuenta_corriente($this->cliente_cc());
        $ticket = $this->factura_de($venta, 'B', 27, 1);
        $presupuesto = $this->presupuesto_del_cliente_cc();
        $perfil = $this->perfil_fiscal();

        DB::table('sales')->where('id', $venta->id)->update(['created_at' => '2024-03-04 10:00:00']);
        DB::table('budgets')->where('id', $presupuesto->id)->update(['created_at' => '2024-03-04 10:00:00']);
        DB::table('afip_tickets')->where('id', $ticket->id)->update([
            'created_at'        => '2024-03-04 10:00:00',
            'receptor_doc_type' => null,
            'receptor_name'     => null,
            'receptor_address'  => null,
        ]);

        $this->opcion_extendida(true);

        $this->assert_nombre_del_cliente_cc($this->emitir('sale/pdf/'.$venta->id), $venta);

        $this->assert_nombre(
            $this->emitir('budget/pdf/'.$presupuesto->id.'/1/0'),
            TestingFerreteriaSeeder::CLIENTE_CC.' - Presupuesto '.$presupuesto->num.'.pdf'
        );

        $emitido = $this->sin_red_https(function () use ($venta, $perfil, $ticket) {
            return $this->emitir('sale/pdf/'.$venta->id.'?pdf_column_profile_id='.$perfil->id.'&afip_ticket_id='.$ticket->id);
        });

        $this->assert_nombre($emitido, TestingFerreteriaSeeder::CLIENTE_CC.' - Factura B 00001-00000027.pdf');
    }

    /**
     * CA17 — dueño A con la opción nueva prendida y dueño B apagada: el PDF de A sale con nombre aunque lo abra B con
     * el link `?t=` o un empleado de A; la opción de A no se lee para B ni para un empleado de B.
     *
     * @test
     */
    public function test_aislamiento_entre_negocios_y_empleados()
    {
        $venta = $this->venta_a_cuenta_corriente($this->cliente_cc());
        $presupuesto = $this->presupuesto_del_cliente_cc();

        $dueno_b = $this->crear_otro_dueno();
        $empleado_b = User::create([
            'name'         => 'zz Empleado del otro negocio',
            'email'        => 'zz-empleado-b-nombre-pdf-'.uniqid().'@example.test',
            'password'     => bcrypt('secreto-de-prueba'),
            'owner_id'     => $dueno_b->id,
            'admin_access' => 1,
        ]);

        $this->opcion_extendida(true);
        $this->opcion_extendida(false, $dueno_b->id);

        // La decisión: A sí; B y su empleado, no.
        $this->assertTrue(SalePdfFileNameHelper::extended_names_enabled($this->comercio()->id), 'Dueño A.');
        $this->assertFalse(SalePdfFileNameHelper::extended_names_enabled($dueno_b->id), 'Dueño B.');
        $this->assertFalse(SalePdfFileNameHelper::extended_names_enabled($empleado_b->id), 'Empleado de B: no lee la opción de A.');

        // Un empleado de A abre el PDF de A: manda la opción de su dueño.
        $this->actingAs($this->crear_empleado(), 'web');

        $this->assert_nombre_del_cliente_cc($this->emitir('sale/pdf/'.$venta->id), $venta);

        // B (con su opción apagada) abre el PDF de A con el link con token: manda la opción del dueño del documento.
        $token_venta = PdfLinkHelper::token_para('sale', $venta->id, $this->comercio()->id);
        $token_presupuesto = PdfLinkHelper::token_para('budget', $presupuesto->id, $this->comercio()->id);

        $this->actingAs($dueno_b, 'web');

        $this->assert_nombre_del_cliente_cc($this->emitir('sale/pdf/'.$venta->id.'?t='.$token_venta), $venta);
        $this->assert_nombre(
            $this->emitir('budget/pdf/'.$presupuesto->id.'/1/0?t='.$token_presupuesto),
            TestingFerreteriaSeeder::CLIENTE_CC.' - Presupuesto '.$presupuesto->num.'.pdf'
        );

        // Y al revés: con la opción de A apagada y la de B prendida, el documento de A no se nombra.
        $this->opcion_extendida(false);
        $this->opcion_extendida(true, $dueno_b->id);

        $this->assertFalse(SalePdfFileNameHelper::extended_names_enabled($this->comercio()->id), 'A apagada.');
        $this->assertTrue(SalePdfFileNameHelper::extended_names_enabled($dueno_b->id), 'B prendida.');
        $this->assertTrue(SalePdfFileNameHelper::extended_names_enabled($empleado_b->id), 'Empleado de B: hereda la de B.');
    }

    /**
     * CA18 — Doblep al actualizar (opción previa 1, nueva 0): la decisión nueva da false y `suggested_file_name`
     * sigue como en la misión 70: contado -> null, cuenta corriente -> «… - Venta N.pdf», con factura -> null.
     *
     * @test
     */
    public function test_solo_la_opcion_previa()
    {
        $cuenta = $this->venta_a_cuenta_corriente($this->cliente_cc());
        $contado = $this->venta_de_contado_con_cliente();

        $this->opcion(true);
        $this->opcion_extendida(false);

        $this->assertFalse(SalePdfFileNameHelper::extended_names_enabled($this->comercio()->id), 'La nueva está apagada.');

        $this->assertSame(
            TestingFerreteriaSeeder::CLIENTE_CC.' - Venta '.$cuenta->num.'.pdf',
            SalePdfFileNameHelper::suggested_file_name(Sale::find($cuenta->id), null),
            'Cuenta corriente: igual que la misión 70.'
        );
        $this->assertNull(SalePdfFileNameHelper::suggested_file_name(Sale::find($contado->id), null), 'Contado: de siempre.');
        $this->assertNull(SalePdfFileNameHelper::suggested_file_name(Sale::find($cuenta->id), 123), 'Con factura: de siempre.');
    }

    /**
     * CA19a — ambas opciones apagadas = hoy: la decisión nueva da false para dueño y empleado y
     * `suggested_file_name` da null para venta de cuenta corriente, de contado y con factura; el presupuesto
     * tampoco está habilitado.
     *
     * @test
     */
    public function test_ambas_apagadas_no_cambian_nada()
    {
        $cuenta = $this->venta_a_cuenta_corriente($this->cliente_cc());
        $contado = $this->venta_de_contado_con_cliente();
        $ticket = $this->factura_de($cuenta, 'A', 27, 1);
        $presupuesto = $this->presupuesto_del_cliente_cc();

        $this->opcion(false);
        $this->opcion_extendida(false);

        $this->assertFalse(SalePdfFileNameHelper::extended_names_enabled($this->comercio()->id), 'Dueño.');
        $this->assertFalse(SalePdfFileNameHelper::extended_names_enabled($this->crear_empleado()->id), 'Empleado.');
        $this->assertFalse(SalePdfFileNameHelper::extended_names_enabled(Budget::find($presupuesto->id)->user_id), 'Presupuesto.');

        $this->assertNull(SalePdfFileNameHelper::suggested_file_name(Sale::find($cuenta->id), null), 'Venta a cuenta corriente.');
        $this->assertNull(SalePdfFileNameHelper::suggested_file_name(Sale::find($contado->id), null), 'Venta de contado.');
        $this->assertNull(SalePdfFileNameHelper::suggested_file_name(Sale::find($cuenta->id), $ticket->id), 'Factura.');

        // Control positivo: con la nueva prendida la misma decisión da true (no es un helper que siempre dice no).
        $this->opcion_extendida(true);

        $this->assertTrue(SalePdfFileNameHelper::extended_names_enabled($this->comercio()->id), 'Control positivo.');
    }

    /**
     * CA19b — el camino de siempre sigue literal en los controladores (las inserciones no borran ni cambian las
     * líneas existentes) y el enganche nuevo existe en los dos controladores.
     *
     * @test
     */
    public function test_el_camino_de_siempre_sigue_literal()
    {
        $ventas = file_get_contents(base_path('app/Http/Controllers/SaleController.php'));
        $presupuestos = file_get_contents(base_path('app/Http/Controllers/BudgetController.php'));

        foreach ([
            'new SaleTicketPdf($sale);',
            'new SaleTicketPdf($afip_ticket->sale, $afip_ticket);',
            'new SaleAfipTicketPdf($afip_ticket, $profile_id);',
            '$pdf->emit();',
            'new NewSalePdf($sale, $profile_id, $afip_ticket_id, $origin);',
        ] as $literal) {
            $this->assertTrue(strpos($ventas, $literal) !== false, 'SaleController conserva: '.$literal);
        }

        $this->assertTrue(strpos($presupuestos, 'new BudgetPdf($budget, $with_prices, $with_images);') !== false, 'BudgetController conserva el camino de siempre.');

        // El enganche nuevo: sin él, la opción no hace nada.
        $this->assertTrue(strpos($ventas, 'SalePdfFileNameHelper::extended_names_enabled(') !== false, 'SaleController consulta la opción nueva.');
        $this->assertTrue(strpos($presupuestos, 'SalePdfFileNameHelper::extended_names_enabled(') !== false, 'BudgetController consulta la opción nueva.');
    }

    /**
     * CA21 — con la opción nueva prendida, sin sesión ni `?t=` (y con la sesión de otro negocio sin token) las cinco
     * rutas siguen dando 404 y el seam no recibe nada.
     *
     * @test
     */
    public function test_sin_sesion_ni_token_sigue_404()
    {
        $venta = $this->venta_a_cuenta_corriente($this->cliente_cc());
        $ticket = $this->factura_de($venta, 'A', 27, 1);
        $presupuesto = $this->presupuesto_del_cliente_cc();

        $this->opcion_extendida(true);

        $urls = [
            'sale/pdf/'.$venta->id,
            'sale/sale-ticket-pdf/'.$venta->id,
            'sale/afip-ticket-pdf/'.$ticket->id,
            'sale/afip-ticket-a4-pdf/'.$ticket->id,
            'budget/pdf/'.$presupuesto->id.'/1/0',
        ];

        $this->sin_sesion();

        foreach ($urls as $url) {
            $this->emitido = null;

            $this->get($url)->assertStatus(404);

            $this->assertNull($this->emitido, 'Sin sesión ni token no se emite nada: '.$url);
        }

        // La sesión de OTRO negocio, sin token, tampoco abre nada.
        $otro = $this->crear_otro_dueno();

        $this->actingAs($otro, 'web');

        foreach ($urls as $url) {
            $this->emitido = null;

            $this->get($url)->assertStatus(404);

            $this->assertNull($this->emitido, 'Con la sesión de otro negocio no se emite nada: '.$url);
        }
    }
}
