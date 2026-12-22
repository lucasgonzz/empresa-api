<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use Illuminate\Support\Facades\Log;

/**
 * 🔴 NINGÚN ENLACE MAL COPIADO (misión asistente-diario-20261222, AA1).
 *
 * EL CASO REAL (conversación 163, mensaje 841): el asistente mandó el PDF de una venta con el dominio
 * `comeriocity.com` (falta una «c») y el otro enlace del mismo mensaje estaba bien. La herramienta lo había
 * devuelto correcto: el error fue del modelo al copiarlo. Pedirle que no reescriba los enlaces ya estaba en la
 * consigna y no alcanzó, así que la defensa es determinística, sobre el texto final.
 *
 * Es CONSERVADORA a propósito: un enlace sólo se cambia si es casi igual a uno que el sistema entregó en ese turno
 * (herramientas o prompt), o si su host es el del sistema mal escrito. Cualquier otro enlace (Mercado Pago, la tienda
 * de un fabricante) sale como vino.
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados ni union types.
 */
class EnlacesExactosIaHelper
{
    /** Cómo se reconoce un enlace en un texto: corta en espacios, comillas, paréntesis, corchetes y barras invertidas. */
    const PATRON_DE_ENLACE = '~https?://[^\s<>"\'()\[\]\\\\]+~iu';

    /** Puntuación (y marcas de formato de WhatsApp) que no forma parte del enlace si queda pegada al final. */
    const PUNTUACION_FINAL = '~(?:[.,;:!?)*`]|»)+$~u';

    /** Cuántas letras de diferencia se toleran entre un enlace copiado y el original. */
    const DISTANCIA_MAXIMA = 3;

    /** `levenshtein()` de PHP 7.4 devuelve -1 si un argumento pasa de este largo. */
    const LARGO_MAXIMO_PARA_COMPARAR = 255;

    /** El nombre del dominio propio, para corregir el host mal escrito. */
    const DOMINIO_DEL_SISTEMA = 'comerciocity';

    /**
     * Los enlaces que aparecen en un texto, sin la puntuación que les quedó pegada.
     *
     * @param  string  $texto
     * @return array<int,string>  En orden de aparición, sin repetidos.
     */
    public static function enlaces_de($texto)
    {
        $enlaces = [];

        if (preg_match_all(self::PATRON_DE_ENLACE, (string) $texto, $encontrados)) {

            foreach ($encontrados[0] as $enlace) {

                $enlaces[] = (string) preg_replace(self::PUNTUACION_FINAL, '', $enlace);
            }
        }

        return array_values(array_unique($enlaces));
    }

    /**
     * Los enlaces de cualquier estructura con textos (un prompt, el payload de mensajes, un resultado de herramienta).
     * Un texto que es JSON se decodifica antes: si no, las barras llegan escapadas (`https:\/\/`).
     *
     * @param  mixed  $datos  Texto, o array (anidado) con textos.
     * @return array<int,string>  Sin repetidos.
     */
    public static function enlaces_en($datos)
    {
        $enlaces = [];

        if (is_string($datos)) {

            $decodificado = json_decode($datos, true);

            if (is_array($decodificado)) {

                return self::enlaces_en($decodificado);
            }

            return self::enlaces_de($datos);
        }

        if (is_array($datos)) {

            foreach ($datos as $valor) {

                $enlaces = array_merge($enlaces, self::enlaces_en($valor));
            }
        }

        return array_values(array_unique($enlaces));
    }

    /**
     * Devuelve el texto con cada enlace mal copiado reemplazado por el exacto. Nunca lanza: ante cualquier falla
     * devuelve el texto como vino.
     *
     * @param  string  $texto  El texto que está por salir.
     * @param  array<int,string>  $enlaces_conocidos  Los que el sistema entregó en el turno.
     * @param  array<int,string>  $hosts_del_sistema  Hosts propios (API del comercio, APP_URL).
     * @return array  ['texto' => string, 'cambios' => [['de' => string, 'a' => string], ...]]
     */
    public static function con_los_enlaces_exactos($texto, array $enlaces_conocidos, array $hosts_del_sistema)
    {
        $texto = (string) $texto;
        $cambios = [];

        try {

            if (! preg_match_all(self::PATRON_DE_ENLACE, $texto, $encontrados, PREG_OFFSET_CAPTURE)) {

                return ['texto' => $texto, 'cambios' => []];
            }

            $resultado = $texto;

            /* De atrás para adelante: reemplazar no corre las posiciones de los que faltan. */
            foreach (array_reverse($encontrados[0]) as $encontrado) {

                list($crudo, $posicion) = $encontrado;

                $enlace = (string) preg_replace(self::PUNTUACION_FINAL, '', $crudo);

                if ($enlace === '' || in_array($enlace, $enlaces_conocidos, true)) {

                    continue;
                }

                $exacto = self::el_que_quiso_copiar($enlace, $enlaces_conocidos);

                if (is_null($exacto)) {

                    $exacto = self::con_el_host_del_sistema($enlace, $hosts_del_sistema);
                }

                if (is_null($exacto) || $exacto === $enlace) {

                    continue;
                }

                $resultado = substr_replace($resultado, $exacto, $posicion, strlen($enlace));
                $cambios[] = ['de' => $enlace, 'a' => $exacto];

                /* Sin la query: ahí viaja el token del enlace y no tiene que quedar en el log. */
                Log::info('EnlacesExactosIaHelper: se corrigió un enlace mal copiado.', [
                    'de' => strtok($enlace, '?'),
                    'a'  => strtok($exacto, '?'),
                ]);
            }

            return ['texto' => $resultado, 'cambios' => array_reverse($cambios)];

        } catch (\Throwable $e) {

            Log::warning('EnlacesExactosIaHelper: no se pudieron revisar los enlaces; el texto sale como vino.', [
                'error' => $e->getMessage(),
            ]);

            return ['texto' => $texto, 'cambios' => []];
        }
    }

