<?php

namespace Tests\Feature\MercadoLibre;

use App\Models\Article;
use App\Models\SyncToMeliArticle;
use App\Models\User;
use Carbon\Carbon;

/**
 * Misión meli-salientes-errores (10/12/2026): Mercado Libre → Publicaciones (salientes).
 *
 * Fija las reglas nuevas del listado:
 * - Paginado del día con `per_page` (sin él, el array de siempre).
 * - "Error corregido": un error con una exitosa POSTERIOR del mismo artículo y usuario.
 * - "Error vigente": el último resultado final (exitosa o error) del artículo es un error y el
 *   artículo no está en la papelera. Una sola fila por artículo.
 * - Resumen de las tarjetas (errores vigentes y publicaciones sincronizadas).
 *
 * PHP 7.4: sin match, ?->, str_contains, argumentos nombrados ni union types.
 */
class SalientesTest extends MercadoLibreTestCase
{
    // ------------------------------------------------------------------ escenario

    /**
     * Día de referencia a las 10:00, corrido `$dias_atras` hacia atrás.
     *
     * @param int $dias_atras
     * @return Carbon
     */
    private function hace($dias_atras)
    {
        return Carbon::today()->setTime(10, 0)->subDays($dias_atras);
    }

    /**
     * Fecha (Y-m-d) de hace `$dias_atras` días.
     *
     * @param int $dias_atras
     * @return string
     */
    private function fecha($dias_atras)
    {
        return $this->hace($dias_atras)->format('Y-m-d');
    }

    /** @var int|null Id del usuario ajeno de este test. */
    private $otro_usuario = null;

    /**
     * Id de un usuario que no es el dueño. Tiene que existir: `articles.user_id` tiene clave foránea.
     * Se crea adentro de la transacción del test (se revierte al terminar).
     *
     * @return int
     */
    private function otro_usuario_id()
    {
        if (is_null($this->otro_usuario)) {
            $this->otro_usuario = (int) User::forceCreate([
                'name'     => 'Otro comercio de prueba',
                'email'    => 'otro-'.uniqid().'@comerciocity.test',
                'password' => 'sin-login',
            ])->id;
        }

        return $this->otro_usuario;
    }

    /**
     * Fila de sincronización con la fecha pedida.
     *
     * @param Article $article
     * @param string $status
     * @param int $dias_atras
     * @param int|null $user_id Null = el del artículo.
     * @return int Id de la fila.
     */
    private function fila(Article $article, $status, $dias_atras, $user_id = null)
    {
        return (int) SyncToMeliArticle::create([
            'article_id'    => $article->id,
            'user_id'       => is_null($user_id) ? $article->user_id : $user_id,
            'status'        => $status,
            'error_message' => $status === 'error' ? 'Mercado Libre rechazó la publicación.' : null,
            'created_at'    => $this->hace($dias_atras),
        ])->id;
    }

    /**
     * Arma el escenario E del plan. Los ids quedan crecientes en el orden de creación.
     *
     * @return array<string, int> Ids de las filas por nombre.
     */
    private function escenario()
    {
        SyncToMeliArticle::where('user_id', $this->owner->id)->delete();

        $ids = [];

        // A: dos errores y después salió bien.
        $a = $this->articulo_ml(null, [], false);
        $ids['a_error_1'] = $this->fila($a, 'error', 2);
        $ids['a_error_2'] = $this->fila($a, 'error', 1);
        $ids['a_exitosa'] = $this->fila($a, 'exitosa', 0);

        // B: error y un reintento todavía en cola.
        $b = $this->articulo_ml(null, [], false);
        $ids['b_error'] = $this->fila($b, 'error', 2);
        $ids['b_pendiente'] = $this->fila($b, 'pendiente', 0);

        // C: salió bien y después falló.
        $c = $this->articulo_ml(null, [], false);
        $ids['c_exitosa'] = $this->fila($c, 'exitosa', 1);
        $ids['c_error'] = $this->fila($c, 'error', 0);

        // D y D2: errores de artículos que están en la papelera.
        $d = $this->articulo_ml(null, [], false);
        $ids['d_error'] = $this->fila($d, 'error', 2);
        $d->delete();
        $d2 = $this->articulo_ml(null, [], false);
        $ids['d2_error'] = $this->fila($d2, 'error', 2);
        $d2->delete();

        // E: dos errores seguidos sin corregir.
        $e = $this->articulo_ml(null, [], false);
        $ids['e_error_1'] = $this->fila($e, 'error', 3);
        $ids['e_error_2'] = $this->fila($e, 'error', 2);

        // G: la exitosa posterior es de OTRO usuario, no corrige.
        $g = $this->articulo_ml(null, [], false);
        $ids['g_error'] = $this->fila($g, 'error', 1);
        $ids['g_exitosa_ajena'] = $this->fila($g, 'exitosa', 1, $this->otro_usuario_id());

        // F: artículo y error de otro usuario.
        $f = $this->articulo_ml(null, ['user_id' => $this->otro_usuario_id()], false);
        $ids['f_error'] = $this->fila($f, 'error', 1);

        return $ids;
    }

