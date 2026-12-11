<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\PedidosCortosIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261211, revisión 1 (K10) — la nota «agregar sin decir a qué» sólo aplica a artículos con cantidades, y no si el propio pedido
 * nombra presupuesto, venta, pedido, stock, precios, cliente, proveedor, categoría o un comprobante.
 *
 * @group chat-ia
 */
class R1_Agregar_sin_contexto_acotado_Test extends TestCase
{
    use DatabaseTransactions;

    /** Una conversación nueva con el pedido y el assistant pendiente; devuelve la nota (o null). */
    protected function nota_para($pedido)
    {
        $dueno = User::create([
            'name' => 'Comercio R1', 'company_name' => 'R1', 'email' => 'r1-' . uniqid() . '@test.local', 'password' => Hash::make('secret'),
        ]);

        $conversation = AiConversation::create(['user_id' => $dueno->id, 'auth_user_id' => $dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return PedidosCortosIaHelper::nota_de_agregar_sin_contexto($conversation, $assistant);
    }

    /**
     * 🔴 Con artículos y cantidades sin decir a qué: hay nota (guardián de que el detector sigue vivo).
     *
     * @test
     */
    public function artículos_con_cantidades_sin_contexto_llevan_la_nota()
    {
        $this->assertNotNull($this->nota_para('Me podés agregar 1/2 de arena y 2 cemento y 2 calero'));
    }

    /**
     * 🔴 Si el pedido nombra a qué agrega, o no son artículos con cantidades, no hay nota.
     *
     * @test
     */
    public function si_el_pedido_nombra_a_que_agrega_no_hay_nota()
    {
        $this->assertNotNull($this->nota_para('Agregame 2 cemento y 1 arena'), 'Primero: el caso que sí lleva nota.');

        foreach ([
            'Agregale 2 cementos al presupuesto 45',
            'Sumale 10 unidades al stock del cemento',
            'Sumale 10% a los precios de Lekons',
            'Agregá un cliente nuevo: Juan Pérez',
        ] as $pedido) {
            $this->assertNull($this->nota_para($pedido), 'Sin nota para: ' . $pedido);
        }
    }
}