    /**
     * El enlace conocido que el modelo quiso copiar, o null si no hay uno claro.
     *
     * Primero por la ruta (lo que sigue al host): así dos enlaces parecidos entre sí (ventas 128 y 129) se
     * corrigen cada uno al suyo aunque el host esté mal. Se exige además que el host se parezca: la misma ruta en
     * el dominio de un tercero (`/catalogo.pdf`) no es una copia mala del nuestro. Si no, el de menor distancia,
     * sólo si es el único a esa distancia.
     *
     * @param  string  $enlace
     * @param  array<int,string>  $conocidos
     * @return string|null
     */
    protected static function el_que_quiso_copiar($enlace, array $conocidos)
    {
        $partes = self::partes($enlace);

        if (is_null($partes)) {

            return null;
        }

        $por_ruta = [];

        foreach ($conocidos as $conocido) {

            $otras = self::partes($conocido);

            if (! is_null($otras) && strlen($partes['resto']) > 1 && $otras['resto'] === $partes['resto']
                && $otras['host'] !== $partes['host'] && self::distancia($otras['host'], $partes['host']) <= self::DISTANCIA_MAXIMA) {

                $por_ruta[] = $conocido;
            }
        }

        if (count($por_ruta) === 1) {

            return $por_ruta[0];
        }

        $mejores = [];
        $menor = self::DISTANCIA_MAXIMA + 1;

        foreach ($conocidos as $conocido) {

            $otras = self::partes($conocido);

            if (is_null($otras) || $otras['esquema'] !== $partes['esquema']) {

                continue;
            }

            $distancia = self::distancia($enlace, $conocido);

            if ($distancia < $menor) {

                $menor = $distancia;
                $mejores = [$conocido];

            } elseif ($distancia === $menor && $menor <= self::DISTANCIA_MAXIMA) {

                $mejores[] = $conocido;
            }
        }

        return count($mejores) === 1 ? $mejores[0] : null;
    }

    /**
     * Para un enlace que ninguna herramienta devolvió: si su host es `algo.<dominio>.com` con el nombre de dominio
     * mal escrito (una o dos letras) y bien escrito es un host del sistema, el enlace con ese host. Si no, null.
     *
     * @param  string  $enlace
     * @param  array<int,string>  $hosts_del_sistema
     * @return string|null
     */
    protected static function con_el_host_del_sistema($enlace, array $hosts_del_sistema)
    {
        $partes = self::partes($enlace);

        if (is_null($partes) || ! preg_match('~^(.+\.)([a-z0-9\-]+)\.com$~i', $partes['host'], $host)) {

            return null;
        }

        $distancia = self::distancia(strtolower($host[2]), self::DOMINIO_DEL_SISTEMA);

        if ($distancia < 1 || $distancia > 2) {

            return null;
        }

        $corregido = strtolower($host[1] . self::DOMINIO_DEL_SISTEMA . '.com');

        if (! in_array($corregido, array_map('strtolower', $hosts_del_sistema), true)) {

            return null;
        }

        $posicion = strpos($enlace, $partes['host'], strpos($enlace, '://') + 3);

        return $posicion === false ? null : substr_replace($enlace, $corregido, $posicion, strlen($partes['host']));
    }

    /**
     * Esquema, host y «resto» (todo lo que sigue al host) de un enlace.
     *
     * @param  string  $enlace
     * @return array|null  ['esquema' => string, 'host' => string, 'resto' => string]
     */
    protected static function partes($enlace)
    {
        if (! preg_match('~^(https?)://([^/?#]+)(.*)$~iu', (string) $enlace, $partes)) {

            return null;
        }

        return ['esquema' => strtolower($partes[1]), 'host' => $partes[2], 'resto' => $partes[3]];
    }

    /**
     * Distancia de edición; «infinita» si alguno de los dos es demasiado largo para PHP 7.4.
     *
     * @param  string  $uno
     * @param  string  $otro
     * @return int
     */
    protected static function distancia($uno, $otro)
    {
        if (strlen($uno) > self::LARGO_MAXIMO_PARA_COMPARAR || strlen($otro) > self::LARGO_MAXIMO_PARA_COMPARAR) {

            return PHP_INT_MAX;
        }

        return levenshtein($uno, $otro);
    }
}
