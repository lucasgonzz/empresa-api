<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeEscrituraIaHelper as Catalogo;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261217, unidad A4 (W7 y W8a): el resultado del alta de una bebida dice la verdad y se
 * lee bien.
 *
 * Caso real: un dueño dio de alta dos vinos con «Presentación: 6». La herramienta de alta de bebidas siempre
 * contestó «Se vende por botella: las 6 botellas por caja no quedaron guardadas como presentación de venta», pero
 * `presentacion` es obligatoria en el alta y valía 6: el sistema afirmaba algo FALSO. Además, el resultado salió con
 * las oraciones mezcladas: «…creado Se vende por botella… , con la descripción».
 *
 * Con presentación 1 los textos de siempre no cambian (AltaBebidasTest los fija): acá sólo se agrega lo nuevo.
 * Los tests miran el texto del resultado de la tarjeta confirmada y el artículo en la base.
 *
 * @group w17
 */
class W17_4_Texto_del_alta_de_bebida_Test extends EmpresaTestCase
{
    /** @var \App\Models\User */
    protected $dueno;

    /** @var \App\Models\AiConversation */
    protected $conversacion;

    /** @var \App\Models\AiMessage */
    protected $mensaje;

    /** @var array Datos base del alta de un vino. */
    protected $datos;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(function () {
            return Http::response([]);
        });

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();
        $this->dueno->agente_alta_bebidas = true;
        $this->dueno->agente_confianza = 'cauteloso';
        $this->dueno->listas_de_precio = 0;
        $this->dueno->save();

        foreach (['agentes_ia', 'vinoteca'] as $slug) {
            $e = ExtencionEmpresa::where('slug', $slug)->first() ?: ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
            $this->dueno->extencions()->syncWithoutDetaching([$e->id]);
        }

        $this->dueno->load('extencions');
        $this->actingAs($this->dueno, 'web');

