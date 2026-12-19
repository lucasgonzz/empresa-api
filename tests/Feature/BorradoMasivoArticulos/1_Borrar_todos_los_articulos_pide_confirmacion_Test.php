<?php

namespace Tests\Feature\BorradoMasivoArticulos;

use App\Models\Article;
use Illuminate\Support\Facades\Queue;
use Tests\EmpresaTestCase;

/**
 * Misión cali-borrar-articulos-filtrados: borrar TODOS los artículos activos ya no se bloquea
 * de forma definitiva; el endpoint `PUT api/delete/article` exige confirmación explícita con
 * `confirm_delete_all`. Las demás protecciones (filtro sin criterios, selección sin ids) no
 * se saltean con el flag.
 *
 * @group borrado-masivo-articulos
 */
class Borrar_todos_los_articulos_pide_confirmacion_Test extends EmpresaTestCase
{
    /** @var int Dueño autenticado del test. */
    protected $user_id;

    /** @var int[] IDs de los artículos creados por el test (todos los activos del dueño). */
    protected $ids = [];

    /**
     * Deja al dueño con exactamente 3 artículos activos (el resto del fixture pasa a
     * inactivo dentro de la transacción del test) para que "todos" sea un lote síncrono.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->user_id = (int) auth()->id();

        Article::where('user_id', $this->user_id)->update(['status' => 'inactive']);

        for ($i = 1; $i <= 3; $i++) {
            $articulo = Article::create([
                'name'    => 'ZZ borrar todos ' . $i . ' ' . uniqid(),
                'user_id' => $this->user_id,
                'status'  => 'active',
            ]);
            $this->ids[] = (int) $articulo->id;
        }
    }

    /** @test */
    public function sin_el_flag_borrar_todos_devuelve_422_con_codigo_y_total_y_no_borra_nada()
    {
        $respuesta = $this->putJson('api/delete/article', ['models_id' => $this->ids]);

        $respuesta->assertStatus(422);
        $respuesta->assertJson([
            'message' => 'Vas a eliminar TODOS los artículos. Confirmá para continuar.',
            'code'    => 'delete_all_requires_confirmation',
            'total'   => 3,
        ]);
        $this->assertSame(3, Article::whereIn('id', $this->ids)->count());
    }

    /** @test */
    public function con_flag_falso_tambien_pide_confirmacion()
    {
        $respuesta = $this->putJson('api/delete/article', [
            'models_id'          => $this->ids,
            'confirm_delete_all' => false,
        ]);

        $respuesta->assertStatus(422);
        $respuesta->assertJsonPath('code', 'delete_all_requires_confirmation');
        $this->assertSame(3, Article::whereIn('id', $this->ids)->count());
    }

    /** @test */
    public function con_el_flag_verdadero_borra_todos_los_articulos()
    {
        Queue::fake();

        $respuesta = $this->putJson('api/delete/article', [
            'models_id'          => $this->ids,
            'confirm_delete_all' => true,
        ]);

        $respuesta->assertStatus(200);
        $this->assertSame(0, Article::whereIn('id', $this->ids)->count());
    }

    /** @test */
    public function el_flag_no_saltea_la_proteccion_de_filtro_sin_criterios()
    {
        Queue::fake();

        $respuesta = $this->putJson('api/delete/article', [
            'from_filter'        => 1,
            'filter_form'        => [],
            'confirm_delete_all' => true,
        ]);

        $respuesta->assertStatus(422);
        $respuesta->assertJsonMissing(['code' => 'delete_all_requires_confirmation']);
        $this->assertSame(3, Article::whereIn('id', $this->ids)->count());
    }

    /** @test */
    public function el_flag_no_saltea_la_proteccion_de_seleccion_manual_sin_ids()
    {
        $respuesta = $this->putJson('api/delete/article', [
            'models_id'          => [],
            'confirm_delete_all' => true,
        ]);

        $respuesta->assertStatus(422);
        $respuesta->assertJson(['message' => 'No se permite eliminar sin selección de registros.']);
        $this->assertSame(3, Article::whereIn('id', $this->ids)->count());
    }
}
