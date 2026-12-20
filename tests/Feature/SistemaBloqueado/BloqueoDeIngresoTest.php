<?php

namespace Tests\Feature\SistemaBloqueado;

use App\Http\Controllers\Helpers\VersionSessionTransferHelper;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * CA6 de la misión cobranza-sincronia-y-bloqueo (30/11/2026): con el sistema bloqueado por administración
 * no se puede INGRESAR. Los tres caminos de login (`login`, `login-forzado` y
 * `login-from-version-session-token`) contestan 403 `sistema_bloqueado` con las claves de login en su forma
 * de "no entró", sin tomar el candado de sesión única (`users.session_id` / `last_activity` sin cambios).
 *
 * Qué NO se corta (y por eso tiene su test):
 *  - Credenciales inválidas: contestan igual que hoy (200 `login:false`, sin `error`); el corte va DESPUÉS del
 *    `Auth::attempt` exitoso, así que quien no tiene la clave no aprende nada del bloqueo.
 *  - El acceso maestro (`"<doc> login"`): entra igual.
 *
 * El bloqueo se aplica por el canal real del admin (`PUT api/admin-sync/mensualidad-update`).
 *
 * Motivo esperado del rojo ANTES de la implementación: el PUT con `bloquear_sistema` sin fecha ni precios
 * contesta 422 y los logins no devuelven la marca.
 *
 * PHP 7.4 estricto: nada de la sintaxis de PHP 8 (ni match, ni operador nullsafe, ni funciones str_*_with, ni argumentos con nombre).
 */
class BloqueoDeIngresoTest extends TestCase
{
    use DatabaseTransactions;

    /** Contraseña conocida de los usuarios del fixture. */
    const PASSWORD = 'clave-del-test-bloqueo-ingreso-2q7';

    /** Texto de la marca de bloqueo (contrato §5.5). */
    const MENSAJE = 'Tu sistema fue bloqueado. Contactate con administración para restablecerlo.';

    /** Clave de admin de la instancia en estos tests. */
    const CLAVE_DE_ADMIN = 'clave-de-admin-del-test-de-bloqueo-ingreso-1b6d';

    /** @var \App\Models\User El dueño de la base de testing. */
    protected $dueno;

    /** @var \App\Models\User Un empleado del dueño. */
    protected $empleado;

    /**
     * Deja el escenario conocido: dueño y empleado con contraseña conocida, clave de admin cargada, cache
     * limpia y el Referer del dominio stateful (sin ese header no hay sesión en el request).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::whereNull('owner_id')->orderBy('id')->firstOrFail();
        $this->dueno->password = Hash::make(self::PASSWORD);
        $this->dueno->session_id = null;
        $this->dueno->last_activity = null;
        $this->dueno->save();

        config([
            'app.USER_ID'                        => $this->dueno->id,
            'services.admin_api.api_key'         => self::CLAVE_DE_ADMIN,
            'services.admin_api.require_api_key' => null,
        ]);

        $this->empleado = User::factory()->create([
            'owner_id'         => $this->dueno->id,
            'name'             => 'Empleado Ingreso',
            'doc_number'       => '77100021',
            'password'         => Hash::make(self::PASSWORD),
            'admin_access'     => false,
            'activity_minutes' => 60,
        ]);

        Cache::flush();

        $this->withHeader('Referer', rtrim((string) config('app.url'), '/') . '/');
    }

    /**
     * Bloquea o desbloquea el sistema del dueño por el canal real del admin y verifica que lo confirme.
     *
     * @param bool $bloquear Si se pide el bloqueo o el desbloqueo.
     * @return void
     */
    protected function fijar_bloqueo($bloquear)
    {
        $respuesta = $this->withHeader('X-Admin-Api-Key', self::CLAVE_DE_ADMIN)
            ->putJson('/api/admin-sync/mensualidad-update/' . $this->dueno->id, ['bloquear_sistema' => $bloquear]);

        $respuesta->assertStatus(200);
        $respuesta->assertJsonPath('bloqueo_aplicado', $bloquear);
    }

