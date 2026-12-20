<?php

namespace Tests\Feature\Stock;

use Illuminate\Support\Facades\DB;

/**
 * Misión soporte-t249-m80 — ronda de ajustes: un `ancho_mm` que llega como array
 * (`?ancho_mm[]=1`) tiene que responder 422 (contrato del ancho inválido) y no un aviso/500.
 *
 * IMPORTANTE (PHP 7.4): sin sintaxis de PHP 8.
 *
 * @group stock
 * @group ticket_termico_movimiento
 */
class Ticket_termico_ancho_invalido_Test extends AuditoriaStockTestCase
{
    /**
     * Con la opción encendida, `ancho_mm[]=1` responde 422 con mensaje y sin payload.
     *
     * @test
     */
    public function ancho_mm_como_array_responde_422_sin_payload()
    {
        $origen = $this->sucursal();
        $destino = $this->segunda_sucursal();

        DB::table('users')->where('id', $this->usuario()->id)->update(['deposit_movement_thermal_ticket' => 1]);

        $articulo = $this->crear_articulo('Tornillo hexagonal 8mm', ['bar_code' => '7790001']);

        $this->postJson('api/stock-movement', [
            'model_id'                     => $articulo->id,
            'amount'                       => 10,
            'to_address_id'                => $origen->id,
            'concepto_stock_movement_name' => 'Creacion de deposito',
        ])->assertStatus(201);

        $estado_id = (int) DB::table('deposit_movement_statuses')->whereNull('user_id')->where('name', 'En proceso')->orderBy('id')->value('id');

        $creado = $this->postJson('api/deposit-movement', [
            'from_address_id'            => $origen->id,
            'to_address_id'              => $destino->id,
            'deposit_movement_status_id' => $estado_id,
            'employee_id'                => null,
            'recibido_at'                => null,
            'notes'                      => '',
            'articles'                   => [['id' => $articulo->id, 'pivot' => ['amount' => 1, 'article_variant_id' => null]]],
        ]);
        $creado->assertStatus(201);

        $respuesta = $this->getJson('api/deposit-movement/'.$creado->json('model.id').'/thermal-ticket?ancho_mm[]=1');

        $respuesta->assertStatus(422);
        $this->assertNull($respuesta->json('payload_base64'), 'Un ancho inválido no devuelve contenido.');
    }
}
