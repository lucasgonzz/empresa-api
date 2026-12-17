<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\ArticleEquivalenceHelper;
use App\Http\Controllers\Helpers\asistente_ia\ConfianzaDelAgenteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\EjecutorAccionesIaHelper;
use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\PermissionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;

/**
 * Misión asistente-diario-20261217 (tanda B), unidad B5 / W19 — `proponer_equivalencia`: vincular artículos como equivalentes (extensión Autopartes)
 * desde el asistente, con una tarjeta que dice TODO lo que va a quedar equivalente.
 *
 * 🔴 EL CASO REAL. Un dueño de autopartes pidió «sumá estas fichas como equivalentes del MH214». Vincular se puede por la pantalla (y por
 * `proponer_accion_de_pantalla`), pero el asistente no lo usó y contestó que no sabía. La relación es por código compartido: sumar un artículo a otro le
 * da el PRIMER código de la base, y con eso queda equivalente a TODOS los que ya tienen ese código, no sólo a la base. Por eso la tarjeta tiene que
 * nombrarlos, y un texto que encaja con dos fichas (los dos «AKX-35323») nunca se elige: se preguntan todos juntos.
 *
 * Contrato (PLAN §2 B5 y §6 CA16 a CA18):
 *  - CA16: se suma una ficha por id a un artículo cuyo código ya comparte otra ficha → la tarjeta dice el código y la ficha que ya lo tenía; al confirmar
 *    las tres son equivalentes entre sí y no hay filas duplicadas. Si la base no tiene código, va primero el equivalente que sí tiene, para que todos
 *    compartan el mismo (no se inventa un «EQ-» aparte).
 *  - CA17: un texto con dos fichas que lo cumplen no arma tarjeta y ofrece las dos con su id; un artículo que sólo nombra el código en su descripción no
 *    se ofrece como equivalente.
 *  - CA18: sin la extensión, sin `article.update` o con un artículo ajeno hay un error claro y no se escribe nada; en «directo» espera el sí; con un
 *    artículo en el tope de 50 códigos no queda ningún vínculo a medias.
 *
 * Nombres y códigos inventados. Sin red. PHP 7.4.
 *
 * @group chat-ia
 */
class W19_Equivalencia_por_asistente_Test extends EmpresaTestCase
{
    use OtorgaAgentesIa;

    /** @var User */
    protected $dueno;

    /** @var string|null */
    protected $confianza_original = null;

    /** @var array<int,int> Extensiones que este archivo le enganchó al dueño. */
    protected $extensiones = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba-w19', 'recursos_articulos.activo' => false]);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
        $this->confianza_original = $this->dueno->agente_confianza;

        $this->otorgar_agentes_ia($this->dueno);
        $this->dar_extension(VehicleCompatibilityHelper::EXTENSION);

        $this->poner_confianza(ConfianzaDelAgenteIaHelper::CAUTELOSO);

