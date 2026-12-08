<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\PropuestaPresupuestoIaHelper;
use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Client;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261207, unidad U9 (H12, baja) — «a nombre de <sucursal>» en un presupuesto.
 *
 * 🔴 EL CASO REAL (San Cayetano, conv. 44, msj 129-132): «presupuesto a nombre del Pje Carmen Frías». «Pje Carmen Frías» es una
 * SUCURSAL del negocio (`addresses.street`), no un cliente. `proponer_presupuesto` resolvió el cliente primero (sólo mira
 * `clients`) y contestó «No encontré ningún cliente…»: la persona no entendía por qué, si la sucursal existe.
 *
 * Contrato (CA22, CA23): si el cliente no se encuentra y el texto coincide con UNA sucursal del dueño y el input no trae
 * `sucursal`, la respuesta es `faltan` («para qué cliente es el presupuesto…»: la tomo como sucursal) con la sucursal ya
 * resuelta en `opciones`, sin crear tarjeta. Si hay un cliente que se llama así, se usa el cliente (como hoy); si el input trae
 * `sucursal`, no se intercepta.
 *
 * Fixture: la ferretería sembrada (que ya tiene su depósito «Principal»), una sucursal «Local (Pje Carmen Frías U262)» y un
 * artículo. Ningún test sale a la red.
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class U262_Presupuesto_a_nombre_de_una_sucursal_Test extends EmpresaTestCase
{
    /** El texto de la sucursal que se confundió con un cliente. */
    const TEXTO_DEL_CLIENTE = 'Pje Carmen Frías U262';

    /** La calle completa de la sucursal. */
    const CALLE_DE_LA_SUCURSAL = 'Local (Pje Carmen Frías U262)';

    /** @var User */
    protected $dueno;

    /** @var Address */
    protected $sucursal;

    /** @var Article */
    protected $articulo;

    protected function setUp(): void
    {
        parent::setUp();

        config(['broadcasting.default' => 'null']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        foreach (['agentes_ia', PropuestaPresupuestoIaHelper::EXTENSION] as $slug) {
            $extencion = ExtencionEmpresa::where('slug', $slug)->first() ?: ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);

            $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        }

        $this->dueno->load('extencions');

        Auth::forgetGuards();
        Auth::shouldUse('web');
        $this->actingAs($this->dueno, 'web');

        $this->sucursal = Address::create(['street' => self::CALLE_DE_LA_SUCURSAL, 'user_id' => $this->dueno->id]);

        $this->articulo = Article::create([
            'name'        => 'CAÑO PVC U262',
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => 4000,
            'cost'        => 2000,
            'stock'       => 100,
            'iva_id'      => 2,
        ]);
    }

    /**
     * Una conversación del panel con el pedido y el assistant pendiente (con las herramientas de carga).
     *
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion()
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Hacé un presupuesto a nombre del Pje Carmen Frías', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * Llama a `proponer_presupuesto` por el despacho real y devuelve lo que ve el modelo.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  array  $extra  Claves de más del input (por ejemplo `sucursal`).
     * @return array
     */
    protected function proponer(AiConversation $conversation, AiMessage $assistant, array $extra = [])
    {
        $input = array_merge([
            'cliente' => self::TEXTO_DEL_CLIENTE,
            'items'   => [['articulo' => 'CAÑO PVC U262', 'cantidad' => 2]],
        ], $extra);

        $resultado = HerramientasDeCarga::ejecutar('proponer_presupuesto', $input, $conversation, $assistant);

        $cuerpo = json_decode($resultado['content'], true);

        return is_array($cuerpo) ? $cuerpo : ['_crudo' => (string) $resultado['content']];
    }

    /**
     * 🔴 CA22 (reproduce H12): con una sucursal «Local (Pje Carmen Frías U262)» y ningún cliente con ese nombre, la respuesta es
     * `faltan` («es tu sucursal», con la calle completa), con `sucursal` ya resuelta en `opciones`, y no se crea tarjeta. Hoy
     * responde el error «No encontré ningún cliente…».
     *
     * @test
     */
    public function test_a_nombre_de_una_sucursal_pide_el_cliente_y_toma_la_sucursal()
    {
        list($conversation, $assistant) = $this->conversacion();

        $respuesta = $this->proponer($conversation, $assistant);

        $texto = json_encode($respuesta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->assertFalse($respuesta['ok'], $texto);
        $this->assertNotEmpty($respuesta['faltan'], 'Tiene que pedir el cliente (faltan), no dar un error: ' . $texto);
        $this->assertStringContainsString('es tu sucursal', $texto);
        $this->assertStringContainsString(self::CALLE_DE_LA_SUCURSAL, $texto);
        $this->assertSame(self::CALLE_DE_LA_SUCURSAL, $respuesta['opciones']['sucursal'], 'La sucursal viaja resuelta: ' . $texto);

        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'No se crea ninguna tarjeta.');
    }

    /**
     * CA23: con un cliente que se llama así, la tarjeta sale para ese cliente (como hoy); y con `sucursal` en el input no se
     * intercepta (sigue el error de «no encontré ningún cliente» de siempre).
     *
     * @test
     */
    public function test_si_existe_el_cliente_o_viene_sucursal_no_se_intercepta()
    {
        // Con `sucursal` en el input y sin cliente: el error de siempre, sin la frase de la sucursal.
        list($conversation, $assistant) = $this->conversacion();

        $con_sucursal = $this->proponer($conversation, $assistant, ['sucursal' => self::CALLE_DE_LA_SUCURSAL]);

        $texto = json_encode($con_sucursal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->assertFalse($con_sucursal['ok'], $texto);
        $this->assertStringNotContainsString('es tu sucursal', $texto, 'Con sucursal en el input no se intercepta.');
        $this->assertStringContainsString('No encontré', $texto);

        // Con un cliente que se llama así: el cliente gana y la tarjeta sale (la sucursal se manda para que no se pregunte).
        Client::create(['name' => self::TEXTO_DEL_CLIENTE, 'user_id' => $this->dueno->id]);

        list($conversation, $assistant) = $this->conversacion();

        $con_cliente = $this->proponer($conversation, $assistant, ['sucursal' => TestingFerreteriaSeeder::DEPOSITO]);

        $texto = json_encode($con_cliente, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->assertTrue(!empty($con_cliente['ok']), 'La tarjeta tiene que salir para el cliente: ' . $texto);
        $this->assertStringNotContainsString('es tu sucursal', $texto);
        $this->assertStringContainsString(self::TEXTO_DEL_CLIENTE, json_encode(AiMessageAction::find($con_cliente['tarjeta_id'])->presentacion, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Revisión: con VARIOS clientes que coinciden («Juan Pérez», «Juan Gómez») y una única sucursal cuya calle contiene «Juan»,
     * gana la ambigüedad de clientes («cuál de estos clientes es»): la intercepción por sucursal sólo corre cuando NINGÚN cliente
     * coincide. Y un texto corto no coincide por una palabra parcial de la calle («Carmen» no es «Carmencita»).
     *
     * @test
     */
    public function test_con_varios_clientes_gana_la_ambiguedad_y_no_la_sucursal()
    {
        Address::create(['street' => 'San Juan 450 U262', 'user_id' => $this->dueno->id]);

        Client::create(['name' => 'Juan Pérez U262', 'user_id' => $this->dueno->id]);
        Client::create(['name' => 'Juan Gómez U262', 'user_id' => $this->dueno->id]);

        list($conversation, $assistant) = $this->conversacion();

        $respuesta = HerramientasDeCarga::ejecutar('proponer_presupuesto', [
            'cliente' => 'Juan',
            'items'   => [['articulo' => 'CAÑO PVC U262', 'cantidad' => 2]],
        ], $conversation, $assistant);

        $texto = (string) $respuesta['content'];

        $this->assertStringContainsString('cuál de estos clientes es', $texto);
        $this->assertStringContainsString('Juan Pérez U262', $texto);
        $this->assertStringNotContainsString('es tu sucursal', $texto);

        // Palabra parcial: «Carmen» no está entre las palabras de la calle («Carmen» sí, «Carm» no).
        list($conversation, $assistant) = $this->conversacion();

        $parcial = HerramientasDeCarga::ejecutar('proponer_presupuesto', [
            'cliente' => 'Carm',
            'items'   => [['articulo' => 'CAÑO PVC U262', 'cantidad' => 2]],
        ], $conversation, $assistant);

        $this->assertStringNotContainsString('es tu sucursal', (string) $parcial['content']);
    }
}
