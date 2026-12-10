<?php

namespace Tests\Feature\VentasEliminadas;

use App\Http\Controllers\Helpers\sale\SaleDeletionReasonHelper;
use App\Models\AfipTicket;
use App\Models\MovimientoCaja;
use App\Models\SaleDeletionReason;
use App\Models\SaleDeletionRecord;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\EscenariosDePlata;
use Tests\EmpresaTestCase;

/**
 * Misión ventas-eliminadas-y-devoluciones — CA1 y CA4 de PLAN.md §6 (lado API).
 *
 * Al eliminar una venta desde la pantalla (`DELETE api/sale/{id}` con `exigir_motivo=1`) el motivo es
 * obligatorio: uno de la lista del negocio o un texto libre. La baja guarda en la venta el motivo y
 * quién la hizo, y deja una fila en `sale_deletion_records`. Lo que ya hacía el endpoint (venta facturada
 * bloqueada, caja cerrada bloqueando, compensar la caja) sigue igual, y sin `exigir_motivo` (asistente,
 * presupuestos, pedidos) la baja funciona como hoy y registra quién y cuándo.
 *
 * Cada test crea sus datos: no depende de motivos ni ventas sembradas en el fixture.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 *
 * @group sales
 */
class Motivo_al_eliminar_venta_Test extends EmpresaTestCase
{
    use EscenariosDePlata;

    /** Texto exacto cuando no hay motivo y la pantalla lo exige. */
    const MENSAJE_SIN_MOTIVO = 'Elegí un motivo o escribí por qué eliminás la venta.';

    /** Texto exacto cuando el motivo mandado ya no existe o es de otro negocio. */
    const MENSAJE_MOTIVO_INEXISTENTE = 'El motivo elegido ya no existe. Elegí otro o escribí el motivo.';

    /** Texto de hoy cuando la venta tiene factura autorizada (no debe cambiar). */
    const MENSAJE_FACTURADA = 'La venta tiene factura autorizada: para anularla, hacé una devolución con nota de crédito.';

    /** @var User Dueño del fixture (usuario autenticado de los tests). */
    protected $dueno;

    /**
     * Carga el dueño del fixture.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();
    }

    /**
     * Libera lo que creó el trait de escenarios antes del rollback de la transacción.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->limpiar_escenarios();

        parent::tearDown();
    }

    /**
     * Siembra los tres motivos por defecto del dueño dado y devuelve el que tiene ese nombre.
     *
     * @param string $nombre
     * @param int|null $user_id Dueño del motivo (por defecto el del fixture).
     * @return \App\Models\SaleDeletionReason
     */
    protected function motivo($nombre, $user_id = null)
    {
        $user_id = is_null($user_id) ? $this->dueno->id : $user_id;

        SaleDeletionReasonHelper::sembrar_motivos_por_defecto($user_id);

        return SaleDeletionReason::where('user_id', $user_id)->where('name', $nombre)->firstOrFail();
    }

