<?php

namespace Tests\Feature\ChatIa;

use App\Events\BackgroundProcessUpdated;
use App\Http\Controllers\Helpers\asistente_ia\EjecutorAccionesIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PresupuestoDeOperacionesIaHelper;
use App\Jobs\ProcessDeleteModelsJob;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\BackgroundProcess;
use App\Models\Category;
use App\Models\Client;
use App\Models\PermissionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use App\Services\AsistenteIa\Mcp\McpHerramientasHelper;
use App\Services\AsistenteIa\Mcp\McpServidor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Misión agente-borrado-masivo — borrar muchos artículos con UNA sola confirmación.
 *
 * EL CASO REAL (Cali Deco Home, 19/12/2026): el cliente, con el agente en modo "directo", le pidió
 * «eliminá todos los productos» y el agente le pidió confirmar artículo por artículo (una tarjeta
 * `baja` por cada uno, que nunca se auto-confirma). Lo que protege este archivo:
 *
 *  - proponer_borrado_masivo_de_articulos arma UNA tarjeta para todo el conjunto (todos, un filtro o una
 *    lista de ids) con la cantidad, ejemplos reales y el aviso de la Papelera;
 *  - 🔴 sigue sin ejecutarse solo en ningún modo (ni en "directo"): cambia que es UNA confirmación, no N;
 *  - al confirmar se encola por el MISMO camino de la pantalla (ProcessDeleteModelsJob + proceso visible)
 *    y borra SOLO los artículos activos del dueño que la persona vio;
 *  - permiso `article.delete`, conjunto vacío y falta de alcance no arman tarjeta;
 *  - una segunda `proponer_baja` de artículo se redirige a la herramienta masiva;
 *  - el prompt y el registro de herramientas (MCP incluido) lo conocen;
 *  - CA13 (control): la pantalla (`PUT api/delete/article`) no cambia.
 *
 * 🔴 Estos tests se escribieron ANTES que la herramienta: todos menos el CA13 tienen que estar en rojo
 * hasta que se implemente. Sin red: la clave de Anthropic va en null y la cola se falsea donde se encola.
 *
 * PHP 7.4: sin match, str_contains, nullsafe, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class BM1_Borrado_masivo_de_articulos_Test extends TestCase
{
    use DatabaseTransactions;

    /** Nombre de la herramienta nueva. */
    const HERRAMIENTA = 'proponer_borrado_masivo_de_articulos';

    /** @var User Comercio A, en modo directo. */
    protected $comercio;

    /** @var User Comercio B, otro negocio. */
    protected $otro;

    /** @var User Empleado de A CON permiso article.delete. */
    protected $empleado_con_permiso;

    /** @var User Empleado de A SIN permiso article.delete. */
    protected $empleado_sin_permiso;

    /** @var Article[] A1..A3 en "Velas", A4..A5 en "Mantas" (todos activos). */
    protected $articulos = [];

    /** @var Article A6: inactivo. */
    protected $inactivo;

    /** @var Article[] B1 y B2, del otro negocio. */
    protected $ajenos = [];

    /** @var Category */
    protected $velas;

    /** @var Category */
    protected $mantas;

    /**
     * Arma el fixture: A (modo directo) con 5 activos + 1 inactivo, B con 2 activos, y dos empleados de A.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => null]);

        // Comercio A en "directo" a propósito: aun así el borrado masivo espera el sí.
        $this->comercio = User::create([
            'name'             => 'Deco borrado masivo A',
            'company_name'     => 'Deco borrado masivo A',
            'email'            => 'bm1-a-' . uniqid() . '@test.local',
            'password'         => Hash::make('secret'),
            'agente_confianza' => 'directo',
        ]);

        $this->otro = User::create([
            'name'     => 'Otro negocio borrado masivo B',
            'email'    => 'bm1-b-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        $this->velas  = Category::create(['name' => 'Velas', 'user_id' => $this->comercio->id]);
        $this->mantas = Category::create(['name' => 'Mantas', 'user_id' => $this->comercio->id]);

        foreach (['Vela lavanda', 'Vela vainilla', 'Vela sándalo'] as $nombre) {
            $this->articulos[] = $this->articulo($nombre, $this->comercio->id, $this->velas->id);
        }

        foreach (['Manta tejida gris', 'Manta polar beige'] as $nombre) {
            $this->articulos[] = $this->articulo($nombre, $this->comercio->id, $this->mantas->id);
        }

        $this->inactivo = $this->articulo('Vela discontinuada', $this->comercio->id, $this->velas->id, 'inactive');

        $this->ajenos[] = $this->articulo('Ajeno uno', $this->otro->id, null);
        $this->ajenos[] = $this->articulo('Ajeno dos', $this->otro->id, null);

        $this->empleado_con_permiso = $this->empleado(['article.delete']);
        $this->empleado_sin_permiso = $this->empleado(['article.index']);
    }

    /**
     * Crea un artículo.
     *
     * @param  string  $nombre
     * @param  int  $user_id
     * @param  int|null  $category_id
     * @param  string  $status
     * @return Article
     */
    protected function articulo($nombre, $user_id, $category_id, $status = 'active')
    {
        return Article::create([
            'name'            => $nombre,
            'user_id'         => $user_id,
            'status'          => $status,
            'cost'            => 1000,
            'percentage_gain' => 30,
            'category_id'     => $category_id,
        ]);
    }

    /**
     * Empleado de A con los permisos que se le pasen (crea el permiso si la base no lo tiene).
     *
     * @param  array<int,string>  $slugs
     * @return User
     */
    protected function empleado(array $slugs)
    {
        $empleado = User::create([
            'name'       => 'bm1 empleado ' . uniqid(),
            'email'      => 'bm1-emp-' . uniqid() . '@test.local',
            'doc_number' => 'DOC-BM1-' . uniqid(),
            'password'   => Hash::make('secret'),
            'owner_id'   => $this->comercio->id,
        ]);

        $ids = [];

        foreach ($slugs as $slug) {

            $permiso = PermissionEmpresa::where('slug', $slug)->first();

            if (is_null($permiso)) {

                $permiso = PermissionEmpresa::forceCreate([
                    'name'       => 'bm1 ' . $slug,
                    'slug'       => $slug,
                    'model_name' => explode('.', $slug)[0],
                ]);
            }

            $ids[] = (int) $permiso->id;
        }

        $empleado->permissions()->sync($ids);
        $empleado->load('permissions');

        return $empleado;
    }

    /**
     * Conversación de A con el par de mensajes; la persona que escribe puede ser el dueño o un empleado.
     *
     * @param  User|null  $persona
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($persona = null)
    {
        $persona = is_null($persona) ? $this->comercio : $persona;

        $conversation = AiConversation::create([
            'user_id'      => $this->comercio->id,
            'auth_user_id' => $persona->id,
        ]);

        AiMessage::create([
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => 'eliminá todos los productos',
            'estado'             => 'listo',
        ]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'contenido'            => 'Te dejé la tarjeta.',
            'estado'               => 'listo',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Corre una herramienta por el despacho real, como la persona, y devuelve lo que ve el modelo
     * (sin exigir que sea un éxito: los tests de error lo miran).
     *
     * @param  string  $herramienta
     * @param  array  $input
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  User|null  $persona
     * @return array  ['is_error' => bool, 'datos' => array]
     */
    protected function correr($herramienta, array $input, AiConversation $conversation, AiMessage $assistant, $persona = null)
    {
        // Motivo esperado del rojo: la herramienta todavía no existe en el registro.
        $this->assertTrue(HerramientasDeCarga::maneja($herramienta), $herramienta . ' no está registrada en HerramientasDeCarga');

        $this->actingAs(is_null($persona) ? $this->comercio : $persona);

        $resultado = HerramientasDeCarga::ejecutar($herramienta, $input, $conversation, $assistant);

        return [
            'is_error' => (bool) $resultado['is_error'],
            'datos'    => json_decode($resultado['content'], true),
            'crudo'    => $resultado['content'],
        ];
    }

    /**
     * Propone el borrado masivo y exige que haya salido bien.
     *
     * @param  array  $input
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  User|null  $persona
     * @return array  El JSON que ve el modelo.
     */
    protected function proponer(array $input, AiConversation $conversation, AiMessage $assistant, $persona = null)
    {
        $r = $this->correr(self::HERRAMIENTA, $input, $conversation, $assistant, $persona);

        $this->assertFalse($r['is_error'], $r['crudo']);
        $this->assertTrue($r['datos']['ok'], $r['crudo']);

        return $r['datos'];
    }

    /**
     * Confirma la tarjeta como la persona con la cola falsa y devuelve el job que quedó encolado.
     *
     * @param  AiConversation  $conversation
     * @param  int  $tarjeta_id
     * @param  User|null  $persona
     * @return ProcessDeleteModelsJob
     */
    protected function confirmar($conversation, $tarjeta_id, $persona = null)
    {
        $persona = is_null($persona) ? $this->comercio : $persona;

        Queue::fake();
        Event::fake([BackgroundProcessUpdated::class]);

        $this->actingAs($persona);

        $resultado = EjecutorAccionesIaHelper::confirmar($conversation, (int) $tarjeta_id, $persona, function () {
            return 1;
        });

        $this->assertSame(200, $resultado['status'], json_encode($resultado, JSON_UNESCAPED_UNICODE));

        $jobs = Queue::pushed(ProcessDeleteModelsJob::class);
        $this->assertCount(1, $jobs, 'Al confirmar se encola UN solo job de eliminación.');

        return $jobs->first();
    }

    /**
     * Corre el job a mano como en el worker (guard web). Ojo: termina con Auth::logout().
     *
     * @param  ProcessDeleteModelsJob  $job
     * @return void
     */
    protected function correr_job($job)
    {
        Notification::fake();
        Auth::shouldUse('web');
        $job->handle();
    }

    /**
     * Lee de la tarjeta el valor de un renglón por su etiqueta.
     *
     * @param  AiMessageAction  $tarjeta
     * @param  string  $etiqueta
     * @return string[]  Todos los valores de ese renglón.
     */
    protected function renglones_de($tarjeta, $etiqueta)
    {
        $valores = [];

        foreach ($tarjeta->presentacion['renglones'] as $renglon) {

            if ($renglon['etiqueta'] === $etiqueta) {

                $valores[] = $renglon['valor'];
            }
        }

        return $valores;
    }

    /**
     * Ids de los artículos A1..A5 ordenados.
     *
     * @return int[]
     */
    protected function ids_activos_de_a()
    {
        $ids = [];

        foreach ($this->articulos as $articulo) {

            $ids[] = (int) $articulo->id;
        }

        sort($ids);

        return $ids;
    }

    /**
     * CA1 — «Borrá todos»: UNA tarjeta, no una por artículo.
     *
     * @test
     */
    public function todos_arma_una_sola_tarjeta()
    {
        list($conversation, $assistant) = $this->conversacion();

        $r = $this->proponer(['todos' => true], $conversation, $assistant);

        $this->assertSame(5, $r['articulos_alcanzados'], 'Los cinco activos de A: ni el inactivo ni los de B.');

        $this->assertSame(1, AiMessageAction::where('ai_conversation_id', $conversation->id)
            ->where('tipo', AiMessageAction::TIPO_BORRADO_MASIVO_ARTICULOS)
            ->where('estado', 'propuesta')
            ->count());

        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)
            ->where('tipo', AiMessageAction::TIPO_BAJA)
            ->count(), 'Nunca una baja por artículo.');
    }

    /**
     * CA2 — La tarjeta dice cuántos son, da ejemplos reales y avisa de la Papelera.
     *
     * @test
     */
    public function la_tarjeta_dice_cuantos_la_muestra_y_que_van_a_la_papelera()
    {
        list($conversation, $assistant) = $this->conversacion();

        $r = $this->proponer(['todos' => true], $conversation, $assistant);

        $tarjeta = AiMessageAction::findOrFail($r['tarjeta_id']);

        $this->assertSame(['5'], $this->renglones_de($tarjeta, 'Artículos alcanzados'));
        $this->assertSame(['Todos los artículos activos'], $this->renglones_de($tarjeta, 'Filtro'));

        $ejemplos = $this->renglones_de($tarjeta, 'Ejemplo');
        $this->assertGreaterThanOrEqual(1, count($ejemplos));
        $this->assertLessThanOrEqual(5, count($ejemplos));

        $nombres_de_a = [];

        foreach ($this->articulos as $articulo) {

            $nombres_de_a[] = $articulo->name;
        }

        foreach ($ejemplos as $ejemplo) {

            $this->assertContains($ejemplo, $nombres_de_a, 'Cada ejemplo es el nombre real de un artículo de A.');
        }

        $this->assertNotContains('Vela discontinuada', $ejemplos, 'Nunca el inactivo.');
        $this->assertNotContains('Ajeno uno', $ejemplos, 'Nunca los de otro negocio.');

        $atencion = implode(' | ', $this->renglones_de($tarjeta, 'Atención'));
        $this->assertStringContainsString('TODOS los artículos activos', $atencion);

        $this->assertStringContainsString('Papelera', $tarjeta->presentacion['aviso']);
        $this->assertStringContainsString('restaurar', $tarjeta->presentacion['aviso']);

        $this->assertSame($this->ids_activos_de_a(), array_map('intval', $tarjeta->datos['ids']));
    }

    /**
     * CA3 — Ni en modo directo se ejecuta sola (el borrado siempre lo confirma la persona).
     *
     * @test
     */
    public function en_modo_directo_no_se_ejecuta_sola()
    {
        list($conversation, $assistant) = $this->conversacion();

        Queue::fake();

        $r = $this->proponer(['todos' => true], $conversation, $assistant);

        $tarjeta = AiMessageAction::findOrFail($r['tarjeta_id']);

        $this->assertSame('propuesta', $tarjeta->estado, 'Ni en "directo" se aplica sola.');
        Queue::assertNothingPushed();

        foreach ($this->articulos as $articulo) {

            $this->assertNull($articulo->fresh()->deleted_at, 'Nada se borró todavía.');
        }

        // El tipo está en la lista de lo que nunca se auto-confirma y fuera de lo auto-confirmable de los tres modos.
        $this->assertContains(AiMessageAction::TIPO_BORRADO_MASIVO_ARTICULOS, HerramientasDeCarga::NUNCA_AUTO_CONFIRMABLES);

        foreach (['cauteloso', 'directo', 'resuelto'] as $modo) {

            $this->assertNotContains(
                AiMessageAction::TIPO_BORRADO_MASIVO_ARTICULOS,
                HerramientasDeCarga::auto_confirmables_de($modo),
                $modo
            );
        }

        // Y el case de la herramienta no pasa por la puerta de la auto-confirmación.
        $contenido = file_get_contents(app_path('Services/AsistenteIa/HerramientasDeCarga.php'));
        $desde = strpos($contenido, "case '" . self::HERRAMIENTA . "':");

        $this->assertNotFalse($desde, self::HERRAMIENTA . ' no se despacha');

        $hasta = strpos($contenido, 'case ', $desde + 10);
        $bloque = $hasta === false ? substr($contenido, $desde) : substr($contenido, $desde, $hasta - $desde);

        $this->assertStringNotContainsString('quizas_auto_confirmar', $bloque);
    }

    /**
     * CA4 — Al confirmar se borran todos y sólo los del dueño, por el camino de la pantalla.
     *
     * @test
     */
    public function al_confirmar_se_borran_solo_los_del_dueno_por_el_camino_de_la_pantalla()
    {
        list($conversation, $assistant) = $this->conversacion();

        $r = $this->proponer(['todos' => true], $conversation, $assistant);

        $antes = (int) BackgroundProcess::where('user_id', $this->comercio->id)->where('tipo', 'eliminacion_masiva')->max('id');

        $job = $this->confirmar($conversation, $r['tarjeta_id']);

        // El proceso visible nace al encolar: pendiente, con el total.
        $proceso = BackgroundProcess::where('user_id', $this->comercio->id)
            ->where('tipo', 'eliminacion_masiva')
            ->where('id', '>', $antes)
            ->first();

        $this->assertNotNull($proceso, 'Encolar el borrado abre su proceso eliminacion_masiva.');
        $this->assertSame(BackgroundProcess::STATUS_PENDIENTE, $proceso->status);
        $this->assertSame(5, (int) $proceso->total);

        foreach ($this->articulos as $articulo) {

            $this->assertNull($articulo->fresh()->deleted_at, 'Hasta que corre el job no se borra nada.');
        }

        $this->correr_job($job);

        foreach ($this->articulos as $articulo) {

            $this->assertNotNull(Article::onlyTrashed()->find($articulo->id), 'A la Papelera: ' . $articulo->name);
        }

        $this->assertNull($this->inactivo->fresh()->deleted_at, 'El inactivo no entra en "todos".');

        foreach ($this->ajenos as $ajeno) {

            $this->assertNull($ajeno->fresh()->deleted_at, '🔴 Los artículos de OTRO negocio no se tocan nunca.');
        }

        $proceso = $proceso->fresh();
        $this->assertSame(BackgroundProcess::STATUS_COMPLETADO, $proceso->status, (string) $proceso->error_message);
        $this->assertSame(5, (int) $proceso->resultado()['eliminados']);
    }

    /**
     * CA5 — Sin article.delete no arma tarjeta; con el permiso, el empleado queda como autor del borrado.
     *
     * @test
     */
    public function sin_permiso_no_arma_tarjeta_y_el_empleado_con_permiso_queda_como_autor()
    {
        list($conversation_sin, $assistant_sin) = $this->conversacion($this->empleado_sin_permiso);

        $r = $this->correr(self::HERRAMIENTA, ['todos' => true], $conversation_sin, $assistant_sin, $this->empleado_sin_permiso);

        $this->assertFalse($r['datos']['ok'], $r['crudo']);
        $this->assertNotEmpty($r['datos']['error'], $r['crudo']);
        $this->assertStringContainsString('permiso', $r['datos']['error']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation_sin->id)->count());

        list($conversation, $assistant) = $this->conversacion($this->empleado_con_permiso);

        $propuesta = $this->proponer(['todos' => true], $conversation, $assistant, $this->empleado_con_permiso);

        $job = $this->confirmar($conversation, $propuesta['tarjeta_id'], $this->empleado_con_permiso);

        // Los parámetros del job son públicos o protegidos según la clase: se leen por reflexión.
        $reflejo = new \ReflectionObject($job);

        $valores = [];

        foreach (['owner_user_id', 'auth_user_id'] as $propiedad) {

            $this->assertTrue($reflejo->hasProperty($propiedad), 'El job guarda ' . $propiedad);

            $p = $reflejo->getProperty($propiedad);
            $p->setAccessible(true);
            $valores[$propiedad] = (int) $p->getValue($job);
        }

        $this->assertSame((int) $this->comercio->id, $valores['owner_user_id'], 'El dueño de los artículos es A.');
        $this->assertSame((int) $this->empleado_con_permiso->id, $valores['auth_user_id'], 'El autor es el empleado.');
    }

    /**
     * CA6 — Con filtro de categoría alcanza sólo esa categoría.
     *
     * @test
     */
    public function con_filtro_de_categoria_alcanza_solo_esa_categoria()
    {
        list($conversation, $assistant) = $this->conversacion();

        $r = $this->proponer([
            'filtros' => [['campo' => 'categoria', 'operador' => 'igual', 'valor' => 'Velas']],
        ], $conversation, $assistant);

        $this->assertSame(3, $r['articulos_alcanzados'], 'Las tres velas activas (no el inactivo).');

        $tarjeta = AiMessageAction::findOrFail($r['tarjeta_id']);

        $this->assertStringContainsString('Velas', implode(' | ', $this->renglones_de($tarjeta, 'Filtro')));
        $this->assertSame([], $this->renglones_de($tarjeta, 'Atención'), 'No son todos: sin la alerta de "TODOS".');
        $this->assertStringNotContainsString('TODOS los artículos', json_encode($tarjeta->presentacion, JSON_UNESCAPED_UNICODE));

        $job = $this->confirmar($conversation, $r['tarjeta_id']);
        $this->correr_job($job);

        for ($i = 0; $i < 3; $i++) {

            $this->assertNotNull($this->articulos[$i]->fresh()->deleted_at, 'Vela borrada: ' . $this->articulos[$i]->name);
        }

        $this->assertNull($this->articulos[3]->fresh()->deleted_at, 'Las mantas quedan vivas.');
        $this->assertNull($this->articulos[4]->fresh()->deleted_at, 'Las mantas quedan vivas.');
    }

    /**
     * CA7 — Sin artículos que borrar: error claro, sin tarjeta.
     *
     * @test
     */
    public function sin_articulos_responde_que_no_hay_nada_que_borrar()
    {
        // Comercio C sin ningún artículo.
        $vacio = User::create([
            'name'             => 'Comercio vacío BM1',
            'email'            => 'bm1-c-' . uniqid() . '@test.local',
            'password'         => Hash::make('secret'),
            'agente_confianza' => 'directo',
        ]);

        $conversation_c = AiConversation::create(['user_id' => $vacio->id, 'auth_user_id' => $vacio->id]);
        $assistant_c = AiMessage::create([
            'ai_conversation_id'   => $conversation_c->id,
            'rol'                  => 'assistant',
            'contenido'            => '...',
            'estado'               => 'listo',
            'acciones_habilitadas' => true,
        ]);

        $r = $this->correr(self::HERRAMIENTA, ['todos' => true], $conversation_c, $assistant_c, $vacio);

        $this->assertFalse($r['datos']['ok'], $r['crudo']);
        $this->assertNotEmpty($r['datos']['error'], $r['crudo']);
        $this->assertStringContainsString('No hay artículos activos para borrar', $r['datos']['error']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation_c->id)->count());

        // Y en A con un filtro que no alcanza a ninguno.
        list($conversation, $assistant) = $this->conversacion();

        $r = $this->correr(self::HERRAMIENTA, [
            'filtros' => [['campo' => 'categoria', 'operador' => 'igual', 'valor' => 'Velas']],
            'articulo_ids' => [$this->ajenos[0]->id],
        ], $conversation, $assistant);

        $this->assertFalse($r['datos']['ok'], $r['crudo']);
        $this->assertNotEmpty($r['datos']['error'], $r['crudo']);
        $this->assertStringContainsString('No hay artículos activos para borrar', $r['datos']['error']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
    }

    /**
     * CA8 — No suma artículos de otro dueño ni los que entraron después de la tarjeta.
     *
     * @test
     */
    public function no_suma_articulos_de_otro_dueno_ni_los_que_entraron_despues()
    {
        list($conversation, $assistant) = $this->conversacion();

        $r = $this->proponer([
            'articulo_ids' => [$this->articulos[0]->id, $this->ajenos[0]->id],
        ], $conversation, $assistant);

        $this->assertSame(1, $r['articulos_alcanzados'], 'El id de otro dueño queda afuera solo.');

        $tarjeta = AiMessageAction::findOrFail($r['tarjeta_id']);
        $this->assertSame([(int) $this->articulos[0]->id], array_map('intval', $tarjeta->datos['ids']));

        // Una propuesta de "todos" y, antes de confirmar, entra un artículo nuevo.
        $todos = $this->proponer(['todos' => true], $conversation, $assistant);
        $nuevo = $this->articulo('Vela recién cargada', $this->comercio->id, $this->velas->id);

        $job = $this->confirmar($conversation, $todos['tarjeta_id']);
        $this->correr_job($job);

        foreach ($this->articulos as $articulo) {

            $this->assertNotNull($articulo->fresh()->deleted_at, 'Lo que vio la persona se borra.');
        }

        $this->assertNull($nuevo->fresh()->deleted_at, 'Lo que entró después no se borra: nadie lo vio.');
        $this->assertNull($this->ajenos[0]->fresh()->deleted_at, '🔴 El de otro negocio sigue vivo.');
        $this->assertNull($this->ajenos[1]->fresh()->deleted_at);
    }

    /**
     * CA9 — Sin alcance pide cuál; «todos» junto con filtros es un error (nunca borra de más).
     *
     * @test
     */
    public function sin_alcance_pide_cuales_y_todos_con_filtro_es_error()
    {
        list($conversation, $assistant) = $this->conversacion();

        $r = $this->correr(self::HERRAMIENTA, [], $conversation, $assistant);

        $this->assertFalse($r['is_error'], $r['crudo']);
        $this->assertFalse($r['datos']['ok']);
        $this->assertNotEmpty($r['datos']['faltan'], 'Sin todos, filtros ni ids: pregunta qué artículos.');
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());

        // Un filtro vacío por error del modelo NUNCA alcanza el catálogo entero.
        $r = $this->correr(self::HERRAMIENTA, ['filtros' => []], $conversation, $assistant);
        $this->assertNotEmpty($r['datos']['faltan']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());

        $r = $this->correr(self::HERRAMIENTA, [
            'todos'   => true,
            'filtros' => [['campo' => 'categoria', 'operador' => 'igual', 'valor' => 'Velas']],
        ], $conversation, $assistant);

        $this->assertFalse($r['datos']['ok'], $r['crudo']);
        $this->assertNotEmpty($r['datos']['error'], $r['crudo']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
    }

    /**
     * CA10 — Con una baja de artículo pendiente, la segunda baja se redirige a la herramienta masiva;
     * una baja de un cliente sigue armando su tarjeta.
     *
     * @test
     */
    public function una_segunda_baja_de_articulo_se_redirige_al_borrado_masivo()
    {
        list($conversation, $assistant) = $this->conversacion();

        $primera = $this->correr('proponer_baja', [
            'entidad'  => 'article',
            'registro' => $this->articulos[0]->id,
        ], $conversation, $assistant);

        $this->assertFalse($primera['is_error'], $primera['crudo']);

        $segunda = $this->correr('proponer_baja', [
            'entidad'  => 'article',
            'registro' => $this->articulos[1]->id,
        ], $conversation, $assistant);

        $this->assertFalse($segunda['datos']['ok'], 'La segunda baja de artículo no arma otra tarjeta.');
        $this->assertNotEmpty($segunda['datos']['error']);
        $this->assertStringContainsString(self::HERRAMIENTA, $segunda['datos']['error']);

        $this->assertSame(1, AiMessageAction::where('ai_conversation_id', $conversation->id)
            ->where('tipo', AiMessageAction::TIPO_BAJA)
            ->count(), 'Queda una sola tarjeta de baja.');

        // Una baja de OTRA entidad en la misma situación sigue armando su tarjeta.
        $cliente = Client::create(['name' => 'Cliente BM1', 'user_id' => $this->comercio->id]);

        $de_cliente = $this->correr('proponer_baja', [
            'entidad'  => 'client',
            'registro' => $cliente->id,
        ], $conversation, $assistant);

        $this->assertFalse($de_cliente['is_error'], $de_cliente['crudo']);
        $this->assertSame(2, AiMessageAction::where('ai_conversation_id', $conversation->id)
            ->where('tipo', AiMessageAction::TIPO_BAJA)
            ->count());
    }

    /**
     * CA11 — El prompt y la descripción de proponer_baja enseñan la herramienta masiva.
     *
     * @test
     */
    public function el_prompt_y_la_descripcion_lo_ensenan()
    {
        $service = new AsistenteIaService();

        list($conversation) = $this->conversacion();

        $prompts = [];

        foreach (['directo', 'cauteloso'] as $modo) {

            $this->comercio->forceFill(['agente_confianza' => $modo])->save();

            $prompts[$modo] = $service->build_system_prompt($conversation, $this->comercio->fresh(), true);

            $this->assertStringContainsString(self::HERRAMIENTA, $prompts[$modo], $modo);
            $this->assertStringContainsString('UNA sola tarjeta y UNA sola confirmación', $prompts[$modo], $modo);
        }

        $this->assertStringContainsString('proponer_baja, proponer_borrado_masivo_de_articulos y proponer_borrado_por_pantalla', $prompts['directo']);
        $this->assertStringContainsString('DOCE cosas siguen dejando tarjeta SIEMPRE', $prompts['directo']);

        $descripcion = null;

        foreach (HerramientasDeCarga::definiciones() as $definicion) {

            if ($definicion['name'] === 'proponer_baja') {

                $descripcion = $definicion['description'];
            }
        }

        $this->assertNotNull($descripcion);
        $this->assertStringContainsString(self::HERRAMIENTA, $descripcion);
    }

    /**
     * CA12 — Registrada al final de las comunes, destructiva en MCP y contada como masiva de artículos.
     *
     * @test
     */
    public function la_herramienta_esta_registrada_al_final_y_es_destructiva()
    {
        $this->assertTrue(HerramientasDeCarga::maneja(self::HERRAMIENTA));

        $nombres = HerramientasDeCarga::nombres(false);
        $this->assertSame(self::HERRAMIENTA, end($nombres), 'Es la última de las herramientas comunes.');

        $this->assertContains(self::HERRAMIENTA, McpHerramientasHelper::DESTRUCTIVAS);
        $this->assertArrayHasKey(AiMessageAction::TIPO_BORRADO_MASIVO_ARTICULOS, McpServidor::NOMBRES_DE_LO_QUE_SIEMPRE_CONFIRMA);
        $this->assertTrue(PresupuestoDeOperacionesIaHelper::es_de_articulos(
            new AiMessageAction(['tipo' => AiMessageAction::TIPO_BORRADO_MASIVO_ARTICULOS])
        ));
    }

    /**
     * CA13 (CONTROL, pasa hoy) — La pantalla no cambia: dos de tres activos se encolan; todos, 422.
     *
     * @test
     */
    public function la_eliminacion_de_la_pantalla_sigue_igual()
    {
        // Un comercio propio con exactamente tres artículos activos.
        $pantalla = User::create([
            'name'     => 'Comercio pantalla BM1',
            'email'    => 'bm1-p-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        $tres = [];

        foreach (['Pantalla 1', 'Pantalla 2', 'Pantalla 3'] as $nombre) {
            $tres[] = $this->articulo($nombre, $pantalla->id, null);
        }

        Queue::fake();
        Event::fake([BackgroundProcessUpdated::class]);

        $this->actingAs($pantalla, 'web');

        $respuesta = $this->putJson('api/delete/article', ['models_id' => [$tres[0]->id, $tres[1]->id]]);

        $respuesta->assertStatus(200)->assertJson([
            'message'      => 'La eliminación se está procesando en segundo plano',
            'queued'       => true,
            'queued_count' => 2,
        ]);

        $proceso = BackgroundProcess::where('user_id', $pantalla->id)->where('tipo', 'eliminacion_masiva')->first();
        $this->assertNotNull($proceso);
        $this->assertSame(BackgroundProcess::STATUS_PENDIENTE, $proceso->status);

        // Con TODOS los activos, la guarda de la pantalla sigue en pie: desde la misión de borrado total
        // con confirmación, no borra y pide confirmar (code delete_all_requires_confirmation) en vez de
        // rechazar con el mensaje viejo «No se permite eliminar todos los artículos».
        $todos = $this->putJson('api/delete/article', ['models_id' => [$tres[0]->id, $tres[1]->id, $tres[2]->id]]);

        $todos->assertStatus(422)->assertJson([
            'code'  => 'delete_all_requires_confirmation',
            'total' => 3,
        ]);
    }
}
