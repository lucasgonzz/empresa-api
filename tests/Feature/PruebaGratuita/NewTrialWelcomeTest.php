<?php

namespace Tests\Feature\PruebaGratuita;

use App\Http\Controllers\Helpers\DemoSetupHelper;
use App\Http\Controllers\Helpers\PruebaHelper;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use ReflectionMethod;
use Tests\TestCase;

class NewTrialWelcomeTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = 'https://videos.comerciocity.store/landing-prueba/comerciocity-primer-recorrido-v1.mp4';
    private const VIDEO = 'comerciocity-primer-recorrido-v1';
    private const ENDPOINT = '/api/prueba/primer-recorrido/progreso';

    /** @var User Dueño de esta prueba, sin recorrido anterior. */
    private $owner;

    /** Arranca con una sesión web propia y una instancia de prueba de siete días. */
    protected function setUp(): void
    {
        parent::setUp();
        PruebaHelper::olvidar_cache();
        $this->owner = User::create([
            'name' => 'Alta de prueba',
            'email' => uniqid('bienvenida-') . '@test.local',
            'password' => bcrypt('prueba-local'),
        ]);
        config(['app.FOR_USER' => 'prueba', 'app.USER_ID' => $this->owner->id]);
        $this->withHeader('Referer', rtrim(config('app.url'), '/') . '/')->actingAs($this->owner, 'web');
    }

    /** Limpia las consultas compartidas entre casos. */
    protected function tearDown(): void
    {
        PruebaHelper::olvidar_cache();
        parent::tearDown();
    }

    /** Verifica la conexión con el alta sin ejecutar su migrate:fresh sobre la base de la suite. */
    public function test_setup_distinguishes_new_trials_from_old_payloads()
    {
        $run = new ReflectionMethod(DemoSetupHelper::class, 'run');
        $source = implode('', array_slice(file($run->getFileName()), $run->getStartLine() - 1,
            $run->getEndLine() - $run->getStartLine() + 1));
        $this->assertStringContainsString("PruebaHelper::activar_desde_payload(\$user, \$data['prueba'], true)", $source);
    }

    /** Al crear una prueba sin URL desde Admin se ofrece el MP4 oficial. */
    public function test_new_trial_without_url_gets_lucas_video()
    {
        PruebaHelper::activar_desde_payload($this->owner, ['dias' => 7], true);
        $this->getJson('/api/user')->assertOk()
            ->assertJsonPath('user.prueba.primer_recorrido.url', self::URL)
            ->assertJsonPath('user.prueba.primer_recorrido.presentado', false);
    }

    /** Una URL explícita conserva la prioridad incluso en el alta nueva. */
    public function test_explicit_trial_url_wins()
    {
        $url = 'https://videos.comerciocity.store/landing-prueba/version-especial.mp4';
        PruebaHelper::activar_desde_payload($this->owner, ['dias' => 7, 'primer_recorrido_url' => $url], true);
        $this->getJson('/api/user')->assertOk()->assertJsonPath('user.prueba.primer_recorrido.url', $url);
    }

    /** Una demo compartida nunca recibe el MP4 por defecto. */
    public function test_shared_demo_does_not_get_default_video()
    {
        config(['app.FOR_USER' => 'demo']);
        $config = PruebaHelper::activar_desde_payload($this->owner, ['dias' => 7], true);
        $this->assertNull($config->primer_recorrido_url);
        $this->postJson(self::ENDPOINT, ['video_id' => self::VIDEO, 'accion' => 'presentar'])->assertForbidden();
    }

    /** Contratar conserva la posición y el tour de bienvenida sin reactivar funciones de prueba. */
    public function test_owner_keeps_welcome_after_converting_to_customer()
    {
        PruebaHelper::activar_desde_payload($this->owner, ['dias' => 7, 'primer_recorrido_url' => self::URL]);
        $this->postJson(self::ENDPOINT, [
            'video_id' => self::VIDEO, 'tramos' => [[0, 60000]], 'posicion_ms' => 60000,
        ])->assertOk();
        PruebaHelper::fijar_vencimiento($this->owner->id, null);
        $this->getJson('/api/user')->assertOk()
            ->assertJsonPath('user.prueba.vence_at', null)
            ->assertJsonPath('user.prueba.vencida', false)
            ->assertJsonPath('user.prueba.puede_simular_agente', false)
            ->assertJsonPath('user.robotito_soporte_habilitado', false)
            ->assertJsonPath('user.prueba.primer_recorrido.posicion_ms', 60000);
        $this->postJson(self::ENDPOINT, ['video_id' => self::VIDEO, 'accion' => 'quitar'])->assertOk()
            ->assertJsonPath('primer_recorrido.posicion_ms', 60000);
        $this->postJson(self::ENDPOINT, ['video_id' => self::VIDEO, 'accion' => 'tour_visto'])->assertOk();
        $this->getJson('/api/prueba/estado')->assertOk()->assertJsonPath('prueba.primer_recorrido.tour_visto', true);
    }

    /** El dueño sin fecha puede retomar la reproducción después de contratar. */
    public function test_progress_after_conversion_is_not_rejected()
    {
        PruebaHelper::activar_desde_payload($this->owner, ['primer_recorrido_url' => self::URL]);
        $this->postJson(self::ENDPOINT, [
            'video_id' => self::VIDEO, 'tramos' => [[0, 5000]], 'posicion_ms' => 5000,
        ])->assertOk()->assertJsonPath('primer_recorrido.posicion_ms', 5000);
    }

    /** Soporte y acceso maestro no heredan la bienvenida al contratar. */
    public function test_conversion_does_not_expose_owner_video_to_other_sessions()
    {
        PruebaHelper::activar_desde_payload($this->owner, ['primer_recorrido_url' => self::URL]);
        foreach (['master_login_bypass_user_last_activity', 'acceso_soporte_token_id'] as $key) {
            $this->withSession([$key => 1]);
            $this->assertArrayNotHasKey('primer_recorrido', $this->getJson('/api/prueba/estado')->assertOk()->json('prueba'));
            $this->postJson(self::ENDPOINT, ['video_id' => self::VIDEO, 'accion' => 'quitar'])->assertForbidden();
            $this->app['session']->forget($key);
        }
    }
}
