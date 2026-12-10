<?php

namespace Tests\Feature\Vender;

use App\Http\Controllers\Helpers\sale\GuardadaOfflineEsquemaHelper;
use App\Http\Controllers\Helpers\sale\OfflineUuidEsquemaHelper;
use App\Models\Sale;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Stock\AuditoriaStockTestCase;

/**
 * Misión ventas-offline-ante-errores (10/12/2026): la venta que se subió desde el equipo (modo
 * offline) queda MARCADA en el servidor para que Ventas la muestre con un badge.
 *
 * QUÉ FIJA (criterios CA12 a CA14 del plan):
 *  - POST `api/sale` con `offline_uuid` + `venta_offline` → 201, `sales.guardada_offline = 1`,
 *    `sincronizada_offline_at` ≈ ahora y `model.guardada_offline === true` en el JSON;
 *  - POST online (uuid sin `venta_offline`), o `venta_offline` sin uuid → la marca queda en 0;
 *  - reintento con el mismo uuid → misma venta, una fila, `venta_ya_existia === true` y la hora de
 *    la marca no cambia; una venta creada online y subida después con el mismo uuid NO se marca;
 *  - alta normal sin uuid → el JSON NO trae `venta_ya_existia` (clave nueva y opcional);
 *  - el listado de ventas por fecha trae `guardada_offline` true/false;
 *  - `GuardadaOfflineEsquemaHelper` omite las claves si la base todavía no las tiene (ventana del
 *    deploy: los archivos suben antes de migrar) y la migración es re-ejecutable.
 *
 * Mismo fixture y mismo `payload()`/`uuid()` que `Venta_offline_idempotente_Test`.
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados ni union types.
 */
class Venta_guardada_offline_marca_Test extends AuditoriaStockTestCase
{
    /** @var float Precio del renglón. */
    const PRECIO = 150;

    /** @var int Cantidad del renglón. */
    const CANTIDAD = 3;

    /** @var int Stock inicial del artículo propio. */
    const STOCK_INICIAL = 20;

    protected function setUp(): void
    {
        parent::setUp();

        OfflineUuidEsquemaHelper::olvidar();

        $this->assertTrue(
            Schema::hasColumn('sales', 'offline_uuid'),
            'La base de testing no tiene sales.offline_uuid: correr la migración 2026_10_23_100000 contra la base del slot.'
        );

        $this->assertTrue(
            Schema::hasColumn('sales', 'guardada_offline') && Schema::hasColumn('sales', 'sincronizada_offline_at'),
            'La base de testing no tiene sales.guardada_offline / sincronizada_offline_at: correr la migración 2026_12_17_100000 contra la base del slot.'
        );

        $this->olvidar_memo_de_guardada_offline();
    }

    protected function tearDown(): void
    {
        OfflineUuidEsquemaHelper::olvidar();

        $this->olvidar_memo_de_guardada_offline();

        parent::tearDown();
    }

    /**
     * Borra el memo del helper nuevo sin depender de que la clase exista (así setUp/tearDown no
     * rompen por otra razón que la que el test quiere mostrar).
     *
     * @return void
     */
    protected function olvidar_memo_de_guardada_offline()
    {
        if (class_exists(GuardadaOfflineEsquemaHelper::class)) {
            GuardadaOfflineEsquemaHelper::olvidar();
        }
    }

    /**
     * Un uuid nuevo por llamada, con la forma de `crypto.randomUUID()`.
     *
     * @return string
     */
    protected function uuid()
    {
        $hex = bin2hex(random_bytes(16));

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }

    /**
     * Payload de VENDER con un renglón del artículo y las claves extra que pida el test.
     *
     * @param  \App\Models\Article  $articulo
     * @param  array                $extra
     * @return array
     */
    protected function payload($articulo, $extra = [])
    {
        return $this->payload_venta([
            ['article' => $articulo, 'amount' => self::CANTIDAD, 'price' => self::PRECIO],
        ], $extra);
    }

    /**
     * Cantidad de ventas (borradas incluidas) que tienen el artículo.
     *
     * @param  \App\Models\Article  $articulo
     * @return int
     */
    protected function ventas_del_articulo($articulo)
    {
        return DB::table('article_sale')->where('article_id', $articulo->id)->distinct()->count('sale_id');
    }

