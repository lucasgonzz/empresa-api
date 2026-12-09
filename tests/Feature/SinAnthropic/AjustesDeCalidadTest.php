<?php

namespace Tests\Feature\SinAnthropic;

use App\Models\Article;
use App\Models\AiTokenUsage;
use App\Services\ArticleDescriptionAiService;
use App\Services\BusquedaPorCodigoDeBarrasService;
use App\Services\EscaneoFacturaCompraService;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\HttpFactorySinSalida;

/**
 * Misión producto-sin-anthropic (9/12/2026): AJUSTES de calidad que salieron de medir a DeepSeek con respuestas
 * reales (informe `trabajo/informes/20261209-producto-sin-anthropic-calidad-real.md`, «Ajustes de código»).
 *
 * Las respuestas de DeepSeek de estos tests son las CRUDAS que se midieron (con datos ficticios), guardadas como
 * fixtures `*_medida*` / `*_medido*` en `tests/Fixtures/SinAnthropic/`. Ningún test sale a la red: el fake atiende
 * sólo a DeepSeek y el freno de la base frena a Anthropic.
 *
 *   1. Descripciones: el verificador tiene que atrapar el MECANISMO inventado («llave de tubo») y no descartar un
 *      «eléctrico» cuando la evidencia trae potencia o tensión.
 *   2. Escaneo de factura: un número de comprobante que no tiene 8 dígitos queda marcado como dato dudoso.
 *   3. Búsqueda por código de barras: si el modelo no buscó pero trae un nombre, UN reintento con razonamiento;
 *      y ningún token especial del modelo se cuela a las consultas ni a los logs.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 */
class AjustesDeCalidadTest extends SinAnthropicTestCase
{
    /* =====================================================================
     * 1. Descripciones: mecanismo inventado y «eléctrico» respaldado por la potencia
     * ================================================================== */

    /**
     * La evidencia de la medición «A»: una llave combinada de acero cromo vanadio, sin una palabra sobre su forma.
     *
     * @return array
     */
    protected function evidencia_de_la_llave(): array
    {
        return [
            'found'          => true,
            'source'         => 'google_name',
            'query'          => 'Llave combinada 10 mm Bahco',
            'max_confidence' => 'medium',
            'structured'     => [],
            'evidence'       => [[
                'title'   => 'Llave combinada Bahco 10 mm',
                'snippet' => 'Llave combinada de acero cromo vanadio, medida 10 mm.',
                'url'     => 'https://ejemplo.test/a',
            ]],
        ];
    }

    /**
     * La evidencia de la medición «B»: un taladro con la potencia en W y el mandril, pero sin la palabra «eléctrico».
     *
     * @return array
     */
    protected function evidencia_del_taladro_tm500(): array
    {
        return [
            'found'          => true,
            'source'         => 'google_name',
            'query'          => 'Taladro percutor Black+Decker TM500',
            'max_confidence' => 'high',
            'structured'     => [],
            'evidence'       => [[
                'title'   => 'Taladro percutor Black+Decker TM500',
                'snippet' => 'Potencia 500 W. Mandril de 13 mm. Velocidad variable hasta 2800 rpm.',
                'url'     => 'https://ejemplo.test/b',
            ]],
        ];
    }

    /**
     * Genera la descripción de un artículo con una fixture y devuelve el resultado de generate().
     *
     * @param  string  $fixture
     * @param  string  $nombre_del_articulo
     * @param  array   $evidencia
     * @return array
     */
    protected function describir_con(string $fixture, string $nombre_del_articulo, array $evidencia): array
    {
        $this->fingir_deepseek(function () use ($fixture) {
            return Http::response($this->fixture($fixture), 200);
        });

        $articulo = Article::create(['name' => $nombre_del_articulo, 'user_id' => $this->dueno->id]);

        return (new ArticleDescriptionAiService())->generate($articulo, $evidencia);
    }

