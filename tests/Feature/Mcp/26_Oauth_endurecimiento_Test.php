<?php

namespace Tests\Feature\Mcp;

use App\Http\Controllers\Helpers\SistemaBloqueadoHelper;
use Illuminate\Support\Facades\DB;

/**
 * Misión mcp-chatgpt-oauth, ronda 2 — ENDURECIMIENTO del OAuth del MCP (tests nuevos, no tocan los de aceptación).
 *
 *  1. El límite de intentos del consentimiento cuenta a la MISMA persona aunque el documento llegue con variantes que la base
 *     (collation unicode_ci) trata como iguales: dígitos de ancho completo, espacio no separable, puntos o espacios.
 *  2. Un motivo TRANSITORIO al renovar (sistema bloqueado, actualización, prueba vencida) no consume el refresh ni revoca la
 *     familia: 503 `temporarily_unavailable` con `Retry-After`, y reintentando después anda. Un motivo permanente sigue revocando.
 *  3. Desconectar limpia también `ultimo_uso_at`, y la ficha sólo cuenta como conectados los tokens de la dirección actual.
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 *
 * @group mcp
 */
class Oauth_endurecimiento_Test extends McpOauthTestCase
{
    /**
     * 1: cinco intentos fallidos con variantes del mismo documento comparten contador; el sexto, con otra variante, queda
     * bloqueado (429) y no emite código ni siquiera con la contraseña correcta.
     *
     * @test
     */
    public function test_variantes_del_documento_comparten_el_limite_de_intentos()
    {
        $cliente = $this->registrar_cliente();
        $pedido = $this->pedido($cliente, $this->pkce()['challenge']);

        $variantes = [
            self::DOC_DUENO,
            "\u{FF19}\u{FF10}\u{FF11}\u{FF11}\u{FF11}\u{FF12}\u{FF12}\u{FF12}",  // dígitos de ancho completo
            self::DOC_DUENO . "\u{00A0}",                                         // espacio no separable al final
            ' ' . self::DOC_DUENO . ' ',
            '90.111.222',
        ];

        $enviar = function ($documento, $clave) use ($pedido) {
            return $this->withSession(['_token' => 'token-csrf-de-prueba'])->post('mcp/oauth/authorize', array_merge($pedido, [
                '_token'     => 'token-csrf-de-prueba',
                'doc_number' => $documento,
                'password'   => $clave,
                'decision'   => 'permitir',
            ]));
        };

        foreach ($variantes as $documento) {

            $enviar($documento, 'contraseña-equivocada')->assertStatus(422);
        }

        $sexto = $enviar("\u{FF19}0111222 ", self::CLAVE);

        $sexto->assertStatus(429);
        $sexto->assertHeaderMissing('Location');
        $this->assertSame(0, $this->filas('mcp_oauth_codes', ['user_id' => $this->dueno->id]));
    }
}
