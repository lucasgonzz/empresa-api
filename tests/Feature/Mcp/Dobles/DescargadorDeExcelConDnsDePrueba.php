<?php

namespace Tests\Feature\Mcp\Dobles;

use App\Services\AsistenteIa\Mcp\DescargadorDeExcelMcp;

/**
 * El descargador de Excel del MCP de producción (con la guarda SSRF real heredada de
 * BusquedaPorCodigoDeBarrasService) con UNA sola perilla: la resolución DNS.
 *
 * Los hosts de los tests (`ejemplo.com`, `publico.ejemplo.com`) no resuelven de verdad y, sin esto,
 * la guarda los rechazaría a todos como "no es un sitio público". Un host listado en `$internos`
 * resuelve a la IP privada indicada, para probar que la guarda lo frena aunque el nombre parezca
 * público. Todo lo demás es código de producción.
 *
 * Mismo molde que PaginasConDnsDePrueba (DimensionSearch). Se instala con
 * `app()->bind(DescargadorDeExcelMcp::class, DescargadorDeExcelConDnsDePrueba::class)`.
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
class DescargadorDeExcelConDnsDePrueba extends DescargadorDeExcelMcp
{
    /**
     * Hosts que resuelven a una IP interna: host => IP.
     *
     * @var array<string, string>
     */
    public static $internos = ['interno.ejemplo.com' => '192.168.1.10'];

    /**
     * La resolución simulada: la IP interna de los hosts de `$internos` y, para todos los demás, una IP
     * pública de documentación (la guarda la acepta y, con Http::fake, nadie se conecta de verdad).
     *
     * @param  string  $host
     * @return array<int, string>
     */
    protected function resolver_host($host)
    {
        if (isset(self::$internos[$host])) {
            return [self::$internos[$host]];
        }

        return ['93.184.216.34'];
    }
}
