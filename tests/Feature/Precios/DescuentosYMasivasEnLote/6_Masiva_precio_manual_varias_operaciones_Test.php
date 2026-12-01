<?php

namespace Tests\Feature\Precios\DescuentosYMasivasEnLote;

use App\Http\Controllers\Helpers\MasiveUpdateHelper;
use App\Http\Controllers\Helpers\masivas\EjecucionPorTandasHelper as Tandas;
use App\Models\MasiveUpdate;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Mision `soporte-t204-m53` (ticket #204), revision ronda 1: varias operaciones sobre el PRECIO en
 * el mismo formulario (por ejemplo «subir 10 %» y «fijar 23200»).
 *
 * El contador de cambios suma una vez por operacion, pero el historial del articulo guarda UN solo
 * cambio por campo (la ultima operacion pisa a la anterior). Si el recalculo deshace el precio, hay
 * que descontar TODAS las operaciones de ese articulo, no una: si no, la masiva informa «0 afectados,
 * 1 cambio» con el historial vacio, que es el mismo falso exito del ticket.
 *
 * Se prueba por los dos caminos: process_update() y las tandas reales (de 2 articulos).
 *
 * Los numeros son la especificacion: esta prohibido ajustar un valor esperado para que coincida con
 * lo que devuelve el sistema.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types,
 * promocion de constructor, enum ni atributos.
 *
 * @group costeo-precios
 */
class Masiva_precio_manual_varias_operaciones_Test extends DescuentosYMasivasEnLoteTestCase
{
    /**
     * Cola falsa, reloj controlado y tandas de 2 articulos.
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
     * Dos articulos de margen con un precio manual viejo guardado (el recalculo lo anula) y uno de
     * precio manual efectivo.
     *
     * @return array ['dueno', 'margen' => [ids], 'manual' => id]
     */
    private function comercio()
    {
        $dueno = $this->crear_dueno();

        $margen = [
            $this->crear_articulo($dueno, ['cost' => 2000, 'percentage_gain' => 50])->id,
            $this->crear_articulo($dueno, ['cost' => 1000, 'percentage_gain' => 30])->id,
        ];

        $manual = $this->crear_articulo($dueno, ['cost' => 1200, 'price' => 999, 'apply_provider_percentage_gain' => 0])->id;

        $this->calentar(array_merge($margen, [$manual]), $dueno->id);

        DB::table('articles')->whereIn('id', $margen)->update(['price' => 5000]);

        return ['dueno' => $dueno, 'margen' => $margen, 'manual' => $manual];
    }

    /**
     * Los formularios con dos y con tres operaciones sobre el precio.
     *
     * @return array [nombre => update_form]
     */
    private function formularios()
    {
        return [
            'dos operaciones' => [
                ['type' => 'number', 'key' => 'increment_price', 'value' => 10],
                ['type' => 'number', 'key' => 'set_price', 'value' => 23200],
            ],
            'tres operaciones' => [
                ['type' => 'number', 'key' => 'increment_price', 'value' => 10],
                ['type' => 'number', 'key' => 'decrement_price', 'value' => 5],
                ['type' => 'number', 'key' => 'set_price', 'value' => 23200],
            ],
        ];
    }

    /**
     * Masiva por seleccion (orden: margen, manual, margen).
     *
     * @param  array $c
     * @param  array $update_form
     * @return \App\Models\MasiveUpdate
     */
    private function masiva($c, array $update_form)
    {
        $ids = [$c['margen'][0], $c['manual'], $c['margen'][1]];

        return MasiveUpdateHelper::create_pending_update($c['dueno']->id, $c['dueno']->id, 'article', false, [
            'from_filter'        => false,
            'used_filters'       => [['key' => 'Seleccion manual']],
            'update_form'        => $update_form,
            'models_id'          => $ids,
            'resolved_models_id' => $ids,
            'filter_form'        => [],
        ]);
    }

    /**
     * Afirma el resultado: el unico afectado es el de precio manual efectivo, y de los de margen no
     * queda nada en los contadores ni en el historial. Con `$solo_margen` no hay otro afectado.
     *
     * @param  \App\Models\MasiveUpdate $masiva
     * @param  array                    $c
     * @param  string                   $que
     * @return void
     */
    private function afirmar($masiva, array $c, $que)
    {
        $this->assertSame('completed', $masiva->status, $que);
        $this->assertSame(1, (int) $masiva->affected_count, $que . ': solo el de precio manual efectivo.');

        $en_historial = DB::table('masive_update_article')->where('masive_update_id', $masiva->id)->pluck('article_id')->map(function ($id) {
            return (int) $id;
        })->all();

        $this->assertSame([(int) $c['manual']], $en_historial, $que . ': el historial no guarda a los de margen.');

        foreach ($c['margen'] as $id) {
            $this->assertNull(DB::table('articles')->where('id', $id)->value('price'), $que . ': el precio de los de margen quedo anulado por el margen.');
        }

        $cambios_del_historial = 0;

        foreach (DB::table('masive_update_article')->where('masive_update_id', $masiva->id)->get() as $fila) {
            $cambios_del_historial += count(json_decode($fila->changes_json, true));
        }

        $this->assertLessThanOrEqual(
            (int) $masiva->changes_count,
            $cambios_del_historial,
            $que . ': los cambios del historial no superan a los contados.'
        );

        /* Lo contado de los de margen es CERO: lo que sobra sobre el historial del manual son sus propias operaciones. */
        $contados_del_manual = (int) $masiva->changes_count;

        $this->assertLessThanOrEqual(
            count($this->formularios()[$que]),
            $contados_del_manual,
            $que . ': changes_count (' . $contados_del_manual . ') no puede incluir operaciones de los articulos descartados.'
        );

        $criteria = json_decode($masiva->criteria_json, true);

        $this->assertSame(2, isset($criteria['avisos']['precio_manual_descartado']) ? (int) $criteria['avisos']['precio_manual_descartado'] : null, $que . ': el aviso cuenta los dos de margen.');
    }

    /**
     * Por process_update().
     *
     * @test
     */
    public function con_varias_operaciones_de_precio_el_descarte_no_deja_cambios_contados_por_process_update()
    {
        foreach ($this->formularios() as $que => $form) {

            $c = $this->comercio();

            $id = $this->masiva($c, $form)->id;

            MasiveUpdateHelper::process_update(MasiveUpdate::find($id));

            $this->afirmar(MasiveUpdate::find($id), $c, $que);
        }
    }

    /**
     * Por las tandas reales.
     *
     * @test
     */
    public function con_varias_operaciones_de_precio_el_descarte_no_deja_cambios_contados_por_tandas()
    {
        foreach ($this->formularios() as $que => $form) {

            $c = $this->comercio();

            $id = $this->masiva($c, $form)->id;

            for ($i = 0; $i < 20; $i++) {

                $masiva = MasiveUpdate::find($id);

                if (!in_array($masiva->status, ['pending', 'processing'], true)) {
                    break;
                }

                $estado = Tandas::estado($masiva);

                Carbon::setTestNow(Carbon::createFromTimestamp(max(now()->timestamp, $estado['no_antes'])));

                Tandas::ejecutar($id, $estado['cursor'], $estado['generacion']);
            }

            $this->afirmar(MasiveUpdate::find($id), $c, $que);
        }
    }

    /**
     * Todos de margen y varias operaciones: no-op total, 0 afectados y 0 cambios.
     *
     * @test
     */
    public function si_todos_son_de_margen_y_hay_varias_operaciones_queda_en_cero()
    {
        foreach ($this->formularios() as $que => $form) {

            $c = $this->comercio();

            $ids = $c['margen'];

            $id = MasiveUpdateHelper::create_pending_update($c['dueno']->id, $c['dueno']->id, 'article', false, [
                'from_filter'        => false,
                'used_filters'       => [['key' => 'Seleccion manual']],
                'update_form'        => $form,
                'models_id'          => $ids,
                'resolved_models_id' => $ids,
                'filter_form'        => [],
            ])->id;

            MasiveUpdateHelper::process_update(MasiveUpdate::find($id));

            $masiva = MasiveUpdate::find($id);

            $this->assertSame(0, (int) $masiva->affected_count, $que);
            $this->assertSame(0, (int) $masiva->changes_count, $que);
            $this->assertSame(0, DB::table('masive_update_article')->where('masive_update_id', $id)->count(), $que);
        }
    }
}
