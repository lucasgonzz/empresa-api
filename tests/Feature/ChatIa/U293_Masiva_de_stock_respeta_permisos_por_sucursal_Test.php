<?php

namespace Tests\Feature\ChatIa;

use App\Events\BackgroundProcessUpdated;
use App\Http\Controllers\Helpers\MasiveUpdateHelper;
use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaActualizacionMasivaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\RespuestaDeCargaIa;
use App\Http\Controllers\Helpers\masivas\EjecucionPorTandasHelper as Tandas;
use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Category;
use App\Models\ExtencionEmpresa;
use App\Models\MasiveUpdate;
use App\Models\PermissionEmpresa;
use App\Models\User;
use App\Notifications\GlobalNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Misión stock-masivo-sucursales, U293 — la corrección de stock por sucursal respeta
 * `article.edit_stock` y `article.edit_stock_only_sucursal` (el mismo criterio que la pantalla), al
 * proponer, al confirmar, al aplicar desde el listado y al revertir.
 *
 * Escenario: dos sucursales A y B; Art1 -3/-2 y Art2 0/-4.
 *
 * @group chat-ia
 */
class U293_Masiva_de_stock_respeta_permisos_por_sucursal_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User Dueño del negocio del test. */
    protected $comercio;

    /** @var Address */
    protected $a;

    /** @var Address */
    protected $b;

    /** @var Article */
    protected $art1;

    /** @var Article */
    protected $art2;

    /**
     * Negocio, sucursales y artículos con stock cargado por movimientos reales.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => null]);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'             => 'zz Comercio U293',
            'company_name'     => 'zz Impresiones U293',
            'email'            => 'u293-' . uniqid() . '@test.local',
            'password'         => Hash::make('secret'),
            'agente_confianza' => 'cauteloso',
        ]);

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (!$extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Agentes de IA']);
        }

        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');

        $this->entrar($this->comercio);

        $this->a = Address::create(['street' => 'zz U293 Centro', 'user_id' => $this->comercio->id, 'default_address' => 1]);
        $this->b = Address::create(['street' => 'zz U293 Norte', 'user_id' => $this->comercio->id]);

        $this->art1 = $this->articulo('Art1', -3, -2);
        $this->art2 = $this->articulo('Art2', 0, -4);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  User  $persona
     * @return void
     */
    protected function entrar(User $persona)
    {
        Auth::forgetGuards();
        $this->actingAs($persona, 'web');
    }

    /**
     * @param  string  $nombre
     * @param  float  $en_a
     * @param  float  $en_b
     * @return Article
     */
    protected function articulo($nombre, $en_a, $en_b)
    {
        $articulo = Article::create(['name' => 'zz U293 ' . $nombre, 'user_id' => $this->comercio->id, 'status' => 'active', 'cost' => 100]);

        foreach ([[$this->a, $en_a], [$this->b, $en_b]] as $fila) {
            $this->postJson('api/stock-movement', [
                'model_id'                     => $articulo->id,
                'amount'                       => $fila[1],
                'to_address_id'                => $fila[0]->id,
                'concepto_stock_movement_name' => 'Creacion de deposito',
            ])->assertStatus(201);
        }

        return $articulo;
    }

    /**
     * Empleado con article.update más los permisos pedidos, asignado a la sucursal A.
     *
     * @param  array  $slugs
     * @return User
     */
    protected function empleado(array $slugs)
    {
        $empleado = User::create([
            'name'       => 'zz Empleado U293',
            'email'      => 'u293-emp-' . uniqid() . '@test.local',
            'password'   => Hash::make('secret'),
            'owner_id'   => $this->comercio->id,
            'address_id' => $this->a->id,
        ]);

        $ids = [];

        foreach (array_merge(['article.update'], $slugs) as $slug) {
            $permiso = PermissionEmpresa::where('slug', $slug)->first();

            if (is_null($permiso)) {
                $permiso = PermissionEmpresa::forceCreate(['name' => $slug, 'slug' => $slug, 'model_name' => 'article']);
            }

            $ids[] = $permiso->id;
        }

        $empleado->permissions()->sync($ids);
        $empleado->load('permissions');

        return $empleado;
    }

    /** @return User El atado a la sucursal A (aunque además tenga edit_stock). */
    protected function solo_su_sucursal()
    {
        return $this->empleado(['article.edit_stock', 'article.edit_stock_only_sucursal']);
    }

    /**
     * Stock en A, en B y total de un artículo.
     *
     * @param  Article  $articulo
     * @param  float  $en_a
     * @param  float  $en_b
     * @return void
     */
    protected function afirmar_stock(Article $articulo, $en_a, $en_b)
    {
        foreach ([[$this->a, $en_a], [$this->b, $en_b]] as $fila) {
            $amount = DB::table('address_article')->where('article_id', $articulo->id)->where('address_id', $fila[0]->id)->value('amount');
            $this->assertSame((float) $fila[1], (float) $amount, $articulo->name . ' en ' . $fila[0]->street);
        }

        $this->assertSame((float) ($en_a + $en_b), (float) DB::table('articles')->where('id', $articulo->id)->value('stock'), $articulo->name . ' total');
    }

    /**
     * @param  User  $persona
     * @param  array  $filtros
     * @return array [respuesta, conversación, assistant]
     */
    protected function proponer(User $persona, array $filtros)
    {
        $this->entrar($persona);

        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $persona->id]);
        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Poné en 0 los negativos', 'estado' => 'listo']);
        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        $respuesta = PropuestaActualizacionMasivaIaHelper::proponer(
            ContextoDeCargaIa::de_la_conversacion($conversation),
            $assistant,
            ['filtros' => $filtros, 'cambios' => [['campo' => 'stock', 'operacion' => 'setear', 'valor' => 0]]]
        );

        return [$respuesta, $conversation, $assistant];
    }

    /** @return array */
    protected function filtro_de_negativos()
    {
        return [['campo' => 'stock', 'operador' => 'menor', 'valor' => 0]];
    }

    /**
     * @param  AiMessageAction  $accion
     * @return string Los renglones «Atención» unidos.
     */
    protected function atencion(AiMessageAction $accion)
    {
        $textos = [];

        foreach ($accion->presentacion['renglones'] as $renglon) {
            if ($renglon['etiqueta'] === 'Atención') {
                $textos[] = $renglon['valor'];
            }
        }

        return implode(' | ', $textos);
    }

    /**
     * «Stock → 0» desde el listado (selección), lanzado por una persona.
     *
     * @param  User  $persona
     * @return MasiveUpdate
     */
    protected function masiva_del_listado(User $persona)
    {
        $ids = [$this->art1->id, $this->art2->id];

        $masiva = MasiveUpdateHelper::create_pending_update($this->comercio->id, $persona->id, 'article', false, [
            'from_filter'        => false,
            'used_filters'       => [['key' => 'Seleccion manual']],
            'update_form'        => [['type' => 'number', 'key' => 'set_stock', 'value' => 0]],
            'models_id'          => $ids,
            'resolved_models_id' => $ids,
            'filter_form'        => [],
        ]);

        MasiveUpdateHelper::process_update($masiva);

        return $masiva->fresh();
    }

    /**
     * @param  MasiveUpdate  $masiva
     * @return string Los párrafos del modal «Resultado».
     */
    protected function resultado(MasiveUpdate $masiva)
    {
        Notification::fake();
        MasiveUpdateHelper::notify_result($masiva, true);

        $enviada = Notification::sent($this->comercio, GlobalNotification::class)->last();

        return implode(' ', $enviada->info_to_show[0]['parrafos']);
    }

    /**
     * El agente, con un empleado atado a la sucursal A: avisa antes y sólo corrige la suya.
     *
     * @test
     */
    public function el_agente_solo_corrige_la_sucursal_del_empleado_y_lo_avisa()
    {
        $empleado = $this->solo_su_sucursal();

        list($respuesta, $conversation, $assistant) = $this->proponer($empleado, $this->filtro_de_negativos());

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        $accion = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertSame(1, (int) $accion->datos['total_estimado'], 'Art2 sólo tiene negativo en la sucursal ajena.');
        $this->assertStringContainsString('zz U293 Norte', $this->atencion($accion));
        $this->assertStringContainsString('zz U293 Norte', implode(' | ', $respuesta['avisos']));

        $assistant->estado = 'listo';
        $assistant->save();

        Queue::fake();
        Event::fake([BackgroundProcessUpdated::class]);
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00'));

        // El chat por HTTP es sólo del dueño (SoloElDuenoIa): la confirmación del empleado va por el helper.
        PropuestaActualizacionMasivaIaHelper::ejecutar(ContextoDeCargaIa::de_la_conversacion($conversation), AiMessageAction::find($respuesta['tarjeta_id']));

        $masiva = MasiveUpdate::where('user_id', $this->comercio->id)->orderBy('id', 'DESC')->first();

        for ($i = 0; $i < 10 && in_array($masiva->fresh()->status, ['pending', 'processing'], true); $i++) {
            $estado = Tandas::estado($masiva->fresh());
            Carbon::setTestNow(Carbon::createFromTimestamp(max(now()->timestamp, $estado['no_antes'])));
            Tandas::ejecutar($masiva->id, $estado['cursor'], $estado['generacion']);
        }

        $this->assertSame('completed', $masiva->fresh()->status);
        $this->afirmar_stock($this->art1, 0, -2);
        $this->afirmar_stock($this->art2, 0, -4);
    }

    /**
     * El agente, sin permiso para editar stock (o sin negativos en su sucursal): error, sin tarjeta.
     *
     * @test
     */
    public function el_agente_no_arma_la_tarjeta_si_la_persona_no_puede_cambiar_nada()
    {
        $sin_permiso = $this->empleado([]);
        $antes = AiMessageAction::count();

        list($respuesta) = $this->proponer($sin_permiso, $this->filtro_de_negativos());

        $this->assertTrue(RespuestaDeCargaIa::es_negativa($respuesta), json_encode($respuesta));
        $this->assertStringContainsString('no puede', $respuesta['error']);
        $this->assertSame($antes, AiMessageAction::count());
    }

    /**
     * «Stock → 0» sin el filtro de stock (no se convierte): también avisa antes.
     *
     * @test
     */
    public function el_agente_avisa_el_permiso_tambien_sin_el_filtro_de_negativos()
    {
        $categoria = Category::create(['name' => 'zz Cat U293 ' . uniqid(), 'user_id' => $this->comercio->id]);
        DB::table('articles')->whereIn('id', [$this->art1->id, $this->art2->id])->update(['category_id' => $categoria->id]);

        list($respuesta) = $this->proponer($this->solo_su_sucursal(), [['campo' => 'categoria', 'operador' => 'igual', 'valor' => $categoria->name]]);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));
        $this->assertStringContainsString('no puede', $this->atencion(AiMessageAction::find($respuesta['tarjeta_id'])));
    }

    /**
     * El listado, con el empleado atado a A: sólo su sucursal, y el resultado lo dice.
     *
     * @test
     */
    public function el_listado_solo_corrige_la_sucursal_del_empleado_y_lo_avisa()
    {
        $masiva = $this->masiva_del_listado($this->solo_su_sucursal());

        $this->afirmar_stock($this->art1, 0, -2);
        $this->afirmar_stock($this->art2, 0, -4);
        $this->assertSame(1, (int) $masiva->affected_count);
        $this->assertStringContainsString('no puede', $this->resultado($masiva));
    }

    /**
     * El listado, con un empleado sin edit_stock: no cambia nada y lo dice.
     *
     * @test
     */
    public function el_listado_no_cambia_nada_sin_permiso_de_stock()
    {
        $masiva = $this->masiva_del_listado($this->empleado([]));

        $this->afirmar_stock($this->art1, -3, -2);
        $this->afirmar_stock($this->art2, 0, -4);
        $this->assertSame(0, (int) $masiva->affected_count);
        $this->assertStringContainsString('no puede', $this->resultado($masiva));
    }

    /**
     * La reversión también respeta el permiso de quien revierte.
     *
     * @test
     */
    public function revertir_no_toca_las_sucursales_ajenas_y_lo_avisa()
    {
        $masiva = $this->masiva_del_listado($this->comercio);

        $this->afirmar_stock($this->art1, 0, 0);
        $this->afirmar_stock($this->art2, 0, 0);

        $reversion = MasiveUpdateHelper::create_pending_revert($masiva, $this->solo_su_sucursal()->id);
        MasiveUpdateHelper::process_revert($reversion, $masiva->fresh());

        $this->afirmar_stock($this->art1, -3, 0);
        $this->afirmar_stock($this->art2, 0, 0);
        $this->assertStringContainsString('no puede', $this->resultado($reversion->fresh()));
    }
}
