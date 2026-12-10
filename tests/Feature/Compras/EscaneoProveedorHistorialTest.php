<?php

namespace Tests\Feature\Compras;

use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\Iva;
use App\Models\ProviderOrder;
use App\Models\ProviderOrderScan;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * Misión escaneo-proveedor-historial (CA1 a CA6): la revisión del escaneo de una compra deja
 * elegir, artículo por artículo, si pasa al proveedor de la compra, y el escaneo ya confirmado
 * se puede volver a ver (sólo lectura) con lo que se decidió.
 *
 * Datos comunes: proveedor A = el de la compra (PROVIDER_OTRO), proveedor B = el actual de los
 * artículos "de otro proveedor" (PROVIDER_BSAS, código 'ULTIMO-B').
 *
 * Cada test crea lo que usa. Los helpers chicos (producto, compra, escaneo, habilitar_escaneo)
 * están copiados de CodigosPorProveedorTest a propósito: no se acopla a otra clase de test.
 */
class EscaneoProveedorHistorialTest extends ComprasTestCase
{
    /** @var \App\Models\Provider Proveedor de la compra escaneada. */
    protected $proveedor_a;

    /** @var \App\Models\Provider Proveedor actual de los artículos de otro proveedor. */
    protected $proveedor_b;

    /**
     * Prepara proveedores y apaga integraciones externas.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Queue::fake();
        config(['services.deepseek.api_key' => null]);
        $this->proveedor_a = $this->proveedor(TestingFerreteriaSeeder::PROVIDER_OTRO);
        $this->proveedor_b = $this->proveedor(TestingFerreteriaSeeder::PROVIDER_BSAS);
    }

    /**
     * Artículo "de B": provider_id = B, código 'ULTIMO-B', costo 100, con su fila en article_provider.
     *
     * @param  string  $nombre
     * @return \App\Models\Article
     */
    protected function producto_de_b($nombre)
    {
        $article = Article::create([
            'name' => $nombre, 'status' => 'active', 'user_id' => auth()->id(),
            'provider_id' => $this->proveedor_b->id, 'provider_code' => 'ULTIMO-B',
            'cost' => 100, 'price' => 200, 'final_price' => 200,
            'iva_id' => $this->articulo(TestingFerreteriaSeeder::ARTICULO_CENTINELA)->iva_id,
        ]);
        $article->providers()->attach($this->proveedor_b->id, ['provider_code' => 'ULTIMO-B', 'cost' => 100]);
        return $article;
    }

    /**
     * Artículo ya del proveedor A (el de la compra).
     *
     * @param  string  $nombre
     * @return \App\Models\Article
     */
    protected function producto_de_a($nombre)
    {
        return Article::create([
            'name' => $nombre, 'status' => 'active', 'user_id' => auth()->id(),
            'provider_id' => $this->proveedor_a->id, 'provider_code' => 'CODIGO-A',
            'cost' => 100, 'price' => 200, 'final_price' => 200,
            'iva_id' => $this->articulo(TestingFerreteriaSeeder::ARTICULO_CENTINELA)->iva_id,
        ]);
    }

    /**
     * Compra del proveedor A que mueve stock y no actualiza precios.
     *
     * @return \App\Models\ProviderOrder
     */
    protected function compra()
    {
        return ProviderOrder::create([
            'num' => mt_rand(9000000, 9999999), 'provider_id' => $this->proveedor_a->id,
            'provider_order_status_id' => 1, 'modo_facturacion' => 'manual',
            'update_stock' => 1, 'update_prices' => 0, 'generate_current_acount' => 0,
            'precios_incluyen_iva' => false, 'moneda_id' => 1, 'user_id' => auth()->id(),
        ]);
    }

    /**
     * Escaneo `listo` y sin gestionar de una compra, con el resultado que se le pase.
     *
     * @param  \App\Models\ProviderOrder  $compra
     * @param  array                      $resultado
     * @return \App\Models\ProviderOrderScan
     */
    protected function escaneo($compra, $resultado = null)
    {
        return ProviderOrderScan::create([
            'uuid' => (string) Str::uuid(), 'user_id' => auth()->id(), 'auth_user_id' => auth()->id(),
            'provider_order_id' => $compra->id, 'estado' => 'listo', 'progreso' => 100,
            'resultado' => is_null($resultado) ? ['articulos' => [], 'avisos' => []] : $resultado,
        ]);
    }

