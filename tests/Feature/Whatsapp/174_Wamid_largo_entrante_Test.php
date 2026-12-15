<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\WhatsappChatHelper;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Misión wamid-largo-chat-whatsapp — ids de mensaje de Meta de más de 80 caracteres.
 *
 * Ferretotal (15/12/2026): `whatsapp_chat_messages.wa_message_id` era varchar(80) y Meta manda ids entrantes de 82 a 106
 * caracteres. El INSERT fallaba (SQLSTATE 22001) DESPUÉS de haber guardado el chat: quedaba el chat con `unread_count` y
 * `last_inbound_at` actualizados pero sin mensaje, el agente nunca se enteraba y el webhook devolvía 200.
 *
 * Qué protege este archivo:
 *  - un wamid entrante de 106 caracteres se guarda ENTERO;
 *  - la misma columna soporta el wamid citado (`reply_to_wa_message_id`) y el de `ai_messages`;
 *  - si guardar el mensaje falla igual, el chat NO queda a medias (ni creado, ni con contadores movidos).
 */
class Wamid_largo_entrante_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    protected function setUp(): void
    {
        parent::setUp();

        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio wamid largo',
            'company_name' => 'Ferreteria wamid',
            'email'        => 'wamid-largo-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'            => $this->comercio->id,
            'kapso_api_key'      => 'kapso-wamid',
            'phone_number_id'    => '5491100000174',
            'webhook_secret'     => 'secreto-wamid',
            'is_active'          => true,
            'ai_enabled_default' => false,
        ]);
    }

    protected function tearDown(): void
    {
        // Saca el listener de falla simulada para que no se filtre a otros tests del mismo proceso.
        WhatsappChatMessage::flushEventListeners();
        parent::tearDown();
    }

    /** Arma un wamid del largo pedido, con la forma de los de Meta (`wamid.` + base64). */
    protected function wamid(int $largo): string
    {
        return substr('wamid.' . str_repeat('HBgNNTQ5MzQxNjAxNTU1NRUCABIYFjNFQjBDMDk4', 10), 0, $largo);
    }

    /** @test */
    public function un_wamid_entrante_de_106_caracteres_se_guarda_entero()
    {
        $wamid = $this->wamid(106);
        $reply = $this->wamid(110);
        $payload = ['message' => ['id' => $wamid, 'context' => ['id' => $reply]]];

        $chat = WhatsappChatHelper::store_inbound_message($this->comercio->id, '5493416017411', 'hola', $payload, $this->config);

        $mensaje = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->first();
        $this->assertNotNull($mensaje, 'El mensaje entrante tiene que quedar guardado.');
        $this->assertSame($wamid, $mensaje->wa_message_id);
        $this->assertSame($reply, $mensaje->reply_to_wa_message_id);
        $this->assertSame(1, (int) $chat->fresh()->unread_count);
    }

    /** @test */
    public function las_columnas_con_wamid_aceptan_191_caracteres()
    {
        foreach ([['whatsapp_chat_messages', 'wa_message_id'], ['whatsapp_chat_messages', 'reply_to_wa_message_id'], ['ai_messages', 'whatsapp_message_id']] as $par) {
            if (! Schema::hasColumn($par[0], $par[1])) {
                continue;
            }
            $largo = DB::selectOne(
                'SELECT CHARACTER_MAXIMUM_LENGTH AS largo FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$par[0], $par[1]]
            )->largo;
            $this->assertGreaterThanOrEqual(191, (int) $largo, $par[0] . '.' . $par[1] . ' tiene que aceptar 191 caracteres.');
        }
    }

    /** @test */
    public function un_wamid_absurdamente_largo_se_recorta_y_el_mensaje_igual_se_guarda()
    {
        $payload = ['message' => ['id' => $this->wamid(400)]];

        $chat = WhatsappChatHelper::store_inbound_message($this->comercio->id, '5493416017412', 'hola', $payload, $this->config);

        $mensaje = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->first();
        $this->assertNotNull($mensaje);
        $this->assertSame(191, strlen($mensaje->wa_message_id));
    }

    /** @test */
    public function si_falla_guardar_el_mensaje_un_chat_nuevo_no_queda_a_medias()
    {
        WhatsappChatMessage::creating(function () {
            throw new \RuntimeException('falla simulada al guardar el mensaje');
        });

        $fallo = false;
        try {
            WhatsappChatHelper::store_inbound_message($this->comercio->id, '5493416017413', 'hola', ['message' => ['id' => $this->wamid(90)]], $this->config);
        } catch (\Throwable $e) {
            $fallo = true;
        }

        $this->assertTrue($fallo, 'El error tiene que propagarse, no tragarse.');
        $this->assertSame(0, WhatsappChat::where('user_id', $this->comercio->id)->count(), 'No tiene que quedar un chat vacío.');
    }

    /** @test */
    public function si_falla_guardar_el_mensaje_un_chat_existente_conserva_sus_contadores()
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '5493416017414',
            'unread_count'    => 3,
            'last_inbound_at' => now()->subDays(2),
            'last_message_at' => now()->subDays(2),
        ]);
        $antes = $chat->fresh();

        WhatsappChatMessage::creating(function () {
            throw new \RuntimeException('falla simulada al guardar el mensaje');
        });

        try {
            WhatsappChatHelper::store_inbound_message($this->comercio->id, '5493416017414', 'hola', ['message' => ['id' => $this->wamid(90)]], $this->config);
        } catch (\Throwable $e) {
            // Esperado.
        }

        $despues = $chat->fresh();
        $this->assertSame(3, (int) $despues->unread_count);
        $this->assertEquals($antes->last_inbound_at, $despues->last_inbound_at);
        $this->assertEquals($antes->last_message_at, $despues->last_message_at);
    }
}
