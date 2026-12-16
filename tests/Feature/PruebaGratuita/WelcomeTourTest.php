<?php

namespace Tests\Feature\PruebaGratuita;

use App\Http\Controllers\Helpers\PruebaHelper;
use App\Http\Controllers\Helpers\UserSetupHelper;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use ReflectionMethod;
use Tests\TestCase;

class WelcomeTourTest extends TestCase
{
    use DatabaseTransactions;

    private const VIDEO = 'comerciocity-primer-recorrido-v1';
    private const URL = 'https://videos.comerciocity.store/landing-prueba/comerciocity-primer-recorrido-v1.mp4';
    private const ENDPOINT = '/api/prueba/primer-recorrido/progreso';

    /** Reproduce una sesión de navegador, sin compartir configuraciones entre casos. */
    protected function setUp(): void
    {
        parent::setUp();
        PruebaHelper::olvidar_cache();
        $this->withHeader('Referer', rtrim(config('app.url'), '/') . '/');
    }

    /** Descarta los datos de la prueba que guardó el helper en memoria. */
    protected function tearDown(): void
    {
        PruebaHelper::olvidar_cache();
        parent::tearDown();
    }

    /** Invoca solo la creación del dueño real. El setup completo reinicializa la base. */
    private function new_installation(): User
    {
        $method = new ReflectionMethod(UserSetupHelper::class, 'create_user');
        $method->setAccessible(true);
        $owner = $method->invoke(null, [
            'user_name' => 'Comercio nuevo',
            'company_name' => 'Instalación nueva',
            'email' => uniqid('alta-') . '@test.local',
        ])->fresh();
        config(['app.FOR_USER' => 'empresa', 'app.USER_ID' => $owner->id]);
        $this->actingAs($owner, 'web');

        return $owner;
    }

    /** Crea un usuario independiente del alta de instalaciones nuevas. */
    private function account(?int $owner_id = null): User
    {
        return User::create([
            'name' => 'Cuenta de control',
            'email' => uniqid('cuenta-') . '@test.local',
            'password' => bcrypt('solo-testing'),
            'owner_id' => $owner_id,
        ]);
    }

    /** Simula el alta de una prueba con el video habilitado desde Admin. */
    private function trial(int $days = 7): void
    {
        $owner = $this->account();
        config(['app.FOR_USER' => 'prueba', 'app.USER_ID' => $owner->id]);
        PruebaHelper::activar_desde_payload($owner, ['dias' => $days, 'primer_recorrido_url' => self::URL]);
        $this->actingAs($owner, 'web');
    }

    /** Envía una acción de bienvenida sin falsear tramos reproducidos. */
    private function send_action(string $action, string $video = self::VIDEO)
    {
        return $this->postJson(self::ENDPOINT, ['video_id' => $video, 'accion' => $action]);
    }

    /**
     * Entre dos ingresos del mismo caso cerramos la sesión por la ruta real. Laravel conserva
     * el guard de la última petición a la API en este proceso y /logout usa el guard web.
     * Un segundo actingAs por sí solo no libera el candado ni limpia la sesión anterior.
     */
    private function end_web_session(): void
    {
        $this->app['auth']->shouldUse('web');
        $this->postJson('/logout')->assertOk();
        $this->app['auth']->forgetGuards();
    }

    /** El alta paga habilita la presentación una vez y conserva el punto de reanudación. */
    public function test_new_installation_persists_progress_without_enabling_trial()
    {
        $owner = $this->new_installation();
        $this->assertDatabaseMissing('prueba_config', ['owner_id' => $owner->id]);
        $this->getJson('/api/user')->assertOk()
            ->assertJsonPath('user.primer_recorrido.url', self::URL)
            ->assertJsonPath('user.primer_recorrido.presentado', false)
            ->assertJsonPath('user.primer_recorrido.quitado', false)
            ->assertJsonPath('user.primer_recorrido.tour_visto', false);

        $this->send_action('presentar')->assertOk()->assertJsonPath('primer_recorrido.presentado', true);
        $this->postJson(self::ENDPOINT, [
            'video_id' => self::VIDEO, 'posicion_ms' => 63000, 'tramos' => [[0, 63000]],
        ])->assertOk()->assertJsonPath('primer_recorrido.completo', false);
        $this->end_web_session();
        $this->actingAs($owner->fresh(), 'web')->getJson('/api/user')->assertOk()
            ->assertJsonPath('user.primer_recorrido.presentado', true)
            ->assertJsonPath('user.primer_recorrido.posicion_ms', 63000);
        $this->assertDatabaseMissing('prueba_config', ['owner_id' => $owner->id]);
    }

    /** Quitar no cuenta como reproducción y los lotes tardíos no reabren la bienvenida. */
    public function test_removal_and_tour_are_monotonic_on_paid_installations()
    {
        $this->new_installation();
        $this->send_action('tour_visto')->assertUnprocessable();
        $this->send_action('quitar', 'otra-version')->assertStatus(409);
        $this->send_action('quitar')->assertOk()
            ->assertJsonPath('primer_recorrido.quitado', true)
            ->assertJsonPath('primer_recorrido.completo', false)
            ->assertJsonPath('primer_recorrido.porcentaje_visto', 0);
        $this->send_action('tour_visto')->assertOk();
        $this->send_action('presentar')->assertOk();
        $this->postJson(self::ENDPOINT, [
            'video_id' => self::VIDEO, 'posicion_ms' => 500, 'tramos' => [[0, 500]],
        ])->assertOk();
        $this->getJson('/api/user')->assertOk()
            ->assertJsonPath('user.primer_recorrido.quitado', true)
            ->assertJsonPath('user.primer_recorrido.tour_visto', true);
    }

