<?php

namespace Tests\Feature\RecapAnual;

use App\Http\Controllers\Helpers\AnnualRecapHelper;
use App\Models\AnnualRecap;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión recap-anual-link, parte empresa-api (criterios CA10 a CA13 del PLAN).
 *
 * El admin empuja a cada sistema el link del recap anual del dueño por
 * `PUT api/admin-sync/recap-anual` (contrato C2) y el sistema lo adjunta al usuario del login y de
 * `GET /api/user` como `recap_anual` (contrato C3), sin llamar nunca al admin.
 *
 * Usa `DatabaseTransactions` sobre la base de testing de la misión. El único test que simula la
 * falta de la tabla NO la borra (el DDL confirma la transacción sola): apunta el modelo a una tabla
 * inexistente con un alcance global y lo restaura en `tearDown()`.
 *
 * PHP 7.4: nada de sintaxis de PHP 8 (match, nullsafe, str_contains ni argumentos nombrados).
 */
class RecapAnualTest extends TestCase
{
    use DatabaseTransactions;

    /** La clave de admin «de la instancia» para estos tests. */
    const CLAVE = 'clave-de-admin-sync-del-recap-7c1e5a9d2b4f';

    /** Contraseña conocida para ejercitar /login. */
    const PASSWORD = 'clave-de-testing-del-recap';

    /** Año del recap de los casos comunes. */
    const ANIO = 2026;

    /** Ruta del push del admin. */
    const RUTA = '/api/admin-sync/recap-anual';

    /** @var User Dueño de esta instancia (el de USER_ID). */
    protected $dueno;

    /** @var User Otro dueño de la MISMA base (otro comercio, otra API). */
    protected $otro_dueno;

    /**
     * Deja la instancia en un estado conocido: clave cargada, dos dueños en la misma base y USER_ID
     * apuntando al primero.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.admin_api.require_api_key' => null,
            'services.admin_api.api_key'         => self::CLAVE,
            'app.FOR_USER'                       => 'empresa',
        ]);

        $this->dueno      = $this->crear_usuario('dueno-a');
        $this->otro_dueno = $this->crear_usuario('dueno-b');

        config(['app.USER_ID' => $this->dueno->id]);

        $this->withHeader('Referer', rtrim((string) config('app.url'), '/') . '/');
    }

    /**
     * Restaura lo que el test de «sin tabla» pudo dejar en el modelo (alcance global).
     *
     * @return void
     */
    protected function tearDown(): void
    {
        if (class_exists(AnnualRecap::class)) {
            AnnualRecap::clearBootedModels();
        }

        parent::tearDown();
    }

    /**
     * Crea un usuario de prueba con contraseña conocida.
     *
     * @param  string   $prefijo    Para el mail y el documento.
     * @param  int|null $owner_id   null = dueño; un id = empleado de ese dueño.
     * @return User
     */
    protected function crear_usuario($prefijo, $owner_id = null)
    {
        return User::create([
            'name'       => 'Usuario ' . $prefijo,
            'email'      => uniqid($prefijo . '-') . '@test.local',
            'password'   => bcrypt(self::PASSWORD),
            'doc_number' => (string) random_int(10000000000, 99999999999),
            'owner_id'   => $owner_id,
        ]);
    }

    /**
     * Cuerpo válido del contrato C2.
     *
     * @param  array $cambios Claves a pisar.
     * @return array
     */
    protected function cuerpo(array $cambios = [])
    {
        return array_merge([
            'owner_user_id' => $this->dueno->id,
            'year'          => self::ANIO,
            'url'           => 'https://api-admin.comerciocity.com/recap/AbCdEfGhIjKlMnOpQrStUvWx',
            'viewed_at'     => null,
            'state_version' => 1,
        ], $cambios);
    }

    /**
     * Hace el PUT del admin con la clave de la instancia.
     *
     * @param  array $cuerpo
     * @return \Illuminate\Testing\TestResponse
     */
    protected function empujar(array $cuerpo)
    {
        return $this->putJson(self::RUTA, $cuerpo, ['X-Admin-Api-Key' => self::CLAVE]);
    }

