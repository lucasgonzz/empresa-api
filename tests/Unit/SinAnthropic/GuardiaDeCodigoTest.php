<?php

namespace Tests\Unit\SinAnthropic;

use PHPUnit\Framework\TestCase;

/**
 * Misión producto-sin-anthropic (8/12/2026), CA1 y CA4a: la guardia de regresión del CÓDIGO.
 *
 * Pedido de Lucas: "que ningún componente de ComercioCity llame a la API de Claude/Anthropic". Esta guardia
 * escanea el código EJECUTABLE de empresa-api (`app/`, `config/`, `routes/`, `database/seeders/`) —sin
 * comentarios: se descartan los `T_COMMENT` y `T_DOC_COMMENT` con `token_get_all`— y falla si aparece
 * cualquier rastro de una llamada, una clave, un modelo o una configuración de Anthropic. Es la red que
 * impide que alguien vuelva a cablear un `api.anthropic.com` dentro de un año.
 *
 * Extiende el TestCase de PHPUnit (no el de Laravel): lee archivos, no necesita la aplicación ni la base.
 *
 * LISTA BLANCA (ruta + patrón + motivo), explícita y mínima — PLAN §6 CA4:
 *  - `McpConexionController.php` → `anthropic-beta`: el conector MCP "Conectá tu asistente a Claude" es una
 *    ENTRADA (el Claude del cliente nos llama a nosotros), no un egreso de ComercioCity.
 *  - `config/services.php` → los nombres de variable TLS heredados `ANTHROPIC_CAINFO` y `ANTHROPIC_VERIFY_SSL`
 *    (instalaciones WAMP/Windows viejas): no son llamadas ni están entre los patrones prohibidos; se documentan
 *    acá para que nadie los "limpie" y rompa el TLS de esas instalaciones (R8 del plan).
 *
 * LISTAS TEMPORALES (documentadas, las vacían las otras unidades): los archivos de U2/U3 todavía no migraron;
 * `test_las_listas_pendientes_solo_pueden_achicarse` hace fallar el test si uno de la lista ya está limpio, así
 * que quien migra el archivo tiene que sacarlo de la lista.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 */
class GuardiaDeCodigoTest extends TestCase
{
    /**
     * Los patrones prohibidos en código ejecutable. `x-api-key` es literal, en minúsculas y sensible a
     * mayúsculas: el `'X-API-KEY'` de Serper (ArticleWebFactsService) y `X-Admin-Api-Key` no matchean.
     *
     * @var array<string, string>
     */
    const PATRONES_PROHIBIDOS = [
        'host de la API de Anthropic'  => '/api\.anthropic\.com/',
        'header anthropic-version'     => '/anthropic-version/',
        'header anthropic-beta'        => '/anthropic-beta/',
        'header x-api-key'             => '/x-api-key/',
        'config services.anthropic'    => '/services\.anthropic/',
        'ProveedorIaHelper::ANTHROPIC' => '/ProveedorIaHelper::ANTHROPIC/',
        'id de modelo claude-*'        => '/claude-(haiku|sonnet|opus|instant|\d)/',
        'variable ANTHROPIC_*'         => '/ANTHROPIC_(API_KEY|MODEL|BASE_URL)/',
        'búsqueda web de Anthropic'    => '/web_search_20250305/',
        'paquete @anthropic-ai'        => '/@anthropic-ai/',
    ];

    /**
     * Lista blanca: ruta relativa => [patrón (clave de PATRONES_PROHIBIDOS) => motivo].
     *
     * @var array<string, array<string, string>>
     */
    const LISTA_BLANCA = [
        'app/Http/Controllers/McpConexionController.php' => [
            'header anthropic-beta' => 'Snippet del conector MCP: Claude del cliente nos llama (entrada), no es un egreso nuestro.',
        ],
    ];

    /**
     * PENDIENTE TEMPORAL de U2 (flujos de texto: resúmenes, descripciones, paletas, catálogo PDF). U2 vacía
     * esta lista a medida que migra cada archivo.
     *
     * @var array<int, string>
     */
    const PENDIENTES_U2 = [
        'app/Services/ArticleDescriptionAiService.php',
        'app/Services/LogoPaletteAiService.php',
        'app/Services/Importacion/CatalogoPdf.php',
        'app/Services/StockSuggestion/ResumenIaService.php',
        'app/Services/PurchaseSuggestion/ResumenIaComprasService.php',
        'app/Services/OfertasClientes/ResumenIaOfertasService.php',
        'app/Services/ActividadDeClientes/ResumenIaActividadService.php',
    ];

