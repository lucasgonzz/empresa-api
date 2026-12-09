<?php

namespace App\Services;

use App\Http\Controllers\Helpers\AiTokenUsageHelper;
use App\Http\Controllers\Helpers\asistente_ia\ModelosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ProveedorIaHelper;
use App\Models\Article;
use Illuminate\Support\Facades\Log;

/**
 * Sintetiza las descripciones de tienda de un articulo a partir de la evidencia recolectada
 * por ProductInfoLookupService. NO busca informacion por su cuenta: solo trabaja con lo que
 * se le entrega.
 *
 * Contrato duro: la IA (DeepSeek Flash) no puede afirmar nada que no este en la evidencia. Si la evidencia no
 * identifica el producto de forma inequivoca, devuelve found=false y no se genera nada.
 *
 * Dos capas: el prompt prohibe inventar (REGLAS ABSOLUTAS) y, ademas, el codigo VERIFICA lo que vuelve
 * (datos_no_respaldados()): una cifra o un rasgo del producto (material, alimentacion) que la evidencia no
 * trae descarta la descripcion entera. Un modelo puede incumplir una regla de prompt; el codigo no.
 */
class ArticleDescriptionAiService
{
    /** @var int Tokens maximos de la respuesta. */
    const MAX_TOKENS = 1500;

    /** @var array Orden de menor a mayor confianza (para calcular el minimo). */
    const CONFIDENCE_ORDER = ['low', 'medium', 'high'];

    /**
     * Raices de palabras que son un RASGO del producto (como se alimenta, de que esta hecho, como se usa):
     * si la descripcion nombra una y la evidencia no, la IA la invento. Se comparan sin tildes y en minuscula,
     * por raiz (`inalambric` cubre inalambrico/inalambrica/inalambricos).
     *
     * @var array
     */
    const RASGOS_QUE_NO_SE_INVENTAN = [
        'inalambric', 'bateria', 'electric', 'neumatic', 'hidraulic',
        'acero', 'inoxidable', 'aluminio', 'plastic', 'madera', 'cobre', 'bronce', 'hierro', 'laton',
        'galvaniz', 'cromad', 'caucho', 'goma', 'vidrio', 'ceramic', 'impermeable', 'antideslizante',
        'certificad', 'recargabl', 'led\\b',
    ];

    /**
     * Frases que describen el MECANISMO, la forma o el funcionamiento del producto (como se ajusta, como se conecta,
     * que tipo de boca tiene). Medido con DeepSeek el 9/12/2026: una llave combinada «de acero cromo vanadio, 10 mm»
     * salio descripta como «llave de tubo» en 2 de 3 corridas; no hay cifra ni material de RASGOS_QUE_NO_SE_INVENTAN
     * que el verificador viera, y el comprador reclama igual. Si la descripcion nombra una de estas frases y la
     * evidencia no, la IA la invento.
     *
     * Lista deliberadamente CORTA y de frases (no de palabras sueltas): cada entrada es una expresion regular que se
     * compara sobre el texto normalizado (minuscula, sin tildes) con limites de palabra. Una palabra comun como
     * «mandril» (todo taladro lo tiene y la evidencia suele decirlo) o «rosca» a secas no entran: darian descartes
     * de descripciones fieles.
     *
     * Cada entrada es `frase` + `concepto`: la frase de la descripcion sólo cuenta como inventada si el CONCEPTO (raiz
     * normalizada, sin tildes ni plurales: `llav` cubre llave/llaves) NO aparece en la evidencia. Comparar la frase
     * literal descartaba descripciones fieles que la evidencia dice con otras palabras («boca-estria» -> «de boca»,
     * «3 llaves» -> «con llave», «rosca hembra» -> «a rosca»). «llave de tubo» se sigue atrapando porque la evidencia
     * medida («llave combinada») no menciona «tubo».
     *
     * @var array<int, array{frase:string, concepto:string}>
     */
    const MECANISMOS_QUE_NO_SE_INVENTAN = [
        ['frase' => 'llave\\s+de\\s+tubo', 'concepto' => 'tubo'],
        ['frase' => 'llave\\s+de\\s+copa', 'concepto' => 'copa'],
        ['frase' => 'boca\\s+(?:fija|abierta|combinada)', 'concepto' => 'boca'],
        ['frase' => 'de\\s+boca', 'concepto' => 'boca'],
        ['frase' => 'autoajustable', 'concepto' => 'autoajust'],
        ['frase' => 'con\\s+llave', 'concepto' => 'llav'],
        ['frase' => 'a\\s+rosca', 'concepto' => 'rosca'],
    ];

