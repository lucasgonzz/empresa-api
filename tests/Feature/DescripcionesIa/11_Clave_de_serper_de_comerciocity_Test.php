<?php

namespace Tests\Feature\DescripcionesIa;

use App\Http\Controllers\Helpers\ResetDatosNegocio\CatalogoDeTablasDelResetHelper;
use App\Models\SerperUsageEvent;
use App\Services\ImageAssignment\ImageServiceCallLogger;
use App\Services\ImageSearch\ImageSearchProviderFactory;
use Carbon\Carbon;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * La clave de Serper de ComercioCity como respaldo de todos los negocios (misión serper-cobro-por-negocio,
 * 9/12/2026).
 *
 * 🔴 EL CASO REAL: Ferre Total reclamó dos veces que el botón «Generar descripción con IA» no le andaba: no
 * tenía clave de Serper (ni `users.serper_api_key` ni `SERPER_API_KEY`), y la clave sólo se cargaba en las altas
 * nuevas. Ahora el admin empuja una clave de ComercioCity junto con el plan y este proyecto la guarda en la
 * tabla de instancia `admin_sync_settings` (no en `users`: tienda-api comparte esa tabla y no la ocultaría).
 *
 * Orden de resolución (ImageSearchProviderFactory::clave_serper_para()): la del dueño, la del .env y, sólo si
 * no hay ninguna de las dos, la de ComercioCity. Un empleado resuelve por su dueño.
 *
 * Protege (CA7 a CA9 del plan):
 *   - el botón de descripción pega a Serper con la clave de respaldo y graba el consumo del dueño; sin ninguna
 *     clave va a Google como hoy;
 *   - el orden de las claves y el nombre del proveedor de imágenes;
 *   - 🔴 la clave no se filtra: se tacha de los textos que se registran, no sale en `GET api/user` del dueño ni
 *     del empleado, y un 401 de Serper no la deja ni en la respuesta ni en el log;
 *   - la tabla nueva está clasificada como de sistema en el reset de datos del negocio.
 *
 * Nada sale a la red: Google, Serper y Anthropic se simulan con `Http::fake`.
 *
 * IMPORTANTE (PHP 7.4): sin construcciones de PHP 8.
 */
class Clave_de_serper_de_comerciocity_Test extends DescripcionesIaTestCase
{
    /** Tabla de instancia donde se guarda la clave de respaldo. */
    const TABLA = 'admin_sync_settings';

    /** La clave de respaldo de ComercioCity (40 alfanuméricos). */
    const RESPALDO = 'cc9Respaldo0123456789abcdefABCDEF012345';

    /** La clave propia del dueño. */
    const DEL_DUENO = 'serperDelDueno0123456789abcdefABCD';

    /** La clave del .env del servidor. */
    const DEL_ENV = 'serperDelEnv00123456789abcdefABCDEF';