    /**
     * Filas de un `models` (array o paginador) indexadas por id.
     *
     * @param array<int, array<string, mixed>> $filas
     * @return array<int, array<string, mixed>>
     */
    private function por_id(array $filas)
    {
        $resultado = [];

        foreach ($filas as $fila) {
            $resultado[(int) $fila['id']] = $fila;
        }

        return $resultado;
    }

    /**
     * Ids que devuelve `POST global-search/sync_to_meli_article` filtrando la columna "Estado".
     *
     * @param string $texto
     * @return array<int, int>
     */
    private function ids_por_estado($texto)
    {
        $respuesta = $this->postJson('api/global-search/sync_to_meli_article?page=1', [
            'query_value'    => '',
            'props'          => [],
            'relation_props' => [],
            'extra_filters'  => [],
            'filters'        => [['key' => 'status', 'type' => 'text', 'que_contenga' => $texto]],
            'conector'       => 'or',
            'per_page'       => 200,
        ]);

        $respuesta->assertStatus(200);

        $ids = [];
        foreach ($respuesta->json('models.data') as $encontrado) {
            $ids[] = (int) $encontrado['id'];
        }

        return $ids;
    }

    // ------------------------------------------------------------------ tests

    /** CA1 */
    public function test_el_listado_del_dia_viene_paginado_con_per_page()
    {
        $this->escenario();
        $url = '/api/sync-to-meli-article/from-date/'.$this->fecha(0);

        $pagina_1 = $this->getJson($url.'?per_page=2&page=1')->assertStatus(200);
        $this->assertSame(3, $pagina_1->json('models.total'));
        $this->assertSame(2, $pagina_1->json('models.last_page'));
        $this->assertCount(2, $pagina_1->json('models.data'));

        $pagina_2 = $this->getJson($url.'?per_page=2&page=2')->assertStatus(200);
        $this->assertCount(1, $pagina_2->json('models.data'));

        // Sin `per_page` la respuesta sigue siendo el array de siempre.
        $sin_paginar = $this->getJson($url)->assertStatus(200);
        $this->assertCount(3, $sin_paginar->json('models'));
        $this->assertArrayHasKey(0, $sin_paginar->json('models'));
    }

    /** CA2 */
    public function test_un_error_seguido_de_una_exitosa_del_mismo_articulo_viene_como_corregido()
    {
        $ids = $this->escenario();

        $respuesta = $this->getJson('/api/sync-to-meli-article/from-date/'.$this->fecha(3).'/'.$this->fecha(0))
            ->assertStatus(200);
        $filas = $this->por_id($respuesta->json('models'));

        foreach (['a_error_1', 'a_error_2'] as $nombre) {
            $this->assertSame(true, $filas[$ids[$nombre]]['error_corregido'] ?? null, $nombre);
        }

        foreach (['b_error', 'c_error', 'e_error_1', 'e_error_2', 'g_error', 'a_exitosa'] as $nombre) {
            $this->assertSame(false, $filas[$ids[$nombre]]['error_corregido'] ?? null, $nombre);
        }
    }

