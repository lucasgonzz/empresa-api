<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeEscrituraIaHelper as Catalogo;
use App\Http\Controllers\Helpers\asistente_ia\FormatoIaHelper;
use App\Jobs\GenerateArticleEmbeddingJob;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\PriceType;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261225 (AC1, CA1 a CA9) — el alta muestra el precio antes del «sí» y no multiplica un pack.
 *
 * El caso real (vinoteca con alta de bebidas): «Cerveza Corona Cero Alcohol pack x 24», costo $41.800, margen 25 %. El
 * asistente cargó el costo DEL PACK con presentación 24, la tarjeta no mostraba ningún precio y al confirmar quedó en
 * $1.254.000 (41.800 × 1,25 × 24) en vez de $52.250.
 *
 * La cuenta es lineal a propósito: sin IVA, sin redondeo, sin impuesto sobre ventas y sin listas de precio. Los montos
 * se comparan con FormatoIaHelper::monto(), nunca con un número armado a mano. Nada sale a la red. PHP 7.4.
 *
 * @group chat-ia
 */
class AC25_1_Alta_de_pack_con_el_costo_del_pack_Test extends EmpresaTestCase
{
    /** El nombre del artículo del caso real. */
    const NOMBRE_DEL_PACK = 'Cerveza Corona Cero Alcohol pack x 24';

    /** El helper nuevo del plan (todavía no existe cuando se escriben estos tests). */
    const HELPER = 'App\\Http\\Controllers\\Helpers\\asistente_ia\\PrecioDelAltaPorCajaIaHelper';

    /** @var \App\Models\User */
    protected $dueno;

    /** @var \App\Models\AiConversation */
    protected $conversacion;

    /** @var \App\Models\AiMessage */
    protected $mensaje;

    /** @var array Datos base del alta (los del caso real). */
    protected $datos;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(function () {
            return Http::response([]);
        });

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();

        User::where('id', $this->dueno->id)->update([
            'agente_alta_bebidas'           => true,
            'agente_confianza'              => 'cauteloso',
            'listas_de_precio'              => 0,
            'percentage_gain'               => 0,
            'redondear_precios_en_centavos' => 0,
        ]);
        $this->dueno = User::find($this->dueno->id);

        foreach (['agentes_ia', 'vinoteca'] as $slug) {
            $extencion = ExtencionEmpresa::where('slug', $slug)->first() ?: ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
            $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        }

        // Sin impuesto sobre ventas: el fixture trae un IIBB que divide el precio y ensucia la cuenta.
        DB::table('sale_taxes')->where('user_id', $this->dueno->id)->update(['activo' => 0]);
        ArticlePricesHelper::$sale_taxes_cache = [];

        $this->dueno->load('extencions');
        $this->actingAs($this->dueno, 'web');

