<?php

namespace Tests\Unit\SinAnthropic;

use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Fakes\EntornoSinCredenciales;
use Tests\Fakes\HttpFactorySinSalida;
use Tests\Fakes\PedidoHttpRealBloqueado;
use Tests\TestCase;

/**
 * Misión producto-sin-anthropic (8/12/2026), CA4b: la prueba NEGATIVA de egreso.
 *
 * Pedido de Lucas: "que ningún componente de ComercioCity llame a la API de Claude/Anthropic". El freno
 * de internet de los tests (`HttpFactorySinSalida`) ya frenaba lo que NINGÚN `Http::fake()` atiende, pero
 * no un pedido a Anthropic que un fake sí atiende: un test con `Http::fake(['api.anthropic.com/*' => ...])`
 * dejaba pasar al código bajo prueba por el camino de Anthropic sin que nadie se enterara (así corría la
 * suite entera hasta hoy: 72 tests falseaban ese host).
 *
 * Lo que fijan estos tests: un host `anthropic.com` (o `*.anthropic.com`) se frena SIEMPRE, aunque haya un
 * fake —incluso un comodín `*`— que lo atienda; el pedido queda en una lista PROPIA (`anthropic_frenados()`)
 * y el test que lo intentó FALLA en `assertPostConditions()` con el mensaje «El test intentó llamar a
 * Anthropic: …», aunque el código bajo prueba se haya tragado la excepción.
 *
 * Y el entorno base de los tests: `DEEPSEEK_API_KEY` falsa y NO vacía (el camino por defecto es DeepSeek) y
 * `ANTHROPIC_API_KEY` vacía.
 *
 * 🔴 Todos los hosts reales de acá se frenan ANTES de salir (eso es lo que se prueba); los fakes son
 * respuestas inventadas. Un fallo de estas barreras no puede llegar a ningún servidor: el proxy muerto de
 * `phpunit.xml` es la segunda capa.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 */
class FrenoDeEgresoAnthropicTest extends TestCase
{
    /**
     * Estos tests frenan pedidos A PROPÓSITO: se vacían las dos listas antes de la alarma del `TestCase`.
     *
     * @return void
     */
    protected function assertPostConditions(): void
    {
        HttpFactorySinSalida::vaciar();

        parent::assertPostConditions();
    }

    /**
     * No ensuciar el registro de auditoría ni los tests siguientes.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        HttpFactorySinSalida::vaciar();

        parent::tearDown();
    }

    /**
     * Una respuesta de Anthropic inventada: si el freno la deja pasar, el test lo nota.
     *
     * @return \GuzzleHttp\Promise\PromiseInterface
     */
    protected function respuesta_trampa()
    {
        return Http::response([
            'model'   => 'modelo-de-mentira',
            'content' => [['type' => 'text', 'text' => 'Esta respuesta nunca tendría que llegar.']],
            'usage'   => ['input_tokens' => 1, 'output_tokens' => 1],
        ], 200);
    }

    /**
     * Los hosts de Anthropic que se frenan: el de la API, un subdominio y el dominio pelado, en
     * cualquier combinación de mayúsculas y con http o https.
     *
     * @return array<string, array<int, string>>
     */
    public function proveedor_de_hosts_de_anthropic(): array
    {
        return [
            'api'              => ['https://api.anthropic.com/v1/messages'],
            'subdominio'       => ['https://eu.api.anthropic.com/v1/messages'],
            'dominio pelado'   => ['http://anthropic.com/v1/messages'],
            'mayusculas'       => ['https://API.ANTHROPIC.COM/v1/messages'],
            'con puerto'       => ['https://api.anthropic.com:443/v1/messages'],
        ];
    }

    /**
     * @dataProvider proveedor_de_hosts_de_anthropic
     *
     * @param  string  $url
     * @return void
     */
    public function test_un_fake_de_anthropic_no_atiende(string $url): void
    {
        Http::fake(['*anthropic.com/*' => $this->respuesta_trampa()]);

        $frenado = false;

        try {
            Http::post($url, ['model' => 'cualquiera']);
        } catch (PedidoHttpRealBloqueado $e) {
            $frenado = true;
        }

        $this->assertTrue($frenado, 'Un fake que atiende ' . $url . ' no puede responder: el freno tiene que lanzar PedidoHttpRealBloqueado.');
        $this->assertCount(1, HttpFactorySinSalida::anthropic_frenados(), 'El pedido queda en la lista propia de Anthropic.');
        $this->assertStringContainsString('POST ', HttpFactorySinSalida::anthropic_frenados()[0]);
    }