        Auth::forgetGuards();
        $this->actingAs($this->dueno, 'web');
    }

    protected function tearDown(): void
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => $this->confianza_original]);

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * Le da una extensión al dueño (la crea si la base no la tiene) y recarga sus extensiones.
     *
     * @param  string  $slug
     * @return void
     */
    protected function dar_extension($slug)
    {
        $extencion = ExtencionEmpresa::where('slug', $slug)->first() ?: ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');
        $this->extensiones[] = (int) $extencion->id;
    }

    /**
     * Le saca una extensión al dueño y recarga sus extensiones.
     *
     * @param  string  $slug
     * @return void
     */
    protected function quitar_extension($slug)
    {
        $extencion = ExtencionEmpresa::where('slug', $slug)->first();

        if (!is_null($extencion)) {

            $this->dueno->extencions()->detach($extencion->id);
        }

        $this->dueno->load('extencions');
    }

    /**
     * Cambia el modo de confianza del dueño y recarga la instancia.
     *
     * @param  string  $modo
     * @return void
     */
    protected function poner_confianza($modo)
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => $modo]);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');
    }

    /**
     * Un artículo activo del dueño (o del dueño dado), con precio y stock conocidos.
     *
     * @param  string  $nombre
     * @param  array  $extra  Columnas que pisan las de por defecto.
     * @return Article
     */
    protected function crear_articulo($nombre, array $extra = [])
    {
        return Article::forceCreate(array_merge([
            'name'        => $nombre,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => 1000,
            'stock'       => 5,
        ], $extra));
    }

    /**
     * Carga un código de referencia del artículo (como lo normaliza el sistema), sin pasar por la lógica que se prueba.
     *
     * @param  Article  $articulo
     * @param  string  $codigo
     * @param  string  $origen  manual | import | link
     * @return void
     */
    protected function cargar_codigo(Article $articulo, $codigo, $origen = 'manual')
    {
        DB::table('article_reference_codes')->insert([
            'user_id'         => (int) $articulo->user_id,
            'article_id'      => (int) $articulo->id,
            'code'            => $codigo,
            'normalized_code' => ArticleEquivalenceHelper::normalized($codigo),
            'source'          => $origen,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
    }

    /**
     * Los códigos normalizados de un artículo, ordenados.
     *
     * @param  Article  $articulo
     * @return array<int,string>
     */
    protected function codigos_de(Article $articulo)
    {
        $codigos = DB::table('article_reference_codes')->where('article_id', $articulo->id)->pluck('normalized_code')->all();

        sort($codigos);

        return $codigos;
    }

    /**
     * Cuántas filas de códigos hay en total (para afirmar que no se escribió nada).
     *
     * @return int
     */
    protected function filas_de_codigos()
    {
        return DB::table('article_reference_codes')->where('user_id', $this->dueno->id)->count();
    }

    /**
     * Una conversación del panel con el pedido y el assistant pendiente.
     *
     * @param  string  $pedido
     * @param  User|null  $persona  Quien charla (el dueño si no se da).
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido, $persona = null)
    {
        $persona = is_null($persona) ? $this->dueno : $persona;

        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $persona->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Llama a `proponer_equivalencia` por el despacho real del bucle y devuelve lo que ve el modelo.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  array  $input
     * @return array
     */
    protected function proponer($conversation, $assistant, array $input)
    {
        $resultado = HerramientasDeCarga::ejecutar('proponer_equivalencia', $input, $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'La herramienta devolvió una falla técnica: ' . $resultado['content']);

        $cuerpo = json_decode($resultado['content'], true);

        return is_array($cuerpo) ? $cuerpo : ['_crudo' => (string) $resultado['content']];
    }

    /**
     * Confirma una tarjeta por el endpoint real, como el botón de la pantalla.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  int  $tarjeta_id
     * @param  User|null  $persona  Quien confirma (el dueño si no se da).
     * @return \Illuminate\Testing\TestResponse
     */
    protected function confirmar($conversation, $assistant, $tarjeta_id, $persona = null)
    {
        $assistant->contenido = 'Te dejé la tarjeta para confirmar.';
        $assistant->estado = 'listo';
        $assistant->save();

        Auth::forgetGuards();
        $this->actingAs(is_null($persona) ? $this->dueno : User::find($persona->id), 'web');

        return $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $tarjeta_id . '/confirmar');
    }

    /**
     * La tarjeta como texto (título, renglones y aviso), para buscar lo que ve la persona.
     *
     * @param  int  $tarjeta_id
     * @return string
     */
    protected function tarjeta_como_texto($tarjeta_id)
    {
        return json_encode(AiMessageAction::find($tarjeta_id)->presentacion, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Cuántas tarjetas hay en la conversación.
     *
     * @param  AiConversation  $conversation
     * @return int
     */
    protected function tarjetas_en($conversation)
    {
        return AiMessageAction::where('ai_conversation_id', $conversation->id)->count();
    }

    /**
     * Un empleado del dueño con los permisos dados (crea el permiso si la base no lo tiene).
     *
     * @param  array<int,string>  $slugs
     * @return User
     */
    protected function empleado(array $slugs)
    {
        $empleado = User::create([
            'name'             => 'zz-w19 empleado ' . uniqid(),
            'email'            => 'empleado-w19-' . uniqid() . '@test.local',
            'doc_number'       => 'DOC-W19-' . uniqid(),
            'password'         => Hash::make('clave-w19'),
            'visible_password' => 'clave-w19',
            'owner_id'         => $this->dueno->id,
        ]);

        $ids = [];

        foreach ($slugs as $slug) {

            $permiso = PermissionEmpresa::where('slug', $slug)->first();

            if (is_null($permiso)) {

                $permiso = PermissionEmpresa::forceCreate(['name' => 'zz-w19 ' . $slug, 'slug' => $slug, 'model_name' => explode('.', $slug)[0]]);
            }

            $ids[] = (int) $permiso->id;
        }

        $empleado->permissions()->sync($ids);
        $empleado->load('permissions');

        return $empleado;
    }

    /**
     * Afirma que los artículos son equivalentes entre sí, de a pares (la relación es directa, nunca transitiva).
     *
     * @param  array<int,Article>  $articulos
     * @return void
     */
    protected function assertEquivalentesEntreSi(array $articulos)
    {
        foreach ($articulos as $uno) {

            $ids = ArticleEquivalenceHelper::equivalent_article_ids((int) $this->dueno->id, (int) $uno->id);

            foreach ($articulos as $otro) {

                if ((int) $otro->id !== (int) $uno->id) {

                    $this->assertContains((int) $otro->id, $ids, '«' . $uno->name . '» tiene que ser equivalente a «' . $otro->name . '».');
                }
            }
        }
    }

    // ---------------------------------------------------------------------
    // CA16 a CA18
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA16: MH214 ya comparte EQ-1 con una ficha AKX-35323 y se pide sumar la OTRA ficha por id. La tarjeta dice el código EQ-1 y nombra a la ficha que ya
     * lo tenía (también queda equivalente). Al confirmar las tres son equivalentes entre sí y no hay filas de código duplicadas.
     *
     * @test
     */
    public function test_ca16_sumar_una_ficha_tambien_la_hace_equivalente_a_las_que_ya_comparten_el_codigo()
    {
        $base     = $this->crear_articulo('zz-w19 FILTRO DE ACEITE MH214');
        $ficha_1  = $this->crear_articulo('zz-w19 FICHA AKX-35323 PRIMERA', ['provider_code' => 'AKX-35323']);
        $ficha_2  = $this->crear_articulo('zz-w19 FICHA AKX-35323 SEGUNDA', ['provider_code' => 'AKX-35323']);

        $this->cargar_codigo($base, 'EQ-1', 'link');
        $this->cargar_codigo($ficha_1, 'EQ-1', 'link');

        list($conversation, $assistant) = $this->conversacion('Sumá la otra ficha AKX-35323 como equivalente del MH214');

        $respuesta = $this->proponer($conversation, $assistant, ['articulo_id' => $base->id, 'equivalentes' => [$ficha_2->id]]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $this->tarjetas_en($conversation));
        $this->assertSame('equivalencia', AiMessageAction::find($respuesta['tarjeta_id'])->tipo);

        $texto = $this->tarjeta_como_texto($respuesta['tarjeta_id']);

        $this->assertStringContainsString($base->name, $texto, 'La tarjeta dice la base.');
        $this->assertStringContainsString($ficha_2->name, $texto, 'La tarjeta dice la ficha que se suma.');
        $this->assertStringContainsString('EQ-1', $texto, 'La tarjeta dice el código que van a compartir.');
        $this->assertStringContainsString($ficha_1->name, $texto, 'La tarjeta nombra a la ficha que ya tenía ese código: también queda equivalente.');

        $this->assertSame(['eq1'], $this->codigos_de($base), 'Proponer no escribe nada.');
        $this->assertSame([], $this->codigos_de($ficha_2));

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $this->assertEquivalentesEntreSi([$base, $ficha_1, $ficha_2]);

        $duplicadas = DB::table('article_reference_codes')
            ->where('user_id', $this->dueno->id)
            ->whereIn('article_id', [$base->id, $ficha_1->id, $ficha_2->id])
            ->select('article_id', 'normalized_code', DB::raw('COUNT(*) as veces'))
            ->groupBy('article_id', 'normalized_code')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        $this->assertCount(0, $duplicadas, 'No quedan filas de código duplicadas.');
    }

    /**
     * 🔴 CA16 (orden fijo): si la base no tiene código, va primero el equivalente que sí tiene, para que todos compartan ESE código y no se invente un «EQ-»
     * aparte por el orden en que se nombraron.
     *
     * @test
     */
    public function test_ca16_si_la_base_no_tiene_codigo_va_primero_el_equivalente_que_si_lo_tiene()
    {
        $base       = $this->crear_articulo('zz-w19 BUJIA BASE SIN CODIGO');
        $sin_codigo = $this->crear_articulo('zz-w19 BUJIA OTRA MARCA SIN CODIGO');
        $con_codigo = $this->crear_articulo('zz-w19 BUJIA CON CODIGO');

        $this->cargar_codigo($con_codigo, 'AKX-7001');

        list($conversation, $assistant) = $this->conversacion('Sumá estas dos bujías como equivalentes de la base');

        // El que no tiene código se nombra PRIMERO a propósito: el orden lo tiene que decidir el sistema.
        $respuesta = $this->proponer($conversation, $assistant, ['articulo_id' => $base->id, 'equivalentes' => [$sin_codigo->id, $con_codigo->id]]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $this->assertEquivalentesEntreSi([$base, $sin_codigo, $con_codigo]);

        foreach ([$base, $sin_codigo, $con_codigo] as $articulo) {

            $this->assertContains('akx7001', $this->codigos_de($articulo), '«' . $articulo->name . '» comparte el código del que ya tenía uno.');

            foreach ($this->codigos_de($articulo) as $codigo) {

                $this->assertStringStartsNotWith('eq', $codigo, 'No se inventó un código «EQ-» aparte.');
            }
        }
    }

    /**
     * 🔴 CA17: «AKX35323» dicho por texto encaja con dos fichas: no hay tarjeta y se ofrecen las dos con su id (nunca se elige una ni se vinculan las dos
     * por las suyas). Un artículo que sólo nombra el código en su descripción general no se ofrece como equivalente.
     *
     * @test
     */
    public function test_ca17_un_texto_con_dos_fichas_se_pregunta_con_las_dos_opciones()
    {
        $base     = $this->crear_articulo('zz-w19 FILTRO DE ACEITE MH214');
        $ficha_1  = $this->crear_articulo('zz-w19 FICHA UNO', ['provider_code' => 'AKX-35323']);
        $ficha_2  = $this->crear_articulo('zz-w19 FICHA DOS', ['provider_code' => 'AKX-35323']);
        $solo_en_la_descripcion = $this->crear_articulo('zz-w19 ACCESORIO QUE LO MENCIONA', ['general_description' => 'Se usa junto con el AKX35323']);

        $antes = $this->filas_de_codigos();

        list($conversation, $assistant) = $this->conversacion('Poné el AKX35323 como equivalente del MH214');

        $respuesta = $this->proponer($conversation, $assistant, ['articulo_id' => $base->id, 'equivalentes' => ['AKX35323']]);

        $this->assertFalse(!empty($respuesta['ok']), 'Con dos fichas que encajan no hay tarjeta.');
        $this->assertSame(0, $this->tarjetas_en($conversation));
        $this->assertNotEmpty($respuesta['faltan'], 'Se pregunta cuál.');

        $texto = json_encode($respuesta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->assertStringContainsString((string) $ficha_1->id, $texto, 'Se ofrece la primera ficha con su id.');
        $this->assertStringContainsString((string) $ficha_2->id, $texto, 'Se ofrece la segunda ficha con su id.');
        $this->assertStringNotContainsString($solo_en_la_descripcion->name, $texto, 'Quien sólo nombra el código en la descripción no es un equivalente.');

        $this->assertSame($antes, $this->filas_de_codigos(), 'No se escribió nada.');
    }

    /**
     * 🔴 CA18 (guardas): sin la extensión de Autopartes, con un artículo de otro dueño o sin el permiso de editar artículos no hay tarjeta y no se escribe
     * nada. El permiso se vuelve a mirar al confirmar.
     *
     * @test
     */
    public function test_ca18_sin_extension_sin_permiso_o_con_un_articulo_ajeno_no_escribe_nada()
    {
        $base    = $this->crear_articulo('zz-w19 FILTRO DE ACEITE MH214');
        $ficha   = $this->crear_articulo('zz-w19 FICHA UNO', ['provider_code' => 'AKX-35323']);
        $this->cargar_codigo($ficha, 'AKX-35323');

        $antes = $this->filas_de_codigos();

        // a) Sin la extensión.
        $this->quitar_extension(VehicleCompatibilityHelper::EXTENSION);

        list($conversation_a, $assistant_a) = $this->conversacion('Sumá la ficha como equivalente');

        $sin_extension = $this->proponer($conversation_a, $assistant_a, ['articulo_id' => $base->id, 'equivalentes' => [$ficha->id]]);

        $this->assertFalse(!empty($sin_extension['ok']));
        $this->assertNotEmpty($sin_extension['error'], 'Se cuenta que falta la extensión.');
        $this->assertSame(0, $this->tarjetas_en($conversation_a));

        $this->dar_extension(VehicleCompatibilityHelper::EXTENSION);

        // b) Un artículo de otro dueño.
        $otro_dueno = User::create(['name' => 'zz-w19 otro dueno', 'email' => 'otro-dueno-w19-' . uniqid() . '@test.local', 'password' => Hash::make('x')]);
        $ajeno      = $this->crear_articulo('zz-w19 FICHA AJENA', ['user_id' => $otro_dueno->id]);

        list($conversation_b, $assistant_b) = $this->conversacion('Sumá la ficha ajena como equivalente');

        $con_ajeno = $this->proponer($conversation_b, $assistant_b, ['articulo_id' => $base->id, 'equivalentes' => [$ajeno->id]]);

        $this->assertFalse(!empty($con_ajeno['ok']), 'Un artículo de otro dueño no se puede vincular.');
        $this->assertSame(0, $this->tarjetas_en($conversation_b));

        // c) Un empleado sin `article.update` no arma la tarjeta.
        $sin_permiso = $this->empleado(['article.index']);

        list($conversation_c, $assistant_c) = $this->conversacion('Sumá la ficha como equivalente', $sin_permiso);

        $sin_editar = $this->proponer($conversation_c, $assistant_c, ['articulo_id' => $base->id, 'equivalentes' => [$ficha->id]]);

        $this->assertFalse(!empty($sin_editar['ok']));
        $this->assertNotEmpty($sin_editar['error']);
        $this->assertSame(0, $this->tarjetas_en($conversation_c));

        // d) Con permiso al proponer y sin él al confirmar.
        $con_permiso = $this->empleado(['article.update']);

        list($conversation_d, $assistant_d) = $this->conversacion('Sumá la ficha como equivalente', $con_permiso);

        $tarjeta = $this->proponer($conversation_d, $assistant_d, ['articulo_id' => $base->id, 'equivalentes' => [$ficha->id]]);

        $this->assertTrue(!empty($tarjeta['ok']), json_encode($tarjeta, JSON_UNESCAPED_UNICODE));

        $con_permiso->permissions()->sync([]);

        // El endpoint del panel es sólo del dueño (middleware solo_el_dueno_ia): un empleado recibe 403 antes de llegar al ejecutor.
        $this->confirmar($conversation_d, $assistant_d, $tarjeta['tarjeta_id'], $con_permiso)->assertStatus(403);

        // El camino que sí usa un empleado (el «sí» por WhatsApp llega al mismo ejecutor): sin el permiso, el rechazo es un 422.
        $directo = EjecutorAccionesIaHelper::confirmar($conversation_d, $tarjeta['tarjeta_id'], User::find($con_permiso->id), function () {
            return 0;
        });

        $this->assertSame(422, $directo['status'], 'El ejecutor rechaza al empleado sin permiso de editar artículos.');

        $this->assertSame($antes, $this->filas_de_codigos(), 'En ninguno de los casos se escribió un código.');
    }

    /**
     * 🔴 CA18 (modo y tope): en «directo» la tarjeta también espera el sí (el vínculo cambia a quién se le ofrece qué: «jamás intentes adivinar»), y con un
     * artículo que ya está en el tope de 50 códigos no queda ningún vínculo a medias: ni el que sí podía vincularse.
     *
     * @test
     */
    public function test_ca18_en_directo_espera_el_si_y_el_tope_de_codigos_no_deja_vinculos_a_medias()
    {
        $base       = $this->crear_articulo('zz-w19 FILTRO DE ACEITE MH214');
        $sin_tope   = $this->crear_articulo('zz-w19 FICHA QUE SI ENTRA');
        $en_el_tope = $this->crear_articulo('zz-w19 FICHA CON 50 CODIGOS');

        $this->cargar_codigo($base, 'MH214');

        for ($i = 1; $i <= ArticleEquivalenceHelper::MAX_CODES; $i++) {

            $this->cargar_codigo($en_el_tope, 'ZZW19-' . $i);
        }

        // a) «directo»: espera el sí.
        $this->poner_confianza(ConfianzaDelAgenteIaHelper::DIRECTO);

        list($conversation, $assistant) = $this->conversacion('Sumá la ficha como equivalente del MH214');

        $directo = $this->proponer($conversation, $assistant, ['articulo_id' => $base->id, 'equivalentes' => [$sin_tope->id]]);

        $this->assertTrue(!empty($directo['ok']), json_encode($directo, JSON_UNESCAPED_UNICODE));
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, AiMessageAction::find($directo['tarjeta_id'])->estado_guardado(), 'En directo también espera el sí.');
        $this->assertSame([], $this->codigos_de($sin_tope), 'Sin el sí no se escribió nada.');

        // b) El tope: el que sí entra y el que no, juntos. Todo o nada.
        $this->poner_confianza(ConfianzaDelAgenteIaHelper::CAUTELOSO);

        list($conversation_b, $assistant_b) = $this->conversacion('Sumá las dos fichas como equivalentes del MH214');

        $filas_antes = $this->filas_de_codigos();

        $con_tope = $this->proponer($conversation_b, $assistant_b, ['articulo_id' => $base->id, 'equivalentes' => [$sin_tope->id, $en_el_tope->id]]);

        if (!empty($con_tope['ok'])) {

            $respuesta = $this->confirmar($conversation_b, $assistant_b, $con_tope['tarjeta_id']);

            $this->assertLessThan(500, $respuesta->getStatusCode(), 'El error de datos vuelve como texto, no como una falla del servidor.');
        }

        $this->assertSame($filas_antes, $this->filas_de_codigos(), 'No queda ningún vínculo a medias: ni el de la ficha que sí podía.');
        $this->assertSame([], $this->codigos_de($sin_tope));
    }

    // ---------------------------------------------------------------------
    // Ronda 2 de la revisión (hallazgos 4 a 6)
    // ---------------------------------------------------------------------

    /**
     * 🔴 R2-4 — Al ejecutar, con las filas bloqueadas, se recalcula el código y el conjunto COMPLETO que queda equivalente: si no es exactamente lo que mostró la
     * tarjeta, 422, nada escrito. Con doce artículos más que ya comparten el código (la tarjeta muestra diez y el total), uno que se va y otro que llega entre la
     * propuesta y el sí deja la misma cantidad pero otro conjunto.
     *
     * @test
     */
    public function test_r2_si_cambia_el_conjunto_que_queda_equivalente_no_se_escribe_nada()
    {
        $base   = $this->crear_articulo('zz-w19 FILTRO BASE');
        $nueva  = $this->crear_articulo('zz-w19 FICHA QUE SE SUMA');
        $this->cargar_codigo($base, 'EQ-77', 'link');

        $otros = [];

        for ($i = 1; $i <= 12; $i++) {

            $otro = $this->crear_articulo('zz-w19 YA COMPARTE ' . $i);
            $this->cargar_codigo($otro, 'EQ-77', 'link');
            $otros[] = $otro;
        }

        list($conversation, $assistant) = $this->conversacion('Sumá la ficha como equivalente del filtro');

        $respuesta = $this->proponer($conversation, $assistant, ['articulo_id' => $base->id, 'equivalentes' => [$nueva->id]]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('12', $this->tarjeta_como_texto($respuesta['tarjeta_id']), 'La tarjeta dice el total de los que ya comparten el código.');

        // Entre la propuesta y el sí: se va el último de los doce y llega otro (la cantidad no cambia, el conjunto sí).
        DB::table('article_reference_codes')->where('article_id', $otros[11]->id)->delete();
        $nuevo = $this->crear_articulo('zz-w19 LLEGO DESPUES');
        $this->cargar_codigo($nuevo, 'EQ-77', 'link');

        $respuesta_de_confirmar = $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id']);

        $this->assertSame(422, $respuesta_de_confirmar->getStatusCode(), 'Cambió lo que va a quedar equivalente: se pide una tarjeta nueva.');
        $this->assertSame([], $this->codigos_de($nueva), 'No se escribió nada.');
    }

    /**
     * 🔴 R2-5 — Un texto de `equivalentes` se lee siempre como código o nombre, nunca como un id: «"%d"» (una cadena) no vincula al artículo que tiene ese id. Un id
     * entra por su forma explícita (un número). Si el texto numérico es además el id de otro artículo, se pregunta.
     *
     * @test
     */
    public function test_r2_un_texto_numerico_no_se_lee_como_un_id_en_silencio()
    {
        $base = $this->crear_articulo('zz-w19 FILTRO BASE');
        $otro = $this->crear_articulo('zz-w19 OTRO ARTICULO SIN RELACION');

        $antes = $this->filas_de_codigos();

        list($conversation, $assistant) = $this->conversacion('Sumá el ' . $otro->id . ' como equivalente');

        $respuesta = $this->proponer($conversation, $assistant, ['articulo_id' => $base->id, 'equivalentes' => [(string) $otro->id]]);

        $this->assertFalse(!empty($respuesta['ok']), 'Un texto numérico no es un id: no hay tarjeta sin preguntar.');
        $this->assertSame(0, $this->tarjetas_en($conversation));
        $this->assertNotEmpty($respuesta['faltan'], 'Se pregunta.');
        $this->assertStringContainsString((string) $otro->id, json_encode($respuesta, JSON_UNESCAPED_UNICODE), 'Se ofrece el artículo con ese id como una de las lecturas.');
        $this->assertSame($antes, $this->filas_de_codigos());
    }

    /**
     * 🔴 R2-6 — El mismo control de medida que en el pedido: «correa dentada 10» no es «CORREA DENTADA 1050». Con la medida entera sí se toma.
     *
     * @test
     */
    public function test_r2_una_medida_dicha_tiene_que_figurar_entera_en_el_nombre()
    {
        $base   = $this->crear_articulo('zz-w19 FILTRO BASE');
        $correa = $this->crear_articulo('zz-w19 CORREA DENTADA 1050');

        list($conversation, $assistant) = $this->conversacion('Sumá la correa dentada 10');

        $dudosa = $this->proponer($conversation, $assistant, ['articulo_id' => $base->id, 'equivalentes' => ['zz-w19 correa dentada 10']]);

        $this->assertFalse(!empty($dudosa['ok']), '«10» no figura entero en «1050»: no hay tarjeta.');
        $this->assertNotEmpty($dudosa['faltan']);
        $this->assertSame(0, $this->tarjetas_en($conversation));

        list($conversation_b, $assistant_b) = $this->conversacion('Sumá la correa dentada 1050');

        $entera = $this->proponer($conversation_b, $assistant_b, ['articulo_id' => $base->id, 'equivalentes' => ['zz-w19 correa dentada 1050']]);

        $this->assertTrue(!empty($entera['ok']), json_encode($entera, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString($correa->name, $this->tarjeta_como_texto($entera['tarjeta_id']));
    }
}
