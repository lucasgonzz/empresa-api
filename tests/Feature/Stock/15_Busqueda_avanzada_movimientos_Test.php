<?php

namespace Tests\Feature\Stock;

use App\Http\Controllers\Stock\SetStockPorDeposito;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/**
 * Búsqueda avanzada en el historial de movimientos de stock de un artículo (misión
 * filtros-movimientos-stock, 15/12/2026).
 *
 * El endpoint `GET api/stock-movement/{article_id}/{ultimos_movimientos}/{concepto_id}` acepta por
 * query string filtros opcionales (sucursal, fechas, cantidad con signo, stock resultante global o
 * en un depósito) que se combinan con AND; el límite "últimos N" se aplica DESPUÉS de filtrar.
 *
 * Fixture (CA1-CA9): artículo propio con dos sucursales y seis movimientos con `created_at`
 * explícito (ids crecientes m1..m6) más un movimiento de OTRO artículo que nunca debe aparecer.
 * Cada test asierta la lista exacta de ids en orden (id DESC).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados,
 * union types, promoción de constructor, readonly, enum ni #[...].
 */
class Busqueda_avanzada_movimientos_Test extends AuditoriaStockTestCase
{
    /**
     * Artículo del fixture común.
     *
     * @var \App\Models\Article
     */
    protected $articulo;

    /**
     * Sucursales S1 y S2 del fixture.
     *
     * @var \App\Models\Address
     */
    protected $s1;
    protected $s2;

    /**
     * Ids de los movimientos m1..m6 indexados por nombre ('m1'...'m6'), y el del otro artículo.
     *
     * @var array
     */
    protected $m = [];

    /**
     * Arma el fixture común antes de cada test.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->articulo = $this->crear_articulo('zz Busqueda avanzada A');
        $this->s1 = $this->sucursal();
        $this->s2 = $this->segunda_sucursal();

        $ingreso = $this->concepto_id('Ingreso manual');
        $venta = $this->concepto_id('Venta');
        $traslado = $this->concepto_id('Mov entre depositos');

        $s1 = $this->s1->id;
        $s2 = $this->s2->id;

        $this->m['m1'] = $this->movimiento($this->articulo->id, '2026-11-01 10:00:00', $ingreso, 20, null, $s1, 20,
            [$this->renglon($s1, 0, 20)]);
        $this->m['m2'] = $this->movimiento($this->articulo->id, '2026-11-05 23:59:59', $ingreso, 5, null, $s2, 25,
            [$this->renglon($s1, 20, 20), $this->renglon($s2, 0, 5)]);
        $this->m['m3'] = $this->movimiento($this->articulo->id, '2026-11-06 00:00:00', $venta, -3, $s1, null, 22,
            [$this->renglon($s1, 20, 17), $this->renglon($s2, 5, 5)]);
        $this->m['m4'] = $this->movimiento($this->articulo->id, '2026-11-10 12:00:00', $traslado, 4, $s1, $s2, 22,
            [$this->renglon($s1, 17, 13), $this->renglon($s2, 5, 9)]);
        // m5 simula un dato viejo: sin foto de depósitos.
        $this->m['m5'] = $this->movimiento($this->articulo->id, '2026-11-12 09:00:00', $venta, -10, $s2, null, 12, null);
        $this->m['m6'] = $this->movimiento($this->articulo->id, '2026-11-15 18:00:00', $venta, -1.5, $s1, null, 10.5,
            [$this->renglon($s1, 13, 11.5), $this->renglon($s2, 9, 9)]);

        // Movimiento de OTRO artículo con S1: nunca debe aparecer.
        $otro = $this->crear_articulo('zz Busqueda avanzada otro');
        $this->m['otro'] = $this->movimiento($otro->id, '2026-11-08 10:00:00', $ingreso, 7, null, $s1, 7,
            [$this->renglon($s1, 0, 7)]);
    }

    /**
     * Renglón de la foto `articulo` de stock_por_deposito.
     *
     * @param int $address_id
     * @param float $anterior
     * @param float $resultante
     * @return array
     */
    protected function renglon($address_id, $anterior, $resultante)
    {
        return [
            'address_id' => (int) $address_id,
            'deposito'   => 'zz',
            'anterior'   => $anterior,
            'resultante' => $resultante,
        ];
    }

    /**
     * Inserta un movimiento con fecha explícita y devuelve su id.
     *
     * @param int $article_id
     * @param string $created_at
     * @param int $concepto_id
     * @param float $amount
     * @param int|null $from
     * @param int|null $to
     * @param float $stock_resultante
     * @param array|null $articulo_foto  Renglones del bloque `articulo` o null (sin foto).
     * @return int
     */
    protected function movimiento($article_id, $created_at, $concepto_id, $amount, $from, $to, $stock_resultante, $articulo_foto)
    {
        $movimiento = StockMovement::create([
            'article_id'                 => $article_id,
            'concepto_stock_movement_id' => $concepto_id,
            'amount'                     => $amount,
            'from_address_id'            => $from,
            'to_address_id'              => $to,
            'stock_resultante'           => $stock_resultante,
            'stock_por_deposito'         => is_null($articulo_foto) ? null : ['articulo' => $articulo_foto, 'variante' => []],
            'created_at'                 => $created_at,
            'updated_at'                 => $created_at,
        ]);

        return (int) $movimiento->id;
    }

