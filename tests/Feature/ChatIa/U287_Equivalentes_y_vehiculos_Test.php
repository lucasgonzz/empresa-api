<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\ArticleEquivalenceHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\PermissionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\Feature\Autopartes\AutopartesTestCase;

/**
 * Misión asistente-diario-20261216 — T3 / S2 y S3: equivalentes, descripción completa y vehículos.
 *
 * LOS CASOS REALES (Servian Repuestos, conversaciones 22 y 24):
 *  - Nicolás: «Necesito encontrar mh214 y su equivalente». El asistente contestó «No tengo un equivalente asociado en el
 *    sistema», ofreció tres veces leer la descripción del otro artículo y no la leyó. El sistema guarda códigos de referencia
 *    y equivalencias (Autopartes) desde el 15/12, pero ninguna herramienta del asistente los consultaba.
 *  - «busca por vehiculos compatibles?» → «No hay búsqueda por vehículos compatibles». Existe por marca, modelo y año.
 *
 * `consultar_equivalentes_y_vehiculos` (lectura, `article.index`) entra por artículo o por vehículo. Lo que se fija:
 *  - CA13: «mh214» trae su equivalente con precio y stock, la descripción COMPLETA, los códigos, «sirve para» y `lo_mencionan` (los
 *    artículos cuya descripción nombra el código; una mención NO es un equivalente); «Mhale» no aparece; `como_vincular`,
 *    ejecutado tal cual, deja una tarjeta y al confirmar quedan vinculados;
 *  - CA14: por vehículo, con año trae los compatibles y los heredados por equivalencia (no los de otros años); sin año trae
 *    todos y lo dice; un modelo ambiguo es `faltan`; nada de otro comercio;
 *  - CA15: sin la extensión dice que existe y no está activada (y trae igual la descripción y las menciones); con la extensión y
 *    sin datos dice dónde se cargan; sin `article.index` se rechaza. Nunca «el sistema no lo tiene».
 *
 * 🔴 Sin red. PHP 7.4.
 *
 * @group chat-ia
 */
class U287_Equivalentes_y_vehiculos_Test extends AutopartesTestCase
{
    use OtorgaAgentesIa;

    const HERRAMIENTA = 'consultar_equivalentes_y_vehiculos';

    /** @var string|null */
    protected $confianza_original = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba-u287']);

        $this->confianza_original = $this->owner->agente_confianza;

        $this->otorgar_agentes_ia($this->owner);

        // «cauteloso»: la acción de pantalla de vincular deja tarjeta y la confirma la persona.
        User::where('id', $this->owner->id)->update(['agente_confianza' => 'cauteloso']);

        $this->owner = User::find($this->owner->id);
        $this->owner->load('extencions');

