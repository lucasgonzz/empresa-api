<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Http\Controllers\Helpers\asistente_ia\TopeDeTokensHelper;
use App\Jobs\ResponderMensajeChatIaJob;
use App\Models\AiConversation;
use App\Models\AiTokenUsage;
use App\Models\SerperUsageEvent;
use App\Models\User;
use App\Services\ImageSearch\ImageSearchProviderFactory;
use App\Services\ProductFacts\SerperLinkResolver;
use Carbon\Carbon;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Las búsquedas de Serper dentro del plan de IA por gasto (misión serper-cobro-por-negocio, 9/12/2026).
 *
 * Pedido de Lucas: «que cada consulta de Serper se le cobre también a los negocios». Diseño elegido: Serper
 * se cobra DENTRO del paquete de IA. El admin empuja, junto al plan, el precio por consulta
 * (`serper_usd_por_consulta`) y la clave de ComercioCity de respaldo (`serper_api_key_comerciocity`); este
 * proyecto las guarda en la tabla de instancia `admin_sync_settings` (NO en `users`: tienda-api comparte esa
 * tabla y su test de secretos no detectaría una columna con ese nombre), y el gasto del mes que corta el tope
 * suma `consultas cobradas × precio` a los tokens.
 *
 * Regla única de «consulta cobrada»: `SUM(CASE WHEN ok = 1 THEN COALESCE(credits, 1) ELSE 0 END)`: un error
 * del proveedor no se cobra, `/resolve` (credits 0) tampoco, y una búsqueda sin créditos informados vale 1.
 *
 * Protege (CA1 a CA6 del plan):
 *   - el receptor `PUT api/admin-sync/plan-ia`: guarda las dos claves nuevas sin devolverlas, no toca nada si no
 *     vienen, las borra si vienen en null, ignora una clave inválida sin volcar su valor al log, y corta con 422
 *     un precio fuera de rango sin tocar ni el plan ni las filas;
 *   - un deploy que subió los archivos y todavía no migró (sin la tabla): el plan se guarda igual;
 *   - Serper entra en el gasto del mes, en el porcentaje que ve el dueño (sin un solo dólar) y en el corte;
 *   - sin precio guardado (admin viejo) Serper no suma, y sin tope de gasto todo sigue como hoy.
 *
 * Fixture común (el del plan, §6): hoy = 15/12/2026 12:00. El dueño tiene en el mes 8 eventos ok con 1
 * crédito, 1 ok sin créditos informados, 1 ok con 2 créditos, 3 fallidos y 1 `/resolve`: 11 consultas cobradas.
 * Quedan afuera 2 del 20/11 y 2 de otro dueño.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union types,
 * promoción de constructor, readonly, enum ni #[...].
 */
class Plan_ia_con_busquedas_serper_Test extends AsistenteWhatsappTestCase
{
    /** Tabla de instancia donde el receptor guarda lo que empuja el admin. */
    const TABLA = 'admin_sync_settings';

    /** Claves (columna `key`) con las que se guardan los dos valores nuevos. */
    const CLAVE_PRECIO = 'serper_usd_por_consulta';
    const CLAVE_RESPALDO = 'serper_api_key_comerciocity';

    /** Una clave de Serper válida de ComercioCity (40 alfanuméricos). */
    const RESPALDO = 'cc9Respaldo0123456789abcdefABCDEF012345';

    /** Otra clave válida, para probar rotaciones. */
    const OTRO_RESPALDO = 'zz8OtraClave0123456789abcdefABCDEF01234';

    /**
     * Copia de las tarifas de config/ia_precios.php del admin que usa el test 27 (dólares por millón).
     * Sólo hace falta la de claude-opus-5: 120.000 tokens de salida a US$ 25 el millón son US$ 3,00.
     */
    const PRECIOS = [
        'claude-opus-5' => ['input' => 5.00, 'output' => 25.00, 'cache_write' => 6.25, 'cache_read' => 0.50],
    ];

    /** @var array Los mensajes del log (texto + contexto) capturados durante el test, para buscar claves en ellos. */
    protected $log_capturado = [];

