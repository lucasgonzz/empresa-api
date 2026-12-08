<?php

namespace Tests\Unit\SinAnthropic;

use App\Exceptions\BaseUrlDeIaInvalidaException;
use App\Http\Controllers\Helpers\asistente_ia\ProveedorIaHelper;
use Illuminate\Http\Client\ConnectionException;
use Tests\TestCase;

/**
 * Misión producto-sin-anthropic (8/12/2026), ronda 2: la URL base de la IA (`DEEPSEEK_BASE_URL`) es configurable y no
 * puede apuntar a Anthropic, ni escrita de formas raras (mayúsculas, puerto, userinfo, esquema relativo, punto final,
 * codificada). La validación mira el HOST parseado, no el texto.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 */
class BaseUrlDeIaTest extends TestCase
{
    /**
     * Bases que apuntan a Anthropic y se tienen que rechazar.
     *
     * @return array<string, array>
     */
    public function proveedor_de_bases_rechazadas(): array
    {
        return [
            'host directo'                 => ['https://api.anthropic.com'],
            'dominio raiz'                 => ['https://anthropic.com'],
            'subdominio con path'          => ['https://api.anthropic.com/v1'],
            'mayusculas y puerto'          => ['https://API.Anthropic.com:443/'],
            'userinfo engañoso'            => ['https://api.deepseek.com@api.anthropic.com'],
            'userinfo con clave'           => ['https://usuario:clave@api.anthropic.com/x'],
            'http sin tls'                 => ['http://api.anthropic.com'],
            'esquema relativo'             => ['//api.anthropic.com/anthropic'],
            'sin esquema'                  => ['api.anthropic.com/anthropic'],
            'punto final del host'         => ['https://api.anthropic.com./'],
            'host codificado'              => ['https://api%2eanthropic.com'],
            'espacios alrededor'           => ['  https://api.anthropic.com  '],
            'subdominio profundo'          => ['https://a.b.anthropic.com'],
            'barra invertida'              => ['https://api.deepseek.com\\@api.anthropic.com'],
            // Ronda 3: lista estricta (^https?:// + host ASCII). Estas formas las ve distinto parse_url y cURL.
            'sin esquema ni path'          => ['api.anthropic.com'],
            'una sola barra https'         => ['https:/api.anthropic.com'],
            'una sola barra http con path' => ['http:/api.anthropic.com/anthropic'],
            'punto ideografico U+3002'     => ["https://api.anthropic\u{3002}com"],
            'punto de ancho completo'      => ["https://api.anthropic\u{FF0E}com"],
            'esquema en mayusculas 1 barra' => ['HTTPS:/api.anthropic.com'],
            'esquema distinto de http'     => ['ftp://api.deepseek.com'],
            'byte no ascii en el path'     => ["https://api.deepseek.com/an\u{e9}"],
        ];
    }

    /**
     * @dataProvider proveedor_de_bases_rechazadas
     *
     * @param  string  $url
     * @return void
     */
    public function test_rechaza_las_bases_de_anthropic(string $url): void
    {
        try {
            ProveedorIaHelper::validar_base_url($url, 'DEEPSEEK_BASE_URL');
            $this->fail('Tenía que rechazar ' . $url);
        } catch (BaseUrlDeIaInvalidaException $e) {
            $this->assertStringContainsString('DEEPSEEK_BASE_URL', $e->getMessage(), 'El mensaje nombra la variable mal configurada.');
            $this->assertInstanceOf(ConnectionException::class, $e, 'Entra por el camino de error de conexión que cada flujo ya maneja.');
        }
    }

    /**
     * Bases legítimas que NO se rechazan (incluidas parecidas que no son de Anthropic).
     *
     * @return array<string, array>
     */
    public function proveedor_de_bases_validas(): array
    {
        return [
            'endpoint compatible de deepseek' => ['https://api.deepseek.com/anthropic'],
            'con barra final'                 => ['https://api.deepseek.com/anthropic/'],
            'host de prueba'                  => ['https://deepseek.test/anthropic'],
            'otro dominio con anthropic'      => ['https://evil-anthropic.com'],
            'dominio que termina parecido'    => ['https://notanthropic.com'],
            'anthropic sólo en el userinfo'   => ['https://api.anthropic.com@api.deepseek.com/anthropic'],
            'anthropic en el path'            => ['https://api.deepseek.com/anthropic.com'],
            'vacía (no sale ningún pedido)'   => [''],
            'raíz de deepseek'                => ['https://api.deepseek.com'],
            'fake local con puerto'           => ['http://localhost:8080'],
            'esquema en mayúsculas'           => ['HTTPS://api.deepseek.com/anthropic'],
        ];
    }

    /**
     * @dataProvider proveedor_de_bases_validas
     *
     * @param  string  $url
     * @return void
     */
    public function test_acepta_las_bases_legitimas(string $url): void
    {
        $this->assertSame($url, ProveedorIaHelper::validar_base_url($url, 'DEEPSEEK_BASE_URL'));
    }

    /**
     * `url_messages()` aplica la validación y no arma la URL de un proveedor mal configurado.
     *
     * @return void
     */
    public function test_url_messages_rechaza_una_base_de_anthropic_y_arma_la_legitima(): void
    {
        config(['services.deepseek.base_url' => 'https://api.deepseek.com/anthropic']);
        $this->assertSame('https://api.deepseek.com/anthropic/v1/messages', ProveedorIaHelper::url_messages('deepseek'));

        config(['services.deepseek.base_url' => 'https://API.Anthropic.com:443/']);
        $this->expectException(BaseUrlDeIaInvalidaException::class);
        $this->expectExceptionMessage('DEEPSEEK_BASE_URL');
        ProveedorIaHelper::url_messages('deepseek');
    }
}
