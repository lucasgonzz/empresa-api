<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\BusquedaPorPalabrasIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261208, unidad U267 (I3, media) — buscar con o sin tilde, y ofrecer los parecidos cuando no se encuentra.
 *
 * 🔴 EL CASO REAL (San Blas, 07/12): «sillón» no encontró «SILLON REPOSERA VARIOS COLORES». Todo el lado PHP ya normaliza tildes, pero
 * el lado SQL (los LIKE de `BusquedaPorPalabrasIaHelper`) depende de la collation de cada base: en `utf8mb4_unicode_ci` «sillón»
 * encuentra «SILLON», en `utf8mb4_bin` no. No se pudo medir la collation de las bases de producción; el arreglo es dejar la búsqueda
 * INDEPENDIENTE de la collation.
 *
 * Contrato (CA8 y CA9 del PLAN):
 *  - cuando la palabra o la frase lleva una vocal con tilde o diéresis (á é í ó ú ü), cada LIKE suma un OR con la variante sin tilde.
 *    La ñ NO se toca («caño» no es «cano»). Sin tildes el SQL queda idéntico al de hoy.
 *  - las consultas de UN artículo que no encuentran nada devuelven los `parecidos` (y la nota de ofrecerlos: nunca elegir).
 *
 * Guardas (pasan hoy, en la base de testing `utf8mb4_unicode_ci`, y tienen que seguir pasando): «sillón» encuentra «SILLON REPOSERA…» en
 * `consultar_stock_de_articulos`, `consultar_stock_por_deposito` y `consultar_historial_de_articulo`.
 *
 * Nada sale a la red. IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U267_Busqueda_sin_tildes_y_parecidos_Test extends EmpresaTestCase
{
    /** El artículo del caso real, tal como está cargado (en mayúsculas y sin tilde). */
    const NOMBRE_DEL_ARTICULO = 'SILLON REPOSERA VARIOS COLORES';

    /** @var User El dueño autenticado del fixture. */
    protected $dueno;

    /** @var Article El artículo del caso real. */
    protected $sillon;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key' => null,
            'services.deepseek.api_key'  => 'clave-deepseek-de-prueba-u267',
            'broadcasting.default'       => 'null',
        ]);

        $this->dueno = auth()->user();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (!$extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Agentes de IA']);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');

        $this->sillon = Article::create([
            'name'        => self::NOMBRE_DEL_ARTICULO,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => 30000,
            'cost'        => 20000,
            'stock'       => 5,
            'iva_id'      => 2,
        ])->fresh();
    }

    // ---------------------------------------------------------------------
    // Utilidades
    // ---------------------------------------------------------------------

    /**
     * Corre una herramienta por el despacho real del bucle y devuelve el cuerpo decodificado.
     *
     * @param  string  $herramienta
     * @param  array  $input
     * @return array
     */
    protected function llamar($herramienta, array $input)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Buscame el sillón', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u267_' . uniqid(),
            'name'  => $herramienta,
            'input' => $input,
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);

        return $cuerpo;
    }

    // ---------------------------------------------------------------------
    // CA8
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA8: `filtrar(Article::query(), 'sillón', ['name'])` lleva entre sus bindings `%sillon%` ADEMÁS de `%sillón%`; lo mismo con la
     * diéresis («pingüino» → `%pinguino%`) y en `ordenar_por_frase`. Con «caño» NO agrega «cano»: la ñ no es una tilde.
     *
     * @test
     */
    public function test_la_variante_sin_tilde_viaja_en_el_sql()
    {
        $con_tilde = BusquedaPorPalabrasIaHelper::filtrar(Article::query(), 'sillón', ['name'])->getBindings();

        $this->assertContains('%sillón%', $con_tilde, 'Precondición: lo que dijo la persona sigue buscándose tal cual.');
        $this->assertContains('%sillon%', $con_tilde, 'La variante sin tilde viaja en el SQL: ' . json_encode($con_tilde, JSON_UNESCAPED_UNICODE));

        $con_dieresis = BusquedaPorPalabrasIaHelper::filtrar(Article::query(), 'pingüino', ['name'])->getBindings();

        $this->assertContains('%pinguino%', $con_dieresis, 'La diéresis también: ' . json_encode($con_dieresis, JSON_UNESCAPED_UNICODE));

        $con_enie = BusquedaPorPalabrasIaHelper::filtrar(Article::query(), 'caño', ['name'])->getBindings();

        $this->assertContains('%caño%', $con_enie, 'Precondición: «caño» se busca tal cual.');

        foreach ($con_enie as $binding) {
            $this->assertStringNotContainsString('cano', (string) $binding, 'La ñ NO se toca: «caño» no es «cano».');
        }

        $sin_tilde = BusquedaPorPalabrasIaHelper::filtrar(Article::query(), 'sillon', ['name']);

        $this->assertSame(['%sillon%', '%sillon%'], $sin_tilde->getBindings(), 'Sin tildes el SQL queda idéntico al de hoy.');

        $orden = BusquedaPorPalabrasIaHelper::ordenar_por_frase(Article::query(), 'sillón', ['name'])->getBindings();

        $this->assertContains('%sillon%', $orden, 'El orden por frase también lleva la variante: ' . json_encode($orden, JSON_UNESCAPED_UNICODE));
    }

    /**
     * CA8, guarda (pasa hoy en `utf8mb4_unicode_ci` y tiene que seguir pasando): «sillón» encuentra «SILLON REPOSERA VARIOS COLORES» en
     * `consultar_stock_de_articulos`, `consultar_stock_por_deposito` y `consultar_historial_de_articulo`.
     *
     * @test
     */
    public function test_sillon_se_encuentra_en_todas_las_consultas()
    {
        $stock = $this->llamar('consultar_stock_de_articulos', ['busqueda' => 'sillón']);
        $filas = isset($stock['articulos']) ? $stock['articulos'] : $stock;

        $this->assertCount(1, $filas, 'consultar_stock_de_articulos: ' . json_encode($stock, JSON_UNESCAPED_UNICODE));
        $this->assertSame(self::NOMBRE_DEL_ARTICULO, $filas[0]['nombre']);

        $por_deposito = $this->llamar('consultar_stock_por_deposito', ['busqueda' => 'sillón']);

        $this->assertArrayNotHasKey('error', $por_deposito, json_encode($por_deposito, JSON_UNESCAPED_UNICODE));
        $this->assertSame(self::NOMBRE_DEL_ARTICULO, $por_deposito['articulo']);

        $historial = $this->llamar('consultar_historial_de_articulo', ['articulo' => 'sillón']);

        $this->assertArrayNotHasKey('error', $historial, json_encode($historial, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString(self::NOMBRE_DEL_ARTICULO, json_encode($historial, JSON_UNESCAPED_UNICODE));
    }

    /**
     * 🔴 CA8: «sillón» también encuentra el artículo en `consultar_movimientos_de_stock` (la herramienta nueva de esta misión).
     *
     * @test
     */
    public function test_sillon_se_encuentra_en_movimientos_de_stock()
    {
        $cuerpo = $this->llamar('consultar_movimientos_de_stock', ['articulo' => 'sillón']);

        $this->assertArrayNotHasKey('error', $cuerpo, json_encode($cuerpo, JSON_UNESCAPED_UNICODE));
        $this->assertSame(self::NOMBRE_DEL_ARTICULO, $cuerpo['articulo']);
        $this->assertSame((int) $this->sillon->id, (int) $cuerpo['articulo_id']);
    }

    // ---------------------------------------------------------------------
    // CA9
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA9: «silon reposera» (una L de menos) no existe; `consultar_quien_compro_un_articulo` devuelve el «no encontré» CON los
     * `parecidos` —entre ellos «SILLON REPOSERA VARIOS COLORES»— y la nota de ofrecerlos a la persona (nunca elige uno).
     *
     * @test
     */
    public function test_sin_resultado_trae_parecidos()
    {
        // Precondición: la frase se parece lo suficiente (la consulta de stock, que ya ofrece parecidos, lo confirma).
        $de_stock = $this->llamar('consultar_stock_de_articulos', ['busqueda' => 'silon reposera']);

        $this->assertArrayHasKey('parecidos', $de_stock, 'Precondición: «silon reposera» se parece a «SILLON REPOSERA…»: ' . json_encode($de_stock, JSON_UNESCAPED_UNICODE));

        $cuerpo = $this->llamar('consultar_quien_compro_un_articulo', ['busqueda' => 'silon reposera']);

        $this->assertArrayHasKey('error', $cuerpo, 'Sigue siendo un «no encontré»: ' . json_encode($cuerpo, JSON_UNESCAPED_UNICODE));
        $this->assertArrayHasKey('parecidos', $cuerpo, 'Con los parecidos para preguntar: ' . json_encode($cuerpo, JSON_UNESCAPED_UNICODE));

        $nombres = [];

        foreach ($cuerpo['parecidos'] as $parecido) {
            $nombres[] = $parecido['nombre'];
        }

        $this->assertContains(self::NOMBRE_DEL_ARTICULO, $nombres, json_encode($cuerpo['parecidos'], JSON_UNESCAPED_UNICODE));

        $this->assertArrayHasKey('nota', $cuerpo, 'Con la nota de ofrecerlos.');
        $this->assertStringContainsString('PARECEN', (string) $cuerpo['nota']);
        $this->assertArrayNotHasKey('articulo_id', $cuerpo, 'Nunca elige uno por la persona.');
    }
}
