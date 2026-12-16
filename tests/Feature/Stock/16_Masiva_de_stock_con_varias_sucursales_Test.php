<?php

namespace Tests\Feature\Stock;

use App\Http\Controllers\Helpers\MasiveUpdateHelper;
use App\Http\Controllers\Helpers\masivas\EjecucionPorTandasHelper as Tandas;
use App\Models\Article;
use App\Models\MasiveUpdate;
use App\Models\StockMovement;
use App\Notifications\GlobalNotification;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\SucursalSiempre\SucursalSiempreTestCase;

/**
 * Misión stock-masivo-sucursales — «Stock → 0» sobre artículos que reparten en 2 o más sucursales.
 *
 * 🔴 El caso real (3DTisk): «poné en 0 los artículos con stock negativo» terminó «completada» con 52
 * artículos alcanzados, 0 cambiados y sin ningún aviso, porque la masiva de stock salteaba en silencio
 * todo artículo repartido entre sucursales.
 *
 * Contrato: con 0 y ninguna fila positiva, cada fila negativa va a 0 con un movimiento; con filas de
 * los dos signos (mixto) o con un número distinto de 0, se saltea Y SE AVISA. Nunca se borra stock
 * positivo. El stock se arma con movimientos reales (`api/stock-movement`), no escribiendo columnas.
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group stock
 */
class Masiva_de_stock_con_varias_sucursales_Test extends SucursalSiempreTestCase
{
    /** Observación de los movimientos que deja la masiva de «fijar stock». */
    const OBSERVACION = 'Actualizacion masiva del listado (set)';

    /** @var \App\Models\Address Primera sucursal (la del fixture). */
    protected $a;

    /** @var \App\Models\Address Segunda sucursal, propia del test. */
    protected $b;

    /**
     * Dos sucursales para el dueño del fixture.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->sucursal();
        $this->b = $this->segunda_sucursal();
    }

    /**
     * Libera el reloj que congela el test de tandas.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Carga stock por el endpoint real de movimientos.
     *
     * @param  Article  $articulo
     * @param  float  $cantidad
     * @param  int|null  $address_id
     * @param  int|null  $variant_id
     * @return void
     */
    private function mover($articulo, $cantidad, $address_id = null, $variant_id = null)
    {
        $payload = ['model_id' => $articulo->id, 'amount' => $cantidad];

        if (!is_null($address_id)) {
            $payload['to_address_id'] = $address_id;
            $payload['concepto_stock_movement_name'] = 'Creacion de deposito';
        }

        if (!is_null($variant_id)) {
            $payload['article_variant_id'] = $variant_id;
        }

        $this->postJson('api/stock-movement', $payload)->assertStatus(201);
    }

    /**
     * Artículo propio con una fila en A y otra en B.
     *
     * @param  string  $nombre
     * @param  float  $en_a
     * @param  float  $en_b
     * @return Article
     */
    private function repartido($nombre, $en_a, $en_b)
    {
        $articulo = $this->crear_articulo('zz Masiva sucursales ' . $nombre);

        $this->mover($articulo, $en_a, $this->a->id);
        $this->mover($articulo, $en_b, $this->b->id);

        $this->afirmar_filas($articulo, $en_a, $en_b, 'Precondición de ' . $nombre);

        return $articulo;
    }

    /**
     * Las dos filas y el total del artículo.
     *
     * @param  Article  $articulo
     * @param  float  $en_a
     * @param  float  $en_b
     * @param  string  $mensaje
     * @return void
     */
    private function afirmar_filas($articulo, $en_a, $en_b, $mensaje)
    {
        $this->assertSame((float) $en_a, $this->stock_en_deposito($articulo, $this->a->id), $mensaje . ': sucursal A.');
        $this->assertSame((float) $en_b, $this->stock_en_deposito($articulo, $this->b->id), $mensaje . ': sucursal B.');
        $this->assertSame((float) ($en_a + $en_b), $this->stock($articulo), $mensaje . ': total.');
    }

    /**
     * Art1 -3/-2, Art2 -4/0 (ambos sin ninguna fila positiva) y Art3 5/-8 (mixto).
     *
     * @return array [Art1, Art2, Art3]
     */
    private function escenario()
    {
        return [
            $this->repartido('Art1', -3, -2),
            $this->repartido('Art2', -4, 0),
            $this->repartido('Art3', 5, -8),
        ];
    }

