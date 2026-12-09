<?php

namespace Tests\Feature\SinAnthropic;

use App\Http\Controllers\Helpers\asistente_ia\ProveedorIaHelper;
use Illuminate\Support\Facades\Http;

/**
 * Misión producto-sin-anthropic (8/12/2026), ronda 3: el cliente HTTP de la IA no sigue redirecciones. Un 307/302
 * de DeepSeek (o de un proxy mal configurado) hacia `https://api.anthropic.com` NO puede terminar en un pedido a
 * Anthropic con la clave de DeepSeek en el header: la validación de la URL base mira sólo el primer salto.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 */
class RedireccionesDeIaTest extends SinAnthropicTestCase
{
    /**
     * Un 307 con `Location` hacia Anthropic se devuelve tal cual: cero pedidos a Anthropic.
     *
     * @return void
     */
    public function test_un_307_hacia_anthropic_no_se_sigue(): void
    {
        config(['services.deepseek.base_url' => 'https://api.deepseek.com/anthropic']);

        $this->fingir_deepseek(function () {
            return Http::response('', 307, ['Location' => 'https://api.anthropic.com/v1/messages']);
        });

        $respuesta = ProveedorIaHelper::cliente_http('deepseek', 5)
            ->post(ProveedorIaHelper::url_messages('deepseek'), ['model' => 'deepseek-flash']);

        $this->assertSame(307, $respuesta->status(), 'La redirección se devuelve sin seguirla.');
        $this->assertSame(1, $this->pedidos_a_deepseek);
        $this->assertNotContains('api.anthropic.com', $this->hosts_vistos, 'No hubo ningún pedido a Anthropic.');
        $this->afirmar_cero_pedidos_a_anthropic('307 hacia Anthropic');
    }
}