    /**
     * Magnitudes electricas (potencia en W/kW, tension en V, amperaje en A) pegadas a una cifra, sobre texto
     * normalizado. Si la evidencia trae una, «electrico/electrica» esta respaldado: un artefacto que declara «500 W»
     * es electrico aunque nadie escriba la palabra (medido: un taladro correcto se descarto 3 de 3 por eso). El
     * amperaje «A» pelado se acepta sólo si no es el «a» de un rango («de 5 a 10»).
     */
    const MAGNITUD_ELECTRICA = '/\\d(?:[.,]\\d+)?\\s?(?:kw|w|watts?|vatios?|volts?|voltios?|v|amperes?|amperios?|amp)\\b|\\d\\s?a\\b(?!\\s*\\d)/u';

    /**
     * @var array<string, string> Unidades que se comparan junto con la cifra (forma escrita => forma canónica).
     * Sólo las de la lista: el resto de UNIDADES_DE_MEDIDA (a, hz, rpm...) sigue comparando el número solo, porque
     * giros como «de 5 a 10» no son una medida. Las comillas dobles son pulgadas.
     */
    const UNIDADES_COMPARADAS = [
        'mm' => 'mm', 'cm' => 'cm', 'm' => 'm', 'mt' => 'm', 'mts' => 'm', 'metro' => 'm', 'metros' => 'm',
        'w' => 'w', 'watt' => 'w', 'watts' => 'w', 'vatio' => 'w', 'vatios' => 'w',
        'kw' => 'kw', 'v' => 'v', 'volt' => 'v', 'volts' => 'v', 'voltio' => 'v', 'voltios' => 'v',
        'l' => 'l', 'lt' => 'l', 'lts' => 'l', 'litro' => 'l', 'litros' => 'l',
        'kg' => 'kg', 'kgs' => 'kg', 'g' => 'g', 'gr' => 'g', 'grs' => 'g',
        'pulg' => 'pulg', 'pulgada' => 'pulg', 'pulgadas' => 'pulg', '"' => 'pulg', '”' => 'pulg', '″' => 'pulg',
    ];

    /** @var string Unidades que acompanan a una cifra (para mostrar «3 m» y no un «3» suelto en el motivo). */
    const UNIDADES_DE_MEDIDA = 'mm|cm|mts|mt|metros|metro|m|kgs|kg|gr|grs|g|kw|hp|w|v|a|hz|rpm|litros|lts|lt|l|ml|cc|bar|psi|db|pulgadas|pulgada';

