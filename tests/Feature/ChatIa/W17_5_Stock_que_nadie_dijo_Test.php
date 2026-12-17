<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeEscrituraIaHelper as Catalogo;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\AiMessageImagen;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261217, unidad A5 (W7): no cargar un stock que nadie dijo.
 *
 * Caso real: un dueño pidió dar de alta dos vinos («Exactamente igual que el malbec», «Es el mismo costo»). Nadie
 * habló de stock, pero el modelo armó el alta con `cajas: 2, cajas_confirmadas: true` y el artículo quedó con
 * existencias inventadas.
 *
 * La guarda nueva rechaza el alta (con un error que el modelo lee y corrige en el mismo turno) SÓLO si el stock es
 * nuevo y en ningún mensaje de la persona de esta conversación aparece el número, una palabra de stock ni un
 * adjunto. Ante la duda deja pasar: por eso casi todo lo de acá son frases parecidas que NO la activan.
 *
 * Los tests miran el comportamiento de la herramienta de alta (respuesta y tarjetas creadas), no un método interno.
 * CA22 (lo que sí se acepta) es de no regresión: hoy todo eso pasa y tiene que seguir pasando.
 *
 * @group w17
 */
class W17_5_Stock_que_nadie_dijo_Test extends EmpresaTestCase
{
    /** @var \App\Models\User */
    protected $dueno;

    /** @var array Datos base de un vino. */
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

