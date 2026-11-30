<?php

namespace Tests\Feature\AdminSync;

use App\Models\ExtencionEmpresa;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Misión cobranza-sincronia-y-bloqueo (30/11/2026) — contrato §5.1 y §5.2 de `mensualidad-update` y
 * `mensualidad-info` (CA1 a CA4).
 *
 * El admin DECIDE lo que se cobra (marcas de e-commerce, Mercado Libre y Tienda Nube, fecha, precios) y el
 * sistema del cliente lo guarda y lo confirma. Una marca en `null` significa "el admin todavía no decidió":
 * se cobra por el conteo vivo, como hasta hoy.
 *
 * Números de referencia del escenario (los del plan): `precio_plan` 10000, `precio_por_cuenta` 1000,
 * `precio_ecommerce` 3000, ML y TN sin precio propio (caen al precio por cuenta), 2 empleados, sin `online`,
 * sin extensión `mercado_libre`, con extensión `usa_tienda_nube`.
 *  - Total por conteo vivo: 10000 + 2*1000 + 0 + 0 + 1000 = 13000.
 *  - Total con marcas eco=true, ML=true, TN=false: 10000 + 2000 + 3000 + 1000 + 0 = 16000.
 *
 * Motivo esperado del rojo ANTES de la implementación: `update` exige fecha y precios, ignora las marcas y
 * el bloqueo, y `show` no devuelve `marcas_de_cobro`, `sistema_bloqueado` ni `version_contrato_mensualidad`.
 *
 * PHP 7.4 estricto: nada de la sintaxis de PHP 8 (ni match, ni operador nullsafe, ni funciones str_*_with, ni argumentos con nombre).
 *
 * @group admin-sync
 */
class MensualidadMarcasYBloqueoTest extends EmpresaTestCase
{
    /** Clave de admin de la instancia en estos tests. */
    const CLAVE_DE_ADMIN = 'clave-de-admin-del-test-de-marcas-7c1e';

    /** @var \App\Models\User Dueño del escenario (con 2 empleados y la extensión de Tienda Nube). */
    protected $dueno;

    /**
     * Arma el dueño con 2 empleados, la extensión `usa_tienda_nube`, precios guardados y fecha de pago; deja
     * la clave de admin cargada y la cache limpia.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::create([
            'name'               => 'Dueño de Marcas',
            'company_name'       => 'Comercio de Marcas',
            'email'              => 'marcas-' . uniqid() . '@test.local',
            'password'           => Hash::make('secret'),
            'payment_expired_at' => '2026-12-05',
            'precio_plan'        => 10000,
            'precio_por_cuenta'  => 1000,
            'precio_ecommerce'   => 3000,
        ]);

        User::factory()->create(['owner_id' => $this->dueno->id, 'name' => 'Empleado A', 'doc_number' => '78100001']);
        User::factory()->create(['owner_id' => $this->dueno->id, 'name' => 'Empleado B', 'doc_number' => '78100002']);

        $extension = ExtencionEmpresa::where('slug', 'usa_tienda_nube')->first();

        if (!$extension) {
            $extension = ExtencionEmpresa::forceCreate(['slug' => 'usa_tienda_nube', 'name' => 'Usa Tienda Nube']);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extension->id]);

        config([
            'app.USER_ID'                        => $this->dueno->id,
            'services.admin_api.api_key'         => self::CLAVE_DE_ADMIN,
            'services.admin_api.require_api_key' => null,
        ]);

        Cache::flush();

        $this->withHeader('X-Admin-Api-Key', self::CLAVE_DE_ADMIN);
    }

    /**
     * Lee de la base (sin pasar por el modelo ni sus casts) una columna del dueño del escenario.
     *
     * @param string $columna Nombre de la columna de `users`.
     * @return mixed
     */
    protected function columna_del_dueno($columna)
    {
        return DB::table('users')->where('id', $this->dueno->id)->value($columna);
    }

