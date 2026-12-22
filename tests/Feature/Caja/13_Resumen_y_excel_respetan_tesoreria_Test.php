<?php

namespace Tests\Feature\Caja;

use App\Models\AperturaCaja;
use App\Models\ResumenCaja;
use App\Models\TurnoCaja;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Misión cajas-permisos-reintento, CA1-CA6: el resumen de caja y el Excel de una apertura respetan
 * «Quiénes la ven en Tesorería» y no cruzan datos entre cuentas.
 *
 * Regla del resumen (plan §2.1): un empleado no administrador ve un resumen sólo si ve TODAS sus
 * cajas; un resumen sin cajas queda visible. Dueño y administrador ven todo lo de su cuenta.
 * Además se cierran dos fugas entre cuentas: ver/borrar el resumen de otro dueño y que `store`
 * tome las cajas sin sucursal ni empleado de TODAS las cuentas.
 *
 * Los textos de los mensajes están copiados del plan (no se leen del código) para que el test
 * fije el contrato.
 *
 * @group caja
 */
class Resumen_y_excel_respetan_tesoreria_Test extends TesoreriaPorSucursalTestCase
{
    /** Mensaje del 404 cuando el resumen no es de la cuenta del actor. */
    const MENSAJE_RESUMEN_INEXISTENTE = 'El resumen de caja no existe en tu cuenta. Actualizá la pantalla.';

    /** Mensaje del 403 cuando el resumen incluye cajas que el empleado no ve en Tesorería. */
    const MENSAJE_RESUMEN_NO_VISIBLE = 'No tenés permiso para ver este resumen de caja: incluye cajas que no ves en Tesorería. Pedile al dueño que te agregue en «Quiénes la ven en Tesorería» de esas cajas.';

    /** Mensaje del 403 de una caja que el empleado no ve (el mismo que usan aperturas y flujo de caja). */
    const MENSAJE_CAJA_NO_VISIBLE = 'No tenés permiso para ver esta caja en Tesorería. Pedile al dueño que te agregue en la caja, en «Quiénes la ven en Tesorería».';

    /** @var \App\Models\ResumenCaja Resumen del dueño con la Caja A. */
    protected $resumen_a;

    /** @var \App\Models\ResumenCaja Resumen del dueño con la Caja B. */
    protected $resumen_b;

    /** @var \App\Models\ResumenCaja Resumen del dueño con las Cajas A y B. */
    protected $resumen_ab;

    /** @var \App\Models\ResumenCaja Resumen del dueño sin cajas (sólo ventas a cuenta corriente). */
    protected $resumen_sin_cajas;

    /** @var \App\Models\ResumenCaja Resumen de OTRO dueño con su caja. */
    protected $resumen_ajeno;

    /** @var \App\Models\TurnoCaja Turno del dueño que cubre todo el día. */
    protected $turno;