    /**
     * Corre datos_no_respaldados() (protegido) con una evidencia de título y texto, y una descripción de una sección.
     *
     * @param  string  $evidencia  Título de la evidencia (lo que la IA tenía a la vista).
     * @param  string  $descripcion
     * @return array<int, string>
     */
    protected function faltantes_de(string $evidencia, string $descripcion): array
    {
        $articulo       = new Article();
        $articulo->name = 'Producto ficticio de prueba';

        $lookup = [
            'found'    => true,
            'query'    => '',
            'evidence' => [['title' => $evidencia, 'snippet' => '', 'url' => 'https://ejemplo.test/x']],
        ];

        $metodo = new \ReflectionMethod(ArticleDescriptionAiService::class, 'datos_no_respaldados');
        $metodo->setAccessible(true);

        return $metodo->invoke(new ArticleDescriptionAiService(), $articulo, $lookup, [['title' => 'Descripcion', 'content' => $descripcion]]);
    }

    /**
     * Medido: A inventó «llave de tubo» (2 de 3 veces) y la forma «boca combinada». La evidencia sólo dice
     * «llave combinada de acero cromo vanadio, 10 mm»: no hay cifra ni material nuevo que el verificador viera.
     * Tiene que descartarse la descripción entera.
     *
     * @return void
     */
    public function test_el_mecanismo_inventado_de_la_llave_se_descarta(): void
    {
        $resultado = $this->describir_con('descripcion_mecanismo_inventado_flash.json', 'Llave combinada 10 mm Bahco', $this->evidencia_de_la_llave());

        $this->assertFalse($resultado['found'], 'Una descripción que inventa «llave de tubo» no se guarda.');
        $this->assertSame([], $resultado['sections']);
        $this->assertStringContainsString('llave de tubo', (string) $resultado['reason']);
    }

    /**
     * La otra respuesta medida de A: «herramienta de boca combinada». Tampoco está en la evidencia.
     *
     * @return void
     */
    public function test_la_forma_inventada_de_la_boca_se_descarta(): void
    {
        $resultado = $this->describir_con('descripcion_mecanismo_boca_inventado_flash.json', 'Llave combinada 10 mm Bahco', $this->evidencia_de_la_llave());

        $this->assertFalse($resultado['found']);
        $this->assertStringContainsString('boca', (string) $resultado['reason']);
    }

    /**
     * Medido: B (taladro) se descartó 3 de 3 siendo correcta, por «electrica»: la evidencia trae «500 W» y «mandril»
     * pero no esa palabra. Un artefacto que declara potencia en W es eléctrico: tiene que pasar.
     *
     * @return void
     */
    public function test_el_taladro_electrico_con_la_potencia_en_la_evidencia_pasa(): void
    {
        foreach (['descripcion_electrica_con_potencia_flash.json', 'descripcion_electrica_con_potencia_2_flash.json'] as $fixture) {
            $resultado = $this->describir_con($fixture, 'Taladro percutor TM500', $this->evidencia_del_taladro_tm500());

            $this->assertTrue($resultado['found'], $fixture . ': un taladro de 500 W es eléctrico; ' . (string) $resultado['reason']);
            $this->assertNotEmpty($resultado['sections']);
        }
    }

    /**
     * «Eléctrico» sigue sin poder inventarse cuando la evidencia no trae ninguna potencia, tensión ni amperaje.
     * Un «5 a 10» de un giro no es un amperaje.
     *
     * @return void
     */
    public function test_electrico_sin_potencia_ni_tension_en_la_evidencia_sigue_siendo_invento(): void
    {
        $this->assertContains('electrica', $this->faltantes_de('Lámpara de mano', 'Lámpara eléctrica.'));
        $this->assertContains('electrica', $this->faltantes_de('Lámpara de 5 a 10 piezas', 'Lámpara eléctrica.'));
        $this->assertSame([], $this->faltantes_de('Lámpara de mano eléctrica', 'Lámpara eléctrica.'), 'Si la evidencia lo dice, pasa.');
    }

