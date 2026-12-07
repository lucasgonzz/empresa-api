<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiMessage;
use App\Models\SupportMessage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261207, cobertura de H10 (media) — el aviso a soporte que no llegó se reenvía solo.
 *
 * 🔴 EL CASO REAL (San Blas, conv. 88, msj 397-398): el asistente le dijo a la persona «tu pedido a soporte se reenvía solo en unos
 * minutos». Es verdad desde hace tiempo: si el admin no contesta, `pedir_ayuda_a_soporte` deja el `SupportMessage` con
 * `synced_to_admin_at` en null y el comando programado `support:retry-pending-syncs` (cada cinco minutos, `Kernel.php`) lo reintenta.
 *
 * ESTE TEST NO ESTÁ EN ROJO A PROPÓSITO: documenta algo que YA EXISTE. El test 97 sólo verifica que el mensaje queda pendiente;
 * acá se corre el comando y se verifica que el pedido llega cuando el admin vuelve, que es lo que el asistente le promete a la
 * persona. Si alguien cambia el comando o la marca de pendiente, este test avisa que la promesa dejó de ser cierta.
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class U263_Reintento_del_aviso_a_soporte_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        // La integración con el admin tiene que estar configurada para que el sync intente el pedido (sin url y client_uuid
        // `sync_message_to_admin` devuelve false sin llamar a nadie, y el test no mediría el reintento sino la falta de config).
        config([
            'services.admin_api.url'             => 'https://admin-u263.test',
            'services.admin_api.client_uuid'     => 'uuid-del-cliente-u263',
            'services.admin_api.inbound_key'     => null,
            'services.admin_api.require_api_key' => false,
        ]);
    }

    /**
     * Una conversación con el pedido a soporte pendiente de resolver.
     *
     * @return array{0: \App\Models\AiConversation, 1: AiMessage}
     */
    protected function conversacion_del_pedido()
    {
        list($conversation, $assistant) = $this->vuelta('Le pedis a lucas que vea este tema');

        return [$conversation, $assistant];
    }

    /**
     * 🔴 (cobertura) Con el admin caído (500) el pedido queda pendiente y la respuesta dice «se reenvía solo»; con el admin
     * arriba (200), `support:retry-pending-syncs` lo manda y deja `synced_to_admin_at` con fecha.
     *
     * @test
     */
    public function test_el_comando_reenvia_el_pedido_que_no_llego()
    {
        // El admin: caído al principio, arriba después. Un solo Http::fake con un interruptor (el primer fake que matchea gana).
        $admin_arriba = false;

        Http::fake(function ($request) use (&$admin_arriba) {
            return Http::response(['ok' => $admin_arriba], $admin_arriba ? 200 : 500);
        });

        list($conversation, $assistant) = $this->conversacion_del_pedido();

        $respuesta = $this->herramienta($conversation, $assistant, 'pedir_ayuda_a_soporte', [
            'detalle' => 'San Blas quiere que le avisen cada mañana qué pedir y a qué proveedor: necesita que lo revisen.',
        ]);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));
        $this->assertFalse($respuesta['llego_a_soporte'], 'Con el admin caído el pedido no llegó.');
        $this->assertStringContainsString('se reenvía solo', $respuesta['nota']);

        $mensaje = SupportMessage::where('support_ticket_id', $respuesta['ticket']['id'])->orderBy('id', 'DESC')->first();

        $this->assertNull($mensaje->synced_to_admin_at, 'Queda pendiente para el reintento.');

        // El comando con el admin todavía caído no lo sincroniza (y no rompe).
        Artisan::call('support:retry-pending-syncs');

        $this->assertNull(SupportMessage::find($mensaje->id)->synced_to_admin_at, 'Con el admin caído sigue pendiente.');

        // El admin vuelve: el comando programado lo reenvía.
        $admin_arriba = true;

        Artisan::call('support:retry-pending-syncs');

        $this->assertNotNull(SupportMessage::find($mensaje->id)->synced_to_admin_at, 'El comando reenvió el pedido cuando el admin volvió.');
    }
}
