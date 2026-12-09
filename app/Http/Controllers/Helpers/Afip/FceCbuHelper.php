<?php

namespace App\Http\Controllers\Helpers\Afip;

/**
 * CBU y alias de la razón social emisora para la Factura de Crédito Electrónica MiPyME (FCE).
 *
 * Antes el CBU viajaba fijo en el código (el de un tercero) para todos los clientes. Ahora sale de
 * `afip_information.cbu` / `cbu_alias`, y si falta se frena la emisión antes de llamar a ARCA.
 */
class FceCbuHelper
{
    /** Id del opcional de ARCA para el CBU del emisor. */
    const OPCIONAL_CBU = '2101';

    /** Id del opcional de ARCA para el alias del CBU. */
    const OPCIONAL_ALIAS = '2102';

    /**
     * Devuelve el mensaje de error si el emisor no puede emitir una FCE, o null si está todo bien.
     *
     * @param \App\Models\AfipInformation|null $emisor Razón social emisora.
     * @return string|null
     */
    public static function error_de_cbu($emisor)
    {
        $cbu = $emisor ? preg_replace('/\s+/', '', (string) $emisor->cbu) : '';
        if ($cbu === '') {
            return 'Para emitir una Factura de Crédito Electrónica tenés que cargar el CBU de la razón social emisora (Configuración → Facturación → CBU). No se envió nada a ARCA.';
        }
        if (!preg_match('/^\d{22}$/', $cbu)) {
            return 'El CBU de la razón social emisora tiene que tener 22 números. Corregilo en Configuración → Facturación y volvé a emitir. No se envió nada a ARCA.';
        }
        return null;
    }

    /**
     * Frena la emisión (422 claro) si el emisor no tiene un CBU válido.
     *
     * @param \App\Models\AfipInformation|null $emisor Razón social emisora.
     * @return void
     */
    public static function exigir($emisor): void
    {
        $error = self::error_de_cbu($emisor);
        if ($error !== null) {
            FacturaDeVentaHelper::rechazar($error);
        }
    }

    /**
     * Arma los opcionales de ARCA de una FCE: CBU, alias (si hay) y la opción de transferencia SCA.
     * Nunca devuelve un CBU que no sea el del emisor: sin CBU válido lanza excepción.
     *
     * @param \App\Models\AfipInformation|null $emisor Razón social emisora.
     * @return array
     * @throws \RuntimeException Si el emisor no tiene un CBU válido cargado.
     */
    public static function opcionales($emisor): array
    {
        $error = self::error_de_cbu($emisor);
        if ($error !== null) {
            throw new \RuntimeException($error);
        }
        $opcionales = [
            ['Id' => self::OPCIONAL_CBU, 'Valor' => preg_replace('/\s+/', '', (string) $emisor->cbu)],
        ];
        $alias = trim((string) $emisor->cbu_alias);
        if ($alias !== '') {
            $opcionales[] = ['Id' => self::OPCIONAL_ALIAS, 'Valor' => $alias];
        }
        $opcionales[] = ['Id' => 27, 'Valor' => 'SCA'];
        return $opcionales;
    }
}