        $this->conversacion = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);
        $this->mensaje = AiMessage::create(['ai_conversation_id' => $this->conversacion->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        $this->datos = [
            'name'            => self::NOMBRE_DEL_PACK,
            'cost'            => 41800,
            'percentage_gain' => 25,
            'presentacion'    => 24,
            'provider_id'     => $this->fila_de_catalogo('providers', 'Proveedor AC25'),
            'category_id'     => $this->fila_de_catalogo('categories', 'Cervezas AC25'),
            'aplicar_iva'     => false,
        ];

        Catalogo::olvidar();
    }

    protected function tearDown(): void
    {
        // La caché en memoria no se deshace con la transacción: que los otros tests la vuelvan a leer.
        ArticlePricesHelper::$sale_taxes_cache = [];

        parent::tearDown();
    }

    // ---------------------------------------------------------------------------------- helpers

    /**
     * Una fila de un catálogo del dueño.
     *
     * @param  string  $tabla
     * @param  string  $nombre
     * @return int
     */
    protected function fila_de_catalogo($tabla, $nombre)
    {
        return DB::table($tabla)->insertGetId(['name' => $nombre, 'user_id' => $this->dueno->id]);
    }

    /**
     * La parte `bebida` del caso real (cerveza: sin cepa y sin bodega, sin foto).
     *
     * @param  array  $cambios
     * @return array
     */
    protected function bebida(array $cambios = [])
    {
        return array_merge(['es_vino' => false, 'sin_bodega' => true, 'botellas_por_caja' => 24, 'sin_imagen' => true], $cambios);
    }

    /**
     * Llama a la herramienta de verdad y devuelve su resultado crudo.
     *
     * @param  array  $datos  Los datos del alta (ya completos).
     * @param  array  $argumentos  Extras de la propuesta (bebida, depósito, reemplaza_a…).
     * @return array
     */
    protected function llamar(array $datos, array $argumentos = [])
    {
        return HerramientasDeCarga::ejecutar('proponer_alta', array_merge(['entidad' => 'article', 'datos' => $datos], $argumentos), $this->conversacion, $this->mensaje);
    }

    /**
     * Arma la tarjeta y devuelve [tarjeta, respuesta que lee el modelo].
     *
     * @param  array  $datos
     * @param  array  $argumentos
     * @return array{0: \App\Models\AiMessageAction, 1: array}
     */
    protected function proponer(array $datos, array $argumentos = [])
    {
        $resultado = $this->llamar($datos, $argumentos);

        $this->assertFalse($resultado['is_error'], $resultado['content']);

        $accion = AiMessageAction::where('ai_conversation_id', $this->conversacion->id)->where('estado', 'propuesta')->latest('id')->firstOrFail();

        return [$accion, (array) json_decode($resultado['content'], true)];
    }

    /**
     * Confirma la tarjeta como lo hace el botón del chat y devuelve el texto del resultado.
     *
     * @param  \App\Models\AiMessageAction  $accion
     * @return string
     */
    protected function confirmar_y_leer($accion)
    {
        $this->mensaje->estado = 'listo';
        $this->mensaje->save();

        $this->actingAs($this->dueno->fresh(), 'sanctum');
        $this->postJson('api/ai-conversations/' . $this->conversacion->id . '/acciones/' . $accion->id . '/confirmar')->assertStatus(200);

        return (string) AiMessageAction::findOrFail($accion->id)->resultado->texto;
    }

    /**
     * Los renglones de una tarjeta como etiqueta => valor.
     *
     * @param  \App\Models\AiMessageAction  $accion
     * @return array<string,string>
     */
    protected function renglones($accion)
    {
        return array_column($accion->presentacion['renglones'], 'valor', 'etiqueta');
    }

    /**
     * Afirma el valor del renglón «Precio de venta» de la tarjeta.
     *
     * @param  string  $esperado
     * @param  \App\Models\AiMessageAction  $accion
     * @return void
     */
    protected function assert_precio_de_venta($esperado, $accion)
    {
        $renglones = $this->renglones($accion);

        $this->assertArrayHasKey('Precio de venta', $renglones, 'La tarjeta del alta tiene que traer el renglón «Precio de venta». Renglones: ' . json_encode($renglones, JSON_UNESCAPED_UNICODE));
        $this->assertSame($esperado, $renglones['Precio de venta']);
    }

    /**
     * El aviso de la tarjeta como texto.
     *
     * @param  \App\Models\AiMessageAction  $accion
     * @return string
     */
    protected function aviso($accion)
    {
        return (string) (isset($accion->presentacion['aviso']) ? $accion->presentacion['aviso'] : '');
    }

    /**
     * La pregunta del pack con el costo del caso.
     *
     * @return string
     */
    protected function pregunta_del_pack()
    {
        return '¿' . FormatoIaHelper::monto(41800) . ' es el costo del pack entero o de cada botella?';
    }

    /**
     * El artículo creado con ese nombre.
     *
     * @param  string  $nombre
     * @return \App\Models\Article
     */
    protected function articulo_creado($nombre)
    {
        return Article::where('user_id', $this->dueno->id)->where('name', $nombre)->firstOrFail();
    }

    /**
     * El extra de depósito si el negocio tiene uno (para cargar stock).
     *
     * @return array
     */
    protected function deposito()
    {
        $deposito = DB::table('addresses')->where('user_id', $this->dueno->id)->first();

        return $deposito ? ['deposito' => $deposito->street] : [];
    }

    // ------------------------------------------------------------------------------------ tests

    /**
     * CA1 (el caso real): sin que el modelo declare nada, el nombre «pack x 24» con presentación 24 se carga como el
     * pack (presentación 1), la tarjeta trae el precio y pregunta, y el «sí» corto confirma lo correcto.
     *
     * @test
     */
    public function ca1_pack_en_el_nombre_se_carga_como_el_pack_y_pregunta()
    {
        list($accion, $respuesta) = $this->proponer($this->datos, ['bebida' => $this->bebida()]);

        $this->assertEquals(1, $accion->datos['payload']['presentacion'], 'El artículo ya es el pack: la tarjeta queda con presentación 1.');
        $this->assert_precio_de_venta(FormatoIaHelper::monto(52250) . ' el pack de 24', $accion);
        $this->assertStringContainsString($this->pregunta_del_pack(), $this->aviso($accion));
        $this->assertStringContainsString(FormatoIaHelper::monto(1254000), $this->aviso($accion), 'El aviso muestra también lo que saldría por botella.');

        $this->assertTrue(!empty($respuesta['requiere_confirmacion']), 'El modelo tiene que esperar el sí.');
        $this->assertStringContainsString($this->pregunta_del_pack(), (string) (isset($respuesta['aviso']) ? $respuesta['aviso'] : ''), 'La pregunta viaja también al modelo.');

        $texto = $this->confirmar_y_leer($accion);
        $articulo = $this->articulo_creado(self::NOMBRE_DEL_PACK);

        $this->assertEquals(1, $articulo->presentacion);
        $this->assertEqualsWithDelta(41800, (float) $articulo->cost, 0.01);
        $this->assertEqualsWithDelta(52250, (float) $articulo->final_price, 0.01);
        $this->assertStringNotContainsString(FormatoIaHelper::monto(1254000), $texto);
    }

    /**
     * CA2: si el dueño contesta «por botella», la tarjeta corregida vuelve a presentación 24 (aunque el modelo no la
     * reenvíe), muestra el precio de la caja y ya no pregunta.
     *
     * @test
     */
    public function ca2_por_botella_restaura_la_presentacion_y_multiplica()
    {
        list($primera) = $this->proponer($this->datos, ['bebida' => $this->bebida()]);

        $this->assertEquals(1, $primera->datos['payload']['presentacion'], 'La primera tarjeta queda como pack (presentación 1).');

        $datos = $this->datos;
        unset($datos['presentacion']);

        list($accion) = $this->proponer($datos, ['bebida' => ['costo_del_pack' => false], 'reemplaza_a' => $primera->id]);

        $this->assertNotEquals($primera->id, $accion->id);
        $this->assertEquals(24, $accion->datos['payload']['presentacion']);
        $this->assert_precio_de_venta(FormatoIaHelper::monto(1254000) . ' la caja de 24 (' . FormatoIaHelper::monto(52250) . ' por unidad)', $accion);
        $this->assertStringNotContainsString('es el costo del pack entero', $this->aviso($accion));

        $this->confirmar_y_leer($accion);
        $articulo = $this->articulo_creado(self::NOMBRE_DEL_PACK);

        $this->assertEquals(24, $articulo->presentacion);
        $this->assertEqualsWithDelta(1254000, (float) $articulo->final_price, 0.01);
    }

    /**
     * CA3: con `bebida.costo_del_pack = true` declarado, se carga como el pack sin preguntar, y el resultado dice
     * «Se vende por pack».
     *
     * @test
     */
    public function ca3_costo_del_pack_declarado_no_pregunta()
    {
        list($accion) = $this->proponer($this->datos, ['bebida' => $this->bebida(['costo_del_pack' => true])]);

        $this->assertEquals(1, $accion->datos['payload']['presentacion']);
        $this->assert_precio_de_venta(FormatoIaHelper::monto(52250) . ' el pack de 24', $accion);
        $this->assertStringNotContainsString('es el costo del pack entero', $this->aviso($accion));

        $texto = $this->confirmar_y_leer($accion);

        $this->assertStringContainsString('Se vende por pack', $texto);
        $this->assertStringNotContainsString('Se vende por caja de 24', $texto);
        $this->assertStringNotContainsString('por botella', $texto);
    }

    /**
     * CA4: sin pack en el nombre, la presentación queda como la mandaron, pero la tarjeta muestra el precio de la
     * caja y por unidad antes del sí, y coincide con el que se guarda.
     *
     * @test
     */
    public function ca4_presentacion_6_muestra_el_precio_de_la_caja_antes_del_si()
    {
        $datos = array_replace($this->datos, ['name' => 'Vino tinto AC25', 'cost' => 7500, 'presentacion' => 6]);

        list($accion) = $this->proponer($datos, ['bebida' => $this->bebida(['botellas_por_caja' => 6])]);

        $this->assertEquals(6, $accion->datos['payload']['presentacion']);
        $this->assert_precio_de_venta(FormatoIaHelper::monto(56250) . ' la caja de 6 (' . FormatoIaHelper::monto(9375) . ' por unidad)', $accion);
        $this->assertStringNotContainsString('es el costo del pack entero', $this->aviso($accion));

        $this->confirmar_y_leer($accion);

        $this->assertEqualsWithDelta(56250, (float) $this->articulo_creado('Vino tinto AC25')->final_price, 0.01, 'El precio de la tarjeta es el que se guarda.');
    }

    /**
     * CA5: «x 473 ml» es una medida, no un pack: con presentación 473 no hay pregunta ni cambio de presentación.
     *
     * @test
     */
    public function ca5_medidas_no_son_pack()
    {
        $datos = array_replace($this->datos, ['name' => 'Cerveza lata x 473 ml', 'cost' => 100, 'presentacion' => 473]);

        list($accion) = $this->proponer($datos, ['bebida' => $this->bebida(['botellas_por_caja' => 1])]);

        $this->assertEquals(473, $accion->datos['payload']['presentacion']);
        $this->assertStringNotContainsString('es el costo del pack entero', $this->aviso($accion));
        $this->assert_precio_de_venta(FormatoIaHelper::monto(59125) . ' la caja de 473 (' . FormatoIaHelper::monto(125) . ' por unidad)', $accion);
    }

    /**
     * CA5: la lectura de las unidades del pack en el nombre.
     *
     * @test
     * @dataProvider nombres_de_articulos
     *
     * @param  string  $nombre
     * @param  int|null  $esperado
     * @return void
     */
    public function ca5_unidades_del_pack_en_el_nombre($nombre, $esperado)
    {
        $this->assertTrue(class_exists(self::HELPER), 'Falta el helper PrecioDelAltaPorCajaIaHelper.');
        $this->assertTrue(method_exists(self::HELPER, 'unidades_del_pack_en_el_nombre'), 'Falta unidades_del_pack_en_el_nombre().');

        $this->assertSame($esperado, call_user_func([self::HELPER, 'unidades_del_pack_en_el_nombre'], $nombre), $nombre);
    }

    /**
     * @return array<string,array{0: string, 1: int|null}>
     */
    public function nombres_de_articulos()
    {
        return [
            'pack x 24'        => [self::NOMBRE_DEL_PACK, 24],
            'Pack x24'         => ['Cerveza Quilmes Pack x24', 24],
            'caja de 24'       => ['Cerveza Stella caja de 24', 24],
            '24 u.'            => ['Agua mineral 24 u.', 24],
            'x 750ml'          => ['Vino Malbec x 750ml', null],
            '1,5 L'            => ['Gaseosa cola 1,5 L', null],
            'lata x 473 ml'    => ['Cerveza lata x 473 ml', null],
        ];
    }

    /**
     * CA6: el artículo es el pack, así que el stock va en packs: no se mezcla con «cajas».
     *
     * @test
     */
    public function ca6_pack_con_cajas_pide_el_stock_en_packs()
    {
        $resultado = $this->llamar($this->datos, array_merge(
            ['bebida' => $this->bebida(['cajas' => 2, 'cajas_confirmadas' => true])],
            $this->deposito()
        ));

        // Un rechazo de negocio vuelve con ok=false y SIN is_error (is_error queda para las fallas técnicas).
        $decodificado = json_decode($resultado['content'], true);
        $this->assertFalse($decodificado['ok'], 'Con un pack y «cajas» tiene que frenar: ' . $resultado['content']);
        $this->assertFalse($resultado['is_error'], $resultado['content']);
        $this->assertStringContainsString('el stock va en packs', $resultado['content']);
        $this->assertStringContainsString('No se cargó nada', $resultado['content']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $this->conversacion->id)->count(), 'No se arma ninguna tarjeta.');
    }

    /**
     * CA7: el alta genérica (alta de bebidas apagada, vinoteca) también muestra el precio y pregunta, sin cambiar la
     * presentación.
     *
     * @test
     */
    public function ca7_alta_generica_muestra_el_precio_y_pregunta()
    {
        User::where('id', $this->dueno->id)->update(['agente_alta_bebidas' => false]);
        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');
        $this->actingAs($this->dueno, 'web');
        Catalogo::olvidar();

        list($accion, $respuesta) = $this->proponer($this->datos);

        $this->assertEquals(24, $accion->datos['payload']['presentacion'], 'El alta genérica no cambia la presentación.');
        $this->assert_precio_de_venta(FormatoIaHelper::monto(1254000) . ' la caja de 24 (' . FormatoIaHelper::monto(52250) . ' por unidad)', $accion);
        $this->assertStringContainsString($this->pregunta_del_pack(), $this->aviso($accion));
        $this->assertTrue(!empty($respuesta['requiere_confirmacion']), 'El modelo tiene que esperar el sí.');
    }

    /**
     * CA8 (guarda, pasa hoy y tiene que seguir): con listas de precio el alta no suma «Precio de venta».
     *
     * @test
     */
    public function ca8_con_listas_no_suma_el_precio()
    {
        User::where('id', $this->dueno->id)->update(['listas_de_precio' => 1]);
        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');
        $this->actingAs($this->dueno, 'web');

        PriceType::create(['name' => 'LISTA AC25 GENERAL', 'percentage' => 30, 'position' => 1, 'user_id' => $this->dueno->id]);
        Catalogo::olvidar();

        $datos = $this->datos;
        unset($datos['percentage_gain']);

        list($accion) = $this->proponer($datos, [
            'bebida'             => $this->bebida(),
            'margenes_por_lista' => [['lista' => 'todas', 'margen' => 25]],
        ]);

        $this->assertArrayNotHasKey('Precio de venta', $this->renglones($accion));
    }

    /**
     * CA8 (guarda, pasa hoy y tiene que seguir): sin vinoteca, un alta genérica con presentación 6 no suma renglón ni
     * pregunta.
     *
     * @test
     */
    public function ca8_sin_vinoteca_no_cambia()
    {
        User::where('id', $this->dueno->id)->update(['agente_alta_bebidas' => false]);
        $vinoteca = ExtencionEmpresa::where('slug', 'vinoteca')->firstOrFail();
        $this->dueno->extencions()->detach($vinoteca->id);
        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');
        $this->actingAs($this->dueno, 'web');
        Catalogo::olvidar();

        list($accion) = $this->proponer(array_replace($this->datos, ['presentacion' => 6]));

        $this->assertArrayNotHasKey('Precio de venta', $this->renglones($accion));
        $this->assertStringNotContainsString('es el costo del pack entero', $this->aviso($accion));
    }

    /**
     * CA9: simular el precio no deja ningún artículo ni despacha el embedding antes de confirmar.
     *
     * @test
     */
    public function ca9_la_simulacion_no_deja_articulo_ni_embedding()
    {
        Queue::fake();

        $antes = DB::table('articles')->where('user_id', $this->dueno->id)->count();
        $datos = array_replace($this->datos, ['name' => 'Vino tinto AC25', 'cost' => 7500, 'presentacion' => 6]);

        list($accion) = $this->proponer($datos, ['bebida' => $this->bebida(['botellas_por_caja' => 6])]);

        // Primero: hubo una simulación (la tarjeta trae el número)…
        $this->assert_precio_de_venta(FormatoIaHelper::monto(56250) . ' la caja de 6 (' . FormatoIaHelper::monto(9375) . ' por unidad)', $accion);

        // …y no dejó nada atrás.
        $this->assertSame($antes, DB::table('articles')->where('user_id', $this->dueno->id)->count(), 'La simulación no deja artículos.');
        $this->assertSame(0, DB::table('articles')->where('name', 'Vino tinto AC25')->count());
        Queue::assertNotPushed(GenerateArticleEmbeddingJob::class);
    }
}
