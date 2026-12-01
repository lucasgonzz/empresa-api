<?php

namespace Tests\Feature\Precios\DescuentosYMasivasEnLote;

use App\Http\Controllers\Helpers\MasiveUpdateHelper;
use App\Models\Article;
use App\Models\MasiveUpdate;
use App\Models\User;
use App\Notifications\GlobalNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Mision `soporte-t204-m53` (ticket #204, 3DTisk): la actualizacion masiva «Precio manual» informaba
 * como cambios lo que el recalculo de precios deshacia un instante despues.
 *
 * LA CAUSA: apply_form_change() guarda `articles.price` = X y devuelve el cambio (se cuenta y va al
 * historial de la masiva), y despues el recalculo de la tanda (setFinalPrice) pone `price` en null
 * cuando el margen manda, o lo reemplaza por el calculo de las listas de precio. Nadie releia la
 * base: la masiva decia «43 cambios» y los articulos seguian igual.
 *
 * LO QUE FIJA ESTE ARCHIVO (se ejecuta MasiveUpdateHelper::process_update real):
 *
 *   CA1  Seleccion (resolved_models_id): el articulo cuyo margen manda NO se cuenta, no queda en el
 *        historial de la masiva, no cambia de precio, y el aviso lo cuenta.
 *   CA2  Lo mismo por filtro (from_filter) con mezcla: el de precio manual efectivo SI cambia y se
 *        cuenta; el de margen no.
 *   CA3  No-op total: 0 afectados, 0 cambios, el aviso dice que no cambio ninguno y por que.
 *   CA4  Comercio con listas de precio (sin lista «Precio final»): el precio manual no mueve las
 *        listas; no se cuenta como cambio y el aviso lo explica. Las listas quedan intactas.
 *   CA5  increment_/decrement_price con el mismo no-op: no se cuenta.
 *
 * Los numeros son la especificacion. Esta prohibido ajustar un valor esperado para que coincida con
 * lo que devuelve el sistema: si un test queda en rojo, se corrige el codigo.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types,
 * promocion de constructor, readonly, enum ni atributos.
 *
 * @group costeo-precios
 */
class Masiva_precio_manual_persistido_Test extends DescuentosYMasivasEnLoteTestCase
{
    /* ------------------------------------------------------------------------------------------
     * Armado
     * ---------------------------------------------------------------------------------------- */

    /**
     * Un comercio sin listas de precio con: dos articulos donde manda el margen (price null) y dos de
     * precio manual efectivo (sin margen).
     *
     * @return array ['dueno', 'proveedor', 'margen' => [ids], 'manual' => [ids]]
     */
    private function comercio_con_margen_y_manual()
    {
        $dueno = $this->crear_dueno();
        $proveedor = $this->crear_proveedor($dueno);

        $margen = [];
        $manual = [];

        $margen[] = $this->crear_articulo($dueno, ['cost' => 2000, 'percentage_gain' => 50, 'provider_id' => $proveedor->id])->id;
        $margen[] = $this->crear_articulo($dueno, ['cost' => 1000, 'percentage_gain' => 30, 'provider_id' => $proveedor->id])->id;

        $manual[] = $this->crear_articulo($dueno, ['cost' => 1200, 'price' => 999, 'apply_provider_percentage_gain' => 0, 'provider_id' => $proveedor->id])->id;
        $manual[] = $this->crear_articulo($dueno, ['cost' => 800, 'price' => 1500, 'apply_provider_percentage_gain' => 0, 'provider_id' => $proveedor->id])->id;

        $this->calentar(array_merge($margen, $manual), $dueno->id);

        return ['dueno' => $dueno, 'proveedor' => $proveedor, 'margen' => $margen, 'manual' => $manual];
    }

    /**
     * Una masiva pendiente por seleccion manual (resolved_models_id), como la deja el endpoint.
     *
     * @param  \App\Models\User $dueno
     * @param  array            $ids
     * @param  array            $update_form
     * @return \App\Models\MasiveUpdate
     */
    private function masiva_por_seleccion($dueno, array $ids, array $update_form)
    {
        return MasiveUpdateHelper::create_pending_update($dueno->id, $dueno->id, 'article', false, [
            'from_filter'        => false,
            'used_filters'       => [['key' => 'Seleccion manual']],
            'update_form'        => $update_form,
            'models_id'          => $ids,
            'resolved_models_id' => $ids,
            'filter_form'        => [],
        ]);
    }

    /**
     * Una masiva pendiente por FILTRO (proveedor igual a X), sin ids resueltos: process_update()
     * resuelve el filtro contra la base.
     *
     * @param  \App\Models\User     $dueno
     * @param  \App\Models\Provider $proveedor
     * @param  array                $update_form
     * @return \App\Models\MasiveUpdate
     */
    private function masiva_por_filtro($dueno, $proveedor, array $update_form)
    {
        return MasiveUpdateHelper::create_pending_update($dueno->id, $dueno->id, 'article', true, [
            'from_filter'  => true,
            'used_filters' => [],
            'update_form'  => $update_form,
            'filter_form'  => [['key' => 'provider_id', 'type' => 'search', 'igual_que' => $proveedor->id]],
        ]);
    }

    /**
     * Corre la masiva real y devuelve la fila releida.
     *
     * @param  \App\Models\MasiveUpdate $masiva
     * @return \App\Models\MasiveUpdate
     */
    private function correr($masiva)
    {
        MasiveUpdateHelper::process_update(MasiveUpdate::find($masiva->id));

        return MasiveUpdate::find($masiva->id);
    }

    /**
     * Los ids de articulo que quedaron en el historial de la masiva (pivot masive_update_article)
     * con un cambio sobre `price`.
     *
     * @param  int $masiva_id
     * @return array
     */
    private function ids_con_precio_en_el_historial($masiva_id)
    {
        $ids = [];

        foreach (DB::table('masive_update_article')->where('masive_update_id', $masiva_id)->get() as $fila) {

            $cambios = json_decode($fila->changes_json, true);

            if (is_array($cambios) && isset($cambios['price'])) {
                $ids[] = (int) $fila->article_id;
            }
        }

        sort($ids);

        return $ids;
    }

    /**
     * Los avisos que la masiva dejo en su criterio.
     *
     * @param  \App\Models\MasiveUpdate $masiva
     * @return array
     */
    private function avisos_de($masiva)
    {
        $criteria = json_decode($masiva->criteria_json, true);

        return (isset($criteria['avisos']) && is_array($criteria['avisos'])) ? $criteria['avisos'] : [];
    }

    /**
     * El precio guardado de cada articulo, leido de la base.
     *
     * @param  array $ids
     * @return array [id => price|null]
     */
    private function precios_de(array $ids)
    {
        $precios = [];

        foreach ($ids as $id) {
            $precio = DB::table('articles')->where('id', $id)->value('price');
            $precios[(int) $id] = is_null($precio) ? null : (float) $precio;
        }

        return $precios;
    }

    /**
     * El parrafo unido de la notificacion que la masiva le manda al dueño.
     *
     * @param  \App\Models\MasiveUpdate $masiva
     * @param  \App\Models\User         $dueno
     * @return \App\Notifications\GlobalNotification
     */
    private function notificacion_de($masiva, $dueno)
    {
        $enviada = null;

        MasiveUpdateHelper::notify_result($masiva, true);

        Notification::assertSentTo($dueno, GlobalNotification::class, function ($notificacion) use (&$enviada) {
            $enviada = $notificacion;
            return true;
        });

        return $enviada;
    }

    /* ------------------------------------------------------------------------------------------
     * Tests
     * ---------------------------------------------------------------------------------------- */

    /**
     * El caso del ticket #204: price null -> 23200 en el historial de la masiva mientras la lectura
     * del articulo sigue en null. Despues de la masiva, lo que dice el historial de cada articulo
     * tiene que ser lo que se lee en la base.
     *
     * @test
     */
    public function el_historial_de_la_masiva_no_dice_que_el_precio_paso_a_un_valor_que_la_base_no_tiene()
    {
        $c = $this->comercio_con_margen_y_manual();

        $masiva = $this->correr($this->masiva_por_seleccion($c['dueno'], array_merge($c['margen'], $c['manual']), [
            ['type' => 'number', 'key' => 'set_price', 'value' => 23200],
        ]));

        $this->assertSame('completed', $masiva->status);

        $precios = $this->precios_de(array_merge($c['margen'], $c['manual']));

        foreach (DB::table('masive_update_article')->where('masive_update_id', $masiva->id)->get() as $fila) {

            $cambios = json_decode($fila->changes_json, true);

            if (!isset($cambios['price'])) {
                continue;
            }

            $this->assertEquals(
                $cambios['price']['new'],
                $precios[(int) $fila->article_id],
                'El historial dice que el articulo ' . $fila->article_id . ' paso a ' . $cambios['price']['new']
                    . ' y la base lo lee en ' . var_export($precios[(int) $fila->article_id], true) . '.'
            );
        }
    }

    /**
     * CA1: por seleccion. Los dos de margen no cambian ni se cuentan; los dos manuales si.
     *
     * @test
     */
    public function por_seleccion_el_precio_manual_no_se_cuenta_en_el_articulo_cuyo_margen_manda()
    {
        $c = $this->comercio_con_margen_y_manual();

        $antes = $this->precios_de($c['margen']);

        $masiva = $this->correr($this->masiva_por_seleccion($c['dueno'], array_merge($c['margen'], $c['manual']), [
            ['type' => 'number', 'key' => 'set_price', 'value' => 23200],
        ]));

        $this->assertSame($antes, $this->precios_de($c['margen']), 'El precio de los de margen no cambia.');

        foreach ($this->precios_de($c['manual']) as $precio) {
            $this->assertEquals(23200, $precio, 'Los de precio manual efectivo si cambian.');
        }

        $this->assertSame(2, (int) $masiva->affected_count, 'Se cuentan solo los dos que cambiaron.');
        $this->assertSame(2, (int) $masiva->changes_count, 'Un cambio de precio por cada uno de los dos.');

        $manuales = $c['manual'];
        sort($manuales);

        $this->assertSame(
            array_map('intval', $manuales),
            $this->ids_con_precio_en_el_historial($masiva->id),
            'El historial de la masiva solo guarda el precio de los que cambiaron.'
        );

        $avisos = $this->avisos_de($masiva);

        $this->assertSame(2, isset($avisos['precio_manual_descartado']) ? (int) $avisos['precio_manual_descartado'] : null, 'El aviso cuenta los dos de margen.');
    }

    /**
     * CA2: por filtro, con la mezcla. Mismo resultado que por seleccion.
     *
     * @test
     */
    public function por_filtro_cambia_el_de_precio_manual_efectivo_y_no_cuenta_el_de_margen()
    {
        $c = $this->comercio_con_margen_y_manual();

        $antes = $this->precios_de($c['margen']);

        $masiva = $this->correr($this->masiva_por_filtro($c['dueno'], $c['proveedor'], [
            ['type' => 'number', 'key' => 'set_price', 'value' => 23200],
        ]));

        $this->assertSame('completed', $masiva->status);
        $this->assertSame($antes, $this->precios_de($c['margen']), 'El precio de los de margen no cambia.');

        foreach ($this->precios_de($c['manual']) as $precio) {
            $this->assertEquals(23200, $precio);
        }

        $this->assertSame(2, (int) $masiva->affected_count);
        $this->assertSame(2, (int) $masiva->changes_count);

        $avisos = $this->avisos_de($masiva);

        $this->assertSame(2, isset($avisos['precio_manual_descartado']) ? (int) $avisos['precio_manual_descartado'] : null);
    }

    /**
     * CA3: no-op total. Todos con margen: 0 afectados, 0 cambios, historial vacio, y el aviso dice
     * que no cambio ninguno y que se puede hacer.
     *
     * @test
     */
    public function si_todos_tienen_margen_la_masiva_termina_sin_cambios_y_lo_dice()
    {
        Notification::fake();

        $c = $this->comercio_con_margen_y_manual();

        $masiva = $this->correr($this->masiva_por_seleccion($c['dueno'], $c['margen'], [
            ['type' => 'number', 'key' => 'set_price', 'value' => 23200],
        ]));

        $this->assertSame(0, (int) $masiva->affected_count);
        $this->assertSame(0, (int) $masiva->changes_count);
        $this->assertSame(0, DB::table('masive_update_article')->where('masive_update_id', $masiva->id)->count(), 'Sin historial: no se cambio nada.');

        $notificacion = $this->notificacion_de($masiva, $c['dueno']);

        $this->assertSame('La actualización masiva de artículos terminó sin cambiar ningún artículo', $notificacion->message_text);
        $this->assertSame('warning', $notificacion->color_variant);

        $texto = implode(' ', $notificacion->info_to_show[0]['parrafos']);

        $this->assertStringContainsString('Precio manual', $texto, 'El aviso nombra lo que no se aplico.');
        $this->assertStringContainsString('2 artículos', $texto, 'El aviso dice a cuantos no se les aplico.');
        $this->assertStringContainsString('Precio final', $texto, 'El aviso dice que puede hacer la persona.');
        $this->assertStringContainsString('Registros afectados: 0', $texto);
    }

    /**
     * CA4: comercio con listas de precio y sin lista «Precio final»: el precio de las listas sale del
     * costo y el precio manual no las mueve. El de margen no conserva el precio (se descarta, como en
     * CA1); el que no tiene margen conserva la columna `price` (se cuenta, es lo que quedo guardado)
     * pero la masiva avisa que no modifica las listas. Las listas quedan exactamente como estaban.
     *
     * @test
     */
    public function con_listas_de_precio_avisa_que_el_precio_manual_no_mueve_las_listas_y_las_deja_intactas()
    {
        $dueno = $this->crear_dueno(['listas_de_precio' => 1]);
        $this->crear_lista($dueno, 'Negocio', 10, 1);
        $this->crear_lista($dueno, 'Tienda Nube', 25, 2);

        $con_margen = $this->crear_articulo($dueno, ['cost' => 1000, 'percentage_gain' => 20])->id;
        $sin_margen = $this->crear_articulo($dueno, ['cost' => 2000, 'apply_provider_percentage_gain' => 0])->id;
        $ids = [$con_margen, $sin_margen];

        $this->calentar($ids, $dueno->id);

        $listas_antes = DB::table('article_price_type')->whereIn('article_id', $ids)->orderBy('id')->get()->toArray();

        $this->assertNotEmpty($listas_antes, 'Precondicion: los articulos tienen precios por lista.');
        $this->assertNull($this->precios_de([$con_margen])[$con_margen], 'Precondicion: el de margen no tiene precio manual.');

        $masiva = $this->correr($this->masiva_por_seleccion($dueno, $ids, [
            ['type' => 'number', 'key' => 'set_price', 'value' => 23200],
        ]));

        $this->assertNull($this->precios_de([$con_margen])[$con_margen], 'El de margen no cambia.');
        $this->assertEquals(23200, $this->precios_de([$sin_margen])[$sin_margen], 'El que no tiene margen conserva lo guardado.');

        $this->assertEquals(
            $listas_antes,
            DB::table('article_price_type')->whereIn('article_id', $ids)->orderBy('id')->get()->toArray(),
            'Las listas de precio quedan intactas.'
        );

        $this->assertSame(1, (int) $masiva->affected_count, 'Solo se cuenta el que conservo el precio.');
        $this->assertSame(1, (int) $masiva->changes_count);
        $this->assertSame([(int) $sin_margen], $this->ids_con_precio_en_el_historial($masiva->id));

        $avisos = $this->avisos_de($masiva);

        $this->assertSame(1, isset($avisos['precio_manual_descartado']) ? (int) $avisos['precio_manual_descartado'] : null, 'El aviso cuenta al de margen.');
        $this->assertSame(1, isset($avisos['precio_manual_sin_efecto_en_listas']) ? (int) $avisos['precio_manual_sin_efecto_en_listas'] : null, 'El aviso cuenta al que no mueve las listas.');
    }

    /**
     * CA5: «subir X %» y «bajar X %» el precio manual sobre articulos de margen: el mismo no-op.
     *
     * @test
     */
    public function subir_o_bajar_el_precio_manual_en_un_articulo_de_margen_no_se_cuenta()
    {
        foreach (['increment_price', 'decrement_price'] as $clave) {

            $c = $this->comercio_con_margen_y_manual();

            /* Un precio manual guardado en el articulo de margen: la masiva lo mueve, el recalculo lo anula. */
            DB::table('articles')->whereIn('id', $c['margen'])->update(['price' => 5000]);

            $masiva = $this->correr($this->masiva_por_seleccion($c['dueno'], $c['margen'], [
                ['type' => 'number', 'key' => $clave, 'value' => 10],
            ]));

            $this->assertSame(0, (int) $masiva->affected_count, $clave . ': no se cuenta el articulo.');
            $this->assertSame(0, (int) $masiva->changes_count, $clave . ': no se cuenta el cambio.');
            $this->assertSame([], $this->ids_con_precio_en_el_historial($masiva->id), $clave . ': el historial no guarda el precio.');

            $avisos = $this->avisos_de($masiva);

            $this->assertSame(2, isset($avisos['precio_manual_descartado']) ? (int) $avisos['precio_manual_descartado'] : null, $clave . ': el aviso cuenta los dos.');
        }
    }
}