    /**
     * Con potencia (W, kW), tensión (V) o amperaje (A, amp) en la evidencia, «eléctrico/eléctrica» está respaldado.
     *
     * @return void
     */
    public function test_electrico_con_w_v_o_a_en_la_evidencia_pasa(): void
    {
        $this->assertSame([], $this->faltantes_de('Lámpara 650 W', 'Lámpara eléctrica.'));
        $this->assertSame([], $this->faltantes_de('Lámpara 1,5 kW', 'Lámpara eléctrica.'));
        $this->assertSame([], $this->faltantes_de('Lámpara 220 V', 'Herramienta eléctrica.'));
        $this->assertSame([], $this->faltantes_de('Cargador 2 A', 'Cargador eléctrico.'));
        $this->assertSame([], $this->faltantes_de('Cargador 2 amp', 'Cargador eléctrico.'));
    }

    /**
     * Lo que se relajó es sólo «electric»: el resto de los rasgos sigue exigiendo la evidencia, aunque haya potencia.
     *
     * @return void
     */
    public function test_la_potencia_no_respalda_otros_rasgos(): void
    {
        $this->assertContains('inalambrico', $this->faltantes_de('Taladro 650 W', 'Taladro inalámbrico.'));
        $this->assertContains('bateria', $this->faltantes_de('Taladro 650 W', 'Taladro a batería.'));
        $this->assertContains('acero', $this->faltantes_de('Taladro 650 W', 'Mandril de acero.'));
    }

    /**
     * Los mecanismos típicos que un modelo inventa, cada uno cuando la evidencia no lo trae.
     *
     * @return array<string, array>
     */
    public function proveedor_de_mecanismos(): array
    {
        return [
            'llave de tubo'  => ['Llave combinada 10 mm', 'Combina una boca fija con una llave de tubo.', 'llave de tubo'],
            'llave de copa'  => ['Juego de herramientas 10 mm', 'Trae una llave de copa.', 'llave de copa'],
            'boca combinada' => ['Llave 10 mm', 'Es una herramienta de boca combinada.', 'boca'],
            'autoajustable'  => ['Taladro 650 W', 'Con portaherramientas autoajustable.', 'autoajustable'],
            'con llave'      => ['Taladro 650 W', 'Se ajusta con llave.', 'con llave'],
            'a rosca'        => ['Grifo 1/2"', 'Se conecta a rosca.', 'a rosca'],
        ];
    }

    /**
     * @dataProvider proveedor_de_mecanismos
     *
     * @param  string  $evidencia
     * @param  string  $descripcion
     * @param  string  $esperado  Fragmento que tiene que aparecer en lo no respaldado.
     * @return void
     */
    public function test_cada_mecanismo_inventado_se_atrapa(string $evidencia, string $descripcion, string $esperado): void
    {
        $faltantes = implode(' | ', $this->faltantes_de($evidencia, $descripcion));

        $this->assertStringContainsString($esperado, $faltantes, 'El mecanismo «' . $esperado . '» no está en la evidencia y tiene que atraparse.');
    }

    /**
     * Si la evidencia SÍ trae el mecanismo, la descripción que lo repite pasa (sólo se atrapa lo inventado).
     *
     * @return void
     */
    public function test_el_mecanismo_que_la_evidencia_trae_no_se_atrapa(): void
    {
        $this->assertSame([], $this->faltantes_de('Llave de tubo 10 mm', 'Llave de tubo de 10 mm.'));
        $this->assertSame([], $this->faltantes_de('Llave de boca combinada 10 mm', 'Llave de boca combinada de 10 mm.'));
        $this->assertSame([], $this->faltantes_de('Taladro autoajustable 650 W', 'Taladro autoajustable de 650 W.'));
        $this->assertSame([], $this->faltantes_de('Grifo 1/2" a rosca', 'Grifo de 1/2" a rosca.'));
    }

