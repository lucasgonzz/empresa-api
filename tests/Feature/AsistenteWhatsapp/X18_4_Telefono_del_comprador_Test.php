<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Http\Controllers\Helpers\asistente_ia\AvisosDelDuenoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\DatosDelCompradorIaHelper;
use App\Models\Article;
use App\Models\Buyer;
use App\Models\OnlineConfiguration;
use App\Models\Order;
use App\Models\OrderStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Misión asistente-diario-20261218, unidad X4-display — TESTS DE ACEPTACIÓN (CA9): el teléfono del comprador se muestra
 * sin el prefijo duplicado.
 *
 * EL CASO REAL (Pesca Mayorista, conversación 140): el comprador quedó guardado como «+549+543407669807» (el prefijo
 * se pegó dos veces) y el aviso del pedido lo mostraba tal cual. Acá sólo se arregla lo que se MUESTRA: la base no se
 * toca (el guardado es de tienda-api).
 *
 * Reloj fijo (RecordatoriosTestCase): viernes 16/10/2026 a las 10:30. Sin red.
 *
 * PHP 7.4: sin match, sin ?->, sin str_contains, sin argumentos nombrados, sin union types.
 */
class X18_4_Telefono_del_comprador_Test extends RecordatoriosTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Sin la fila de configuración de la tienda el aviso queda apagado.
        OnlineConfiguration::create(['user_id' => $this->comercio->id]);

        // El cursor al día: lo que se cree después es un pedido nuevo.
        DB::table('users')->where('id', $this->comercio->id)->update([
            'agente_aviso_pedidos_cursor' => AvisosDelDuenoIaHelper::ultimo_id('orders'),
            'agente_aviso_pedidos_desde'  => '2026-10-16 09:00:00',
        ]);
    }

    /**
     * Un pedido de la tienda con un renglón, de un comprador con ese teléfono.
     *
     * @param  int  $num
     * @param  string  $telefono
     * @return array{0: \App\Models\Order, 1: \App\Models\Buyer}
     */
    protected function pedido_con_telefono($num, $telefono)
    {
        $comprador = Buyer::create([
            'name'    => 'Gastón',
            'surname' => 'Buteler',
            'phone'   => $telefono,
            'email'   => 'gaston-x18-' . $num . '@testing.local',
            'user_id' => $this->comercio->id,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-10-16 10:05:00'));

        $estado = OrderStatus::first();

        $pedido = Order::create([
            'num'             => $num,
            'status'          => 'unconfirmed',
            'deliver'         => 0,
            'buyer_id'        => $comprador->id,
            'order_status_id' => is_null($estado) ? 1 : $estado->id,
            'user_id'         => $this->comercio->id,
            'total'           => 0,
        ]);

        $articulo = Article::create(['name' => 'Anzuelo X18 ' . $num, 'user_id' => $this->comercio->id, 'status' => 'active']);
        $pedido->articles()->attach($articulo->id, ['price' => 100, 'amount' => 1]);

        Carbon::setTestNow(Carbon::parse(self::AHORA));

        return [$pedido->fresh(), $comprador];
    }

    /**
     * El texto del aviso que ofrece recordatorios-pendientes para ese pedido.
     *
     * @param  \App\Models\Order  $pedido
     * @return string
     */
    protected function texto_del_aviso(Order $pedido)
    {
        $respuesta = $this->pendientes();
        $respuesta->assertStatus(200);

        foreach ($respuesta->json('recordatorios') as $item) {

            if (strpos($item['id'], AvisosDelDuenoIaHelper::PREFIJO_PEDIDO . $pedido->id . '-') === 0) {
                return $item['texto'];
            }
        }

        $this->fail('recordatorios-pendientes no ofrece el pedido N° ' . $pedido->num . '.');
    }

    /**
     * 🔴 CA9: «+549+543407669807» sale una sola vez como «+543407669807» en el aviso y en el helper; los teléfonos
     * normales salen tal cual; la base no cambia.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function test_ca9_prefijo_duplicado_se_muestra_una_vez()
    {
        list($pedido, $comprador) = $this->pedido_con_telefono(201, '+549+543407669807');

        $this->assertStringContainsString('Tel. +543407669807 · ', $this->texto_del_aviso($pedido));
        $this->assertStringNotContainsString('+549+', $this->texto_del_aviso($pedido));
        $this->assertSame('+543407669807', DatosDelCompradorIaHelper::telefono($pedido));

        $this->assertSame('+549+543407669807', DB::table('buyers')->where('id', $comprador->id)->value('phone'), 'Sólo se arregla lo que se muestra: la base no cambia.');

        // Los teléfonos normales salen tal cual.
        list($normal, $unused_1) = $this->pedido_con_telefono(202, '3516762999');
        $this->assertSame('3516762999', DatosDelCompradorIaHelper::telefono($normal));

        list($con_prefijo, $unused_2) = $this->pedido_con_telefono(203, '+5493407669807');
        $this->assertSame('+5493407669807', DatosDelCompradorIaHelper::telefono($con_prefijo));
        $this->assertStringContainsString('Tel. +5493407669807 · ', $this->texto_del_aviso($con_prefijo));
    }
}