    /**
     * CA12 a: la subida de una venta offline (uuid + venta_offline) queda marcada.
     *
     * @test
     */
    public function la_subida_offline_queda_marcada_con_su_hora()
    {
        $articulo = $this->crear_articulo('zz Marca offline sube', ['stock' => self::STOCK_INICIAL]);

        $antes = Carbon::now()->subSeconds(5);

        $respuesta = $this->postJson('api/sale', $this->payload($articulo, ['offline_uuid' => $this->uuid(), 'venta_offline' => 1]))
                          ->assertStatus(201);

        $despues = Carbon::now()->addSeconds(5);

        $id = $respuesta->json('model.id');

        $fila = DB::table('sales')->where('id', $id)->first();

        $this->assertEquals(1, $fila->guardada_offline, 'La venta subida desde el equipo tenía que quedar con guardada_offline = 1.');
        $this->assertNotNull($fila->sincronizada_offline_at, 'Tenía que guardarse la hora en que subió.');
        $this->assertTrue(
            Carbon::parse($fila->sincronizada_offline_at)->between($antes, $despues),
            'sincronizada_offline_at tenía que ser ahora (±5 s) y es '.$fila->sincronizada_offline_at.'.'
        );
        $this->assertSame(true, $respuesta->json('model.guardada_offline'), 'El JSON del alta tenía que traer guardada_offline === true.');
        $this->assertNull($respuesta->json('venta_ya_existia'), 'Un alta nueva no trae venta_ya_existia.');
    }

    /**
     * CA12 b y c: el POST online (uuid sin venta_offline) y venta_offline sin uuid NO se marcan.
     *
     * @test
     */
    public function el_post_online_y_venta_offline_sin_uuid_no_se_marcan()
    {
        $articulo = $this->crear_articulo('zz Marca offline online', ['stock' => self::STOCK_INICIAL]);

        $online = $this->postJson('api/sale', $this->payload($articulo, ['offline_uuid' => $this->uuid()]))->assertStatus(201);

        $fila = DB::table('sales')->where('id', $online->json('model.id'))->first();

        $this->assertEquals(0, $fila->guardada_offline, 'El POST online con uuid no es una venta guardada en el equipo.');
        $this->assertNull($fila->sincronizada_offline_at);
        $this->assertSame(false, $online->json('model.guardada_offline'));

        // Total distinto para que la guarda de 5 segundos no la confunda con la anterior.
        $sin_uuid = $this->postJson('api/sale', $this->payload($articulo, ['venta_offline' => 1, 'total' => self::PRECIO * self::CANTIDAD + 1]))->assertStatus(201);

        $fila = DB::table('sales')->where('id', $sin_uuid->json('model.id'))->first();

        $this->assertEquals(0, $fila->guardada_offline, 'Sin uuid no hay forma de reconocer la venta: no se marca.');
        $this->assertNull($fila->sincronizada_offline_at);
    }

    /**
     * CA12 d: el reintento con el mismo uuid devuelve la misma venta, avisa `venta_ya_existia` y
     * no cambia la hora de la marca.
     *
     * @test
     */
    public function el_reintento_devuelve_la_misma_venta_con_venta_ya_existia_y_no_pisa_la_marca()
    {
        $articulo = $this->crear_articulo('zz Marca offline reintento', ['stock' => self::STOCK_INICIAL]);

        $payload = $this->payload($articulo, ['offline_uuid' => $this->uuid(), 'venta_offline' => 1]);

        $primera = $this->postJson('api/sale', $payload)->assertStatus(201);

        $id = $primera->json('model.id');

        $hora = DB::table('sales')->where('id', $id)->value('sincronizada_offline_at');

        $this->assertNotNull($hora);

        $segunda = $this->postJson('api/sale', $payload)->assertStatus(201);

        $this->assertEquals($id, $segunda->json('model.id'), 'El reintento tenía que devolver la misma venta.');
        $this->assertSame(true, $segunda->json('venta_ya_existia'), 'El reintento tenía que avisar venta_ya_existia === true.');
        $this->assertEquals(1, $this->ventas_del_articulo($articulo), 'Una sola fila.');
        $this->assertEquals($hora, DB::table('sales')->where('id', $id)->value('sincronizada_offline_at'), 'La hora de la marca no puede cambiar en el reintento.');
        $this->assertEquals(1, DB::table('sales')->where('id', $id)->value('guardada_offline'));
    }

    /**
     * CA12 e: una venta que el POST online ya había creado (la respuesta se cortó) y que el equipo
     * sube después con el mismo uuid: misma venta, `venta_ya_existia`, y la marca sigue en 0.
     *
     * @test
     */
    public function una_venta_creada_online_y_subida_despues_no_se_marca()
    {
        $articulo = $this->crear_articulo('zz Marca offline creada online', ['stock' => self::STOCK_INICIAL]);

        $uuid = $this->uuid();

        $id = $this->postJson('api/sale', $this->payload($articulo, ['offline_uuid' => $uuid]))->assertStatus(201)->json('model.id');

        $subida = $this->postJson('api/sale', $this->payload($articulo, ['offline_uuid' => $uuid, 'venta_offline' => 1]))->assertStatus(201);

        $this->assertEquals($id, $subida->json('model.id'));
        $this->assertSame(true, $subida->json('venta_ya_existia'));
        $this->assertEquals(0, DB::table('sales')->where('id', $id)->value('guardada_offline'), 'La venta la guardó el servidor en su momento: no se marca como offline.');
        $this->assertNull(DB::table('sales')->where('id', $id)->value('sincronizada_offline_at'));
        $this->assertEquals(1, $this->ventas_del_articulo($articulo));
    }