    /**
     * Hallazgo del revisor: una frase de mecanismo sólo es inventada si el CONCEPTO (boca, llave, rosca, tubo...) no
     * aparece en la evidencia. Si la evidencia dice lo mismo con otras palabras, la descripción fiel pasa.
     *
     * @return array<string, array>
     */
    public function proveedor_de_descripciones_fieles_con_otras_palabras(): array
    {
        return [
            'boca-estria'  => ['Llave combinada boca-estria 10 mm', 'Llave combinada de boca y estría de 10 mm.'],
            'llaves'       => ['Candado de bronce 40 mm con 3 llaves', 'Candado de bronce de 40 mm con llave.'],
            'rosca hembra' => ['Codo polipropileno 1/2 rosca hembra', 'Codo de polipropileno de 1/2 a rosca hembra.'],
            'tapa rosca'   => ['Frasco tapa rosca 500 ml', 'Frasco de 500 ml con tapa a rosca.'],
        ];
    }

    /**
     * @dataProvider proveedor_de_descripciones_fieles_con_otras_palabras
     *
     * @param  string  $evidencia
     * @param  string  $descripcion
     * @return void
     */
    public function test_la_descripcion_fiel_con_otras_palabras_pasa(string $evidencia, string $descripcion): void
    {
        $this->assertSame([], $this->faltantes_de($evidencia, $descripcion));
    }

    /**
     * Los inventos medidos siguen descartándose cuando la evidencia no menciona el concepto: «tubo», «boca», «copa».
     *
     * @return void
     */
    public function test_los_inventos_medidos_siguen_descartandose_sin_el_concepto(): void
    {
        $this->assertNotSame([], $this->faltantes_de('Llave combinada de acero cromo vanadio, medida 10 mm.', 'Combina el formato de llave de un extremo con el de llave de tubo del otro.'));
        $this->assertNotSame([], $this->faltantes_de('Llave combinada de acero cromo vanadio, medida 10 mm.', 'Es una herramienta de boca combinada.'));
        $this->assertNotSame([], $this->faltantes_de('Llave combinada de acero cromo vanadio, medida 10 mm.', 'Funciones de llave de boca fija y llave de tubo.'));
        $this->assertNotSame([], $this->faltantes_de('Juego de herramientas 10 mm', 'Trae una llave de copa.'));
    }

    /**
     * Una descripción fiel de la llave (sólo lo que dice la evidencia) pasa entera.
     *
     * @return void
     */
    public function test_una_descripcion_fiel_de_la_llave_pasa(): void
    {
        $this->assertSame([], $this->faltantes_de(
            'Llave combinada Bahco 10 mm. Llave combinada de acero cromo vanadio, medida 10 mm.',
            'Llave combinada Bahco de 10 mm, de acero cromo vanadio.'
        ));
    }

    /**
     * El system prompt trae la regla nueva: no describir el mecanismo, la forma ni el funcionamiento si la
     * evidencia no lo dice. (Las otras reglas siguen.)
     *
     * @return void
     */
    public function test_el_system_prompt_prohibe_describir_el_mecanismo(): void
    {
        $metodo = new \ReflectionMethod(ArticleDescriptionAiService::class, 'build_system_prompt');
        $metodo->setAccessible(true);

        $prompt = (string) $metodo->invoke(new ArticleDescriptionAiService());

        $this->assertStringContainsString('mecanismo', $prompt);
        $this->assertStringContainsString('funcionamiento', $prompt);
        $this->assertStringContainsString('Prohibido inventar especificaciones tecnicas', $prompt);
    }

    /* =====================================================================
     * 2. Escaneo de factura: el número de comprobante de longitud rara es dato dudoso
     * ================================================================== */

