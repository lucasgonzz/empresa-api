<?php

namespace Tests\Feature\Mcp;

use App\Models\ExtencionEmpresa;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * Misión mcp-listas-excel — el permiso «Puede importar Excel» de la clave de conexión (CA11 del plan).
 *
 * El dueño prende o apaga desde Configuración del asistente → «Conectá tu asistente a Claude» si la clave que le dio
 * a su automatización puede IMPORTAR Excel (escribir en su catálogo). El permiso vive en la propia clave, como una
 * habilidad de Sanctum (`mcp:importar_excel`, junto a `mcp`): al generar una clave nueva nace APAGADO, y una clave no
 * se puede dar el permiso a sí misma.
 *
 * 🔴 EL MODO DE FALLA QUE TAPA: que una clave nueva herede el permiso de la anterior (una automatización que se
 * rota de clave seguiría escribiendo sin que el dueño lo sepa), que un token `mcp` filtrado se auto-otorgue el
 * permiso, o que el permiso se «prenda» sin que haya clave (y quede colgado para la próxima).
 *
 * 🔴 ACÁ SE ENTRA CON actingAs('web') Y NO CON BEARER, salvo el test del token (que no tiene actingAs): no se
 * mezclan en el mismo test (ver 4_Conexion_Test).
 *
 * @group mcp
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
class Permiso_importar_Excel_Test extends TestCase
{
    use DatabaseTransactions;

    /** Slug de la extensión que gatea el módulo IA. */
    const SLUG = 'agentes_ia';

    /** La habilidad que guarda el permiso en la clave. */
    const HABILIDAD = 'mcp:importar_excel';

    /** @var \App\Models\User */
    protected $dueno;

