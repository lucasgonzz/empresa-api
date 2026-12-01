<?php

namespace Tests\Feature\PruebaGratuita;

use App\Http\Controllers\Helpers\PruebaHelper;
use App\Models\Article;
use App\Models\SemillaRegistro;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión seguimiento-implementacion-contextual (1/12/2026), CA33: lo que la prueba le cuenta al admin.
 *
 *  1. `PruebaHelper::estado_para_admin` trae los CATORCE tipos de hito (el nuevo `prueba.agente_trabajo`
 *     viene en null mientras no haya trabajo del agente) y una clave ADITIVA `estado_real`.
 *  2. `estado_real.articulos` cuenta los artículos ACTIVOS del dueño: sin los borrados, sin los inactivos y
 *     sin los de la semilla de ejemplo (`SemillaRegistroHelper::ids($owner, 'articles')`).
 *  3. `GET admin-sync/prueba/estado` devuelve lo mismo, por el canal del admin.
 *
 * Las claves de siempre (`vence_at`, `vencida`, `semilla_presente`, `hitos`, `activa`) no cambian: el admin
 * viejo las sigue leyendo (contrato compatible hacia atrás).
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin operador nullsafe.
 */
class EstadoRealParaElAdminTest extends EmpresaTestCase
{
    const CLAVE_DE_ADMIN = 'clave-de-admin-del-test-de-estado-real-8c21';

    /** @var \App\Models\User */
    protected $dueno;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.FOR_USER' => 'prueba']);
        PruebaHelper::olvidar_cache();

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
        config(['app.USER_ID' => $this->dueno->id]);
        config(['services.admin_api.api_key' => self::CLAVE_DE_ADMIN]);
        $this->withHeader('Referer', rtrim((string) config('app.url'), '/') . '/');

        PruebaHelper::activar_desde_payload($this->dueno, ['dias' => 7, 'whatsapp_soporte' => '+5493444622139']);
        PruebaHelper::olvidar_cache();
    }

    protected function tearDown(): void
    {
        PruebaHelper::olvidar_cache();
        parent::tearDown();
    }

    /**
     * Un artículo del dueño, creado directo en la base.
     *
     * @param string $nombre
     * @param string $status 'active' | 'inactive'
     * @return \App\Models\Article
     */
    private function crear_articulo($nombre, $status = 'active')
    {
        $articulo = new Article();
        $articulo->user_id = $this->dueno->id;
        $articulo->name = $nombre;
        $articulo->cost = 100;
        $articulo->iva_id = 2;
        $articulo->status = $status;
        $articulo->save();

        return $articulo;
    }

    /**
     * Deja al dueño con exactamente: 3 artículos activos propios, 5 de la semilla de ejemplo, 1 borrado y
     * 1 inactivo. Parte de cero para no depender de lo que traiga el fixture.
     *
     * @return void
     */
    private function armar_los_articulos()
    {
        DB::table('articles')->where('user_id', $this->dueno->id)->delete();

        for ($i = 1; $i <= 3; $i++) {
            $this->crear_articulo('ZZ Estado real propio ' . $i);
        }

        for ($i = 1; $i <= 5; $i++) {
            $semilla = $this->crear_articulo('ZZ Estado real semilla ' . $i);

            SemillaRegistro::create([
                'owner_id'    => $this->dueno->id,
                'tabla'       => 'articles',
                'registro_id' => $semilla->id,
                'lote'        => 'prueba-estado-real',
                'created_at'  => Carbon::now(),
            ]);
        }

        $this->crear_articulo('ZZ Estado real borrado')->delete();
        $this->crear_articulo('ZZ Estado real inactivo', 'inactive');
    }

    public function test_catorce_tipos_y_articulos_sin_semilla()
    {
        $this->armar_los_articulos();

        $estado = PruebaHelper::estado_para_admin($this->dueno->id);

        $this->assertCount(14, $estado['hitos']);
        $this->assertContains('prueba.agente_trabajo', PruebaHelper::TIPOS_DE_HITO);
        $this->assertArrayHasKey('prueba.agente_trabajo', $estado['hitos']);
        $this->assertNull($estado['hitos']['prueba.agente_trabajo']);

        $this->assertArrayHasKey('estado_real', $estado);
        $this->assertSame(['articulos' => 3], $estado['estado_real'], 'Sólo cuentan los activos propios: sin semilla, sin borrados, sin inactivos.');

        // Las claves de siempre siguen ahí.
        foreach (['vence_at', 'vencida', 'semilla_presente', 'hitos', 'activa'] as $clave) {
            $this->assertArrayHasKey($clave, $estado, $clave);
        }
        $this->assertTrue($estado['semilla_presente']);
        $this->assertTrue($estado['activa']);
    }

    public function test_ruta_admin_sync()
    {
        $this->armar_los_articulos();

        $respuesta = $this->withHeader('X-Admin-Api-Key', self::CLAVE_DE_ADMIN)->getJson('/api/admin-sync/prueba/estado');

        $respuesta->assertStatus(200);
        $this->assertCount(14, $respuesta->json('hitos'));
        $this->assertNull($respuesta->json('hitos')['prueba.agente_trabajo']);
        $this->assertSame(['articulos' => 3], $respuesta->json('estado_real'));
        $this->assertTrue($respuesta->json('activa'));
    }
}