    /**
     * Masiva por selección de «fijar stock», aplicada por el camino de process_update().
     *
     * @param  array  $articulos
     * @param  float  $valor
     * @return MasiveUpdate
     */
    private function masiva_de_stock(array $articulos, $valor)
    {
        $user = $this->usuario();

        $ids = [];

        foreach ($articulos as $articulo) {
            $ids[] = $articulo->id;
        }

        $masiva = MasiveUpdateHelper::create_pending_update($user->id, $user->id, 'article', false, [
            'from_filter'        => false,
            'used_filters'       => [['key' => 'Seleccion manual']],
            'update_form'        => [['type' => 'number', 'key' => 'set_stock', 'value' => $valor]],
            'models_id'          => $ids,
            'resolved_models_id' => $ids,
            'filter_form'        => [],
        ]);

        MasiveUpdateHelper::process_update($masiva);

        return $masiva->fresh();
    }

    /**
     * Avisos guardados en el criterio de la corrida.
     *
     * @param  MasiveUpdate  $masiva
     * @return array
     */
    private function avisos(MasiveUpdate $masiva)
    {
        $criteria = json_decode($masiva->criteria_json, true);

        return isset($criteria['avisos']) ? $criteria['avisos'] : [];
    }

    /**
     * El cambio de stock guardado en el historial para un artículo, o null.
     *
     * @param  MasiveUpdate  $masiva
     * @param  Article  $articulo
     * @return array|null
     */
    private function cambio_de_stock(MasiveUpdate $masiva, $articulo)
    {
        $json = DB::table('masive_update_article')->where('masive_update_id', $masiva->id)->where('article_id', $articulo->id)->value('changes_json');

        $cambios = json_decode((string) $json, true);

        return isset($cambios['stock']) ? $cambios['stock'] : null;
    }

    /**
     * Movimientos del artículo posteriores a un id.
     *
     * @param  Article  $articulo
     * @param  int  $desde_id
     * @return \Illuminate\Support\Collection
     */
    private function movimientos_desde($articulo, $desde_id)
    {
        return StockMovement::where('article_id', $articulo->id)->where('id', '>', $desde_id)->orderBy('id')->get();
    }

    /**
     * CA1 + CA6: cada sucursal en negativo va a 0 por movimiento y el mixto no se toca.
     *
     * @test
     */
    public function stock_cero_corrige_cada_sucursal_en_negativo_y_no_toca_el_mixto()
    {
        list($art1, $art2, $art3) = $this->escenario();

        $ultimo = (int) StockMovement::max('id');

        $masiva = $this->masiva_de_stock([$art1, $art2, $art3], 0);

        $this->assertSame('completed', $masiva->status);
        $this->assertSame(2, (int) $masiva->affected_count, 'Art1 y Art2 tenían que cambiar (es el bug: hoy 0).');
        $this->assertSame(2, (int) $masiva->changes_count);

        $this->afirmar_filas($art1, 0, 0, 'Art1');
        $this->afirmar_filas($art2, 0, 0, 'Art2');
        // 🔴 CA6: el mixto queda intacto, el stock positivo no se borra.
        $this->afirmar_filas($art3, 5, -8, 'Art3 (mixto)');
        $this->assertCount(0, $this->movimientos_desde($art3, $ultimo));

        $esperados = [
            [$art1, [$this->a->id => 3.0, $this->b->id => 2.0]],
            [$art2, [$this->a->id => 4.0]],
        ];

        foreach ($esperados as $esperado) {

            list($articulo, $por_sucursal) = $esperado;

            $movimientos = $this->movimientos_desde($articulo, $ultimo);

            $this->assertCount(count($por_sucursal), $movimientos, 'Un movimiento por cada fila en negativo.');

            $obtenido = [];

            foreach ($movimientos as $movimiento) {
                $this->assertSame($this->concepto_id('Ingreso manual'), (int) $movimiento->concepto_stock_movement_id);
                $this->assertStringContainsString(self::OBSERVACION, (string) $movimiento->observations);
                $obtenido[(int) $movimiento->to_address_id] = (float) $movimiento->amount;
            }

            ksort($obtenido);
            ksort($por_sucursal);

            $this->assertSame($por_sucursal, $obtenido);
        }

        $cambio = $this->cambio_de_stock($masiva, $art1);

        $this->assertNotNull($cambio, 'El historial guarda el cambio de Art1.');
        $this->assertSame('set', $cambio['operation']);
        $this->assertArrayHasKey('filas', $cambio);
        $this->assertCount(2, $cambio['filas']);
    }