    /**
     * Arma los cuatro resúmenes del dueño y el del otro dueño sobre el escenario de Tesorería.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->turno = TurnoCaja::create([
            'name'        => 'Turno dia completo ' . $this->sufijo,
            'hora_inicio' => '00:00:00',
            'hora_fin'    => '23:59:59',
            'user_id'     => $this->owner->id,
        ]);

        $this->resumen_a         = $this->crear_resumen($this->owner->id, [$this->caja_a]);
        $this->resumen_b         = $this->crear_resumen($this->owner->id, [$this->caja_b]);
        $this->resumen_ab        = $this->crear_resumen($this->owner->id, [$this->caja_a, $this->caja_b]);
        $this->resumen_sin_cajas = $this->crear_resumen($this->owner->id, []);
        $this->resumen_ajeno     = $this->crear_resumen($this->otro_dueno->id, [$this->caja_otro_dueno]);
    }

    // ------------------------------------------------------------------
    // CA1-CA3: listado, acceso por id y aislamiento entre cuentas
    // ------------------------------------------------------------------

    /**
     * CA1: el listado muestra a cada empleado sólo los resúmenes cuyas cajas ve todas (y los sin cajas).
     *
     * @test
     * @return void
     */
    public function test_listado_de_resumenes_muestra_solo_los_de_cajas_visibles()
    {
        $hoy = Carbon::today()->format('Y-m-d');
        $url = 'api/resumen-caja/from-date/' . $hoy;

        $this->actuar_como($this->brisa);
        $ids = $this->ids_de($this->getJson($url));
        $this->assertContains($this->resumen_a->id, $ids, 'Brisa ve el resumen de Caja A.');
        $this->assertContains($this->resumen_sin_cajas->id, $ids, 'Brisa ve el resumen sin cajas.');
        $this->assertNotContains($this->resumen_b->id, $ids, 'Brisa NO ve el resumen de Caja B.');
        $this->assertNotContains($this->resumen_ab->id, $ids, 'Brisa NO ve el resumen A+B (no ve la Caja B).');
        $this->assertNotContains($this->resumen_ajeno->id, $ids, 'Nadie ve el resumen de otra cuenta.');

        $this->actuar_como($this->beto);
        $ids = $this->ids_de($this->getJson($url));
        $this->assertContains($this->resumen_b->id, $ids, 'Beto ve el resumen de Caja B.');
        $this->assertContains($this->resumen_sin_cajas->id, $ids, 'Beto ve el resumen sin cajas.');
        $this->assertNotContains($this->resumen_a->id, $ids, 'Beto NO ve el resumen de Caja A.');
        $this->assertNotContains($this->resumen_ab->id, $ids, 'Beto NO ve el resumen A+B (no ve la Caja A).');

        foreach (['dueño' => $this->owner, 'administradora' => $this->admin_empleada] as $quien => $actor) {
            $this->actuar_como($actor);
            $ids = $this->ids_de($this->getJson($url));

            foreach ([$this->resumen_a, $this->resumen_b, $this->resumen_ab, $this->resumen_sin_cajas] as $resumen) {
                $this->assertContains($resumen->id, $ids, 'La ' . $quien . ' ve el resumen ' . $resumen->id . '.');
            }

            $this->assertNotContains($this->resumen_ajeno->id, $ids, 'La ' . $quien . ' no ve el resumen de otra cuenta.');
        }
    }

    /**
     * CA2: ver, editar, borrar y bajar el PDF de un resumen con una caja oculta da 403 sin escribir;
     * con las cajas visibles da 200; el dueño puede todo.
     *
     * @test
     * @return void
     */
    public function test_ver_editar_borrar_y_pdf_de_resumen_con_caja_oculta_da_403()
    {
        $this->actuar_como($this->brisa);

        $response = $this->getJson('api/resumen-caja/' . $this->resumen_b->id);
        $response->assertStatus(403);
        $this->assertSame(self::MENSAJE_RESUMEN_NO_VISIBLE, $response->json('message'), 'GET de un resumen con Caja B.');

        $this->putJson('api/resumen-caja/' . $this->resumen_b->id, ['name' => 'cambiado'])->assertStatus(403);

        $this->deleteJson('api/resumen-caja/' . $this->resumen_b->id)->assertStatus(403);
        $this->assertNotNull(ResumenCaja::find($this->resumen_b->id), 'El DELETE rechazado no borró el resumen.');

        $this->get('resumen-caja/pdf/' . $this->resumen_ab->id)->assertStatus(403);

        // Un resumen con cajas que sí ve se abre normalmente.
        $this->getJson('api/resumen-caja/' . $this->resumen_a->id)->assertStatus(200);

        // El dueño abre y edita el mismo resumen; el DELETE va al final. El PDF del dueño no se prueba:
        // `ResumenCajaPdf` termina con `exit` y cortaría el proceso de PHPUnit (sólo se prueba el rechazo).
        $this->actuar_como($this->owner);
        $this->getJson('api/resumen-caja/' . $this->resumen_b->id)->assertStatus(200);
        $this->putJson('api/resumen-caja/' . $this->resumen_b->id, ['name' => 'cambiado'])->assertStatus(200);
        $this->deleteJson('api/resumen-caja/' . $this->resumen_b->id)->assertStatus(200);
        $this->assertNull(ResumenCaja::find($this->resumen_b->id), 'El dueño sí pudo borrar el resumen.');
    }