    /**
     * Genera las secciones de descripcion para un articulo.
     *
     * @param  Article $article
     * @param  array   $lookup  Salida de ProductInfoLookupService::lookup()
     * @return array {
     *     found:      bool,
     *     sections:   array   [{title, content}]
     *     confidence: string|null  'high' | 'medium' | 'low'
     *     reason:     string|null  motivo cuando found=false (para el log y el modal)
     *     sources:    array   [{source, url, title}]  trazabilidad, se guarda en ai_sources
     * }
     *
     * @throws \RuntimeException  Si DEEPSEEK_API_KEY no esta configurada en el entorno.
     */
    public function generate(Article $article, array $lookup): array
    {
        /*
         * Sin evidencia (ProductInfoLookupService no encontro nada), no hay nada que sintetizar.
         * No se llama a la IA: no tiene sentido pedirle que describa un producto sin datos.
         */
        if (!$lookup['found'] || empty($lookup['evidence'])) {
            return $this->not_found('No se encontro informacion sobre este producto en ninguna fuente.');
        }

        $proveedor = ProveedorIaHelper::DEEPSEEK;

        // Sin clave de DeepSeek no hay otro proveedor al que caer: error de configuracion que nombra la clave.
        if (!ProveedorIaHelper::hay_credenciales($proveedor)) {
            throw new \RuntimeException('La clave DEEPSEEK_API_KEY no esta configurada en el entorno.');
        }

        $system_prompt = $this->build_system_prompt();
        $user_prompt   = $this->build_user_prompt($article, $lookup);

        // Modelo de las descripciones (config `services.deepseek.model_descripciones`, Flash por defecto) y
        // razonamiento apagado: es sintesis de una evidencia corta, no analisis.
        $modelo = (string) config('services.deepseek.model_descripciones');

        if ($modelo === '') {
            $modelo = (string) config('services.deepseek.model');
        }

        $payload = ProveedorIaHelper::agregar_thinking([
            'model'      => $modelo,
            'max_tokens' => self::MAX_TOKENS,
            'system'     => $system_prompt,
            'messages'   => [
                [
                    'role'    => 'user',
                    'content' => $user_prompt,
                ],
            ],
        ], ProveedorIaHelper::thinking_de_deepseek(false));

        try {
            // Un reintento con la otra variante de DeepSeek (Flash <-> Pro) si la primera cae; nunca otro proveedor.
            [$response, $modelo_enviado] = ProveedorIaHelper::pedir_mensaje($proveedor, 60, $payload);
        } catch (\Exception $e) {
            Log::info('[DescripcionesIA] Error de conexion con DeepSeek.', [
                'article_id' => $article->id,
                'error'      => $e->getMessage(),
            ]);
            return $this->not_found('No se pudo contactar al servicio de IA.');
        }

        if (!$response->successful()) {
            $body = $response->json();
            $api_error = isset($body['error']['message'])
                ? $body['error']['message']
                : 'HTTP '.$response->status();

            Log::info('[DescripcionesIA] DeepSeek respondio con error.', [
                'article_id' => $article->id,
                'error'      => $api_error,
            ]);

            return $this->not_found('El servicio de IA devolvio un error.');
        }

        $body = $response->json();

        /*
         * Consumo de tokens (mision tokens-por-cliente). Va justo despues del guard de
         * `!successful()`: una llamada que el proveedor rechazo no se paga, y por eso los dos
         * `return` de arriba no registran nada. El dueno sale del articulo, que es el unico
         * lugar donde este servicio lo tiene (lo llaman un controller y un job, y los dos
         * trabajan sobre articulos de un solo comercio).
         */
        AiTokenUsageHelper::registrar([
            'user_id'   => (int) $article->user_id,
            'proceso'   => 'descripcion_articulo',
            'proveedor' => $proveedor,
            'body'      => is_array($body) ? $body : [],

            // El modelo resuelto que devolvio DeepSeek; el configurado es solo el alias.
            'modelo' => isset($body['model']) && (string) $body['model'] !== ''
                ? (string) $body['model']
                : $modelo_enviado,

            'referencia_id' => (int) $article->id,
        ]);

        $parsed = $this->parse_response($body);

        if ($parsed === null) {
            Log::info('[DescripcionesIA] No se pudo parsear la respuesta de la IA.', [
                'article_id' => $article->id,
            ]);
            return $this->not_found('La respuesta de la IA no pudo interpretarse.');
        }

        if (!$parsed['found'] || empty($parsed['sections'])) {
            $reason = isset($parsed['reason']) && $parsed['reason'] !== ''
                ? $parsed['reason']
                : 'La informacion encontrada no permite describir este producto con certeza.';

            Log::info('[DescripcionesIA] La IA no pudo generar descripcion con la evidencia dada.', [
                'article_id' => $article->id,
                'reason'     => $reason,
            ]);

            return $this->not_found($reason);
        }

        /*
         * Verificacion en codigo de la regla 1 y 2 del prompt: una cifra o un rasgo del producto que la
         * evidencia no trae es una invencion. No se arregla ni se recorta (no se sabe que mas inventó): se
         * descarta la descripcion entera y queda el motivo para el log y el modal.
         */
        $no_respaldados = $this->datos_no_respaldados($article, $lookup, $parsed['sections']);

        if (!empty($no_respaldados)) {
            $reason = 'La IA agrego datos que no estan en la evidencia ('.implode(', ', $no_respaldados).'); se descarto la descripcion para no inventar.';

            Log::info('[DescripcionesIA] Descripcion descartada: datos que la evidencia no respalda.', [
                'article_id' => $article->id,
                'datos'      => $no_respaldados,
            ]);

            return $this->not_found($reason);
        }

        /*
         * Confianza final = la MENOR entre el techo de la fuente y la que declaro la IA.
         * La IA solo puede BAJAR la confianza, nunca subirla por encima de lo que la
         * fuente permite. Sin este anclaje, un modelo se autocalifica "alta" casi siempre.
         */
        $confidence = $this->min_confidence(
            $lookup['max_confidence'],
            isset($parsed['confidence']) ? $parsed['confidence'] : 'low'
        );

        return [
            'found'      => true,
            'sections'   => $parsed['sections'],
            'confidence' => $confidence,
            'reason'     => null,
            'sources'    => $this->build_sources($lookup),
        ];
    }

