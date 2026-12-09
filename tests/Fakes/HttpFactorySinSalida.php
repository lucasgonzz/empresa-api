<?php

namespace Tests\Fakes;

use Illuminate\Http\Client\Factory;

/**
 * El cliente HTTP de los tests: el de Laravel, con una sola diferencia — un pedido que NINGÚN
 * `Http::fake()` atiende no sale a internet: lanza `PedidoHttpRealBloqueado`.
 *
 * 🔴 POR QUÉ EXISTE (5/10/2026). Un test de `admin-api` (`ClaudeImplementaciones`) avanzó una
 * implementación a la etapa 2 sin falsear la llamada al user setup, y el POST salió de verdad a
 * `https://api-<cliente>.comerciocity.com/api/admin-sync/user-setup`. Del otro lado ese endpoint corre
 * `migrate:fresh`: vació la base de producción de un cliente real. Un test no puede ser capaz de eso, y
 * `empresa-api` tenía el mismo agujero: la suite solo falseaba lo que alguien pensó en falsear, y el
 * resto confiaba en no llamar a nada (el 27/9/2026 uno salió a Serper, que cobra, con la clave real del
 * `.env.testing` del slot).
 *
 * Esto es lo que en Laravel 9+ se llama `Http::preventStrayRequests()`. `empresa-api` corre sobre
 * Laravel 8.83, que no lo trae, y por eso está escrito acá. Lo instala `Tests\TestCase` en cada test.
 *
 * CÓMO FUNCIONA. Cada pedido pasa por una lista de "stubs" (los que registra `Http::fake()`), y
 * Laravel se queda con la primera respuesta que no sea nula; si todos devuelven nulo, deja que el
 * pedido siga hacia la red. Acá se envuelve esa lista en un único stub que hace exactamente lo mismo
 * (se invocan TODOS los stubs, igual que en el original, y gana el primero que responde) y, si
 * ninguno respondió, en vez de dejar seguir el pedido lo frena. Con un fake que cubre la URL, el
 * comportamiento es idéntico al de siempre. También cubre `Http::pool()`: el `Pool` de 8.83 arma cada
 * pedido con `$factory->setHandler(...)`, que pasa por el mismo `__call`.
 *
 * Cada pedido frenado queda anotado (`frenados()`): `Tests\TestCase` los vuelca a
 * `storage/logs/http-frenado-en-tests.log` al terminar el test y lo hace FALLAR, para que un test que
 * se tragó la excepción —la aplicación atrapa `\Throwable` casi en todas partes— no pase desapercibido.
 * La misma lista la usa `StreamHttpSinSalida` (los pedidos por streams de PHP).
 *
 * Esto es la primera de varias capas; las otras: `StreamHttpSinSalida` (todo lo que sale por
 * `file_get_contents`, `get_headers`, `getimagesize`…), un proxy muerto en `phpunit.xml` (para curl y
 * para Guzzle armado a mano, sin pasar por acá) y las credenciales reales neutralizadas en el mismo
 * archivo.
 */
class HttpFactorySinSalida extends Factory
{
    /**
     * Los pedidos frenados desde el último `vaciar()`, como "POST https://…" (o "STREAM https://…").
     *
     * @var array<int, string>
     */
    protected static $frenados = [];

    /**
     * Los pedidos a un host de Anthropic que se frenaron desde el último `vaciar()`, como "POST https://…".
     *
     * 🔴 Misión producto-sin-anthropic (8/12/2026): ningún componente de ComercioCity llama a Anthropic. Un host
     * `anthropic.com` (o `*.anthropic.com`) se frena SIEMPRE, aunque un `Http::fake()` —incluso un comodín `*`—
     * lo atienda, y queda en esta lista PROPIA: `Tests\TestCase::assertPostConditions()` hace fallar al test que
     * lo intentó con el mensaje «El test intentó llamar a Anthropic: …», aunque el código bajo prueba se haya
     * tragado la excepción.
     *
     * @var array<int, string>
     */
    protected static $anthropic_frenados = [];

    /**
     * @return array<int, string> Los pedidos que se frenaron desde el último `vaciar()`.
     */
    public static function frenados(): array
    {
        return self::$frenados;
    }

    /**
     * @return array<int, string> Los pedidos a Anthropic que se frenaron desde el último `vaciar()`.
     */
    public static function anthropic_frenados(): array
    {
        return self::$anthropic_frenados;
    }

    /**
     * Borra las dos listas de pedidos frenados (`Tests\TestCase` lo hace al arrancar cada test).
     *
     * @return void
     */
    public static function vaciar(): void
    {
        self::$frenados            = [];
        self::$anthropic_frenados = [];
    }

    /**
     * ¿La URL es de un host de Anthropic (`anthropic.com` o cualquier subdominio)? Se mira el HOST y no el texto de
     * la URL: el endpoint compatible de DeepSeek (`https://api.deepseek.com/anthropic/v1/messages`) lleva
     * "anthropic" en el path y es el camino NORMAL de todo el producto.
     *
     * @param string $url La URL del pedido.
     *
     * @return bool
     */
    public static function es_host_de_anthropic(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host === 'anthropic.com' || substr($host, -14) === '.anthropic.com';
    }

    /**
     * Anota un pedido frenado. Lo usan las demás barreras (`StreamHttpSinSalida`) para que todas
     * compartan una sola lista y una sola alarma.
     *
     * @param string $pedido Descripción del pedido, como "STREAM https://…".
     *
     * @return void
     */
    public static function anotar(string $pedido): void
    {
        self::$frenados[] = $pedido;
    }

    /**
     * Igual que `Factory::__call()`, salvo que la lista de stubs del pedido es un único stub que, si
     * ninguno de los registrados responde, frena el pedido.
     *
     * @param string $method     Método del `PendingRequest` (`post`, `get`, `withHeaders`…).
     * @param array  $parameters Argumentos.
     *
     * @return mixed
     */
    public function __call($method, $parameters)
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        $stubs = $this->stubCallbacks;

        $guarda = function ($request, $opciones) use ($stubs) {
            // Anthropic se frena SIEMPRE: antes de mirar los fakes, para que ninguno (ni un comodín) lo atienda.
            if (self::es_host_de_anthropic((string) $request->url())) {
                $pedido_a_anthropic = $request->method() . ' ' . $request->url();

                self::$anthropic_frenados[] = $pedido_a_anthropic;

                throw new PedidoHttpRealBloqueado(
                    'Pedido a Anthropic bloqueado en un test: ' . $pedido_a_anthropic . '. ComercioCity no llama a Anthropic: '
                    . 'la IA es DeepSeek. Un Http::fake() no puede atender este host.'
                );
            }

            $respuesta = $stubs->map->__invoke($request, $opciones)->filter()->first();

            if ($respuesta !== null) {
                return $respuesta;
            }

            $pedido = $request->method() . ' ' . $request->url();

            self::anotar($pedido);

            throw new PedidoHttpRealBloqueado(
                'Pedido HTTP real bloqueado en un test: ' . $pedido . '. Ningún Http::fake() lo atiende y los '
                . 'tests de empresa-api no salen a internet. Falsealo con Http::fake([...]).'
            );
        };

        return tap($this->newPendingRequest(), function ($pendiente) use ($guarda) {
            $pendiente->stub(collect([$guarda]));
        })->{$method}(...$parameters);
    }
}