        $this->datos = [
            'name'            => 'Vino tinto de prueba W17',
            'cost'            => 8100,
            'percentage_gain' => 25,
            'presentacion'    => 6,
            'provider_id'     => $this->catalogo('providers', 'Proveedor W17'),
            'category_id'     => $this->catalogo('categories', 'Bebidas W17'),
            'bodega_id'       => $this->catalogo('bodegas', 'Bodega W17'),
            'cepa_id'         => $this->catalogo('cepas', 'Cepa W17'),
            'aplicar_iva'     => false,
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
     * Una conversación con lo que escribió la persona (mensajes `user`) y un assistant pendiente.
     *
     * @param  array<int, string>  $mensajes_de_la_persona
     * @return array{0: \App\Models\AiConversation, 1: \App\Models\AiMessage}
     */
    protected function conversacion(array $mensajes_de_la_persona)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        foreach ($mensajes_de_la_persona as $texto) {
            AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $texto, 'estado' => 'listo']);
            AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'contenido' => 'Anotado.', 'estado' => 'listo']);
        }

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * El extra de depósito si el negocio tiene uno.
     *
     * @return array
     */
    protected function deposito()
    {
        $deposito = DB::table('addresses')->where('user_id', $this->dueno->id)->first();

        return $deposito ? ['deposito' => $deposito->street] : [];
    }

    /**
     * Propone el alta de un vino CON stock (2 cajas) y devuelve la respuesta de la herramienta ya decodificada.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant
     * @param  array  $bebida  Cambios a la parte de bebida.
     * @param  array  $extras  Extras de la propuesta.
     * @param  array  $cambios  Cambios a los datos base.
     * @return array
     */
    protected function proponer_vino($conversation, $assistant, array $bebida = [], array $extras = [], array $cambios = [])
    {
        $datos = array_replace($this->datos, $cambios);
        $datos['bebida'] = array_merge(['es_vino' => true, 'botellas_por_caja' => 6, 'sin_imagen' => true], $bebida);

        $resultado = HerramientasDeCarga::ejecutar('proponer_alta', array_merge(['entidad' => 'article', 'datos' => $datos], $extras), $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'Una falla técnica no es un rechazo de la guarda: ' . $resultado['content']);

        return json_decode($resultado['content'], true);
    }

    /**
     * Cuántas tarjetas de alta propuestas hay en la conversación.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @return int
     */
    protected function tarjetas($conversation)
    {
        return AiMessageAction::where('ai_conversation_id', $conversation->id)->count();
    }

    // ------------------------------------------------------------------------------------ tests

    /**
     * CA21. La conversación real: «Exactamente igual que el malbec» y «Es el mismo costo», y el modelo manda
     * `cajas: 2, cajas_confirmadas: true`. No se arma la tarjeta y el error le dice al modelo que vuelva a proponerla
     * sin stock; sin stock, sí se arma.
     *
     * @test
     */
    public function ca21_un_alta_con_cajas_que_nadie_dijo_no_arma_la_tarjeta_y_sin_stock_si()
    {
        list($conversation, $assistant) = $this->conversacion([
            'Dame de alta el torrontés. Exactamente igual que el malbec',
            'Es el mismo costo. Presentación: 6',
        ]);

        $rechazo = $this->proponer_vino($conversation, $assistant, ['cajas' => 2, 'cajas_confirmadas' => true], $this->deposito());

        $this->assertArrayHasKey('error', $rechazo, json_encode($rechazo));
        $this->assertStringContainsString('stock', mb_strtolower((string) $rechazo['error']), 'El error le explica al modelo que nadie dijo el stock.');
        $this->assertSame(0, $this->tarjetas($conversation), 'No queda ninguna tarjeta con ese stock.');

        // Sin stock, el mismo alta se arma.
        $sin_stock = $this->proponer_vino($conversation, $assistant);

        $this->assertTrue(!empty($sin_stock['ok']), json_encode($sin_stock));
        $this->assertSame(1, $this->tarjetas($conversation));

        $accion = AiMessageAction::where('ai_conversation_id', $conversation->id)->firstOrFail();
        $this->assertArrayNotHasKey('stock_inicial', $accion->datos['extras'] ?? []);
    }

    /**
     * CA21 (alta común). Lo mismo con un artículo que no es bebida: un `stock_inicial` que nadie dijo no se arma.
     *
     * @test
     */
    public function ca21_un_alta_comun_con_stock_inicial_que_nadie_dijo_tampoco_se_arma()
    {
        list($conversation, $assistant) = $this->conversacion(['Dame de alta la cinta aisladora, la vendo a 3500']);

        $resultado = HerramientasDeCarga::ejecutar('proponer_alta', array_merge([
            'entidad' => 'article',
            'datos'   => ['name' => 'Cinta aisladora W17', 'price' => 3500, 'category_id' => 'Bebidas W17'],
        ], ['stock_inicial' => 20], $this->deposito()), $conversation, $assistant);

        $respuesta = json_decode($resultado['content'], true);

        $this->assertArrayHasKey('error', $respuesta, json_encode($respuesta));
        $this->assertStringContainsString('stock', mb_strtolower((string) $respuesta['error']), 'El rechazo es por el stock, no por otro dato: ' . json_encode($respuesta));
        $this->assertSame(0, $this->tarjetas($conversation));
    }

    /**
     * CA22 (no regresión). Frases parecidas que SÍ hablan de stock no activan la guarda: «el stock son 2 cajas por
     * cada articulo», «tengo doce», «dos cajas», «cargalo con 12», «cargale las cantidades de la foto».
     *
     * @test
     */
    public function ca22_las_frases_que_hablan_de_stock_se_aceptan()
    {
        $frases = [
            'el stock son 2 cajas por cada articulo',
            'tengo doce',
            'dos cajas de cada uno',
            'cargalo con 12',
            'cargale las cantidades de la foto',
            'Hay 12 botellas en el depósito',
        ];

        foreach ($frases as $frase) {
            list($conversation, $assistant) = $this->conversacion(['Dame de alta el torrontés', $frase]);

            $r = $this->proponer_vino($conversation, $assistant, ['cajas' => 2, 'cajas_confirmadas' => true], $this->deposito());

            $this->assertTrue(!empty($r['ok']), 'Tiene que aceptarse con: «' . $frase . '». ' . json_encode($r));
            $this->assertSame(1, $this->tarjetas($conversation), 'Frase: ' . $frase);
        }
    }

    /**
     * CA22 (no regresión). Un archivo adjunto en cualquier mensaje de la persona alcanza («cargá lo de la foto»): el
     * stock puede venir en la imagen.
     *
     * @test
     */
    public function ca22_un_adjunto_de_la_persona_alcanza_para_aceptar_el_stock()
    {
        list($conversation, $assistant) = $this->conversacion(['Dame de alta el torrontés', 'Los datos están en la imagen']);

        $con_foto = AiMessage::where('ai_conversation_id', $conversation->id)->where('rol', 'user')->orderBy('id', 'DESC')->first();

        AiMessageImagen::create([
            'ai_message_id' => $con_foto->id,
            'user_id'       => $this->dueno->id,
            'orden'         => 1,
            'path'          => 'asistente_imagenes/' . $this->dueno->id . '/' . $con_foto->id . '/1.webp',
            'mime'          => 'image/webp',
            'bytes'         => 10,
        ]);

        $r = $this->proponer_vino($conversation, $assistant, ['cajas' => 2, 'cajas_confirmadas' => true], $this->deposito());

        $this->assertTrue(!empty($r['ok']), json_encode($r));
    }

    /**
     * CA22 (no regresión). Una corrección con `reemplaza_a` hereda el stock de la tarjeta anterior sin rechazo, aunque
     * en los mensajes de la persona ya no aparezca nada de stock.
     *
     * @test
     */
    public function ca22_una_correccion_con_reemplaza_a_hereda_el_stock_sin_rechazo()
    {
        list($conversation, $assistant) = $this->conversacion(['Dame de alta el torrontés con 2 cajas']);

        $primera = $this->proponer_vino($conversation, $assistant, ['cajas' => 2, 'cajas_confirmadas' => true], $this->deposito());

        $this->assertTrue(!empty($primera['ok']), json_encode($primera));

        // La persona sólo corrige el nombre: ya no hay ninguna palabra de stock en lo que escribió.
        AiMessage::where('ai_conversation_id', $conversation->id)->where('rol', 'user')->update(['contenido' => 'Corregí el nombre, que se llame Torrontés W17']);

        $corregida = $this->proponer_vino($conversation, $assistant, [], ['reemplaza_a' => $primera['tarjeta_id']], ['name' => 'Torrontés W17']);

        $this->assertTrue(!empty($corregida['ok']), json_encode($corregida));

        $accion = AiMessageAction::find($corregida['tarjeta_id']);

        $this->assertEquals(12, $accion->datos['extras']['stock_inicial']['cantidad'], 'Hereda el stock de la tarjeta que reemplaza.');
    }
}
