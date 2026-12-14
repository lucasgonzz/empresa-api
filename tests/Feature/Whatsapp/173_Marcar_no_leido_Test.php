<?php

namespace Tests\Feature\Whatsapp;

use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Misión whatsapp-no-leido-y-badge-modo — `PUT api/whatsapp-chats/{id}/unread`: el clic derecho
 * «Marcar como no leído» de la lista de chats.
 *
 * Criterios de aceptación:
 *
 * - CA1: con `unread_count` 0 el endpoint lo deja en 1.
 * - CA2: si el chat ya tenía no leídos (3), el endpoint no lo pisa: sigue en 3.
 * - CA3: un chat de otro dueño responde 404 y no se modifica.
 * - CA4: `PUT .../read` sigue poniendo `unread_count` en 0 (no se rompió el camino inverso).
 */
class Marcar_no_leido_Test extends TestCase
{
    use DatabaseTransactions;

    /** Slug de la extensión que gatea los endpoints del módulo. */
    const SLUG = 'agentes_ia';

    /** @var User Dueño del comercio que usa el endpoint. */
    protected $comercio;

    /** @var User Otro comercio, para probar el aislamiento entre dueños. */
    protected $otro_comercio;

    protected function setUp(): void
    {
        parent::setUp();

        // WhatsappChatUpdated es ShouldBroadcastNow: sin esto los tests pegan en Pusher de verdad.
        config(['broadcasting.default' => 'null']);

        $this->comercio = $this->crear_comercio('no-leido-a');
        $this->otro_comercio = $this->crear_comercio('no-leido-b');

        $this->dar_extension($this->comercio);
        $this->actingAs($this->comercio, 'web');
    }

    /**
     * Crea un comercio con su configuración de bot de WhatsApp.
     *
     * @param string $sufijo  Distingue email y datos del comercio.
     * @return User
     */
    protected function crear_comercio($sufijo)
    {
        $comercio = User::create([
            'name'         => 'Comercio whatsapp ' . $sufijo,
            'company_name' => 'Ferreteria ' . $sufijo,
            'email'        => 'whatsapp-' . $sufijo . '-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        WhatsappBotConfig::create([
            'user_id'            => $comercio->id,
            'kapso_api_key'      => 'kapso-' . $sufijo,
            'phone_number_id'    => '54911000' . random_int(10000, 99999),
            'webhook_secret'     => 'secreto-' . $sufijo,
            'is_active'          => true,
            'ai_enabled_default' => true,
        ]);

        return $comercio;
    }

    /**
     * Asigna la extensión del módulo al comercio (creando la fila del catálogo si falta).
     *
     * @param User $comercio
     * @return void
     */
    protected function dar_extension(User $comercio)
    {
        $extencion = ExtencionEmpresa::where('slug', self::SLUG)->first();

        if (!$extencion) {
            $extencion = ExtencionEmpresa::forceCreate([
                'slug' => self::SLUG,
                'name' => 'WhatsApp',
            ]);
        }

        $comercio->extencions()->attach($extencion->id);
        $comercio->load('extencions');
    }

    /**
     * Crea un chat del dueño indicado con la cantidad de no leídos pedida.
     *
     * @param User   $dueno
     * @param string $phone
     * @param int    $unread_count
     * @return WhatsappChat
     */
    protected function crear_chat(User $dueno, $phone, $unread_count)
    {
        return WhatsappChat::create([
            'user_id'      => $dueno->id,
            'phone'        => $phone,
            'ai_enabled'   => true,
            'unread_count' => $unread_count,
        ]);
    }

    /**
     * @group whatsapp
     * @test
     */
    public function ca1_marcar_no_leido_deja_el_contador_en_uno_desde_cero()
    {
        $chat = $this->crear_chat($this->comercio, '5493416017301', 0);

        $response = $this->putJson('api/whatsapp-chats/' . $chat->id . '/unread');

        $response->assertStatus(200);
        $this->assertEquals(1, (int) $response->json('model.unread_count'));
        $this->assertEquals(1, (int) WhatsappChat::find($chat->id)->unread_count);
    }

    /**
     * @group whatsapp
     * @test
     */
    public function ca2_si_ya_tenia_no_leidos_el_contador_no_se_pisa()
    {
        $chat = $this->crear_chat($this->comercio, '5493416017302', 3);

        $response = $this->putJson('api/whatsapp-chats/' . $chat->id . '/unread');

        $response->assertStatus(200);
        $this->assertEquals(3, (int) $response->json('model.unread_count'));
        $this->assertEquals(3, (int) WhatsappChat::find($chat->id)->unread_count);
    }

    /**
     * @group whatsapp
     * @test
     */
    public function ca3_un_chat_de_otro_dueno_responde_404_y_no_se_modifica()
    {
        $chat_ajeno = $this->crear_chat($this->otro_comercio, '5493416017303', 0);

        $response = $this->putJson('api/whatsapp-chats/' . $chat_ajeno->id . '/unread');

        $response->assertStatus(404);
        $this->assertEquals(0, (int) WhatsappChat::find($chat_ajeno->id)->unread_count);
    }

    /**
     * @group whatsapp
     * @test
     */
    public function ca4_marcar_leido_sigue_poniendo_el_contador_en_cero()
    {
        $chat = $this->crear_chat($this->comercio, '5493416017304', 5);

        $response = $this->putJson('api/whatsapp-chats/' . $chat->id . '/read');

        $response->assertStatus(200);
        $this->assertEquals(0, (int) WhatsappChat::find($chat->id)->unread_count);
    }
}