    /**
     * Corre parse_respuesta() (protegido) con el cuerpo de una fixture y devuelve la lectura parseada.
     *
     * @param  array  $cuerpo
     * @return array
     */
    protected function parsear_factura(array $cuerpo): array
    {
        $metodo = new \ReflectionMethod(EscaneoFacturaCompraService::class, 'parse_respuesta');
        $metodo->setAccessible(true);

        return $metodo->invoke(new EscaneoFacturaCompraService(), $cuerpo);
    }

    /**
     * Un cuerpo de la factura ficticia que cierra, con el punto de venta y el número que se pidan.
     *
     * @param  string|null  $punto_venta
     * @param  string|null  $numero
     * @return array
     */
    protected function cuerpo_de_factura_con(?string $punto_venta, ?string $numero): array
    {
        $cuerpo = $this->fixture('escaneo_factura_flash.json');
        $texto  = json_decode($cuerpo['content'][0]['text'], true);

        $texto['factura']['punto_venta'] = $punto_venta;
        $texto['factura']['numero']      = $numero;

        $cuerpo['content'][0]['text'] = json_encode($texto);

        return $cuerpo;
    }

    /**
     * Medido (F3): el modelo leyó «000001003» (9 dígitos) por «00001003» y NO lo marcó dudoso. Tiene que quedar en
     * `campos_dudosos` como `numero`, y el contrato de la factura no cambia (mismas claves, `code` armado igual).
     *
     * @return void
     */
    public function test_el_numero_de_nueve_digitos_medido_queda_como_dudoso(): void
    {
        $lectura = $this->parsear_factura($this->fixture('escaneo_factura_numero_largo_medido_flash.json'));

        $this->assertSame('000001003', $lectura['factura']['numero']);
        $this->assertContains('numero', $lectura['factura']['campos_dudosos']);
        $this->assertSame('0003-000001003', $lectura['factura']['code'], 'El valor leído se conserva: sólo se avisa.');
    }

    /**
     * Medido (F1): el modelo leyó «000101» (6 dígitos) y ya lo había marcado: el aviso sigue una sola vez.
     *
     * @return void
     */
    public function test_el_numero_corto_ya_marcado_no_se_duplica(): void
    {
        $lectura = $this->parsear_factura($this->fixture('escaneo_factura_numero_corto_medido_flash.json'));

        $this->assertSame(['numero'], array_values(array_filter($lectura['factura']['campos_dudosos'], function ($campo) {
            return $campo === 'numero';
        })));
    }

    /**
     * Un número de 8 dígitos con punto de venta de 4 es el formato de siempre: nada dudoso. Tampoco se marca un
     * número que no se leyó (null): eso ya se ve vacío.
     *
     * @return void
     */
    public function test_el_numero_de_ocho_digitos_no_se_marca(): void
    {
        $bien = $this->parsear_factura($this->cuerpo_de_factura_con('0005', '00001234'));

        $this->assertNotContains('numero', $bien['factura']['campos_dudosos']);
        $this->assertNotContains('punto_venta', $bien['factura']['campos_dudosos']);
        $this->assertSame('0005-00001234', $bien['factura']['code']);

        $sin_leer = $this->parsear_factura($this->cuerpo_de_factura_con('0005', null));

        $this->assertNotContains('numero', $sin_leer['factura']['campos_dudosos']);
    }