    /**
     * Da al usuario de prueba la extensión del escaneo de facturas (mismo patrón que CodigosPorProveedorTest).
     *
     * @return void
     */
    protected function habilitar_escaneo()
    {
        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();
        if (!$extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Agentes de IA']);
        }
        auth()->user()->extencions()->syncWithoutDetaching([$extencion->id]);
        auth()->user()->load('extencions');
    }

    /**
     * Snapshot esperado de un proveedor dentro de `asentado`.
     *
     * @param  \App\Models\Provider  $proveedor
     * @param  string                $codigo
     * @return array
     */
    protected function snapshot($proveedor, $codigo)
    {
        return ['id' => $proveedor->id, 'nombre' => $proveedor->name, 'codigo' => $codigo];
    }

    /**
     * Arma y confirma el escaneo de CA3: (0) de B con la opción prendida, (1) de B con la opción
     * apagada y (2) artículo nuevo. El resultado original trae una factura leída por la IA.
     *
     * @return array  [scan, article_0, article_1]
     */
    protected function confirmar_tres_items()
    {
        $this->habilitar_escaneo();
        $article_0 = $this->producto_de_b('Escaneo prendido');
        $article_1 = $this->producto_de_b('Escaneo apagado');
        $iva_id = $article_0->iva_id;
        $scan = $this->escaneo($this->compra(), [
            'articulos' => [],
            'avisos' => [],
            'factura' => [
                'tipo_comprobante' => 'A', 'code' => '0003-00000012',
                'receptor_cuit' => '30712345678', 'es_factura_afip' => true,
            ],
        ]);

        $this->postJson('/api/provider-order-scan/' . $scan->uuid . '/confirmar', [
            'articulos' => [
                [
                    'article_id' => $article_0->id, 'update_provider' => true,
                    'codigo_proveedor' => 'ESCANEO-A', 'nombre' => $article_0->name,
                    'cantidad' => 2, 'costo_unitario' => 75, 'iva_id' => $iva_id,
                ],
                [
                    'article_id' => $article_1->id, 'update_provider' => false,
                    'codigo_proveedor' => 'APAGADO-A', 'nombre' => $article_1->name,
                    'cantidad' => 1, 'costo_unitario' => 60, 'iva_id' => $iva_id,
                ],
                [
                    'article_id' => null, 'crear_en_catalogo' => true,
                    'codigo_proveedor' => 'NUEVO-A', 'nombre' => 'Artículo creado al confirmar',
                    'cantidad' => 3, 'costo_unitario' => 10, 'iva_id' => $iva_id,
                ],
            ],
            'factura' => ['guardar' => false, 'code' => '0003-00000012', 'total' => 363],
        ])->assertOk();

        return [$scan->fresh(), $article_0, $article_1];
    }

    /**
     * CA1: el artículo que el usuario puso a mano (otro distinto del que halló la IA) y que es de
     * B pasa a A con la opción prendida y sigue en B con la opción apagada; X no se toca; el
     * código leído queda guardado para A en los dos casos; y el registro `asentado` dice qué pasó.
     *
     * @return void
     */
    public function test_articulo_reemplazado_a_mano_pasa_o_sigue_segun_la_opcion()
    {
        $this->habilitar_escaneo();

        foreach ([true, false] as $prendida) {
            $x = $this->producto_de_a('Hallado por la IA ' . (int) $prendida);
            $y = $this->producto_de_b('Reemplazado a mano ' . (int) $prendida);
            $stock_x = $x->fresh()->stock;
            $scan = $this->escaneo($this->compra(), ['articulos' => [[
                'fila' => 1, 'match' => ['estado' => 'encontrado', 'article_id' => $x->id],
            ]], 'avisos' => []]);

            $this->postJson('/api/provider-order-scan/' . $scan->uuid . '/confirmar', [
                'articulos' => [[
                    'article_id' => $y->id, 'update_provider' => $prendida,
                    'codigo_proveedor' => 'REEMPLAZO-A', 'nombre' => $y->name,
                    'cantidad' => 2, 'costo_unitario' => 75, 'iva_id' => $y->iva_id,
                ]],
            ])->assertOk();

            $dueno = $prendida ? $this->proveedor_a : $this->proveedor_b;
            $codigo = $prendida ? 'REEMPLAZO-A' : 'ULTIMO-B';
            $this->assertEquals($dueno->id, $y->fresh()->provider_id);
            $this->assertSame($codigo, $y->fresh()->provider_code);
            $this->assertEquals(2, $y->fresh()->stock);
            $this->assertEquals(100, $y->fresh()->cost);
            $this->assertDatabaseHas('article_provider', ['article_id' => $y->id, 'provider_id' => $this->proveedor_a->id, 'provider_code' => 'REEMPLAZO-A']);
            $this->assertDatabaseHas('article_provider', ['article_id' => $y->id, 'provider_id' => $this->proveedor_b->id, 'provider_code' => 'ULTIMO-B']);
            $this->assertEquals($this->proveedor_a->id, $x->fresh()->provider_id);
            $this->assertEquals($stock_x, $x->fresh()->stock);

            // El registro de lo asentado dice qué había antes y qué quedó (lo nuevo de la misión).
            $asentado = $scan->fresh()->resultado['articulos'][0]['asentado'] ?? null;
            $this->assertNotNull($asentado, 'Falta resultado.articulos.0.asentado en el escaneo confirmado.');
            $this->assertSame($y->id, $asentado['article_id']);
            $this->assertFalse($asentado['creado']);
            $this->assertSame($this->snapshot($this->proveedor_b, 'ULTIMO-B'), $asentado['proveedor_antes']);
            $this->assertSame($this->snapshot($dueno, $codigo), $asentado['proveedor_despues']);
        }
    }