    /**
     * CA12 f: un alta normal sin uuid no trae la clave `venta_ya_existia`.
     *
     * @test
     */
    public function un_alta_normal_no_trae_venta_ya_existia()
    {
        $articulo = $this->crear_articulo('zz Marca offline alta normal', ['stock' => self::STOCK_INICIAL]);

        $respuesta = $this->postJson('api/sale', $this->payload($articulo))->assertStatus(201);

        $this->assertArrayNotHasKey('venta_ya_existia', $respuesta->json(), 'La clave nueva sólo aparece cuando la venta ya existía.');
        $this->assertSame(false, $respuesta->json('model.guardada_offline'), 'El modelo siempre trae guardada_offline (false si no es offline).');
    }

    /**
     * CA13: el listado de ventas por fecha trae `guardada_offline` true en la offline y false en la online.
     *
     * @test
     */
    public function el_listado_de_ventas_devuelve_la_marca()
    {
        $articulo = $this->crear_articulo('zz Marca offline listado', ['stock' => self::STOCK_INICIAL]);

        $id_offline = $this->postJson('api/sale', $this->payload($articulo, ['offline_uuid' => $this->uuid(), 'venta_offline' => 1]))
                           ->assertStatus(201)->json('model.id');

        // Total distinto para que la guarda de 5 segundos no frene la venta online.
        $id_online = $this->postJson('api/sale', $this->payload($articulo, ['total' => self::PRECIO * self::CANTIDAD + 1]))
                          ->assertStatus(201)->json('model.id');

        $dia = Carbon::now(config('app.timezone'))->format('Y-m-d');

        $listado = $this->getJson('api/sale/from-date/ventas/'.$dia.'?per_page=25')->assertStatus(200);

        $por_id = [];

        foreach ($listado->json('models.data') as $venta) {
            $por_id[$venta['id']] = $venta;
        }

        $this->assertArrayHasKey($id_offline, $por_id, 'La venta offline tenía que estar en el listado del día.');
        $this->assertArrayHasKey($id_online, $por_id, 'La venta online tenía que estar en el listado del día.');
        $this->assertSame(true, $por_id[$id_offline]['guardada_offline'], 'El listado tenía que traer guardada_offline true en la offline.');
        $this->assertSame(false, $por_id[$id_online]['guardada_offline'], 'El listado tenía que traer guardada_offline false en la online.');
    }

    /**
     * CA14 (guarda de esquema): sin las columnas el payload no cambia; con ellas se agregan las dos
     * claves en una subida offline; y `olvidar()` vuelve el memo a null.
     *
     * @test
     */
    public function sin_columnas_el_payload_no_cambia()
    {
        $this->assertTrue(class_exists(GuardadaOfflineEsquemaHelper::class), 'Falta la clase GuardadaOfflineEsquemaHelper.');

        $subida = Request::create('api/sale', 'POST', ['offline_uuid' => $this->uuid(), 'venta_offline' => 1]);

        $memo = new \ReflectionProperty(GuardadaOfflineEsquemaHelper::class, 'existe');
        $memo->setAccessible(true);

        // Sin columnas: el payload vuelve exactamente igual (la base del deploy a medias).
        $memo->setValue(null, false);

        $this->assertSame(['num' => 1], GuardadaOfflineEsquemaHelper::agregar_al_payload(['num' => 1], $subida));

        // Con columnas: una subida offline agrega las dos claves.
        $memo->setValue(null, true);

        $con = GuardadaOfflineEsquemaHelper::agregar_al_payload(['num' => 1], $subida);

        $this->assertEquals(1, $con['guardada_offline']);
        $this->assertArrayHasKey('sincronizada_offline_at', $con);
        $this->assertNotNull($con['sincronizada_offline_at']);

        // Con columnas pero un POST online (sin venta_offline): no agrega nada.
        $online = Request::create('api/sale', 'POST', ['offline_uuid' => $this->uuid()]);

        $this->assertSame(['num' => 1], GuardadaOfflineEsquemaHelper::agregar_al_payload(['num' => 1], $online));

        // olvidar() deja el memo en null.
        GuardadaOfflineEsquemaHelper::olvidar();

        $this->assertNull($memo->getValue());
    }

    /**
     * CA14 (migración): `up()` se puede correr dos veces sobre la base ya migrada sin error y no
     * duplica ni pierde columnas.
     *
     * @test
     */
    public function la_migracion_es_reejecutable()
    {
        $archivos = glob(base_path('database/migrations/*_add_guardada_offline_to_sales_table.php'));

        $this->assertCount(1, $archivos, 'Tiene que existir la migración add_guardada_offline_to_sales_table.');

        require_once $archivos[0];

        $migracion = new \AddGuardadaOfflineToSalesTable();

        $migracion->up();
        $migracion->up();

        $this->assertTrue(Schema::hasColumn('sales', 'guardada_offline'));
        $this->assertTrue(Schema::hasColumn('sales', 'sincronizada_offline_at'));
    }
}