    /**
     * Formato inconsistente con «punto de venta - número»: el guion adentro del número, letras, o un punto de venta
     * que no es un número de hasta 5 dígitos.
     *
     * @return void
     */
    public function test_el_formato_inconsistente_se_marca(): void
    {
        $con_guion = $this->parsear_factura($this->cuerpo_de_factura_con('0005', '0005-00001234'));
        $this->assertContains('numero', $con_guion['factura']['campos_dudosos'], 'El punto de venta no va dentro del número.');

        $con_letras = $this->parsear_factura($this->cuerpo_de_factura_con('0005', '0000123O'));
        $this->assertContains('numero', $con_letras['factura']['campos_dudosos'], 'Una letra en medio del número.');

        $largo = $this->parsear_factura($this->cuerpo_de_factura_con('000005', '00001234'));
        $this->assertContains('punto_venta', $largo['factura']['campos_dudosos'], 'Un punto de venta de seis dígitos no existe.');

        $con_letra_pv = $this->parsear_factura($this->cuerpo_de_factura_con('00A5', '00001234'));
        $this->assertContains('punto_venta', $con_letra_pv['factura']['campos_dudosos']);
    }

    /**
     * De punta a punta: la lectura cierra (renglones y totales) pero el número es de 6 dígitos. NO se relee (un
     * número dudoso es un dato para mirar, no una razón de pagar otra lectura), pero queda visible en la revisión.
     *
     * @return void
     */
    public function test_escanear_deja_el_numero_dudoso_visible_sin_pedir_otra_lectura(): void
    {
        $cuerpo = $this->cuerpo_de_factura_con('0005', '001234');

        $this->fingir_deepseek(function () use ($cuerpo) {
            return Http::response($cuerpo, 200);
        });

        $lectura = (new EscaneoFacturaCompraService())->escanear($this->escaneo_con_foto());

        $this->assertSame(1, $this->pedidos_a_deepseek, 'El número dudoso no dispara la relectura.');
        $this->assertContains('numero', $lectura['factura']['campos_dudosos']);
        $this->assertSame(EscaneoFacturaCompraService::VERSION_CONTRATO, $lectura['version']);
        $this->assertCount(3, $lectura['articulos']);
        $this->assertFalse($lectura['lectura']['revisada']);
    }

    /**
     * La relectura sigue andando: si la primera no cierra (renglón mal) y trae el número corto, la relectura que lo
     * lee bien lo deja sin marca.
     *
     * @return void
     */
    public function test_la_relectura_que_lee_bien_el_numero_lo_deja_sin_marca(): void
    {
        $primera = $this->fixture('escaneo_factura_mal_leida_flash.json');
        $texto   = json_decode($primera['content'][0]['text'], true);

        $texto['factura']['numero']   = '001234';
        $primera['content'][0]['text'] = json_encode($texto);

        $this->fingir_deepseek(function ($numero) use ($primera) {
            return Http::response($numero === 1 ? $primera : $this->fixture('escaneo_factura_flash.json'), 200);
        });

        $lectura = (new EscaneoFacturaCompraService())->escanear($this->escaneo_con_foto());

        $this->assertSame(2, $this->pedidos_a_deepseek);
        $this->assertTrue($lectura['lectura']['revisada']);
        $this->assertSame('00001234', $lectura['factura']['numero']);
        $this->assertNotContains('numero', $lectura['factura']['campos_dudosos']);
    }

    /* =====================================================================
     * 3. Búsqueda por código de barras: un reintento si no buscó, y sin tokens especiales
     * ================================================================== */

    /** El código que se busca en los tests (el de la medición). */
    const EAN = '7790895000997';

    /**
     * Fake secuencial: el pedido N recibe la fixture N de la lista (el último se repite si hay más pedidos).
     *
     * @param  array<int, string>  $fixtures
     * @return void
     */
    protected function fingir_busqueda_con(array $fixtures): void
    {
        $this->fingir_deepseek(function ($numero) use ($fixtures) {
            $indice = min($numero, count($fixtures)) - 1;

            return Http::response($this->fixture($fixtures[$indice]), 200);
        });
    }