    /**
     * Los datos de las secciones generadas que la evidencia NO respalda: cifras (con su unidad, si la traen)
     * cuyo numero no aparece en el articulo ni en la evidencia, y rasgos del producto (RASGOS_QUE_NO_SE_INVENTAN)
     * que tampoco aparecen. Lista vacia = todo lo que dice la descripcion esta en lo que se le entrego.
     *
     * Es deliberadamente conservador y barato (sin otra llamada a la IA): puede descartar una descripcion buena
     * que parafrasee con una cifra derivada (el comercio la carga a mano), pero no deja pasar una especificacion
     * inventada, que es el error caro (un reclamo real de un comprador).
     *
     * @param  Article $article   Articulo del sistema (nombre, codigo, descripcion interna y marca cuentan como evidencia).
     * @param  array   $lookup    Salida de ProductInfoLookupService::lookup()
     * @param  array   $sections  [{title, content}] ya parseadas
     * @return array<int, string>
     */
    protected function datos_no_respaldados(Article $article, array $lookup, array $sections): array
    {
        // Todo el texto que la IA tenia a la vista, normalizado (minusculas, sin tildes).
        $evidencia = $this->normalizar($this->texto_de_la_evidencia($article, $lookup));

        // Numeros de la evidencia, en sus formas comparables.
        $numeros_de_la_evidencia = [];

        foreach ($this->numeros_en($evidencia) as $numero) {
            foreach ($this->formas_del_numero($numero) as $forma) {
                $numeros_de_la_evidencia[$forma] = true;
            }
        }

        // Cifras de la evidencia con unidad comparable («13|mm») y cifras que aparecen sueltas, sin unidad.
        $cifras_con_unidad_de_la_evidencia = [];
        $cifras_sueltas_de_la_evidencia    = [];

        $this->cifras_con_unidad_en($evidencia, $cifras_con_unidad_de_la_evidencia, $cifras_sueltas_de_la_evidencia);

        // ¿La evidencia declara potencia, tension o amperaje? Entonces «electrico» no es un invento.
        $evidencia_es_electrica = (bool) preg_match(self::MAGNITUD_ELECTRICA, $evidencia);

        $no_respaldados = [];

        foreach ($sections as $section) {
            $texto = $section['title'].' '.$section['content'];

            // 1. Cifras: cada numero de la descripcion tiene que estar en la evidencia.
            if (preg_match_all('/(\d+(?:[.,]\d+)?)(?:\s?('.self::UNIDADES_DE_MEDIDA.')\b)?/iu', $texto, $coincidencias, PREG_SET_ORDER)) {
                foreach ($coincidencias as $coincidencia) {
                    $respaldado = false;

                    foreach ($this->formas_del_numero($coincidencia[1]) as $forma) {
                        if (isset($numeros_de_la_evidencia[$forma])) {
                            $respaldado = true;
                        }
                    }

                    // Si el numero esta, la unidad tambien tiene que estar: «13 mm» en la evidencia no respalda «13 cm».
                    // Una cifra que la evidencia trae suelta (sin unidad) no se contradice, asi que no se rechaza.
                    if ($respaldado && !empty($coincidencia[2])) {
                        $unidad = $this->unidad_comparable($coincidencia[2]);

                        if ($unidad !== null) {
                            $respaldado = false;

                            foreach ($this->formas_del_numero($coincidencia[1]) as $forma) {
                                if (isset($cifras_con_unidad_de_la_evidencia[$forma.'|'.$unidad]) || isset($cifras_sueltas_de_la_evidencia[$forma])) {
                                    $respaldado = true;
                                }
                            }
                        }
                    }

                    if (!$respaldado) {
                        $no_respaldados[trim($coincidencia[0])] = trim($coincidencia[0]);
                    }
                }
            }

            // 2. Rasgos: cada raiz que aparece en la descripcion tiene que estar en la evidencia.
            $texto_normalizado = $this->normalizar($texto);

            foreach (self::RASGOS_QUE_NO_SE_INVENTAN as $raiz) {
                // «electrico» queda respaldado si la evidencia trae potencia, tension o amperaje (ver MAGNITUD_ELECTRICA).
                if ($raiz === 'electric' && $evidencia_es_electrica) {
                    continue;
                }

                if (preg_match('/\b'.$raiz.'\w*/u', $texto_normalizado, $palabra) && !preg_match('/\b'.$raiz.'\w*/u', $evidencia)) {
                    $no_respaldados[$palabra[0]] = $palabra[0];
                }
            }

            // 3. Mecanismo, forma y funcionamiento: cada frase de la descripcion tiene que tener su concepto en la evidencia.
            foreach (self::MECANISMOS_QUE_NO_SE_INVENTAN as $mecanismo) {
                if (preg_match('/\b'.$mecanismo['frase'].'\b/u', $texto_normalizado, $encontrada) && !preg_match('/\b'.$mecanismo['concepto'].'\w*/u', $evidencia)) {
                    $no_respaldados[$encontrada[0]] = $encontrada[0];
                }
            }
        }

        return array_values($no_respaldados);
    }

