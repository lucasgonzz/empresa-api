<?php

namespace Tests\Feature\ChatIa;

use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\PermissionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261213 — M1: «dejá todo el stock en un depósito» en UNA tarjeta.
 *
 * EL CASO REAL (informe del 13/12, conversación 148 de San Blas): el dueño pidió dejar todo el stock de
 * un artículo en Corralón. La tarjeta tocaba sólo Corralón; Ferretería quedó en -60,25 y Cerámicas en -2,
 * y el modelo dijo «quedó registrado». Lo que se fija acá:
 *  - `los_demas_en_cero` / modo `juntar` arman UNA tarjeta con un renglón por depósito y el total.
 *  - Al confirmar se escribe todo junto (un StockMovement por depósito) y se verifica cada depósito.
 *  - Con la tarjeta de UN depósito la respuesta dice qué otros depósitos quedan como están.
 *
 * Fixture (CA1): «ARENA LAVADA» con Dep. 02 CORRALON 92,5 · Dep. 01 FERRETERIA -60,25 · Dep. 03 CERAMICAS -2
 * (total 30,25), dueño con `article.edit_stock`.
 *
 * 🔴 Ningún test sale a la red. PHP 7.4 estricto (sin las novedades de PHP 8).
 *
 * @group chat-ia
 */
class M1_Stock_todo_en_un_deposito_Test extends EmpresaTestCase
{
    /** Delta para comparar cantidades del pivot, que es decimal(12,2). */
    const DELTA = 0.01;

    /** @var User */
    protected $dueno;

    /** @var array<int,ExtencionEmpresa> Extensiones enganchadas por este archivo. */
    protected $extensiones_enganchadas = [];

    /** @var string|null Nivel de confianza original del dueño (se restaura en tearDown). */
    protected $confianza_original = null;

    /** @var Address */
    protected $corralon;

    /** @var Address */
    protected $ferreteria;

    /** @var Address */
    protected $ceramicas;