    /** CA3 */
    public function test_el_filtro_de_estado_distingue_error_corregido_de_con_error()
    {
        $ids = $this->escenario();

        $corregidos = $this->ids_por_estado('error corregido');
        sort($corregidos);
        $this->assertSame([$ids['a_error_1'], $ids['a_error_2']], $corregidos);

        $con_error = $this->ids_por_estado('con error');
        $this->assertNotContains($ids['a_error_1'], $con_error);
        $this->assertNotContains($ids['a_error_2'], $con_error);

        foreach (['b_error', 'c_error', 'e_error_1', 'e_error_2', 'g_error'] as $nombre) {
            $this->assertContains($ids[$nombre], $con_error, $nombre);
        }
    }

    /** CA4 */
    public function test_errores_vigentes_trae_una_fila_por_articulo_sin_corregir()
    {
        $ids = $this->escenario();

        $respuesta = $this->getJson('/api/sync-to-meli-article/errores-vigentes?per_page=50&page=1')
            ->assertStatus(200);
        $this->assertSame(4, $respuesta->json('models.total'));

        $devueltos = [];
        foreach ($respuesta->json('models.data') as $fila) {
            $devueltos[] = (int) $fila['id'];
            $this->assertSame(false, $fila['error_corregido'] ?? null);
            $this->assertNotEmpty($fila['article']);
        }

        // Orden: created_at DESC y, a igual fecha, id DESC.
        $this->assertSame([$ids['c_error'], $ids['g_error'], $ids['e_error_2'], $ids['b_error']], $devueltos);

        $pagina_2 = $this->getJson('/api/sync-to-meli-article/errores-vigentes?per_page=3&page=2')
            ->assertStatus(200);
        $this->assertCount(1, $pagina_2->json('models.data'));
        $this->assertSame(2, $pagina_2->json('models.last_page'));
    }

    /** CA5 */
    public function test_resumen_cuenta_errores_vigentes_y_publicaciones_sincronizadas()
    {
        $this->escenario();

        $antes = $this->getJson('/api/sync-to-meli-article/resumen')->assertStatus(200);
        $this->assertSame(4, $antes->json('resumen.errores_vigentes'));
        $base = $antes->json('resumen.publicaciones_sincronizadas');
        $this->assertIsInt($base);

        // Cuentan: vinculadas y no cerradas (pausadas incluidas).
        $this->articulo_ml(null, ['me_li_id' => 'MLA9001', 'meli_status' => 'active'], false);
        $this->articulo_ml(null, ['me_li_id' => 'MLA9002', 'meli_status' => null], false);
        $this->articulo_ml(null, ['me_li_id' => 'MLA9003', 'meli_status' => 'paused'], false);

        // No cuentan: cerrada, sin id, id vacío, desmarcada, en papelera y de otro usuario.
        $this->articulo_ml(null, ['me_li_id' => 'MLA9004', 'meli_status' => 'closed'], false);
        $this->articulo_ml(null, ['me_li_id' => null], false);
        $this->articulo_ml(null, ['me_li_id' => ''], false);
        $this->articulo_ml(null, ['me_li_id' => 'MLA9005', 'mercado_libre' => 0], false);
        $this->articulo_ml(null, ['me_li_id' => 'MLA9006'], false)->delete();
        $this->articulo_ml(null, ['me_li_id' => 'MLA9007', 'user_id' => $this->otro_usuario_id()], false);

        $despues = $this->getJson('/api/sync-to-meli-article/resumen')->assertStatus(200);
        $this->assertSame($base + 3, $despues->json('resumen.publicaciones_sincronizadas'));
    }

    /** CA6 */
    public function test_la_cola_de_la_cuenta_cuenta_errores_con_el_mismo_criterio()
    {
        $this->escenario();

        $respuesta = $this->getJson('/api/mercado-libre/cuenta')->assertStatus(200);

        $this->assertSame(4, $respuesta->json('cuenta.cola.errores'));
    }
}
