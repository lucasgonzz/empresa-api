<?php

namespace Tests\Feature\PruebaGratuita;

use App\Http\Controllers\Helpers\PruebaHelper;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PrimerRecorridoPruebaTest extends TestCase
{
    use DatabaseTransactions;

    const VIDEO_ID = 'comerciocity-primer-recorrido-v1';
    const URL = 'https://videos.comerciocity.store/landing-prueba/comerciocity-primer-recorrido-v1.mp4';
    const PROGRESO = '/api/prueba/primer-recorrido/progreso';
    const CLAVE = 'admin-sync-primer-recorrido-prueba';

    /** @var User */
    private $dueno;

    /** Crea una cuenta propia y abre su sesión web. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::create([
            'name' => 'Dueño de la prueba',
            'email' => uniqid('primer-recorrido-') . '@test.local',
            'password' => bcrypt('prueba-local'),
        ]);
        config([
            'app.FOR_USER' => 'prueba',
            'app.USER_ID' => $this->dueno->id,
            'services.admin_api.api_key' => self::CLAVE,
        ]);
        PruebaHelper::olvidar_cache();

        $this->withHeader('Referer', rtrim(config('app.url'), '/') . '/')->actingAs($this->dueno, 'web');
    }

    /** Limpia la memoria del helper entre casos. */
    protected function tearDown(): void
    {
        PruebaHelper::olvidar_cache();
        parent::tearDown();
    }

    /** Activa la prueba con el contrato que se recibe en el alta. */
    private function activar(array $datos = []): void
    {
        PruebaHelper::activar_desde_payload($this->dueno, ['dias' => 7] + $datos);
    }

    /** Envía un lote de reproducción del video. */
    private function guardar(int $posicion, array $tramos, array $extra = [])
    {
        return $this->postJson(self::PROGRESO, $extra + [
            'video_id' => self::VIDEO_ID,
            'posicion_ms' => $posicion,
            'tramos' => $tramos,
        ]);
    }

    /** Una prueba vieja mantiene el contrato anterior y no registra progreso. */
    public function test_la_prueba_anterior_conserva_su_estado_y_no_admite_progreso()
    {
        $this->activar(['video_url' => 'https://videos.comerciocity.store/legado.mp4']);

        $respuesta = $this->getJson('/api/prueba/estado')->assertOk()
            ->assertJsonPath('prueba.video_url', 'https://videos.comerciocity.store/legado.mp4');
        $this->assertArrayNotHasKey('primer_recorrido', $respuesta->json('prueba'));
        $this->guardar(60000, [[0, 60000]])->assertForbidden();
    }

    /** Ver de nuevo o saltar un tramo afecta al punto de reanudación, no al total visto. */
    public function test_guarda_solo_los_tramos_vistos_y_expone_el_progreso_al_dueno_y_al_admin()
    {
        $this->activar(['primer_recorrido_url' => self::URL]);

        $this->getJson('/api/user')->assertOk()
            ->assertJsonPath('user.prueba.primer_recorrido.url', self::URL)
            ->assertJsonPath('user.prueba.primer_recorrido.porcentaje_visto', 0);

        $this->guardar(60000, [[0, 60000]])->assertOk();
        $this->guardar(60000, [[0, 60000]])->assertOk();
        $this->guardar(1840000, [[1800000, 1840000]])->assertOk()
            ->assertJsonPath('primer_recorrido.porcentaje_visto', 2.9);
        $this->guardar(3450000, [])->assertOk()
            ->assertJsonPath('primer_recorrido.completo', false);

        $this->getJson('/api/prueba/estado')->assertOk()
            ->assertJsonPath('prueba.primer_recorrido.posicion_ms', 3450000);
        $this->withHeader('X-Admin-Api-Key', self::CLAVE)
            ->getJson('/api/admin-sync/prueba/estado')->assertOk()
            ->assertJsonPath('primer_recorrido.porcentaje_visto', 2.9);
    }

    /** Un lote tardío suma visionado sin sobrescribir una posición más reciente en otro dispositivo. */
    public function test_los_lotes_tardios_conservan_la_posicion_nueva_y_unen_video_reproducido()
    {
        $this->activar(['primer_recorrido_url' => self::URL]);
        $momento = (int) (microtime(true) * 1000) - 5000;
        $this->guardar(100000, [[50000, 100000]], ['observado_en_ms' => $momento])->assertOk();
        $this->guardar(50000, [[0, 50000]], ['observado_en_ms' => $momento - 1000])->assertOk()
            ->assertJsonPath('primer_recorrido.posicion_ms', 100000)
            ->assertJsonPath('primer_recorrido.porcentaje_visto', 2.9);
        $this->guardar(3457833, [[100000, 3457833]])->assertOk()
            ->assertJsonPath('primer_recorrido.completo', true)
            ->assertJsonPath('primer_recorrido.porcentaje_visto', 100);
    }

    /** Las sesiones técnicas y las cuentas ajenas no pueden registrar el avance del cliente. */
    public function test_soporte_maestro_y_empleados_no_pueden_guardar_el_progreso()
    {
        $this->activar(['primer_recorrido_url' => self::URL]);
        $this->withSession(['master_login_bypass_user_last_activity' => true]);
        $this->guardar(60000, [[0, 60000]])->assertForbidden();
        $this->app['session']->forget('master_login_bypass_user_last_activity');
        $this->withSession(['acceso_soporte_token_id' => 1]);
        $this->guardar(60000, [[0, 60000]])->assertForbidden();
        $this->app['session']->forget('acceso_soporte_token_id');

        $empleado = User::create([
            'name' => 'Empleado',
            'email' => uniqid('empleado-primer-recorrido-') . '@test.local',
            'password' => bcrypt('prueba-local'),
            'owner_id' => $this->dueno->id,
        ]);
        $this->actingAs($empleado, 'web');
        $this->guardar(60000, [[0, 60000]])->assertForbidden();
        $respuesta = $this->getJson('/api/prueba/estado')->assertOk();
        $this->assertArrayNotHasKey('primer_recorrido', $respuesta->json('prueba'));
    }

    /** Valida el identificador versionado, los límites y la forma de cada tramo. */
    public function test_rechaza_las_posiciones_invalidas_y_los_lotes_de_otra_version()
    {
        $this->activar(['primer_recorrido_url' => self::URL]);

        $this->guardar(60000, [[2000, 1000]])->assertUnprocessable();
        $this->guardar(60000, [[0, 60000, 61000]])->assertUnprocessable();
        $this->guardar(60000, [['abcdefghij' => 0, 'klmnopqrst' => 60000]])->assertUnprocessable();
        $this->guardar(3458000, [])->assertUnprocessable();
        $this->guardar(60000, [[0, 60000]], ['video_id' => 'otro-video'])->assertStatus(409);
    }
}