    /**
     * La forma canonica de una unidad comparable (mm, cm, m, w, kw, v, l, kg, g, pulg) o null si no es una de ellas.
     *
     * @param  string $unidad  Tal como esta escrita («Mts», «kW», «"», «pulgadas»).
     * @return string|null
     */
    protected function unidad_comparable(string $unidad): ?string
    {
        $clave = mb_strtolower(trim($unidad), 'UTF-8');

        return self::UNIDADES_COMPARADAS[$clave] ?? null;
    }

    /**
     * Separa las cifras de un texto en las que traen una unidad comparable pegada («13 mm», «1/2"») y las que
     * aparecen sueltas. Las claves de las primeras son «forma_del_numero|unidad_canonica».
     *
     * @param  string $texto            Texto normalizado (la evidencia).
     * @param  array  $con_unidad       (salida) mapa «forma|unidad» => true.
     * @param  array  $sueltas          (salida) mapa forma => true de las cifras sin unidad comparable.
     * @return void
     */
    protected function cifras_con_unidad_en(string $texto, array &$con_unidad, array &$sueltas): void
    {
        $unidades = implode('|', array_map('preg_quote', array_keys(array_diff_key(self::UNIDADES_COMPARADAS, ['"' => 1, '”' => 1, '″' => 1]))));

        // Las unidades largas primero evitan que «m» le gane a «mm»; las comillas no llevan \b.
        $patron = '/(\d+(?:[.,]\d+)?)(?:\s?(?:('.$unidades.')(?![\p{L}\d])|(["”″])))?/iu';

        if (!preg_match_all($patron, $texto, $coincidencias, PREG_SET_ORDER)) {
            return;
        }

        foreach ($coincidencias as $coincidencia) {
            $escrita = !empty($coincidencia[2]) ? $coincidencia[2] : (!empty($coincidencia[3]) ? $coincidencia[3] : '');
            $unidad  = $escrita !== '' ? $this->unidad_comparable($escrita) : null;

            foreach ($this->formas_del_numero($coincidencia[1]) as $forma) {
                if ($unidad !== null) {
                    $con_unidad[$forma.'|'.$unidad] = true;
                } else {
                    $sueltas[$forma] = true;
                }
            }
        }
    }

