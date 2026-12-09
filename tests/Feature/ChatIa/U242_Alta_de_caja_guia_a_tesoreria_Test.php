<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeAccionesDePantallaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeEscrituraIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261205, unidad U3 (problema F2, media) — el asistente no ofrece dar de alta cajas y guía a
 * Tesorería.
 *
 * 🔴 EL CASO REAL (San Cayetano, conversación 27 del 04/12/2026): el dueño pidió «dame una alta de caja para cada
 * sucursal». El asistente ofreció «¿querés que te dé de alta una caja por sucursal?» sin tener ninguna herramienta que lo
 * haga: `proponer_alta` contestaba «La entidad "caja" no se puede cargar por acá.» (sin decir dónde se hace) y la tarjeta
 * genérica de `POST api/caja` mostraba el cuerpo crudo («address_id: 3»). Una caja NO es sólo nombre, sucursal y moneda:
 * también quién la usa para vender (`users`), quién la ve en Tesorería y sus sucursales adicionales, y desde `07954ee54` el
 * cobro de Vender rechaza (422) una caja fuera de su alcance: una caja creada a medias por chat ROMPE el cobro.
 *
 * Decisión del plan: NO se construye herramienta de alta de caja. `POST api/caja` sale del catálogo de acciones de
 * pantalla (con el motivo), `proponer_alta` con la entidad `caja` explica dónde se hace y cómo controlar el efectivo
 * por sucursal sin cajas, y el prompt le prohíbe OFRECER lo que no puede hacer.
 *
 * Ningún test sale a la red. PHP 7.4: sin match, str_contains, nullsafe, argumentos nombrados.
 *
 * @group chat-ia
 */
class U242_Alta_de_caja_guia_a_tesoreria_Test extends EmpresaTestCase
{
    /** @var User El dueño de la ferretería de la base de testing. */
    protected $dueno;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => 'clave-de-prueba']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Asistente IA']);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);

        CatalogoDeEscrituraIaHelper::olvidar();
    }

    /**
     * Una conversación del dueño con un pedido y el assistant pendiente, con las herramientas de carga.
     *
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion()
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Dame una alta de caja para cada sucursal']);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * `proponer_alta` por el despacho real del bucle.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  string  $entidad
     * @return array
     */
    protected function proponer_alta($conversation, $assistant, $entidad)
    {
        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u242_' . uniqid(),
            'name'  => 'proponer_alta',
            'input' => ['entidad' => $entidad, 'datos' => ['name' => 'Caja de prueba U242']],
        ]], $conversation, $assistant);

        $this->assertArrayNotHasKey('is_error', $resultados[0], 'La herramienta devolvió una falla técnica: ' . $resultados[0]['content']);

        return json_decode($resultados[0]['content'], true);
    }

    /**
     * CA9: `POST api/caja` ya no es una acción de pantalla que el asistente pueda proponer, y el motivo manda a Tesorería;
     * lo demás de la caja (borrar, editar) sigue como estaba.
     *
     * @test
     */
    public function post_caja_excluido_y_delete_sigue()
    {
        $declaracion = CatalogoDeAccionesDePantallaIaHelper::declaracion('POST', 'api/caja');

        $this->assertTrue(is_null($declaracion), 'Crear una caja (POST api/caja) sale del catálogo de acciones de pantalla.');

        $motivo = CatalogoDeAccionesDePantallaIaHelper::motivo_de_exclusion('POST', 'api/caja');

        $this->assertNotNull($motivo, 'La exclusión tiene que decir por qué.');
        $this->assertStringContainsString('Tesorería', (string) $motivo);

        $this->assertNotNull(CatalogoDeAccionesDePantallaIaHelper::declaracion('DELETE', 'api/caja/{caja}'), 'Borrar una caja sigue ofrecido.');
        $this->assertNotNull(CatalogoDeAccionesDePantallaIaHelper::declaracion('PUT', 'api/caja/{caja}'), 'Editar una caja sigue ofrecido.');
    }

    /**
     * CA10: `proponer_alta` con la entidad `caja` contesta dónde se crean las cajas y cómo ver el efectivo de cada
     * sucursal sin ellas; con otra entidad excluida (`buyer`) el texto es el de siempre.
     *
     * @test
     */
    public function alta_de_caja_guia_a_tesoreria()
    {
        list($conversation, $assistant) = $this->conversacion();

        $caja = $this->proponer_alta($conversation, $assistant, 'caja');

        $this->assertFalse($caja['ok']);
        $this->assertStringContainsString('Tesorería → Cajas', $caja['error']);
        $this->assertStringContainsString('consultar_resumen_de_ventas', $caja['error']);

        // El plural, como lo escribe la persona, recibe la misma guía.
        $cajas = $this->proponer_alta($conversation, $assistant, 'cajas');

        $this->assertStringContainsString('Tesorería → Cajas', $cajas['error']);

        // Otra entidad excluida: el texto de hoy, sin la guía de las cajas.
        $buyer = $this->proponer_alta($conversation, $assistant, 'buyer');

        $this->assertFalse($buyer['ok']);
        $this->assertStringContainsString('no se puede cargar por acá', $buyer['error']);
        $this->assertStringNotContainsString('Tesorería', $buyer['error']);
    }

    /**
     * CA11: el system prompt prohíbe OFRECER lo que las herramientas no hacen (y nombra el caso de las cajas).
     *
     * @test
     */
    public function el_prompt_no_ofrece_lo_que_no_hace()
    {
        list($conversation, $assistant) = $this->conversacion();

        $prompt = (new AsistenteIaService())->build_system_prompt($conversation, $this->dueno, true);

        // assertTrue y no assertStringContainsString: el prompt tiene miles de caracteres y el mensaje del rojo lo volcaría entero.
        $this->assertTrue(strpos($prompt, 'Antes de OFRECER') !== false, 'El prompt trae la regla «Antes de OFRECER…».');
        $this->assertTrue(strpos($prompt, 'Tesorería → Cajas') !== false, 'El prompt nombra Tesorería → Cajas como el lugar donde se crean las cajas.');
    }
}