    /**
     * Venta de mostrador cobrada en efectivo por el endpoint real, con 2 unidades del artículo del fixture.
     *
     * @param float $monto
     * @return \App\Models\Sale
     */
    protected function venta_cobrada($monto = 2000)
    {
        $articulo = $this->articulo(TestingFerreteriaSeeder::ARTICULO_CENTINELA);

        return $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            $monto,
            ['items' => [[
                'is_article'   => true,
                'id'           => $articulo->id,
                'price_vender' => $monto / 2,
                'amount'       => 2,
            ]]]
        );
    }

    /**
     * Stock total de los artículos, leído de la base.
     *
     * @return float
     */
    protected function stock_total()
    {
        return (float) DB::table('articles')->sum('stock');
    }

    /**
     * Cuerpo con el que la pantalla nueva manda la baja.
     *
     * @param int|null $motivo_id
     * @param string|null $texto
     * @return array
     */
    protected function cuerpo($motivo_id = null, $texto = null)
    {
        return [
            'exigir_motivo'           => 1,
            'sale_deletion_reason_id' => $motivo_id,
            'deletion_reason_text'    => $texto,
        ];
    }

    /**
     * Afirma que la baja fue rechazada sin tocar nada: la venta sigue viva, el stock igual y ningún record.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     * @param \App\Models\Sale $venta
     * @param float $stock_antes
     * @return void
     */
    protected function assert_rechazada_sin_tocar_nada($respuesta, $venta, $stock_antes)
    {
        $this->assertNull(DB::table('sales')->where('id', $venta->id)->value('deleted_at'), 'La venta se eliminó igual.');
        $this->assertEquals($stock_antes, $this->stock_total(), 'El stock cambió en una baja rechazada.');
        $this->assertSame(0, SaleDeletionRecord::where('sale_id', $venta->id)->count(), 'Quedó un record de una baja rechazada.');
        $this->assertNull(DB::table('sales')->where('id', $venta->id)->value('sale_deletion_reason_id'));
    }

    // ---------------------------------------------------------------------------------------------
    // CA1 — el motivo es obligatorio desde la pantalla
    // ---------------------------------------------------------------------------------------------

    /**
     * CA1: con `exigir_motivo` y sin motivo la API rechaza con 422 y no toca nada.
     *
     * @test
     */
    public function sin_motivo_y_exigido_rechaza_con_422_sin_tocar_nada()
    {
        $venta = $this->venta_cobrada();
        $stock_antes = $this->stock_total();

        $respuesta = $this->deleteJson('api/sale/'.$venta->id, ['exigir_motivo' => 1]);

        $respuesta->assertStatus(422);
        $this->assertSame(self::MENSAJE_SIN_MOTIVO, $respuesta->json('message'));
        $this->assertTrue((bool) $respuesta->json('error_motivo_eliminacion'), 'Falta error_motivo_eliminacion = true.');

        $this->assert_rechazada_sin_tocar_nada($respuesta, $venta, $stock_antes);
    }

    /**
     * CA1: un texto de sólo espacios no cuenta como motivo.
     *
     * @test
     */
    public function texto_en_blanco_no_cuenta_como_motivo()
    {
        $venta = $this->venta_cobrada();
        $stock_antes = $this->stock_total();

        $respuesta = $this->deleteJson('api/sale/'.$venta->id, $this->cuerpo(null, "   \t  "));

        $respuesta->assertStatus(422);
        $this->assertSame(self::MENSAJE_SIN_MOTIVO, $respuesta->json('message'));
        $this->assertTrue((bool) $respuesta->json('error_motivo_eliminacion'));

        $this->assert_rechazada_sin_tocar_nada($respuesta, $venta, $stock_antes);
    }

    /**
     * CA1: un motivo de otro dueño o un motivo borrado se rechazan con el mensaje del motivo inexistente.
     *
     * @test
     */
    public function motivo_de_otro_dueno_o_borrado_rechaza()
    {
        $otro_dueno = User::create([
            'name'         => 'Otro dueño motivos',
            'company_name' => 'Otro negocio',
            'email'        => 'motivos-otro-'.uniqid().'@test.local',
            'password'     => Hash::make('x'),
        ]);

        $motivo_ajeno = $this->motivo('Se canceló la venta', $otro_dueno->id);

        $motivo_borrado = $this->motivo('El cliente se arrepintió');
        $motivo_borrado->delete();

        $venta = $this->venta_cobrada();
        $stock_antes = $this->stock_total();

        $con_el_ajeno = $this->deleteJson('api/sale/'.$venta->id, $this->cuerpo($motivo_ajeno->id));
        $con_el_ajeno->assertStatus(422);
        $this->assertSame(self::MENSAJE_MOTIVO_INEXISTENTE, $con_el_ajeno->json('message'));
        $this->assertTrue((bool) $con_el_ajeno->json('error_motivo_eliminacion'));
        $this->assert_rechazada_sin_tocar_nada($con_el_ajeno, $venta, $stock_antes);

        $con_el_borrado = $this->deleteJson('api/sale/'.$venta->id, $this->cuerpo($motivo_borrado->id));
        $con_el_borrado->assertStatus(422);
        $this->assertSame(self::MENSAJE_MOTIVO_INEXISTENTE, $con_el_borrado->json('message'));
        $this->assert_rechazada_sin_tocar_nada($con_el_borrado, $venta, $stock_antes);
    }

    /**
     * CA1: con un motivo de la lista la venta se elimina y queda el motivo, quién y el record.
     *
     * @test
     */
    public function con_motivo_de_la_lista_guarda_id_quien_y_record()
    {
        $motivo = $this->motivo('Se cargó mal');
        $venta = $this->venta_cobrada();

        $this->deleteJson('api/sale/'.$venta->id, $this->cuerpo($motivo->id))->assertStatus(200);

        $fila = DB::table('sales')->where('id', $venta->id)->first();

        $this->assertNotNull($fila->deleted_at, 'La venta no quedó eliminada.');
        $this->assertEquals($motivo->id, $fila->sale_deletion_reason_id);
        $this->assertEquals($this->dueno->id, $fila->deleted_by_user_id);

        $records = SaleDeletionRecord::where('sale_id', $venta->id)->get();

        $this->assertCount(1, $records, 'Tiene que quedar exactamente un record de la baja.');
        $this->assertSame('Se cargó mal', $records[0]->motivo);
        $this->assertEquals($motivo->id, $records[0]->sale_deletion_reason_id);
        $this->assertEquals($this->dueno->id, $records[0]->deleted_by_user_id);
        $this->assertSame($this->dueno->name, $records[0]->deleted_by_name);
        $this->assertNotNull($records[0]->deleted_at);
        $this->assertNull($records[0]->restored_at);
    }

    /**
     * CA1: con "Otro motivo" el texto libre queda en la venta y en el record.
     *
     * @test
     */
    public function con_otro_motivo_guarda_el_texto()
    {
        $venta = $this->venta_cobrada();

        $this->deleteJson('api/sale/'.$venta->id, $this->cuerpo(null, '  Precio equivocado '))->assertStatus(200);

        $fila = DB::table('sales')->where('id', $venta->id)->first();

        $this->assertNotNull($fila->deleted_at);
        $this->assertNull($fila->sale_deletion_reason_id);
        $this->assertSame('Precio equivocado', $fila->deletion_reason_text);
        $this->assertEquals($this->dueno->id, $fila->deleted_by_user_id);

        $record = SaleDeletionRecord::where('sale_id', $venta->id)->first();

        $this->assertNotNull($record, 'Falta el record de la baja.');
        $this->assertSame('Precio equivocado', $record->motivo);
        $this->assertNull($record->sale_deletion_reason_id);
    }

    // ---------------------------------------------------------------------------------------------
    // CA4 — las validaciones de hoy siguen
    // ---------------------------------------------------------------------------------------------

    /**
     * CA4: una venta con factura autorizada sigue bloqueada, con el texto de hoy y sin record.
     *
     * @test
     */
    public function venta_facturada_sigue_bloqueada_sin_record()
    {
        $motivo = $this->motivo('Se cargó mal');
        $venta = $this->venta_cobrada();

        AfipTicket::create([
            'sale_id'       => $venta->id,
            'resultado'     => 'A',
            'cbte_tipo'     => 6,
            'cbte_letra'    => 'B',
            'punto_venta'   => TestingFerreteriaSeeder::PUNTO_VENTA,
            'cbte_numero'   => '140',
            'importe_total' => $venta->total,
            'cae'           => '70123456789012',
        ]);

        $stock_antes = $this->stock_total();

        $respuesta = $this->deleteJson('api/sale/'.$venta->id, $this->cuerpo($motivo->id));

        $respuesta->assertStatus(422);
        $this->assertSame(self::MENSAJE_FACTURADA, $respuesta->json('message'));

        $this->assert_rechazada_sin_tocar_nada($respuesta, $venta, $stock_antes);
    }

    /**
     * CA4: con la caja cerrada la baja sigue rechazada con `error_caja_cerrada` y sin record.
     *
     * @test
     */
    public function caja_cerrada_sigue_bloqueando_sin_record()
    {
        $motivo = $this->motivo('Se cargó mal');
        $venta = $this->venta_cobrada();
        $stock_antes = $this->stock_total();

        $caja = $this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO);
        $this->putJson('api/cerrar-caja/'.$caja->id)->assertStatus(200);

        $respuesta = $this->deleteJson('api/sale/'.$venta->id, $this->cuerpo($motivo->id));

        $respuesta->assertStatus(422);
        $this->assertTrue((bool) $respuesta->json('error_caja_cerrada'), 'Falta la clave error_caja_cerrada = true.');

        $this->assert_rechazada_sin_tocar_nada($respuesta, $venta, $stock_antes);
    }

    /**
     * CA4: eliminar con motivo compensa la caja como hoy: egreso «Eliminación de venta N° X» y neto cero.
     *
     * @test
     */
    public function eliminar_con_motivo_compensa_la_caja_como_hoy()
    {
        $motivo = $this->motivo('Se canceló la venta');
        $venta = $this->venta_cobrada(1000);

        $antes = $this->max_id_movimiento_caja();
        $this->deleteJson('api/sale/'.$venta->id, $this->cuerpo($motivo->id))->assertStatus(200);
        $this->registrar_movimientos_caja_nuevos($antes);

        $compensatorios = MovimientoCaja::where('sale_id', $venta->id)
            ->where('concepto_movimiento_caja_id', MovimientoCaja::CONCEPTO_ELIMINACION_VENTA)
            ->get();

        $this->assertCount(1, $compensatorios, 'Tiene que haber un compensatorio atado a la venta.');
        $this->assertEqualsWithDelta(1000, (float) $compensatorios[0]->egreso, 0.01);
        $this->assertSame('Eliminación de venta N° '.$venta->num, $compensatorios[0]->notas);

        $movimientos = MovimientoCaja::where('sale_id', $venta->id)->get();
        $neto = $movimientos->sum('ingreso') - $movimientos->sum('egreso');
        $this->assertEqualsWithDelta(0, $neto, 0.01, 'El neto de la venta en caja tiene que quedar en cero.');

        $this->assertNotNull(DB::table('sales')->where('id', $venta->id)->value('deleted_at'));
        $this->assertSame(1, SaleDeletionRecord::where('sale_id', $venta->id)->count());
    }

    /**
     * CA4: sin `exigir_motivo` (camino del asistente, masivo, presupuestos) la baja funciona como hoy y
     * registra quién y cuándo, con el motivo en null.
     *
     * @test
     */
    public function sin_exigir_motivo_borra_como_el_asistente_y_registra_quien()
    {
        $venta = $this->venta_cobrada();

        $this->deleteJson('api/sale/'.$venta->id)->assertStatus(200);

        $this->assertNotNull(DB::table('sales')->where('id', $venta->id)->value('deleted_at'));

        $record = SaleDeletionRecord::where('sale_id', $venta->id)->first();

        $this->assertNotNull($record, 'Toda baja deja su record, aunque no tenga motivo.');
        $this->assertNull($record->motivo);
        $this->assertNull($record->sale_deletion_reason_id);
        $this->assertEquals($this->dueno->id, $record->deleted_by_user_id);
        $this->assertSame($this->dueno->name, $record->deleted_by_name);
        $this->assertNotNull($record->deleted_at);
    }
}