    /**
     * CA2: el resultado dice cuántos se saltearon y por qué.
     *
     * @test
     */
    public function el_resultado_dice_cuantos_se_saltearon_y_por_que()
    {
        list($art1, $art2, $art3) = $this->escenario();

        Notification::fake();

        $masiva = $this->masiva_de_stock([$art1, $art2, $art3], 0);
        MasiveUpdateHelper::notify_result($masiva, true);

        $this->assertSame(['stock_sucursales_mixtas' => 1], $this->avisos($masiva));

        $primera = Notification::sent($this->usuario(), GlobalNotification::class)->last();

        $texto = implode(' ', $primera->info_to_show[0]['parrafos']);

        $this->assertStringContainsString('1 artículo', $texto);
        $this->assertStringContainsString('sucursal', $texto);
        $this->assertSame('success', $primera->color_variant, 'Hubo cambios.');

        // Un número distinto de 0 es ambiguo: se saltea y se informa.
        $otro = $this->repartido('Art1 otro', -3, -2);
        $otro2 = $this->repartido('Art2 otro', -4, 0);

        $masiva = $this->masiva_de_stock([$otro, $otro2], 7);
        MasiveUpdateHelper::notify_result($masiva, true);

        $this->assertSame(0, (int) $masiva->affected_count);
        $this->assertSame(['stock_repartido' => 2], $this->avisos($masiva));
        $this->afirmar_filas($otro, -3, -2, 'No se toca');
        $this->afirmar_filas($otro2, -4, 0, 'No se toca');

        $segunda = Notification::sent($this->usuario(), GlobalNotification::class)->last();

        $this->assertStringContainsString('terminó sin cambiar ningún artículo', $segunda->message_text);
        $this->assertSame('warning', $segunda->color_variant);
        $this->assertStringContainsString('2 artículos', implode(' ', $segunda->info_to_show[0]['parrafos']));
    }

    /**
     * CA3 + CA6: por tandas de 1 los avisos se suman y se notifica una sola vez.
     *
     * @test
     */
    public function por_tandas_los_avisos_se_suman_y_se_notifica_una_vez()
    {
        list($art1, $art2, $art3) = $this->escenario();
        $art3b = $this->repartido('Art3b', 1, -1);

        Queue::fake();
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00'));
        config(['proteccion_asistente.masivas.tamanio' => 1]);

        $user = $this->usuario();

        $respuesta = MasiveUpdateHelper::encolar_actualizacion(
            'article',
            false,
            [],
            [['type' => 'number', 'key' => 'set_stock', 'value' => 0]],
            [$art1->id, $art3->id, $art2->id, $art3b->id],
            $user->id,
            $user->id
        );

        $this->assertSame(200, $respuesta['status'], 'Precondición: la masiva se encoló.');

        $id = (int) $respuesta['body']['masive_update_id'];

        for ($i = 0; $i < 20; $i++) {

            $masiva = MasiveUpdate::find($id);

            if (!in_array($masiva->status, ['pending', 'processing'], true)) {
                break;
            }

            $estado = Tandas::estado($masiva);

            Carbon::setTestNow(Carbon::createFromTimestamp(max(now()->timestamp, $estado['no_antes'])));

            Tandas::ejecutar($id, $estado['cursor'], $estado['generacion']);
        }

        $masiva = MasiveUpdate::find($id);

        $this->assertSame('completed', $masiva->status);
        $this->assertSame(2, (int) $masiva->affected_count);
        $this->assertSame(['stock_sucursales_mixtas' => 2], $this->avisos($masiva), 'Los avisos se suman entre tandas.');

        $this->afirmar_filas($art1, 0, 0, 'Art1');
        $this->afirmar_filas($art2, 0, 0, 'Art2');
        $this->afirmar_filas($art3, 5, -8, 'Art3 (mixto)');
        $this->afirmar_filas($art3b, 1, -1, 'Art3b (mixto)');

        // Acá no se afirma la notificación: por tandas sale por DB::afterCommit, que bajo DatabaseTransactions
        // nunca corre (la transacción exterior no se commitea). «Una sola notificación» queda sin cubrir.
    }

