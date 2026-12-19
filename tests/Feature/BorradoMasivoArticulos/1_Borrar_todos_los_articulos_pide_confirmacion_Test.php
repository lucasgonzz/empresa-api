<?php

namespace Tests\Feature\BorradoMasivoArticulos;

use App\Models\Article;
use App\Jobs\ProcessDeleteModelsJob;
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
    public function con_el_flag_verdadero_encola_el_borrado_de_todos_los_articulos()
    {
        // Umbral de segundo plano = 1: con 3 artículos el borrado va por la cola, igual que hoy.
        Queue::fake();

        $respuesta = $this->putJson('api/delete/article', [
            'models_id'          => $this->ids,
            'confirm_delete_all' => true,
        ]);

        $respuesta->assertStatus(200);
        $respuesta->assertJson(['queued' => true, 'queued_count' => 3]);

        Queue::assertPushed(ProcessDeleteModelsJob::class, 1);
    }

    /** @test */
    public function con_el_flag_verdadero_y_un_solo_articulo_activo_lo_borra_en_el_momento()
    {
        // Dejamos un solo artículo activo: el borrado es síncrono y se puede verificar el estado final.
        $unico = array_shift($this->ids);
        Article::whereIn('id', $this->ids)->update(['status' => 'inactive']);

        $sin_flag = $this->putJson('api/delete/article', ['models_id' => [$unico]]);
        $sin_flag->assertStatus(422);
        $sin_flag->assertJson(['code' => 'delete_all_requires_confirmation', 'total' => 1]);
        $this->assertNotNull(Article::find($unico));

        $respuesta = $this->putJson('api/delete/article', [
            'models_id'          => [$unico],
            'confirm_delete_all' => true,
        ]);

        $respuesta->assertStatus(200);
        // Article usa SoftDeletes: el borrado deja deleted_at.
        $this->assertNull(Article::find($unico));
        $this->assertNotNull(Article::onlyTrashed()->find($unico));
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