    /**
     * CA3: el resumen de otra cuenta da 404 al dueño y no se puede borrar.
     *
     * @test
     * @return void
     */
    public function test_resumen_de_otra_cuenta_da_404_y_no_se_borra()
    {
        $this->actuar_como($this->owner);

        $this->getJson('api/resumen-caja/' . $this->resumen_ajeno->id)->assertStatus(404);

        $response = $this->deleteJson('api/resumen-caja/' . $this->resumen_ajeno->id);
        $response->assertStatus(404);
        $this->assertSame(self::MENSAJE_RESUMEN_INEXISTENTE, $response->json('message'), 'Mensaje del 404.');

        $this->assertNotNull(ResumenCaja::find($this->resumen_ajeno->id), 'El resumen de otra cuenta sigue existiendo.');
    }

    // ------------------------------------------------------------------
    // CA4-CA5: generar un resumen
    // ------------------------------------------------------------------

    /**
     * CA4: Brisa no puede generar el resumen de la sucursal B (Caja B oculta): 403 sin crear nada;
     * el dueño sí lo genera con los totales de la apertura.
     *
     * @test
     * @return void
     */
    public function test_generar_resumen_con_caja_oculta_da_403_y_el_dueno_lo_genera()
    {
        // Caja B pasa a ser la caja del empleado Beto en la sucursal B, con una apertura cerrada hoy.
        $this->caja_b->employee_id = $this->beto->id;
        $this->caja_b->save();
        $this->crear_apertura_cerrada_hoy($this->caja_b, 1000, 4000, 500, 4500);

        $cuerpo = [
            'turno_caja_id' => $this->turno->id,
            'address_id'    => $this->direccion_b->id,
            'employee_id'   => $this->beto->id,
        ];

        $antes = ResumenCaja::count();

        $this->actuar_como($this->brisa);
        $response = $this->postJson('api/resumen-caja', $cuerpo);

        $response->assertStatus(403);
        $this->assertStringContainsString('Caja B', (string) $response->json('message'), 'El mensaje nombra la Caja B.');
        $this->assertSame([(int) $this->caja_b->id], array_map('intval', (array) $response->json('cajas_no_permitidas')), 'cajas_no_permitidas.');
        $this->assertSame($antes, ResumenCaja::count(), 'El 403 no creó ningún resumen.');

        $this->actuar_como($this->owner);
        $response = $this->postJson('api/resumen-caja', $cuerpo);

        $response->assertStatus(201);
        $this->assertEquals(4000, (float) $response->json('model.total_ingresos'));
        $this->assertEquals(500, (float) $response->json('model.total_egresos'));
        $this->assertSame($antes + 1, ResumenCaja::count(), 'El dueño sí generó el resumen.');
    }

    /**
     * CA5: al generar un resumen, las cajas de OTRA cuenta con la misma sucursal y el mismo empleado
     * no entran (hoy `store` busca las cajas sin filtrar por dueño).
     *
     * La tabla `resumen_cajas` no admite `address_id` nulo, así que el pedido lleva sucursal y
     * empleado; la caja del otro dueño comparte ese par (son enteros sin FK) y tiene una apertura
     * cerrada hoy en la franja. El dueño tiene su propia caja con el mismo par, para que el resumen
     * se genere igual una vez corregida la fuga.
     *
     * @test
     * @return void
     */
    public function test_generar_resumen_no_toma_cajas_de_otra_cuenta()
    {
        // Misma sucursal y mismo empleado en la caja del dueño y en la del otro dueño.
        $this->caja_libre->address_id = $this->direccion_a->id;
        $this->caja_libre->employee_id = $this->dani->id;
        $this->caja_libre->save();

        $this->caja_otro_dueno->address_id = $this->direccion_a->id;
        $this->caja_otro_dueno->employee_id = $this->dani->id;
        $this->caja_otro_dueno->save();

        $this->crear_apertura_cerrada_hoy($this->caja_libre, 100, 200, 50, 250);
        $this->crear_apertura_cerrada_hoy($this->caja_otro_dueno, 10, 20, 5, 25);

        $this->actuar_como($this->owner);
        $response = $this->postJson('api/resumen-caja', [
            'turno_caja_id' => $this->turno->id,
            'address_id'    => $this->direccion_a->id,
            'employee_id'   => $this->dani->id,
        ]);

        $response->assertStatus(201);

        $resumen_id = $response->json('model.id');

        $this->assertSame(1, DB::table('caja_caja_resumen')->where('resumen_caja_id', $resumen_id)->where('caja_id', $this->caja_libre->id)->count(), 'Entra la caja del dueño.');
        $this->assertSame(0, DB::table('caja_caja_resumen')->where('resumen_caja_id', $resumen_id)->where('caja_id', $this->caja_otro_dueno->id)->count(), 'No entra la caja de otro dueño.');
    }

