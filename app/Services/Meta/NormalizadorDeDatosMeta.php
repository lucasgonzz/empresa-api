<?php

namespace App\Services\Meta;

/**
 * Normaliza y cifra los datos de los clientes como los pide Meta para un público personalizado (misión
 * meta-campanas-agente, 14/12/2026, etapa E1). Portado de `AudienciasMetaService` del admin, que ya lo hace andar
 * contra Meta con los leads: misma regla de teléfonos argentinos (variantes con `549` y con `54`) y mismo hash.
 *
 * 🔴 NADA SALE EN CLARO: lo único que devuelve esta clase hacia Graph son hashes SHA-256 en hexadecimal (64 letras)
 * o cadenas vacías para lo que falta. Un teléfono o un email que no se puede normalizar se descarta; no se adivina.
 *
 * Clase pura, sin base de datos ni red. PHP 7.4: sin match, sin nullsafe, sin str_contains ni argumentos nombrados.
 */
class NormalizadorDeDatosMeta
{
    /**
     * SHA-256 del mail sin espacios y en minúsculas.
     *
     * @param  string|null  $email
     * @return string|null  Null si no parece un mail.
     */
    public static function hash_email($email)
    {
        $limpio = mb_strtolower((string) preg_replace('/\s+/u', '', (string) $email), 'UTF-8');

        if ($limpio === '' || strpos($limpio, '@') === false) {

            return null;
        }

        return hash('sha256', $limpio);
    }

    /**
     * Los hashes del teléfono de un cliente: para un celular argentino, las dos variantes (`549` + 10 dígitos y
     * `54` + 10 dígitos), porque no se sabe cuál tiene cargada Meta; para un internacional, una sola.
     *
     * @param  string|null  $telefono
     * @return array<int, string>  Vacío si el número no encaja.
     */
    public static function hashes_de_telefono($telefono)
    {
        $normalizado = self::normalizar_telefono($telefono);

        if (is_null($normalizado)) {

            return [];
        }

        $hashes = [hash('sha256', $normalizado['con_9'])];

        if (!is_null($normalizado['sin_9'])) {

            $hashes[] = hash('sha256', $normalizado['sin_9']);
        }

        return $hashes;
    }

    /**
     * Las filas `[EMAIL, PHONE]` (cifradas) de UN cliente: una por variante de teléfono; lo que falta va como cadena
     * vacía. Sin email ni teléfono utilizable no hay filas.
     *
     * @param  string|null  $email
     * @param  string|null  $telefono
     * @return array<int, array<int, string>>
     */
    public static function filas_de_cliente($email, $telefono)
    {
        $hash_email = self::hash_email($email);
        $hashes_de_telefono = self::hashes_de_telefono($telefono);

        if (is_null($hash_email) && !count($hashes_de_telefono)) {

            return [];
        }

        $email_para_la_fila = is_null($hash_email) ? '' : $hash_email;

        if (!count($hashes_de_telefono)) {

            return [[$email_para_la_fila, '']];
        }

        $filas = [];

        foreach ($hashes_de_telefono as $hash) {

            $filas[] = [$email_para_la_fila, $hash];
        }

        return $filas;
    }

    /**
     * El teléfono como lo pide Meta (sólo dígitos, con código de país, sin `+`).
     *
     * La regla, en orden:
     *   (a) Si el crudo empieza con `+` o `00` y el código de país no es 54: internacional tal cual (sólo dígitos, sin
     *       el `00`), entre 8 y 15 dígitos.
     *   (b) Argentino (sin prefijo internacional, o con `+54`/`0054`): se saca el 0 inicial y
     *       - 10 dígitos: `549` + los 10;
     *       - 12 dígitos con un «15» después de una característica de 2, 3 o 4 dígitos que, quitado, deja 10: `549` +
     *         esos 10 (si más de una característica deja números distintos, es ambiguo y no se adivina);
     *       - `54` + 10: `549` + los 10; `549` + 10: tal cual; `54` + 12 con el 15: igual que el caso del 15.
     *   (c) Lo que no encaja no se adivina: null.
     *
     * @param  string|null  $telefono
     * @return array<string, string|null>|null  `con_9` (el número para Meta) y `sin_9` (`54` + los 10; null para un
     *                                          internacional), o null si está vacío o no encaja.
     */
    public static function normalizar_telefono($telefono)
    {
        $crudo = trim((string) $telefono);

        if ($crudo === '') {

            return null;
        }

        $digitos = (string) preg_replace('/\D+/', '', $crudo);

        if (strpos($crudo, '+') === 0 || strpos($crudo, '00') === 0) {

            if (strpos($crudo, '00') === 0) {

                $digitos = (string) substr($digitos, 2);
            }

            if (strpos($digitos, '54') !== 0) {

                $largo = strlen($digitos);

                return ($largo >= 8 && $largo <= 15) ? ['con_9' => $digitos, 'sin_9' => null] : null;
            }

        } elseif (strpos($digitos, '0') === 0) {

            $digitos = (string) substr($digitos, 1);
        }

        $diez = self::diez_digitos_argentinos($digitos);

        if (is_null($diez)) {

            return null;
        }

        return ['con_9' => '549' . $diez, 'sin_9' => '54' . $diez];
    }

    /**
     * Los 10 dígitos (característica + número) de un celular argentino, o null si no encaja.
     *
     * @param  string  $digitos  Ya sin el 0 inicial.
     * @return string|null
     */
    protected static function diez_digitos_argentinos($digitos)
    {
        $largo = strlen($digitos);

        if ($largo === 13 && strpos($digitos, '549') === 0) {

            return substr($digitos, 3);
        }

        if ($largo === 12 && strpos($digitos, '54') === 0) {

            return substr($digitos, 2);
        }

        if ($largo === 14 && strpos($digitos, '54') === 0) {

            return self::sacar_el_15(substr($digitos, 2));
        }

        if ($largo === 10) {

            return $digitos;
        }

        if ($largo === 12) {

            return self::sacar_el_15($digitos);
        }

        return null;
    }

    /**
     * Saca el «15» de un número local de 12 dígitos (característica de 2, 3 o 4 + 15 + número). Si más de una
     * característica posible deja números distintos, es ambiguo: null.
     *
     * @param  string  $doce
     * @return string|null  Los 10 dígitos.
     */
    protected static function sacar_el_15($doce)
    {
        if (strlen($doce) !== 12) {

            return null;
        }

        $candidatos = [];

        foreach ([2, 3, 4] as $largo_caracteristica) {

            if (substr($doce, $largo_caracteristica, 2) === '15') {

                $candidatos[] = substr($doce, 0, $largo_caracteristica) . substr($doce, $largo_caracteristica + 2);
            }
        }

        $candidatos = array_values(array_unique($candidatos));

        return count($candidatos) === 1 ? $candidatos[0] : null;
    }
}
