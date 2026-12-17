<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\Provider;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261217, unidad A10 (W24): los mínimos, sin mezclar.
 *
 * Caso real: un dueño preguntó cuántos artículos de un proveedor estaban por debajo del mínimo. `consultar_faltantes`
 * junta «sin stock» y «bajo el mínimo» en una sola lista y no dice cuántos de los artículos tienen un mínimo cargado:
 * el modelo contó los que están en cero como si estuvieran bajo el mínimo (y de los doce que se miraron, ninguno tenía
 * mínimo).
 *
 * Lo que se pide: la respuesta suma, sobre TODOS los artículos considerados (no sólo los de la lista), tres números
 * al final (`con_minimo_cargado`, `bajo_el_minimo`, `sin_stock`) y una frase en la nota que le dice al modelo que
 * conteste primero cuántos tienen mínimo cargado y que sin stock no es bajo el mínimo.
 *
 * Lo que ya existía (`articulos`, `articulos_considerados`, `faltantes`, `total_faltante`) no se toca: los tests de
 * esa herramienta siguen valiendo.
 *
 * @group w17
 */
class W17_10_Minimos_del_proveedor_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var \App\Models\User */
    protected $comercio;

    /** @var \App\Models\Provider */
    protected $proveedor;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-deepseek-de-prueba-w17-10', 'broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio minimos W17',
            'company_name' => 'Mayorista W17',
            'email'        => 'minimos-w17-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->proveedor = Provider::create(['name' => 'PROVEEDOR W17', 'user_id' => $this->comercio->id]);
    }

    // ---------------------------------------------------------------------------------- helpers

    /**
     * Un artículo del proveedor con su stock y, si se pide, su mínimo.
     *
     * @param  string  $nombre
     * @param  float  $stock
     * @param  float|null  $minimo
     * @return \App\Models\Article
     */
    protected function articulo($nombre, $stock, $minimo = null)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => 1000,
            'cost'        => 500,
            'stock'       => $stock,
            'stock_min'   => $minimo,
            'iva_id'      => 2,
            'provider_id' => $this->proveedor->id,
        ])->fresh();
    }

    /**
     * Doce artículos del proveedor: $en_cero sin stock y el resto con stock de sobra; ninguno con mínimo.
     *
     * @param  int  $en_cero
     * @return void
     */
    protected function doce_sin_minimo($en_cero = 1)
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->articulo('Articulo ' . str_pad($i, 2, '0', STR_PAD_LEFT) . ' W17', $i <= $en_cero ? 0 : 20);
        }
    }

    /**
     * Corre `consultar_faltantes` por el despacho real y devuelve el cuerpo decodificado.
     *
     * @param  array  $input
     * @return array
     */
    protected function faltantes(array $input)
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'cuántos están por debajo del mínimo', 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true, 'canal' => AiMessage::CANAL_WHATSAPP]);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_w17_10_' . uniqid(),
            'name'  => 'consultar_faltantes',
            'input' => $input,
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);
        $this->assertArrayNotHasKey('error', $cuerpo, json_encode($cuerpo));

        return $cuerpo;
    }

    /**
     * Afirma que la respuesta trae los tres números nuevos (para que, si faltan, el rojo diga eso y no un índice
     * indefinido).
     *
     * @param  array  $cuerpo
     * @return void
     */
    protected function assertConLosTresNumeros(array $cuerpo)
    {
        foreach (['con_minimo_cargado', 'bajo_el_minimo', 'sin_stock'] as $clave) {
            $this->assertArrayHasKey($clave, $cuerpo, 'La respuesta tiene que traer «' . $clave . '»: ' . json_encode(array_keys($cuerpo)));
        }
    }

    // ------------------------------------------------------------------------------------ tests

    /**
     * CA32 (a). Doce artículos, ninguno con mínimo y uno en cero: considerados 12, con_minimo_cargado 0,
     * bajo_el_minimo 0 y sin_stock 1.
     *
     * @test
     */
    public function ca32_sin_minimos_cargados_el_cero_es_sin_stock_y_no_bajo_el_minimo()
    {
        $this->doce_sin_minimo(1);

        $cuerpo = $this->faltantes(['proveedor' => 'PROVEEDOR W17']);

        $this->assertSame(12, $cuerpo['articulos_considerados']);
        $this->assertConLosTresNumeros($cuerpo);
        $this->assertSame(0, $cuerpo['con_minimo_cargado']);
        $this->assertSame(0, $cuerpo['bajo_el_minimo']);
        $this->assertSame(1, $cuerpo['sin_stock']);
    }

    /**
     * CA32 (b). Con dos mínimos cargados y uno por debajo: con_minimo_cargado 2 y bajo_el_minimo 1 (y el que está en
     * cero sin mínimo sigue siendo sin_stock, no bajo el mínimo).
     *
     * @test
     */
    public function ca32_con_dos_minimos_y_uno_por_debajo_se_cuentan_por_separado()
    {
        $this->doce_sin_minimo(1);

        // Dos de los que tienen stock de sobra pasan a tener mínimo: uno por debajo (3 < 10) y otro holgado (20 > 5).
        Article::where('user_id', $this->comercio->id)->where('name', 'Articulo 02 W17')->update(['stock' => 3, 'stock_min' => 10]);
        Article::where('user_id', $this->comercio->id)->where('name', 'Articulo 03 W17')->update(['stock_min' => 5]);

        $cuerpo = $this->faltantes(['proveedor' => 'PROVEEDOR W17']);

        $this->assertSame(12, $cuerpo['articulos_considerados']);
        $this->assertConLosTresNumeros($cuerpo);
        $this->assertSame(2, $cuerpo['con_minimo_cargado']);
        $this->assertSame(1, $cuerpo['bajo_el_minimo']);
        $this->assertSame(1, $cuerpo['sin_stock']);
    }

    /**
     * CA32 (sobre todos los considerados). Los tres números no dependen del recorte `solo` ni del límite de filas: con
     * `solo: bajo_minimo` y un límite de una fila siguen siendo los de todos los artículos considerados.
     *
     * @test
     */
    public function ca32_los_tres_numeros_son_de_todos_los_considerados_y_no_de_la_lista()
    {
        $this->doce_sin_minimo(2);

        Article::where('user_id', $this->comercio->id)->where('name', 'Articulo 05 W17')->update(['stock' => 1, 'stock_min' => 4]);

        $cuerpo = $this->faltantes(['proveedor' => 'PROVEEDOR W17', 'solo' => 'bajo_minimo', 'limite' => 1]);

        $this->assertCount(1, $cuerpo['faltantes']);
        $this->assertSame(12, $cuerpo['articulos_considerados']);
        $this->assertConLosTresNumeros($cuerpo);
        $this->assertSame(1, $cuerpo['con_minimo_cargado']);
        $this->assertSame(1, $cuerpo['bajo_el_minimo']);
        $this->assertSame(2, $cuerpo['sin_stock']);
    }

    /**
     * CA32 (la nota). La nota le dice al modelo que si preguntan por los mínimos conteste primero cuántos tienen
     * mínimo cargado y que sin stock no es bajo el mínimo.
     *
     * @test
     */
    public function ca32_la_nota_le_dice_al_modelo_como_contestar_por_los_minimos()
    {
        $this->doce_sin_minimo(1);

        $cuerpo = $this->faltantes(['proveedor' => 'PROVEEDOR W17']);

        $this->assertMatchesRegularExpression('/m[ií]nimo cargado/iu', (string) $cuerpo['nota']);
        $this->assertMatchesRegularExpression('/sin stock no es bajo el m[ií]nimo/iu', (string) $cuerpo['nota']);
    }
}