    protected function setUp(): void
    {
        parent::setUp();

        // 🔴 Nunca la clave real del .env.testing: este archivo no sale a la red.
        config(['services.deepseek.api_key' => 'clave-de-prueba-m1']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->confianza_original = $this->dueno->agente_confianza;

        $this->dar_extension('agentes_ia');

        // 'cauteloso': toda carga queda como tarjeta que hay que confirmar (si no, se ejecuta sola).
        User::where('id', $this->dueno->id)->update(['agente_confianza' => 'cauteloso']);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        $this->actingAs($this->dueno, 'web');
    }

    protected function tearDown(): void
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => $this->confianza_original]);

        foreach ($this->extensiones_enganchadas as $extencion) {
            $this->dueno->extencions()->detach($extencion->id);
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * Engancha una extensión al dueño (creando la fila si la base no la tiene).
     *
     * @param  string  $slug
     * @return void
     */
    protected function dar_extension($slug)
    {
        $extencion = ExtencionEmpresa::where('slug', $slug)->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');

        $this->extensiones_enganchadas[] = $extencion;
    }

    /**
     * Una sucursal del dueño.
     *
     * @param  string  $nombre
     * @return Address
     */
    protected function sucursal($nombre)
    {
        return Address::create(['street' => $nombre, 'user_id' => $this->dueno->id]);
    }

    /**
     * Arma las tres sucursales del caso San Blas.
     *
     * @return void
     */
    protected function sucursales_de_san_blas()
    {
        $this->corralon = $this->sucursal('Dep. 02 CORRALON');
        $this->ferreteria = $this->sucursal('Dep. 01 FERRETERIA');
        $this->ceramicas = $this->sucursal('Dep. 03 CERAMICAS');
    }

    /**
     * «ARENA LAVADA» con el reparto del informe: 92,5 / -60,25 / -2 (total 30,25).
     *
     * @param  float  $corralon
     * @param  float  $ferreteria
     * @param  float  $ceramicas
     * @return Article
     */
    protected function arena_lavada($corralon = 92.5, $ferreteria = -60.25, $ceramicas = -2)
    {
        $this->sucursales_de_san_blas();

        $articulo = Article::create([
            'name'        => 'zz-m1 ARENA LAVADA',
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => 1000,
            'cost'        => 500,
            'stock'       => $corralon + $ferreteria + $ceramicas,
            'iva_id'      => 2,
        ]);

        // Estado DEL QUE SE PARTE: se escribe el pivot directo, no es la carga que se prueba.
        $this->stock_en($articulo, $this->corralon, $corralon);
        $this->stock_en($articulo, $this->ferreteria, $ferreteria);
        $this->stock_en($articulo, $this->ceramicas, $ceramicas);

        return $articulo;
    }

    /**
     * Le pone stock al artículo en un depósito escribiendo el pivot directo.
     *
     * @param  Article  $articulo
     * @param  Address  $deposito
     * @param  float  $cantidad
     * @return void
     */
    protected function stock_en($articulo, $deposito, $cantidad)
    {
        $articulo->addresses()->syncWithoutDetaching([$deposito->id => ['amount' => $cantidad]]);
    }

    /**
     * El `amount` del pivot leído de la base en este instante.
     *
     * @param  int  $article_id
     * @param  int  $address_id
     * @return float|null
     */
    protected function pivot($article_id, $address_id)
    {
        $fila = DB::table('address_article')
            ->where('article_id', (int) $article_id)
            ->where('address_id', (int) $address_id)
            ->first(['amount']);

        return is_null($fila) ? null : (float) $fila->amount;
    }

    /**
     * Cantidad de movimientos de stock del artículo.
     *
     * @param  int  $article_id
     * @return int
     */
    protected function movimientos($article_id)
    {
        return (int) DB::table('stock_movements')->where('article_id', (int) $article_id)->count();
    }

    /**
     * Conversación de quien se pase (o del dueño) con su assistant 'pendiente'.
     *
     * @param  string  $pedido
     * @param  User|null  $persona
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido, $persona = null)
    {
        $persona = is_null($persona) ? $this->dueno : $persona;

        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $persona->id]);

        AiMessage::create([
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => $pedido,
            'estado'             => 'listo',
        ]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Ejecuta una herramienta de carga por el despacho real y devuelve lo que ve el modelo.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  string  $herramienta
     * @param  array  $input
     * @return array
     */
    protected function herramienta($conversation, $assistant, $herramienta, array $input)
    {
        $resultado = HerramientasDeCarga::ejecutar($herramienta, $input, $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'La herramienta devolvió una falla técnica: ' . $resultado['content']);

        return json_decode($resultado['content'], true);
    }

    /**
     * Confirma la tarjeta por el endpoint real, el mismo que aprieta la persona.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  int  $tarjeta_id
     * @return \Illuminate\Testing\TestResponse
     */
    protected function confirmar($conversation, $assistant, $tarjeta_id)
    {
        $assistant->contenido = 'Te dejé la tarjeta para confirmar.';
        $assistant->estado = 'listo';
        $assistant->save();

        return $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $tarjeta_id . '/confirmar');
    }

    /**
     * Los renglones de la tarjeta como líneas «etiqueta: valor».
     *
     * @param  AiMessageAction  $accion
     * @return array<int,string>
     */
    protected function lineas_de($accion)
    {
        $lineas = [];

        foreach ($accion->presentacion['renglones'] as $renglon) {
            $lineas[] = $renglon['etiqueta'] . ': ' . $renglon['valor'];
        }

        return $lineas;
    }

    /**
     * Un empleado del dueño con los permisos que se le pasen por slug.
     *
     * @param  array<int,string>  $slugs
     * @param  int|null  $address_id
     * @return User
     */
    protected function empleado(array $slugs, $address_id = null)
    {
        $empleado = User::create([
            'name'       => 'Empleado m1',
            'email'      => 'empleado-m1-' . uniqid() . '@test.local',
            'password'   => Hash::make('secreto'),
            'owner_id'   => $this->dueno->id,
            'address_id' => $address_id,
        ]);

        $ids = [];

        foreach ($slugs as $slug) {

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

    // =====================================================================
    // CA1 — todo en Corralón en una sola tarjeta
    // =====================================================================

    /**
     * CA1: fijar 94,5 en Corralón con `los_demas_en_cero` arma UNA tarjeta con los tres depósitos y el
     * total; al confirmar los pivots quedan 94,5 / 0 / 0, `articles.stock` en 94,5 y hay un movimiento
     * por depósito tocado.
     *
     * @test
     */
    public function ca1_todo_en_corralon_en_una_sola_tarjeta()
    {
        $articulo = $this->arena_lavada();

        $movimientos_antes = $this->movimientos($articulo->id);

        list($conversation, $assistant) = $this->conversacion('Dejá todo el stock de la arena lavada en Corralón');

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_stock_en_deposito', [
            'articulo'         => 'zz-m1 ARENA LAVADA',
            'deposito'         => 'Dep. 02 CORRALON',
            'cantidad'         => 94.5,
            'modo'             => 'fijar',
            'los_demas_en_cero' => true,
        ]);

        $this->assertTrue(!empty($respuesta['ok']), 'La propuesta tiene que armarse: ' . json_encode($respuesta));
        $this->assertSame(1, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'Una sola tarjeta.');

        $accion = AiMessageAction::find($respuesta['tarjeta_id']);
        $this->assertSame(AiMessageAction::TIPO_STOCK_DEPOSITO, $accion->tipo);

        $lineas = $this->lineas_de($accion);

        $this->assertContains('Dep. 02 CORRALON: 92,5 → 94,5', $lineas, json_encode($lineas));
        $this->assertContains('Dep. 01 FERRETERIA: -60,25 → 0', $lineas, json_encode($lineas));
        $this->assertContains('Dep. 03 CERAMICAS: -2 → 0', $lineas, json_encode($lineas));
        $this->assertContains('Total del artículo: 30,25 → 94,5', $lineas, json_encode($lineas));

        // Antes del sí no se movió nada.
        $this->assertEqualsWithDelta(-60.25, $this->pivot($articulo->id, $this->ferreteria->id), self::DELTA);

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $this->assertEqualsWithDelta(94.5, $this->pivot($articulo->id, $this->corralon->id), self::DELTA);
        $this->assertEqualsWithDelta(0, $this->pivot($articulo->id, $this->ferreteria->id), self::DELTA, 'Ferretería quedó con negativo.');
        $this->assertEqualsWithDelta(0, $this->pivot($articulo->id, $this->ceramicas->id), self::DELTA, 'Cerámicas quedó con negativo.');

        $this->assertEqualsWithDelta(94.5, (float) DB::table('articles')->where('id', $articulo->id)->value('stock'), self::DELTA);

        $this->assertSame(3, $this->movimientos($articulo->id) - $movimientos_antes, 'Un StockMovement por depósito tocado.');

        $texto = AiMessageAction::find($respuesta['tarjeta_id'])->resultado->texto;

        $this->assertStringContainsString('Dep. 02 CORRALON', $texto);
        $this->assertStringContainsString('Dep. 01 FERRETERIA', $texto);
        $this->assertStringContainsString('Dep. 03 CERAMICAS', $texto);
        $this->assertStringContainsString('92,5 → 94,5', $texto);
        $this->assertStringContainsString('-60,25 → 0', $texto);
        $this->assertStringContainsString('-2 → 0', $texto);
    }

    // =====================================================================
    // CA2 — juntar
    // =====================================================================

    /**
     * CA2 (a): modo `juntar` sin cantidad deja la suma de todos en el destino y el total no cambia.
     *
     * @test
     */
    public function ca2_juntar_deja_el_total_en_un_deposito()
    {
        $articulo = $this->arena_lavada();

        list($conversation, $assistant) = $this->conversacion('Pasá todo el stock a Corralón');

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_stock_en_deposito', [
            'articulo' => 'zz-m1 ARENA LAVADA',
            'deposito' => 'Dep. 02 CORRALON',
            'modo'     => 'juntar',
        ]);

        $this->assertTrue(!empty($respuesta['ok']), 'juntar no necesita cantidad: ' . json_encode($respuesta));

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $this->assertEqualsWithDelta(30.25, $this->pivot($articulo->id, $this->corralon->id), self::DELTA);
        $this->assertEqualsWithDelta(0, $this->pivot($articulo->id, $this->ferreteria->id), self::DELTA);
        $this->assertEqualsWithDelta(0, $this->pivot($articulo->id, $this->ceramicas->id), self::DELTA);
        $this->assertEqualsWithDelta(30.25, (float) DB::table('articles')->where('id', $articulo->id)->value('stock'), self::DELTA);
    }

    /**
     * CA2 (b): si entre la tarjeta y el sí Ferretería pasa a -65,25, al confirmar Corralón queda en
     * 25,25 (la suma de ahora), los otros en 0 y el texto avisa que el stock cambió desde la tarjeta.
     *
     * @test
     */
    public function ca2_juntar_respeta_lo_que_cambio_antes_del_si()
    {
        $articulo = $this->arena_lavada();

        list($conversation, $assistant) = $this->conversacion('Pasá todo el stock a Corralón');

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_stock_en_deposito', [
            'articulo' => 'zz-m1 ARENA LAVADA',
            'deposito' => 'Dep. 02 CORRALON',
            'modo'     => 'juntar',
        ]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta));

        // En el medio Ferretería vende 5 más (pivot escrito directo).
        $this->stock_en($articulo, $this->ferreteria, -65.25);

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $this->assertEqualsWithDelta(25.25, $this->pivot($articulo->id, $this->corralon->id), self::DELTA);
        $this->assertEqualsWithDelta(0, $this->pivot($articulo->id, $this->ferreteria->id), self::DELTA);
        $this->assertEqualsWithDelta(0, $this->pivot($articulo->id, $this->ceramicas->id), self::DELTA);

        $texto = AiMessageAction::find($respuesta['tarjeta_id'])->resultado->texto;

        $this->assertStringContainsString('cambió', $texto, 'El texto tiene que avisar que el stock cambió desde la tarjeta: ' . $texto);
        $this->assertStringContainsString('25,25', $texto);
    }

    // =====================================================================
    // CA3 — permisos y una sola sucursal
    // =====================================================================

    /**
     * CA3 (a): un empleado con sólo `article.edit_stock_only_sucursal` (su sucursal = Corralón) que pide
     * consolidar toca depósitos ajenos: error que nombra el depósito y CERO tarjetas.
     *
     * @test
     */
    public function ca3_empleado_de_una_sucursal_no_consolida()
    {
        $articulo = $this->arena_lavada();

        $empleado = $this->empleado(['article.edit_stock_only_sucursal'], $this->corralon->id);

        list($conversation, $assistant) = $this->conversacion('Dejá todo en Corralón', $empleado);

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_stock_en_deposito', [
            'articulo'          => 'zz-m1 ARENA LAVADA',
            'deposito'          => 'Dep. 02 CORRALON',
            'cantidad'          => 94.5,
            'modo'              => 'fijar',
            'los_demas_en_cero' => true,
        ]);

        $this->assertFalse(!empty($respuesta['ok']), 'No puede tocar los depósitos ajenos: ' . json_encode($respuesta));
        $this->assertStringContainsString('Dep. 01 FERRETERIA', (string) $respuesta['error'], 'El error nombra el depósito que no puede tocar.');
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
        $this->assertEqualsWithDelta(-60.25, $this->pivot($articulo->id, $this->ferreteria->id), self::DELTA);
    }

    /**
     * CA3 (b): en un negocio de UNA sola sucursal el parámetro se ignora: misma tarjeta de stock total de
     * hoy (la del test 108).
     *
     * @test
     */
    public function ca3_una_sola_sucursal_sigue_con_el_total()
    {
        $this->assertNotNull(Address::unica_sucursal_de($this->dueno->id), 'El fixture del dueño tiene UNA sola sucursal.');

        $articulo = Article::create([
            'name'        => 'zz-m1 Un solo depósito',
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => 1000,
            'cost'        => 500,
            'stock'       => null,
            'iva_id'      => 2,
        ]);

        list($conversation, $assistant) = $this->conversacion('Dejá todo en un solo depósito');

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_stock_en_deposito', [
            'articulo'          => 'zz-m1 Un solo depósito',
            'deposito'          => 'Florida',
            'cantidad'          => 6,
            'modo'              => 'fijar',
            'los_demas_en_cero' => true,
        ]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta));

        $accion = AiMessageAction::find($respuesta['tarjeta_id']);
        $this->assertSame('Stock del artículo', $accion->presentacion['titulo']);
        $this->assertSame(0, (int) $accion->datos['esperado']['address_id']);

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $this->assertEqualsWithDelta(6, (float) DB::table('articles')->where('id', $articulo->id)->value('stock'), self::DELTA);
    }

    // =====================================================================
    // CA4 — la tarjeta de UN depósito dice lo que no tocó
    // =====================================================================

    /**
     * CA4 (a): tarjeta de UN depósito {Corralón, sumar 2} sin `los_demas_en_cero`: la respuesta trae
     * `otros_depositos` y una nota que nombra `los_demas_en_cero`; el texto del resultado dice cómo
     * quedaron los demás.
     *
     * @test
     */
    public function ca4_un_solo_deposito_dice_los_que_quedaron()
    {
        $articulo = $this->arena_lavada();

        list($conversation, $assistant) = $this->conversacion('Sumale 2 a Corralón');

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_stock_en_deposito', [
            'articulo' => 'zz-m1 ARENA LAVADA',
            'deposito' => 'Dep. 02 CORRALON',
            'cantidad' => 2,
            'modo'     => 'sumar',
        ]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta));

        $this->assertArrayHasKey('otros_depositos', $respuesta, 'La respuesta tiene que decir qué otros depósitos tienen stock.');
        $this->assertCount(2, $respuesta['otros_depositos']);

        $por_nombre = [];

        foreach ($respuesta['otros_depositos'] as $otro) {
            $por_nombre[$otro['deposito']] = (float) $otro['stock'];
        }

        $this->assertEqualsWithDelta(-60.25, $por_nombre['Dep. 01 FERRETERIA'], self::DELTA);
        $this->assertEqualsWithDelta(-2, $por_nombre['Dep. 03 CERAMICAS'], self::DELTA);

        $this->assertArrayHasKey('nota_otros_depositos', $respuesta);
        $this->assertStringContainsString('los_demas_en_cero', $respuesta['nota_otros_depositos']);

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $texto = AiMessageAction::find($respuesta['tarjeta_id'])->resultado->texto;

        $this->assertStringContainsString('92,5 → 94,5', $texto);
        $this->assertStringContainsString(
            'Los demás depósitos quedaron como estaban: Dep. 01 FERRETERIA -60,25, Dep. 03 CERAMICAS -2',
            $texto
        );
    }

    /**
     * CA4 (b): si los otros depósitos están en 0, ni `otros_depositos` ni la frase del resultado.
     *
     * @test
     */
    public function ca4_sin_otros_con_stock_no_agrega_nada()
    {
        $articulo = $this->arena_lavada(92.5, 0, 0);

        list($conversation, $assistant) = $this->conversacion('Sumale 2 a Corralón');

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_stock_en_deposito', [
            'articulo' => 'zz-m1 ARENA LAVADA',
            'deposito' => 'Dep. 02 CORRALON',
            'cantidad' => 2,
            'modo'     => 'sumar',
        ]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta));
        $this->assertArrayNotHasKey('otros_depositos', $respuesta);
        $this->assertArrayNotHasKey('nota_otros_depositos', $respuesta);

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $texto = AiMessageAction::find($respuesta['tarjeta_id'])->resultado->texto;

        $this->assertStringContainsString('92,5 → 94,5', $texto);
        $this->assertStringNotContainsString('Los demás depósitos quedaron', $texto);
    }
}