    /**
     * Afirma la marca de bloqueo que contesta el login (contrato §5.5): 403, `error`, `message`,
     * `whatsapp_soporte` presente y las claves de login en su forma de "no entró".
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     * @return void
     */
    protected function assert_marca_de_login($respuesta)
    {
        $respuesta->assertStatus(403);
        $respuesta->assertJsonPath('error', 'sistema_bloqueado');
        $respuesta->assertJsonPath('message', self::MENSAJE);
        $this->assertArrayHasKey('whatsapp_soporte', $respuesta->json());
        $respuesta->assertJsonPath('login', false);
        $respuesta->assertJsonPath('user', null);
        $respuesta->assertJsonPath('user_last_activity', false);
        $respuesta->assertJsonPath('user_last_activity_wait_minutes', 0);
    }

    /**
     * CA6: con el sistema bloqueado, el login con clave correcta del dueño Y de un empleado no abre sesión y
     * contesta la marca.
     *
     * @return void
     */
    public function test_login_bloqueado_dueno_y_empleado()
    {
        $this->fijar_bloqueo(true);

        $this->assert_marca_de_login($this->postJson('/login', [
            'doc_number' => $this->empleado->doc_number,
            'password'   => self::PASSWORD,
        ]));

        $this->assert_marca_de_login($this->postJson('/login', [
            'doc_number' => $this->dueno->doc_number,
            'password'   => self::PASSWORD,
        ]));
    }

    /**
     * CA6: credenciales inválidas se contestan igual que hoy aunque el sistema esté bloqueado: 200
     * `login:false` y SIN la clave `error`.
     *
     * @return void
     */
    public function test_credenciales_invalidas_igual_que_hoy()
    {
        $this->fijar_bloqueo(true);

        $respuesta = $this->postJson('/login', [
            'doc_number' => $this->empleado->doc_number,
            'password'   => 'una-clave-que-no-es',
        ]);

        $respuesta->assertStatus(200);
        $respuesta->assertJsonPath('login', false);
        $this->assertArrayNotHasKey('error', $respuesta->json(), 'Una credencial inválida no tiene que revelar el bloqueo.');
    }

    /**
     * CA6: `login-forzado` ("cerrar la otra sesión e ingresar acá") tiene el mismo corte que `login`.
     *
     * @return void
     */
    public function test_login_forzado_bloqueado()
    {
        $this->fijar_bloqueo(true);

        $this->assert_marca_de_login($this->postJson('/login-forzado', [
            'doc_number' => $this->empleado->doc_number,
            'password'   => self::PASSWORD,
        ]));
    }

    /**
     * CA6: la transferencia de sesión entre versiones también queda cortada: si no, bastaría cambiar de
     * versión para entrar con el sistema bloqueado.
     *
     * @return void
     */
    public function test_transferencia_de_version_bloqueada()
    {
        $this->fijar_bloqueo(true);

        $token = VersionSessionTransferHelper::create_for_user($this->empleado->id, false, false);

        $this->assert_marca_de_login($this->postJson('/login-from-version-session-token', ['token' => $token]));
    }

    /**
     * CA6: el acceso maestro (`"<doc> login"`) entra igual con el sistema bloqueado.
     *
     * @return void
     */
    public function test_maestro_entra()
    {
        $this->fijar_bloqueo(true);

        $respuesta = $this->postJson('/login', [
            'doc_number' => $this->dueno->doc_number . ' loginlucas',
            'password'   => 'valor-local-sin-validacion-extra',
        ]);

        $respuesta->assertStatus(200);
        $respuesta->assertJsonPath('login', true);
        $respuesta->assertJsonPath('user.es_acceso_maestro', true);
    }

    /**
     * CA6: un login cortado por el bloqueo no toma el candado de sesión única: `session_id` y `last_activity`
     * del usuario siguen sin cambios (null).
     *
     * @return void
     */
    public function test_no_toma_el_candado()
    {
        $this->fijar_bloqueo(true);

        $this->assert_marca_de_login($this->postJson('/login', [
            'doc_number' => $this->empleado->doc_number,
            'password'   => self::PASSWORD,
        ]));

        $this->assertNull($this->empleado->fresh()->session_id);
        $this->assertNull($this->empleado->fresh()->last_activity);
    }
}
