<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

/**
 * BUSCAR POR LAS PALABRAS DEL DUEÑO Y NO POR LA FRASE ENTERA (misión asistente-altas-y-conversacion,
 * 16/10/2026).
 *
 * 🔴 EL CASO REAL. En demo3 (conv 11, prueba por WhatsApp del 16/10/2026) el dueño pidió "un combo
 * con la ducha gloa y el flexible" y el asistente contestó "no aparece ninguna ducha Gloa", con
 * DUCHA DE MANO METAL GLOA en el catálogo —la misma que había encontrado en otras conversaciones—.
 * Todas las búsquedas de artículos del asistente hacían `name LIKE '%ducha gloa%'`: la frase entera,
 * pegada. El dueño no dice el nombre como está cargado: dice dos o tres palabras sueltas, en otro
 * orden, en plural ("duchas"), con "de" en el medio o sin él.
 *
 * Ahora un registro aparece si tiene LA FRASE ENTERA (lo de antes, tal cual) O CADA UNA de las
 * palabras que importan en alguna de las columnas, en cualquier orden. Es un superconjunto de lo de
 * antes: nada que se encontraba deja de encontrarse. Los resolvers que eligen UN registro siguen
 * desempatando como siempre (uno solo, o el nombre exacto, o "faltan" con las opciones).
 *
 * Qué palabras importan (palabras()):
 *   - se sacan los conectores ("de", "la", "con", "para"...): "cinta de embalar" encuentra
 *     "CINTA EMBALAR TRANSPARENTE";
 *   - el plural se recorta ("duchas" → "ducha", "llaves" → "llav", "martillos" → "martillo"): el
 *     LIKE es por pedazo, así que el tronco más corto encuentra el singular;
 *   - los comodines del LIKE se escapan, palabra por palabra (molde:
 *     CriteriosDeOfertaService::articulos_que_matchean()).
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class BusquedaPorPalabrasIaHelper
{
    /** Conectores que el dueño pone y el nombre cargado casi nunca tiene. */
    const PALABRAS_VACIAS = [
        'de', 'del', 'la', 'las', 'el', 'los', 'lo', 'y', 'e', 'o', 'u', 'con', 'sin', 'para', 'por',
        'x', 'a', 'al', 'en', 'un', 'una', 'unos', 'unas', 'que', 'q',
        // P1 (asistente-diario-20261213-b): la medida va en el número («14 × 2 pulgadas» es «14x2»), la unidad no está en el nombre cargado.
        'pulgada', 'pulgadas', 'pulg',
    ];

    /**
     * Frases que se dicen de una forma y se cargan de otra (P1, asistente-diario-20261213-b: San Cayetano). Se aplican sobre el texto ya en
     * minúscula y sin símbolos, ANTES de cortarlo en palabras: «auto perforante» es la palabra «autoperforante» y «punta mecha» es el «P/M»
     * de los nombres de ferretería («TORN, AUTOP, P/M MET, VUL, 14X2 (BF)»).
     *
     * @var array<string, string>  patrón => reemplazo
     */
    const FRASES_EQUIVALENTES = [
        '/(?<![\p{L}\p{N}])auto\s+perforantes?(?![\p{L}\p{N}])/u'   => 'autoperforante',
        '/(?<![\p{L}\p{N}])punta\s+de\s+mecha(?![\p{L}\p{N}])/u'  => 'p/m',
        '/(?<![\p{L}\p{N}])punta\s+mecha(?![\p{L}\p{N}])/u'        => 'p/m',
        '/(?<![\p{L}\p{N}])pta\.?\s+mecha(?![\p{L}\p{N}])/u'       => 'p/m',
    ];

    /**
     * Cómo se abrevia en el catálogo una palabra larga (P1): palabra del pedido (ya sin plural) => abreviaturas con las que puede estar cargada.
     * Una abreviatura sólo cuenta con BORDE A LA DERECHA (seguida de coma, punto, espacio, guion o fin del nombre): «tornillo» encuentra
     * «TORN, …» pero no «TORNO DE BANCO». Una entrada con espacio («punta mecha») es la forma larga de un código corto y se busca como
     * palabras sueltas en orden.
     *
     * @var array<string, array<int, string>>
     */
    const ABREVIATURAS = [
        'tornillo'       => ['torn'],
        'autoperforante' => ['autop', 'autoperf'],
        'arandela'       => ['arand'],
        'galvanizado'    => ['galv'],
        'hexagonal'      => ['hex', 'exagonal'],
        'cabeza'         => ['cab'],
        'metal'          => ['met'],
        'madera'         => ['mad'],
        'p/m'            => ['punta mecha'],
        // T5 / S7 (asistente-diario-20261216): los calefones «eléctricos» se cargan «C/RES.» (con resistencia); con y sin tilde, en las dos formas.
        'eléctrico'      => ['c/res', 'c/resist', 'c/resistencia'],
        'electrico'      => ['c/res', 'c/resist', 'c/resistencia'],
        'eléctrica'      => ['c/res', 'c/resist', 'c/resistencia'],
        'electrica'      => ['c/res', 'c/resist', 'c/resistencia'],
    ];

    /** Lo más largo que puede ser un texto para buscarlo también como código compacto (P4 de asistente-diario-20261130). */
    const LARGO_MAXIMO_PARA_COMPACTAR = 60;

    /** Cuántas palabras código-like de una búsqueda se buscan además por su forma compacta (rendimiento). */
    const MAXIMO_DE_CODIGOS_COMPACTOS = 3;

    /** Un tronco más corto que esto encuentra cualquier cosa: no se recorta el plural. */
    const LARGO_MINIMO_DEL_TRONCO = 3;

    /**
     * Le agrega a la consulta el filtro por el texto que dijo la persona: la frase entera en alguna
     * columna, o cada palabra que importa en la PRIMERA columna (el nombre). Con texto vacío no
     * filtra nada.
     *
     * 🔴 LAS PALABRAS SUELTAS SE BUSCAN SOLO EN EL NOMBRE (chequeo independiente, 16/10/2026). Con
     * las palabras también contra el código de barras y el de proveedor, un número corto del pedido
     * ("pintura blanca 4 litros") encajaba en el código de casi cualquier artículo, y un artículo que
     * no tenía nada que ver quedaba como único candidato. Los códigos se siguen buscando como siempre:
     * por la frase entera.
     *
     * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder  $query
     * @param  string  $texto
     * @param  array<int, string>  $columnas  Las columnas donde buscar la frase; la primera es el nombre ('name', 'articles.name'...).
     * @return \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     */
    public static function filtrar($query, $texto, array $columnas)
    {
        $texto = trim((string) $texto);

        if ($texto === '' || !count($columnas)) {

            return $query;
        }

        $palabras = self::palabras($texto);

        $nombre = array_values($columnas)[0];

        // Si la frase entera es un código («CR-FB109», «FB 202»), también se busca sin guiones ni espacios.
        // Misión asistente-diario-20261201 (P2): un número dictado partido («58 786») también cuenta como código junto.
        $compacto_de_la_frase = self::compacto_de_la_frase($texto);

        // El número partido unido, sólo si la frase ES eso: habilita además la igualdad con el código propio (sku).
        $numero_partido = self::numero_partido($texto);

        // La columna del código propio (sku) con el prefijo de tabla de provider_code; null si no se busca en artículos.
        $columna_sku = self::columna_sku($columnas);

        // K6 (asistente-diario-20261211): un número suelto («619») también es el «6/19» del nombre; ver numero_suelto().
        $numero_suelto = self::numero_suelto($texto);

        return $query->where(function ($sub) use ($texto, $palabras, $columnas, $nombre, $compacto_de_la_frase, $numero_partido, $columna_sku, $numero_suelto) {

            // La frase entera, como siempre, y en forma compacta si es un código.
            $sub->where(function ($frase) use ($texto, $columnas, $compacto_de_la_frase, $numero_partido, $columna_sku, $numero_suelto, $nombre) {

                self::alguna_columna($frase, $texto, $columnas);

                // K6: el número suelto contra el NOMBRE sin separadores («PIEDRAS 6/19» → «piedras619»). Sólo el nombre: contra los códigos
                // un número corto encajaba en cualquier cosa (el problema del 16/10 con los números cortos).
                if (!is_null($numero_suelto)) {

                    $frase->orWhereRaw(self::sql_compacto($nombre) . ' LIKE ?', ['%' . $numero_suelto . '%']);
                }

                if (!is_null($compacto_de_la_frase)) {

                    self::alguna_columna_compacta($frase, $compacto_de_la_frase, $columnas);
                }

                // El código propio se compara por igualdad con el número unido («58786»), nunca por LIKE.
                if (!is_null($numero_partido) && !is_null($columna_sku)) {

                    $frase->orWhere($columna_sku, '=', $numero_partido);
                }
            });

            /*
             * O cada palabra en el nombre. Con una sola palabra igual a la frase no suma nada, pero
             * con el plural recortado ("duchas") sí: por eso no se saltea.
             */
            if (count($palabras)) {

                $sub->orWhere(function ($todas) use ($palabras, $nombre, $columnas) {

                    // Cuántas palabras código-like se llevan la búsqueda compacta (el resto sólo busca en el nombre).
                    $codigos_compactos = 0;

                    foreach ($palabras as $palabra) {

                        $compacto = $codigos_compactos < self::MAXIMO_DE_CODIGOS_COMPACTOS ? self::compacto($palabra) : null;

                        if (is_null($compacto)) {

                            // K6: una palabra que es un número de 3 a 6 dígitos («piedra 619») también es el «6/19» del NOMBRE.
                            $numero_de_la_palabra = self::numero_suelto($palabra);

                            if (!is_null($numero_de_la_palabra)) {

                                $todas->where(function ($numero) use ($nombre, $palabra, $numero_de_la_palabra) {

                                    self::donde_la_palabra($numero, $nombre, $palabra);

                                    $numero->orWhereRaw(self::sql_compacto($nombre) . ' LIKE ?', ['%' . $numero_de_la_palabra . '%']);
                                });

                                continue;
                            }

                            self::donde_la_palabra($todas, $nombre, $palabra);

                            continue;
                        }

                        $codigos_compactos++;

                        // Un código: en el nombre como lo dijo, o compacto en el nombre y en los códigos del artículo.
                        $todas->where(function ($codigo) use ($palabra, $compacto, $nombre, $columnas) {

                            self::donde_la_palabra($codigo, $nombre, $palabra);

                            self::alguna_columna_compacta($codigo, $compacto, $columnas);
                        });
                    }
                });
            }
        });
    }

    /**
     * Ordena primero lo que tiene la FRASE ENTERA (lo que se encontraba antes), y después lo que
     * encaja solo por palabras. Se llama ANTES del orderBy de siempre: con un tope de filas, lo que
     * encaja por frase no puede quedar afuera por lo que encaja por palabras.
     *
     * Las columnas las pone el código que llama (nunca la persona); el texto viaja como binding.
     *
     * @param  mixed  $query
     * @param  string  $texto
     * @param  array<int, string>  $columnas
     * @return mixed
     */
    public static function ordenar_por_frase($query, $texto, array $columnas)
    {
        $texto = trim((string) $texto);

        if ($texto === '' || !count($columnas)) {

            return $query;
        }

        $escapado = '%' . addcslashes($texto, '%_\\') . '%';

        $condiciones = [];
        $bindings = [];

        // Misión asistente-diario-20261208 (I3): con tilde en la frase, también la variante sin tilde (no depende de la collation).
        $patrones = self::patrones_con_y_sin_tilde($escapado);

        foreach ($columnas as $columna) {

            foreach ($patrones as $patron) {

                $condiciones[] = $columna . ' LIKE ?';
                $bindings[] = $patron;
            }
        }

        // Un código dicho sin guiones («QB202») también cuenta como la frase entera: el exacto primero.
        $compacto = self::compacto_de_la_frase($texto);

        if (!is_null($compacto)) {

            foreach ($columnas as $columna) {

                $condiciones[] = self::sql_compacto($columna) . ' LIKE ?';
                $bindings[] = '%' . addcslashes($compacto, '%_\\') . '%';
            }
        }

        // Misión asistente-diario-20261201 (P2): el código propio igual al número partido unido también es la frase.
        $numero_partido = self::numero_partido($texto);
        $columna_sku    = self::columna_sku($columnas);

        if (!is_null($numero_partido) && !is_null($columna_sku)) {

            $condiciones[] = $columna_sku . ' = ?';
            $bindings[] = $numero_partido;
        }

        return $query->orderByRaw('CASE WHEN (' . implode(' OR ', $condiciones) . ') THEN 0 ELSE 1 END', $bindings);
    }

    /**
     * Los candidatos que tienen la frase entera en alguna de las columnas (lo que encontraba la
     * búsqueda de antes), comparando sin acentos ni mayúsculas. Vacío si todos encajan solo por
     * palabras.
     *
     * @param  iterable  $candidatos  Filas con esas columnas (modelos o stdClass).
     * @param  string  $texto
     * @param  array<int, string>  $columnas  Sin prefijo de tabla ('name', 'bar_code'...).
     * @return array
     */
    public static function por_frase($candidatos, $texto, array $columnas)
    {
        $frase = self::normalizar($texto);

        // Si la frase es un código, también vale el código compacto con borde de dígito (P4 de asistente-diario-20261130).
        // Misión asistente-diario-20261201 (P2): también el número dictado partido («58 786» → «58786»).
        $compacto = self::compacto_de_la_frase($texto);

        $numero_partido = self::numero_partido($texto);

        // K6: un número suelto de 3 a 6 dígitos cuenta como la frase si es el «6/19» (entero, con borde) del nombre.
        $numero_suelto = self::numero_suelto($texto);

        // L4: el nombre en singular o plural igual al dicho («ADOBES» = «ADOBE») cuenta como la frase en la primera columna (el nombre).
        $columna_del_nombre = count($columnas) ? array_values($columnas)[0] : null;

        $con_la_frase = [];

        foreach ($candidatos as $candidato) {

            // El código propio (sku) del candidato, si lo trae, igual al número partido unido.
            if (!is_null($numero_partido) && isset($candidato->sku) && self::sin_separadores(self::normalizar((string) $candidato->sku)) === $numero_partido) {

                $con_la_frase[] = $candidato;

                continue;
            }

            foreach ($columnas as $columna) {

                $valor = isset($candidato->{$columna}) ? self::normalizar((string) $candidato->{$columna}) : '';

                /*
                 * Un código («QB202») sólo cuenta si está entero: sin un dígito pegado («BT-QB2020» es otro código).
                 * Lo que no es un código se compara como siempre, por la frase tal cual.
                 */
                $la_tiene = is_null($compacto)
                    ? ($frase !== '' && $valor !== '' && mb_strpos($valor, $frase) !== false)
                    : ($valor !== '' && self::contiene_con_borde(self::sin_separadores($valor), $compacto));

                if ($la_tiene) {

                    $con_la_frase[] = $candidato;

                    continue 2;
                }
            }

            if (!is_null($columna_del_nombre) && isset($candidato->{$columna_del_nombre})) {

                $nombre_del_candidato = (string) $candidato->{$columna_del_nombre};

                if (self::mismo_nombre_salvo_plural($nombre_del_candidato, $texto)
                    || (!is_null($numero_suelto) && self::contiene_el_numero_separado(self::normalizar($nombre_del_candidato), $numero_suelto))) {

                    $con_la_frase[] = $candidato;
                }
            }
        }

        return $con_la_frase;
    }

    /**
     * true si el nombre es lo que dijo la persona salvo el plural: palabra por palabra iguales, o una es la otra más «s» / «es».
     *
     * 🔴 EL CASO REAL (L4, San Cayetano, conversación 67): «ADOBES» no encontraba «ADOBE» para un ajuste de stock: el plural no es un
     * pedazo del singular, así que entre «ADOBE» y «ADOBE CEMENTO» no había candidato único y la comparación exacta tampoco igualaba
     * plural con singular. «ADOBE CEMENTO» NO es lo mismo que «ADOBES» (sobra una palabra).
     *
     * @param  string  $nombre  El nombre cargado.
     * @param  string  $texto  Lo que dijo la persona.
     * @return bool
     */
    public static function mismo_nombre_salvo_plural($nombre, $texto)
    {
        $del_nombre = self::palabras_sin_recortar($nombre);
        $del_texto  = self::palabras_sin_recortar($texto);

        if (!count($del_nombre) || count($del_nombre) !== count($del_texto)) {

            return false;
        }

        foreach ($del_nombre as $indice => $palabra) {

            $otra = $del_texto[$indice];

            if ($palabra === $otra) {

                continue;
            }

            $es_plural_de_la_otra = $palabra === $otra . 's' || $palabra === $otra . 'es' || $otra === $palabra . 's' || $otra === $palabra . 'es';

            // Sólo palabras de letras: un código o una medida («3m», «10mm») no tiene plural.
            if (!$es_plural_de_la_otra || !preg_match('/^\p{L}+$/u', $palabra) || !preg_match('/^\p{L}+$/u', $otra)) {

                return false;
            }
        }

        return true;
    }

    /**
     * Las palabras que importan de un texto, en orden, SIN recortar el plural (las mismas que palabras() menos el recorte de la «s»).
     *
     * @param  string  $texto
     * @return array<int, string>
     */
    protected static function palabras_sin_recortar($texto)
    {
        $partes = preg_split('/[\s,;]+/u', self::con_frases_equivalentes(self::sin_simbolos(mb_strtolower(trim((string) $texto)))), -1, PREG_SPLIT_NO_EMPTY);

        $palabras = [];

        foreach ($partes as $parte) {

            $parte = trim(self::normalizar($parte), "\"'“”‘’.:()¿?¡!");

            if ($parte === '' || in_array($parte, self::PALABRAS_VACIAS, true)) {

                continue;
            }

            $palabras[] = $parte;
        }

        return $palabras;
    }

    /**
     * El texto, si es un número suelto de 3 a 6 dígitos («619»); null si no. Es lo que se busca también como el «6/19» de un nombre.
     *
     * @param  string  $texto
     * @return string|null
     */
    protected static function numero_suelto($texto)
    {
        $limpio = trim((string) $texto);

        return preg_match('/^\d{3,6}$/', $limpio) === 1 ? $limpio : null;
    }

    /**
     * true si el nombre (ya normalizado) trae ENTERO el número dado partido por separadores: «6/19», «6-19», «6.19» o «6 19» son «619», pero
     * «6/190» (que son 6190) y «61» no.
     *
     * Se recorren los renglones del nombre separados por espacios: cada uno que es sólo dígitos y separadores (`/ - .`) aporta sus dígitos, y
     * varios seguidos se juntan («6 19»). Con borde: la secuencia tiene que ser EXACTAMENTE el número, no una parte de uno más largo.
     *
     * @param  string  $nombre_normalizado
     * @param  string  $digitos  El número sin separadores.
     * @return bool
     */
    protected static function contiene_el_numero_separado($nombre_normalizado, $digitos)
    {
        $tokens = preg_split('/[\s,;()]+/u', (string) $nombre_normalizado, -1, PREG_SPLIT_NO_EMPTY);

        $cantidad = count($tokens);

        for ($desde = 0; $desde < $cantidad; $desde++) {

            $acumulado = '';

            for ($hasta = $desde; $hasta < $cantidad; $hasta++) {

                if (!preg_match('/^\d+(?:[\/.\-]\d+)*$/', $tokens[$hasta])) {

                    break;
                }

                $acumulado .= preg_replace('/[\/.\-]/', '', $tokens[$hasta]);

                if ($acumulado === (string) $digitos) {

                    return true;
                }

                if (strlen($acumulado) >= strlen((string) $digitos)) {

                    break;
                }
            }
        }

        return false;
    }

    /**
     * true si es seguro tomar SIN PREGUNTAR un artículo que encajó solo por palabras: cada palabra
     * está en su nombre, y cada palabra con números ("4", "10mm", "1/2") está como palabra entera del
     * nombre, no adentro de otra ("4" no encaja en "1/4" ni en "40"). Un número es casi siempre la
     * medida o la presentación: si no coincide entero, es otro artículo y se pregunta.
     *
     * @param  string  $nombre
     * @param  string  $texto
     * @return bool
     */
    public static function es_seguro($nombre, $texto)
    {
        $palabras = self::palabras($texto);

        if (!count($palabras)) {

            return false;
        }

        $nombre = self::normalizar($nombre);

        /* Se corta por espacios y separadores, no por "/" ni ".": "1/4" y "1.5" son UNA medida. */
        $tokens = array_map(function ($token) {
            return trim($token, "\"'.:");
        }, preg_split('/[\s,;()]+/u', $nombre, -1, PREG_SPLIT_NO_EMPTY));

        foreach ($palabras as $palabra) {

            $palabra = self::normalizar($palabra);

            if (preg_match('/\d/u', $palabra)) {

                if (!in_array($palabra, $tokens, true)) {

                    // Un código dicho sin guiones («qb202») también vale si está entero en el nombre («BT-QB 202»).
                    $compacto = self::compacto($palabra);

                    if (!is_null($compacto) && self::contiene_con_borde(self::sin_separadores($nombre), $compacto)) {

                        continue;
                    }

                    // K6: «619» es el «6/19» del nombre (entero, no «6/190» ni «61»).
                    if (!is_null(self::numero_suelto($palabra)) && self::contiene_el_numero_separado($nombre, $palabra)) {

                        continue;
                    }

                    return false;
                }

                continue;
            }

            // P1: la palabra larga también vale si el nombre la tiene abreviada con borde («tornillo» ↔ «TORN,»).
            if (mb_strpos($nombre, $palabra) === false && !self::esta_abreviada_en($nombre, $palabra)) {

                return false;
            }
        }

        return true;
    }

    /**
     * El texto como CÓDIGO COMPACTO («CR-FB 109» → «crfb109»), o null si no parece un código.
     *
     * 🔴 EL CASO REAL (Pescamayorista, WhatsApp, misión asistente-diario-20261130, P4): «CRFB109», «FB206» y
     * «FB202» no encontraban los artículos cargados como «CR-FB109», «BT-FB206» o «BT-FB 202»: se comparaba el
     * texto tal cual, con sus guiones y espacios. Compacto = minúsculas, sin acentos y sin espacios, guiones,
     * puntos, guiones bajos ni barras.
     *
     * Sólo es un código si son 1 a 4 letras, 2 o más dígitos y hasta 3 letras de cola (`crfb109`, `fb202`,
     * `zzp69`); así no se compactan las medidas («60x60», «10mm», «2.5»), los números sueltos («4 litros») ni
     * las frases. Un texto de más de 60 caracteres no se compacta.
     *
     * @param  string  $texto
     * @return string|null
     */
    public static function compacto($texto)
    {
        if (mb_strlen(trim((string) $texto)) > self::LARGO_MAXIMO_PARA_COMPACTAR) {

            return null;
        }

        $compacto = self::sin_separadores(self::normalizar($texto));

        return preg_match('/^[a-z]{1,4}\d{2,}[a-z]{0,3}$/', $compacto) === 1 ? $compacto : null;
    }

    /**
     * El número dictado PARTIDO como un solo código: «58 786» → «58786», «58.786» → «58786», «12 345 678» →
     * «12345678». Sólo si el texto entero son grupos de dígitos (el primero de 1 a 6, los siguientes de 3 en 3,
     * separados por espacio o punto) y quedan entre 4 y 13 dígitos; si no, null: «2 10», «60 x 60», «x 5 lts»,
     * «1/2 3/4», «2.5», «2 1000», «58786» (un solo grupo: ya se busca plano) y «pintura 58 786» no son un código.
     *
     * Misión asistente-diario-20261201 (P2): Ferre Total dictó «costo real de 58 786» y el artículo tenía el
     * código «58786» o «58-786»; la búsqueda sólo miraba la frase con su espacio.
     *
     * @param  string  $texto
     * @return string|null
     */
    public static function numero_partido($texto)
    {
        $normalizado = self::normalizar($texto);

        if (!preg_match('/^\d{1,6}(?:[ .]\d{3}){1,3}$/', $normalizado)) {

            return null;
        }

        $digitos = (string) preg_replace('/\D+/', '', $normalizado);

        $largo = strlen($digitos);

        return ($largo >= 4 && $largo <= 13) ? $digitos : null;
    }

    /**
     * El código compacto de la FRASE ENTERA: el de siempre (`compacto()`, un código con letras) o, si no lo es,
     * el número dictado partido (`numero_partido()`). Sólo para la frase entera: las palabras sueltas siguen
     * usando `compacto()` (un «25» o un «10» suelto nunca va a los códigos).
     *
     * @param  string  $texto
     * @return string|null
     */
    protected static function compacto_de_la_frase($texto)
    {
        $compacto = self::compacto($texto);

        return is_null($compacto) ? self::numero_partido($texto) : $compacto;
    }

    /**
     * La columna del código propio (`sku`) de artículos, con el prefijo de tabla de `provider_code`
     * ('articles.provider_code' → 'articles.sku'). null si la búsqueda no incluye los códigos de artículos
     * (clientes, proveedores, etc.): ahí no existe esa columna.
     *
     * @param  array<int, string>  $columnas
     * @return string|null
     */
    protected static function columna_sku(array $columnas)
    {
        foreach ($columnas as $columna) {

            if ($columna === 'provider_code' || substr((string) $columna, -14) === '.provider_code') {

                return substr($columna, 0, -13) . 'sku';
            }
        }

        return null;
    }

    /**
     * El texto ya normalizado sin espacios, guiones, puntos, guiones bajos ni barras.
     *
     * @param  string  $normalizado
     * @return string
     */
    protected static function sin_separadores($normalizado)
    {
        return (string) preg_replace('/[\s\-._\/]+/u', '', (string) $normalizado);
    }

    /**
     * true si el código compacto está en el texto compacto SIN un dígito pegado a ninguno de sus lados:
     * `fb202` está en «btfb202» y en «bt fb 202», pero no en «btfb2020» (otro código).
     *
     * @param  string  $pajar  Texto compacto donde buscar.
     * @param  string  $aguja  Código compacto.
     * @return bool
     */
    protected static function contiene_con_borde($pajar, $aguja)
    {
        $largo = strlen($aguja);
        $desde = 0;

        if ($largo === 0) {

            return false;
        }

        while (($posicion = strpos($pajar, $aguja, $desde)) !== false) {

            $antes   = $posicion > 0 ? $pajar[$posicion - 1] : '';
            $despues = isset($pajar[$posicion + $largo]) ? $pajar[$posicion + $largo] : '';

            if (!ctype_digit($antes) && !ctype_digit($despues)) {

                return true;
            }

            $desde = $posicion + 1;
        }

        return false;
    }

    /**
     * La expresión SQL que deja una columna sin espacios, guiones, puntos, guiones bajos ni barras.
     *
     * 🔴 `REPLACE` anidado y no una expresión regular: MySQL 5.7 no tiene `REGEXP_REPLACE` y los dos motores que
     * hay en producción la implementan distinto (mismo criterio que BuyerHelper::sql_solo_digitos()). La columna
     * la pone el código que llama, nunca la persona.
     *
     * @param  string  $columna  Columna ya calificada si hace falta ('articles.name').
     * @return string
     */
    protected static function sql_compacto($columna)
    {
        $expresion = $columna;

        foreach ([' ', '-', '.', '_', '/'] as $separador) {

            $expresion = "REPLACE(" . $expresion . ", '" . $separador . "', '')";
        }

        return $expresion;
    }

    /**
     * `(REPLACE(col1…) LIKE '%c%' OR REPLACE(col2…) LIKE '%c%' ...)`: el código compacto en alguna columna.
     *
     * @param  mixed  $query
     * @param  string  $compacto
     * @param  array<int, string>  $columnas
     * @return void
     */
    protected static function alguna_columna_compacta($query, $compacto, array $columnas)
    {
        $escapado = '%' . addcslashes((string) $compacto, '%_\\') . '%';

        foreach ($columnas as $columna) {

            $query->orWhereRaw(self::sql_compacto($columna) . ' LIKE ?', [$escapado]);
        }
    }

    /**
     * Minúsculas y sin acentos, como compara la base (collation _ci) y ConsultasSistemaIaHelper::normalize_text.
     *
     * Misión agente-mejoras-uso-real (E2 punto 6, 29/10/2026): además, los mismos símbolos que
     * sin_simbolos() (grados, comillas y la "x" entre medidas), con los espacios colapsados. Se aplica
     * igual a lo que dijo la persona y al nombre cargado, así que "90° 60x60" y "90 º 60 X 60" quedan
     * iguales de los dos lados.
     *
     * @param  string  $texto
     * @return string
     */
    public static function normalizar($texto)
    {
        $texto = strtr(mb_strtolower(trim((string) $texto)), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]);

        return trim((string) preg_replace('/\s+/u', ' ', self::sin_simbolos($texto)));
    }

    /**
     * LOS SÍMBOLOS CON LOS QUE EL AGENTE REESCRIBE UN NOMBRE (misión agente-mejoras-uso-real, E2
     * punto 6, 29/10/2026). En la CONV 11 de Pablo el agente buscó «tuboforte 1.8 ramal 90° 60x60» y el
     * artículo se llamaba «TUBOFORTE 1.8 RAMAL 90 º 60 X 60 MH»; y «H° carrocera» por «HºCARROCERA».
     * Por palabras, "90°" no está en "90 º" y "60x60" no está en "60 X 60": no encontraba la ficha.
     *
     *  - Los grados y el ordinal (°, º, ˚) pasan a espacio: "90°" → "90", "Hº" → "h".
     *  - Las comillas (rectas, tipográficas, el acento suelto) pasan a espacio: 1/2" → 1/2.
     *  - 🔴 UNA MEDIDA "N x M" ES UNA SOLA PALABRA, COMPACTA (revisión independiente, 30/10/2026): la
     *    "x" (o el ×) entre dos números se pega, con o sin espacios y en mayúscula o minúscula:
     *    "60 X 60" → "60x60", "76X5X50MM" → "76x5x50mm". La primera versión la SEPARABA ("60 x 60" y
     *    la "x" como palabra vacía), y entonces "ramal 60x60" quedaba en las palabras "ramal" y "60",
     *    que también están en «RAMAL 60X40»: es_seguro() lo daba por bueno y la ficha contestaba sobre
     *    OTRO artículo. Compacta, la medida se compara entera: "60x60" encuentra "60 X 60" y nunca
     *    "60X40". Del lado de la base, patron_like_de_la_palabra() la busca con los espacios que
     *    tenga el nombre cargado.
     *
     * Espera el texto ya en minúscula.
     *
     * @param  string  $texto
     * @return string
     */
    protected static function sin_simbolos($texto)
    {
        $texto = str_replace(['°', 'º', '˚', '"', '“', '”', '´', '`', '‘', '’', "''"], ' ', (string) $texto);

        return (string) preg_replace('/(\d)\s*[x×]\s*(?=\d)/u', '$1x', $texto);
    }

    /**
     * true si la palabra es una medida compacta de sin_simbolos(): números unidos por "x" ("60x60",
     * "76x5x50mm", "6x1 1/2" no: eso son dos palabras).
     *
     * @param  string  $palabra
     * @return bool
     */
    protected static function es_medida($palabra)
    {
        return preg_match('/^\d[\d.,\/]*(x\d[\d.,\/]*)+[a-z]*$/u', (string) $palabra) === 1;
    }

    /**
     * El patrón LIKE de una palabra para la base: `%palabra%` con los comodines escapados, y una medida
     * compacta con lugar para los espacios que tenga el nombre cargado ("60x60" → `%60%x%60%`, que
     * encuentra "60 X 60" y "60x60"). Es un prefiltro: el que decide si un candidato es el artículo
     * pedido es es_seguro() (o el match de la frase), que compara la medida entera.
     *
     * @param  string  $palabra
     * @return string
     */
    protected static function patron_like_de_la_palabra($palabra)
    {
        if (!self::es_medida($palabra)) {

            return '%' . addcslashes((string) $palabra, '%_\\') . '%';
        }

        $partes = [];

        foreach (explode('x', (string) $palabra) as $parte) {

            $partes[] = addcslashes($parte, '%_\\');
        }

        return '%' . implode('%x%', $partes) . '%';
    }

    /**
     * Las palabras que importan de lo que dijo la persona: en minúscula, sin conectores, sin
     * repetidas y con el plural recortado. Vacío si no queda ninguna ("de la").
     *
     * Misión agente-mejoras-uso-real (E2): antes de cortar, sin_simbolos() (grados, comillas y la "x"
     * entre medidas), para que "90° 60x60" busque "90" y "60" y encuentre "90 º 60 X 60".
     *
     * @param  string  $texto
     * @return array<int, string>
     */
    public static function palabras($texto)
    {
        $partes = preg_split('/[\s,;]+/u', self::con_frases_equivalentes(self::sin_simbolos(mb_strtolower(trim((string) $texto)))), -1, PREG_SPLIT_NO_EMPTY);

        $palabras = [];

        foreach ($partes as $parte) {

            // Las comillas y los puntos de los costados no son parte de la palabra ("gloa".).
            $parte = trim($parte, "\"'“”‘’.:()¿?¡!");

            if ($parte === '' || in_array($parte, self::PALABRAS_VACIAS, true)) {

                continue;
            }

            $palabras[] = self::sin_plural($parte);
        }

        return array_values(array_unique($palabras));
    }

    /**
     * Cambia las frases dichas de una forma por la forma en que se cargan (FRASES_EQUIVALENTES). Espera el texto en minúscula y sin símbolos.
     *
     * @param  string  $texto
     * @return string
     */
    protected static function con_frases_equivalentes($texto)
    {
        foreach (self::FRASES_EQUIVALENTES as $patron => $reemplazo) {

            $texto = (string) preg_replace($patron, $reemplazo, $texto);
        }

        return $texto;
    }

    /**
     * Los patrones LIKE de las abreviaturas de una palabra (P1), con el borde a la derecha: `%torn,%`, `%torn.%`, `%torn %`, `%torn-%` y
     * `%torn` (fin del nombre). Una forma larga con espacios («punta mecha») va como palabras sueltas en orden: `%punta%mecha%`.
     *
     * @param  string  $palabra  La palabra del pedido, ya en minúscula y sin plural.
     * @return array<int, string>  Vacío si la palabra no tiene abreviaturas.
     */
    protected static function patrones_de_abreviaturas($palabra)
    {
        if (!isset(self::ABREVIATURAS[$palabra])) {

            return [];
        }

        $patrones = [];

        foreach (self::ABREVIATURAS[$palabra] as $abreviatura) {

            if (strpos($abreviatura, ' ') !== false) {

                $partes = [];

                foreach (explode(' ', $abreviatura) as $parte) {

                    $partes[] = addcslashes($parte, '%_\\');
                }

                $patrones[] = '%' . implode('%', $partes) . '%';

                continue;
            }

            $base = '%' . addcslashes($abreviatura, '%_\\');

            foreach ([',%', '.%', ' %', '-%', ''] as $cola) {

                $patrones[] = $base . $cola;
            }
        }

        return $patrones;
    }

    /**
     * ¿Alguna abreviatura de la palabra está en el nombre (ya normalizado), con borde a ambos lados? (P1)
     * Una forma larga con espacios cuenta si están TODAS sus partes.
     *
     * @param  string  $nombre_normalizado
     * @param  string  $palabra
     * @return bool
     */
    protected static function esta_abreviada_en($nombre_normalizado, $palabra)
    {
        if (!isset(self::ABREVIATURAS[$palabra])) {

            return false;
        }

        foreach (self::ABREVIATURAS[$palabra] as $abreviatura) {

            $todas = true;

            foreach (explode(' ', $abreviatura) as $parte) {

                if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($parte, '/') . '(?![\p{L}\p{N}])/u', (string) $nombre_normalizado) !== 1) {

                    $todas = false;
                }
            }

            if ($todas) {

                return true;
            }
        }

        return false;
    }

    /**
     * ¿El nombre es una variante «de oferta» o «por bulto cerrado» («* OFERTA * … PRECIO IND X BULTO CERRADO»)? (P1)
     *
     * @param  string  $nombre
     * @return bool
     */
    public static function es_variante_de_oferta($nombre)
    {
        return preg_match('/(?<![\p{L}\p{N}])(oferta|bulto cerrado)(?![\p{L}\p{N}])/u', self::normalizar($nombre)) === 1;
    }

    /**
     * ¿Lo que dijo la persona pide una oferta o un bulto? («oferta tornillo 14x2 bulto cerrado»). Si no, entre la oferta y el artículo normal
     * se toma el normal. (P1)
     *
     * @param  string  $texto
     * @return bool
     */
    public static function pide_oferta_o_bulto($texto)
    {
        return preg_match('/(?<![\p{L}\p{N}])(oferta|ofertas|bulto|bultos)(?![\p{L}\p{N}])/u', self::normalizar($texto)) === 1;
    }

    /**
     * Las medidas o números del nombre (tokens con dígitos, cortados como en es_seguro(): «14x2», «1/2», «x12») que NO están entre las
     * palabras con dígitos del pedido. «TORN … 14X2 1/2 (BF)» frente a «… 14 × 2» tiene de más «1/2»: es otro artículo que comparte la
     * medida «14x2». «(BF)» no cuenta: no tiene dígitos. (P1)
     *
     * @param  string  $nombre
     * @param  string  $texto  Lo que dijo la persona.
     * @return array<int, string>
     */
    public static function numeros_de_mas($nombre, $texto)
    {
        $del_pedido = [];

        foreach (self::palabras($texto) as $palabra) {

            if (preg_match('/\d/u', $palabra)) {

                $del_pedido[] = self::normalizar($palabra);
            }
        }

        $de_mas = [];

        foreach (preg_split('/[\s,;()]+/u', self::normalizar($nombre), -1, PREG_SPLIT_NO_EMPTY) as $token) {

            $token = trim($token, "\"'.:");

            if ($token !== '' && preg_match('/\d/u', $token) && !in_array($token, $del_pedido, true) && !in_array($token, $de_mas, true)) {

                $de_mas[] = $token;
            }
        }

        return $de_mas;
    }

    /**
     * "duchas" → "ducha", "llaves" → "llav", "pinceles" → "pincel". Solo palabras de letras: un
     * código ("3m", "10mm", "ab12s") queda como está.
     *
     * @param  string  $palabra
     * @return string
     */
    protected static function sin_plural($palabra)
    {
        if (!preg_match('/^\p{L}+$/u', $palabra)) {

            return $palabra;
        }

        $largo = mb_strlen($palabra);

        if ($largo > self::LARGO_MINIMO_DEL_TRONCO + 1 && mb_substr($palabra, -2) === 'es'
            && !in_array(mb_substr($palabra, -3, 1), ['a', 'e', 'i', 'o', 'u', 'á', 'é', 'í', 'ó', 'ú'], true)) {

            return mb_substr($palabra, 0, $largo - 2);
        }

        if ($largo > self::LARGO_MINIMO_DEL_TRONCO && mb_substr($palabra, -1) === 's') {

            return mb_substr($palabra, 0, $largo - 1);
        }

        return $palabra;
    }

    /*
     * ════════════════════════════════════════════════════════════════════════════════════════════
     * 🔴 LA BÚSQUEDA TOLERANTE (misión asistente-mejoras-4-dias, 16/11/2026, P8: V14)
     * ════════════════════════════════════════════════════════════════════════════════════════════
     *
     * EL CASO REAL (Truvari, 13 al 15/11): «Kilka Malbec» (el vino es KILLKA), «Rosotto Gustavo» (el
     * cliente está escrito distinto), «mix clásico» (la promo es MIX CLASICO Nº1). La búsqueda por
     * palabras exige que cada palabra ESTÉ en el nombre: una letra de más o de menos y no aparece nada,
     * y el agente daba vueltas o decía que no existía.
     *
     * parecidos() es el SEGUNDO intento, solo cuando el de siempre no trajo nada: cada palabra que
     * importa tiene que parecerse a una palabra del nombre (Levenshtein normalizado, sin tildes ni
     * mayúsculas; los números, enteros e iguales), y devuelve los candidatos con su `similitud`. 🔴 NUNCA
     * ELIGE: lo que devuelve son "parecidos" y quien llama los ofrece como opciones para que la persona
     * diga cuál (un parecido elegido solo es una venta o una foto en el artículo equivocado).
     */

    /** Lo mínimo que se tiene que parecer cada palabra (1 = igual). «kilka»/«killka» da 0,83. */
    const UMBRAL_PARECIDO = 0.75;

    /** Cuántos registros se leen como mucho para comparar (el prefiltro por pedazos de palabra). */
    const TOPE_PREFILTRO = 3000;

    /** Cuántos parecidos se devuelven si no se pide otra cosa. */
    const TOPE_PARECIDOS = 5;

    /**
     * 🔴 MÉTODO PÚBLICO Y REUTILIZABLE (para artículos, clientes, proveedores, promos o cualquier tabla
     * con una columna de nombre). Los registros cuyo nombre se PARECE al texto, de más a menos parecido.
     *
     * Uso típico, después de una búsqueda que no trajo nada:
     *
     *     $parecidos = BusquedaPorPalabrasIaHelper::parecidos(
     *         Client::where('user_id', $owner_id),   // la consulta YA acotada al dueño (y a los activos)
     *         'Rosotto Gustavo',                     // lo que dijo la persona
     *         'name'                                 // la columna del nombre
     *     );
     *     // [['id' => 12, 'nombre' => 'Rossotto Gustavo', 'similitud' => 0.94], ...]
     *
     * El prefiltro en la base exige TODAS las palabras, cada una por alguno de sus pedazos (sus primeras y sus últimas tres letras, o
     * el número entero), así no se lee el catálogo entero; la comparación fina va en PHP.
     *
     * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder  $query  Ya acotada al dueño.
     * @param  string  $texto  Lo que dijo la persona.
     * @param  string  $columna  La columna del nombre ('name', 'clients.name'...). La pone el código, nunca la persona.
     * @param  int  $limite  Cuántos parecidos devolver.
     * @param  string  $columna_id  La columna del id.
     * @return array<int, array{id: int, nombre: string, similitud: float}>
     */
    public static function parecidos($query, $texto, $columna = 'name', $limite = self::TOPE_PARECIDOS, $columna_id = 'id')
    {
        $pedidas = self::palabras_para_comparar($texto);

        if (!count($pedidas)) {

            return [];
        }

        /*
         * Revisión de P8 (16/11/2026): el prefiltro es por PALABRA: cada palabra que importa tiene que aparecer
         * por alguno de sus pedazos (OR adentro de la palabra), y TODAS las palabras a la vez (AND entre
         * ellas). Con un OR general, «kilka malbec» traía cada Malbec del catálogo y el tope de filas podía
         * dejar afuera justo al KILLKA. Una palabra de menos de tres letras no filtra (no tiene pedazos).
         */
        $grupos = [];

        foreach ($pedidas as $palabra) {

            if (preg_match('/^\d+$/u', $palabra)) {

                $grupos[] = [$palabra];

            } elseif (mb_strlen($palabra) >= 3) {

                $grupos[] = array_values(array_unique([mb_substr($palabra, 0, 3), mb_substr($palabra, -3)]));
            }
        }

        if (!count($grupos)) {

            return [];
        }

        $consulta = clone $query;

        foreach ($grupos as $pedazos) {

            $consulta->where(function ($sub) use ($pedazos, $columna) {

                foreach ($pedazos as $pedazo) {

                    $sub->orWhere($columna, 'LIKE', '%' . addcslashes($pedazo, '%_\\') . '%');
                }
            });
        }

        $filas = $consulta->limit(self::TOPE_PREFILTRO)->get([$columna_id . ' as parecido_id', $columna . ' as parecido_nombre']);

        $encontrados = [];

        foreach ($filas as $fila) {

            $similitud = self::similitud($texto, (string) $fila->parecido_nombre);

            if ($similitud >= self::UMBRAL_PARECIDO) {

                $encontrados[] = [
                    'id'        => (int) $fila->parecido_id,
                    'nombre'    => (string) $fila->parecido_nombre,
                    'similitud' => round($similitud, 2),
                ];
            }
        }

        usort($encontrados, function ($a, $b) {

            if ($a['similitud'] === $b['similitud']) {

                return strcmp($a['nombre'], $b['nombre']);
            }

            return $a['similitud'] < $b['similitud'] ? 1 : -1;
        });

        return array_slice($encontrados, 0, max(1, (int) $limite));
    }

    /**
     * Los parecidos entre los ARTÍCULOS activos del dueño y, si el negocio tiene promos de vinoteca,
     * también entre sus PROMOS («mix clásico» era una promo: V7/V14). Cada uno dice su `tipo`.
     *
     * @param  int  $owner_id
     * @param  string  $texto
     * @param  int  $limite
     * @return array<int, array{tipo: string, id: int, nombre: string, similitud: float}>
     */
    public static function parecidos_de_articulos($owner_id, $texto, $limite = self::TOPE_PARECIDOS)
    {
        $todos = [];

        foreach (self::parecidos(\App\Models\Article::query()->where('user_id', (int) $owner_id)->where('status', 'active'), $texto, 'name', $limite) as $parecido) {

            $todos[] = array_merge(['tipo' => 'articulo'], $parecido);
        }

        try {

            if (\Illuminate\Support\Facades\Schema::hasTable('promocion_vinotecas')) {

                $promos = \Illuminate\Support\Facades\DB::table('promocion_vinotecas')
                    ->where('user_id', (int) $owner_id)
                    ->whereNull('deleted_at');

                foreach (self::parecidos($promos, $texto, 'name', $limite) as $parecido) {

                    $todos[] = array_merge(['tipo' => 'promocion'], $parecido);
                }
            }

        } catch (\Throwable $e) {
            // Sin la tabla de promos, quedan los artículos.
        }

        usort($todos, function ($a, $b) {
            return $b['similitud'] <=> $a['similitud'];
        });

        return array_slice($todos, 0, max(1, (int) $limite));
    }

    /**
     * La respuesta de una consulta que no encontró nada pero tiene parecidos: la lista vacía de siempre
     * más los parecidos y la regla para el modelo (ofrecerlos, nunca elegir).
     *
     * @param  array  $parecidos  Lo que devolvió parecidos() / parecidos_de_articulos().
     * @param  string  $texto  Lo que se buscó.
     * @param  string  $que  "artículos", "clientes"...
     * @return array<string, mixed>
     */
    public static function sin_resultados_con_parecidos(array $parecidos, $texto, $que)
    {
        return [
            'encontrados' => 0,
            'resultados'  => [],
            'parecidos'   => $parecidos,
            'nota'        => 'No hay ' . $que . ' que se llamen "' . $texto . '", pero estos se le PARECEN (puede estar mal escrito o dictado). '
                . 'Preguntale a la persona si es alguno de estos, nombrándolos como están cargados; nunca elijas uno solo sin que te lo confirme. '
                . 'Con el que elija, volvé a consultar por su id o por su nombre exacto.',
        ];
    }

    /**
     * Cuánto se parece un nombre a lo que dijo la persona, de 0 a 1: el promedio, para cada palabra que
     * importa del pedido, de su mejor parecido con alguna palabra del nombre. Si UNA sola palabra no
     * llega a UMBRAL_PARECIDO, da 0 (el nombre no es ese). Un número tiene que estar entero ("210" no se
     * parece a "120"). Pública para que quien ya tiene los candidatos en la mano los pueda ordenar.
     *
     * @param  string  $texto
     * @param  string  $nombre
     * @return float
     */
    public static function similitud($texto, $nombre)
    {
        $pedidas = self::palabras_para_comparar($texto);
        $del_nombre = self::palabras_para_comparar($nombre, false);

        if (!count($pedidas) || !count($del_nombre)) {

            return 0.0;
        }

        $suma = 0.0;

        foreach ($pedidas as $pedida) {

            $mejor = 0.0;

            foreach ($del_nombre as $palabra) {

                $mejor = max($mejor, self::parecido_de_palabras($pedida, $palabra));

                if ($mejor >= 1.0) {
                    break;
                }
            }

            if ($mejor < self::UMBRAL_PARECIDO) {

                return 0.0;
            }

            $suma += $mejor;
        }

        return $suma / count($pedidas);
    }

    /**
     * El parecido de dos palabras ya normalizadas, de 0 a 1. Un número solo se parece a sí mismo. Una
     * palabra que es el comienzo de la otra (3 letras o más: «clas» de «clasico») cuenta como igual.
     *
     * @param  string  $pedida
     * @param  string  $palabra
     * @return float
     */
    protected static function parecido_de_palabras($pedida, $palabra)
    {
        if ($pedida === $palabra) {

            return 1.0;
        }

        if (preg_match('/\d/u', $pedida) || preg_match('/\d/u', $palabra)) {

            return 0.0;
        }

        if (mb_strlen($pedida) >= 3 && mb_strpos($palabra, $pedida) === 0) {

            return 1.0;
        }

        $largo = max(strlen($pedida), strlen($palabra));

        if ($largo === 0) {

            return 0.0;
        }

        return 1.0 - (levenshtein($pedida, $palabra) / $largo);
    }

    /**
     * Las palabras para comparar: minúsculas, sin tildes (y la ñ como n), sin símbolos, separadas por
     * espacios y signos. Del pedido se sacan los conectores; del nombre no (pueden ser parte de él).
     *
     * @param  string  $texto
     * @param  bool  $sin_conectores
     * @return array<int, string>
     */
    protected static function palabras_para_comparar($texto, $sin_conectores = true)
    {
        $normal = self::normalizar($texto);

        $partes = preg_split('/[^\p{L}\p{N}\/.]+/u', $normal, -1, PREG_SPLIT_NO_EMPTY);

        $palabras = [];

        foreach ($partes as $parte) {

            $parte = trim($parte, './');

            if ($parte === '') {
                continue;
            }

            if ($sin_conectores && in_array($parte, self::PALABRAS_VACIAS, true)) {
                continue;
            }

            $palabras[] = $parte;
        }

        return array_values(array_unique($palabras));
    }

    /**
     * `(col1 LIKE '%t%' OR col2 LIKE '%t%' ...)`, con los comodines del texto escapados.
     *
     * @param  mixed  $query
     * @param  string  $texto
     * @param  array<int, string>  $columnas
     * @return void
     */
    protected static function alguna_columna($query, $texto, array $columnas)
    {
        $escapado = '%' . addcslashes((string) $texto, '%_\\') . '%';

        // Misión asistente-diario-20261208 (I3): con tilde en el texto, cada columna también se busca con la variante sin tilde.
        $patrones = self::patrones_con_y_sin_tilde($escapado);

        $es_la_primera = true;

        foreach ($columnas as $columna) {

            foreach ($patrones as $patron) {

                if ($es_la_primera) {

                    $query->where($columna, 'LIKE', $patron);

                    $es_la_primera = false;

                } else {

                    $query->orWhere($columna, 'LIKE', $patron);
                }
            }
        }
    }

    /**
     * Le agrega al grupo la condición «la columna contiene la palabra», y si la palabra lleva tilde o diéresis, «o contiene la variante
     * sin tilde» (misión asistente-diario-20261208, I3).
     *
     * 🔴 «sillón» tiene que encontrar «SILLON REPOSERA». En una base con collation `_ci` de unicode eso ya anda (la collation trata
     * «ó» y «o» como iguales), pero con otra (`_bin`, `_general_ci` distinta o una base migrada) no, y no hay forma de saberlo
     * desde acá: el SQL lleva las dos variantes y no depende de la collation. La ñ NO se toca («caño» no es «cano»).
     *
     * @param  mixed  $query  El grupo (Builder) al que se suma la condición (como un `where`: se une con AND).
     * @param  string  $columna  La columna del nombre.
     * @param  string  $palabra  La palabra (ya en minúscula).
     * @return void
     */
    protected static function donde_la_palabra($query, $columna, $palabra)
    {
        // P1 (asistente-diario-20261213-b): una palabra con abreviaturas conocidas (tornillo ↔ TORN) también entra por ellas, con borde a la derecha.
        $abreviaturas = self::patrones_de_abreviaturas($palabra);

        if (count($abreviaturas)) {

            $query->where(function ($con_abreviaturas) use ($columna, $palabra, $abreviaturas) {

                $con_abreviaturas->where(function ($tal_cual) use ($columna, $palabra) {

                    self::donde_la_palabra_tal_cual($tal_cual, $columna, $palabra);
                });

                foreach ($abreviaturas as $patron) {

                    $con_abreviaturas->orWhere($columna, 'LIKE', $patron);
                }
            });

            return;
        }

        self::donde_la_palabra_tal_cual($query, $columna, $palabra);
    }

    /**
     * La condición «la columna contiene la palabra» sin abreviaturas (con y sin tilde): lo que hacía donde_la_palabra() antes de P1.
     *
     * @param  mixed  $query
     * @param  string  $columna
     * @param  string  $palabra
     * @return void
     */
    protected static function donde_la_palabra_tal_cual($query, $columna, $palabra)
    {
        $patrones = self::patrones_con_y_sin_tilde(self::patron_like_de_la_palabra($palabra));

        if (count($patrones) === 1) {

            $query->where($columna, 'LIKE', $patrones[0]);

            return;
        }

        $query->where(function ($variantes) use ($columna, $patrones) {

            foreach ($patrones as $indice => $patron) {

                if ($indice === 0) {

                    $variantes->where($columna, 'LIKE', $patron);

                } else {

                    $variantes->orWhere($columna, 'LIKE', $patron);
                }
            }
        });
    }

    /**
     * El patrón LIKE tal cual y, si lleva una vocal con tilde o diéresis (á é í ó ú ü, en minúscula o mayúscula), también el mismo sin
     * tilde. La ñ no se toca. Sin tildes devuelve sólo el patrón: el SQL queda idéntico al de antes.
     *
     * @param  string  $patron  El patrón ya armado (con sus %).
     * @return array<int, string>  El patrón primero; la variante sin tilde, si es distinta, después.
     */
    protected static function patrones_con_y_sin_tilde($patron)
    {
        $sin_tilde = strtr((string) $patron, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u',
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U',
        ]);

        return $sin_tilde === (string) $patron ? [(string) $patron] : [(string) $patron, $sin_tilde];
    }
}