    /**
     * El payload viejo de `mensualidad-update`: sólo los 6 campos de siempre.
     *
     * @return array
     */
    protected function payload_viejo()
    {
        return [
            'payment_expired_at'   => '2026-12-10',
            'precio_plan'          => 10000,
            'precio_por_cuenta'    => 1000,
            'precio_ecommerce'     => 3000,
            'precio_mercado_libre' => null,
            'precio_tienda_nube'   => null,
        ];
    }

    /**
     * Ruta del PUT del dueño del escenario.
     *
     * @return string
     */
    protected function ruta_update()
    {
        return '/api/admin-sync/mensualidad-update/' . $this->dueno->id;
    }

    /**
     * CA1: el PUT con las marcas (eco=true, ML=true, TN=false) recalcula el total con ellas (16000), confirma
     * `marcas_de_cobro_aplicadas`, devuelve `cobro` y deja las columnas guardadas en el dueño.
     *
     * @return void
     */
    public function test_marcas_recalculan_el_total()
    {
        $respuesta = $this->putJson($this->ruta_update(), array_merge($this->payload_viejo(), [
            'tiene_ecommerce'     => true,
            'tiene_mercado_libre' => true,
            'tiene_tienda_nube'   => false,
        ]));

        $respuesta->assertStatus(200);
        $respuesta->assertJsonPath('ok', true);
        $respuesta->assertJsonPath('total_mensualidad', 16000);
        $respuesta->assertJsonPath('version_contrato_mensualidad', 2);
        $respuesta->assertJsonPath('marcas_de_cobro_aplicadas', true);
        $respuesta->assertJsonPath('bloqueo_aplicado', false);
        $respuesta->assertJsonPath('cobro.empleados', 2);
        $respuesta->assertJsonPath('cobro.tiene_ecommerce', true);
        $respuesta->assertJsonPath('cobro.tiene_mercado_libre', true);
        $respuesta->assertJsonPath('cobro.tiene_tienda_nube', false);
        $this->assertArrayHasKey('payment_expired_at', $respuesta->json());

        $this->assertEquals(1, $this->columna_del_dueno('mensualidad_tiene_ecommerce'));
        $this->assertEquals(1, $this->columna_del_dueno('mensualidad_tiene_mercado_libre'));
        $this->assertEquals(0, $this->columna_del_dueno('mensualidad_tiene_tienda_nube'));
        $this->assertEquals(16000, $this->columna_del_dueno('total_mensualidad'));
    }

    /**
     * CA2: con el payload viejo (sólo los 6 campos) y sin marcas guardadas, el total sale del conteo vivo
     * (13000), las marcas siguen en null y el bloqueo no se toca.
     *
     * @return void
     */
    public function test_payload_viejo_cobra_por_conteo_vivo()
    {
        $respuesta = $this->putJson($this->ruta_update(), $this->payload_viejo());

        $respuesta->assertStatus(200);
        $respuesta->assertJsonPath('ok', true);
        $respuesta->assertJsonPath('total_mensualidad', 13000);
        $respuesta->assertJsonPath('bloqueo_aplicado', false);
        $respuesta->assertJsonPath('marcas_de_cobro_aplicadas', false);
        $respuesta->assertJsonPath('cobro.tiene_tienda_nube', true);

        $this->assertNull($this->columna_del_dueno('mensualidad_tiene_ecommerce'));
        $this->assertNull($this->columna_del_dueno('mensualidad_tiene_mercado_libre'));
        $this->assertNull($this->columna_del_dueno('mensualidad_tiene_tienda_nube'));
        $this->assertEquals(0, $this->columna_del_dueno('sistema_bloqueado'));
        $this->assertEquals(13000, $this->columna_del_dueno('total_mensualidad'));
    }