    /**
     * Medido: en 1 de 3 corridas el modelo NO buscó y contestó de memoria «Yerba Taragüi» con URLs inventadas.
     * Hay un nombre y cero búsquedas: UN reintento con el razonamiento prendido (la doc pide búsqueda profunda). El
     * reintento sí busca: el nombre que vale es el del reintento, y el consumo suma los dos pedidos.
     *
     * @return void
     */
    public function test_si_no_busco_y_trae_un_nombre_se_reintenta_una_vez_con_razonamiento(): void
    {
        $this->fingir_busqueda_con(['busqueda_web_de_memoria_medida_flash.json', 'busqueda_web_con_token_especial_medida_flash.json']);

        $web = (new BusquedaPorCodigoDeBarrasService($this->dueno))->buscar_en_la_web(self::EAN);

        $this->assertNotNull($web);
        $this->assertSame(2, $this->pedidos_a_deepseek, 'Exactamente un reintento.');
        $this->assertSame('Gaseosa Coca-Cola Sabor Original 2,25 L', $web['nombre'], 'Vale lo que salió de la búsqueda real, no la memoria.');
        $this->assertSame(2, $web['busquedas']);
        $this->assertNotContains('https://www.taragui.com/', $web['fuentes'], 'Las fuentes inventadas de memoria no pasan.');

        $this->assertSame('disabled', $this->payloads_a_deepseek[0]['thinking']['type']);
        $this->assertSame('enabled', $this->payloads_a_deepseek[1]['thinking']['type'], 'El reintento razona.');
        $this->assertGreaterThan($this->payloads_a_deepseek[1]['thinking']['budget_tokens'], $this->payloads_a_deepseek[1]['max_tokens'], 'El razonamiento cuenta contra max_tokens: tiene que sobrar para el JSON.');
        $this->assertSame($this->payloads_a_deepseek[0]['tools'], $this->payloads_a_deepseek[1]['tools'], 'Mismo buscador de DeepSeek.');
        $this->assertSame([], HttpFactorySinSalida::anthropic_frenados());

        foreach ($this->hosts_vistos as $host) {
            $this->assertStringContainsString('deepseek', $host, 'Ningún pedido a otro proveedor.');
        }

        /* Se pagaron los dos pedidos: 756 + 15199 tokens de entrada. */
        $this->assertSame(756 + 15199, $web['usage']['input_tokens']);
    }

    /**
     * Si el reintento tampoco busca, se descarta como hoy (nombre, marca, descripción y fuentes en null), con un
     * motivo claro, y NO hay un tercer pedido ni uno a otro proveedor.
     *
     * @return void
     */
    public function test_si_el_reintento_tampoco_busca_se_descarta_con_motivo_y_sin_mas_pedidos(): void
    {
        $this->fingir_busqueda_con(['busqueda_web_de_memoria_medida_flash.json']);

        $web = (new BusquedaPorCodigoDeBarrasService($this->dueno))->buscar_en_la_web(self::EAN);

        $this->assertNotNull($web, 'La búsqueda no falló: el modelo no buscó.');
        $this->assertSame(2, $this->pedidos_a_deepseek, 'Un pedido y UN reintento, nunca un tercero.');
        $this->assertNull($web['nombre'], 'Un nombre de memoria no es una ficha.');
        $this->assertNull($web['marca']);
        $this->assertNull($web['descripcion']);
        $this->assertSame([], $web['fuentes']);
        $this->assertSame(0, $web['busquedas']);
        $this->assertSame('sin_busqueda', $web['motivo_descarte']);
        $this->assertSame([], HttpFactorySinSalida::anthropic_frenados());

        foreach ($this->hosts_vistos as $host) {
            $this->assertStringContainsString('deepseek', $host);
        }
    }

    /**
     * Sin nombre no hay nada que reintentar: un «no sé» honesto (nombre null) sin búsquedas se queda en un pedido.
     *
     * @return void
     */
    public function test_sin_nombre_no_se_reintenta(): void
    {
        $sin_nombre = $this->fixture('busqueda_web_de_memoria_medida_flash.json');
        $sin_nombre['content'][0]['text'] = '{"nombre": null, "marca": null, "descripcion": null, "fuentes": []}';

        $this->fingir_deepseek(function () use ($sin_nombre) {
            return Http::response($sin_nombre, 200);
        });

        $web = (new BusquedaPorCodigoDeBarrasService($this->dueno))->buscar_en_la_web(self::EAN);

        $this->assertSame(1, $this->pedidos_a_deepseek);
        $this->assertNull($web['nombre']);
    }