    /**
     * Todo lo que la IA vio del articulo y de la evidencia, en un solo texto (sin las URL: sus numeros son ids).
     *
     * @param  Article $article
     * @param  array   $lookup
     * @return string
     */
    protected function texto_de_la_evidencia(Article $article, array $lookup): string
    {
        $partes = [
            (string) $article->name,
            (string) $article->bar_code,
            (string) $article->descripcion,
            ($article->brand && $article->brand->name) ? (string) $article->brand->name : '',
            isset($lookup['query']) ? (string) $lookup['query'] : '',
        ];

        if (!empty($lookup['structured']) && is_array($lookup['structured'])) {
            foreach ($lookup['structured'] as $key => $value) {
                if (is_scalar($value)) {
                    $partes[] = $key.' '.$value;
                }
            }
        }

        foreach ($lookup['evidence'] as $item) {
            $partes[] = isset($item['title']) ? (string) $item['title'] : '';
            $partes[] = isset($item['snippet']) ? (string) $item['snippet'] : '';
        }

        return implode("\n", $partes);
    }

    /**
     * Minusculas y sin tildes, para comparar palabras sin que un acento haga la diferencia.
     *
     * @param  string $texto
     * @return string
     */
    protected function normalizar(string $texto): string
    {
        return strtr(mb_strtolower($texto, 'UTF-8'), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]);
    }

    /**
     * Los numeros (enteros o decimales) que aparecen en un texto, tal como estan escritos.
     *
     * @param  string $texto
     * @return array<int, string>
     */
    protected function numeros_en(string $texto): array
    {
        preg_match_all('/\d+(?:[.,]\d+)?/u', $texto, $coincidencias);

        return $coincidencias[0];
    }

    /**
     * Las formas comparables de un numero escrito: el valor decimal normalizado («120,50» y «120.5» son lo mismo)
     * y, si parece un miles («1.500»), tambien sin el separador («1500»).
     *
     * @param  string $numero
     * @return array<int, string>
     */
    protected function formas_del_numero(string $numero): array
    {
        $formas = [(string) (float) str_replace(',', '.', $numero)];

        if (preg_match('/^\d{1,3}([.,]\d{3})+$/', $numero)) {
            $formas[] = (string) (float) str_replace(['.', ','], '', $numero);
        }

        return $formas;
    }

    /**
     * Resultado negativo uniforme.
     *
     * @param  string $reason
     * @return array
     */
    protected function not_found(string $reason): array
    {
        return [
            'found'      => false,
            'sections'   => [],
            'confidence' => null,
            'reason'     => $reason,
            'sources'    => [],
        ];
    }

    /**
     * Devuelve la MENOR de dos confianzas segun CONFIDENCE_ORDER.
     *
     * @param  string|null $a
     * @param  string|null $b
     * @return string
     */
    protected function min_confidence($a, $b): string
    {
        $index_a = array_search($a, self::CONFIDENCE_ORDER, true);
        $index_b = array_search($b, self::CONFIDENCE_ORDER, true);

        /* Valor desconocido o ausente: se trata como 'low' (indice 0), nunca se asume lo mejor. */
        if ($index_a === false) {
            $index_a = 0;
        }

        if ($index_b === false) {
            $index_b = 0;
        }

        return self::CONFIDENCE_ORDER[min($index_a, $index_b)];
    }

    /**
     * Fuentes usadas, para guardar en descriptions.ai_sources (auditoria).
     *
     * @param  array $lookup
     * @return array
     */
    protected function build_sources(array $lookup): array
    {
        $sources = [];

        foreach ($lookup['evidence'] as $item) {
            $sources[] = [
                'source' => isset($item['source']) ? $item['source'] : $lookup['source'],
                'url'    => isset($item['url'])    ? $item['url']    : '',
                'title'  => isset($item['title'])  ? $item['title']  : '',
            ];
        }

        return $sources;
    }

    /**
     * System prompt. Las reglas anti-invencion son el nucleo de la funcionalidad:
     * una spec inventada sobre un articulo de ferreteria (voltaje, rosca, medida, material)
     * le miente al comprador y le genera un reclamo real al cliente.
     *
     * @return string
     */
    protected function build_system_prompt(): string
    {
        return implode("\n", [
            'Sos un redactor de fichas de producto para el ecommerce de un comercio argentino',
            '(ferreterias, distribuidoras, mayoristas). Escribis en espanol rioplatense, en un',
            'tono claro y sobrio, sin exageraciones publicitarias.',
            '',
            'REGLAS ABSOLUTAS (violarlas es peor que no generar nada):',
            '',
            '1. Solo podes afirmar lo que aparece EXPLICITAMENTE en la evidencia que se te entrega.',
            '   No completes datos de memoria ni por inferencia sobre lo que "suele" tener un',
            '   producto de esa categoria.',
            '',
            '2. Prohibido inventar especificaciones tecnicas. Si la evidencia no dice el material,',
            '   la medida, el voltaje, la potencia, la rosca, el peso o la composicion, esos datos',
            '   NO se mencionan. Se omite la seccion entera antes que rellenarla.',
            '',
            '3. Prohibido el relleno de marketing generico. Frases como "excelente calidad", "ideal',
            '   para el hogar", "la mejor opcion del mercado" o "producto de primera linea" no',
            '   aportan nada y estan prohibidas. Si sacando el relleno no queda contenido, entonces',
            '   no hay contenido.',
            '',
            '4. Si la evidencia no identifica el producto de forma inequivoca (resultados que hablan',
            '   de productos distintos, informacion demasiado vaga, o nada que se corresponda con el',
            '   articulo), devolves found=false. NO es un fracaso: es la respuesta correcta.',
            '',
            '5. La confianza que declares debe reflejar cuan bien la evidencia identifica ESTE',
            '   producto en particular:',
            '   - "high": la evidencia identifica el producto exacto (marca + modelo/medida) y las',
            '     afirmaciones estan respaldadas de forma directa.',
            '   - "medium": la evidencia identifica el producto con razonable certeza, pero algun',
            '     detalle se apoya en una sola fuente.',
            '   - "low": la evidencia es generica, ambigua, o describe una familia de productos mas',
            '     que este articulo puntual.',
            '',
            '6. No describas el mecanismo, la forma ni el funcionamiento del producto (como se',
            '   ajusta, como se conecta, que tipo de boca, cabezal o encastre tiene, como se usa)',
            '   si la evidencia no lo dice. Un nombre como "llave combinada" no autoriza a explicar',
            '   como es la llave: describis lo que la evidencia afirma y nada mas.',
            '',
            'FORMATO DE SALIDA:',
            'Respondes UNICAMENTE con un objeto JSON valido, sin texto antes ni despues, sin',
            'backticks, sin markdown. Estructura exacta:',
            '',
            '{',
            '  "found": true,',
            '  "confidence": "high",',
            '  "sections": [',
            '    {"title": "Descripcion del producto", "content": "..."},',
            '    {"title": "Caracteristicas", "content": "..."}',
            '  ]',
            '}',
            '',
            'o bien, cuando no se puede describir el producto:',
            '',
            '{"found": false, "reason": "motivo breve en espanol"}',
            '',
            'Sobre las secciones:',
            '- Entre 1 y 3 secciones. Menos es mejor que mas.',
            '- "title" es un encabezado corto (ej: "Descripcion del producto", "Caracteristicas",',
            '  "Uso recomendado"). "content" es texto plano, sin HTML ni markdown.',
            '- La primera seccion siempre describe que ES el producto, en 2 a 4 oraciones.',
            '- Solo agregas una seccion de caracteristicas si tenes datos concretos y respaldados',
            '  para poner ahi.',
        ]);
    }

    /**
     * User prompt: articulo + evidencia recolectada.
     *
     * @param  Article $article
     * @param  array   $lookup
     * @return string
     */
    protected function build_user_prompt(Article $article, array $lookup): string
    {
        $lines = [];

        $lines[] = 'ARTICULO DEL SISTEMA (lo que el comercio tiene cargado):';
        $lines[] = '- Nombre: '.($article->name ?: '(sin nombre)');
        $lines[] = '- Codigo de barras: '.($article->bar_code ?: '(sin codigo de barras)');

        if ($article->descripcion) {
            $lines[] = '- Descripcion interna cargada por el comercio: '.$article->descripcion;
        }

        if ($article->brand && $article->brand->name) {
            $lines[] = '- Marca cargada en el sistema: '.$article->brand->name;
        }

        $lines[] = '';
        $lines[] = 'COMO SE OBTUVO LA EVIDENCIA: '.$this->describe_source($lookup['source']);
        $lines[] = 'BUSQUEDA REALIZADA: '.$lookup['query'];
        $lines[] = '';

        if (!empty($lookup['structured'])) {
            $lines[] = 'DATOS ESTRUCTURADOS DE LA BASE DE CODIGOS DE BARRA (alta confiabilidad):';
            foreach ($lookup['structured'] as $key => $value) {
                if ($value !== null && $value !== '') {
                    $lines[] = '- '.$key.': '.$value;
                }
            }
            $lines[] = '';
        }

        $lines[] = 'EVIDENCIA ENCONTRADA:';
        $lines[] = '';

        $index = 1;
        foreach ($lookup['evidence'] as $item) {
            $lines[] = 'Resultado '.$index.':';
            $lines[] = '  Titulo: '.$item['title'];

            if (isset($item['snippet']) && $item['snippet'] !== '') {
                $lines[] = '  Texto: '.$item['snippet'];
            }

            if (isset($item['url']) && $item['url'] !== '') {
                $lines[] = '  URL: '.$item['url'];
            }

            $lines[] = '';
            $index++;
        }

        $lines[] = 'Generá la ficha de producto respetando las REGLAS ABSOLUTAS. Recorda: si la';
        $lines[] = 'evidencia de arriba no identifica este producto con certeza, devolve found=false.';

        return implode("\n", $lines);
    }

    /**
     * Descripcion legible de la fuente, para que la IA sepa cuanto pesa la evidencia.
     *
     * @param  string|null $source
     * @return string
     */
    protected function describe_source($source): string
    {
        if ($source === 'barcode_api') {
            return 'Consulta directa a una base de datos de codigos de barra por el GTIN del articulo (match exacto).';
        }

        if ($source === 'google_bar_code') {
            return 'Busqueda web del codigo de barras del articulo.';
        }

        return 'Busqueda web del nombre del articulo (fuente mas debil: el nombre puede ser generico o propio del comercio).';
    }

    /**
     * Parsea el JSON que devuelve la IA. Tolera backticks o prosa alrededor (ModelosIaHelper::extraer_json()):
     * DeepSeek Flash a veces escribe una frase antes del objeto aunque el prompt pida solo JSON.
     *
     * @param  array $body Respuesta completa de la API de mensajes.
     * @return array|null
     */
    protected function parse_response(array $body)
    {
        if (!isset($body['content']) || !is_array($body['content'])) {
            return null;
        }

        $text = '';
        foreach ($body['content'] as $block) {
            if (isset($block['type']) && $block['type'] === 'text' && isset($block['text'])) {
                $text .= $block['text'];
            }
        }

        $text = trim($text);

        if ($text === '') {
            return null;
        }

        /* El objeto con la forma esperada (`found`), con o sin backticks, prosa o llaves sueltas alrededor. */
        $decoded = ModelosIaHelper::extraer_json($text, function ($candidato) {
            return isset($candidato['found']);
        });

        if (!is_array($decoded) || !isset($decoded['found'])) {
            return null;
        }

        if (!$decoded['found']) {
            return [
                'found'  => false,
                'reason' => isset($decoded['reason']) ? (string) $decoded['reason'] : '',
            ];
        }

        if (!isset($decoded['sections']) || !is_array($decoded['sections'])) {
            return null;
        }

        $sections = [];

        foreach ($decoded['sections'] as $section) {
            if (!isset($section['title']) || !isset($section['content'])) {
                continue;
            }

            $title   = trim((string) $section['title']);
            $content = trim((string) $section['content']);

            if ($title === '' || $content === '') {
                continue;
            }

            $sections[] = [
                'title'   => $title,
                'content' => $content,
            ];
        }

        if (empty($sections)) {
            return null;
        }

        return [
            'found'      => true,
            'confidence' => isset($decoded['confidence']) ? (string) $decoded['confidence'] : 'low',
            'sections'   => $sections,
        ];
    }
}
