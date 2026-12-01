<?php

namespace Tests\Feature\Precios\DescuentosYMasivasEnLote;

use App\Http\Controllers\Helpers\MasiveUpdateHelper;
use App\Http\Controllers\Helpers\masivas\EjecucionPorTandasHelper as Tandas;
use App\Models\MasiveUpdate;
use App\Notifications\GlobalNotification;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/**
 * Mision `soporte-t204-m53` (ticket #204), segunda parte: el camino REAL de produccion de las
 * masivas de articulos, que es ProcessMasiveUpdateJob -> EjecucionPorTandasHelper::ejecutar() de a
 * `tamanio` articulos por tanda (no process_update()).
 *
 * Lo que fija este archivo, con tandas de 2 articulos para que los avisos se sumen ENTRE tandas:
 *
 *   - Por seleccion y por filtro, con mezcla de articulos cuyo margen manda y de precio manual
 *     efectivo: affected_count y changes_count excluyen lo que no persistio, el historial no guarda
 *     el precio de los de margen, y `criteria_json['avisos']` acumula el total de todas las tandas.
 *   - Una entrega repetida de una tanda ya confirmada (mismo cursor y generacion) no duplica avisos.
 *   - El modal «Resultado» (notify_result, lo que llama la ultima tanda) muestra los parrafos.
 *
 * Los numeros son la especificacion: esta prohibido ajustar un valor esperado para que coincida con
 * lo que devuelve el sistema.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types,
 * promocion de constructor, enum ni atributos.
 *
 * @group costeo-precios
 */
class Masiva_precio_manual_por_tandas_Test extends DescuentosYMasivasEnLoteTestCase
{
    /**
     * Cola falsa (el job no corre solo), reloj controlado y tandas de 2 articulos.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00'));
        config(['proteccion_asistente.masivas.tamanio' => 2]);
    }

    /**
     * Libera el reloj congelado.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Un comercio con 3 articulos de margen y 3 de precio manual efectivo, intercalados para que
     * cada tanda de 2 lleve uno de cada.
     *
     * @return array ['dueno', 'proveedor', 'orden' => [ids intercalados], 'margen' => [ids], 'manual' => [ids]]
     */
    private function comercio_intercalado()
    {
        $dueno = $this->crear_dueno();
        $proveedor = $this->crear_proveedor($dueno);

        $margen = [];
        $manual = [];
        $orden = [];

        for ($i = 0; $i < 3; $i++) {
            $m = $this->crear_articulo($dueno, ['cost' => 1000 + $i, 'percentage_gain' => 30, 'provider_id' => $proveedor->id])->id;
            $p = $this->crear_articulo($dueno, ['cost' => 800 + $i, 'price' => 1500, 'apply_provider_percentage_gain' => 0, 'provider_id' => $proveedor->id])->id;
            $margen[] = $m;
            $manual[] = $p;
            $orden[] = $m;
            $orden[] = $p;
        }

        $this->calentar($orden, $dueno->id);

        return ['dueno' => $dueno, 'proveedor' => $proveedor, 'orden' => $orden, 'margen' => $margen, 'manual' => $manual];
    }

    /**
     * Ejecuta las tandas de la masiva, una tras otra y con el reloj avanzando la pausa, hasta que
     * termina. Devuelve la masiva releida.
     *
     * @param  int $masiva_id
     * @return \App\Models\MasiveUpdate
     */
    private function correr_todas_las_tandas($masiva_id)
    {
        for ($i = 0; $i < 20; $i++) {

            $masiva = MasiveUpdate::find($masiva_id);

            if (!in_array($masiva->status, ['pending', 'processing'], true)) {
                return $masiva;
            }

            $estado = Tandas::estado($masiva);

            Carbon::setTestNow(Carbon::createFromTimestamp(max(now()->timestamp, $estado['no_antes'])));

            Tandas::ejecutar($masiva_id, $estado['cursor'], $estado['generacion']);
        }

        return MasiveUpdate::find($masiva_id);
    }

    /**
     * Masiva por seleccion, como la deja el endpoint.
     *
     * @param  array $c            Lo de comercio_intercalado().
     * @param  array $update_form
     * @return int   Id de la masiva.
     */
    private function encolar_por_seleccion(array $c, array $update_form)
    {
        return MasiveUpdateHelper::create_pending_update($c['dueno']->id, $c['dueno']->id, 'article', false, [
            'from_filter'        => false,
            'used_filters'       => [['key' => 'Seleccion manual']],
            'update_form'        => $update_form,
            'models_id'          => $c['orden'],
            'resolved_models_id' => $c['orden'],
            'filter_form'        => [],
        ])->id;
    }

    /**
     * Masiva por filtro (proveedor), por el mismo camino que el endpoint.
     *
     * @param  array $c
     * @param  array $update_form
     * @return int   Id de la masiva.
     */
    private function encolar_por_filtro(array $c, array $update_form)
    {
        $r = MasiveUpdateHelper::encolar_actualizacion(
            'article',
            true,
            [['key' => 'provider_id', 'type' => 'search', 'igual_que' => $c['proveedor']->id]],
            $update_form,
            null,
            $c['dueno']->id,
            $c['dueno']->id
        );

        $this->assertSame(200, $r['status'], 'Precondicion: la masiva por filtro se encolo.');

        return (int) $r['body']['masive_update_id'];
    }