    /** @var array Los mensajes del log (nivel, texto y contexto) capturados durante el test. */
    protected $log_capturado = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'     => 'clave-anthropic-de-prueba-u254',
            'services.google_search.api_key' => 'clave-google-de-prueba',
            'services.serper.api_key'        => '',
        ]);

        $this->log_capturado = [];
        $this->app['events']->listen(MessageLogged::class, function ($evento) {
            $this->log_capturado[] = $evento->level . ' ' . $evento->message . ' ' . json_encode($evento->context);
        });
    }

    /* -------------------------------------------------------------------------------------------------
     | CA7: el botón de descripción
     * ---------------------------------------------------------------------------------------------- */

    /**
     * CA7: dueño sin clave propia, `.env` vacío y respaldo guardado: el preview de descripción pega a
     * google.serper.dev/search con `X-API-KEY` igual al respaldo, encuentra, y graba el consumo del dueño con
     * proceso `descripcion_articulo`. Google no se toca.
     *
     * @test
     */
    public function el_boton_usa_la_clave_de_comerciocity()
    {
        $this->guardar_respaldo(self::RESPALDO);
        $this->fake_de_la_red();

        $articulo = $this->crear_articulo('Taladro percutor 550 W');
        $antes = SerperUsageEvent::where('user_id', $this->owner->id)->where('process', 'descripcion_articulo')->count();

        $respuesta = $this->postJson('api/article-description-ai/preview/' . $articulo->id);

        $respuesta->assertStatus(200);
        $this->assertTrue($respuesta->json('found'), 'Con la clave de ComercioCity encuentra: ' . $respuesta->getContent());
        $this->assertSame(0, $this->pedidos_a('googleapis.com'), 'Con clave (aunque sea la de respaldo) no se llama a Google.');
        $this->assertGreaterThanOrEqual(1, $this->pedidos_a('google.serper.dev/search'));
        $this->assertSame([self::RESPALDO], $this->claves_enviadas_a_serper());

        $despues = SerperUsageEvent::where('user_id', $this->owner->id)->where('process', 'descripcion_articulo')->count();

        $this->assertGreaterThan($antes, $despues, 'El consumo queda en serper_usage_events a nombre del dueño.');
    }

    /**
     * CA7: sin ninguna clave (ni la suya, ni la del .env, ni la de respaldo) el preview va a Google como hoy y no
     * sale ni un pedido a serper.dev.
     *
     * @test
     */
    public function sin_ninguna_clave_va_a_google()
    {
        $this->fake_de_la_red();

        $articulo = $this->crear_articulo('Taladro percutor 550 W');

        $this->postJson('api/article-description-ai/preview/' . $articulo->id)->assertStatus(200);

        $this->assertSame(0, $this->pedidos_a('serper.dev'), 'Sin clave no se pega a Serper.');
        $this->assertGreaterThanOrEqual(1, $this->pedidos_a('googleapis.com'), 'Sin ninguna clave se intentó con Google.');
    }

    /* -------------------------------------------------------------------------------------------------
     | CA8: el orden de las claves
     * ---------------------------------------------------------------------------------------------- */

    /**
     * CA8 (a, b, c): dueño, luego .env, luego respaldo. El respaldo sólo rige cuando no hay ninguna de las otras
     * dos; y el proveedor de imágenes es Serper si hay cualquiera de las tres.
     *
     * @test
     * @dataProvider provider_orden_de_claves
     */
    public function orden_dueno_env_respaldo($del_dueno, $del_env, $respaldo, $esperada, $proveedor)
    {
        $this->owner->serper_api_key = $del_dueno;
        $this->owner->save();
        config(['services.serper.api_key' => $del_env]);

        if (!is_null($respaldo)) {
            $this->guardar_respaldo($respaldo);
        }

        $this->assertSame($esperada, ImageSearchProviderFactory::clave_serper_para($this->owner->fresh()));
        $this->assertSame($proveedor, ImageSearchProviderFactory::nombre_para($this->owner->fresh()));
    }

    /**
     * @return array [dueño, .env, respaldo, la que tiene que salir, proveedor]
     */
    public function provider_orden_de_claves()
    {
        return [
            '(a) la del dueño le gana a todas' => [self::DEL_DUENO, self::DEL_ENV, self::RESPALDO, self::DEL_DUENO, 'serper'],
            '(b) el .env le gana al respaldo'  => [null, self::DEL_ENV, self::RESPALDO, self::DEL_ENV, 'serper'],
            '(c) sólo el respaldo'             => [null, '', self::RESPALDO, self::RESPALDO, 'serper'],
            'ninguna: Google'                  => [null, '', null, '', 'google'],
        ];
    }

    /**
     * CA8 (d): un empleado resuelve por su dueño: con sólo el respaldo, el respaldo; si el dueño tiene clave
     * propia, la del dueño.
     *
     * @test
     */
    public function empleado_usa_la_del_dueno_o_el_respaldo()
    {
        $empleado = $this->crear_empleado_de($this->owner);

        $this->guardar_respaldo(self::RESPALDO);

        $this->assertSame(self::RESPALDO, ImageSearchProviderFactory::clave_serper_para($empleado->fresh()));

        $this->owner->serper_api_key = self::DEL_DUENO;
        $this->owner->save();

        $this->assertSame(self::DEL_DUENO, ImageSearchProviderFactory::clave_serper_para($empleado->fresh()));
    }

    /* -------------------------------------------------------------------------------------------------
     | CA9: la clave no se filtra
     * ---------------------------------------------------------------------------------------------- */

    /**
     * CA9 (a): `claves_del_dueno()` incluye el respaldo y `sin_claves()` lo tacha de un mensaje de error.
     *
     * @test
     */
    public function el_respaldo_se_tacha()
    {
        $this->guardar_respaldo(self::RESPALDO);

        $claves = ImageServiceCallLogger::claves_del_dueno($this->owner->id);

        $this->assertContains(self::RESPALDO, $claves);

        $limpio = ImageServiceCallLogger::sin_claves('error de Serper con la clave ' . self::RESPALDO . ' rechazada', $claves);

        $this->assertStringNotContainsString(self::RESPALDO, $limpio);
    }

    /**
     * CA9 (b): `GET api/user` del dueño y del empleado (que trae al dueño adentro) no contienen la clave.
     *
     * @test
     */
    public function get_user_no_trae_la_clave()
    {
        $this->guardar_respaldo(self::RESPALDO);

        $empleado = $this->crear_empleado_de($this->owner);

        $this->actuar_como($this->owner);
        $del_dueno = $this->getJson('api/user');
        $del_dueno->assertStatus(200);
        $this->assertStringNotContainsString(self::RESPALDO, $del_dueno->getContent());

        // Sesión nueva: sin esto el segundo GET reutiliza al dueño que el primero dejó guardado.
        $this->flushSession();
        $this->actuar_como($empleado);
        $del_empleado = $this->getJson('api/user');
        $del_empleado->assertStatus(200);
        $this->assertSame((int) $this->owner->id, (int) $del_empleado->json('user.owner.id'), 'Trae al dueño adentro: es lo que se prueba.');
        $this->assertStringNotContainsString(self::RESPALDO, $del_empleado->getContent());
    }

    /**
     * CA9 (c): con Serper contestando 401 en el preview, ni la respuesta ni el log contienen la clave de respaldo.
     *
     * @test
     */
    public function un_401_no_filtra_la_clave()
    {
        $this->guardar_respaldo(self::RESPALDO);

        Http::fake([
            'google.serper.dev/*' => Http::response(['message' => 'Unauthorized. Invalid API key ' . self::RESPALDO], 401),
            'api.anthropic.com/*' => Http::response(['content' => []], 200),
            '*'                   => Http::response(['error' => 'host sin stub'], 500),
        ]);

        $articulo = $this->crear_articulo('Taladro percutor 550 W');

        $respuesta = $this->postJson('api/article-description-ai/preview/' . $articulo->id);

        $this->assertGreaterThanOrEqual(1, $this->pedidos_a('google.serper.dev'), 'El caso no se armó: nunca se llamó a Serper.');
        $this->assertStringNotContainsString(self::RESPALDO, $respuesta->getContent());

        foreach ($this->log_capturado as $renglon) {
            $this->assertStringNotContainsString(self::RESPALDO, $renglon);
        }
    }

    /**
     * CA9 (d): la tabla nueva está clasificada como de SISTEMA (se conserva en un reset de datos del negocio) y
     * en exactamente una lista; sin esto el reset se niega con `tablas_sin_clasificar`.
     *
     * @test
     */
    public function la_tabla_es_de_sistema_en_el_reset()
    {
        $this->assertContains(self::TABLA, CatalogoDeTablasDelResetHelper::TABLAS_DE_SISTEMA);
        $this->assertNotContains(self::TABLA, CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR);
        $this->assertNotContains(self::TABLA, CatalogoDeTablasDelResetHelper::TABLAS_DE_CONFIGURACION);
        $this->assertNotContains(self::TABLA, CatalogoDeTablasDelResetHelper::tablas_sin_clasificar());
    }

    /* -------------------------------------------------------------------------------------------------
     | Ayudantes
     * ---------------------------------------------------------------------------------------------- */

    /**
     * Deja la clave de respaldo en `admin_sync_settings`, escrita directo en la base (sin pasar por el código
     * que se prueba), como la dejaría el receptor del plan.
     *
     * @param  string  $clave
     * @return void
     */
    protected function guardar_respaldo($clave)
    {
        DB::table(self::TABLA)->insert([
            'key'        => 'serper_api_key_comerciocity',
            'value'      => $clave,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }

    /**
     * La red simulada: Google responde 403 (para que se note si se lo llama), Serper devuelve resultados y
     * Anthropic una descripción válida.
     *
     * @return void
     */
    protected function fake_de_la_red()
    {
        Http::fake([
            'www.googleapis.com/*' => Http::response(['error' => ['code' => 403, 'message' => 'API key sin permiso']], 403),
            'google.serper.dev/*'  => Http::response(['organic' => [
                ['title' => 'Taladro percutor 550 W', 'snippet' => 'Taladro percutor de 550 W, mandril de 13 mm.', 'link' => 'https://www.ejemplo.com.ar/taladro'],
                ['title' => 'Taladro 550 W — ficha técnica', 'snippet' => 'Potencia 550 W, velocidad variable.', 'link' => 'https://www.otro.com.ar/taladro-550'],
            ]], 200),
            'api.anthropic.com/*'  => Http::response([
                'model'   => 'claude-de-prueba',
                'content' => [[
                    'type' => 'text',
                    'text' => json_encode([
                        'found'      => true,
                        'confidence' => 'medium',
                        'sections'   => [['title' => 'Descripción', 'content' => 'Taladro percutor de 550 W con mandril de 13 mm.']],
                        'sources'    => [['url' => 'https://www.ejemplo.com.ar/taladro', 'title' => 'Ficha de ejemplo']],
                    ]),
                ]],
                'usage'   => ['input_tokens' => 100, 'output_tokens' => 50],
            ], 200),
            '*'                    => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    /**
     * Cuántos pedidos grabados tienen la URL con el texto dado.
     *
     * @param  string  $texto
     * @return int
     */
    protected function pedidos_a($texto)
    {
        $cantidad = 0;

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), $texto) !== false) {
                $cantidad++;
            }
        }

        return $cantidad;
    }

    /**
     * Las claves distintas que salieron en el header X-API-KEY hacia serper.dev.
     *
     * @return array
     */
    protected function claves_enviadas_a_serper()
    {
        $claves = [];

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'google.serper.dev') !== false) {
                $claves[] = $par[0]->header('X-API-KEY')[0];
            }
        }

        return array_values(array_unique($claves));
    }
}