        $this->actingAs($this->owner, 'web');
    }

    protected function tearDown(): void
    {
        User::where('id', $this->owner->id)->update(['agente_confianza' => $this->confianza_original]);

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * Le escribe una descripción a un artículo (la tabla `descriptions`, como la ficha).
     *
     * @param  int  $article_id
     * @param  string  $content
     * @param  string|null  $title
     * @return void
     */
    protected function describir($article_id, $content, $title = null)
    {
        DB::table('descriptions')->insert([
            'article_id' => (int) $article_id,
            'title'      => $title,
            'content'    => $content,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Una conversación de la persona (el dueño por defecto) con su assistant pendiente.
     *
     * @param  User|null  $persona
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($persona = null)
    {
        $persona = is_null($persona) ? $this->owner : $persona;

        $conversation = AiConversation::create(['user_id' => $this->owner->id, 'auth_user_id' => $persona->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Necesito encontrar mh214 y su equivalente', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * Corre `consultar_equivalentes_y_vehiculos` por el despacho real del bucle y devuelve el cuerpo decodificado.
     *
     * @param  array  $input
     * @param  User|null  $persona
     * @return array
     */
    protected function consultar(array $input, $persona = null)
    {
        list($conversation, $assistant) = $this->conversacion($persona);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u287_' . uniqid(),
            'name'  => self::HERRAMIENTA,
            'input' => $input,
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);

        return $cuerpo;
    }

    /**
     * Un empleado del dueño con EXACTAMENTE los permisos pedidos.
     *
     * @param  array<int, string>  $slugs
     * @return User
     */
    protected function empleado_con(array $slugs)
    {
        $empleado = User::create([
            'name'     => 'Empleado u287',
            'email'    => 'u287-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->owner->id,
        ]);

        $ids = [];

        foreach ($slugs as $slug) {
            $permiso = PermissionEmpresa::where('slug', $slug)->first()
                ?: PermissionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug, 'model_name' => 'article']);

            $ids[] = $permiso->id;
        }

        $empleado->permissions()->sync($ids);
        $empleado->load('permissions');

        return $empleado;
    }

    /**
     * El caso de Servian: el MH214, su equivalente por código de referencia compartido, el que lo nombra en la descripción, el
     * filtro «Mhale» que no tiene nada que ver y un artículo de OTRO comercio con el mismo código.
     *
     * @return array<string, \App\Models\Article>
     */
    protected function escena_del_mh214()
    {
        $this->enable_extension();

        $a = $this->make_article('FIAT NUEVO UNO -500- PALIO-GRAND SIENA 1,4 FIRE EVO', ['provider_code' => 'MH214', 'final_price' => 13263, 'stock' => 0]);
        $this->describir($a->id, str_repeat('Kit de distribución para Uno Fire, motor 1.4 8v. ', 22) . 'FIN-DE-LA-DESCRIPCION', 'Aplicación');

        $b = $this->make_article('FILTRO DE AIRE ALTERNATIVO UNO FIRE', ['provider_code' => 'WA-9981', 'final_price' => 9100, 'stock' => 7]);
        $this->add_code($a->id, 'MH 214');
        $this->add_code($b->id, 'MH-214');

        $c = $this->make_article('FIAT UNO WAY 1.4 84 cv 2010', ['provider_code' => 'AKX-35323', 'final_price' => 8222, 'stock' => 0]);
        $this->describir($c->id, 'Se usa en lugar del MH214 en los Uno 2010.');

        $d = $this->make_article('FILTRO DE ACEITE MARCA Mhale', ['provider_code' => 'FA-100', 'final_price' => 3000, 'stock' => 4]);

        $otro = $this->make_other_owner();
        $ajeno = $this->make_article('ARTICULO DE OTRO COMERCIO', ['user_id' => $otro->id, 'provider_code' => 'MH214']);
        $this->describir($ajeno->id, 'Nombra al MH214 y no es de este negocio.');

        return ['a' => $a, 'b' => $b, 'c' => $c, 'd' => $d, 'ajeno' => $ajeno];
    }

    // =====================================================================
    // CA13 — equivalentes, descripción completa y vínculo
    // =====================================================================

    /**
     * 🔴 CA13 (a): «mh214» devuelve el artículo con su descripción COMPLETA, el equivalente con precio y stock y, en
     * `lo_mencionan`, el otro artículo que lo nombra con su descripción. «Mhale» no aparece, ni nada de otro comercio.
     *
     * @test
     */
    public function equivalentes_descripcion_y_vinculo()
    {
        $e = $this->escena_del_mh214();

        $respuesta = $this->consultar(['articulo' => 'mh214']);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertCount(1, $respuesta['articulos'], 'Sólo el artículo del código exacto: ' . json_encode(array_column($respuesta['articulos'], 'nombre'), JSON_UNESCAPED_UNICODE));

        $articulo = $respuesta['articulos'][0];

        $this->assertSame((int) $e['a']->id, (int) $articulo['id']);
        $this->assertEqualsWithDelta(13263, (float) $articulo['precio'], 0.01);
        $this->assertEqualsWithDelta(0, (float) $articulo['stock'], 0.01);

        // La descripción COMPLETA (más de 1.000 caracteres, hasta el final), no un recorte de la búsqueda.
        $this->assertStringContainsString('FIN-DE-LA-DESCRIPCION', (string) $articulo['descripcion']);
        $this->assertGreaterThan(1000, mb_strlen((string) $articulo['descripcion']));

        // El equivalente por código de referencia compartido, con su precio y su stock.
        $this->assertSame([(int) $e['b']->id], array_map('intval', array_column($articulo['equivalentes'], 'id')), json_encode($articulo['equivalentes'], JSON_UNESCAPED_UNICODE));
        $this->assertEqualsWithDelta(9100, (float) $articulo['equivalentes'][0]['precio'], 0.01);
        $this->assertEqualsWithDelta(7, (float) $articulo['equivalentes'][0]['stock'], 0.01);

        // Los que lo nombran en su descripción: el Uno Way, con su descripción. No el equivalente ni el filtro «Mhale».
        $this->assertSame([(int) $e['c']->id], array_map('intval', array_column($articulo['lo_mencionan'], 'id')), json_encode($articulo['lo_mencionan'], JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('MH214', (string) $articulo['lo_mencionan'][0]['descripcion']);
        $this->assertStringContainsString('no es un equivalente', mb_strtolower((string) $articulo['nota_de_menciones']), 'Una mención no es un equivalente y la respuesta lo aclara.');

        $json = json_encode($respuesta, JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('Mhale', $json, '«Mhale» no tiene nada que ver con el código.');
        $this->assertStringNotContainsString('OTRO COMERCIO', $json, 'Nada de otro comercio.');
    }

    /**
     * CA13 (b): `como_vincular`, ejecutado tal cual por proponer_accion_de_pantalla, deja una tarjeta y al confirmarla los dos
     * artículos quedan vinculados como equivalentes. Una mención no vincula por sí sola: hasta confirmar no hay equivalencia.
     *
     * @test
     */
    public function como_vincular_deja_tarjeta_y_al_confirmar_quedan_vinculados()
    {
        $e = $this->escena_del_mh214();

        $articulo = $this->consultar(['articulo' => 'mh214'])['articulos'][0];

        $mencionado = $articulo['lo_mencionan'][0];

        // Ronda 2 (H8): una mención nunca lleva como_vincular, sólo una aclaración. Vincular por el chat sigue siendo la acción de pantalla de siempre.
        $this->assertArrayNotHasKey('como_vincular', $mencionado, json_encode($mencionado, JSON_UNESCAPED_UNICODE));

        $como = [
            'metodo'      => 'POST',
            'ruta'        => 'api/article/{id}/equivalents',
            'parametros'  => ['id' => (int) $e['a']->id],
            'cuerpo'      => ['article_id' => (int) $mencionado['id']],
            'descripcion' => 'Vincular los dos artículos como equivalentes',
        ];

        list($conversation, $assistant) = $this->conversacion();

        $propuesta = HerramientasDeCarga::ejecutar('proponer_accion_de_pantalla', [
            'metodo'      => $como['metodo'],
            'ruta'        => $como['ruta'],
            'parametros'  => $como['parametros'],
            'cuerpo'      => $como['cuerpo'],
            'descripcion' => $como['descripcion'],
        ], $conversation, $assistant);

        $this->assertFalse($propuesta['is_error'], (string) $propuesta['content']);

        $propuesta = json_decode($propuesta['content'], true);

        $this->assertTrue(!empty($propuesta['ok']), 'La acción de pantalla exacta tiene que dejar tarjeta: ' . json_encode($propuesta, JSON_UNESCAPED_UNICODE));

        $this->assertNotContains((int) $e['c']->id, ArticleEquivalenceHelper::equivalent_article_ids($this->owner_id(), (int) $e['a']->id), 'Antes del sí no hay vínculo.');

        $assistant->contenido = 'Te dejé la tarjeta para confirmar.';
        $assistant->estado = 'listo';
        $assistant->save();

        $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $propuesta['tarjeta_id'] . '/confirmar')->assertStatus(200);

        $this->assertContains((int) $e['c']->id, ArticleEquivalenceHelper::equivalent_article_ids($this->owner_id(), (int) $e['a']->id), 'Al confirmar quedan vinculados.');
    }

    /**
     * CA13 (c): lo que acota la respuesta. La descripción se recorta en 1.500 caracteres y lo dice; un código de menos de 4
     * caracteres o sin número no busca menciones; sin `article.update` no ofrece cómo vincular.
     *
     * @test
     */
    public function la_descripcion_se_recorta_y_dice_cuando_busca_menciones()
    {
        $this->enable_extension();

        $largo = $this->make_article('ARTICULO CON DESCRIPCION ENORME', ['provider_code' => 'ENORME-77']);
        $this->describir($largo->id, str_repeat('abcdefghij', 400));

        $corto = $this->make_article('ARTICULO CODIGO CORTO', ['provider_code' => 'ZX9']);
        $sin_numero = $this->make_article('ARTICULO CODIGO SIN NUMERO', ['provider_code' => 'ABCDEF']);
        $quien = $this->make_article('ARTICULO QUE NOMBRA', ['provider_code' => 'Q-1']);
        $this->describir($quien->id, 'Lleva ZX9 y también ABCDEF.');

        $grande = $this->consultar(['articulo' => 'ENORME-77'])['articulos'][0];

        $this->assertLessThanOrEqual(1500, mb_strlen((string) $grande['descripcion']));
        $this->assertTrue(!empty($grande['descripcion_recortada']), 'Si la recorta, lo dice.');

        foreach (['ZX9', 'ABCDEF'] as $codigo) {

            $respuesta = $this->consultar(['articulo' => $codigo]);

            $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
            $this->assertSame([], $respuesta['articulos'][0]['lo_mencionan'], 'El código «' . $codigo . '» es demasiado corto o no tiene número: no busca menciones.');
        }

        // Una persona que ve artículos pero no los edita: sin cómo vincular.
        $e = $this->escena_del_mh214();

        $lector = $this->empleado_con(['article.index']);

        $articulo = $this->consultar(['articulo' => 'mh214'], $lector)['articulos'][0];

        $this->assertSame([(int) $e['c']->id], array_map('intval', array_column($articulo['lo_mencionan'], 'id')));
        $this->assertArrayNotHasKey('como_vincular', $articulo['lo_mencionan'][0], 'Sin article.update no se ofrece vincular.');
    }

    // =====================================================================
    // CA14 — por vehículo
    // =====================================================================

    /**
     * La escena de la Ecosport: dos modelos de Ford, artículos de varios años, uno heredado por equivalencia y otro comercio.
     *
     * @return array<string, int>
     */
    protected function escena_de_la_ecosport()
    {
        $this->enable_extension();

        $ford = $this->make_brand('Ford');
        $eco = $this->make_model($ford, 'Ecosport');
        $focus = $this->make_model($ford, 'Focus');

        $p1 = $this->make_article('AMORTIGUADOR DELANTERO', ['provider_code' => 'AMO-1', 'stock' => 5, 'final_price' => 100]);
        $this->add_fitment($p1->id, $eco, 2008, 2012);

        $p2 = $this->make_article('PASTILLAS DE FRENO', ['provider_code' => 'PAS-2', 'stock' => 3]);
        $this->add_fitment($p2->id, $eco, 1998, 2003);

        // Sin vehículos propios, equivalente de P1 (comparten código): hereda sus vehículos.
        $p3 = $this->make_article('FILTRO DE ACEITE HEREDADO', ['provider_code' => 'FIL-3', 'stock' => 0]);
        $this->add_code($p1->id, 'AMO 1 EQ');
        $this->add_code($p3->id, 'AMO-1-EQ');

        $p4 = $this->make_article('BOMBA DE AGUA FOCUS', ['provider_code' => 'BOM-4', 'stock' => 2]);
        $this->add_fitment($p4->id, $focus, 2010, 2014);

        // Otro comercio: su propia marca, su modelo «Ecosport» y su artículo.
        $otro = $this->make_other_owner();
        $ford_ajeno = $this->make_brand('Ford', $otro->id);
        $eco_ajeno = $this->make_model($ford_ajeno, 'Ecosport', $otro->id);
        $ajeno = $this->make_article('REPUESTO AJENO ECOSPORT', ['user_id' => $otro->id]);
        DB::table('article_vehicle_compatibilities')->insert([
            'user_id' => $otro->id, 'article_id' => $ajeno->id, 'vehicle_model_id' => $eco_ajeno, 'vehicle_version_id' => 0,
            'year_from' => 2000, 'year_to' => 2020, 'observation' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['ford' => $ford, 'eco' => $eco, 'focus' => $focus, 'p1' => (int) $p1->id, 'p2' => (int) $p2->id, 'p3' => (int) $p3->id, 'p4' => (int) $p4->id, 'ajeno' => (int) $ajeno->id];
    }

    /**
     * Los ids de la lista de artículos de una respuesta, ordenados.
     *
     * @param  array  $respuesta
     * @return array<int, int>
     */
    protected function ids_de($respuesta)
    {
        return $this->sorted_ids(array_column($respuesta['articulos'], 'id'));
    }

    /**
     * 🔴 CA14 (a): «Ecosport» con año 2010 trae los compatibles y el heredado por equivalencia, no los de 2000 ni los del Focus
     * ni los de otro comercio. Sin año trae todos y lo dice.
     *
     * @test
     */
    public function busca_por_vehiculo_con_y_sin_anio()
    {
        $e = $this->escena_de_la_ecosport();

        $con_anio = $this->consultar(['modelo' => 'Ecosport', 'anio' => 2010]);

        $this->assertTrue(!empty($con_anio['ok']), json_encode($con_anio, JSON_UNESCAPED_UNICODE));
        $this->assertSame($this->sorted_ids([$e['p1'], $e['p3']]), $this->ids_de($con_anio), 'Con 2010: P1 propio y P3 heredado, ni P2 (1998-2003) ni el Focus ni el ajeno.');
        $this->assertSame(2, (int) $con_anio['total']);
        $this->assertFalse(!empty($con_anio['hay_mas']));

        $por_id = [];

        foreach ($con_anio['articulos'] as $fila) {
            $por_id[(int) $fila['id']] = $fila;
        }

        $this->assertTrue(!empty($por_id[$e['p3']]['por_equivalencia']), 'El heredado dice que llega por equivalencia.');
        $this->assertTrue(empty($por_id[$e['p1']]['por_equivalencia']));

        $sin_anio = $this->consultar(['modelo' => 'Ecosport']);

        $this->assertSame($this->sorted_ids([$e['p1'], $e['p2'], $e['p3']]), $this->ids_de($sin_anio), 'Sin año: todos los años.');
        $this->assertStringContainsString('todos los años', (string) $sin_anio['nota'], 'Sin año lo dice.');

        $json = json_encode([$con_anio, $sin_anio], JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('AJENO', $json);
        $this->assertStringNotContainsString('FOCUS', $json);
    }

    /**
     * CA14 (b): los filtros de la lista (con stock, texto) y el tope de 30 con el total.
     *
     * @test
     */
    public function filtra_por_stock_y_texto_y_topa_en_30_con_el_total()
    {
        $e = $this->escena_de_la_ecosport();

        $con_stock = $this->consultar(['modelo' => 'Ecosport', 'con_stock' => true]);

        $this->assertSame($this->sorted_ids([$e['p1'], $e['p2']]), $this->ids_de($con_stock), 'Sin P3, que está en cero.');

        $por_texto = $this->consultar(['modelo' => 'Ecosport', 'busqueda' => 'pastillas']);

        $this->assertSame([$e['p2']], $this->ids_de($por_texto));

        $maverick = $this->make_model($e['ford'], 'Maverick');

        for ($i = 1; $i <= 31; $i++) {
            $articulo = $this->make_article('JUNTA MAVERICK ' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), ['provider_code' => 'MAV-' . $i]);
            $this->add_fitment($articulo->id, $maverick, 2005, 2008);
        }

        $muchos = $this->consultar(['modelo' => 'Maverick', 'anio' => 2006]);

        $this->assertCount(30, $muchos['articulos']);
        $this->assertSame(31, (int) $muchos['total']);
        $this->assertTrue(!empty($muchos['hay_mas']), 'Con más de 30 dice que hay más.');
    }

    /**
     * CA14 (c): un modelo ambiguo es `faltan` con las opciones, nunca se elige uno por la persona: dos modelos que contienen
     * lo que dijo, o el mismo modelo en dos marcas. Con la marca se resuelve.
     *
     * @test
     */
    public function un_modelo_ambiguo_pregunta_cual()
    {
        $e = $this->escena_de_la_ecosport();

        $this->make_model($e['ford'], 'Fiesta Kinetic');
        $this->make_model($e['ford'], 'Fiesta Max');

        $fiesta = $this->consultar(['modelo' => 'Fiesta']);

        $this->assertFalse(!empty($fiesta['ok']), json_encode($fiesta, JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($fiesta['faltan']);

        $opciones = json_encode($fiesta, JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('Fiesta Kinetic', $opciones);
        $this->assertStringContainsString('Fiesta Max', $opciones);

        $mazda = $this->make_brand('Mazda');
        $this->make_model($mazda, 'Ranger');
        $this->make_model($e['ford'], 'Ranger');

        $ranger = $this->consultar(['modelo' => 'Ranger']);

        $this->assertFalse(!empty($ranger['ok']), json_encode($ranger, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('Mazda', json_encode($ranger, JSON_UNESCAPED_UNICODE));

        $ranger_ford = $this->consultar(['modelo' => 'Ranger', 'marca' => 'Ford']);

        $this->assertTrue(!empty($ranger_ford['ok']), 'Con la marca se resuelve: ' . json_encode($ranger_ford, JSON_UNESCAPED_UNICODE));
    }

    // =====================================================================
    // CA15 — lo que no hay, dicho como corresponde
    // =====================================================================

    /**
     * 🔴 CA15 (a): sin la extensión dice que el sistema lo tiene con Autopartes y que este negocio no lo tiene activado (ofrecé
     * pedirlo a soporte), y por artículo trae igual la descripción y las menciones. Por vehículo no hay nada que buscar.
     *
     * @test
     */
    public function dice_que_falta_activar_o_cargar()
    {
        $e = $this->escena_del_mh214();

        $this->disable_extension();

        $articulo = $this->consultar(['articulo' => 'mh214']);

        $this->assertTrue(!empty($articulo['ok']), json_encode($articulo, JSON_UNESCAPED_UNICODE));
        $this->assertFalse(!empty($articulo['extension_autopartes']));
        $this->assertStringContainsString('Autopartes', (string) $articulo['autopartes']);
        $this->assertStringContainsString('no lo tiene activado', (string) $articulo['autopartes']);
        $this->assertStringContainsString('soporte', (string) $articulo['autopartes']);

        $fila = $articulo['articulos'][0];

        $this->assertStringContainsString('FIN-DE-LA-DESCRIPCION', (string) $fila['descripcion'], 'La descripción viene igual.');
        $this->assertSame([(int) $e['c']->id], array_map('intval', array_column($fila['lo_mencionan'], 'id')), 'Las menciones vienen igual.');
        $this->assertArrayNotHasKey('como_vincular', $fila['lo_mencionan'][0], 'Sin la extensión no se puede vincular.');

        $vehiculo = $this->consultar(['modelo' => 'Ecosport', 'anio' => 2010]);

        $this->assertFalse(!empty($vehiculo['ok']), json_encode($vehiculo, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('no lo tiene activado', (string) $vehiculo['error']);
        $this->assertStringContainsString('soporte', (string) $vehiculo['error']);

        $this->assertStringNotContainsString('el sistema no lo tiene', mb_strtolower(json_encode([$articulo, $vehiculo], JSON_UNESCAPED_UNICODE)));
    }

    /**
     * CA15 (b): con la extensión y sin datos cargados dice que todavía no hay vehículos o códigos y dónde se cargan.
     *
     * @test
     */
    public function con_la_extension_y_sin_datos_dice_donde_se_cargan()
    {
        $this->enable_extension();

        $this->make_article('REPUESTO SIN NADA CARGADO', ['provider_code' => 'SIN-123']);

        $articulo = $this->consultar(['articulo' => 'SIN-123']);

        $this->assertTrue(!empty($articulo['ok']), json_encode($articulo, JSON_UNESCAPED_UNICODE));
        $this->assertTrue(!empty($articulo['extension_autopartes']));
        $this->assertSame([], $articulo['articulos'][0]['equivalentes']);
        $this->assertSame([], $articulo['articulos'][0]['sirve_para']);
        $this->assertStringContainsString('todavía no hay', (string) $articulo['articulos'][0]['sin_datos']);
        $this->assertStringContainsString('ficha del artículo', (string) $articulo['articulos'][0]['sin_datos']);
        $this->assertStringContainsString('Excel', (string) $articulo['articulos'][0]['sin_datos']);

        $vehiculo = $this->consultar(['modelo' => 'Ecosport', 'anio' => 2010]);

        $this->assertFalse(!empty($vehiculo['ok']), json_encode($vehiculo, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('todavía no hay vehículos', (string) $vehiculo['error']);
        $this->assertStringContainsString('ficha del artículo', (string) $vehiculo['error']);
        $this->assertStringNotContainsString('no lo tiene activado', (string) $vehiculo['error'], 'La extensión está: lo que falta son los datos.');
        $this->assertStringNotContainsString('el sistema no lo tiene', mb_strtolower(json_encode([$articulo, $vehiculo], JSON_UNESCAPED_UNICODE)));
    }

    /**
     * CA15 (c): sin `article.index` la herramienta se rechaza antes de leer nada.
     *
     * @test
     */
    public function sin_article_index_se_rechaza()
    {
        $this->escena_del_mh214();

        $sin_permiso = $this->empleado_con(['client.index']);

        $respuesta = $this->consultar(['articulo' => 'mh214'], $sin_permiso);

        $this->assertTrue(!empty($respuesta['sin_permiso']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('MH214', json_encode($respuesta, JSON_UNESCAPED_UNICODE));
    }
}