        $this->conversacion = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);
        $this->mensaje = AiMessage::create(['ai_conversation_id' => $this->conversacion->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        $this->datos = [
            'name'         => 'Vino tinto de prueba W17',
            'cost'         => 7500,
            'percentage_gain' => 25,
            'presentacion' => 6,
            'provider_id'  => $this->catalogo('providers', 'Proveedor W17'),
            'category_id'  => $this->catalogo('categories', 'Bebidas W17'),
            'bodega_id'    => $this->catalogo('bodegas', 'Bodega W17'),
            'cepa_id'      => $this->catalogo('cepas', 'Cepa W17'),
            'aplicar_iva'  => false,
        ];

        Catalogo::olvidar();
    }

    // ---------------------------------------------------------------------------------- helpers

    /**
     * Una fila de un catálogo del dueño.
     *
     * @param  string  $tabla
     * @param  string  $nombre
     * @return int
     */
    protected function catalogo($tabla, $nombre)
    {
        return DB::table($tabla)->insertGetId(['name' => $nombre, 'user_id' => $this->dueno->id]);
    }

    /**
     * Arma la tarjeta de alta de la bebida con la herramienta de verdad.
     *
     * @param  array  $cambios  Cambios a los datos base.
     * @param  array  $bebida  Cambios a la parte de bebida.
     * @param  array  $extras  Extras de la propuesta (descripción, depósito, etc.).
     * @return \App\Models\AiMessageAction
     */
    protected function proponer(array $cambios = [], array $bebida = [], array $extras = [])
    {
        $datos = array_replace($this->datos, $cambios);
        $datos['bebida'] = array_merge(['es_vino' => true, 'botellas_por_caja' => 6, 'sin_imagen' => true], $bebida);

        $resultado = HerramientasDeCarga::ejecutar('proponer_alta', array_merge(['entidad' => 'article', 'datos' => $datos], $extras), $this->conversacion, $this->mensaje);

        $this->assertFalse($resultado['is_error'], $resultado['content']);

        return AiMessageAction::where('ai_conversation_id', $this->conversacion->id)->where('estado', 'propuesta')->latest('id')->firstOrFail();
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
     * CA18. Alta con presentación 6 y sin cajas: el artículo queda con presentación 6 y el resultado dice «Se vende
     * por caja de 6 botellas», nunca «Se vende por botella».
     *
     * @test
     */
    public function ca18_con_presentacion_6_sin_cajas_el_resultado_dice_que_se_vende_por_caja()
    {
        $accion = $this->proponer();
        $texto  = $this->confirmar_y_leer($accion);

        $this->assertEquals(6, Article::where('user_id', $this->dueno->id)->where('name', $this->datos['name'])->firstOrFail()->presentacion);

        $this->assertStringContainsString('Se vende por caja de 6 botellas', $texto);
        $this->assertStringNotContainsString('Se vende por botella', $texto);
        $this->assertStringNotContainsString('no quedaron guardadas como presentación de venta', $texto);
    }

    /**
     * CA18 (la tarjeta). La tarjeta que ve la persona antes de confirmar no dice «Se vende por botella» cuando la
     * presentación es 6.
     *
     * @test
     */
    public function ca18_la_tarjeta_tampoco_dice_que_se_vende_por_botella_con_presentacion_6()
    {
        $accion = $this->proponer();

        $this->assertStringNotContainsString('Se vende por botella', json_encode($accion->presentacion, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('caja de 6 botellas', json_encode($accion->presentacion, JSON_UNESCAPED_UNICODE));
    }

    /**
     * CA19. Con 2 cajas de 6: el stock queda en 12, el resultado dice «2 cajas × 6 = 12» y no «no quedó configurada
     * como presentación de venta».
     *
     * @test
     */
    public function ca19_con_dos_cajas_de_seis_el_stock_es_12_y_el_texto_muestra_la_cuenta()
    {
        $accion = $this->proponer([], ['cajas' => 2, 'cajas_confirmadas' => true], $this->deposito());

        $this->assertEquals(12, $accion->datos['extras']['stock_inicial']['cantidad']);

        $texto = $this->confirmar_y_leer($accion);

        $this->assertEquals(12, Article::where('user_id', $this->dueno->id)->where('name', $this->datos['name'])->firstOrFail()->stock);
        $this->assertStringContainsString('2 cajas × 6 = 12', $texto);
        $this->assertStringNotContainsString('no quedó configurada como presentación de venta', $texto);
    }

    /**
     * CA20. El orden y la puntuación del resultado: «Artículo X creado, con la descripción…» pegado a «creado», y
     * después las oraciones de la bebida, cada una terminada en punto.
     *
     * @test
     */
    public function ca20_el_resultado_se_lee_en_orden_y_cada_oracion_termina_en_punto()
    {
        $accion = $this->proponer([], [], ['descripcion' => 'Vino tinto de cuerpo medio, ideal para carnes rojas.']);
        $texto  = $this->confirmar_y_leer($accion);

        $this->assertMatchesRegularExpression('/creado, con la descripci[oó]n/u', $texto, 'La descripción va pegada a «creado»: ' . $texto);
        $this->assertDoesNotMatchRegularExpression('/\s,/u', $texto, 'Ninguna coma queda suelta tras un espacio: ' . $texto);

        $this->assertMatchesRegularExpression('/creado, con la descripci[oó]n\.\s+Se vende por caja de 6 botellas\./u', $texto, 'Primero lo creado y su descripción, y después la presentación, cada oración con su punto: ' . $texto);
        $this->assertStringEndsWith('.', trim($texto));
        $this->assertDoesNotMatchRegularExpression('/\.\./u', $texto, 'Ningún punto duplicado: ' . $texto);
    }

    /**
     * CA20 (no regresión). Con presentación 1 los textos de siempre quedan idénticos.
     *
     * @test
     */
    public function ca20_con_presentacion_1_los_textos_no_cambian()
    {
        $accion = $this->proponer(['presentacion' => 1]);

        $renglones = array_column($accion->presentacion['renglones'], 'valor', 'etiqueta');

        $this->assertSame('Se vende por botella: las 6 botellas por caja no se guardan como presentación de venta.', $renglones['Caja logística']);

        $texto = $this->confirmar_y_leer($accion);

        $this->assertStringContainsString('Se vende por botella: las 6 botellas por caja no quedaron guardadas como presentación de venta.', $texto);
    }

    /**
     * CA20 (no regresión). Con presentación 1 y cajas, el texto de la conversión de siempre.
     *
     * @test
     */
    public function ca20_con_presentacion_1_y_cajas_el_texto_de_la_conversion_no_cambia()
    {
        $accion = $this->proponer(['presentacion' => 1], ['cajas' => 2, 'cajas_confirmadas' => true], $this->deposito());

        $texto = $this->confirmar_y_leer($accion);

        $this->assertStringContainsString('La caja logística se usó solo para convertir este ingreso, no quedó configurada como presentación de venta.', $texto);
    }
}
