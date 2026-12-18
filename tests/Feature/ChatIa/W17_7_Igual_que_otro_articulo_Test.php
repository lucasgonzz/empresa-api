<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ConfirmacionPorTextoIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\PermissionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261217, unidad A7 (W4): «el mismo costo que…».
 *
 * Caso real: un dueño dio de alta un vino con su costo y, en el siguiente, dijo «Exactamente igual que el malbec» y
 * «Es el mismo costo». El asistente le volvió a preguntar el costo de un artículo que acababa de crear él mismo: el
 * dato estaba en la base y en la tarjeta confirmada, pero nada se lo acercaba al modelo.
 *
 * Lo que se pide: si el mensaje dice «igual que», «el mismo costo/precio/margen/…» o «ídem», el pedido al modelo
 * lleva los datos, releídos de la base, de los últimos artículos que el asistente dio de alta o editó con esa persona
 * (el costo sólo si quien pregunta tiene el permiso `article.cost`).
 *
 * Los tests miran lo que sale hacia el modelo (el cuerpo del pedido HTTP simulado). CA27 (sin permiso, sin altas
 * recientes, o con otra pregunta, no hay nota) es de no regresión.
 *
 * @group w17
 */
class W17_7_Igual_que_otro_articulo_Test extends EmpresaTestCase
{
    /** @var \App\Models\User */
    protected $dueno;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-w17-7',
            'services.deepseek.model'          => 'deepseek-general-w17',
            'services.deepseek.model_agil'     => 'deepseek-flash-w17',
            'services.deepseek.model_profundo' => 'deepseek-pro-w17',
        ]);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();
        $this->dueno->forceFill(['agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'agil', 'agente_confianza' => 'cauteloso'])->save();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'agentes_ia']);
        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');

        $this->actingAs($this->dueno, 'web');

        Http::fake([
            'api.deepseek.com/*' => Http::response([
                'model'       => 'lo-que-diga-el-proveedor',
                'stop_reason' => 'end_turn',
                'content'     => [['type' => 'text', 'text' => 'Listo.']],
                'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
            ], 200),
        ]);
    }

    // ---------------------------------------------------------------------------------- helpers

    /**
     * Una conversación del dueño (o de una persona de su equipo) con un mensaje de la persona y una respuesta ya
     * entregada. Con $por_whatsapp es del canal de WhatsApp (el de los empleados).
     *
     * @param  int|null  $persona_id
     * @param  bool  $por_whatsapp
     * @return \App\Models\AiConversation
     */
    protected function conversacion($persona_id = null, $por_whatsapp = false)
    {
        $conversation = AiConversation::create([
            'user_id'      => $this->dueno->id,
            'auth_user_id' => is_null($persona_id) ? $this->dueno->id : $persona_id,
            'origen'       => $por_whatsapp ? AiConversation::ORIGEN_WHATSAPP : 'usuario',
        ]);

        $canal = $por_whatsapp ? AiMessage::CANAL_WHATSAPP : AiMessage::CANAL_SISTEMA;

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Dame de alta el torrontés', 'estado' => 'listo', 'canal' => $canal]);
        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'contenido' => 'Listo, quedó cargado.', 'estado' => 'listo', 'canal' => $canal]);

        return $conversation;
    }

    /**
     * Da de alta un artículo por el camino de siempre: tarjeta armada con la herramienta y confirmada con el botón.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  string  $nombre
     * @param  float  $costo
     * @return \App\Models\Article
     */
    protected function alta_confirmada($conversation, $nombre, $costo)
    {
        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        $resultado = HerramientasDeCarga::ejecutar('proponer_alta', [
            'entidad' => 'article',
            'datos'   => ['name' => $nombre, 'cost' => $costo],
        ], $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], $resultado['content']);

        $respuesta = json_decode($resultado['content'], true);
        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta));

        $assistant->forceFill(['estado' => 'listo', 'contenido' => 'Armé el alta. ¿La confirmo?'])->save();

        $this->actingAs($this->dueno->fresh(), 'sanctum');
        $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $respuesta['tarjeta_id'] . '/confirmar')->assertStatus(200);

        return Article::where('user_id', $this->dueno->id)->where('name', $nombre)->firstOrFail();
    }

    /**
     * El turno siguiente: la persona escribe $texto y el servicio responde; devuelve todo el texto que le llegó al
     * modelo en el último pedido.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  string  $texto
     * @return string
     */
    protected function lo_que_ve_el_modelo_al_decir($conversation, $texto)
    {
        $canal = $conversation->origen === AiConversation::ORIGEN_WHATSAPP ? AiMessage::CANAL_WHATSAPP : AiMessage::CANAL_SISTEMA;

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $texto, 'estado' => 'listo', 'canal' => $canal]);
        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true, 'canal' => $canal]);

        (new AsistenteIaService())->responder($conversation, $assistant);

        $cuerpos = [];

        foreach (Http::recorded() as $par) {
            $cuerpo = json_decode($par[0]->body(), true);

            if (isset($cuerpo['tools'])) {
                $cuerpos[] = $cuerpo;
            }
        }

        $this->assertNotEmpty($cuerpos);

        $texto_visto = '';

        foreach (end($cuerpos)['messages'] as $mensaje) {
            if (is_string($mensaje['content'])) {
                $texto_visto .= $mensaje['content'] . "\n";
                continue;
            }

            foreach ($mensaje['content'] as $bloque) {
                if (($bloque['type'] ?? '') === 'text') {
                    $texto_visto .= $bloque['text'] . "\n";
                }
            }
        }

        return $texto_visto;
    }

    /**
     * Un empleado del dueño con permiso para dar de alta artículos pero SIN `article.cost`.
     *
     * @return \App\Models\User
     */
    protected function empleado_sin_costos()
    {
        $empleado = User::create([
            'name'     => 'Empleado W17',
            'email'    => 'w17-empleado-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->dueno->id,
        ]);

        foreach (['article.store', 'article.index', 'article.update'] as $slug) {
            $permiso = PermissionEmpresa::where('slug', $slug)->first() ?: PermissionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
            $empleado->permissions()->attach($permiso->id);
        }

        $empleado->load('permissions');

        return $empleado;
    }

    // ------------------------------------------------------------------------------------ tests

    /**
     * CA26. Alta confirmada con costo 8.100 en una conversación y, en otra conversación de la misma persona (el hilo
     * se partió, como en el caso real), la persona dice «Es el mismo costo» (o «Exactamente igual que el anterior»,
     * «ídem»): el pedido al modelo lleva el nombre del artículo y $ 8.100, releídos de la base. En la conversación
     * nueva no hay ninguna tarjeta a la vista, así que el dato sólo puede venir de la nota.
     *
     * @test
     */
    public function ca26_el_mismo_costo_lleva_el_nombre_y_el_costo_del_articulo_recien_creado()
    {
        $anterior = $this->conversacion();
        $this->alta_confirmada($anterior, 'Malbec Teho W17', 8100);

        foreach (['Es el mismo costo', 'Exactamente igual que el anterior', 'Ídem'] as $frase) {
            $nueva = $this->conversacion();

            $visto = $this->lo_que_ve_el_modelo_al_decir($nueva, $frase);

            $this->assertStringContainsString('Malbec Teho W17', $visto, 'Con «' . $frase . '» viaja el nombre.');
            $this->assertMatchesRegularExpression('/8\.100/', $visto, 'Con «' . $frase . '» viaja el costo.');
        }
    }

    /**
     * CA26 (el dato sale de la base, no del mensaje anterior). Si el costo del artículo cambió después del alta, la
     * nota trae el vigente.
     *
     * @test
     */
    public function ca26_el_dato_es_el_de_la_base_en_el_momento_de_preguntar()
    {
        $anterior = $this->conversacion();
        $articulo = $this->alta_confirmada($anterior, 'Malbec Teho W17', 8100);

        Article::where('id', $articulo->id)->update(['cost' => 9250]);

        $visto = $this->lo_que_ve_el_modelo_al_decir($this->conversacion(), 'Es el mismo costo');

        $this->assertMatchesRegularExpression('/9\.250/', $visto);
        $this->assertDoesNotMatchRegularExpression('/8\.100/', $visto);
    }

    /**
     * CA27 (no regresión). Sin el permiso `article.cost` la nota no trae el costo.
     *
     * @test
     */
    public function ca27_sin_permiso_de_costos_la_nota_no_trae_el_costo()
    {
        $empleado = $this->empleado_sin_costos();

        $anterior = $this->conversacion($empleado->id, true);
        $this->alta_confirmada_por($anterior, $empleado, 'Malbec Teho W17', 8100);

        $visto = $this->lo_que_ve_el_modelo_al_decir($this->conversacion($empleado->id, true), 'Es el mismo costo');

        $this->assertDoesNotMatchRegularExpression('/8\.100/', $visto, 'Quien no ve costos no los recibe.');
    }

    /**
     * Da de alta un artículo como una persona de equipo. El asistente sólo atiende a empleados por WhatsApp (los
     * endpoints del panel son del dueño), así que la tarjeta se arma en un turno y se confirma en el siguiente con el
     * «sí» por texto, que es el camino real de un empleado.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\User  $persona
     * @param  string  $nombre
     * @param  float  $costo
     * @return void
     */
    protected function alta_confirmada_por($conversation, $persona, $nombre, $costo)
    {
        $this->actingAs($persona, 'sanctum');

        $propuso = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true, 'canal' => AiMessage::CANAL_WHATSAPP]);

        $resultado = HerramientasDeCarga::ejecutar('proponer_alta', [
            'entidad' => 'article',
            'datos'   => ['name' => $nombre, 'cost' => $costo],
        ], $conversation, $propuso);

        $respuesta = json_decode($resultado['content'], true);
        $this->assertTrue(!empty($respuesta['ok']), 'El empleado tiene que poder armar el alta: ' . $resultado['content']);

        $propuso->forceFill(['estado' => 'listo', 'contenido' => 'Armé el alta. ¿La confirmo?'])->save();

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Si', 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);
        $siguiente = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true, 'canal' => AiMessage::CANAL_WHATSAPP]);

        $confirmacion = ConfirmacionPorTextoIaHelper::confirmar($conversation, $siguiente, (int) $respuesta['tarjeta_id']);

        $this->assertTrue(!empty($confirmacion['ok']), 'El empleado confirma su alta: ' . json_encode($confirmacion));

        $siguiente->forceFill(['estado' => 'listo', 'contenido' => 'Listo, quedó cargado.'])->save();
    }

    /**
     * CA27 (no regresión). Sin altas recientes de esta conversación no hay nota: un artículo que ya existía en la
     * base con ese costo no se le acerca al modelo por decir «el mismo costo».
     *
     * @test
     */
    public function ca27_sin_altas_recientes_no_hay_nota()
    {
        Article::create([
            'name'        => 'Malbec Viejo W17',
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => 20000,
            'cost'        => 8100,
            'stock'       => 3,
            'iva_id'      => 2,
        ]);

        $conversation = $this->conversacion();

        $visto = $this->lo_que_ve_el_modelo_al_decir($conversation, 'Es el mismo costo');

        $this->assertStringNotContainsString('Malbec Viejo W17', $visto);
        $this->assertDoesNotMatchRegularExpression('/8\.100/', $visto);
    }

    /**
     * CA27 (no regresión). Una pregunta que no es «el mismo…» («¿cuánto vendí?», «el mismo día de entrega») no trae
     * la nota, aunque haya un alta reciente de la misma persona.
     *
     * @test
     */
    public function ca27_otras_frases_no_activan_la_nota()
    {
        $anterior = $this->conversacion();
        $this->alta_confirmada($anterior, 'Malbec Teho W17', 8100);

        foreach (['¿cuánto vendí hoy?', 'Quiero el mismo día de entrega que ayer', 'Mostrame las ventas de la semana'] as $frase) {
            $visto = $this->lo_que_ve_el_modelo_al_decir($this->conversacion(), $frase);

            $this->assertDoesNotMatchRegularExpression('/8\.100/', $visto, 'Con «' . $frase . '» no hay nota.');
        }
    }
}