    /**
     * Si buscó de verdad, no hay reintento: un solo pedido y el razonamiento apagado, como siempre.
     *
     * @return void
     */
    public function test_si_busco_no_hay_reintento(): void
    {
        $this->fingir_busqueda_con(['busqueda_web_con_token_especial_medida_flash.json']);

        $web = (new BusquedaPorCodigoDeBarrasService($this->dueno))->buscar_en_la_web(self::EAN);

        $this->assertSame(1, $this->pedidos_a_deepseek);
        $this->assertSame('disabled', $this->payloads_a_deepseek[0]['thinking']['type']);
        $this->assertSame('Gaseosa Coca-Cola Sabor Original 2,25 L', $web['nombre']);
        $this->assertNull($web['motivo_descarte']);
    }

    /**
     * Si el reintento falla (HTTP 5xx), se descarta como hoy: nombre null, un solo reintento (no se insiste) y sin
     * otro proveedor.
     *
     * @return void
     */
    public function test_si_el_reintento_falla_se_descarta_sin_insistir(): void
    {
        $this->fingir_deepseek(function ($numero) {
            return $numero === 1
                ? Http::response($this->fixture('busqueda_web_de_memoria_medida_flash.json'), 200)
                : Http::response(['error' => ['message' => 'boom']], 500);
        });

        $web = (new BusquedaPorCodigoDeBarrasService($this->dueno))->buscar_en_la_web(self::EAN);

        $this->assertSame(2, $this->pedidos_a_deepseek);
        $this->assertNotNull($web);
        $this->assertNull($web['nombre']);
        $this->assertSame('sin_busqueda', $web['motivo_descarte']);
    }

    /**
     * Medido: una consulta salió con basura pegada, `7790895000997 producto<｜end▁of▁thinking｜>{...}`: un token
     * especial del modelo. Las consultas que se informan (para los logs y la depuración) salen limpias.
     *
     * @return void
     */
    public function test_las_consultas_con_tokens_especiales_salen_limpias(): void
    {
        $this->fingir_busqueda_con(['busqueda_web_con_token_especial_medida_flash.json']);

        $web = (new BusquedaPorCodigoDeBarrasService($this->dueno))->buscar_en_la_web(self::EAN);

        $this->assertNotEmpty($web['consultas']);
        $this->assertContains(self::EAN . ' producto', $web['consultas'], 'Se corta desde el token especial.');

        foreach ($web['consultas'] as $consulta) {
            $this->assertStringNotContainsString('<｜', $consulta);
            $this->assertStringNotContainsString('｜>', $consulta);
        }
    }

    /**
     * El saneador, solo: corta desde el primer `<｜` y no toca el texto normal.
     *
     * @return void
     */
    public function test_el_saneador_corta_desde_el_token_especial(): void
    {
        $servicio = new BusquedaPorCodigoDeBarrasService($this->dueno);
        $metodo   = new \ReflectionMethod(BusquedaPorCodigoDeBarrasService::class, 'sanear_tokens_especiales');
        $metodo->setAccessible(true);

        $this->assertSame('7790895000997 producto', $metodo->invoke($servicio, "7790895000997 producto<｜end▁of▁thinking｜>\n\n{\"nombre\": null}"));
        $this->assertSame('Gaseosa Coca-Cola 2,25 L', $metodo->invoke($servicio, 'Gaseosa Coca-Cola 2,25 L'));
        $this->assertSame('', $metodo->invoke($servicio, '<｜begin▁of▁sentence｜>'));
    }
}