    // ------------------------------------------------------------------
    // CA6: Excel de una apertura (ruta web)
    // ------------------------------------------------------------------

    /**
     * CA6: el Excel de una apertura lo baja quien ve la caja; Carla (no la ve) recibe 403 y la
     * apertura de otra cuenta sigue dando 404.
     *
     * @test
     * @return void
     */
    public function test_excel_de_apertura_respeta_tesoreria()
    {
        $url = 'apertura-caja/excel/export/' . $this->caja_a->current_apertura_caja_id;

        $this->actuar_como($this->carla);
        $this->get($url)->assertStatus(403);

        foreach (['Brisa' => $this->brisa, 'dueño' => $this->owner, 'administradora' => $this->admin_empleada] as $quien => $actor) {
            $this->actuar_como($actor);
            $this->assertSame(200, $this->get($url)->getStatusCode(), 'El Excel de la apertura de Caja A lo baja ' . $quien . '.');
        }

        $this->actuar_como($this->brisa);
        $this->get('apertura-caja/excel/export/' . $this->caja_otro_dueno->current_apertura_caja_id)->assertStatus(404);
    }

    // ------------------------------------------------------------------
    // Ayudantes del escenario
    // ------------------------------------------------------------------

    /**
     * Crea un resumen de caja de un dueño con las cajas indicadas (pivote con saldos en 0).
     *
     * @param int $user_id Dueño del resumen.
     * @param \App\Models\Caja[] $cajas Cajas que lo componen.
     * @return \App\Models\ResumenCaja
     */
    protected function crear_resumen($user_id, array $cajas)
    {
        $resumen = ResumenCaja::create([
            'user_id'        => $user_id,
            'address_id'     => $this->direccion_a->id,
            'employee_id'    => $this->owner->id,
            'turno_caja_id'  => $this->turno->id,
            'fecha'          => Carbon::today()->format('Y-m-d'),
            'total_ingresos' => 0,
            'total_egresos'  => 0,
            'saldo_apertura' => 0,
            'saldo_cierre'   => 0,
        ]);

        foreach ($cajas as $caja) {
            $resumen->cajas()->attach($caja->id, [
                'saldo_apertura' => 0,
                'saldo_cierre'   => 0,
                'total_ingresos' => 0,
                'total_egresos'  => 0,
            ]);
        }

        return $resumen;
    }

    /**
     * Crea una apertura de la caja ya cerrada hoy, dentro de la franja de un turno de día completo
     * (00:00:01 a 00:00:30, así entra siempre sin importar la hora a la que corra el test).
     *
     * @param \App\Models\Caja $caja Caja a la que pertenece la apertura.
     * @param float $saldo_apertura
     * @param float $total_ingresos
     * @param float $total_egresos
     * @param float $saldo_cierre
     * @return \App\Models\AperturaCaja
     */
    protected function crear_apertura_cerrada_hoy($caja, $saldo_apertura, $total_ingresos, $total_egresos, $saldo_cierre)
    {
        $apertura = AperturaCaja::create([
            'saldo_apertura'       => $saldo_apertura,
            'saldo_cierre'         => $saldo_cierre,
            'total_ingresos'       => $total_ingresos,
            'total_egresos'        => $total_egresos,
            'apertura_employee_id' => $this->owner->id,
            'caja_id'              => $caja->id,
        ]);

        $hoy = Carbon::today();

        DB::table('apertura_cajas')->where('id', $apertura->id)->update([
            'created_at' => $hoy->copy()->setTime(0, 0, 1),
            'cerrada_at' => $hoy->copy()->setTime(0, 0, 30),
        ]);

        return $apertura;
    }
}
