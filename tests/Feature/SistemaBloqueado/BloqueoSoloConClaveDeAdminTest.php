<?php

namespace Tests\Feature\SistemaBloqueado;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Ronda 2 de la misión cobranza-sincronia-y-bloqueo (30/11/2026), hallazgo MAYOR de seguridad: `bloquear_sistema`
 * abre y cierra una puerta (bloquea o libera un sistema), así que sólo se aplica con un `X-Admin-Api-Key`
 * válido contra una clave efectivamente cargada en la instancia (la misma comprobación que `admin.api.key:siempre`).
 *
 * Sin clave válida o con la instancia sin clave: `bloquear_sistema` se IGNORA (sin 401/403), la fecha, los precios y
 * las marcas de cobro se siguen aplicando como siempre, y la respuesta dice `bloqueo_aplicado: false`.
 *
 * Motivo esperado del rojo ANTES del arreglo: el PUT sin clave en una instancia sin clave bloquea o desbloquea.
 *
 * PHP 7.4 estricto: nada de la sintaxis de PHP 8.
 */
class BloqueoSoloConClaveDeAdminTest extends TestCase
{
    use DatabaseTransactions;

    /** Clave de admin de la instancia cuando está cargada. */
    const CLAVE_DE_ADMIN = 'clave-de-admin-del-test-solo-con-clave-6h2p';

    /** @var \App\Models\User Dueño de la base de testing. */
    protected $dueno;

    /**
     * Deja el dueño sin bloqueo y la cache limpia.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::whereNull('owner_id')->orderBy('id')->firstOrFail();
        DB::table('users')->where('id', $this->dueno->id)->update(['sistema_bloqueado' => 0, 'sistema_bloqueado_at' => null]);
        config(['app.USER_ID' => $this->dueno->id]);
        Cache::flush();
    }

    /**
     * Instancia sin clave cargada (como las demos): el gate no exige nada.
     *
     * @return void
     */
    protected function instancia_sin_clave()
    {
        config(['services.admin_api.api_key' => null, 'services.admin_api.require_api_key' => null]);
    }

    /**
     * Instancia con clave cargada.
     *
     * @return void
     */
    protected function instancia_con_clave()
    {
        config(['services.admin_api.api_key' => self::CLAVE_DE_ADMIN, 'services.admin_api.require_api_key' => null]);
    }

    /**
     * Valor actual de `users.sistema_bloqueado` del dueño.
     *
     * @return int
     */
    protected function bloqueado_en_base()
    {
        return (int) DB::table('users')->where('id', $this->dueno->id)->value('sistema_bloqueado');
    }

    /**
     * (a) Instancia sin clave: PUT `bloquear_sistema:true` no bloquea y responde `bloqueo_aplicado:false`.
     *
     * @return void
     */
    public function test_sin_clave_en_la_instancia_no_bloquea()
    {
        $this->instancia_sin_clave();

        $respuesta = $this->putJson('/api/admin-sync/mensualidad-update/' . $this->dueno->id, ['bloquear_sistema' => true]);

        $respuesta->assertStatus(200);
        $respuesta->assertJsonPath('bloqueo_aplicado', false);
        $this->assertSame(0, $this->bloqueado_en_base());
        $this->assertNull(DB::table('users')->where('id', $this->dueno->id)->value('sistema_bloqueado_at'));
    }

    /**
     * (a) Instancia sin clave: PUT `bloquear_sistema:false` no desbloquea un sistema ya bloqueado.
     *
     * @return void
     */
    public function test_sin_clave_en_la_instancia_no_desbloquea()
    {
        DB::table('users')->where('id', $this->dueno->id)->update(['sistema_bloqueado' => 1, 'sistema_bloqueado_at' => now()]);
        Cache::flush();
        $this->instancia_sin_clave();

        $respuesta = $this->putJson('/api/admin-sync/mensualidad-update/' . $this->dueno->id, ['bloquear_sistema' => false]);

        $respuesta->assertStatus(200);
        $respuesta->assertJsonPath('bloqueo_aplicado', true);
        $this->assertSame(1, $this->bloqueado_en_base());
    }

    /**
     * Instancia con clave: un PUT sin header o con clave equivocada tampoco toca el bloqueo (y no corta con 401
     * por esto: el gate común deja pasar sólo con clave válida, así que acá el 401 es del gate).
     *
     * @return void
     */
    public function test_con_clave_en_la_instancia_pero_header_equivocado_no_bloquea()
    {
        $this->instancia_con_clave();

        $this->withHeader('X-Admin-Api-Key', 'otra-clave')
            ->putJson('/api/admin-sync/mensualidad-update/' . $this->dueno->id, ['bloquear_sistema' => true])
            ->assertStatus(401);

        $this->assertSame(0, $this->bloqueado_en_base());
    }

    /**
     * (b) Con clave cargada y header válido, bloquear y desbloquear funciona como hoy.
     *
     * @return void
     */
    public function test_con_clave_valida_bloquea_y_desbloquea()
    {
        $this->instancia_con_clave();
        $this->withHeader('X-Admin-Api-Key', self::CLAVE_DE_ADMIN);
        $ruta = '/api/admin-sync/mensualidad-update/' . $this->dueno->id;

        $this->putJson($ruta, ['bloquear_sistema' => true])->assertStatus(200)->assertJsonPath('bloqueo_aplicado', true);
        $this->assertSame(1, $this->bloqueado_en_base());

        $this->putJson($ruta, ['bloquear_sistema' => false])->assertStatus(200)->assertJsonPath('bloqueo_aplicado', false);
        $this->assertSame(0, $this->bloqueado_en_base());
    }

    /**
     * (c) Sin clave, la fecha y los precios se siguen aplicando aunque `bloquear_sistema` se ignore.
     *
     * @return void
     */
    public function test_sin_clave_fecha_y_precios_se_siguen_aplicando()
    {
        $this->instancia_sin_clave();

        $respuesta = $this->putJson('/api/admin-sync/mensualidad-update/' . $this->dueno->id, [
            'payment_expired_at' => '2027-01-15',
            'precio_plan'        => 12345,
            'precio_por_cuenta'  => 100,
            'bloquear_sistema'   => true,
        ]);

        $respuesta->assertStatus(200);
        $respuesta->assertJsonPath('ok', true);
        $respuesta->assertJsonPath('bloqueo_aplicado', false);

        $fila = DB::table('users')->where('id', $this->dueno->id)->first();
        $this->assertEquals(12345, $fila->precio_plan);
        $this->assertEquals('2027-01-15', substr((string) $fila->payment_expired_at, 0, 10));
        $this->assertSame(0, (int) $fila->sistema_bloqueado);
    }
}
