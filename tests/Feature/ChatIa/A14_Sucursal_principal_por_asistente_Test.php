<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeEscrituraIaHelper;
use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Services\AsistenteIa\AsistenteIaService;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261215 (A14, U7; R14, parte API) — la «Sucursal principal» se puede pedir por el asistente.
 *
 * 🔴 EL CASO REAL (San Cayetano, conv 107, msgs 281–282): Ernesto pidió que la primera opción al cargar stock fuera la sucursal Pje. Carmen Frías.
 * El asistente contestó que no se puede y ofreció soporte. Sí se puede: la sucursal marcada como «Sucursal principal» (`addresses.default_address`) es
 * la que viene elegida al agregar stock y en Vender, y el asistente PUEDE cambiarla con `proponer_edicion` de `address` (el campo no es de sólo
 * lectura): no lo sabía porque la descripción de la entidad no la nombraba.
 *
 * Lo que fija este archivo (CA27 del PLAN):
 *  - `proponer_edicion` de `address` con `default_address: 1` deja la tarjeta; al confirmar, esa sucursal es la ÚNICA principal y conserva su
 *    nombre, teléfono, ciudad y marcas;
 *  - la descripción de `address` explica qué es la «Sucursal principal» y que hay una sola;
 *  - el prompt tiene un renglón que manda a `proponer_edicion` avisando que también cambia adónde va el stock que llega sin sucursal.
 *
 * PHP 7.4.
 *
 * @group chat-ia
 */
class A14_Sucursal_principal_por_asistente_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** @var Address La sucursal que hoy es la principal. */
    protected $centro;

    /** @var Address La sucursal que la persona quiere como principal. */
    protected $norte;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        // «Cauteloso»: la edición espera el sí en una tarjeta (con la confianza «directo» se aplicaría en el acto).
        \App\Models\User::where('id', $this->dueno->id)->update(['agente_confianza' => 'cauteloso']);
        $this->dueno = \App\Models\User::find($this->dueno->id);

        // La principal de hoy (la primera creada) y la que se quiere: ésta es además el depósito madre, con teléfono y ciudad.
        $this->centro = Address::create(['street' => 'Centro A14', 'user_id' => $this->dueno->id, 'default_address' => 1]);
        $this->norte  = Address::create([
            'street' => 'Pje. Carmen Frías A14', 'user_id' => $this->dueno->id, 'phone' => '3515550000', 'city' => 'Córdoba',
            'default_address' => 0, 'es_deposito_madre' => 1,
        ]);
    }

    /**
     * 🔴 CA27: `proponer_edicion` de `address` con `default_address: 1` deja la tarjeta; al confirmar, esa es la única principal y conserva
     * nombre, teléfono, ciudad y marcas.
     *
     * @test
     */
    public function ca27_se_puede_pedir_otra_sucursal_principal_y_queda_una_sola()
    {
        list($conversation, $assistant) = $this->vuelta('Quiero que la primera opción al cargar stock sea Pje. Carmen Frías');

        $r = $this->herramienta($conversation, $assistant, 'proponer_edicion', [
            'entidad'  => 'address',
            'registro' => 'Pje. Carmen Frías A14',
            'cambios'  => ['default_address' => 1],
        ]);

        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame(AiMessageAction::TIPO_EDICION, $r['tipo']);

        $assistant->contenido = 'Te dejé la tarjeta para confirmar.';
        $assistant->estado    = 'listo';
        $assistant->save();

        $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $r['tarjeta_id'] . '/confirmar')->assertStatus(200);

        $norte  = Address::find($this->norte->id);
        $centro = Address::find($this->centro->id);

        $this->assertSame(1, (int) $norte->default_address);
        $this->assertSame(0, (int) $centro->default_address, 'Marcar una desmarca la anterior: hay una sola principal.');
        $this->assertSame(1, Address::where('user_id', $this->dueno->id)->where('default_address', 1)->count());

        $this->assertSame('Pje. Carmen Frías A14', $norte->street);
        $this->assertSame('3515550000', $norte->phone);
        $this->assertSame('Córdoba', $norte->city);
        $this->assertSame(1, (int) $norte->es_deposito_madre, 'Las otras marcas siguen donde estaban.');
    }

    /**
     * La descripción de `address` explica qué es la «Sucursal principal» (adónde va el stock que llega sin sucursal, lo que viene elegido al
     * agregar stock y en Vender) y que hay una sola; el campo sigue editable.
     *
     * @test
     */
    public function la_descripcion_de_sucursales_nombra_la_sucursal_principal()
    {
        $declaracion = CatalogoDeEscrituraIaHelper::declaracion('address');

        $descripcion = (string) $declaracion['descripcion'];

        $this->assertStringContainsString('Sucursal principal', $descripcion);
        $this->assertStringContainsString('default_address', $descripcion);
        $this->assertStringContainsString('agregar stock', $descripcion);
        $this->assertStringContainsString('una sola', $descripcion);

        $this->assertArrayHasKey('default_address', $declaracion['campos'], 'El campo es editable: el asistente puede proponer ese cambio.');
    }

    /**
     * El prompt (con acciones) trae el renglón: «que tal sucursal sea la primera o venga elegida al cargar stock» es una `proponer_edicion` de
     * `address` con `default_address`, avisando que también cambia adónde va el stock que llega sin sucursal. Espera el sí.
     *
     * @test
     */
    public function el_prompt_tiene_la_regla_de_la_sucursal_principal()
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'hola', 'estado' => 'listo']);

        $prompt = (new AsistenteIaService())->build_system_prompt($conversation, $this->dueno, true);

        $this->assertStringContainsString('venga elegida al cargar stock', $prompt);
        $this->assertStringContainsString('default_address', $prompt);
        $this->assertStringContainsString('sin sucursal', $prompt, 'Avisa que también cambia adónde va el stock que llega sin sucursal.');
    }
}