    protected function setUp(): void
    {
        parent::setUp();

        /* Hoy = 15/12/2026 12:00 (Argentina): todo lo del mes y lo de noviembre se mide contra esta fecha. */
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00'));

        /* Si una corrida anterior se cortó con la tabla escondida, se devuelve antes de nada. */
        $this->restaurar_tabla_si_quedo_escondida();

        /* Todo lo que se loguea queda a mano: ningún test puede dejar una clave en el log. */
        $this->log_capturado = [];
        $this->app['events']->listen(MessageLogged::class, function ($evento) {
            $this->log_capturado[] = $evento->level . ' ' . $evento->message . ' ' . json_encode($evento->context);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /* -------------------------------------------------------------------------------------------------
     | CA1 a CA3: el receptor
     * ---------------------------------------------------------------------------------------------- */

    /**
     * CA1: el plan de siempre más las dos claves nuevas se guardan en `admin_sync_settings`, la respuesta no
     * trae la clave y el plan del dueño queda igual que si las claves nuevas no hubieran venido.
     *
     * @test
     */
    public function el_receptor_guarda_precio_y_clave_sin_devolverla()
    {
        $r = $this->putJson('api/admin-sync/plan-ia', array_merge($this->plan(), [
            self::CLAVE_PRECIO   => 0.5,
            self::CLAVE_RESPALDO => self::RESPALDO,
        ]), $this->headers());

        $r->assertStatus(200)->assertJson(['ok' => true]);

        $this->assertSame(self::RESPALDO, $this->valor_guardado(self::CLAVE_RESPALDO));
        $this->assertEqualsWithDelta(0.5, (float) $this->valor_guardado(self::CLAVE_PRECIO), 0.000001);
        $this->assertSame(2, DB::table(self::TABLA)->count(), 'Una fila por valor, ni una más.');

        $this->assertStringNotContainsString(self::RESPALDO, $r->getContent(), 'La respuesta nunca trae la clave.');

        /* El plan del dueño es el de siempre. */
        $dueno = $this->comercio->fresh();

        $this->assertSame('Agentes Light', (string) $dueno->plan_ia_nombre);
        $this->assertSame(10.0, (float) $dueno->plan_ia_tope_gasto_usd_mensual);
        $this->assertEquals(self::PRECIOS, json_decode($dueno->plan_ia_precios, true));
    }

    /**
     * CA2 (a): un admin viejo no manda las claves nuevas: lo que había guardado no cambia.
     *
     * @test
     */
    public function sin_las_claves_nuevas_no_se_toca_nada()
    {
        $this->guardar_valor(self::CLAVE_PRECIO, '0.25');
        $this->guardar_valor(self::CLAVE_RESPALDO, self::RESPALDO);

        $this->putJson('api/admin-sync/plan-ia', $this->plan(), $this->headers())
             ->assertStatus(200)
             ->assertJson(['ok' => true]);

        $this->assertEqualsWithDelta(0.25, (float) $this->valor_guardado(self::CLAVE_PRECIO), 0.000001);
        $this->assertSame(self::RESPALDO, $this->valor_guardado(self::CLAVE_RESPALDO));
    }

    /**
     * CA2 (b): las dos claves en null borran las filas (Serper deja de sumar y se pierde el respaldo).
     *
     * @test
     */
    public function null_las_borra()
    {
        $this->guardar_valor(self::CLAVE_PRECIO, '0.25');
        $this->guardar_valor(self::CLAVE_RESPALDO, self::RESPALDO);

        $this->putJson('api/admin-sync/plan-ia', array_merge($this->plan(), [
            self::CLAVE_PRECIO   => null,
            self::CLAVE_RESPALDO => null,
        ]), $this->headers())->assertStatus(200);

        $this->assertNull($this->valor_guardado(self::CLAVE_PRECIO));
        $this->assertNull($this->valor_guardado(self::CLAVE_RESPALDO));
        $this->assertSame(0, DB::table(self::TABLA)->count(), 'Borrar es borrar la fila, no dejarla vacía.');
    }

    /**
     * CA2 (c): una clave con un espacio en el medio o de 101 caracteres no es una clave: 200, no se guarda, la
     * anterior sigue y el valor no aparece en ningún renglón del log. Un 422 por la clave dejaría al cliente sin
     * su plan, por eso el receptor la ignora.
     *
     * @test
     */
    public function clave_invalida_se_ignora_sin_loguear_el_valor()
    {
        $this->guardar_valor(self::CLAVE_RESPALDO, self::RESPALDO);

        $con_espacio = 'clave con espacio en el medio 0123456789';
        $muy_larga = str_repeat('a', 101);

        foreach ([$con_espacio, $muy_larga] as $invalida) {

            $this->putJson('api/admin-sync/plan-ia', array_merge($this->plan(), [
                self::CLAVE_RESPALDO => $invalida,
            ]), $this->headers())->assertStatus(200)->assertJson(['ok' => true]);

            $this->assertSame(self::RESPALDO, $this->valor_guardado(self::CLAVE_RESPALDO), 'La anterior sigue.');
        }

        foreach ($this->log_capturado as $renglon) {
            $this->assertStringNotContainsString($con_espacio, $renglon);
            $this->assertStringNotContainsString($muy_larga, $renglon);
            $this->assertStringNotContainsString(self::RESPALDO, $renglon);
        }
    }

    /**
     * CA2 (d): un precio fuera de rango o que no es número es un 422 y NADA cambia: ni el plan ni las filas.
     *
     * @test
     * @dataProvider provider_precios_invalidos
     */
    public function precio_invalido_corta_con_422_sin_tocar_nada($invalido)
    {
        $this->putJson('api/admin-sync/plan-ia', array_merge($this->plan(), [
            self::CLAVE_PRECIO   => 0.5,
            self::CLAVE_RESPALDO => self::RESPALDO,
        ]), $this->headers())->assertStatus(200);

        $this->putJson('api/admin-sync/plan-ia', array_merge($this->plan(), [
            'nombre'             => 'No se guarda',
            self::CLAVE_PRECIO   => $invalido,
            self::CLAVE_RESPALDO => self::OTRO_RESPALDO,
        ]), $this->headers())->assertStatus(422);

        $this->assertSame('Agentes Light', (string) $this->comercio->fresh()->plan_ia_nombre);
        $this->assertEqualsWithDelta(0.5, (float) $this->valor_guardado(self::CLAVE_PRECIO), 0.000001);
        $this->assertSame(self::RESPALDO, $this->valor_guardado(self::CLAVE_RESPALDO), 'Ni la clave se rota con un 422.');
    }

    /**
     * @return array
     */
    public function provider_precios_invalidos()
    {
        return [
            'negativo'          => [-1],
            'mayor que un dólar' => [2],
            'no es número'      => ['abc'],
        ];
    }

    /**
     * CA3: un deploy sube los archivos antes de migrar. Sin la tabla, el PUT con las claves nuevas contesta 200,
     * el plan del dueño se guarda igual y la clave de Serper sigue saliendo del .env.
     *
     * @test
     */
    public function sin_la_tabla_el_plan_se_guarda_igual()
    {
        $this->sin_la_tabla(function () {

            /* sin_la_tabla() cerró la transacción del setUp: el dueño hay que crearlo de nuevo. */
            $dueno = User::create([
                'name'         => 'Comercio sin migrar',
                'company_name' => 'Ferretería sin migrar',
                'email'        => 'wsp-sin-tabla-' . uniqid() . '@test.local',
                'password'     => Hash::make('secret'),
            ]);

            config(['app.USER_ID' => $dueno->id]);
            config(['services.serper.api_key' => 'claveDelEnv0123456789abcdefABCDEF0123']);

            $this->putJson('api/admin-sync/plan-ia', array_merge($this->plan(), [
                self::CLAVE_PRECIO   => 0.5,
                self::CLAVE_RESPALDO => self::RESPALDO,
            ]), $this->headers())->assertStatus(200)->assertJson(['ok' => true]);

            $this->assertSame('Agentes Light', (string) $dueno->fresh()->plan_ia_nombre);
            $this->assertSame('claveDelEnv0123456789abcdefABCDEF0123', ImageSearchProviderFactory::clave_serper_para($dueno->fresh()));

            foreach ($this->log_capturado as $renglon) {
                $this->assertStringNotContainsString(self::RESPALDO, $renglon);
            }
        });
    }

    /* -------------------------------------------------------------------------------------------------
     | CA4 a CA6: Serper entra en el gasto del mes
     * ---------------------------------------------------------------------------------------------- */

    /**
     * CA4: tope US$ 10, tokens por US$ 3,00 y 11 consultas cobradas a US$ 0,50: el gasto del mes es 8,50 (3 + 5,5),
     * `estado()` lo informa, está cerca del tope y no lo superó.
     *
     * @test
     */
    public function serper_suma_al_gasto_del_mes()
    {
        $this->con_tope_de_gasto(10);
        $this->tokens_por_tres_dolares();
        $this->eventos_del_fixture();
        $this->guardar_valor(self::CLAVE_PRECIO, '0.5');

        $this->assertEqualsWithDelta(8.5, TopeDeTokensHelper::gasto_del_mes($this->comercio->fresh()), 0.000001);

        $estado = TopeDeTokensHelper::estado($this->comercio->fresh());

        $this->assertEqualsWithDelta(8.5, $estado['consumo_usd'], 0.000001);
        $this->assertTrue($estado['cerca_del_mes']);
        $this->assertFalse($estado['supero']);
        $this->assertFalse($estado['supero_gasto']);
    }

    /**
     * CA4: `GET api/mi-consumo-ia` dice 85 % y no trae un solo dólar ni nada de Serper: el dueño no ve plata.
     *
     * @test
     */
    public function mi_consumo_da_85_sin_dolares()
    {
        $this->dar_extension();
        $this->con_tope_de_gasto(10);
        $this->tokens_por_tres_dolares();
        $this->eventos_del_fixture();
        $this->guardar_valor(self::CLAVE_PRECIO, '0.5');

        $r = $this->actingAs($this->comercio, 'sanctum')->getJson('api/mi-consumo-ia');

        $r->assertStatus(200);
        $this->assertSame(85, $r->json('porcentaje_del_plan'));

        foreach (['consumo_usd', 'tope_usd', 'tope_gasto', 'precios_ia', 'serper_usd_por_consulta', 'serper_api_key', 'usd_por_consulta'] as $prohibido) {
            $this->assertStringNotContainsString($prohibido, $r->getContent());
        }

        $this->assertStringNotContainsString('8.5', $r->getContent());
    }

    /**
     * CA5: el mismo consumo con un tope de US$ 8 supera el tope por Serper y el chat del panel contesta el mensaje
     * de límite SIN despachar el job de la IA.
     *
     * @test
     */
    public function corta_por_serper_sin_despachar()
    {
        Queue::fake();
        $this->dar_extension();
        $this->con_tope_de_gasto(8);
        $this->tokens_por_tres_dolares();
        $this->eventos_del_fixture();
        $this->guardar_valor(self::CLAVE_PRECIO, '0.5');

        $estado = TopeDeTokensHelper::estado($this->comercio->fresh());

        $this->assertTrue($estado['supero_gasto']);

        $r = $this->mensaje_por_el_panel();

        $r->assertStatus(201);
        $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE, $r->json('assistant_message.contenido'));

        Queue::assertNotPushed(ResponderMensajeChatIaJob::class);
    }

    /**
     * CA5: sin precio guardado (un admin viejo nunca lo mandó) Serper no suma: el gasto es el de los tokens (3,00),
     * el porcentaje 30 y el mismo mensaje SÍ despacha el job.
     *
     * @test
     */
    public function sin_precio_no_suma_y_despacha()
    {
        Queue::fake();
        $this->dar_extension();
        $this->con_tope_de_gasto(8);
        $this->tokens_por_tres_dolares();
        $this->eventos_del_fixture();

        $this->assertEqualsWithDelta(3.0, TopeDeTokensHelper::gasto_del_mes($this->comercio->fresh()), 0.000001);

        $this->con_tope_de_gasto(10);

        $r = $this->actingAs($this->comercio, 'sanctum')->getJson('api/mi-consumo-ia');

        $this->assertSame(30, $r->json('porcentaje_del_plan'));

        $this->con_tope_de_gasto(8);

        $this->mensaje_por_el_panel()->assertStatus(201);

        Queue::assertPushed(ResponderMensajeChatIaJob::class);
    }

    /**
     * CA6: un dueño sin tope de gasto, con eventos de Serper y precio guardado, sigue como hoy: `consumo_usd` y
     * `porcentaje_del_plan` son null y no se hace ni la cuenta.
     *
     * @test
     */
    public function sin_tope_de_gasto_todo_igual()
    {
        $this->dar_extension();
        $this->eventos_del_fixture();
        $this->guardar_valor(self::CLAVE_PRECIO, '0.5');

        $estado = TopeDeTokensHelper::estado($this->comercio->fresh());

        $this->assertNull($estado['consumo_usd']);
        $this->assertNull($estado['tope_usd']);
        $this->assertFalse($estado['supero']);

        $r = $this->actingAs($this->comercio, 'sanctum')->getJson('api/mi-consumo-ia');

        $r->assertStatus(200);
        $this->assertNull($r->json('porcentaje_del_plan'));
    }

    /* -------------------------------------------------------------------------------------------------
     | Ayudantes
     * ---------------------------------------------------------------------------------------------- */

    /**
     * El cuerpo del PUT del admin: las seis claves de siempre, con tope de gasto de US$ 10.
     *
     * @return array
     */
    protected function plan()
    {
        return [
            'nombre'                     => 'Agentes Light',
            'tope_tokens_mensual'        => 50000000,
            'tope_interacciones_diarias' => 100,
            'tope_busquedas_web_diarias' => 30,
            'tope_gasto_usd_mensual'     => 10,
            'precios_ia'                 => self::PRECIOS,
        ];
    }

    /**
     * Le pone al dueño un tope de gasto y la tabla de precios, como si los hubiera mandado el admin.
     *
     * @param  float  $tope
     * @return void
     */
    protected function con_tope_de_gasto($tope)
    {
        $this->comercio->plan_ia_tope_gasto_usd_mensual = $tope;
        $this->comercio->plan_ia_precios = json_encode(self::PRECIOS);
        $this->comercio->save();
    }

    /**
     * Tokens del mes por US$ 3,00: 120.000 de salida de claude-opus-5 a US$ 25 el millón.
     *
     * @return void
     */
    protected function tokens_por_tres_dolares()
    {
        AiTokenUsage::create([
            'user_id'                     => $this->comercio->id,
            'auth_user_id'                => $this->comercio->id,
            'proceso'                     => 'chat_mensaje',
            'proveedor'                   => 'anthropic',
            'modelo'                      => 'claude-opus-5',
            'input_tokens'                => 0,
            'output_tokens'               => 120000,
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens'     => 0,
            'created_at'                  => Carbon::now(),
            'updated_at'                  => Carbon::now(),
        ]);
    }

    /**
     * Los eventos de Serper del fixture común: 11 consultas cobradas del dueño en diciembre y cuatro que no
     * cuentan (dos de noviembre y dos de otro dueño).
     *
     * @return void
     */
    protected function eventos_del_fixture()
    {
        $otro = $this->otro_dueno();
        $en_el_mes = Carbon::parse('2026-12-10 10:00:00');

        /* 8 consultas pagas de 1 crédito, procesos mezclados. */
        for ($i = 0; $i < 8; $i++) {
            $this->evento($this->comercio->id, $i % 2 === 0 ? 'descripcion_articulo' : 'imagenes', true, 1, $en_el_mes);
        }

        /* Una paga que Serper no informó (cuenta 1: nunca es gratis) y una de 2 créditos. */
        $this->evento($this->comercio->id, 'descripcion_articulo', true, null, $en_el_mes);
        $this->evento($this->comercio->id, 'imagenes', true, 2, $en_el_mes);

        /* Tres que fallaron: no se cobran. */
        for ($i = 0; $i < 3; $i++) {
            $this->evento($this->comercio->id, 'imagenes', false, null, $en_el_mes);
        }

        /* Un /resolve: credits 0, gratis por contrato. */
        $this->evento($this->comercio->id, SerperLinkResolver::PROCESO, true, 0, $en_el_mes);

        /* Fuera del cálculo: dos del mes pasado y dos de otro dueño. */
        $this->evento($this->comercio->id, 'imagenes', true, 1, Carbon::parse('2026-11-20 10:00:00'));
        $this->evento($this->comercio->id, 'imagenes', true, 1, Carbon::parse('2026-11-20 11:00:00'));
        $this->evento($otro->id, 'imagenes', true, 1, $en_el_mes);
        $this->evento($otro->id, 'imagenes', true, 1, $en_el_mes);
    }

    /**
     * Un evento de consumo de Serper.
     *
     * @param  int  $user_id
     * @param  string  $proceso
     * @param  bool  $ok
     * @param  float|int|null  $creditos
     * @param  \Carbon\Carbon  $cuando
     * @return void
     */
    protected function evento($user_id, $proceso, $ok, $creditos, $cuando)
    {
        SerperUsageEvent::create([
            'event_uuid'  => (string) Str::uuid(),
            'user_id'     => $user_id,
            'process'     => $proceso,
            'endpoint'    => 'search',
            'query'       => 'consulta de prueba',
            'ok'          => $ok,
            'http_status' => $ok ? 200 : 500,
            'credits'     => $creditos,
            'occurred_at' => $cuando,
        ]);
    }

    /**
     * Manda un mensaje por el chat del panel, el camino que corta el tope.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function mensaje_por_el_panel()
    {
        $conversacion = AiConversation::create([
            'user_id'      => $this->comercio->id,
            'auth_user_id' => $this->comercio->id,
        ]);

        return $this->actingAs($this->comercio, 'sanctum')
                    ->postJson('api/ai-conversations/' . $conversacion->id . '/messages', [
                        'contenido' => '¿Cómo venís hoy?',
                        'acciones'  => true,
                    ]);
    }

    /**
     * El valor guardado en `admin_sync_settings` para una clave, leído directo de la base (sin pasar por el
     * código que se prueba), o null si no hay fila.
     *
     * @param  string  $clave
     * @return string|null
     */
    protected function valor_guardado($clave)
    {
        $valor = DB::table(self::TABLA)->where('key', $clave)->value('value');

        return is_null($valor) ? null : (string) $valor;
    }

    /**
     * Deja una fila en `admin_sync_settings`, escrita directo en la base: el estado previo de un test.
     *
     * @param  string  $clave
     * @param  string  $valor
     * @return void
     */
    protected function guardar_valor($clave, $valor)
    {
        DB::table(self::TABLA)->insert([
            'key'        => $clave,
            'value'      => $valor,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }

    /**
     * Nombre al que se corre la tabla para que el código no la encuentre.
     *
     * @return string
     */
    protected function nombre_de_tabla_escondida()
    {
        return self::TABLA . '_escondida_por_el_test';
    }

    /**
     * Conexión PDO aparte contra la MISMA base para el DDL: un RENAME TABLE por la conexión del test haría COMMIT
     * implícito y dejaría pegado lo que escribió. Misma técnica que Tests\Concerns\EscondeColumnas, que sólo
     * sabe esconder columnas.
     *
     * @param  string  $desde  Nombre actual de la tabla.
     * @param  string  $hacia  Nombre nuevo.
     * @return void
     */
    protected function renombrar_tabla($desde, $hacia)
    {
        $config = config('database.connections.' . config('database.default'));

        $pdo = new \PDO(
            'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $config['database'],
            $config['username'],
            $config['password'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );

        $pdo->exec('SET SESSION lock_wait_timeout = 10');
        $pdo->exec('RENAME TABLE `' . $desde . '` TO `' . $hacia . '`');
    }

    /**
     * Red de seguridad del setUp: si una corrida anterior se cortó con la tabla escondida, la devuelve.
     *
     * @return void
     */
    protected function restaurar_tabla_si_quedo_escondida()
    {
        if (Schema::hasTable($this->nombre_de_tabla_escondida())) {
            $this->renombrar_tabla($this->nombre_de_tabla_escondida(), self::TABLA);
        }
    }

    /**
     * Corre `$cuerpo` con la tabla `admin_sync_settings` ESCONDIDA (renombrada) y la devuelve pase lo que pase.
     * Cierra la transacción del setUp antes del rename (el snapshot de information_schema seguiría viendo la
     * tabla) y abre una nueva después, para que el rollback del tearDown tenga qué revertir.
     *
     * @param  \Closure  $cuerpo
     * @return void
     */
    protected function sin_la_tabla(\Closure $cuerpo)
    {
        $this->assertTrue(Schema::hasTable(self::TABLA), 'Falta la tabla ' . self::TABLA . ': no hay migración de la misión.');

        DB::rollBack();

        $this->renombrar_tabla(self::TABLA, $this->nombre_de_tabla_escondida());

        DB::beginTransaction();

        try {

            $this->assertFalse(Schema::hasTable(self::TABLA), 'El escenario no se armó: la base sigue viendo la tabla.');

            $cuerpo();

        } finally {

            DB::rollBack();

            $this->renombrar_tabla($this->nombre_de_tabla_escondida(), self::TABLA);

            DB::beginTransaction();
        }
    }
}