    /**
     * CA2: la revisión pendiente trae el nombre del proveedor de la compra y, por coincidencia y
     * por candidato, el nombre y el código principal actuales del artículo (para el "Hoy:").
     *
     * @return void
     */
    public function test_revision_trae_nombre_y_codigo_actual_del_proveedor()
    {
        $this->habilitar_escaneo();
        $article = $this->producto_de_b('Para mostrar el Hoy');
        $scan = $this->escaneo($this->compra(), ['articulos' => [[
            'match' => ['article_id' => $article->id, 'candidatos' => [['article_id' => $article->id]]],
        ]], 'avisos' => []]);

        $this->getJson('/api/provider-order-scan/' . $scan->uuid)->assertOk()
            ->assertJsonPath('provider_id', $this->proveedor_a->id)
            ->assertJsonPath('provider_name', $this->proveedor_a->name)
            ->assertJsonPath('resultado.articulos.0.match.provider_id', $this->proveedor_b->id)
            ->assertJsonPath('resultado.articulos.0.match.provider_name', $this->proveedor_b->name)
            ->assertJsonPath('resultado.articulos.0.match.codigo_principal', 'ULTIMO-B')
            ->assertJsonPath('resultado.articulos.0.match.candidatos.0.provider_name', $this->proveedor_b->name)
            ->assertJsonPath('resultado.articulos.0.match.candidatos.0.codigo_principal', 'ULTIMO-B');
    }

    /**
     * CA3: al confirmar queda guardado, por ítem, el proveedor y código de antes y de después (o
     * null en el creado), la factura original leída por la IA aparte, y se conserva la forma que
     * ya leen otros (articulos[i].article_id / update_provider y factura tal como se envió).
     *
     * @return void
     */
    public function test_confirmar_registra_proveedor_antes_y_despues_y_la_factura_leida()
    {
        list($scan, $article_0, $article_1) = $this->confirmar_tres_items();
        $resultado = $scan->resultado;

        $this->assertSame($article_0->id, $resultado['articulos'][0]['article_id']);
        $this->assertTrue($resultado['articulos'][0]['update_provider']);
        $this->assertSame('0003-00000012', $resultado['factura']['code']);
        $this->assertArrayNotHasKey('tipo_comprobante', $resultado['factura']);

        $this->assertArrayHasKey('factura_leida', $resultado, 'Falta resultado.factura_leida (la factura que leyó la IA).');
        $this->assertSame('A', $resultado['factura_leida']['tipo_comprobante']);

        $asentado_0 = $resultado['articulos'][0]['asentado'] ?? null;
        $this->assertNotNull($asentado_0, 'Falta resultado.articulos.0.asentado.');
        $this->assertSame($article_0->id, $asentado_0['article_id']);
        $this->assertFalse($asentado_0['creado']);
        $this->assertSame($this->snapshot($this->proveedor_b, 'ULTIMO-B'), $asentado_0['proveedor_antes']);
        $this->assertSame($this->snapshot($this->proveedor_a, 'ESCANEO-A'), $asentado_0['proveedor_despues']);

        $asentado_1 = $resultado['articulos'][1]['asentado'] ?? null;
        $this->assertNotNull($asentado_1, 'Falta resultado.articulos.1.asentado.');
        $this->assertSame($this->snapshot($this->proveedor_b, 'ULTIMO-B'), $asentado_1['proveedor_antes']);
        $this->assertSame($this->snapshot($this->proveedor_b, 'ULTIMO-B'), $asentado_1['proveedor_despues']);

        $creado = Article::where('user_id', auth()->id())->where('name', 'Artículo creado al confirmar')->first();
        $this->assertNotNull($creado);
        $asentado_2 = $resultado['articulos'][2]['asentado'] ?? null;
        $this->assertNotNull($asentado_2, 'Falta resultado.articulos.2.asentado.');
        $this->assertSame($creado->id, $asentado_2['article_id']);
        $this->assertTrue($asentado_2['creado']);
        $this->assertNull($asentado_2['proveedor_antes']);
        $this->assertSame($this->snapshot($this->proveedor_a, 'NUEVO-A'), $asentado_2['proveedor_despues']);
    }