    protected function setUp(): void
    {
        parent::setUp();

        // 🔴 Nunca la clave real del .env.testing: los tests jamás salen a la red.
        config(['services.deepseek.api_key' => null]);

        $this->dueno = User::create([
            'name'         => 'Dueño permiso MCP',
            'company_name' => 'Ferretería permiso MCP',
            'email'        => 'mcp-permiso-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $extencion = ExtencionEmpresa::where('slug', self::SLUG)->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => self::SLUG, 'name' => 'Asistente IA']);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');
    }

    /**
     * Las habilidades guardadas en el token `mcp` vivo de la persona.
     *
     * @param  \App\Models\User  $persona
     * @return array
     */
    protected function habilidades_de($persona)
    {
        $token = $persona->tokens()->where('name', 'mcp')->orderBy('id', 'DESC')->first();

        $this->assertNotNull($token, 'La persona tiene que tener una clave mcp viva.');

        return $token->abilities;
    }

    /**
     * 🔴 CA11: el estado de la conexión trae `puede_importar_excel` y arranca apagado, con o sin clave; revocar también
     * lo informa.
     *
     * @test
     */
    public function estado_trae_el_permiso_apagado()
    {
        $this->actingAs($this->dueno, 'web');

        $sin_clave = $this->getJson('api/mcp/conexion')->assertStatus(200);

        $this->assertArrayHasKey('puede_importar_excel', $sin_clave->json(), 'El estado informa el permiso: ' . $sin_clave->getContent());
        $this->assertFalse($sin_clave->json('puede_importar_excel'));

        $this->postJson('api/mcp/conexion')->assertStatus(201);

        $con_clave = $this->getJson('api/mcp/conexion')->assertStatus(200);

        $this->assertArrayHasKey('puede_importar_excel', $con_clave->json());
        $this->assertFalse($con_clave->json('puede_importar_excel'), 'Una clave recién hecha no puede importar.');
        $this->assertSame(['mcp'], $this->habilidades_de($this->dueno));

        $revocada = $this->deleteJson('api/mcp/conexion')->assertStatus(200);

        $this->assertArrayHasKey('puede_importar_excel', $revocada->json());
        $this->assertFalse($revocada->json('puede_importar_excel'));
    }

    /**
     * 🔴 CA11: `PUT api/mcp/conexion/permisos` prende y apaga el permiso. El token sigue siendo el mismo (la clave que ya
     * tiene la automatización no se rota) y sus habilidades pasan de `["mcp"]` a `["mcp","mcp:importar_excel"]` y
     * vuelven.
     *
     * @test
     */
    public function prender_y_apagar()
    {
        $this->actingAs($this->dueno, 'web');

        $creada = $this->postJson('api/mcp/conexion')->assertStatus(201);

        $token_plano = (string) $creada->json('token');
        $token_id = PersonalAccessToken::findToken($token_plano)->id;

        $prendido = $this->putJson('api/mcp/conexion/permisos', ['puede_importar_excel' => true]);

        $prendido->assertStatus(200);

        $this->assertTrue($prendido->json('puede_importar_excel'));
        $this->assertTrue($prendido->json('activa'), 'Devuelve el mismo JSON que el estado.');
        $this->assertSame(['mcp', self::HABILIDAD], $this->habilidades_de($this->dueno));

        $guardado = PersonalAccessToken::findToken($token_plano);

        $this->assertNotNull($guardado, 'La clave que ya tiene la automatización sigue sirviendo.');
        $this->assertSame($token_id, $guardado->id, 'Es el mismo token: el permiso no rota la clave.');
        $this->assertTrue($guardado->can(self::HABILIDAD));
        $this->assertTrue($guardado->can('mcp'));

        $this->assertTrue($this->getJson('api/mcp/conexion')->json('puede_importar_excel'), 'El estado lo refleja.');

        $apagado = $this->putJson('api/mcp/conexion/permisos', ['puede_importar_excel' => false]);

        $apagado->assertStatus(200);

        $this->assertFalse($apagado->json('puede_importar_excel'));
        $this->assertSame(['mcp'], $this->habilidades_de($this->dueno));
        $this->assertFalse(PersonalAccessToken::findToken($token_plano)->can(self::HABILIDAD));
    }

    /**
     * 🔴 CA11: una clave nueva nace SIN el permiso, aunque la anterior lo tuviera.
     *
     * @test
     */
    public function clave_nueva_nace_sin_permiso()
    {
        $this->actingAs($this->dueno, 'web');

        $this->postJson('api/mcp/conexion')->assertStatus(201);
        $this->putJson('api/mcp/conexion/permisos', ['puede_importar_excel' => true])->assertStatus(200);

        $this->assertSame(['mcp', self::HABILIDAD], $this->habilidades_de($this->dueno));

        $nueva = $this->postJson('api/mcp/conexion');

        $nueva->assertStatus(201);

        $this->assertArrayHasKey('puede_importar_excel', $nueva->json(), 'El POST también informa el permiso.');
        $this->assertFalse($nueva->json('puede_importar_excel'), 'La clave nueva nace apagada.');
        $this->assertSame(['mcp'], $this->habilidades_de($this->dueno));

        $this->assertFalse($this->getJson('api/mcp/conexion')->json('puede_importar_excel'));
        $this->assertSame(1, $this->dueno->tokens()->where('name', 'mcp')->count(), 'Sigue habiendo una sola clave viva.');
    }

    /**
     * 🔴 CA11: un token `mcp` no puede darse el permiso: una clave filtrada no se habilita sola para escribir. Acá NO hay
     * actingAs: se entra sólo con el bearer.
     *
     * @test
     */
    public function un_token_mcp_no_puede_darse_permiso()
    {
        $token = $this->dueno->createToken('mcp', ['mcp'])->plainTextToken;

        $respuesta = $this->putJson('api/mcp/conexion/permisos', ['puede_importar_excel' => true], ['Authorization' => 'Bearer ' . $token]);

        $respuesta->assertStatus(403);

        $this->assertSame(['mcp'], $this->habilidades_de($this->dueno), 'El token sigue sin el permiso.');
    }

    /**
     * 🔴 CA11: sin clave viva no hay a quién darle el permiso: 409 con el motivo, y nada queda guardado para la próxima
     * clave.
     *
     * @test
     */
    public function sin_clave_409()
    {
        $this->actingAs($this->dueno, 'web');

        $respuesta = $this->putJson('api/mcp/conexion/permisos', ['puede_importar_excel' => true]);

        $respuesta->assertStatus(409);

        $this->assertStringContainsString('No hay una clave de conexión', (string) $respuesta->json('message'));

        $this->assertSame(0, $this->dueno->tokens()->where('name', 'mcp')->count());

        $this->postJson('api/mcp/conexion')->assertStatus(201);

        $this->assertSame(['mcp'], $this->habilidades_de($this->dueno), 'La clave que se genera después nace apagada.');
    }

    /**
     * 🔴 La frontera de credenciales (DelimitarAccesoPorToken) tiene que dejar entrar al MCP a la clave con el permiso:
     * hoy sólo acepta un token cuyas habilidades son EXACTAMENTE `["mcp"]` y rechaza cualquier otro (`token_no_autorizado`),
     * con lo que una clave `["mcp","mcp:importar_excel"]` no pasaría ni el `initialize`. Y sigue siendo una clave de
     * MCP y nada más: fuera del transporte (el ERP, la conexión, el propio permiso) da `fuera_del_mcp`.
     *
     * Acá NO hay actingAs: se entra sólo con el bearer.
     *
     * @test
     */
    public function la_clave_con_permiso_entra_al_mcp_y_a_nada_mas()
    {
        $token = $this->dueno->createToken('mcp', ['mcp', self::HABILIDAD])->plainTextToken;

        $headers = ['Authorization' => 'Bearer ' . $token];

        $ping = $this->postJson('api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $headers);

        $ping->assertStatus(200);

        foreach ([['GET', 'api/ai-conversations'], ['GET', 'api/article/1'], ['GET', 'api/mcp/conexion'], ['PUT', 'api/mcp/conexion/permisos']] as $ruta) {
            $this->app['auth']->forgetGuards();

            $this->json($ruta[0], $ruta[1], [], $headers)->assertStatus(403)->assertJsonPath('code', 'fuera_del_mcp');
        }
    }

    /**
     * 🔴 Y sólo ESA combinación: una clave con la habilidad del permiso suelta, mezclada con otra o con `*` sigue
     * rechazada como «token no autorizado» (no se convierte en acceso general por el permiso nuevo).
     *
     * @test
     */
    public function las_otras_combinaciones_de_habilidades_siguen_rechazadas()
    {
        foreach ([[self::HABILIDAD], ['mcp', self::HABILIDAD, 'otra'], ['*', self::HABILIDAD], ['mcp', '*', self::HABILIDAD], ['ia-app', self::HABILIDAD]] as $habilidades) {
            $token = $this->dueno->createToken('clave-arbitraria', $habilidades)->plainTextToken;

            foreach (['api/ai-conversations', 'api/mcp'] as $ruta) {
                $this->app['auth']->forgetGuards();

                $this->getJson($ruta, ['Authorization' => 'Bearer ' . $token])->assertStatus(403)->assertJsonPath('code', 'token_no_autorizado');
            }
        }
    }
}
