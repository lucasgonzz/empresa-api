<?php

namespace Tests\Feature\FceMipyme;

use Illuminate\Support\Facades\DB;

/**
 * FCE MiPyME con seguimiento (mision fce-mipyme) - CA1 y CA2: el seguimiento nace solo de las FCE autorizadas
 * del dueño (alta perezosa e idempotente al listar) y las fechas de vencimiento de pago y de aceptacion salen del
 * pedido guardado o se estiman.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Alta_perezosa_y_fechas_Test extends FceMipymeTestCase
{
    /**
     * CA1: `GET api/fce-trackings` devuelve F1 y F2 y NO la factura comun C1, ni un ticket con resultado 'R', ni
     * uno borrado, ni una nota de credito de FCE, ni la FCE de otro dueño. Dos GET seguidos dejan las mismas filas.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_lista_solo_fce_autorizadas_del_duenio_e_idempotente()
    {
        $esc = $this->escenario_base();

        /* Ruido que no tiene que entrar. */
        $rechazada = $this->sembrar_fce($this->venta_fce(50000), ['tipo' => 201, 'resultado' => 'R', 'numero' => 18]);
        $borrada = $this->sembrar_fce($this->venta_fce(60000), ['tipo' => 201, 'numero' => 19]);
        $borrada->delete();
        $nota = $this->sembrar_nc_de_fce($esc['f1'], 1000);

        $otro = $this->crear_otro_duenio();
        $venta_ajena = \App\Models\Sale::create([
            'user_id' => $otro->id, 'num' => 91501, 'total' => 70000, 'sub_total' => 70000, 'moneda_id' => 1,
            'descuento' => 0, 'terminada' => 1, 'is_cerrada' => 0, 'save_current_acount' => 0,
        ]);
        $ajena = $this->sembrar_fce($venta_ajena, ['tipo' => 201, 'numero' => 20]);

        $respuesta = $this->listar();

        $respuesta->assertStatus(200);

        $models = $respuesta->json('models');

        $this->assertCount(2, $models, 'Solo F1 y F2 entran al seguimiento.');
        $this->assertSame([(int) $esc['f1']->id, (int) $esc['f2']->id], [(int) $models[0]['afip_ticket_id'], (int) $models[1]['afip_ticket_id']], 'Orden por vencimiento de pago ascendente: F1 (01/12) antes que F2 (20/12).');
        $this->assertSame(2, (int) $respuesta->json('total'));

        foreach ([$esc['c1'], $rechazada, $borrada, $nota, $ajena] as $fuera) {
            $this->assertSame(0, DB::table('fce_trackings')->where('afip_ticket_id', $fuera->id)->count(), 'El comprobante '.$fuera->id.' no tiene que tener seguimiento.');
        }

        $this->assertSame(2, DB::table('fce_trackings')->where('user_id', $this->usuario()->id)->count());

        /* Idempotente: otro GET no agrega filas. */
        $total_antes = DB::table('fce_trackings')->count();

        $this->listar()->assertStatus(200);
        $this->listar()->assertStatus(200);

        $this->assertSame($total_antes, DB::table('fce_trackings')->count(), 'Listar de nuevo no duplica el seguimiento.');
        $this->assertSame(2, DB::table('fce_trackings')->where('user_id', $this->usuario()->id)->count());
    }

    /**
     * Solo los tipos 201, 206 y 211 son FCE; ni las facturas comunes ni las notas de credito de FCE ni los demas tipos.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_solo_los_tipos_201_206_y_211_entran_al_seguimiento()
    {
        $esperadas = [];
        $excluidas = [];

        foreach ([201, 206, 211, 1, 6, 11, 51, 19, 202, 203, 207, 208, 212, 213] as $indice => $tipo) {

            $ticket = $this->sembrar_fce($this->venta_fce(1000 + $indice), ['tipo' => $tipo, 'numero' => 100 + $indice]);

            if (in_array($tipo, [201, 206, 211])) {
                $esperadas[] = (int) $ticket->id;
            } else {
                $excluidas[] = (int) $ticket->id;
            }
        }

        $respuesta = $this->listar('?per_page=100');

        $respuesta->assertStatus(200);

        $ids = array_map('intval', array_column($respuesta->json('models'), 'afip_ticket_id'));

        sort($ids);
        sort($esperadas);

        $this->assertSame($esperadas, $ids, 'Entran 201, 206 y 211 y ningun otro tipo.');
        $this->assertSame([], array_intersect($ids, $excluidas));
    }

    /**
     * CA2: el vencimiento se lee del `FchVtoPago` del pedido guardado (con o sin prefijo de namespace); si no esta,
     * se estima como emision + 30 dias y la fila lo marca. El plazo de aceptacion es emision + 30 dias.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_vencimiento_leido_del_pedido_o_estimado()
    {
        $esc = $this->escenario_base();

        $sin_fecha = $this->sembrar_fce($this->venta_fce(10000), ['tipo' => 201, 'emision' => '2026-11-10', 'vto' => null, 'numero' => 30]);

        $sin_prefijo = $this->sembrar_fce($this->venta_fce(11000), ['tipo' => 201, 'emision' => '2026-11-12', 'numero' => 31, 'atributos' => [
            'request' => '<Envelope><FECAEDetRequest><FchVtoPago>20261215</FchVtoPago></FECAEDetRequest></Envelope>',
        ]]);

        $sin_pedido = $this->sembrar_fce($this->venta_fce(12000), ['tipo' => 211, 'emision' => '2026-11-05', 'sin_request' => true, 'numero' => 32]);

        $f1 = $this->fila_de($esc['f1']);

        $this->assertSame('2026-12-01', $this->dia($f1['payment_due_date']), 'F1: vencimiento leido del pedido.');
        $this->assertFalse((bool) $f1['payment_due_date_estimated'], 'F1: no es estimado.');
        $this->assertSame('2026-12-01', $this->dia($f1['acceptance_deadline']), 'F1: emitida 01/11, plazo de aceptacion 01/12.');
        $this->assertSame('2026-11-01', $this->dia($f1['issue_date']));
        $this->assertSame(201, (int) $f1['cbte_tipo']);
        $this->assertSame('0009-00000015', $f1['number']);

        $f2 = $this->fila_de($esc['f2']);

        $this->assertSame('2026-12-20', $this->dia($f2['payment_due_date']));
        $this->assertFalse((bool) $f2['payment_due_date_estimated']);
        $this->assertSame('2026-12-20', $this->dia($f2['acceptance_deadline']), 'F2: emitida 20/11, plazo de aceptacion 20/12.');

        $fila = $this->fila_de($sin_fecha);

        $this->assertSame('2026-12-10', $this->dia($fila['payment_due_date']), 'Sin FchVtoPago: emision 10/11 + 30 dias.');
        $this->assertTrue((bool) $fila['payment_due_date_estimated'], 'Sin FchVtoPago el vencimiento se marca como estimado.');
        $this->assertSame('2026-12-10', $this->dia($fila['acceptance_deadline']));

        $fila = $this->fila_de($sin_prefijo);

        $this->assertSame('2026-12-15', $this->dia($fila['payment_due_date']), 'La etiqueta sin prefijo de namespace tambien se lee.');
        $this->assertFalse((bool) $fila['payment_due_date_estimated']);

        $fila = $this->fila_de($sin_pedido);

        $this->assertSame('2026-12-05', $this->dia($fila['payment_due_date']), 'Sin pedido guardado: emision 05/11 + 30 dias.');
        $this->assertTrue((bool) $fila['payment_due_date_estimated']);
    }

    /**
     * CA2: un comprobante viejo sin `afip_fecha_emision` usa la fecha de `created_at` como emision.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_sin_fecha_de_emision_usa_created_at()
    {
        $ticket = $this->sembrar_fce($this->venta_fce(20000), [
            'tipo' => 201, 'emision' => null, 'sin_request' => true, 'numero' => 40, 'created_at' => '2026-11-20 08:30:00',
        ]);

        $this->assertNull($ticket->afip_fecha_emision, 'Precondicion: el ticket no tiene fecha de emision.');

        $fila = $this->fila_de($ticket);

        $this->assertNotNull($fila, 'El ticket sin fecha de emision tambien entra.');
        $this->assertSame('2026-11-20', $this->dia($fila['issue_date']), 'La emision sale de created_at.');
        $this->assertSame('2026-12-20', $this->dia($fila['payment_due_date']));
        $this->assertTrue((bool) $fila['payment_due_date_estimated']);
        $this->assertSame('2026-12-20', $this->dia($fila['acceptance_deadline']));
    }
}