    /**
     * CA4: ver un escaneo recién confirmado devuelve la forma de la revisión (fila, incluir, match
     * con id y nombre, factura mezclada) más la decisión de proveedor por fila y el resumen.
     *
     * @return void
     */
    public function test_ver_un_escaneo_confirmado_devuelve_la_forma_de_la_revision_con_la_decision()
    {
        list($scan, $article_0, $article_1) = $this->confirmar_tres_items();
        $creado = Article::where('user_id', auth()->id())->where('name', 'Artículo creado al confirmar')->first();

        $this->getJson('/api/provider-order-scan/' . $scan->uuid)->assertOk()
            ->assertJsonPath('provider_name', $this->proveedor_a->name)
            ->assertJsonPath('aplicado.articulos_agregados', 3)
            ->assertJsonPath('aplicado.articulos_creados', 1)
            ->assertJsonPath('resultado.articulos.0.fila', 1)
            ->assertJsonPath('resultado.articulos.0.incluir', true)
            ->assertJsonPath('resultado.articulos.0.match.article_id', $article_0->id)
            ->assertJsonPath('resultado.articulos.0.match.nombre_en_catalogo', $article_0->name)
            ->assertJsonPath('resultado.articulos.0.decision_proveedor.estado', 'paso')
            ->assertJsonPath('resultado.articulos.0.decision_proveedor.despues.codigo', 'ESCANEO-A')
            ->assertJsonPath('resultado.articulos.1.decision_proveedor.estado', 'siguio')
            ->assertJsonPath('resultado.articulos.1.decision_proveedor.antes.nombre', $this->proveedor_b->name)
            ->assertJsonPath('resultado.articulos.2.match.article_id', $creado->id)
            ->assertJsonPath('resultado.articulos.2.match.criterio', 'creado')
            ->assertJsonPath('resultado.articulos.2.decision_proveedor', null)
            ->assertJsonPath('resultado.factura.tipo_comprobante', 'A')
            ->assertJsonPath('resultado.factura.code', '0003-00000012');
    }

