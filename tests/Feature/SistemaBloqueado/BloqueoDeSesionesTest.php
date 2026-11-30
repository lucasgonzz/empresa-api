<?php

namespace Tests\Feature\SistemaBloqueado;

use App\Http\Controllers\Helpers\AccesoSoporteHelper;
use App\Models\AccesoSoporteToken;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * CA5, CA7 y CA8 de la misión cobranza-sincronia-y-bloqueo (30/11/2026): el bloqueo administrativo del
 * sistema de un cliente corta también las sesiones YA abiertas, del dueño y de sus empleados.
 *
 * El bloqueo se aplica por el canal real del admin (`PUT api/admin-sync/mensualidad-update` con
 * `bloquear_sistema`), no escribiendo la columna a mano: así el test también prueba que el PUT olvida la
 * cache de 10 segundos (la próxima request ya ve el bloqueo, sin esperar).
 *
 * El middleware `SistemaBloqueado` (último del grupo `api`) contesta 403 `sistema_bloqueado` en la primera
 * request con sesión y la cierra del lado servidor: la siguiente ya es 401. No toca la sesión maestra, la de
 * soporte ni `api/admin-sync/*`, y el bloqueo de un dueño no afecta a otro dueño.
 *
 * Motivo esperado del rojo ANTES de la implementación: el PUT con `bloquear_sistema` sin fecha ni precios
 * contesta 422 y la columna `sistema_bloqueado` no existe.
 *
 * PHP 7.4 estricto: nada de la sintaxis de PHP 8 (ni match, ni operador nullsafe, ni funciones str_*_with, ni argumentos con nombre).
 */
class BloqueoDeSesionesTest extends TestCase
{
    use DatabaseTransactions;

    /** Contraseña conocida de los empleados del fixture. */
    const PASSWORD = 'clave-del-test-bloqueo-sesiones-4k8';

    /** Texto de la marca de bloqueo (contrato §5.5). */
    const MENSAJE = 'Tu sistema fue bloqueado. Contactate con administración para restablecerlo.';

    /** Clave de admin de la instancia en estos tests. */
    const CLAVE_DE_ADMIN = 'clave-de-admin-del-test-de-bloqueo-sesiones-8e3a';

    /** Id de sesión (40 caracteres) de la computadora del empleado. */
    const SESION_EMPLEADO = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1';

    /** Id de sesión (40 caracteres) de la computadora del dueño. */
    const SESION_DUENO = 'dddddddddddddddddddddddddddddddddddddd4';

    /** @var \App\Models\User El dueño de la base de testing. */
    protected $dueno;

    /** @var \App\Models\User Un empleado del dueño. */
    protected $empleado;

    /**
     * Escenario conocido: dueño de la base, un empleado, clave de admin cargada y cache limpia.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::whereNull('owner_id')->orderBy('id')->firstOrFail();

        config([
            'app.USER_ID'                        => $this->dueno->id,
            'services.admin_api.api_key'         => self::CLAVE_DE_ADMIN,
            'services.admin_api.require_api_key' => null,
            'acceso_soporte.habilitado'          => true,
            'acceso_soporte.ttl_segundos'        => 120,
        ]);

        $this->empleado = User::factory()->create([
            'owner_id'         => $this->dueno->id,
            'name'             => 'Empleado Bloqueo',
            'doc_number'       => '77100011',
            'password'         => Hash::make(self::PASSWORD),
            'admin_access'     => false,
            'activity_minutes' => 60,
        ]);

        Cache::flush();

        $this->withHeader('Referer', rtrim((string) config('app.url'), '/') . '/');
    }

    /**
     * Cambia de "computadora": limpia la sesión en memoria, olvida los guards, autentica al usuario y fija el
     * id de la cookie de sesión. Opcionalmente deja claves en la sesión (marcas de maestro o soporte).
     *
     * @param \App\Models\User $usuario Quién está sentado en esa computadora.
     * @param string           $sesion  Id de sesión de 40 caracteres.
     * @param array            $datos   Claves a dejar en la sesión.
     * @return $this
     */
    protected function computadora($usuario, $sesion, array $datos = [])
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->actingAs($usuario, 'web');
        $this->withCredentials()->withCookie(config('session.cookie'), $sesion);

        if (count($datos) > 0) {
            $this->withSession($datos);
        }

