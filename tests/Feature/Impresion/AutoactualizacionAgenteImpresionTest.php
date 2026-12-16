<?php

namespace Tests\Feature\Impresion;

use App\Models\PrintAgent;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AutoactualizacionAgenteImpresionTest extends TestCase
{
    use DatabaseTransactions;

    /** @var string Lugar desde el que el equipo contacta el ERP. */
    private const API = 'https://api-martina.test';

    /** @var string Base del Admin central del escenario. */
    private const ADMIN = 'https://admin-pruebas.test/public';

    /** @var string UUID opaco que confirma inequívocamente la actualización. */
    private const UPGRADE = '9646f728-ae12-4c79-a6c6-77e587f987b9';

    /** @var string Archivo con la versión empaquetada y controlada por la prueba. */
    private $version_file;

    /** Prepara una instalación de pruebas con dueño identificado y Admin remoto simulado. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->version_file = tempnam(sys_get_temp_dir(), 'cc-print-version-');
        file_put_contents($this->version_file, "4.4.5\n");
        config([
            'app.USER_ID' => 500, 'app.version_file' => $this->version_file,
            'services.admin_api.url' => 'http://admin-legado.test', 'services.admin_api.inbound_key' => 'clave-legada',
            'services.admin_api.print_agent_url' => self::ADMIN,
            'services.admin_api.print_agent_key' => 'saliente-sintetica',
            'services.admin_api.client_front_id' => 237,
        ]);
        $this->assertNotNull(User::where('id', 500)->whereNull('owner_id')->first());
    }

    /** Retira el marcador temporal de versión. */
    protected function tearDown(): void
    {
        if ($this->version_file && is_file($this->version_file)) {
            unlink($this->version_file);
        }
        parent::tearDown();
    }

    /** Una caja antigua conserva la misma respuesta. Ninguna consulta de trabajos llama al Admin. */
    public function test_solo_el_heartbeat_con_capacidad_consulta_al_admin(): void
    {
        Http::fake();
        $token = $this->equipment(500);

        $this->heartbeat($token)->assertOk()->assertExactJson(['ok' => true])->assertHeaderMissing('X-ComercioCity-Print-Update');
        $this->heartbeat($token, 'sin-version')->assertOk()->assertHeaderMissing('X-ComercioCity-Print-Update');
        $this->getJson(self::API . '/api/print-agent/jobs', [
            'X-Print-Agent-Token' => $token, 'X-ComercioCity-Print-Agent' => 'v0.1.0',
        ])->assertOk()->assertHeaderMissing('X-ComercioCity-Print-Update');

        Http::assertNothingSent();
    }

    /** Los dos puestos ven el mismo cierre de su negocio y comparten una consulta a Admin. */
    public function test_dos_cajas_comparten_la_oferta_sin_compartir_el_token(): void
    {
        Http::fake(['*' => Http::response(['upgrade_id' => self::UPGRADE], 200)]);
        $first = $this->equipment(500);
        $second = $this->equipment(500);

        $this->heartbeat($first, 'v0.1.0')->assertOk()->assertExactJson(['ok' => true])
            ->assertHeader('X-ComercioCity-Print-Update', self::UPGRADE);
        $this->heartbeat($second, '0.1.1', 'https://alias-martina.test')->assertOk()
            ->assertHeader('X-ComercioCity-Print-Update', self::UPGRADE);
        $this->heartbeat($this->equipment(550), 'v0.1.0')->assertOk()->assertHeaderMissing('X-ComercioCity-Print-Update');

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            return strpos($request->url(), self::ADMIN . '/api/inbound/print-agent/upgrade?') === 0
                && $request->hasHeader('X-Admin-Api-Key', 'saliente-sintetica')
                && !$request->hasHeader('X-Print-Agent-Token')
                && $request['version'] === '4.4.5' && (string) $request['front_id'] === '237';
        });
    }

    /** Un sistema sin identidad de frente no oferta aun si tiene versión y lo llama una caja válida. */
    public function test_requires_front_identity_and_revalidates_a_recent_offer(): void
    {
        Http::fake(['*' => Http::sequence()->push(['upgrade_id' => self::UPGRADE], 200)->push(['upgrade_id' => null], 200)]);
        $token = $this->equipment(500);

        config(['services.admin_api.client_front_id' => null]);
        $this->heartbeat($token, 'v0.1.0')->assertOk()->assertHeaderMissing('X-ComercioCity-Print-Update');
        Http::assertNothingSent();

        config(['services.admin_api.client_front_id' => 237]);
        $this->heartbeat($token, 'v0.1.0')->assertOk()->assertHeader('X-ComercioCity-Print-Update', self::UPGRADE);

        $this->travel(11)->seconds();
        $this->heartbeat($token, 'v0.1.0')->assertOk()->assertHeaderMissing('X-ComercioCity-Print-Update');
        Http::assertSentCount(2);
        $this->travelBack();
    }

    /** El fallo de red no cambia presencia ni impide volver a intentar. */
    public function test_ignora_errores_e_identificadores_invalidos_y_deja_reintentar(): void
    {
        Http::fake(['*' => Http::sequence()->push([], 503)->push(['upgrade_id' => 'otro valor'], 200)
            ->push(['upgrade_id' => self::UPGRADE], 200)]);
        $token = $this->equipment(500);

        $this->heartbeat($token, 'v0.1.0')->assertOk()->assertHeaderMissing('X-ComercioCity-Print-Update');
        $this->heartbeat($token, 'v0.1.0')->assertOk()->assertHeaderMissing('X-ComercioCity-Print-Update');
        Http::assertSentCount(1);

        $this->travel(2)->minutes();
        $this->heartbeat($token, 'v0.1.0')->assertOk()->assertHeaderMissing('X-ComercioCity-Print-Update');

        file_put_contents($this->version_file, "4.4.6\n");
        $this->heartbeat($token, 'v0.1.0')->assertOk()->assertHeader('X-ComercioCity-Print-Update', self::UPGRADE);
        Http::assertSentCount(3);
        $this->travelBack();
    }

    /** Crea un equipo con credencial independiente y devuelve sólo su token local de prueba. */
    private function equipment(int $owner_id): string
    {
        // La base conserva un hash igual al producido al vincular una caja.
        $token = Str::random(64);
        PrintAgent::create(['user_id' => $owner_id, 'owner_id' => $owner_id, 'token_hash' => hash('sha256', $token)]);

        return $token;
    }

    /** Realiza un heartbeat con la versión anunciada por un agente nuevo cuando corresponde. */
    private function heartbeat(string $token, ?string $agent_version = null, string $api_url = self::API)
    {
        // El token de impresión nunca sale de empresa-api.
        $headers = ['X-Print-Agent-Token' => $token];
        if ($agent_version !== null) {
            $headers['X-ComercioCity-Print-Agent'] = $agent_version;
        }

        return $this->postJson($api_url . '/api/print-agent/heartbeat', ['impresoras' => ['TEST']], $headers);
    }
}