    /**
     * PENDIENTE TEMPORAL de U3 (flujos con capacidades: escaneo, código de barras, ProductFacts). U3 vacía
     * esta lista a medida que migra cada archivo.
     *
     * @var array<int, string>
     */
    const PENDIENTES_U3 = [
        'app/Services/EscaneoFacturaCompraService.php',
        'app/Services/BusquedaPorCodigoDeBarrasService.php',
        'app/Services/ProductFacts/ArticleWebFactsService.php',
    ];

    /**
     * PENDIENTE FUERA DEL BLOQUE `archivos` DEL PLAN: sólo nombran `ANTHROPIC_API_KEY` en el TEXTO de un motivo
     * visible («falta la clave de la IA (ANTHROPIC_API_KEY)…»). No están en el plan: la unidad U1 frenó y lo
     * reportó; el Coordinador decide si se suman al alcance (y entonces se vacía esta lista).
     *
     * @var array<int, string>
     */
    const PENDIENTES_FUERA_DEL_PLAN = [
        'app/Http/Controllers/Helpers/ImageAssignmentRunHelper.php',
        'app/Http/Controllers/Helpers/DimensionSearchRunHelper.php',
        'app/Services/CategoriaImagenValidacionService.php',
    ];

    /**
     * Las pistas EJEC / CONF / DEP del INVENTARIO de empresa-api (filas E1-E18 y C1-C16): data provider
     * escrito a mano con esas rutas. Cada una tiene que quedar limpia (salvo las listas pendientes).
     *
     * @return array<string, array<int, string>>
     */
    public function proveedor_de_pistas_del_inventario(): array
    {
        $rutas = [
            'E1 descripciones'                => 'app/Services/ArticleDescriptionAiService.php',
            'E2 paletas de logos'             => 'app/Services/LogoPaletteAiService.php',
            'E3 excel articulos'              => 'app/Http/Controllers/Helpers/import/article/AiExcelAnalyzer.php',
            'E3 excel clientes'               => 'app/Http/Controllers/Helpers/import/client/AiClientAnalyzer.php',
            'E3 excel proveedores'            => 'app/Http/Controllers/Helpers/import/provider/AiProviderAnalyzer.php',
            'E3 relaciones parecidas'         => 'app/Http/Controllers/Helpers/import/relaciones/RelacionesParecidasIa.php',
            'E4 catalogo pdf'                 => 'app/Services/Importacion/CatalogoPdf.php',
            'E5 escaneo de facturas'          => 'app/Services/EscaneoFacturaCompraService.php',
            'E6 codigo de barras'             => 'app/Services/BusquedaPorCodigoDeBarrasService.php',
            'E6 codigo de barras (helper)'    => 'app/Http/Controllers/Helpers/asistente_ia/BusquedaPorCodigoDeBarrasIaHelper.php',
            'E7 fichas web'                   => 'app/Services/ProductFacts/ArticleWebFactsService.php',
            'E7 enriquecimiento'              => 'app/Services/ProductFacts/ProductFactsResearchService.php',
            'E8 resumen stock'                => 'app/Services/StockSuggestion/ResumenIaService.php',
            'E9 resumen compras'              => 'app/Services/PurchaseSuggestion/ResumenIaComprasService.php',
            'E10 resumen ofertas'             => 'app/Services/OfertasClientes/ResumenIaOfertasService.php',
            'E11 resumen actividad'           => 'app/Services/ActividadDeClientes/ResumenIaActividadService.php',
            'E12 transcripcion de fotos'      => 'app/Http/Controllers/Helpers/asistente_ia/TranscripcionDeFotosIaHelper.php',
            'E13 proveedor / modelo'          => 'app/Http/Controllers/Helpers/asistente_ia/ProveedorIaHelper.php',
            'E14 bot de whatsapp'             => 'app/Services/WhatsappBotAiService.php',
            'E15 validacion de imagenes'      => 'app/Services/ArticleImageValidationService.php',
            'E15 imagenes de categorias'      => 'app/Services/CategoriaImagenValidacionService.php',
            'E15 asignacion de imagenes'      => 'app/Http/Controllers/Helpers/ImageAssignmentRunHelper.php',
            'E16 medidas (corrida)'           => 'app/Http/Controllers/Helpers/DimensionSearchRunHelper.php',
            'E17 asistente'                   => 'app/Services/AsistenteIa/AsistenteIaService.php',
            'E18 embeddings (TLS)'            => 'app/Services/ArticleEmbeddingService.php',
            'E18 audio (TLS)'                 => 'app/Http/Controllers/Helpers/asistente_ia/TranscripcionDeAudioIaHelper.php',
            'C1-C3 modelos por tarea'         => 'app/Http/Controllers/Helpers/asistente_ia/ModelosIaHelper.php',
            'C5 config de servicios'          => 'config/services.php',
            'C6 config de app'                => 'config/app.php',
            'C8 disponibilidad del canal'     => 'app/Http/Controllers/AdminSync/AsistenteController.php',
            'C9 config del asistente'         => 'app/Http/Controllers/AsistenteConfigController.php',
            'C10 consumo de tokens'           => 'app/Http/Controllers/Helpers/AiTokenUsageHelper.php',
            'C13 log de imagenes'             => 'app/Services/ImageAssignment/ImageServiceCallLogger.php',
            'C14 conector MCP (lista blanca)' => 'app/Http/Controllers/McpConexionController.php',
        ];

        $casos = [];

        foreach ($rutas as $nombre => $ruta) {
            $casos[$nombre] = [$ruta];
        }

        return $casos;
    }