    /** El mismo circuito se aplica al avance real de la prueba, sin omitir capítulos. */
    public function test_trial_opens_tour_only_after_real_completion()
    {
        $this->trial();
        $this->send_action('presentar')->assertOk();
        $this->postJson(self::ENDPOINT, [
            'video_id' => self::VIDEO, 'posicion_ms' => 3457833, 'tramos' => [[3400000, 3457833]],
        ])->assertOk()->assertJsonPath('primer_recorrido.completo', false);
        $this->send_action('tour_visto')->assertUnprocessable();
        $this->postJson(self::ENDPOINT, [
            'video_id' => self::VIDEO, 'posicion_ms' => 3400000, 'tramos' => [[0, 3400000]],
        ])->assertOk()->assertJsonPath('primer_recorrido.completo', true);
        $this->send_action('tour_visto')->assertOk();
        $this->getJson('/api/user')->assertOk()
            ->assertJsonPath('user.prueba.primer_recorrido.tour_visto', true)
            ->assertJsonPath('user.prueba.primer_recorrido.quitado', false)
            ->assertJsonPath('user.prueba.primer_recorrido.porcentaje_visto', 100);
    }

    /** Una prueba puede descartar el video sin que eso cambie sus métricas de avance. */
    public function test_trial_actions_are_validated_and_removal_preserves_position()
    {
        $this->trial();
        $this->send_action('otra')->assertUnprocessable();
        $this->postJson(self::ENDPOINT, [
            'video_id' => self::VIDEO, 'posicion_ms' => 12000, 'tramos' => [[0, 12000]],
        ])->assertOk();
        $this->send_action('quitar')->assertOk();
        $this->send_action('quitar')->assertOk();
        $this->getJson('/api/prueba/estado')->assertOk()
            ->assertJsonPath('prueba.primer_recorrido.quitado', true)
            ->assertJsonPath('prueba.primer_recorrido.posicion_ms', 12000)
            ->assertJsonPath('prueba.primer_recorrido.completo', false);
    }

    /** No hay inscripción masiva ni por escribir al endpoint. */
    public function test_existing_customer_is_not_enrolled_on_login_or_write()
    {
        $owner = $this->account();
        config(['app.FOR_USER' => 'empresa', 'app.USER_ID' => $owner->id]);
        $this->actingAs($owner, 'web');
        $this->assertArrayNotHasKey('primer_recorrido', $this->getJson('/api/user')->assertOk()->json('user'));
        $this->send_action('presentar')->assertForbidden();
    }

    /** La sesión de soporte, el acceso maestro y los empleados no actúan por el dueño. */
    public function test_other_sessions_cannot_read_or_change_paid_welcome()
    {
        $owner = $this->new_installation();
        foreach (['master_login_bypass_user_last_activity', 'acceso_soporte_token_id'] as $key) {
            $this->withSession([$key => 1]);
            $this->assertArrayNotHasKey('primer_recorrido', $this->getJson('/api/user')->assertOk()->json('user'));
            $this->send_action('quitar')->assertForbidden();
            $this->app['session']->forget($key);
        }

        $this->actingAs($this->account($owner->id), 'web');
        $this->assertArrayNotHasKey('primer_recorrido', $this->getJson('/api/user')->assertOk()->json('user'));
        $this->send_action('quitar')->assertForbidden();
        $this->end_web_session();
        $this->actingAs($owner->fresh(), 'web')->getJson('/api/user')->assertOk()
            ->assertJsonPath('user.primer_recorrido.quitado', false);
    }

    /** Una prueba vencida no puede escribir por el circuito de instalaciones pagas. */
    public function test_expired_trial_cannot_use_welcome_actions()
    {
        $this->trial(0);
        $this->send_action('quitar')->assertForbidden();
    }

    /** Valida que el mismo dueño con inscripción paga no use ese registro en modo prueba. */
    public function test_no_fallback_to_paid_when_trial_active_or_expired()
    {
        $owner = $this->new_installation();
        config(['app.FOR_USER' => 'prueba']);
        PruebaHelper::activar_desde_payload($owner, ['dias' => 7, 'primer_recorrido_url' => self::URL]);
        $this->send_action('quitar')->assertOk()->assertJsonPath('primer_recorrido.quitado', true);
        $this->assertDatabaseHas('welcome_tours', ['owner_id' => $owner->id, 'primer_recorrido_progreso' => null]);
        PruebaHelper::fijar_vencimiento($owner->id, now()->subDay());
        $this->send_action('presentar')->assertForbidden();
        $this->assertDatabaseHas('welcome_tours', ['owner_id' => $owner->id, 'primer_recorrido_progreso' => null]);
    }

    /** Una solicitud ambigua no puede modificar silenciosamente el avance. */
    public function test_no_mixed_write()
    {
        $this->new_installation();
        $this->postJson(self::ENDPOINT, [
            'video_id' => self::VIDEO, 'accion' => 'quitar', 'posicion_ms' => 13000, 'tramos' => [[0, 13000]],
        ])->assertUnprocessable();
        $this->getJson('/api/user')->assertOk()
            ->assertJsonPath('user.primer_recorrido.quitado', false)
            ->assertJsonPath('user.primer_recorrido.posicion_ms', 0);
    }
}