    /**
     * CA5: un escaneo confirmado antes de esta versión (sin `asentado`) se ve igual: la decisión
     * sale del `update_provider` del ítem y la factura se normaliza (importe y porcentaje del IVA).
     *
     * @return void
     */
    public function test_ver_un_escaneo_confirmado_antes_de_esta_version()
    {
        $this->habilitar_escaneo();
        $y = $this->producto_de_b('Confirmado viejo Y');
        $z = $this->producto_de_b('Confirmado viejo Z');
        $w = $this->producto_de_b('Confirmado viejo W');
        $iva = Iva::where('percentage', 21)->first();
        $this->assertNotNull($iva, 'El fixture no tiene la alícuota del 21%.');

        $scan = $this->escaneo($this->compra(), [
            'articulos' => [
                ['article_id' => $y->id, 'update_provider' => true, 'nombre' => 'Y', 'cantidad' => 1, 'costo_unitario' => 10, 'codigo_proveedor' => 'Y-A'],
                ['article_id' => $z->id, 'update_provider' => false, 'nombre' => 'Z', 'cantidad' => 1, 'costo_unitario' => 10, 'codigo_proveedor' => 'Z-A'],
                ['article_id' => $w->id, 'nombre' => 'W', 'cantidad' => 1, 'costo_unitario' => 10, 'codigo_proveedor' => 'W-A'],
            ],
            'factura' => [
                'code' => '0003-00000012', 'total' => 121,
                'ivas' => [['iva_id' => $iva->id, 'neto' => 100, 'iva_importe' => 21]],
            ],
        ]);
        $scan->update([
            'gestionado_at' => now(), 'resultado_gestion' => 'confirmado',
            'aplicado' => ['articulos_agregados' => 3, 'articulos_creados' => 0, 'articulos_omitidos' => 0, 'factura_guardada' => 'no', 'factura_motivo' => null],
        ]);

        $this->getJson('/api/provider-order-scan/' . $scan->uuid)->assertOk()
            ->assertJsonPath('resultado.articulos.0.match.article_id', $y->id)
            ->assertJsonPath('resultado.articulos.0.match.nombre_en_catalogo', $y->name)
            ->assertJsonPath('resultado.articulos.0.decision_proveedor.estado', 'paso')
            ->assertJsonPath('resultado.articulos.0.decision_proveedor.antes', null)
            ->assertJsonPath('resultado.articulos.0.decision_proveedor.despues', null)
            ->assertJsonPath('resultado.articulos.1.match.article_id', $z->id)
            ->assertJsonPath('resultado.articulos.1.match.nombre_en_catalogo', $z->name)
            ->assertJsonPath('resultado.articulos.1.decision_proveedor.estado', 'siguio')
            ->assertJsonPath('resultado.articulos.1.decision_proveedor.antes', null)
            ->assertJsonPath('resultado.articulos.2.match.article_id', $w->id)
            ->assertJsonPath('resultado.articulos.2.match.nombre_en_catalogo', $w->name)
            ->assertJsonPath('resultado.articulos.2.decision_proveedor', null)
            ->assertJsonPath('resultado.factura.ivas.0.importe', 21)
            ->assertJsonPath('resultado.factura.ivas.0.porcentaje', $iva->percentage);
    }

    /**
     * CA6: mirar un confirmado no modifica nada (ni el escaneo ni los artículos), un segundo
     * confirmar sigue en 409 y un escaneo de otro comercio da 404. Los GET además tienen que
     * devolver la vista nueva (decision_proveedor): si no, el "no modifica" no probaría nada.
     *
     * @return void
     */
    public function test_ver_un_confirmado_no_modifica_nada_y_respeta_el_comercio()
    {
        list($scan, $article_0, $article_1) = $this->confirmar_tres_items();
        $url = '/api/provider-order-scan/' . $scan->uuid;

        $escaneo_antes = ProviderOrderScan::find($scan->id)->getAttributes();
        $articulos_antes = [];
        foreach ([$article_0, $article_1] as $article) {
            $fila = Article::find($article->id);
            $articulos_antes[$article->id] = [$fila->provider_id, $fila->provider_code, $fila->stock, $fila->cost];
        }

        for ($vez = 0; $vez < 2; $vez++) {
            $this->getJson($url)->assertOk()
                ->assertJsonPath('resultado.articulos.0.decision_proveedor.estado', 'paso');
        }

        $escaneo_despues = ProviderOrderScan::find($scan->id)->getAttributes();
        foreach (['visto_at', 'gestionado_at', 'resultado_gestion', 'aplicado', 'resultado'] as $campo) {
            $this->assertSame($escaneo_antes[$campo], $escaneo_despues[$campo], 'Mirar el escaneo cambió ' . $campo);
        }
        foreach ([$article_0, $article_1] as $article) {
            $fila = Article::find($article->id);
            $this->assertEquals($articulos_antes[$article->id], [$fila->provider_id, $fila->provider_code, $fila->stock, $fila->cost]);
        }

        $this->postJson($url . '/confirmar', ['articulos' => []])->assertStatus(409);

        $ajeno = User::create([
            'name' => 'Otro comercio historial', 'email' => 'historial-otro-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);
        $scan_ajeno = ProviderOrderScan::create([
            'uuid' => (string) Str::uuid(), 'user_id' => $ajeno->id, 'auth_user_id' => $ajeno->id,
            'provider_order_id' => $scan->provider_order_id, 'estado' => 'listo', 'progreso' => 100,
            'gestionado_at' => now(), 'resultado_gestion' => 'confirmado',
            'resultado' => ['articulos' => [], 'factura' => []],
        ]);
        $this->getJson('/api/provider-order-scan/' . $scan_ajeno->uuid)->assertStatus(404);
    }
}