    /**
     * Pide el historial y devuelve los ids en el orden de la respuesta.
     *
     * @param int $article_id
     * @param int $ultimos
     * @param int $concepto_id
     * @param array $query
     * @return array
     */
    protected function ids($article_id, $ultimos, $concepto_id, $query)
    {
        $url = 'api/stock-movement/'.$article_id.'/'.$ultimos.'/'.$concepto_id;

        if (count($query) > 0) {
            $url .= '?'.http_build_query($query);
        }

        $respuesta = $this->getJson($url);
        $respuesta->assertStatus(200);

        $ids = [];
        foreach ($respuesta->json('models') as $modelo) {
            $ids[] = (int) $modelo['id'];
        }

        return $ids;
    }

    /**
     * Ids esperados a partir de nombres 'm6','m5'... en ese orden.
     *
     * @param array $nombres
     * @return array
     */
    protected function esperados($nombres)
    {
        $ids = [];
        foreach ($nombres as $nombre) {
            $ids[] = $this->m[$nombre];
        }

        return $ids;
    }

    /**
     * Atajo: historial del artículo del fixture con N=10 y sin concepto.
     *
     * @param array $query
     * @return array
     */
    protected function buscar($query)
    {
        return $this->ids($this->articulo->id, 10, 0, $query);
    }

    /** CA1: sin query sigue igual (orden, límite, concepto y relaciones). */
    public function test_ca1_compatibilidad_sin_filtros()
    {
        $this->assertSame($this->esperados(['m6', 'm5', 'm4', 'm3', 'm2', 'm1']), $this->buscar([]));
        $this->assertSame($this->esperados(['m6', 'm5']), $this->ids($this->articulo->id, 2, 0, []));
        $this->assertSame(
            $this->esperados(['m6', 'm5', 'm3']),
            $this->ids($this->articulo->id, 10, $this->concepto_id('Venta'), [])
        );

        $modelos = $this->getJson('api/stock-movement/'.$this->articulo->id.'/10/0')->json('models');
        foreach ($modelos as $modelo) {
            $this->assertArrayHasKey('article_variant', $modelo);
            $this->assertArrayHasKey('sale', $modelo);
        }
    }

    /** CA2: sucursal = origen o destino. */
    public function test_ca2_filtro_por_sucursal()
    {
        $this->assertSame($this->esperados(['m6', 'm4', 'm3', 'm1']), $this->buscar(['address_id' => $this->s1->id]));
        $this->assertSame($this->esperados(['m5', 'm4', 'm2']), $this->buscar(['address_id' => $this->s2->id]));
    }

    /** CA3: fechas inclusivas por día completo. */
    public function test_ca3_filtro_por_fechas()
    {
        $this->assertSame(
            $this->esperados(['m4', 'm3', 'm2']),
            $this->buscar(['fecha_desde' => '2026-11-05', 'fecha_hasta' => '2026-11-10'])
        );
        $this->assertSame($this->esperados(['m2', 'm1']), $this->buscar(['fecha_hasta' => '2026-11-05']));
        $this->assertSame($this->esperados(['m6', 'm5']), $this->buscar(['fecha_desde' => '2026-11-12']));
    }

    /** CA4: cantidad con signo, incluido decimal. */
    public function test_ca4_filtro_por_cantidad_con_signo()
    {
        $this->assertSame($this->esperados(['m4', 'm2', 'm1']), $this->buscar(['cantidad_min' => '4']));
        $this->assertSame($this->esperados(['m5', 'm3']), $this->buscar(['cantidad_max' => '-3']));
        $this->assertSame(
            $this->esperados(['m6', 'm4', 'm3', 'm2']),
            $this->buscar(['cantidad_min' => '-3', 'cantidad_max' => '5'])
        );
        $this->assertSame($this->esperados(['m6']), $this->buscar(['cantidad_max' => '-1.5', 'cantidad_min' => '-1.5']));
    }

    /** CA5: stock resultante global. */
    public function test_ca5_filtro_por_resultante_global()
    {
        $this->assertSame($this->esperados(['m4', 'm3', 'm2']), $this->buscar(['stock_resultante_min' => '22']));
        $this->assertSame($this->esperados(['m6', 'm5']), $this->buscar(['stock_resultante_max' => '12']));
        $this->assertSame(
            $this->esperados(['m6', 'm5']),
            $this->buscar(['stock_resultante_max' => '12', 'stock_resultante_en' => 'global'])
        );
    }