    /**
     * CA2: con marcas guardadas antes, un PUT viejo (sin marcas) recalcula respetándolas (16000), no vuelve al
     * conteo vivo.
     *
     * @return void
     */
    public function test_payload_viejo_respeta_marcas_guardadas()
    {
        $this->putJson($this->ruta_update(), array_merge($this->payload_viejo(), [
            'tiene_ecommerce'     => true,
            'tiene_mercado_libre' => true,
            'tiene_tienda_nube'   => false,
        ]))->assertStatus(200);

        $respuesta = $this->putJson($this->ruta_update(), $this->payload_viejo());

        $respuesta->assertStatus(200);
        $respuesta->assertJsonPath('total_mensualidad', 16000);
        $respuesta->assertJsonPath('marcas_de_cobro_aplicadas', true);
        $this->assertEquals(1, $this->columna_del_dueno('mensualidad_tiene_mercado_libre'));
    }

    /**
     * CA3: un PUT sin `payment_expired_at` ni precios conserva los guardados y contesta 200.
     *
     * @return void
     */
    public function test_fecha_y_precios_opcionales()
    {
        $respuesta = $this->putJson($this->ruta_update(), [
            'tiene_ecommerce' => true,
        ]);

        $respuesta->assertStatus(200);
        $respuesta->assertJsonPath('ok', true);
        // Conserva precios guardados: 10000 + 2*1000 + 3000 (eco por la marca) + 0 (ML por conteo) + 1000 (TN por conteo).
        $respuesta->assertJsonPath('total_mensualidad', 16000);

        $fresco = DB::table('users')->where('id', $this->dueno->id)->first();
        $this->assertEquals(10000, $fresco->precio_plan);
        $this->assertEquals(1000, $fresco->precio_por_cuenta);
        $this->assertEquals('2026-12-05', substr((string) $fresco->payment_expired_at, 0, 10));
    }

    /**
     * CA3: una fecha que no es fecha sigue siendo 422 con la forma de validación de Laravel.
     *
     * @return void
     */
    public function test_fecha_invalida_422()
    {
        $respuesta = $this->putJson($this->ruta_update(), array_merge($this->payload_viejo(), [
            'payment_expired_at' => 'abc',
        ]));

        $respuesta->assertStatus(422);
        $respuesta->assertJsonValidationErrors(['payment_expired_at']);
    }

    /**
     * CA4: `mensualidad-info` conserva las claves de hoy y suma `marcas_de_cobro` (null/null/null de entrada,
     * después los valores guardados), `sistema_bloqueado` y `version_contrato_mensualidad` 2.
     *
     * @return void
     */
    public function test_info_devuelve_marcas_y_bloqueo()
    {
        $ruta = '/api/admin-sync/mensualidad-info/' . $this->dueno->id;

        $inicial = $this->getJson($ruta);

        $inicial->assertStatus(200);
        $inicial->assertJsonPath('marcas_de_cobro.tiene_ecommerce', null);
        $inicial->assertJsonPath('marcas_de_cobro.tiene_mercado_libre', null);
        $inicial->assertJsonPath('marcas_de_cobro.tiene_tienda_nube', null);
        $inicial->assertJsonPath('sistema_bloqueado', false);
        $inicial->assertJsonPath('version_contrato_mensualidad', 2);

        // Las claves de hoy siguen.
        foreach (['user_id', 'company_name', 'payment_expired_at', 'precio_plan', 'precio_por_cuenta', 'precio_ecommerce',
                  'precio_mercado_libre', 'precio_tienda_nube', 'total_mensualidad', 'online', 'conteos',
                  'afip_information', 'operaciones_mes'] as $clave) {
            $this->assertArrayHasKey($clave, $inicial->json(), 'Falta la clave de siempre: ' . $clave);
        }

        $this->putJson($this->ruta_update(), array_merge($this->payload_viejo(), [
            'tiene_ecommerce'     => true,
            'tiene_mercado_libre' => false,
            'tiene_tienda_nube'   => true,
            'bloquear_sistema'    => true,
        ]))->assertStatus(200);

        $luego = $this->getJson($ruta);

        $luego->assertStatus(200);
        $luego->assertJsonPath('marcas_de_cobro.tiene_ecommerce', true);
        $luego->assertJsonPath('marcas_de_cobro.tiene_mercado_libre', false);
        $luego->assertJsonPath('marcas_de_cobro.tiene_tienda_nube', true);
        $luego->assertJsonPath('sistema_bloqueado', true);
    }
}