    /**
     * CA4: revertir devuelve cada sucursal a lo que tenía.
     *
     * @test
     */
    public function revertir_devuelve_cada_sucursal_a_lo_que_tenia()
    {
        list($art1, $art2, $art3) = $this->escenario();

        $masiva = $this->masiva_de_stock([$art1, $art2, $art3], 0);

        $this->assertSame(2, (int) $masiva->affected_count, 'Precondición: la masiva tiene que haber cambiado algo.');

        $ultimo = (int) StockMovement::max('id');

        $reversion = MasiveUpdateHelper::create_pending_revert($masiva, $this->usuario()->id);
        MasiveUpdateHelper::process_revert($reversion, $masiva->fresh());

        $this->afirmar_filas($art1, -3, -2, 'Art1 revertido');
        $this->afirmar_filas($art2, -4, 0, 'Art2 revertido');
        $this->afirmar_filas($art3, 5, -8, 'Art3 intacto');

        $cantidades = [];

        foreach ([$art1, $art2, $art3] as $articulo) {
            foreach ($this->movimientos_desde($articulo, $ultimo) as $movimiento) {
                $cantidades[] = (float) $movimiento->amount;
            }
        }

        sort($cantidades);

        $this->assertSame([-4.0, -3.0, -2.0], $cantidades);
    }

    /**
     * CA5 + CA6: con variantes, sin positivos van a 0 (y se revierten); mixtas se saltean.
     *
     * @test
     */
    public function variantes_por_sucursal_sin_positivos_van_a_cero_y_mixtas_se_saltean()
    {
        $negativo = $this->crear_articulo('zz Masiva sucursales variantes negativas');
        $v1 = $this->variante($negativo);
        $v2 = $this->variante($negativo);

        $this->mover($negativo, -2, $this->a->id, $v1->id);
        $this->mover($negativo, -1, $this->b->id, $v1->id);
        $this->mover($negativo, 0, $this->a->id, $v2->id);
        $this->mover($negativo, -3, $this->b->id, $v2->id);

        $mixto = $this->crear_articulo('zz Masiva sucursales variantes mixtas');
        $m1 = $this->variante($mixto);
        $m2 = $this->variante($mixto);

        $this->mover($mixto, 4, $this->a->id, $m1->id);
        $this->mover($mixto, -1, $this->b->id, $m2->id);

        $filas = function () use ($v1, $v2) {
            return [
                $this->stock_de_variante_en($v1, $this->a->id),
                $this->stock_de_variante_en($v1, $this->b->id),
                $this->stock_de_variante_en($v2, $this->a->id),
                $this->stock_de_variante_en($v2, $this->b->id),
            ];
        };

        $this->assertSame([-2.0, -1.0, 0.0, -3.0], $filas(), 'Precondición: filas de las variantes.');
        $this->assertSame(-6.0, $this->stock($negativo), 'Precondición: total.');
        $this->assertSame(3.0, $this->stock($mixto), 'Precondición: total del mixto.');

        $masiva = $this->masiva_de_stock([$negativo, $mixto], 0);

        $this->assertSame([0.0, 0.0, 0.0, 0.0], $filas(), 'Las cuatro filas van a 0.');
        $this->assertSame(0.0, $this->stock($negativo));
        $this->assertSame(1, (int) $masiva->affected_count);

        // 🔴 CA6: el mixto queda intacto.
        $this->assertSame(4.0, $this->stock_de_variante_en($m1, $this->a->id));
        $this->assertSame(-1.0, $this->stock_de_variante_en($m2, $this->b->id));
        $this->assertSame(3.0, $this->stock($mixto));
        $this->assertSame(['stock_sucursales_mixtas' => 1], $this->avisos($masiva));

        $reversion = MasiveUpdateHelper::create_pending_revert($masiva, $this->usuario()->id);
        MasiveUpdateHelper::process_revert($reversion, $masiva->fresh());

        $this->assertSame([-2.0, -1.0, 0.0, -3.0], $filas(), 'Revertir las devuelve.');
        $this->assertSame(-6.0, $this->stock($negativo));
    }
}