    /** CA6: stock resultante en el depósito elegido (bloque `articulo` de la foto). */
    public function test_ca6_filtro_por_resultante_en_deposito()
    {
        $this->assertSame($this->esperados(['m6', 'm4']), $this->buscar([
            'address_id' => $this->s1->id, 'stock_resultante_en' => 'deposito', 'stock_resultante_max' => '13',
        ]));
        $this->assertSame($this->esperados(['m4']), $this->buscar([
            'address_id' => $this->s2->id, 'stock_resultante_en' => 'deposito', 'stock_resultante_min' => '9',
        ]));
    }

    /** CA7: combinación AND y límite aplicado después de filtrar. */
    public function test_ca7_combinacion_y_limite_despues_de_filtrar()
    {
        $venta = $this->concepto_id('Venta');
        $query = ['address_id' => $this->s1->id, 'cantidad_max' => '0', 'fecha_desde' => '2026-11-01'];

        $this->assertSame($this->esperados(['m6']), $this->ids($this->articulo->id, 1, $venta, $query));
        $this->assertSame($this->esperados(['m6', 'm3']), $this->ids($this->articulo->id, 10, $venta, $query));

        $this->assertSame($this->esperados(['m6']), $this->ids($this->articulo->id, 1, 0, [
            'address_id' => $this->s1->id, 'stock_resultante_en' => 'deposito', 'stock_resultante_min' => '0',
        ]));
    }

    /** CA7b: el filtro por depósito cruza más de un lote de 500 del recorrido. */
    public function test_ca7b_resultante_en_deposito_cruza_varios_lotes()
    {
        $s1 = $this->s1->id;
        $articulo_b = $this->crear_articulo('zz Busqueda avanzada B');
        $ingreso = $this->concepto_id('Ingreso manual');

        $b1 = $this->movimiento($articulo_b->id, '2026-11-01 08:00:00', $ingreso, 5, null, $s1, 5, [$this->renglon($s1, 0, 5)]);

        // 600 movimientos intermedios con resultante 50 en S1 (no cumplen el máximo 10).
        $filas = [];
        $foto = SetStockPorDeposito::a_json(['articulo' => [$this->renglon($s1, 50, 50)], 'variante' => []]);
        for ($i = 0; $i < 600; $i++) {
            $filas[] = [
                'article_id'                 => $articulo_b->id,
                'concepto_stock_movement_id' => $ingreso,
                'amount'                     => 1,
                'from_address_id'            => $s1,
                'to_address_id'              => null,
                'stock_resultante'           => 50,
                'stock_por_deposito'         => $foto,
                'created_at'                 => '2026-11-02 10:00:00',
                'updated_at'                 => '2026-11-02 10:00:00',
            ];
        }
        DB::table('stock_movements')->insert($filas);

        $b2 = $this->movimiento($articulo_b->id, '2026-11-03 10:00:00', $ingreso, -47, $s1, null, 3, [$this->renglon($s1, 50, 3)]);

        $query = ['address_id' => $s1, 'stock_resultante_en' => 'deposito', 'stock_resultante_max' => '10'];

        $this->assertSame([$b2], $this->ids($articulo_b->id, 1, 0, $query));
        $this->assertSame([$b2, $b1], $this->ids($articulo_b->id, 10, 0, $query));
    }

    /** CA8: parámetros inválidos o incompletos se ignoran (sin 422). */
    public function test_ca8_parametros_invalidos_se_ignoran()
    {
        $todos = $this->esperados(['m6', 'm5', 'm4', 'm3', 'm2', 'm1']);

        $this->assertSame($todos, $this->buscar(['fecha_desde' => '2026-02-31']));
        $this->assertSame($todos, $this->buscar(['cantidad_min' => 'abc']));
        $this->assertSame($todos, $this->buscar(['address_id' => '0']));
        $this->assertSame($todos, $this->buscar(['address_id' => 'abc']));
        $this->assertSame($todos, $this->buscar(['stock_resultante_en' => 'deposito', 'stock_resultante_min' => '100']));

        $this->assertSame([], $this->buscar(['fecha_desde' => '2026-11-10', 'fecha_hasta' => '2026-11-01']));
    }

    /** CA9: nunca aparece el movimiento de otro artículo, con ningún filtro. */
    public function test_ca9_aislamiento_entre_articulos()
    {
        $consultas = [
            [],
            ['address_id' => $this->s1->id],
            ['fecha_desde' => '2026-11-08', 'fecha_hasta' => '2026-11-08'],
            ['cantidad_min' => '7', 'cantidad_max' => '7'],
            ['stock_resultante_min' => '7', 'stock_resultante_max' => '7'],
            ['address_id' => $this->s1->id, 'stock_resultante_en' => 'deposito', 'stock_resultante_max' => '7'],
        ];

        foreach ($consultas as $query) {
            $this->assertNotContains($this->m['otro'], $this->buscar($query));
        }

        // Las consultas puntuales del otro artículo no devuelven a los del fixture.
        $this->assertSame([], $this->buscar(['fecha_desde' => '2026-11-08', 'fecha_hasta' => '2026-11-08']));
    }
}
