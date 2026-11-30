<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

/**
 * Guarda determinista de las cifras de artículos que el asistente le da a la persona (misión
 * asistente-diario-20261130, P1).
 *
 * 🔴 EL CASO REAL (Pescamayorista, conversación 37, WhatsApp). El asistente del dueño dijo «hay *10
 * unidades* … a $18.856 de venta» de un artículo que tenía 2 unidades y $31.282, y cuando el dueño
 * repreguntó explicó la diferencia con «el sistema cambió entre una y otra». Esos números no salían de
 * ninguna consulta: el prompt decía «nunca inventes números», pero una regla de prompt no se verifica.
 *
 * Este helper es PURO (sin base de datos, sin estado, sin red): recibe el texto que se le iba a mandar a
 * la persona y las cifras que devolvieron las herramientas del turno, y dice qué afirmaciones de stock o
 * de precio de un artículo no tienen respaldo. AsistenteIaService lo usa en dos momentos: antes de cerrar
 * el turno (para reintentar UNA vez pidiendo la consulta) y después (para sacar la oración que sigue sin
 * respaldo y avisar).
 *
 * Qué cuenta como afirmación (para no dar falsos positivos):
 *   - stock: «hay 10 unidades», «tiene 2 cajas», «stock: 5», «5 en stock» (una cantidad con su unidad Y
 *     una señal de stock en la misma oración);
 *   - precio: «$18.856» en una oración que habla del precio de un artículo («sale», «de venta», «cada
 *     una», «la caja»…), con o sin stock al lado (ronda R2: también el precio suelto).
 *   Se ignoran las oraciones que hablan de lo dicho antes («el que te pasé») y las que no son cifras de un
 *   artículo (ventas, saldos, gastos).
 *
 * Qué cuenta como respaldo: la misma cifra en lo que devolvió una herramienta, en lo que escribió la
 * persona o en la confirmación del turno; o una cifra derivada de ellas por una presentación (5 cajas = 30
 * botellas; $63.000 la caja = $10.500 la botella).
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class CifrasDeArticulosIaHelper
{
    /** Lo que se agrega al texto cuando se saca una oración que no se pudo verificar. */
    const AVISO_SIN_VERIFICAR = 'No te paso ese stock ni ese precio porque no los pude verificar en el sistema en esta respuesta. Preguntame de nuevo por ese artículo y lo consulto.';

    /** Tolerancia al comparar un precio: el redondeo al peso. */
    const TOLERANCIA_DE_PRECIO = 1.0;

    /** Tolerancia al comparar un stock (una cantidad con dos decimales). */
    const TOLERANCIA_DE_STOCK = 0.011;

    /** Hasta cuántos stocks se prueban todos los subconjuntos al sumar (2^12 sumas); con más, sólo el total. */
    const MAXIMO_DE_STOCKS_PARA_SUBCONJUNTOS = 12;

    /** Tope de profundidad al recorrer lo que devolvió una herramienta. */
    const PROFUNDIDAD_MAXIMA = 12;

    /** La oración habla de algo que se dijo antes: no es una afirmación nueva. */
    const PASADO = '/\b(te (pasé|pase|dije|mostré|mostre|di)|me (dijiste|pasaste|contaste)|(dato|precio|número|numero|stock) anterior)\b/iu';

    /**
     * La oración habla de plata o de cantidades que no son las de un artículo. Ojo con «ventas»: «a $18.856
     * de venta» es el precio de un artículo y no tiene que quedar ignorado, por eso no cuenta cuando
     * viene después de «de ».
     */
    const AJENAS = '/\b(vendiste|vendió|vendieron|(?<!de )ventas?|facturaste|facturó|facturación|cobraste|cobrado|recaudaste|saldo|debe|deben|debés|debes|adeudan|deuda|cuenta corriente|gastos?|pagaste|pagos?|ganancia|comisión|promedio|efectivo|transferencias?)\b/iu';

    /**
     * La caja de PLATA (no la caja de un artículo): «entraron $80.000 a la caja», «en la caja hay $80.000», «cierre de
     * caja», «caja principal». Sólo se aplica a una oración con «$»; «la caja de 6 sale $X» sigue siendo un precio.
     */
    const CAJA_DE_PLATA = '/\b(?:(?:en|a|de|desde) la caja\b.{0,60}\b(?:hay|entr[óo]|entraron|sali[óo]|salieron|saldo|cierre|apertura)\b|\b(?:hay|entr[óo]|entraron|sali[óo]|salieron|saldo|cierre|apertura)\b.{0,60}\b(?:en|a|de|desde) la caja\b|(?:cierre|apertura|arqueo) de (?:la )?caja|caja (?:principal|chica|grande|fuerte|diaria|del d[ií]a))/iu';

    /** Porcentajes que valen como respaldo aunque nadie los haya dicho: el IVA. */
    const PORCENTAJES_DE_IVA = [21, 10.5];

    /** Tope de cifras del turno con las que se prueban pares (suma y diferencia): n^2 comparaciones por precio. */
    const MAXIMO_DE_CIFRAS_PARA_PARES = 300;

    /** Una cantidad en formato argentino (punto de miles, coma decimal) o con punto decimal. */
    const NUMERO = '\d{1,3}(?:\.\d{3})+(?:,\d+)?|\d+(?:[.,]\d+)?';

    /** Las unidades en que se dice un stock. */
    const UNIDADES = 'unidades|unidad|uds?\.?|u\.|cajas?|botellas?|piezas?|pares|rollos|bolsas?|bultos?|packs?';

    /** Señales de que la oración habla de stock. */
    const SENAL_DE_STOCK = '/\b(hay|tiene|tienen|tenés|tenes|queda|quedan|stock|disponibles?|figura|figuran|con)\b/iu';

    /** Señales de que la oración habla del precio de un artículo. */
    const SENAL_DE_PRECIO = '/(precio|\bsale\b|\bsalen\b|cuesta|cuestan|\bvale\b|\bvalen\b|de venta|c\/u|cada una?|la unidad|por unidad|la caja|la botella|el metro|el kilo|lista|\ba \$)/iu';

    /**
     * Todos los números que aparecen en lo que devolvió una herramienta: los valores numéricos, los strings
     * numéricos y los números embebidos en un texto («Stock: 0 → 5»). Un número ambiguo se junta de las dos
     * formas («18.856» como 18856 y como 18,856).
     *
     * @param  mixed  $datos  Lo que devolvió la herramienta, ya decodificado (array, escalar) o el texto crudo.
     * @return array<int, float>
     */
    public static function cifras_de($datos): array
    {
        // Las cifras encontradas, por su representación (evita repetidas sin ordenar un array enorme).
        $encontradas = [];

        self::juntar_cifras($datos, $encontradas, 0);

        return array_values($encontradas);
    }

    /**
     * Los valores de las claves `stock` de lo que devolvió una herramienta, UNO POR OCURRENCIA (dos artículos con
     * stock 2 dan dos veces 2): con ellos se respalda un total que suma varios stocks consultados.
     *
     * @param  mixed  $datos  Lo que devolvió la herramienta, ya decodificado.
     * @return array<int, float>
     */
    public static function cifras_de_stock($datos): array
    {
        $stocks = [];

        self::juntar_stocks($datos, $stocks, 0);

        return $stocks;
    }

    /**
     * Las afirmaciones de stock o de precio de un artículo que hay en el texto.
     *
     * @param  string  $texto
     * @return array<int, array{tipo: string, valor: float, unidad: string, escrita: string}> `unidad` es
     *         la oración (o renglón de lista) original donde está; `escrita` es la cifra como la escribió el modelo.
     */
    public static function afirmaciones(string $texto): array
    {
        $afirmaciones = [];

        foreach (self::unidades_del_texto($texto) as $unidad) {

            // Sin los símbolos de formato de WhatsApp y de markdown.
            $plana = str_replace(['*', '_', '`', '~'], '', $unidad);

            if (preg_match(self::PASADO, $plana) === 1 || preg_match(self::AJENAS, $plana) === 1) {

                continue;
            }

            // La caja de plata: sólo cuenta si la oración trae un monto en pesos.
            if (strpos($plana, '$') !== false && preg_match(self::CAJA_DE_PLATA, $plana) === 1) {

                continue;
            }

            $stocks = self::stocks_de($plana);

            foreach ($stocks as $encontrado) {

                $afirmaciones[] = ['tipo' => 'stock', 'valor' => $encontrado[0], 'unidad' => $unidad, 'escrita' => $encontrado[1]];
            }

            /*
             * Ronda R2 (decisión de Lucas, 30/11/2026): el precio de un artículo se verifica también SUELTO («el bolso
             * sale $46.023», sin stock al lado). Las oraciones de ventas, deudas, gastos y totales de comprobantes ya
             * quedaron afuera arriba (AJENAS), y precios_de() exige además una señal de precio en la oración.
             */
            foreach (self::precios_de($plana) as $encontrado) {

                $afirmaciones[] = ['tipo' => 'precio', 'valor' => $encontrado[0], 'unidad' => $unidad, 'escrita' => $encontrado[1]];
            }
        }

        return $afirmaciones;
    }

    /**
     * Las afirmaciones del texto cuyo valor no tiene respaldo.
     *
     * Una cifra `v` tiene respaldo si existe `t` en `$cifras` con |v − t| dentro de la tolerancia, o si es
     * `t × q` o `t ÷ q` con `q` un entero entre 2 y 10.000 de `$cifras` o de `$enteros_de_contexto` (una
     * presentación: 5 cajas = 30 botellas; $63.000 la caja = $10.500 la botella; 6 × $17.000 = $102.000).
     *
     * @param  string  $texto
     * @param  array<int, float|int>  $cifras  Lo que devolvieron las herramientas del turno (y lo que dijo la persona).
     * @param  array<int, float|int>  $enteros_de_contexto  Enteros que valen sólo como multiplicador o divisor.
     * @param  array<int, float|int>  $stocks  Los stocks que devolvieron las consultas del turno (cifras_de_stock()): un stock afirmado también tiene respaldo si es la suma de varios de ellos.
     * @return array<int, array{tipo: string, valor: float, unidad: string, escrita: string}> Vacío = todo respaldado.
     */
    public static function sin_respaldo(string $texto, array $cifras, array $enteros_de_contexto = [], array $stocks = []): array
    {
        // Los posibles multiplicadores: enteros de 2 a 10.000, de las cifras y del contexto, sin repetir.
        $multiplicadores = [];

        foreach (array_merge($cifras, $enteros_de_contexto) as $cifra) {

            $entero = (int) round((float) $cifra);

            if ($entero >= 2 && $entero <= 10000 && abs((float) $cifra - $entero) < 0.0001) {

                $multiplicadores[$entero] = $entero;
            }
        }

        $sumas = self::sumas_de_stock($stocks);

        $sin_respaldo = [];

        foreach (self::afirmaciones($texto) as $afirmacion) {

            $tolerancia = $afirmacion['tipo'] === 'precio' ? self::TOLERANCIA_DE_PRECIO : self::TOLERANCIA_DE_STOCK;

            if ($afirmacion['tipo'] === 'stock' && self::es_una_suma((float) $afirmacion['valor'], $sumas, $tolerancia)) {

                continue;
            }

            if (! self::tiene_respaldo((float) $afirmacion['valor'], $cifras, $multiplicadores, $tolerancia)
                && ! ($afirmacion['tipo'] === 'precio' && self::es_un_precio_calculado((float) $afirmacion['valor'], $cifras, $tolerancia))) {

                $sin_respaldo[] = $afirmacion;
            }
        }

        return $sin_respaldo;
    }

    /**
     * La nota que se le agrega al modelo para el reintento: le dice qué cifras no salieron de ninguna
     * consulta y qué tiene que hacer.
     *
     * @param  array<int, array{tipo: string, valor: float, unidad: string, escrita: string}>  $sin_respaldo
     * @return string
     */
    public static function nota_para_reintentar(array $sin_respaldo): string
    {
        $escritas = [];

        foreach ($sin_respaldo as $afirmacion) {

            $escritas[$afirmacion['escrita']] = $afirmacion['escrita'];
        }

        return '[El sistema detectó stock o precios de artículos que no salen de ninguna consulta de esta respuesta: ' . implode(', ', $escritas)
            . '. Antes de contestar, consultá cada artículo que nombrás con consultar_stock_de_articulos y usá solo los números que devuelva.'
            . ' Si no coinciden con lo que dijiste antes, decí que el dato anterior estaba mal y dá el verificado, sin inventar por qué.]';
    }

    /**
     * El texto sin las oraciones (o renglones de lista) que tienen una afirmación sin respaldo, con el aviso
     * en un párrafo aparte. Si no queda nada, sólo el aviso.
     *
     * @param  string  $texto
     * @param  array<int, array{tipo: string, valor: float, unidad: string, escrita: string}>  $sin_respaldo
     * @return string
     */
    public static function texto_seguro(string $texto, array $sin_respaldo): string
    {
        // Las oraciones a sacar, por su texto original.
        $a_sacar = [];

        foreach ($sin_respaldo as $afirmacion) {

            $a_sacar[$afirmacion['unidad']] = true;
        }

        $renglones_que_quedan = [];

        foreach (preg_split('/\R/u', $texto) as $renglon) {

            if (trim($renglon) === '') {

                continue;
            }

            $oraciones_que_quedan = [];

            foreach (self::oraciones_del_renglon($renglon) as $oracion) {

                if (! isset($a_sacar[$oracion])) {

                    $oraciones_que_quedan[] = $oracion;
                }
            }

            if (count($oraciones_que_quedan)) {

                $renglones_que_quedan[] = implode(' ', $oraciones_que_quedan);
            }
        }

        if (! count($renglones_que_quedan)) {

            return self::AVISO_SIN_VERIFICAR;
        }

        return implode("\n", $renglones_que_quedan) . "\n\n" . self::AVISO_SIN_VERIFICAR;
    }

    // ---------------------------------------------------------------------
    // Internos
    // ---------------------------------------------------------------------

    /**
     * Las sumas posibles de los stocks consultados: la de cualquier subconjunto si son hasta 12, y si son más sólo
     * el total (el costo es 2^n).
     *
     * @param  array<int, float|int>  $stocks
     * @return array<int, float>
     */
    protected static function sumas_de_stock(array $stocks): array
    {
        $stocks = array_values(array_filter(array_map('floatval', $stocks), function ($stock) {
            return $stock > 0;
        }));

        if (count($stocks) < 2) {

            return [];
        }

        if (count($stocks) > self::MAXIMO_DE_STOCKS_PARA_SUBCONJUNTOS) {

            return [array_sum($stocks)];
        }

        // Las sumas alcanzables, sin repetir (se redondean para no acumular error de coma flotante).
        $sumas = [0.0];

        foreach ($stocks as $stock) {

            foreach ($sumas as $suma) {

                $nueva = round($suma + $stock, 4);

                $sumas[] = $nueva;
            }

            $sumas = array_values(array_unique($sumas));
        }

        return $sumas;
    }

    /**
     * true si el valor es alguna de las sumas.
     *
     * @param  float  $valor
     * @param  array<int, float>  $sumas
     * @param  float  $tolerancia
     * @return bool
     */
    protected static function es_una_suma(float $valor, array $sumas, float $tolerancia): bool
    {
        foreach ($sumas as $suma) {

            if ($suma > 0 && abs($valor - $suma) <= $tolerancia) {

                return true;
            }
        }

        return false;
    }

    /**
     * Junta el valor de cada clave `stock` numérica, en profundidad.
     *
     * @param  mixed  $valor
     * @param  array<int, float>  $stocks  Se completa por referencia.
     * @param  int  $profundidad
     * @return void
     */
    protected static function juntar_stocks($valor, array &$stocks, int $profundidad): void
    {
        if ($profundidad > self::PROFUNDIDAD_MAXIMA || ! (is_array($valor) || is_object($valor))) {

            return;
        }

        foreach ((array) $valor as $clave => $hijo) {

            if ($clave === 'stock' && is_numeric($hijo)) {

                $stocks[] = (float) $hijo;

                continue;
            }

            self::juntar_stocks($hijo, $stocks, $profundidad + 1);
        }
    }

    /**
     * Recorre en profundidad lo que devolvió una herramienta y junta sus números.
     *
     * @param  mixed  $valor
     * @param  array<string, float>  $encontradas  Se completa por referencia.
     * @param  int  $profundidad
     * @return void
     */
    protected static function juntar_cifras($valor, array &$encontradas, int $profundidad): void
    {
        if ($profundidad > self::PROFUNDIDAD_MAXIMA) {

            return;
        }

        if (is_array($valor) || is_object($valor)) {

            foreach ((array) $valor as $hijo) {

                self::juntar_cifras($hijo, $encontradas, $profundidad + 1);
            }

            return;
        }

        if (is_int($valor) || is_float($valor)) {

            $encontradas[(string) round((float) $valor, 4)] = (float) $valor;

            return;
        }

        if (! is_string($valor) || $valor === '') {

            return;
        }

        // Todo número embebido en un texto, interpretado de las formas posibles.
        if (preg_match_all('/\d+(?:[.,]\d+)*/u', $valor, $coincidencias)) {

            foreach ($coincidencias[0] as $numero) {

                foreach (self::interpretaciones_de($numero) as $interpretacion) {

                    $encontradas[(string) round($interpretacion, 4)] = $interpretacion;
                }
            }
        }
    }

    /**
     * Las lecturas posibles de un número escrito con puntos y comas: «18.856» es 18856 (miles) o 18,856
     * (decimal); «48.902,15» sólo puede ser 48902,15.
     *
     * @param  string  $numero  Sólo dígitos, puntos y comas.
     * @return array<int, float>
     */
    protected static function interpretaciones_de(string $numero): array
    {
        $tiene_punto = strpos($numero, '.') !== false;
        $tiene_coma  = strpos($numero, ',') !== false;

        if (! $tiene_punto && ! $tiene_coma) {

            return [(float) $numero];
        }

        // Los dos separadores: el último es el decimal.
        if ($tiene_punto && $tiene_coma) {

            $decimal = strrpos($numero, '.') > strrpos($numero, ',') ? '.' : ',';
            $miles   = $decimal === '.' ? ',' : '.';

            return [(float) str_replace($decimal, '.', str_replace($miles, '', $numero))];
        }

        // Un solo tipo de separador.
        $separador = $tiene_punto ? '.' : ',';
        $partes    = explode($separador, $numero);
        $sin_miles = (float) implode('', $partes);

        // Varios separadores iguales: son miles.
        if (count($partes) > 2) {

            return [$sin_miles];
        }

        $decimal = (float) ($partes[0] . '.' . $partes[1]);

        // Tres dígitos después del separador: puede ser miles o decimal.
        if (strlen($partes[1]) === 3) {

            return [$sin_miles, $decimal];
        }

        return [$decimal];
    }

    /**
     * Un número en formato argentino («18.856», «1.234,50», «2,5», «2.5») como float.
     *
     * @param  string  $numero
     * @return float
     */
    protected static function numero_argentino(string $numero): float
    {
        // Con puntos de miles (grupos de tres) y quizá coma decimal.
        if (preg_match('/^\d{1,3}(?:\.\d{3})+(?:,\d+)?$/', $numero) === 1) {

            return (float) str_replace(',', '.', str_replace('.', '', $numero));
        }

        return (float) str_replace(',', '.', $numero);
    }

    /**
     * Las unidades de análisis del texto: cada renglón y, dentro de él, cada oración.
     *
     * @param  string  $texto
     * @return array<int, string>
     */
    protected static function unidades_del_texto(string $texto): array
    {
        $unidades = [];

        foreach (preg_split('/\R/u', $texto) as $renglon) {

            foreach (self::oraciones_del_renglon($renglon) as $oracion) {

                $unidades[] = $oracion;
            }
        }

        return $unidades;
    }

    /**
     * Las oraciones de un renglón, cortadas donde un fin de oración va seguido de un espacio (los puntos
     * de «$18.856» no cortan: no tienen espacio después).
     *
     * @param  string  $renglon
     * @return array<int, string>
     */
    protected static function oraciones_del_renglon(string $renglon): array
    {
        $renglon = trim($renglon);

        if ($renglon === '') {

            return [];
        }

        $oraciones = preg_split('/(?<=[.!?…])\s+/u', $renglon, -1, PREG_SPLIT_NO_EMPTY);

        if (! is_array($oraciones)) {

            return [$renglon];
        }

        return array_map('trim', $oraciones);
    }

    /**
     * Las cantidades de stock que dice una oración: [valor, como lo escribió].
     *
     * @param  string  $oracion  Sin símbolos de formato.
     * @return array<int, array{0: float, 1: string}>
     */
    protected static function stocks_de(string $oracion): array
    {
        $encontrados = [];

        // «hay 10 unidades», «tiene 2 cajas»: cantidad con su unidad, y una señal de stock en la oración.
        if (preg_match(self::SENAL_DE_STOCK, $oracion) === 1
            && preg_match_all('/(?<![\p{L}\d$])(' . self::NUMERO . ')\s*(?:' . self::UNIDADES . ')(?![\p{L}\d])/iu', $oracion, $coincidencias, PREG_SET_ORDER)) {

            foreach ($coincidencias as $coincidencia) {

                $encontrados[$coincidencia[1]] = [self::numero_argentino($coincidencia[1]), trim($coincidencia[0])];
            }
        }

        // «stock: 5», «stock de 5».
        if (preg_match_all('/\bstock\b\D{0,4}(' . self::NUMERO . ')/iu', $oracion, $coincidencias, PREG_SET_ORDER)) {

            foreach ($coincidencias as $coincidencia) {

                $encontrados[$coincidencia[1]] = [self::numero_argentino($coincidencia[1]), trim($coincidencia[0])];
            }
        }

        // «5 en stock».
        if (preg_match_all('/(?<![\p{L}\d$])(' . self::NUMERO . ')\s*en stock/iu', $oracion, $coincidencias, PREG_SET_ORDER)) {

            foreach ($coincidencias as $coincidencia) {

                $encontrados[$coincidencia[1]] = [self::numero_argentino($coincidencia[1]), trim($coincidencia[0])];
            }
        }

        return array_values($encontrados);
    }

    /**
     * Los precios en pesos que dice una oración que habla del precio de un artículo: [valor, como lo escribió].
     *
     * @param  string  $oracion  Sin símbolos de formato.
     * @return array<int, array{0: float, 1: string}>
     */
    protected static function precios_de(string $oracion): array
    {
        if (preg_match(self::SENAL_DE_PRECIO, $oracion) !== 1) {

            return [];
        }

        $encontrados = [];

        if (preg_match_all('/\$\s?(\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?|\d+(?:,\d{1,2})?)/u', $oracion, $coincidencias, PREG_SET_ORDER)) {

            foreach ($coincidencias as $coincidencia) {

                $valor = (float) str_replace(',', '.', str_replace('.', '', $coincidencia[1]));

                $encontrados[$coincidencia[0]] = [$valor, trim($coincidencia[0])];
            }
        }

        return array_values($encontrados);
    }

    /**
     * true si un precio se calcula desde las cifras del turno: (a) UNA cifra más o menos un porcentaje (recargo, descuento,
     * IVA), donde el porcentaje es una cifra del turno (o dicha por la persona, que entra en `$cifras`) entre 0 y 100, o el IVA
     * (21 / 10,5) aunque nadie lo haya dicho; (b) la suma o la diferencia de dos cifras (el margen por unidad). Nunca combina
     * más de una cifra con un porcentaje ni más de dos cifras entre sí.
     *
     * @param  float  $valor
     * @param  array<int, float|int>  $cifras
     * @param  float  $tolerancia
     * @return bool
     */
    protected static function es_un_precio_calculado(float $valor, array $cifras, float $tolerancia): bool
    {
        $cifras = array_values(array_map('floatval', $cifras));

        // Los porcentajes posibles: el IVA y las cifras del turno de 0 a 100 (sin repetir).
        $porcentajes = [];

        foreach (array_merge(self::PORCENTAJES_DE_IVA, $cifras) as $porcentaje) {

            if ($porcentaje > 0 && $porcentaje <= 100) {

                $porcentajes[(string) round($porcentaje, 4)] = (float) $porcentaje;
            }
        }

        foreach ($cifras as $cifra) {

            foreach ($porcentajes as $porcentaje) {

                if (abs($valor - $cifra * (1 + $porcentaje / 100)) <= $tolerancia
                    || abs($valor - $cifra * (1 - $porcentaje / 100)) <= $tolerancia) {

                    return true;
                }
            }
        }

        // Pares: suma o diferencia de dos cifras, acotado para no explotar con una consulta enorme.
        if (count($cifras) > self::MAXIMO_DE_CIFRAS_PARA_PARES) {

            return false;
        }

        foreach ($cifras as $indice => $una) {

            foreach ($cifras as $otra_indice => $otra) {

                if ($indice === $otra_indice) {

                    continue;
                }

                if (abs($valor - ($una + $otra)) <= $tolerancia || abs($valor - ($una - $otra)) <= $tolerancia) {

                    return true;
                }
            }
        }

        return false;
    }

    /**
     * true si el valor sale de alguna de las cifras (igual, o por una presentación).
     *
     * @param  float  $valor
     * @param  array<int, float|int>  $cifras
     * @param  array<int, int>  $multiplicadores  Enteros de 2 a 10.000 que valen como presentación.
     * @param  float  $tolerancia
     * @return bool
     */
    protected static function tiene_respaldo(float $valor, array $cifras, array $multiplicadores, float $tolerancia): bool
    {
        foreach ($cifras as $cifra) {

            if (abs($valor - (float) $cifra) <= $tolerancia) {

                return true;
            }
        }

        foreach ($cifras as $cifra) {

            foreach ($multiplicadores as $multiplicador) {

                if (abs($valor - (float) $cifra * $multiplicador) <= $tolerancia
                    || abs($valor - (float) $cifra / $multiplicador) <= $tolerancia) {

                    return true;
                }
            }
        }

        return false;
    }
}