    /**
     * La raíz del repo.
     *
     * @return string
     */
    protected function raiz(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * El código EJECUTABLE de un archivo PHP: todo menos los comentarios (`T_COMMENT`, `T_DOC_COMMENT`).
     *
     * @param  string  $ruta_absoluta
     * @return string
     */
    protected function codigo_sin_comentarios(string $ruta_absoluta): string
    {
        $fuente = (string) file_get_contents($ruta_absoluta);
        $codigo = '';

        foreach (token_get_all($fuente) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }

                $codigo .= $token[1];

                continue;
            }

            $codigo .= $token;
        }

        return $codigo;
    }

    /**
     * Los patrones prohibidos que aparecen en un archivo, descontando la lista blanca.
     *
     * @param  string  $ruta_relativa
     * @return array<int, string>  Los nombres de los patrones encontrados.
     */
    protected function patrones_encontrados(string $ruta_relativa): array
    {
        $codigo      = $this->codigo_sin_comentarios($this->raiz() . '/' . $ruta_relativa);
        $permitidos  = isset(self::LISTA_BLANCA[$ruta_relativa]) ? self::LISTA_BLANCA[$ruta_relativa] : [];
        $encontrados = [];

        foreach (self::PATRONES_PROHIBIDOS as $nombre => $patron) {
            if (isset($permitidos[$nombre])) {
                continue;
            }

            if (preg_match($patron, $codigo) === 1) {
                $encontrados[] = $nombre;
            }
        }

        return $encontrados;
    }

    /**
     * Todos los .php ejecutables del repo (app, config, routes, database/seeders), rutas relativas.
     *
     * @return array<int, string>
     */
    protected function archivos_ejecutables(): array
    {
        $raiz     = $this->raiz();
        $archivos = [];

        foreach (['app', 'config', 'routes', 'database/seeders'] as $carpeta) {
            $iterador = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($raiz . '/' . $carpeta, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterador as $archivo) {
                if (substr($archivo->getPathname(), -4) === '.php') {
                    $archivos[] = str_replace('\\', '/', substr($archivo->getPathname(), strlen($raiz) + 1));
                }
            }
        }

        sort($archivos);

        return $archivos;
    }

    /**
     * Los archivos que están en alguna de las listas temporales.
     *
     * @return array<int, string>
     */
    protected function pendientes(): array
    {
        return array_merge(self::PENDIENTES_U2, self::PENDIENTES_U3, self::PENDIENTES_FUERA_DEL_PLAN);
    }

    /**
     * CA1: cada pista del inventario existe y queda limpia (0 coincidencias de los patrones prohibidos).
     * Los archivos de las listas temporales se saltean con el motivo; ahí manda
     * `test_las_listas_pendientes_solo_pueden_achicarse`.
     *
     * @dataProvider proveedor_de_pistas_del_inventario
     *
     * @param  string  $ruta
     * @return void
     */
    public function test_cada_pista_del_inventario_queda_limpia(string $ruta): void
    {
        $this->assertFileExists($this->raiz() . '/' . $ruta, 'La pista del inventario ya no existe: actualizá la lista.');

        if (in_array($ruta, $this->pendientes(), true)) {
            $this->markTestSkipped($ruta . ' está en una lista pendiente (U2/U3 o fuera del plan).');
        }

        $this->assertSame(
            [],
            $this->patrones_encontrados($ruta),
            $ruta . ' todavía tiene rastros de Anthropic en código ejecutable.'
        );
    }

    /**
     * CA4a: ningún archivo ejecutable del repo (app, config, routes, seeders) tiene un patrón prohibido,
     * salvo la lista blanca y las listas temporales.
     *
     * @return void
     */
    public function test_el_repo_entero_no_tiene_rastros_de_anthropic(): void
    {
        $sucios = [];

        foreach ($this->archivos_ejecutables() as $ruta) {
            if (in_array($ruta, $this->pendientes(), true)) {
                continue;
            }

            $encontrados = $this->patrones_encontrados($ruta);

            if ($encontrados !== []) {
                $sucios[] = $ruta . ' → ' . implode(', ', $encontrados);
            }
        }

        $this->assertSame([], $sucios, "Rastros de Anthropic en código ejecutable:\n" . implode("\n", $sucios));
    }

    /**
     * Las listas temporales sólo pueden achicarse: un archivo que ya está limpio (o que ya no existe) tiene que
     * salir de la lista, así quien migra U2/U3 las vacía.
     *
     * @return void
     */
    public function test_las_listas_pendientes_solo_pueden_achicarse(): void
    {
        $limpios = [];

        foreach ($this->pendientes() as $ruta) {
            if (! is_file($this->raiz() . '/' . $ruta) || $this->patrones_encontrados($ruta) === []) {
                $limpios[] = $ruta;
            }
        }

        $this->assertSame([], $limpios, "Estos archivos ya están limpios: sacalos de la lista pendiente:\n" . implode("\n", $limpios));
    }

    /**
     * La lista blanca es mínima y cada entrada tiene su motivo y su patrón real.
     *
     * @return void
     */
    public function test_la_lista_blanca_es_minima_y_tiene_motivo(): void
    {
        $this->assertCount(1, self::LISTA_BLANCA, 'La lista blanca de empresa-api es una sola entrada (conector MCP).');

        foreach (self::LISTA_BLANCA as $ruta => $patrones) {
            $this->assertFileExists($this->raiz() . '/' . $ruta);

            foreach ($patrones as $nombre => $motivo) {
                $this->assertArrayHasKey($nombre, self::PATRONES_PROHIBIDOS);
                $this->assertNotSame('', trim($motivo));
                $this->assertSame(
                    1,
                    preg_match(self::PATRONES_PROHIBIDOS[$nombre], $this->codigo_sin_comentarios($this->raiz() . '/' . $ruta)),
                    $ruta . ' no usa el patrón "' . $nombre . '": sacalo de la lista blanca.'
                );
            }
        }
    }

    /**
     * El .env.example (documentación del despliegue) no define variables de Anthropic: DeepSeek es el único
     * proveedor de IA. Se ignoran las líneas comentadas.
     *
     * @return void
     */
    public function test_el_env_example_no_define_variables_de_anthropic(): void
    {
        $lineas  = file($this->raiz() . '/.env.example', FILE_IGNORE_NEW_LINES);
        $activas = [];

        foreach ($lineas as $linea) {
            if (preg_match('/^\s*ANTHROPIC_(API_KEY|MODEL[A-Z_]*|BASE_URL)\s*=/', $linea) === 1) {
                $activas[] = $linea;
            }
        }

        $this->assertSame([], $activas, '.env.example todavía define variables de Anthropic.');
        $this->assertSame(1, preg_match('/^DEEPSEEK_API_KEY=/m', (string) file_get_contents($this->raiz() . '/.env.example')), 'DEEPSEEK_API_KEY sigue documentada.');
    }
}