        return $this;
    }

    /**
     * Bloquea o desbloquea el sistema de un dueño por el canal real del admin y verifica que lo confirme.
     *
     * @param bool     $bloquear Si se pide el bloqueo o el desbloqueo.
     * @param int|null $owner_id Dueño al que se le aplica (por defecto el del fixture).
     * @return void
     */
    protected function fijar_bloqueo($bloquear, $owner_id = null)
    {
        $owner_id = $owner_id === null ? $this->dueno->id : $owner_id;

        $respuesta = $this->withHeader('X-Admin-Api-Key', self::CLAVE_DE_ADMIN)
            ->putJson('/api/admin-sync/mensualidad-update/' . $owner_id, ['bloquear_sistema' => $bloquear]);

        $respuesta->assertStatus(200);
        $respuesta->assertJsonPath('bloqueo_aplicado', $bloquear);
    }

    /**
     * Afirma la marca de bloqueo en una ruta con sesión (contrato §5.5).
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     * @return void
     */
    protected function assert_marca($respuesta)
    {
        $respuesta->assertStatus(403);
        $respuesta->assertJsonPath('error', 'sistema_bloqueado');
        $respuesta->assertJsonPath('message', self::MENSAJE);
        $this->assertArrayHasKey('whatsapp_soporte', $respuesta->json());
    }

    /**
     * CA5: el dueño y un empleado tienen la sesión abierta; el admin bloquea el sistema. El próximo
     * `GET api/user` de cada uno contesta la marca 403 (sin esperar la cache de 10 s) y la request siguiente
     * ya es 401: la sesión quedó cerrada del lado servidor. `sistema_bloqueado_at` queda fijado.
     *
     * @return void
     */
    public function test_sesion_del_dueno_y_del_empleado_se_corta()
    {
        $this->computadora($this->empleado, self::SESION_EMPLEADO);
        $this->getJson('/api/user')->assertStatus(200);

        $this->computadora($this->dueno, self::SESION_DUENO);
        $this->getJson('/api/user')->assertStatus(200);

        $this->fijar_bloqueo(true);

        $this->assertNotNull(DB::table('users')->where('id', $this->dueno->id)->value('sistema_bloqueado_at'));

        $this->computadora($this->empleado, self::SESION_EMPLEADO);
        $this->assert_marca($this->getJson('/api/user'));
        $this->getJson('/api/user')->assertStatus(401);

        $this->computadora($this->dueno, self::SESION_DUENO);
        $this->assert_marca($this->getJson('/api/user'));
        $this->getJson('/api/user')->assertStatus(401);
    }

    /**
     * CA7: la sesión maestra y la de soporte siguen funcionando con el sistema bloqueado.
     *
     * @return void
     */
    public function test_maestro_y_soporte_siguen()
    {
        $this->fijar_bloqueo(true);

        $this->computadora($this->dueno, 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb2', [
            'master_login_bypass_user_last_activity' => true,
        ]);

        $maestro = $this->getJson('/api/user');
        $maestro->assertStatus(200);
        $maestro->assertJsonPath('user.es_acceso_maestro', true);

        $token = AccesoSoporteHelper::emitir($this->dueno, 'test', 'prueba', '10.0.0.9');
        $fila = AccesoSoporteToken::where('token_hash', hash('sha256', $token))->firstOrFail();

        $this->computadora($this->dueno, 'ccccccccccccccccccccccccccccccccccccccc3', [
            'acceso_soporte_token_id' => $fila->id,
        ]);

        $soporte = $this->getJson('/api/user');
        $soporte->assertStatus(200);
        $soporte->assertJsonPath('user.es_sesion_soporte', true);
    }

    /**
     * CA7: `api/admin-sync/*` no se corta aunque el request traiga una sesión bloqueada: el admin tiene que
     * poder leer y liberar el estado.
     *
     * @return void
     */
    public function test_admin_sync_no_se_corta()
    {
        $this->fijar_bloqueo(true);

        $this->computadora($this->empleado, self::SESION_EMPLEADO);

        $info = $this->withHeader('X-Admin-Api-Key', self::CLAVE_DE_ADMIN)
            ->getJson('/api/admin-sync/mensualidad-info/' . $this->dueno->id);

        $info->assertStatus(200);
        $info->assertJsonPath('sistema_bloqueado', true);
    }

    /**
     * CA7: destildar el bloqueo y enviarlo libera: el login vuelve a andar, la sesión nueva abre y
     * `sistema_bloqueado_at` queda en null.
     *
     * @return void
     */
    public function test_desbloquear_libera()
    {
        $this->fijar_bloqueo(true);

        $this->postJson('/login', [
            'doc_number' => $this->empleado->doc_number,
            'password'   => self::PASSWORD,
        ])->assertStatus(403);

        $this->fijar_bloqueo(false);

        $this->assertNull(DB::table('users')->where('id', $this->dueno->id)->value('sistema_bloqueado_at'));

        $login = $this->postJson('/login', [
            'doc_number' => $this->empleado->doc_number,
            'password'   => self::PASSWORD,
        ]);

        $login->assertStatus(200);
        $login->assertJsonPath('login', true);
    }

    /**
     * CA8: el bloqueo de un dueño no afecta a otro dueño de la misma base: la sesión de un empleado del otro
     * dueño sigue andando, mientras la del empleado del dueño bloqueado se corta.
     *
     * @return void
     */
    public function test_otro_dueno_no_se_bloquea()
    {
        $otro_dueno = User::factory()->create([
            'owner_id'     => null,
            'name'         => 'Otro Dueño',
            'doc_number'   => '77100090',
            'password'     => Hash::make(self::PASSWORD),
            'admin_access' => true,
        ]);

        $empleado_del_otro = User::factory()->create([
            'owner_id'         => $otro_dueno->id,
            'name'             => 'Empleado del Otro',
            'doc_number'       => '77100091',
            'password'         => Hash::make(self::PASSWORD),
            'admin_access'     => false,
            'activity_minutes' => 60,
        ]);

        $this->fijar_bloqueo(true);

        $this->computadora($empleado_del_otro, 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee5');
        $this->getJson('/api/user')->assertStatus(200);

        $this->computadora($this->empleado, self::SESION_EMPLEADO);
        $this->assert_marca($this->getJson('/api/user'));
    }
}