    /**
     * Afirma el resultado comun de las masivas de Precio manual sobre la mezcla: se cuentan solo los
     * 3 de precio manual, el historial no guarda el precio de los de margen y los avisos suman las
     * tres tandas.
     *
     * @param  \App\Models\MasiveUpdate $masiva
     * @param  array                    $c
     * @return void
     */
    private function afirmar_mezcla($masiva, array $c)
    {
        $this->assertSame('completed', $masiva->status);
        $this->assertSame(3, (int) $masiva->affected_count, 'Se cuentan solo los 3 de precio manual.');
        $this->assertSame(3, (int) $masiva->changes_count, 'Un cambio de precio por cada uno.');

        $con_precio = [];

        foreach (DB::table('masive_update_article')->where('masive_update_id', $masiva->id)->get() as $fila) {
            $cambios = json_decode($fila->changes_json, true);
            if (isset($cambios['price'])) {
                $con_precio[] = (int) $fila->article_id;
            }
        }

        sort($con_precio);
        $manuales = $c['manual'];
        sort($manuales);

        $this->assertSame(array_map('intval', $manuales), $con_precio, 'El historial guarda el precio solo de los que cambiaron.');

        foreach ($c['margen'] as $id) {
            $this->assertNull(DB::table('articles')->where('id', $id)->value('price'), 'El precio de los de margen no cambia.');
        }

        foreach ($c['manual'] as $id) {
            $this->assertEquals(23200, DB::table('articles')->where('id', $id)->value('price'));
        }

        $criteria = json_decode($masiva->criteria_json, true);

        $this->assertSame(
            3,
            isset($criteria['avisos']['precio_manual_descartado']) ? (int) $criteria['avisos']['precio_manual_descartado'] : null,
            'El aviso suma lo descartado en las tres tandas.'
        );
    }

    /**
     * Por seleccion, en tandas de 2.
     *
     * @test
     */
    public function por_tandas_y_por_seleccion_no_cuenta_lo_que_no_persistio_y_suma_los_avisos()
    {
        $c = $this->comercio_intercalado();

        $id = $this->encolar_por_seleccion($c, [['type' => 'number', 'key' => 'set_price', 'value' => 23200]]);

        $this->afirmar_mezcla($this->correr_todas_las_tandas($id), $c);
    }

    /**
     * Por filtro, en tandas de 2.
     *
     * @test
     */
    public function por_tandas_y_por_filtro_no_cuenta_lo_que_no_persistio_y_suma_los_avisos()
    {
        $c = $this->comercio_intercalado();

        $id = $this->encolar_por_filtro($c, [['type' => 'number', 'key' => 'set_price', 'value' => 23200]]);

        $this->afirmar_mezcla($this->correr_todas_las_tandas($id), $c);
    }

    /**
     * Una entrega repetida de la tanda ya confirmada (mismo cursor y generacion) no hace nada: ni
     * duplica avisos ni contadores.
     *
     * @test
     */
    public function una_entrega_repetida_de_una_tanda_confirmada_no_duplica_los_avisos()
    {
        $c = $this->comercio_intercalado();

        $id = $this->encolar_por_seleccion($c, [['type' => 'number', 'key' => 'set_price', 'value' => 23200]]);

        Tandas::ejecutar($id, 0, 0);

        $despues_de_la_primera = MasiveUpdate::find($id);
        $criteria = json_decode($despues_de_la_primera->criteria_json, true);

        $this->assertSame(1, isset($criteria['avisos']['precio_manual_descartado']) ? (int) $criteria['avisos']['precio_manual_descartado'] : null, 'La primera tanda descarto 1.');

        Tandas::ejecutar($id, 0, 0);

        $repetida = MasiveUpdate::find($id);
        $criteria = json_decode($repetida->criteria_json, true);

        $this->assertSame(1, (int) $criteria['avisos']['precio_manual_descartado'], 'La entrega repetida no duplica el aviso.');
        $this->assertSame((int) $despues_de_la_primera->changes_count, (int) $repetida->changes_count);
    }

    /**
     * El modal «Resultado» de la masiva por tandas muestra los parrafos del aviso.
     *
     * @test
     */
    public function el_resultado_de_la_masiva_por_tandas_explica_lo_que_no_se_aplico()
    {
        Notification::fake();

        $c = $this->comercio_intercalado();

        $id = $this->encolar_por_seleccion($c, [['type' => 'number', 'key' => 'set_price', 'value' => 23200]]);

        $masiva = $this->correr_todas_las_tandas($id);

        MasiveUpdateHelper::notify_result($masiva, true);

        $texto = null;

        Notification::assertSentTo($c['dueno'], GlobalNotification::class, function ($notificacion) use (&$texto) {
            $texto = implode(' ', $notificacion->info_to_show[0]['parrafos']);
            return true;
        });

        $this->assertStringContainsString('El Precio manual no se aplicó a 3 artículos', $texto);
        $this->assertStringContainsString('Precio final', $texto, 'Dice que puede hacer la persona.');
        $this->assertStringContainsString('Registros afectados: 3', $texto);
    }
}