    /**
     * Inserta un recap directo en la tabla (sin pasar por el push).
     *
     * @param  int         $owner_id
     * @param  int         $year
     * @param  string|null $url
     * @param  string|null $viewed_at
     * @return void
     */
    protected function sembrar($owner_id, $year, $url, $viewed_at = null)
    {
        DB::table('annual_recaps')->insert([
            'owner_id'      => $owner_id,
            'year'          => $year,
            'url'           => $url,
            'viewed_at'     => $viewed_at,
            'state_version' => 1,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
    }

    /**
     * Lo que el SPA recibe como `user.recap_anual` en `GET /api/user` para ese usuario. Falla si la
     * clave no viene (tiene que venir siempre, con null cuando no corresponde).
     *
     * @param  User $usuario
     * @return array|null
     */
    protected function recap_de($usuario)
    {
        // Candado de sesión única: cada consulta de este test simula una sesión nueva del mismo usuario, así que
        // se libera el candado que dejó la anterior (si no, GET /api/user contesta 403 por «otro dispositivo»).
        DB::table('users')->where('id', $usuario->id)->update(['session_id' => null, 'last_activity' => null]);
        $this->app['auth']->forgetGuards();
        // La sesión de test es una sola: se olvida el usuario que la consulta anterior dejó guardado en ella
        // (`auth_user`/`owner`), si no GET /api/user devolvería siempre al primero.
        $this->app['session']->forget(['auth_user', 'owner']);

        $respuesta = $this->actingAs($usuario->fresh(), 'web')->getJson('/api/user')->assertOk();
        $datos     = $respuesta->json('user');

        $this->assertArrayHasKey('recap_anual', $datos, 'GET /api/user tiene que traer la clave recap_anual (null si no corresponde).');

        return $datos['recap_anual'];
    }

    // ───────────────────────────── CA10: el push ─────────────────────────────

    /**
     * El push guarda el recap y contesta applied:true; la misma versión se vuelve a aplicar.
     *
     * @return void
     */
    public function test_guarda_el_push()
    {
        $this->empujar($this->cuerpo())
            ->assertOk()
            ->assertExactJson(['ok' => true, 'applied' => true]);

        $this->assertDatabaseHas('annual_recaps', [
            'owner_id'      => $this->dueno->id,
            'year'          => self::ANIO,
            'url'           => 'https://api-admin.comerciocity.com/recap/AbCdEfGhIjKlMnOpQrStUvWx',
            'viewed_at'     => null,
            'state_version' => 1,
        ]);

        // La misma versión se vuelve a aplicar (idempotente) y pisa el contenido.
        $this->empujar($this->cuerpo(['url' => 'https://api-admin.comerciocity.com/recap/OtroCodigoOtroCodigoOtr']))
            ->assertOk()
            ->assertExactJson(['ok' => true, 'applied' => true]);

        $this->assertSame(1, DB::table('annual_recaps')->where('owner_id', $this->dueno->id)->count());
        $this->assertDatabaseHas('annual_recaps', [
            'owner_id' => $this->dueno->id,
            'url'      => 'https://api-admin.comerciocity.com/recap/OtroCodigoOtroCodigoOtr',
        ]);
    }

    /**
     * `viewed_at` llega con zona horaria y se guarda en la zona de la aplicación; `url` null (baja)
     * y `viewed_at` null son valores válidos, no claves ausentes.
     *
     * @return void
     */
    public function test_viewed_at_se_convierte_a_la_zona_de_la_app()
    {
        foreach (['2026-12-28T10:15:00-03:00', '2026-12-28T13:15:00+00:00', '2026-12-28T15:15:00+02:00'] as $iso) {
            DB::table('annual_recaps')->where('owner_id', $this->dueno->id)->delete();

            $this->empujar($this->cuerpo(['viewed_at' => $iso]))->assertOk();

            $esperado = Carbon::parse($iso)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
            $guardado = DB::table('annual_recaps')->where('owner_id', $this->dueno->id)->value('viewed_at');

            $this->assertSame($esperado, (string) $guardado, 'viewed_at ' . $iso . ' mal convertido.');
        }

        // Baja: url null y sin visto.
        $this->empujar($this->cuerpo(['url' => null, 'viewed_at' => null, 'state_version' => 5]))
            ->assertOk()
            ->assertJsonPath('applied', true);
        $this->assertDatabaseHas('annual_recaps', [
            'owner_id' => $this->dueno->id, 'url' => null, 'viewed_at' => null, 'state_version' => 5,
        ]);
    }

    /**
     * Las cinco claves tienen que estar presentes (null vale, ausente no); url http(s) de hasta 255.
     *
     * @return void
     */
    public function test_exige_las_cinco_claves_y_valida_la_url()
    {
        foreach (['owner_user_id', 'year', 'url', 'viewed_at', 'state_version'] as $clave) {
            $cuerpo = $this->cuerpo();
            unset($cuerpo[$clave]);

            $this->empujar($cuerpo)
                ->assertStatus(422)
                ->assertJsonPath('error', 'validacion');
        }

        $this->empujar($this->cuerpo(['url' => 'javascript:alert(1)']))->assertStatus(422)->assertJsonPath('error', 'validacion');
        $this->empujar($this->cuerpo(['url' => 'ftp://host/recap/x']))->assertStatus(422)->assertJsonPath('error', 'validacion');
        $this->empujar($this->cuerpo(['url' => 'https://h.test/' . str_repeat('a', 260)]))->assertStatus(422)->assertJsonPath('error', 'validacion');
        $this->empujar($this->cuerpo(['state_version' => 'abc']))->assertStatus(422)->assertJsonPath('error', 'validacion');

        $this->assertSame(0, DB::table('annual_recaps')->count());
    }

    /**
     * Sin clave o con clave mala: 401, también si la instancia no tiene clave cargada.
     *
     * @return void
     */
    public function test_exige_clave_siempre()
    {
        $this->putJson(self::RUTA, $this->cuerpo())->assertStatus(401);
        $this->putJson(self::RUTA, $this->cuerpo(), ['X-Admin-Api-Key' => 'una-clave-que-no-es'])->assertStatus(401);

        // La instancia sin clave cargada tampoco deja pasar (`admin.api.key:siempre`).
        config(['services.admin_api.api_key' => null]);
        $this->putJson(self::RUTA, $this->cuerpo())->assertStatus(401);
        $this->putJson(self::RUTA, $this->cuerpo(), ['X-Admin-Api-Key' => self::CLAVE])->assertStatus(401);

        $this->assertSame(0, DB::table('annual_recaps')->count());
    }

    /**
     * Una `state_version` menor que la guardada no pisa nada; la mayor sí.
     *
     * @return void
     */
    public function test_version_vieja_no_pisa()
    {
        $this->empujar($this->cuerpo(['state_version' => 3]))->assertOk()->assertJsonPath('applied', true);

        $this->empujar($this->cuerpo([
            'url' => 'https://api-admin.comerciocity.com/recap/ZzZzZzZzZzZzZzZzZzZzZzZz', 'viewed_at' => '2026-12-28T10:15:00-03:00', 'state_version' => 2,
        ]))->assertOk()->assertExactJson(['ok' => true, 'applied' => false]);

        $this->assertDatabaseHas('annual_recaps', [
            'owner_id' => $this->dueno->id, 'url' => 'https://api-admin.comerciocity.com/recap/AbCdEfGhIjKlMnOpQrStUvWx',
            'viewed_at' => null, 'state_version' => 3,
        ]);

        $this->empujar($this->cuerpo(['viewed_at' => '2026-12-28T10:15:00-03:00', 'state_version' => 4]))
            ->assertOk()->assertJsonPath('applied', true);
        $this->assertSame(4, (int) DB::table('annual_recaps')->where('owner_id', $this->dueno->id)->value('state_version'));
    }

    // ─────────────────────── CA11: base compartida ───────────────────────

    /**
     * Con dos dueños en la misma base, un push para el otro da 409 y no escribe; nunca se cae a
     * otro dueño. Sin USER_ID y con dos dueños, 409 `dueno_no_resoluble`.
     *
     * @return void
     */
    public function test_base_compartida_no_mezcla()
    {
        $this->empujar($this->cuerpo(['owner_user_id' => $this->otro_dueno->id]))
            ->assertStatus(409)
            ->assertJsonPath('error', 'dueno_no_coincide');
        $this->assertSame(0, DB::table('annual_recaps')->count());

        // Un empleado o un id inexistente tampoco es el dueño de la instancia.
        $empleado = $this->crear_usuario('empleado', $this->dueno->id);
        $this->empujar($this->cuerpo(['owner_user_id' => $empleado->id]))->assertStatus(409)->assertJsonPath('error', 'dueno_no_coincide');
        $this->empujar($this->cuerpo(['owner_user_id' => 987654321]))->assertStatus(409)->assertJsonPath('error', 'dueno_no_coincide');
        $this->assertSame(0, DB::table('annual_recaps')->count());

        // Sin USER_ID y con varios dueños no se puede decidir: nunca se elige uno.
        config(['app.USER_ID' => null]);
        $this->empujar($this->cuerpo())
            ->assertStatus(409)
            ->assertJsonPath('error', 'dueno_no_resoluble');
        $this->assertSame(0, DB::table('annual_recaps')->count());
    }

    /**
     * Con un recap de cada dueño en la misma base, cada uno recibe sólo el suyo en la sesión.
     *
     * @return void
     */
    public function test_solo_recibe_el_suyo()
    {
        $this->sembrar($this->dueno->id, self::ANIO, 'https://api-admin.comerciocity.com/recap/AAAAAAAAAAAAAAAAAAAAAAAA');
        $this->sembrar($this->otro_dueno->id, self::ANIO, 'https://api-admin.comerciocity.com/recap/BBBBBBBBBBBBBBBBBBBBBBBB');

        $this->assertSame(
            ['year' => self::ANIO, 'url' => 'https://api-admin.comerciocity.com/recap/AAAAAAAAAAAAAAAAAAAAAAAA'],
            $this->recap_de($this->dueno)
        );
        $this->assertSame(
            ['year' => self::ANIO, 'url' => 'https://api-admin.comerciocity.com/recap/BBBBBBBBBBBBBBBBBBBBBBBB'],
            $this->recap_de($this->otro_dueno)
        );
    }

    // ─────────────────────── CA12: quién lo recibe ───────────────────────

    /**
     * Sólo la sesión real del dueño lo recibe; empleado (aun con admin_access), soporte, login
     * maestro, demo, visto, dado de baja o inexistente reciben null.
     *
     * @return void
     */
    public function test_solo_el_dueno_lo_recibe()
    {
        $url = 'https://api-admin.comerciocity.com/recap/CCCCCCCCCCCCCCCCCCCCCCCC';

        // Sin recap: null.
        $this->assertNull($this->recap_de($this->dueno));

        $this->sembrar($this->dueno->id, self::ANIO, $url);

        // El dueño con recap sin ver lo recibe.
        $this->assertSame(['year' => self::ANIO, 'url' => $url], $this->recap_de($this->dueno));

        // Empleado, aun con admin_access: null.
        $empleado = $this->crear_usuario('empleado', $this->dueno->id);
        $empleado->admin_access = 1;
        $empleado->save();
        $this->assertNull($this->recap_de($empleado));

        // Soporte, login maestro y demo: null.
        foreach (['acceso_soporte_token_id', 'master_login_bypass_user_last_activity'] as $clave) {
            $this->withSession([$clave => 1]);
            $this->assertNull($this->recap_de($this->dueno), 'La sesión con ' . $clave . ' no tiene que recibirlo.');
            $this->app['session']->forget($clave);
        }

        // Demo: el middleware de demo corta una sesión con un marcador que no es de un token real (401), así que se
        // consulta el helper directo con un pedido que lleva la sesión de la demo.
        $this->app['session']->driver()->flush();
        $pedido = Request::create('/api/user', 'GET');
        $pedido->setLaravelSession($this->app['session']->driver());
        $pedido->setUserResolver(function () {
            return $this->dueno;
        });
        $this->assertSame(['year' => self::ANIO, 'url' => $url], AnnualRecapHelper::pending_for_session($this->dueno, $pedido));
        $this->app['session']->put('demo_ingreso_token_id', 1);
        $this->assertNull(AnnualRecapHelper::pending_for_session($this->dueno, $pedido), 'La sesión de demo no tiene que recibirlo.');
        $this->app['session']->forget('demo_ingreso_token_id');

        // Visto: null.
        DB::table('annual_recaps')->where('owner_id', $this->dueno->id)->update(['viewed_at' => '2026-12-28 10:15:00']);
        $this->assertNull($this->recap_de($this->dueno));

        // Dado de baja (url null): null.
        DB::table('annual_recaps')->where('owner_id', $this->dueno->id)->update(['viewed_at' => null, 'url' => null]);
        $this->assertNull($this->recap_de($this->dueno));
    }

    /**
     * Se toma el recap publicado de mayor año y se devuelve sólo si no fue visto.
     *
     * @return void
     */
    public function test_ultimo_anio()
    {
        $url_2026 = 'https://api-admin.comerciocity.com/recap/DDDDDDDDDDDDDDDDDDDDDDDD';
        $url_2027 = 'https://api-admin.comerciocity.com/recap/EEEEEEEEEEEEEEEEEEEEEEEE';

        // 2026 sin ver y 2027 visto: el último año manda, y está visto: null.
        $this->sembrar($this->dueno->id, 2026, $url_2026);
        $this->sembrar($this->dueno->id, 2027, $url_2027, '2027-12-28 10:15:00');
        $this->assertNull($this->recap_de($this->dueno));

        // 2027 sin ver: es el que se muestra.
        DB::table('annual_recaps')->where('owner_id', $this->dueno->id)->where('year', 2027)->update(['viewed_at' => null]);
        $this->assertSame(['year' => 2027, 'url' => $url_2027], $this->recap_de($this->dueno));

        // 2027 dado de baja (url null) no cuenta como publicado: vuelve a ser el 2026.
        DB::table('annual_recaps')->where('owner_id', $this->dueno->id)->where('year', 2027)->update(['url' => null]);
        $this->assertSame(['year' => 2026, 'url' => $url_2026], $this->recap_de($this->dueno));
    }

    // ─────────────────────── CA13: el login no se cae ───────────────────────

    /**
     * Sin la tabla, el login y `GET /api/user` responden 200 con `recap_anual: null`. La falta de
     * la tabla se simula apuntando el modelo a una tabla inexistente (no se borra nada).
     *
     * @return void
     */
    public function test_sin_tabla_el_login_sigue()
    {
        $this->sembrar($this->dueno->id, self::ANIO, 'https://api-admin.comerciocity.com/recap/FFFFFFFFFFFFFFFFFFFFFFFF');

        // Todo select del modelo va a una tabla que no existe (se restaura en tearDown).
        AnnualRecap::addGlobalScope('sin_tabla', function ($consulta) {
            $consulta->from('annual_recaps_que_no_existe_zz');
        });

        $login = $this->postJson('/login', [
            'doc_number' => $this->dueno->doc_number,
            'password'   => self::PASSWORD,
        ])->assertOk()->assertJsonPath('login', true);

        $this->assertNull($this->recap_de($this->dueno));

        $this->assertArrayHasKey('recap_anual', $login->json('user'));
        $this->assertNull($login->json('user.recap_anual'));
    }

    /**
     * Ningún camino de login hace pedidos HTTP (al admin ni a nadie) por este motivo.
     *
     * @return void
     */
    public function test_no_llama_al_admin()
    {
        $this->sembrar($this->dueno->id, self::ANIO, 'https://api-admin.comerciocity.com/recap/GGGGGGGGGGGGGGGGGGGGGGGG');

        Http::fake();

        $login = $this->postJson('/login', [
            'doc_number' => $this->dueno->doc_number,
            'password'   => self::PASSWORD,
        ])->assertOk()->assertJsonPath('login', true);

        // En el login ya viene el recap.
        $this->assertSame(
            ['year' => self::ANIO, 'url' => 'https://api-admin.comerciocity.com/recap/GGGGGGGGGGGGGGGGGGGGGGGG'],
            $login->json('user.recap_anual')
        );

        $this->assertSame(
            ['year' => self::ANIO, 'url' => 'https://api-admin.comerciocity.com/recap/GGGGGGGGGGGGGGGGGGGGGGGG'],
            $this->recap_de($this->dueno)
        );

        Http::assertNothingSent();
    }
}