    /**
     * @return void
     */
    public function test_un_fake_comodin_no_atiende_anthropic(): void
    {
        Http::fake(['*' => $this->respuesta_trampa()]);

        $frenado = false;

        try {
            Http::post('https://api.anthropic.com/v1/messages', ['model' => 'cualquiera']);
        } catch (PedidoHttpRealBloqueado $e) {
            $frenado = true;
        }

        $this->assertTrue($frenado, 'El comodín * del fake no puede atender a Anthropic.');
        $this->assertCount(1, HttpFactorySinSalida::anthropic_frenados());
    }

    /**
     * 🔴 El endpoint compatible de DeepSeek lleva "anthropic" en el PATH (`/anthropic/v1/messages`) y es el
     * camino NORMAL de todo el producto: el freno mira el HOST, no el texto de la URL.
     *
     * @return void
     */
    public function test_el_endpoint_compatible_de_deepseek_no_se_frena(): void
    {
        Http::fake(['*' => $this->respuesta_trampa()]);

        $respuesta = Http::post('https://api.deepseek.com/anthropic/v1/messages', ['model' => 'deepseek-flash']);

        $this->assertSame(200, $respuesta->status());
        $this->assertSame([], HttpFactorySinSalida::anthropic_frenados(), 'DeepSeek no es Anthropic aunque su path lo nombre.');
    }

    /**
     * @return void
     */
    public function test_la_alarma_falla_el_test(): void
    {
        Http::fake(['*' => $this->respuesta_trampa()]);

        try {
            Http::post('https://api.anthropic.com/v1/messages', []);
        } catch (PedidoHttpRealBloqueado $e) {
            // El código bajo prueba se tragó la excepción: justo el caso que la alarma tiene que cazar.
        }

        $fallo = null;

        try {
            $this->exigir_que_no_se_haya_llamado_a_anthropic();
        } catch (AssertionFailedError $e) {
            $fallo = $e;
        }

        $this->assertNotNull($fallo, 'Con un pedido frenado a Anthropic la alarma tiene que fallar el test.');
        $this->assertStringContainsString('El test intentó llamar a Anthropic', $fallo->getMessage());
        $this->assertStringContainsString('api.anthropic.com/v1/messages', $fallo->getMessage());

        $this->assertSame([], HttpFactorySinSalida::anthropic_frenados(), 'La alarma vacía su lista: no se le cuenta al test siguiente.');
    }

    /**
     * Sin pedidos a Anthropic la alarma no dice nada.
     *
     * @return void
     */
    public function test_la_alarma_no_falla_sin_pedidos_a_anthropic(): void
    {
        Http::fake(['*' => $this->respuesta_trampa()]);

        Http::post('https://api.deepseek.com/anthropic/v1/messages', []);

        $this->exigir_que_no_se_haya_llamado_a_anthropic();

        $this->assertSame([], HttpFactorySinSalida::anthropic_frenados());
    }

    /**
     * El entorno base de los tests: DeepSeek configurada con una clave FALSA no vacía (es el camino por
     * defecto de todo el producto) y Anthropic sin clave ni configuración.
     *
     * @return void
     */
    public function test_el_entorno_de_tests_tiene_deepseek_falsa_y_anthropic_vacia(): void
    {
        $valores = EntornoSinCredenciales::valores();

        $this->assertArrayHasKey('DEEPSEEK_API_KEY', $valores);
        $this->assertNotSame('', $valores['DEEPSEEK_API_KEY'], 'DEEPSEEK_API_KEY de los tests es falsa pero NO vacía.');
        $this->assertArrayHasKey('ANTHROPIC_API_KEY', $valores);
        $this->assertSame('', $valores['ANTHROPIC_API_KEY'], 'ANTHROPIC_API_KEY de los tests es vacía.');

        $this->assertNotSame('', (string) getenv('DEEPSEEK_API_KEY'));
        $this->assertSame('', (string) getenv('ANTHROPIC_API_KEY'));
        $this->assertNotSame('', (string) config('services.deepseek.api_key'));
        $this->assertNull(config('services.anthropic'), 'El bloque services.anthropic ya no existe.');
    }
}
